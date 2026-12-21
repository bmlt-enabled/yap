<?php

namespace App\Rehearsal\Scenarios;

/**
 * The rehearsal's scenarios, in run order, and the rows of the release
 * rehearsal checklist (bmlt-enabled/yap#1685, section 2) each one covers.
 * The admin scenarios run last: they look at what the call scenarios left.
 */
class RehearsalRegistry
{
    /**
     * Section 2 of the rehearsal ticket, one entry per checklist row, after
     * the install every row stands on.
     *
     * @var array<string, array{0: string, 1: list<string>}> row id => [checklist text, scenarios]
     */
    public const ROWS = [
        'install' => ['Install: the release zip boots and creates (or upgrades) its schema on the first request', ['install']],
        'meeting-search' => ['Meeting search by zip, by city voice input and by province; result count and format', ['meeting-search', 'voice-location-search']],
        'sms-meeting-search' => ['Meeting search by SMS, with and without a location keyword', ['sms-meeting-search']],
        'language-selector' => ['Language selector → second language end to end', ['language-selector']],
        'helpline-answer' => ['Helpline: volunteer 1 answers and presses 1; the caller and volunteer are connected', ['helpline-volunteer']],
        'helpline-rollover' => ['Helpline: volunteer 1 rejects or doesn\'t answer → volunteer 2 dialed (linear, random, blasting)', ['helpline-rollover', 'call-blasting']],
        'gender-routing' => ['Gender routing: press 2 → female volunteer', ['gender-routing']],
        'voicemail' => ['No volunteer answers → voicemail → email (playable attachment) and SMS (link plays through /media)', ['voicemail-notifications']],
        'caller-hangup' => ['Caller hangs up while the volunteer is on "press 1": the volunteer hears the hang-up message (#1644)', ['caller-hangup-before-accept']],
        'dialback' => ['Dialback with a PIN from a previous call', ['dialback']],
        'readings' => ['JFT and SPAD by phone', ['readings']],
        'custom-extension' => ['Custom extension', ['custom-extensions']],
        'blocklist' => ['Blocklisted number rejected', ['blocklist']],
        'admin-voicemail-reports-health' => ['Admin: Play and delete a voicemail; reports show every call above; System Health is all green', ['admin-voicemail', 'admin-reports', 'system-health']],
        'admin-logins' => ['Admin: BMLT login, local login, a service-body admin\'s restricted view', ['admin-logins']],
        'admin-ui' => ['Admin UI in a browser: sign-in, reports and System Health render', ['admin-ui']],
        // Added after the ticket's rows, so their numbers stay as in #1685.
        'concurrent-callers' => ['Helpline: two callers at once; volunteer 1 is on the first call, so yap skips it for the second, which goes straight to volunteer 2, and the calls stay separate', ['concurrent-callers']],
        'simultaneous-callers' => ['Helpline: two callers press 1 at the same moment (#540); yap dials each volunteer once, not volunteer 1 for both, and the calls stay separate', ['simultaneous-callers']],
        'refused-volunteer' => ['Helpline: Twilio refuses to call volunteer 1 (#1276); the caller reaches volunteer 2 and System Health shows the alert', ['refused-volunteer']],
    ];

    /**
     * The rows to repeat for another geocoding provider (--geocoding-rows):
     * meeting search by zip, spoken city and province; by text, including
     * "talk <zip>", which finds the helpline that covers a location; and System
     * Health, which tests the provider and its key. Whole rows, because one
     * only partly run is not a pass: voicemail is here to give System Health's
     * row the voicemail it plays.
     */
    public const GEOCODING_ROWS = ['meeting-search', 'sms-meeting-search', 'voicemail', 'admin-voicemail-reports-health'];

    /**
     * Every scenario of the geocoding rows. Not resolve()d by row id:
     * "meeting-search" is also a scenario, which wins there.
     *
     * @return list<string>
     */
    public static function geocodingScenarios(): array
    {
        return array_merge(...array_map(fn (string $row) => self::ROWS[$row][1], self::GEOCODING_ROWS));
    }

    /** @return array<string, RehearsalScenario> name => scenario, in run order */
    public static function all(): array
    {
        $scenarios = [];
        foreach ([
            new InstallRehearsal(),
            new MeetingSearchRehearsal(),
            new VoiceLocationSearchRehearsal(),
            new SmsMeetingSearchRehearsal(),
            new LanguageSelectorRehearsal(),
            new ReadingsRehearsal(),
            new CustomExtensionsRehearsal(),
            new BlocklistRehearsal(),
            new HelplineVolunteerRehearsal(),
            new HelplineRolloverRehearsal(),
            new CallBlastingRehearsal(),
            new ConcurrentCallersRehearsal(),
            new SimultaneousCallersRehearsal(),
            new RefusedVolunteerRehearsal(),
            new GenderRoutingRehearsal(),
            new CallerHangupRehearsal(),
            new DialbackRehearsal(),
            new VoicemailNotificationsRehearsal(),
            // Admin: after the calls.
            new AdminVoicemailRehearsal(),
            new AdminLoginsRehearsal(),
            new AdminReportsRehearsal(),
            new SystemHealthRehearsal(),
            // The browser, last: its Reports test needs the calls above.
            new AdminUiRehearsal(),
        ] as $scenario) {
            $scenarios[$scenario->name()] = $scenario;
        }

        return $scenarios;
    }

    /** The checklist row a scenario belongs to. */
    public static function rowOf(string $scenario): ?string
    {
        foreach (self::ROWS as $row => [, $scenarios]) {
            if (in_array($scenario, $scenarios, true)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Scenario names for a mix of scenario names and row ids, in run order.
     *
     * @param list<string> $names
     * @return list<string>
     * @throws \InvalidArgumentException naming anything unknown
     */
    public static function resolve(array $names): array
    {
        $all = self::all();
        if ($names === []) {
            return array_keys($all);
        }

        $wanted = [];
        foreach ($names as $name) {
            if (isset($all[$name])) {
                $wanted[$name] = true;
            } elseif (isset(self::ROWS[$name])) {
                foreach (self::ROWS[$name][1] as $scenario) {
                    $wanted[$scenario] = true;
                }
            } else {
                throw new \InvalidArgumentException("Unknown scenario or row: {$name}");
            }
        }

        return array_values(array_filter(array_keys($all), fn (string $name) => isset($wanted[$name])));
    }
}
