<?php

namespace App\Services;

use App\Constants\SpecialPhoneNumber;
use App\Constants\TwilioCallStatus;
use App\Structures\Volunteer;
use App\Utilities\PhoneNumbers;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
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
 * Each dial gets an id, carried on its legs' status callback URL, so a leg
 * releases the claim its own dial made and not another caller's claim on the
 * same volunteer.
 *
 * The lock and the claims live in the session block store
 * (SESSION_BLOCK_STORE, the default cache store when unset), the store that
 * already has to be shared when several web servers answer one helpline.
 *
 * Everything here fails open: if the cache cannot lock or hold claims, calls
 * are routed as they were before, because routing must never stop a call.
 * Without the lock yap neither claims nor releases, so two webhooks never
 * write the claim list at once; claims already held expire on their own.
 */
class VolunteerClaimService
{
    /** How long a lock is held at most, if whoever holds it never lets go. */
    public const LOCK_SECONDS = 10;

    /** How long to wait for another call to finish choosing. */
    public const LOCK_WAIT_SECONDS = 5;

    /** Added to the call's ring timeout: how long a claim outlives its last ring. */
    public const GRACE_SECONDS = 30;

    /** How long a callback is remembered: well past Twilio's last retry of it. */
    public const SEEN_SECONDS = 3600;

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
     * $choose runs anyway, told so by its argument: it must then not claim.
     *
     * @template T
     * @param callable(bool $locked): T $choose
     * @return T
     */
    public function whileChoosing(int|string $serviceBodyId, callable $choose): mixed
    {
        $lock = null;
        try {
            $candidate = $this->store()->getStore()->lock(self::lockKey($serviceBodyId), self::LOCK_SECONDS);
            $candidate->block(self::LOCK_WAIT_SECONDS);
            $lock = $candidate;
        } catch (\Throwable $e) {
            Log::warning("Could not lock choosing a volunteer for service body {$serviceBodyId}, so it goes ahead without the lock: " . $e->getMessage());
        }

        try {
            return $choose($lock !== null);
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
            // Matched as the busy list is, by the number alone: PhoneNumbers::same()
            // reads these keys as E.164, where an extension's digits would not match.
            $number = PhoneNumbers::withoutExtension($claim['number']);
            if ($number !== '') {
                $numbers[$number] = [];
            }
        }

        return $numbers;
    }

    /** A new id for one dial's claims, to put on its legs' status callbacks. */
    public static function newDialId(): string
    {
        return Str::random(16);
    }

    /**
     * Claim $numbers for $seconds plus the grace period, as dial $dialId. A
     * number claimed twice (every volunteer was busy and the strategy dials
     * anyway) holds two claims, and each leg's final status releases its own.
     * Call it only holding the lock (whileChoosing() with $locked true).
     *
     * @param list<string> $numbers
     */
    public function claim(int|string $serviceBodyId, array $numbers, int $seconds, ?string $dialId = null): void
    {
        if ($numbers === []) {
            return;
        }

        try {
            $until = now()->getTimestamp() + max(0, $seconds) + self::GRACE_SECONDS;
            $claims = $this->read($serviceBodyId);
            foreach ($numbers as $number) {
                $claims[] = ['number' => $number, 'until' => $until, 'dial' => $dialId];
            }
            $this->write($serviceBodyId, $claims);
        } catch (\Throwable $e) {
            Log::warning("Could not claim volunteer(s) " . implode(', ', $numbers) . " for service body {$serviceBodyId}: " . $e->getMessage());
        }
    }

    /**
     * Release dial $dialId's claim on each of $numbers, as yap claimed them:
     * for a volunteer yap chose and then did not dial (the caller hung up).
     * Takes the lock, as claim() runs under it.
     *
     * @param list<string> $numbers
     */
    public function release(int|string $serviceBodyId, array $numbers, ?string $dialId = null): void
    {
        if ($numbers === []) {
            return;
        }

        $this->whileLocked($serviceBodyId, 'release unused claims', function () use ($serviceBodyId, $numbers, $dialId) {
            foreach ($numbers as $number) {
                $this->releaseCalled($serviceBodyId, $number, [], $dialId, exact: true);
            }
        });
    }

    /**
     * A volunteer joined the caller dial $dialId rang them for: release every
     * claim that dial made. The volunteer who joined is on a call now, which
     * Twilio's in-progress list reports; the others a blast rang are free for
     * the next caller, though their phones may ring on until the leg rings out.
     * Takes the lock, as claim() runs under it.
     */
    public function dialAnswered(int|string $serviceBodyId, string $dialId): void
    {
        $this->whileLocked($serviceBodyId, "release answered dial {$dialId}", function () use ($serviceBodyId, $dialId) {
            try {
                $claims = $this->read($serviceBodyId);
                $left = array_values(array_filter($claims, fn (array $claim) => $claim['dial'] !== $dialId));
                if (count($left) !== count($claims)) {
                    $this->write($serviceBodyId, $left);
                    Log::debug("Released the claims of answered dial {$dialId} for service body {$serviceBodyId}");
                }
            } catch (\Throwable $e) {
                Log::warning("Could not release the claims of answered dial {$dialId} for service body {$serviceBodyId}: " . $e->getMessage());
            }
        });
    }

    /**
     * A volunteer leg ended: release the claim its dial ($dialId) made on the
     * volunteer it called. $called is the number as Twilio reports it
     * (E.164), and $homes the numbers the leg came from, so a volunteer typed
     * in national format is compared in the country Twilio dialed them in
     * (PhoneNumbers::same()). A leg without a dial id (dialed before dial ids
     * existed) releases only a claim made without one, never another dial's.
     * Takes the lock, as claim() runs under it.
     *
     * @param iterable<string> $homes
     */
    public function legEnded(int|string $serviceBodyId, ?string $called, iterable $homes = [], ?string $dialId = null): void
    {
        if ($called === null || $called === '') {
            return;
        }

        $this->whileLocked($serviceBodyId, "release the claim on {$called}", fn () => $this->releaseCalled($serviceBodyId, $called, $homes, $dialId));
    }

    /**
     * Run $change, which writes the claim list, only holding the lock: an
     * unlocked write could undo another webhook's. Without the lock the
     * claims are left as they are, and expire on their own.
     */
    private function whileLocked(int|string $serviceBodyId, string $what, callable $change): void
    {
        $this->whileChoosing($serviceBodyId, function (bool $locked) use ($serviceBodyId, $what, $change) {
            if (!$locked) {
                Log::warning("Did not {$what} for service body {$serviceBodyId} without the lock; claims expire on their own.");
                return;
            }
            $change();
        });
    }

    /**
     * Whether to act on a callback that moves a call on: true the first time it
     * is asked about $callback, false after that. Twilio can deliver a callback
     * more than once, and acting on each would dial and text volunteers again,
     * or give up on ones still ringing (#1331).
     *
     * One short list per service body, under its lock, like the claims. It
     * fails open: with no lock or cache, the answer is true.
     *
     * @param string $callback conferenceStarted() or legFinished()
     */
    public function actOnce(int|string $serviceBodyId, string $callback): bool
    {
        return $this->whileChoosing($serviceBodyId, function (bool $locked) use ($serviceBodyId, $callback): bool {
            try {
                $seen = $this->readSeen($serviceBodyId);
                if (isset($seen[$callback])) {
                    return false;
                }
                if ($locked) {
                    $seen[$callback] = now()->getTimestamp() + self::SEEN_SECONDS;
                    $this->store()->put(self::seenKey($serviceBodyId), $seen, self::SEEN_SECONDS);
                }
            } catch (\Throwable $e) {
                Log::warning("Could not record the callback {$callback}: " . $e->getMessage());
            }

            return true;
        });
    }

    /**
     * Forget actOnce() for $callback: acting on it reached nobody, so if Twilio
     * delivers it again, that one should be acted on.
     */
    public function notActedOn(int|string $serviceBodyId, string $callback): void
    {
        $this->whileLocked($serviceBodyId, "forget the callback {$callback}", function () use ($serviceBodyId, $callback) {
            try {
                $seen = $this->readSeen($serviceBodyId);
                unset($seen[$callback]);
                $this->store()->put(self::seenKey($serviceBodyId), $seen, self::SEEN_SECONDS);
            } catch (\Throwable $e) {
                Log::warning("Could not forget the callback {$callback}: " . $e->getMessage());
            }
        });
    }

    /** The callback that starts the dialer: the first one of a caller's conference. */
    public static function conferenceStarted(string $conferenceSid): string
    {
        return "conference:{$conferenceSid}";
    }

    /** A volunteer leg's final status. The legs of a blast share a dial id, so it goes by the leg's own CallSid. */
    public static function legFinished(string $callSid): string
    {
        return "leg:{$callSid}";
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

    public static function seenKey(int|string $serviceBodyId): string
    {
        return "helpline-dial-callbacks:{$serviceBodyId}";
    }

    /** @return array<string, int> callback => when to forget it */
    private function readSeen(int|string $serviceBodyId): array
    {
        $stored = $this->store()->get(self::seenKey($serviceBodyId));
        $now = now()->getTimestamp();

        return array_filter(is_array($stored) ? $stored : [], fn ($until) => is_int($until) && $until > $now);
    }

    /** @param iterable<string> $homes */
    private function releaseCalled(int|string $serviceBodyId, string $called, iterable $homes, ?string $dialId, bool $exact = false): void
    {
        try {
            $claims = $this->read($serviceBodyId);
            foreach ($claims as $index => $claim) {
                if ($claim['dial'] !== $dialId) {
                    continue;
                }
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
     * @return list<array{number: string, until: int, dial: ?string}>
     */
    private function read(int|string $serviceBodyId): array
    {
        try {
            $stored = $this->store()->get(self::claimsKey($serviceBodyId));
        } catch (\Throwable $e) {
            Log::warning("Could not read volunteer claims for service body {$serviceBodyId}, so none count: " . $e->getMessage());
            return [];
        }

        if (!is_array($stored)) {
            return [];
        }

        $now = now()->getTimestamp();

        $claims = [];
        foreach ($stored as $claim) {
            if (is_array($claim)
                && is_string($claim['number'] ?? null)
                && is_int($claim['until'] ?? null)
                && $claim['until'] > $now) {
                $dial = $claim['dial'] ?? null;
                $claims[] = ['number' => $claim['number'], 'until' => $claim['until'], 'dial' => is_string($dial) ? $dial : null];
            }
        }

        return $claims;
    }

    /** @param list<array{number: string, until: int, dial: ?string}> $claims */
    private function write(int|string $serviceBodyId, array $claims): void
    {
        if ($claims === []) {
            $this->store()->forget(self::claimsKey($serviceBodyId));
            return;
        }

        $seconds = max(array_column($claims, 'until')) - now()->getTimestamp();
        $this->store()->put(self::claimsKey($serviceBodyId), $claims, max(1, $seconds));
    }

    /**
     * The session block store (SESSION_BLOCK_STORE), or the default cache
     * store when it is unset: the store StartSession locks calls in, which
     * multi-server installs already share.
     */
    private function store(): Repository
    {
        return Cache::store(config('session.block_store'));
    }
}
