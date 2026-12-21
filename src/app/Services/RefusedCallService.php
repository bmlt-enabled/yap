<?php

namespace App\Services;

use App\Constants\AlertId;
use App\Models\Alert;
use App\Utilities\PhoneNumbers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Twilio\Exceptions\TwilioException;

/**
 * Volunteer calls Twilio refused to place (#1276): the account may not call
 * that number, that country, or anyone at all. No call exists, so nothing but
 * the REST error says so. Each is kept in the alerts table for System Health
 * and the dashboard: one row per number and error, updated on each repeat.
 *
 * An alert ends when Twilio next accepts a call to that number, or once it
 * has not happened again for RETENTION_DAYS (the volunteer was removed).
 *
 * Nothing here may stop a call: a database error is logged and dialing goes on.
 */
class RefusedCallService
{
    public const RETENTION_DAYS = 30;

    /** How many numbers a summary names, as a blocked account refuses them all. */
    public const NAMED = 5;

    /** Twilio refused to call $number. */
    public function refused(string $number, TwilioException $e): void
    {
        try {
            DB::transaction(function () use ($number, $e) {
                // Expired ones are over: their numbers aren't kept.
                $this->rows()->where('timestamp', '<', self::oldest())->delete();

                $code = (int) $e->getCode();
                $same = null;
                foreach ($this->rows()->lockForUpdate()->get() as $alert) {
                    $payload = self::payload($alert);
                    // Without a code (a network error), the message tells errors apart.
                    if ($payload['number'] === $number && $payload['code'] === $code
                        && ($code !== 0 || $payload['message'] === $e->getMessage())) {
                        $same = $alert;
                        break;
                    }
                }

                $count = $same === null ? 1 : self::payload($same)['count'] + 1;
                $alert = $same ?? new Alert();
                $alert->alert_id = AlertId::TWILIO_CALL_REFUSED;
                $alert->timestamp = Carbon::now('UTC')->format('Y-m-d H:i:s');
                $alert->payload = json_encode([
                    'number' => $number,
                    'code' => $code,
                    'message' => $e->getMessage(),
                    'count' => $count,
                ], JSON_INVALID_UTF8_SUBSTITUTE);
                $alert->save();
            }, 3);
        } catch (\Throwable $failure) {
            Log::error('Could not record the alert for a call Twilio refused: ' . $failure->getMessage());
        }
    }

    /**
     * Twilio accepted a call to each of $numbers: what it refused before is over.
     *
     * @param list<string> $numbers
     */
    public function accepted(array $numbers): void
    {
        if ($numbers === []) {
            return;
        }

        try {
            $ids = $this->rows()->get()
                ->filter(fn (Alert $alert) => in_array(self::payload($alert)['number'], $numbers, true))
                ->modelKeys();
            if ($ids !== []) {
                Alert::whereKey($ids)->delete();
            }
        } catch (\Throwable $failure) {
            Log::error('Could not clear the alerts for numbers Twilio accepts again: ' . $failure->getMessage());
        }
    }

    /**
     * What System Health says, latest first, or null when Twilio refuses
     * nothing. /api/v1/upgrade answers without a login, so a volunteer is named
     * by the last four digits only, and the numbers in Twilio's own message
     * are left out.
     */
    public function summary(): ?string
    {
        try {
            $alerts = $this->rows()
                ->where('timestamp', '>=', self::oldest())
                ->orderByDesc('timestamp')
                ->orderByDesc('id')
                ->get();
        } catch (\Throwable $failure) {
            Log::error('Could not read the alerts for calls Twilio refused: ' . $failure->getMessage());
            return null;
        }

        if ($alerts->isEmpty()) {
            return null;
        }

        $lines = $alerts->take(self::NAMED)->map(function (Alert $alert) {
            $refusal = self::payload($alert);
            $error = self::withoutNumbers($refusal['message'], $refusal['number']);

            return sprintf(
                'Twilio refused calls to volunteer %s: %s (%s, last %s UTC).',
                self::masked($refusal['number']),
                $refusal['code'] === 0 ? $error : "{$refusal['code']} {$error}",
                $refusal['count'] === 1 ? 'once' : "{$refusal['count']} times",
                substr((string) $alert->timestamp, 0, 16),
            );
        });
        if ($alerts->count() > self::NAMED) {
            $lines->push(sprintf('And %d more.', $alerts->count() - self::NAMED));
        }

        return $lines->join(' ');
    }

    /** "number ending in 2222" */
    public static function masked(string $number): string
    {
        $digits = (string) preg_replace('/\D/', '', PhoneNumbers::withoutExtension($number));

        return strlen($digits) > 4 ? 'number ending in ' . substr($digits, -4) : 'number';
    }

    /**
     * $message without $number as it was dialed, however it was typed, nor
     * anything else that could be a phone number: seven digits or more with
     * no letter between them.
     */
    private static function withoutNumbers(string $message, string $number): string
    {
        if ($number !== '') {
            $message = str_replace($number, '[number]', $message);
        }

        return rtrim((string) preg_replace('/[+(]*\p{Nd}(?:[^\p{L}\p{N}]{0,5}\p{Nd}){6,}/u', '[number]', $message), '. ');
    }

    private static function oldest(): string
    {
        return Carbon::now('UTC')->subDays(self::RETENTION_DAYS)->format('Y-m-d H:i:s');
    }

    private function rows()
    {
        return Alert::where('alert_id', AlertId::TWILIO_CALL_REFUSED);
    }

    /** @return array{number: string, code: int, message: string, count: int} */
    private static function payload(Alert $alert): array
    {
        $payload = json_decode((string) $alert->payload, true);

        return [
            'number' => (string) ($payload['number'] ?? ''),
            'code' => (int) ($payload['code'] ?? 0),
            'message' => (string) ($payload['message'] ?? ''),
            'count' => max(1, (int) ($payload['count'] ?? 1)),
        ];
    }
}
