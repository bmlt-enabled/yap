<?php

namespace App\Services;

use App\Constants\SpecialPhoneNumber;
use App\Constants\TwilioCallStatus;
use App\Structures\Volunteer;
use App\Utilities\PhoneNumbers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Volunteers yap has dialed for a helpline caller and not heard back about
 * yet (#540).
 *
 * Twilio lists a volunteer's call as in-progress only once they answer
 * (TwilioService::busyNumbers(), #1738). Two callers who ask for a volunteer
 * at the same moment would both see volunteer 1 as free while the first call
 * to them is still ringing, so both would dial them. A claim marks the
 * volunteer as taken from the moment yap dials them, and choosing the
 * volunteer and recording the claim happen under one lock per service body,
 * so the second caller sees the first caller's claim and moves on.
 *
 * A claim lasts until that volunteer leg's status callback reports a final
 * status, or until it expires: the call's timeout plus a grace period, so a
 * callback that never arrives frees the volunteer anyway. Once a volunteer
 * answers, Twilio's in-progress list takes over.
 *
 * Everything here fails open: if the cache cannot lock or hold claims, calls
 * are routed as they were before, because routing must never stop a call.
 */
class VolunteerClaimService
{
    /** How long a lock is held at most, if whoever holds it never lets go. */
    public const LOCK_SECONDS = 10;

    /** How long to wait for another call to finish choosing. */
    public const LOCK_WAIT_SECONDS = 5;

    /** Added to the call's ring timeout: how long a claim outlives its last ring. */
    public const GRACE_SECONDS = 30;

    /** The statuses Twilio ends a call with: after one of these the volunteer is free. */
    public const FINAL_STATUSES = [
        TwilioCallStatus::COMPLETED,
        TwilioCallStatus::BUSY,
        TwilioCallStatus::NOANSWER,
        TwilioCallStatus::FAILED,
        TwilioCallStatus::CANCELED,
    ];

    /**
     * Run $choose holding this service body's lock, so that no other call
     * chooses a volunteer for it at the same time. If the lock cannot be taken,
     * $choose runs anyway.
     *
     * @template T
     * @param callable(): T $choose
     * @return T
     */
    public function whileChoosing(int|string $serviceBodyId, callable $choose): mixed
    {
        $lock = null;
        try {
            $candidate = Cache::lock(self::lockKey($serviceBodyId), self::LOCK_SECONDS);
            $candidate->block(self::LOCK_WAIT_SECONDS);
            $lock = $candidate;
        } catch (\Throwable $e) {
            Log::warning("Could not lock choosing a volunteer for service body {$serviceBodyId}, so it goes ahead without the lock: " . $e->getMessage());
        }

        try {
            return $choose();
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable $e) {
                Log::warning("Could not release the volunteer lock for service body {$serviceBodyId}: " . $e->getMessage());
            }
        }
    }

    /**
     * The numbers claimed for this service body right now, in the shape of
     * TwilioService::busyNumbers(): each number maps to the numbers at the
     * other end of its calls, which a claim does not know.
     *
     * @return array<string, list<string>>
     */
    public function claimedNumbers(int|string $serviceBodyId): array
    {
        $numbers = [];
        foreach ($this->read($serviceBodyId) as $claim) {
            $numbers[$claim['number']] = [];
        }

        return $numbers;
    }

    /**
     * Claim $numbers for $seconds plus the grace period. A number claimed
     * twice (every volunteer was busy and the strategy dials anyway) holds two
     * claims, and each leg's final status releases one.
     *
     * @param list<string> $numbers
     */
    public function claim(int|string $serviceBodyId, array $numbers, int $seconds): void
    {
        if ($numbers === []) {
            return;
        }

        try {
            $until = now()->getTimestamp() + max(0, $seconds) + self::GRACE_SECONDS;
            $claims = $this->read($serviceBodyId);
            foreach ($numbers as $number) {
                $claims[] = ['number' => $number, 'until' => $until];
            }
            $this->write($serviceBodyId, $claims);
        } catch (\Throwable $e) {
            Log::warning("Could not claim volunteer(s) " . implode(', ', $numbers) . " for service body {$serviceBodyId}: " . $e->getMessage());
        }
    }

    /**
     * Release one claim on each of $numbers, as yap claimed them: for a
     * volunteer yap chose and then did not dial (the caller hung up). Takes
     * the lock, as claim() runs under it.
     *
     * @param list<string> $numbers
     */
    public function release(int|string $serviceBodyId, array $numbers): void
    {
        if ($numbers === []) {
            return;
        }

        $this->whileChoosing($serviceBodyId, function () use ($serviceBodyId, $numbers) {
            foreach ($numbers as $number) {
                $this->releaseCalled($serviceBodyId, $number, [], exact: true);
            }
        });
    }

    /**
     * A volunteer leg ended: release one claim on the volunteer it called.
     * $called is the number as Twilio reports it (E.164), and $homes the
     * numbers the leg came from, so a volunteer typed in national format is
     * compared in the country Twilio dialed them in (PhoneNumbers::same()).
     * Takes the lock, as claim() runs under it.
     *
     * @param iterable<string> $homes
     */
    public function legEnded(int|string $serviceBodyId, ?string $called, iterable $homes = []): void
    {
        if ($called === null || $called === '') {
            return;
        }

        $this->whileChoosing($serviceBodyId, fn () => $this->releaseCalled($serviceBodyId, $called, $homes));
    }

    /**
     * The numbers yap dials for $volunteer: none for voicemail, every number
     * in the group when blasting.
     *
     * @return list<string>
     */
    public static function numbersToDial(?Volunteer $volunteer): array
    {
        $phoneNumber = $volunteer?->phoneNumber;
        if (!is_string($phoneNumber) || $phoneNumber === ''
            || $phoneNumber === SpecialPhoneNumber::VOICE_MAIL || $phoneNumber === SpecialPhoneNumber::UNKNOWN) {
            return [];
        }

        return array_values(array_filter(explode(',', $phoneNumber), fn (string $number) => $number !== ''));
    }

    public static function lockKey(int|string $serviceBodyId): string
    {
        return "helpline-dial:{$serviceBodyId}";
    }

    public static function claimsKey(int|string $serviceBodyId): string
    {
        return "helpline-dial-claims:{$serviceBodyId}";
    }

    /** @param iterable<string> $homes */
    private function releaseCalled(int|string $serviceBodyId, string $called, iterable $homes, bool $exact = false): void
    {
        try {
            $claims = $this->read($serviceBodyId);
            foreach ($claims as $index => $claim) {
                $matches = $exact
                    ? $claim['number'] === $called
                    : PhoneNumbers::same($claim['number'], $called, $homes);
                if ($matches) {
                    unset($claims[$index]);
                    $this->write($serviceBodyId, array_values($claims));
                    Log::debug("Released the claim on volunteer {$claim['number']} for service body {$serviceBodyId}");
                    return;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Could not release the claim on {$called} for service body {$serviceBodyId}: " . $e->getMessage());
        }
    }

    /**
     * The claims that have not expired.
     *
     * @return list<array{number: string, until: int}>
     */
    private function read(int|string $serviceBodyId): array
    {
        try {
            $stored = Cache::get(self::claimsKey($serviceBodyId));
        } catch (\Throwable $e) {
            Log::warning("Could not read volunteer claims for service body {$serviceBodyId}, so none count: " . $e->getMessage());
            return [];
        }

        if (!is_array($stored)) {
            return [];
        }

        $now = now()->getTimestamp();

        return array_values(array_filter(
            $stored,
            fn ($claim) => is_array($claim)
                && is_string($claim['number'] ?? null)
                && is_int($claim['until'] ?? null)
                && $claim['until'] > $now,
        ));
    }

    /** @param list<array{number: string, until: int}> $claims */
    private function write(int|string $serviceBodyId, array $claims): void
    {
        if ($claims === []) {
            Cache::forget(self::claimsKey($serviceBodyId));
            return;
        }

        $seconds = max(array_column($claims, 'until')) - now()->getTimestamp();
        Cache::put(self::claimsKey($serviceBodyId), $claims, max(1, $seconds));
    }
}
