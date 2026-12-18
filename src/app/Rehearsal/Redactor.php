<?php

namespace App\Rehearsal;

/**
 * Keeps the rehearsal's phone numbers and credentials out of what it prints
 * and writes: each number becomes its role ("[helpline]"), and the account
 * SID and every secret the staging install is given (auth token, robot
 * token, passwords, Google Maps key, ngrok token) are masked.
 */
class Redactor
{
    /** @var array<string, string> */
    private array $replacements = [];

    public function __construct(RehearsalConfig $config)
    {
        foreach ($config->numbers() as $role => $number) {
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
        foreach ([$config->authToken, $config->robotToken, $config->adminPassword, $config->bmltPassword, ...$config->otherSecrets] as $secret) {
            if (strlen($secret) >= 6) {
                $this->replacements[$secret] = '[secret]';
            }
        }
        if ($config->accountSid !== '') {
            $this->replacements[$config->accountSid] = 'AC[account]';
        }
        // Longest first, so a number is replaced before its own suffix.
        uksort($this->replacements, fn ($a, $b) => strlen($b) <=> strlen($a));
    }

    public function redact(string $text): string
    {
        return strtr($text, $this->replacements);
    }
}
