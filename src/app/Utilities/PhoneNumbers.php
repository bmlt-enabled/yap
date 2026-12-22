<?php

namespace App\Utilities;

/**
 * Compares a volunteer's number as an admin typed it ("(555) 111-0000",
 * "07700 900123", "+1 555 111 0000", "555-111-0000 x12") with a number as
 * Twilio reports it on a call, which is E.164 ("+15551110000").
 */
class PhoneNumbers
{
    /** A number with fewer digits than this is never matched by its last digits. */
    private const MIN_NATIONAL_DIGITS = 7;

    /** E.164 country codes are one to three digits. */
    private const MAX_COUNTRY_CODE_DIGITS = 3;

    /** The country code an E.164 number starts with: the one- and two-digit codes, else three digits. */
    private const COUNTRY_CODE = '/^(?:[17]|2[07]|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|[2-9]\d{2})/';

    /**
     * Whether $configured and the E.164 number $e164 are the same phone.
     *
     * Only the number itself is compared: an extension after it ("x12",
     * "ext. 12", ",,12") is dropped.
     *
     * A configured number written with its country code ("+44 7700 900123",
     * "0044 7700 900123") must match exactly. One written in national format
     * carries no country code: Twilio dials it in the country of the number
     * the call comes from. So it matches an E.164 number that is a country
     * code followed by its digits (once the trunk prefix, a leading 0, is
     * dropped), where that country code is one of $homes': the E.164 numbers
     * at the other end of the call. With no usable home number, any country
     * code is accepted.
     *
     * @param iterable<string> $homes
     */
    public static function same(?string $configured, ?string $e164, iterable $homes = []): bool
    {
        if ($configured === null || $e164 === null) {
            return false;
        }

        $theirs = self::digits($e164);
        if ($theirs === '') {
            return false;
        }

        $configured = self::withoutExtension($configured);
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
        if ($ours === $theirs) {
            return true;
        }
        if (!str_ends_with($theirs, $ours)) {
            return false;
        }

        $countryCode = substr($theirs, 0, strlen($theirs) - strlen($ours));
        if (strlen($countryCode) > self::MAX_COUNTRY_CODE_DIGITS) {
            return false;
        }

        $known = false;
        foreach ($homes as $home) {
            $home = self::digits((string) $home);
            // Not a phone number: a client identity, or yap's 0000000000 for unknown.
            if ($home === '' || str_starts_with($home, '0')) {
                continue;
            }
            $known = true;
            if (str_starts_with($home, $countryCode)) {
                return true;
            }
        }

        return !$known;
    }

    /**
     * Whether $configured is any of the numbers on calls in $busy: each E.164
     * number mapped to the numbers at the other end of its calls
     * (TwilioService::busyNumbers()).
     *
     * A key may also be a number as an admin typed it: one another call has
     * claimed (#540). So each pair is compared both ways, and a claim on
     * "555-111-0000" matches the same volunteer listed as "+1 555 111 0000".
     * For a key Twilio reported, which is E.164, the second way only adds an
     * exact match.
     *
     * @param iterable<string, list<string>> $busy
     */
    public static function isAnyOf(?string $configured, iterable $busy): bool
    {
        foreach ($busy as $number => $otherEnds) {
            if (self::same($configured, (string) $number, $otherEnds)
                || self::same((string) $number, $configured, $otherEnds)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $a and $b, both as an admin typed them, are the same phone
     * ("(555) 111-0000" and "+1 555 111 0000"). $homes is as for same(): the
     * number they are dialed from decides the country of one in national format.
     *
     * @param iterable<string> $homes
     */
    public static function sameConfigured(?string $a, ?string $b, iterable $homes = []): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        if (trim($a) === trim($b)) {
            return trim($a) !== '';
        }

        [$aNumber, $aInternational] = self::parse($a);
        [$bNumber, $bInternational] = self::parse($b);
        if ($aNumber === '' || $bNumber === '') {
            return false;
        }
        if ($aNumber === $bNumber) {
            // The same digits with a "+" and without: the one without is only
            // the same phone if it starts with the country code it is dialed
            // in. "(475) 234-5678" on a US helpline is not "+47 52 34 56 78".
            return $aInternational === $bInternational || self::startsWithHomeCountry($aNumber, $homes);
        }

        return (!$aInternational && self::same($aNumber, '+' . $bNumber, $homes))
            || (!$bInternational && self::same($bNumber, '+' . $aNumber, $homes));
    }

    /**
     * Whether $digits start with the country code of one of $homes, or there
     * is no usable home to tell by.
     *
     * @param iterable<string> $homes
     */
    private static function startsWithHomeCountry(string $digits, iterable $homes): bool
    {
        $known = false;
        foreach ($homes as $home) {
            $home = self::digits((string) $home);
            if (preg_match(self::COUNTRY_CODE, $home, $match) !== 1) {
                continue;
            }
            $known = true;
            if (str_starts_with($digits, $match[0])) {
                return true;
            }
        }

        return !$known;
    }

    /**
     * The digits of a number as an admin typed it, without its extension, "+",
     * "00" or trunk prefix, and whether it was written with its country code.
     *
     * @return array{string, bool}
     */
    private static function parse(string $configured): array
    {
        $number = self::withoutExtension($configured);
        $digits = self::digits($number);
        if (str_starts_with($number, '+')) {
            return [$digits, true];
        }
        if (str_starts_with($digits, '00')) {
            return [substr($digits, 2), true];
        }

        return [ltrim($digits, '0'), false];
    }

    /** The number, up to the first character that is not a digit or its punctuation. */
    public static function withoutExtension(string $number): string
    {
        preg_match('/^[\s+\d().\-\/]*/', trim($number), $match);

        return trim($match[0]);
    }

    private static function digits(string $number): string
    {
        return (string) preg_replace('/\D/', '', $number);
    }
}
