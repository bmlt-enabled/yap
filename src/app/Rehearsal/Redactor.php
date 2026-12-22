<?php

namespace App\Rehearsal;

/**
 * Keeps phone numbers and credentials out of what the rehearsal prints and
 * writes: each of its own numbers becomes its role ("[helpline]"), any other
 * phone number becomes "[other number]", and the account
 * SID and every secret the staging install is given (auth token, robot
 * token, passwords, Google Maps and BMLT Geo keys, ngrok token) are masked, as is the
 * reserved ngrok host (NGROK_DOMAIN). A secret shorter than
 * RehearsalConfig::SHORTEST_MASKED characters is not: yap:rehearse says so.
 */
class Redactor
{
    /** @var array<string, string> */
    private array $replacements = [];

    public function __construct(RehearsalConfig $config)
    {
        foreach ($config->numbers() + ['blockedNumber' => $config->blockedNumber] as $role => $number) {
            if ($number === '') {
                continue;
            }
            $label = "[{$role}]";
            $digits = ltrim($number, '+');
            $this->replacements[$number] = $label;
            $this->replacements[urlencode($number)] = $label;
            $this->replacements[$digits] = $label;
            // US numbers are often spelled without the country code.
            if (str_starts_with($digits, '1') && strlen($digits) === 11) {
                $this->replacements[substr($digits, 1)] = $label;
            }
        }
        foreach ([$config->authToken, $config->robotToken, $config->adminPassword, $config->bmltPassword, $config->bmltGeoApiKey, ...$config->otherSecrets] as $secret) {
            if (strlen($secret) >= RehearsalConfig::SHORTEST_MASKED) {
                $this->replacements[$secret] = '[secret]';
            }
        }
        if ($config->stagingHost !== '') {
            $this->replacements[$config->stagingHost] = '[staging host]';
        }
        if ($config->accountSid !== '') {
            $this->replacements[$config->accountSid] = 'AC[account]';
        }
        // Longest first, so a number is replaced before its own suffix.
        uksort($this->replacements, fn ($a, $b) => strlen($b) <=> strlen($a));
    }

    /**
     * Any other phone number, such as a live helpline on the same account
     * that System Health's Twilio checks name: E.164 (+ and 8 to 15 digits),
     * a bare US number (10 digits starting 2-9, or 11 starting 1), or one
     * written with separators, or URL-encoded (%2B and the digits, as yap
     * writes a caller's number into callback URLs that Apache logs). Not part
     * of a longer word or number, so SIDs (CA…), conference names
     * (1006_1234567_1797634000) and Unix times stay.
     */
    private const OTHER_NUMBERS = [
        '/%2B\d{8,15}(?![\w])/i',
        '/(?<![\w+])\+\d{8,15}(?![\w])/',
        '/(?<![\w.+])1?[2-9]\d{2}[2-9]\d{6}(?![\w])/',
        '/(?<![\w+])(?:\+?1[\s.-]?)?\(?[2-9]\d{2}\)?[\s.-]\d{3}[\s.-]\d{4}(?![\w])/',
    ];

    public function redact(string $text): string
    {
        return (string) preg_replace(self::OTHER_NUMBERS, '[other number]', strtr($text, $this->replacements));
    }
}
