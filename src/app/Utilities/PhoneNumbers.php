<?php

namespace App\Utilities;

/**
 * Compares a volunteer's number as an admin typed it ("(555) 111-0000",
 * "07700 900123", "+1 555 111 0000") with a number as Twilio reports it on a
 * call, which is E.164 ("+15551110000").
 */
class PhoneNumbers
{
    /** A number with fewer digits than this is never matched by its last digits. */
    private const MIN_NATIONAL_DIGITS = 7;

    /**
     * Whether $configured and the E.164 number $e164 are the same phone.
     *
     * A configured number written with its country code ("+44 7700 900123",
     * "0044 7700 900123") must match exactly. One written in national format
     * carries no country code: Twilio dials it in the account's country, so it
     * matches an E.164 number that ends with its digits, once the trunk prefix
     * (a leading 0) is dropped.
     */
    public static function same(?string $configured, ?string $e164): bool
    {
        if ($configured === null || $e164 === null) {
            return false;
        }

        $theirs = self::digits($e164);
        if ($theirs === '') {
            return false;
        }

        $configured = trim($configured);
        $ours = self::digits($configured);
        if (str_starts_with($configured, '+')) {
            return $ours === $theirs;
        }
        if (str_starts_with($ours, '00')) {
            return substr($ours, 2) === $theirs;
        }

        $ours = ltrim($ours, '0');
        if (strlen($ours) < self::MIN_NATIONAL_DIGITS) {
            return false;
        }

        return $ours === $theirs || str_ends_with($theirs, $ours);
    }

    /**
     * Whether $configured is any of the E.164 numbers in $e164Numbers.
     *
     * @param iterable<string> $e164Numbers
     */
    public static function isAnyOf(?string $configured, iterable $e164Numbers): bool
    {
        foreach ($e164Numbers as $number) {
            if (self::same($configured, $number)) {
                return true;
            }
        }

        return false;
    }

    private static function digits(string $number): string
    {
        return (string) preg_replace('/\D/', '', $number);
    }
}
