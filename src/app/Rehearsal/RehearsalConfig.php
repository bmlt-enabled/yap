<?php

namespace App\Rehearsal;

use App\Constants\GeocodingProvider;

/**
 * Everything yap:rehearse needs, read from the environment (REHEARSAL_*), so
 * no number, SID or token ever has to be written down in the repository.
 *
 * The four phone numbers must each be set explicitly and be different. They
 * are the only Twilio numbers the harness reconfigures, with the optional
 * fifth (OPTIONAL_NUMBER_ROLES) when it is set; anything listed in
 * REHEARSAL_PROTECTED_NUMBERS (a live helpline on the same account) is refused
 * outright.
 */
class RehearsalConfig
{
    public const NUMBER_ROLES = [
        'helpline' => 'REHEARSAL_HELPLINE_NUMBER',
        'caller' => 'REHEARSAL_CALLER_NUMBER',
        'volunteerMale' => 'REHEARSAL_VOLUNTEER_MALE_NUMBER',
        'volunteerFemale' => 'REHEARSAL_VOLUNTEER_FEMALE_NUMBER',
    ];

    /**
     * Numbers only some rows need. Unset, those rows are skipped (and the run
     * is not a pass); set, the number is checked, snapshotted, repointed and
     * restored like the four above.
     */
    public const OPTIONAL_NUMBER_ROLES = [
        // concurrent-callers: a second caller, ringing the helpline at the same time as the first.
        'secondCaller' => 'REHEARSAL_SECOND_CALLER_NUMBER',
    ];

    /**
     * @param list<string> $protectedNumbers
     */
    public function __construct(
        public string $baseUrl = '',
        public string $adminUrl = '',
        public string $robotUrl = '',
        public string $robotToken = '',
        public string $robotPollUrl = '',
        public string $accountSid = '',
        public string $authToken = '',
        public string $helpline = '',
        public string $caller = '',
        public string $volunteerMale = '',
        public string $volunteerFemale = '',
        public array $protectedNumbers = [],
        public string $secondCaller = '',
        /** A number the Twilio account may not call, for refused-volunteer. Not ours: never looked up or repointed. */
        public string $blockedNumber = '',
        /** Finger Lakes: must be the one the root server says covers the zip, which "talk <zip>" routes to. */
        public int $serviceBodyId = 1053,
        public string $zip = '14456',
        public string $city = 'Geneva',
        public string $provinceAbbreviation = 'NY',
        public string $province = 'New York',
        public string $smsCity = 'Geneva, NY',
        public ?string $pinLatitude = null,
        public ?string $pinLongitude = null,
        public string $pinTimezone = 'America/New_York',
        public string $adminUsername = '',
        public string $adminPassword = '',
        public string $bmltUsername = '',
        public string $bmltPassword = '',
        public string $mailpitUrl = '',
        public string $voicemailEmail = 'voicemail@rehearsal.invalid',
        public int $callTimeLimit = 240,
        public int $cueTimeout = 45,
        /**
         * Seconds to wait after changing the helpline's webhook before calling
         * it. Twilio can route a call with the number's old settings for a few
         * seconds after an update.
         */
        public int $numberSettleSeconds = 10,
        /** What staging should geocode with: a GeocodingProvider constant. */
        public string $geocodingProvider = GeocodingProvider::DEFAULT,
        public string $bmltGeoApiKey = '',
        /** Other secrets the staging install is given (Google Maps key, ngrok token, the BMLT login), only ever masked. */
        public array $otherSecrets = [],
        /** The reserved ngrok host (NGROK_DOMAIN, a secret in CI), only ever masked. */
        public string $stagingHost = '',
    ) {
    }

    /** The secrets each redactor masks, by variable. */
    public const MASKED_SECRETS = [
        'REHEARSAL_TWILIO_AUTH_TOKEN', 'REHEARSAL_ROBOT_TOKEN', 'REHEARSAL_ADMIN_PASSWORD', 'REHEARSAL_GOOGLE_MAPS_API_KEY',
        'REHEARSAL_BMLT_GEO_API_KEY', 'NGROK_AUTHTOKEN', 'REHEARSAL_BMLT_USERNAME', 'REHEARSAL_BMLT_PASSWORD',
    ];

    /** The shortest secret the redactors mask: a shorter one would also mask ordinary words. */
    public const SHORTEST_MASKED = 6;

    /**
     * Secrets set but too short to mask, by variable name: what they hide
     * can appear in the report as it is.
     *
     * @return list<string>
     */
    public static function unmaskedSecrets(): array
    {
        return array_values(array_filter(
            self::MASKED_SECRETS,
            fn (string $name) => ($value = trim((string) getenv($name))) !== '' && strlen($value) < self::SHORTEST_MASKED,
        ));
    }

    public static function fromEnvironment(): self
    {
        $env = fn (string $name, string $default = ''): string => trim((string) (getenv($name) ?: $default));
        $baseUrl = rtrim($env('REHEARSAL_BASE_URL'), '/');
        $city = $env('REHEARSAL_CITY', 'Geneva');
        $provinceAbbreviation = $env('REHEARSAL_PROVINCE_ABBREVIATION', 'NY');

        return new self(
            baseUrl: $baseUrl,
            adminUrl: rtrim($env('REHEARSAL_ADMIN_URL', $baseUrl), '/'),
            robotUrl: rtrim($env('REHEARSAL_ROBOT_URL', $baseUrl === '' ? '' : $baseUrl . '/__rehearsal/index.php'), '/'),
            robotToken: $env('REHEARSAL_ROBOT_TOKEN'),
            robotPollUrl: rtrim($env('REHEARSAL_ROBOT_POLL_URL'), '/'),
            accountSid: $env('REHEARSAL_TWILIO_ACCOUNT_SID'),
            authToken: $env('REHEARSAL_TWILIO_AUTH_TOKEN'),
            helpline: self::normalize($env('REHEARSAL_HELPLINE_NUMBER')),
            caller: self::normalize($env('REHEARSAL_CALLER_NUMBER')),
            volunteerMale: self::normalize($env('REHEARSAL_VOLUNTEER_MALE_NUMBER')),
            volunteerFemale: self::normalize($env('REHEARSAL_VOLUNTEER_FEMALE_NUMBER')),
            secondCaller: self::normalize($env('REHEARSAL_SECOND_CALLER_NUMBER')),
            blockedNumber: self::normalize($env('REHEARSAL_BLOCKED_NUMBER')),
            // An entry with no digits stays as written, so problems() refuses
            // it instead of it silently protecting nothing.
            protectedNumbers: array_values(array_filter(array_map(
                fn (string $n) => self::normalize($n) ?: trim($n),
                explode(',', $env('REHEARSAL_PROTECTED_NUMBERS')),
            ), fn (string $n) => $n !== '')),
            serviceBodyId: (int) $env('REHEARSAL_SERVICE_BODY_ID', '1053'),
            zip: $env('REHEARSAL_ZIP', '14456'),
            city: $city,
            provinceAbbreviation: $provinceAbbreviation,
            province: $env('REHEARSAL_PROVINCE', 'New York'),
            // The place-name SMS search follows the city and state above
            // unless set on its own.
            smsCity: $env('REHEARSAL_SMS_CITY', "{$city}, {$provinceAbbreviation}"),
            pinLatitude: $env('REHEARSAL_PIN_LATITUDE') ?: null,
            pinLongitude: $env('REHEARSAL_PIN_LONGITUDE') ?: null,
            pinTimezone: $env('REHEARSAL_PIN_TIMEZONE', 'America/New_York'),
            adminUsername: $env('REHEARSAL_ADMIN_USERNAME'),
            adminPassword: $env('REHEARSAL_ADMIN_PASSWORD'),
            bmltUsername: $env('REHEARSAL_BMLT_USERNAME'),
            bmltPassword: $env('REHEARSAL_BMLT_PASSWORD'),
            mailpitUrl: rtrim($env('REHEARSAL_MAILPIT_URL'), '/'),
            voicemailEmail: $env('REHEARSAL_VOICEMAIL_EMAIL', 'voicemail@rehearsal.invalid'),
            callTimeLimit: (int) $env('REHEARSAL_CALL_TIME_LIMIT', '240'),
            cueTimeout: (int) $env('REHEARSAL_CUE_TIMEOUT', '45'),
            // Not $env(): it treats "0", which turns the wait off, as unset.
            numberSettleSeconds: max(0, (int) (is_numeric(getenv('REHEARSAL_NUMBER_SETTLE_SECONDS')) ? getenv('REHEARSAL_NUMBER_SETTLE_SECONDS') : 10)),
            geocodingProvider: strtolower($env('REHEARSAL_GEOCODING_PROVIDER', GeocodingProvider::DEFAULT)),
            bmltGeoApiKey: $env('REHEARSAL_BMLT_GEO_API_KEY'),
            otherSecrets: array_values(array_filter([
                $env('REHEARSAL_GOOGLE_MAPS_API_KEY'),
                $env('NGROK_AUTHTOKEN'),
                $env('REHEARSAL_BMLT_USERNAME'),
                $env('REHEARSAL_BMLT_PASSWORD'),
            ])),
            stagingHost: rtrim((string) preg_replace('#^https?://#i', '', $env('NGROK_DOMAIN')), '/'),
        );
    }

    /** Digits and a leading +, as Twilio reports numbers. */
    public static function normalize(string $number): string
    {
        $number = trim($number);
        if ($number === '') {
            return '';
        }

        return (str_starts_with($number, '+') ? '+' : '') . preg_replace('/\D/', '', $number);
    }

    public static function sameNumber(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && self::normalize($a) !== '' && self::normalize($a) === self::normalize($b);
    }

    /**
     * Every number the rehearsal may change: the four, and each optional one
     * that is set.
     *
     * @return array<string, string> role => number
     */
    public function numbers(): array
    {
        $numbers = [];
        foreach (array_keys(self::NUMBER_ROLES) as $role) {
            $numbers[$role] = $this->$role;
        }
        foreach (array_keys(self::OPTIONAL_NUMBER_ROLES) as $role) {
            if ($this->$role !== '') {
                $numbers[$role] = $this->$role;
            }
        }

        return $numbers;
    }

    /** The role a number plays in the rehearsal, or null when it is not one of ours. */
    public function roleOf(string $number): ?string
    {
        foreach ($this->numbers() as $role => $ours) {
            if (self::sameNumber($ours, $number)) {
                return $role;
            }
        }

        return null;
    }

    /**
     * Why the rehearsal must not start, one line per problem. Empty when it can.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        foreach (self::NUMBER_ROLES + self::OPTIONAL_NUMBER_ROLES as $role => $env) {
            $number = $this->$role;
            if ($number === '' && isset(self::OPTIONAL_NUMBER_ROLES[$role])) {
                continue;
            }
            if ($number === '') {
                $problems[] = "{$env} is not set. Every number the rehearsal uses must be configured explicitly.";
            } elseif (!preg_match('/^\+[1-9]\d{6,14}$/', $number)) {
                $problems[] = "{$env} must be an E.164 number like +15551234567.";
            }
            foreach ($this->protectedNumbers as $protected) {
                if (self::sameNumber($number, $protected)) {
                    $problems[] = "{$env} is listed in REHEARSAL_PROTECTED_NUMBERS; the rehearsal never touches a protected number.";
                }
            }
        }
        if ($this->blockedNumber !== '') {
            if (!preg_match('/^\+[1-9]\d{6,14}$/', $this->blockedNumber)) {
                $problems[] = 'REHEARSAL_BLOCKED_NUMBER must be an E.164 number like +15551234567.';
            }
            foreach ([...array_values($this->numbers()), ...$this->protectedNumbers] as $other) {
                if (self::sameNumber($this->blockedNumber, $other)) {
                    $problems[] = 'REHEARSAL_BLOCKED_NUMBER must be a number Twilio refuses to call, not one of the rehearsal\'s own or protected numbers.';
                    break;
                }
            }
        }
        // An entry in any other form would match nothing and protect nothing,
        // silently. Named by position: the list is a secret.
        foreach ($this->protectedNumbers as $i => $protected) {
            if (!preg_match('/^\+[1-9]\d{6,14}$/', self::normalize($protected))) {
                $problems[] = sprintf(
                    'Entry %d of REHEARSAL_PROTECTED_NUMBERS is not an E.164 number like +15551234567, so it would protect nothing. Write each number as + and the country code, separated by commas.',
                    $i + 1,
                );
            }
        }
        $set = array_filter($this->numbers());
        if (count($set) !== count(array_unique($set))) {
            $problems[] = 'The helpline, caller and two volunteer numbers (and the second caller, when set) must all be different.';
        }

        foreach ([
            'REHEARSAL_BASE_URL' => $this->baseUrl,
            'REHEARSAL_ROBOT_TOKEN' => $this->robotToken,
            'REHEARSAL_TWILIO_ACCOUNT_SID' => $this->accountSid,
            'REHEARSAL_TWILIO_AUTH_TOKEN' => $this->authToken,
            'REHEARSAL_ADMIN_USERNAME' => $this->adminUsername,
            'REHEARSAL_ADMIN_PASSWORD' => $this->adminPassword,
        ] as $env => $value) {
            if ($value === '') {
                $problems[] = "{$env} is not set.";
            }
        }
        if ($this->baseUrl !== '' && !str_starts_with($this->baseUrl, 'https://')) {
            $problems[] = 'REHEARSAL_BASE_URL must be the public https:// URL Twilio reaches the staging install on (the ngrok URL).';
        }
        if (!GeocodingProvider::isKnown($this->geocodingProvider)) {
            $problems[] = sprintf('REHEARSAL_GEOCODING_PROVIDER must be %s or %s.', GeocodingProvider::GOOGLE, GeocodingProvider::BMLT_GEO);
        } elseif ($this->geocodingProvider === GeocodingProvider::BMLT_GEO && $this->bmltGeoApiKey === '') {
            $problems[] = 'REHEARSAL_BMLT_GEO_API_KEY is not set, and REHEARSAL_GEOCODING_PROVIDER is bmlt_geo.';
        }

        return $problems;
    }

    /** The geocoding provider for the report, and what a pinned location keeps from it. */
    public function geocodingSummary(): string
    {
        return GeocodingProvider::label($this->geocodingProvider)
            . ($this->locationOverrides() === [] ? '' : ', except zip code searches and time zones, which REHEARSAL_PIN_LATITUDE/LONGITUDE pin: those never reached it');
    }

    /**
     * override_* parameters that pin the zip code to coordinates and a time
     * zone, for a run without a Google Maps key. Empty (real geocoding) unless
     * REHEARSAL_PIN_LATITUDE/LONGITUDE are set.
     *
     * @return array<string, mixed>
     */
    public function locationOverrides(?string $location = null): array
    {
        if ($this->pinLatitude === null || $this->pinLongitude === null) {
            return [];
        }

        return [
            'override_custom_geocoding' => [[
                'location' => $location ?? $this->zip,
                'latitude' => $this->pinLatitude,
                'longitude' => $this->pinLongitude,
            ]],
            'override_timezone_default' => ['timeZoneId' => $this->pinTimezone],
        ];
    }
}
