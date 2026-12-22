<?php

use App\Rehearsal\Audio;
use App\Rehearsal\LegTwiml;
use App\Rehearsal\Outcome;
use App\Rehearsal\Redactor;
use App\Rehearsal\Report;
use App\Rehearsal\ScenarioResult;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\Scenarios\RehearsalRegistry;
use App\Rehearsal\Transcript;

function rehearsalConfig(array $overrides = []): RehearsalConfig
{
    return new RehearsalConfig(...array_merge([
        'baseUrl' => 'https://staging.ngrok.test',
        'adminUrl' => 'http://127.0.0.1:8080',
        'robotUrl' => 'https://staging.ngrok.test/__rehearsal/index.php',
        'robotToken' => 'robot-token-123',
        'accountSid' => 'AC' . str_repeat('1', 32),
        'authToken' => 'auth-token-abcdef',
        'helpline' => '+15550000001',
        'caller' => '+15550000002',
        'volunteerMale' => '+15550000003',
        'volunteerFemale' => '+15550000004',
        'adminUsername' => 'rehearsal-admin',
        'adminPassword' => 'admin-password',
    ], $overrides));
}

describe('RehearsalConfig', function () {
    test('a complete configuration has no problems', function () {
        expect(rehearsalConfig()->problems())->toBe([]);
    });

    test('refuses to run unless every number is configured', function () {
        $problems = rehearsalConfig(['volunteerFemale' => ''])->problems();

        expect(implode("\n", $problems))->toContain('REHEARSAL_VOLUNTEER_FEMALE_NUMBER is not set');
    });

    test('the second caller is optional, and checked like the others once it is set', function () {
        $without = rehearsalConfig();
        $with = rehearsalConfig(['secondCaller' => '+15550000005']);

        expect($without->problems())->toBe([])
            ->and($without->numbers())->not->toHaveKey('secondCaller')
            ->and($with->problems())->toBe([])
            ->and($with->numbers())->toMatchArray(['secondCaller' => '+15550000005'])
            ->and($with->roleOf('+15550000005'))->toBe('secondCaller')
            ->and(implode("\n", rehearsalConfig(['secondCaller' => '5550000005'])->problems()))->toContain('REHEARSAL_SECOND_CALLER_NUMBER must be an E.164 number')
            ->and(implode("\n", rehearsalConfig(['secondCaller' => '+15550000002'])->problems()))->toContain('must all be different')
            ->and(implode("\n", rehearsalConfig(['secondCaller' => '+15550000005', 'protectedNumbers' => ['+15550000005']])->problems()))
            ->toContain('REHEARSAL_SECOND_CALLER_NUMBER is listed in REHEARSAL_PROTECTED_NUMBERS');
    });

    test('the blocked number is optional, never one the rehearsal changes, and must not be one of its own', function () {
        $with = rehearsalConfig(['blockedNumber' => '+15550001276']);

        expect($with->problems())->toBe([])
            ->and($with->numbers())->not->toContain('+15550001276')
            ->and((new App\Rehearsal\Redactor($with))->redact('to +15550001276'))->toBe('to [blockedNumber]')
            ->and(implode("\n", rehearsalConfig(['blockedNumber' => '5550001276'])->problems()))->toContain('REHEARSAL_BLOCKED_NUMBER must be an E.164 number')
            ->and(implode("\n", rehearsalConfig(['blockedNumber' => '+15550000004'])->problems()))->toContain('REHEARSAL_BLOCKED_NUMBER must be a number Twilio refuses to call')
            ->and(implode("\n", rehearsalConfig(['blockedNumber' => '+15550000100', 'protectedNumbers' => ['+15550000100']])->problems()))->toContain('REHEARSAL_BLOCKED_NUMBER must be a number Twilio refuses to call');
    });

    test('reads the second caller from the environment', function () {
        putenv('REHEARSAL_SECOND_CALLER_NUMBER=+1 (555) 000-0005');
        try {
            expect(RehearsalConfig::fromEnvironment()->secondCaller)->toBe('+15550000005');
        } finally {
            putenv('REHEARSAL_SECOND_CALLER_NUMBER');
        }
    });

    test('refuses duplicate numbers, malformed numbers and protected numbers', function () {
        expect(implode("\n", rehearsalConfig(['caller' => '+15550000001'])->problems()))->toContain('must all be different')
            ->and(implode("\n", rehearsalConfig(['caller' => '5550000002'])->problems()))->toContain('E.164')
            ->and(implode("\n", rehearsalConfig(['protectedNumbers' => ['+1 (555) 000-0003']])->problems()))
            ->toContain('REHEARSAL_VOLUNTEER_MALE_NUMBER is listed in REHEARSAL_PROTECTED_NUMBERS');
    });

    test('refuses a protected entry that would protect nothing, naming it by position only', function (string $list) {
        putenv("REHEARSAL_PROTECTED_NUMBERS={$list}");
        try {
            $problems = implode("\n", RehearsalConfig::fromEnvironment()->problems());
        } finally {
            putenv('REHEARSAL_PROTECTED_NUMBERS');
        }

        expect($problems)->toContain('Entry 2 of REHEARSAL_PROTECTED_NUMBERS is not an E.164 number')
            ->not->toContain('Entry 1 of')
            ->not->toContain('919');
    })->with([
        'no plus' => '+15550000100,19195550100',
        'US format' => '+15550000100,(919) 555-0100',
        'dashes' => '+15550000100, 919-555-0100',
        'space instead of a comma' => '+15550000100,+19195550199 +19195550100',
        'no digits at all' => '+15550000100,the main helpline',
    ]);

    test('the SMS search by place name follows REHEARSAL_CITY unless set on its own', function () {
        putenv('REHEARSAL_CITY=Raleigh');
        putenv('REHEARSAL_PROVINCE_ABBREVIATION=NC');
        try {
            $followed = RehearsalConfig::fromEnvironment()->smsCity;
            putenv('REHEARSAL_SMS_CITY=Downtown Raleigh');
            $own = RehearsalConfig::fromEnvironment()->smsCity;
        } finally {
            putenv('REHEARSAL_CITY');
            putenv('REHEARSAL_PROVINCE_ABBREVIATION');
            putenv('REHEARSAL_SMS_CITY');
        }

        expect($followed)->toBe('Raleigh, NC')
            ->and($own)->toBe('Downtown Raleigh')
            ->and(RehearsalConfig::fromEnvironment()->smsCity)->toBe('Geneva, NY');
    });

    test('needs the public https URL', function () {
        expect(implode("\n", rehearsalConfig(['baseUrl' => 'http://127.0.0.1:8080'])->problems()))->toContain('https://');
    });

    test('reads REHEARSAL_* from the environment', function () {
        putenv('REHEARSAL_BASE_URL=https://x.ngrok.test/');
        putenv('REHEARSAL_HELPLINE_NUMBER=+1 555 000 0009');
        putenv('REHEARSAL_PROTECTED_NUMBERS=+15550000100, +15550000101');
        try {
            $config = RehearsalConfig::fromEnvironment();
        } finally {
            putenv('REHEARSAL_BASE_URL');
            putenv('REHEARSAL_HELPLINE_NUMBER');
            putenv('REHEARSAL_PROTECTED_NUMBERS');
        }

        expect($config->baseUrl)->toBe('https://x.ngrok.test')
            ->and($config->robotUrl)->toBe('https://x.ngrok.test/__rehearsal/index.php')
            ->and($config->helpline)->toBe('+15550000009')
            ->and($config->protectedNumbers)->toBe(['+15550000100', '+15550000101'])
            ->and($config->serviceBodyId)->toBe(1006);
    });

    test('geocodes with Google Maps unless BMLT Geo is chosen, which needs its own key and no Google key', function () {
        $read = function (array $env): RehearsalConfig {
            foreach ($env as $name => $value) {
                putenv("{$name}={$value}");
            }
            try {
                return RehearsalConfig::fromEnvironment();
            } finally {
                array_map(fn (string $name) => putenv($name), array_keys($env));
            }
        };
        $geocoding = fn (RehearsalConfig $config) => array_values(array_filter($config->problems(), fn (string $p) => str_contains($p, 'GEO')));

        $default = $read([]);
        expect($default->geocodingProvider)->toBe('google')
            ->and($geocoding($default))->toBe([])
            ->and($default->geocodingSummary())->toBe('Google Maps');

        $bmltGeo = $read(['REHEARSAL_GEOCODING_PROVIDER' => ' BMLT_GEO ', 'REHEARSAL_BMLT_GEO_API_KEY' => 'geo_rehearsal_key']);
        expect($bmltGeo->geocodingProvider)->toBe('bmlt_geo')
            ->and($geocoding($bmltGeo))->toBe([])
            ->and($bmltGeo->geocodingSummary())->toBe('BMLT Geo');

        expect($geocoding($read(['REHEARSAL_GEOCODING_PROVIDER' => 'bmlt_geo'])))
            ->toBe(['REHEARSAL_BMLT_GEO_API_KEY is not set, and REHEARSAL_GEOCODING_PROVIDER is bmlt_geo.'])
            ->and($geocoding($read(['REHEARSAL_GEOCODING_PROVIDER' => 'bing'])))
            ->toBe(['REHEARSAL_GEOCODING_PROVIDER must be google or bmlt_geo.']);
    });

    test('the geocoding summary says when a pinned location keeps lookups from the provider', function () {
        $config = rehearsalConfig(['geocodingProvider' => 'bmlt_geo', 'pinLatitude' => '42.9', 'pinLongitude' => '-77.0']);

        expect($config->geocodingSummary())->toStartWith('BMLT Geo, except zip code searches and time zones')
            ->toContain('never reached it');
    });

    test('pins the location only when coordinates are given', function () {
        expect(rehearsalConfig()->locationOverrides())->toBe([])
            ->and(rehearsalConfig(['pinLatitude' => '42.8', 'pinLongitude' => '-76.9'])->locationOverrides())
            ->toHaveKey('override_custom_geocoding');
    });
});

describe('Transcript', function () {
    test('matches prompts loosely, the way speech recognition returns them', function (string $heard, string $phrase, bool $matches) {
        expect(Transcript::contains($heard, $phrase))->toBe($matches);
    })->with([
        'exact' => ['Press two to search for meetings.', 'search for meetings', true],
        'digits spelled out' => ['press 2 to search for meetings', 'press two to search', true],
        'punctuation and case' => ['You have a call from the helpline, press 1 to accept.', 'you have a call from the helpline', true],
        'words out of order' => ['for meetings, search', 'search for meetings', true],
        'no counts, though it is short' => ['No results found.', 'no results found', true],
        'found results is not no results found' => ['Meeting information, found listing the top 5 results.', 'no results found', false],
        'accents' => ['Ingrese su código postal. Más reuniones', 'codigo postal mas', true],
        'accents in the phrase' => ['ingrese su codigo postal', 'código postal', true],
        'a compound word heard split' => ['please enter the dial back pin followed by the pound sign', 'dialback pin', true],
        'a compound word heard split, whole phrase' => ['you have a call from the help line press 1 to accept', 'you have a call from the helpline', true],
        'a split phrase heard joined' => ['please enter the dialback pin', 'dial back pin', true],
        'a compound word split, still missing a word' => ['please enter the dial back code', 'dialback pin', false],
        'two words of the phrase heard as one' => ['someone will call', 'some one call', true],
        'part of a word is not the word' => ['someone will call you', 'one', false],
        'a misheard word in the middle' => ['Invalid. Pain entry.', 'invalid entry', true],
        'missing word' => ['press two to search', 'search for meetings', false],
        'nothing heard' => ['', 'anything', false],
    ]);
});

describe('LegTwiml', function () {
    test('a leg transcribes what it hears and holds the line', function () {
        $twiml = LegTwiml::start('https://staging.test/__rehearsal/index.php?action=transcript&party=caller&token=t', 'caller-en-us', 'en-US', 130);

        expect($twiml)->toContain('<Transcription name="caller-en-us" statusCallbackUrl="https://staging.test/__rehearsal/index.php?action=transcript&amp;party=caller&amp;token=t" track="inbound_track" languageCode="en-US"')
            ->and(substr_count($twiml, '<Pause'))->toBe(3);
        expect(simplexml_load_string($twiml))->not->toBeFalse();
    });

    test('press only takes DTMF', function () {
        expect(LegTwiml::press('ww1234#'))->toContain('<Play digits="ww1234#"/>');
        LegTwiml::press('1; rm -rf');
    })->throws(InvalidArgumentException::class);

    test('say escapes and repeats', function () {
        $twiml = LegTwiml::say('Tom & Jerry <3', times: 3);

        expect(substr_count($twiml, 'Tom &amp; Jerry &lt;3'))->toBe(3)
            ->and(simplexml_load_string($twiml))->not->toBeFalse();
    });

    test('switching language stops one transcription and starts another', function () {
        $twiml = LegTwiml::switchLanguageAndPress('https://t.test/cb', 'caller-en-us', 'caller-es-us', 'es-US', '2');

        expect($twiml)->toContain('<Stop><Transcription name="caller-en-us"/></Stop>')
            ->toContain('name="caller-es-us"')
            ->toContain('languageCode="es-US"')
            ->toContain('<Play digits="2"/>');
    });
});

describe('Redactor', function () {
    test('masks the Google Maps key and the ngrok token, which the staging install is given', function () {
        $config = new RehearsalConfig(otherSecrets: ['AIzaSyRehearsalKey123', 'ngrok-token-456789']);

        expect((new Redactor($config))->redact('GET https://maps.googleapis.com/maps/api/geocode/json?address=14456&key=AIzaSyRehearsalKey123 failed; ngrok ngrok-token-456789'))
            ->toBe('GET https://maps.googleapis.com/maps/api/geocode/json?address=14456&key=[secret] failed; ngrok [secret]');
    });

    test('masks the BMLT Geo key read from the environment', function () {
        putenv('REHEARSAL_BMLT_GEO_API_KEY=geo_rehearsal_key');
        try {
            $redactor = new Redactor(RehearsalConfig::fromEnvironment());
        } finally {
            putenv('REHEARSAL_BMLT_GEO_API_KEY');
        }

        expect($redactor->redact('Authorization: Bearer geo_rehearsal_key'))->toBe('Authorization: Bearer [secret]');
    });

    test('masks the reserved ngrok host, and leaves a secret too short to mask', function () {
        $config = new RehearsalConfig(bmltPassword: 'abc12', stagingHost: 'rehearsal.ngrok.app');

        expect((new Redactor($config))->redact('POST https://rehearsal.ngrok.app/index.php as abc12'))
            ->toBe('POST https://[staging host]/index.php as abc12');
    });

    test('names each secret set but too short to mask', function () {
        putenv('REHEARSAL_BMLT_PASSWORD=abc12');
        putenv('REHEARSAL_ADMIN_PASSWORD=long-enough');
        putenv('REHEARSAL_BMLT_GEO_API_KEY=geo_1');
        try {
            expect(RehearsalConfig::unmaskedSecrets())->toBe(['REHEARSAL_BMLT_GEO_API_KEY', 'REHEARSAL_BMLT_PASSWORD']);
        } finally {
            putenv('REHEARSAL_BMLT_GEO_API_KEY');
            putenv('REHEARSAL_BMLT_PASSWORD');
            putenv('REHEARSAL_ADMIN_PASSWORD');
        }
    });

    test('masks any other phone number, but not SIDs, conference names or times', function () {
        $redactor = new Redactor(rehearsalConfig());

        expect($redactor->redact('+15559999999, 9195550123, (919) 555-0123, 1-919-555-0123 and +15550000001'))
            ->toBe('[other number], [other number], [other number], [other number] and [helpline]')
            ->and($redactor->redact('CA1234567890abcdef1234567890abcd 1006_1234567_1797634000 at 1797634471.40 PIN: 1234567'))
            ->toBe('CA1234567890abcdef1234567890abcd 1006_1234567_1797634000 at 1797634471.40 PIN: 1234567');
    });

    test('masks a URL-encoded number, as yap writes a caller into callback URLs that Apache logs', function () {
        $redactor = new Redactor(rehearsalConfig());

        expect($redactor->redact('GET /voicemail-complete.php?caller_number=%2B19195550123&Caller=%2b447700900123 HTTP/1.1'))
            ->toBe('GET /voicemail-complete.php?caller_number=[other number]&Caller=[other number] HTTP/1.1');
    });

    test('replaces the numbers with their role and masks secrets', function () {
        $redactor = new Redactor(rehearsalConfig());
        $text = 'Calling +15550000003 from 15550000001 (555) 5550000002 sid AC11111111111111111111111111111111 token auth-token-abcdef url %2B15550000004';

        expect($redactor->redact($text))
            ->toBe('Calling [volunteerMale] from [helpline] (555) [caller] sid AC[account] token [secret] url [volunteerFemale]');
    });
});

describe('AdminUiRehearsal', function () {
    test('reads each test case from Playwright\'s JUnit file: passed, failed or skipped', function () {
        $xml = '<testsuites><testsuite><testcase name="a"/><testcase name="b"><failure message="boom">trace</failure></testcase>'
            . "<testcase name=\"c\"><failure>first line\nsecond</failure></testcase>"
            . '<testcase name="d"><skipped/></testcase></testsuite></testsuites>';

        expect(\App\Rehearsal\Scenarios\AdminUiRehearsal::testsIn($xml))->toBe([
            ['name' => 'a', 'failure' => null, 'skipped' => false],
            ['name' => 'b', 'failure' => 'boom', 'skipped' => false],
            ['name' => 'c', 'failure' => 'first line', 'skipped' => false],
            ['name' => 'd', 'failure' => null, 'skipped' => true],
        ])->and(\App\Rehearsal\Scenarios\AdminUiRehearsal::testsIn(''))->toBe([])
            ->and(\App\Rehearsal\Scenarios\AdminUiRehearsal::testsIn('not xml'))->toBe([]);
    });
});

describe('Report', function () {
    $report = fn (array $statuses) => new Report(array_map(
        fn (string $scenario, string $status) => new ScenarioResult($scenario, $scenario, $status, new Outcome()),
        array_keys($statuses),
        $statuses,
    ), new Redactor(rehearsalConfig()));

    test('a row passes only when every one of its scenarios ran and passed', function () use ($report) {
        $full = $report(['meeting-search' => ScenarioResult::PASS, 'voice-location-search' => ScenarioResult::FLAKY]);
        expect($full->passed())->toBeTrue()
            ->and($full->markdown())->toContain('| 1 | Meeting search by zip, by city voice input and by province; result count and format | ⚠️ pass (flaky) |')
            ->toContain('**Verdict:** ✅ pass');
    });

    test('a row only partly run is incomplete, and the run is not a pass', function () use ($report) {
        $partial = $report(['meeting-search' => ScenarioResult::PASS]);
        expect($partial->passed())->toBeFalse()
            ->and($partial->markdown())->toContain('| ⚠️ incomplete | `meeting-search` ✅ pass, `voice-location-search` — |')
            ->toContain('**Verdict:** ❌ not a pass');
    });

    test('a row with a skipped scenario is incomplete, and the run is not a pass', function () use ($report) {
        $skipped = $report(['admin-voicemail' => ScenarioResult::PASS, 'admin-reports' => ScenarioResult::SKIP, 'system-health' => ScenarioResult::PASS]);
        expect($skipped->passed())->toBeFalse()
            ->and($skipped->markdown())->toContain('| ⚠️ incomplete | `admin-voicemail` ✅ pass, `admin-reports` ⏭️ skipped, `system-health` ✅ pass |');
    });

    test('skipped SMS rows are not a pass', function () use ($report) {
        expect($report(['sms-meeting-search' => ScenarioResult::SKIP, 'dialback' => ScenarioResult::SKIP])->passed())->toBeFalse();
    });

    test('a scenario that failed twice does not claim it passed on the retry', function () {
        $failed = new ScenarioResult('dialback', 'Dialback', ScenarioResult::FAIL, new Outcome(), 'second failure', 'first failure');
        $report = new Report([$failed], new Redactor(rehearsalConfig()));

        expect($report->markdown())->toContain('Failed on both tries. First failure:')->not->toContain('passed on the retry')
            ->and($report->junit())->toContain('failed on both tries; first failure: first failure')->not->toContain('flaky');
    });

    test('a scenario with a part it could not check is incomplete, and a JUnit failure', function () {
        $outcome = (new Outcome())->check('linear: rolled over')->unchecked('random: never rolled over');
        $report = new Report([new ScenarioResult('helpline-rollover', 'Rollover', ScenarioResult::INCOMPLETE, $outcome)], new Redactor(rehearsalConfig()));

        expect($report->passed())->toBeFalse()
            ->and($report->markdown())->toContain('- ⚠️ not checked: random: never rolled over')
            ->and($report->junit())->toContain('<failure message="not checked: random: never rolled over" type="incomplete"/>');
    });

    test('re-running one whole row can pass on its own', function () use ($report) {
        expect($report(['dialback' => ScenarioResult::PASS])->passed())->toBeTrue();
    });
});

describe('Audio', function () {
    test('tells audio from an error page', function () {
        expect(Audio::format('ID3' . str_repeat("\0", 200)))->toBe('mp3')
            ->and(Audio::format("\xFF\xFB" . str_repeat("\0", 200)))->toBe('mp3')
            ->and(Audio::format('RIFF' . pack('V', 200) . 'WAVE' . str_repeat("\0", 200)))->toBe('wav')
            ->and(Audio::format('<html>' . str_repeat(' ', 200)))->toBeNull()
            ->and(Audio::format(''))->toBeNull();
    });
});

describe('RehearsalRegistry', function () {
    test('every checklist row names scenarios that exist', function () {
        $all = RehearsalRegistry::all();
        foreach (RehearsalRegistry::ROWS as [, $scenarios]) {
            foreach ($scenarios as $scenario) {
                expect($all)->toHaveKey($scenario);
            }
        }
        expect(RehearsalRegistry::ROWS)->toHaveCount(19) // the install, section 2's fourteen, the admin UI, then concurrent callers, simultaneous callers and refused volunteer last
            ->and(array_key_first(RehearsalRegistry::ROWS))->toBe('install');
    });

    test('every scenario belongs to a checklist row', function () {
        foreach (array_keys(RehearsalRegistry::all()) as $name) {
            expect(RehearsalRegistry::rowOf($name))->not->toBeNull();
        }
    });

    test('call scenarios that have a yap:simulate twin share its name', function () {
        $simulated = array_keys(\App\Simulator\Scenarios\ScenarioRegistry::all());

        foreach (['meeting-search', 'voice-location-search', 'sms-meeting-search', 'language-selector', 'readings',
            'custom-extensions', 'blocklist', 'helpline-volunteer', 'call-blasting', 'gender-routing',
            'caller-hangup-before-accept', 'dialback', 'voicemail-notifications'] as $twin) {
            expect($simulated)->toContain($twin);
        }
    });

    test('the geocoding rows are every scenario needed for those rows to pass in full', function () {
        expect(RehearsalRegistry::resolve(RehearsalRegistry::geocodingScenarios()))->toBe([
            'meeting-search', 'voice-location-search', 'sms-meeting-search', 'voicemail-notifications',
            'admin-voicemail', 'admin-reports', 'system-health',
        ]);
    });

    test('resolves rows and scenarios to scenarios in run order', function () {
        expect(RehearsalRegistry::resolve(['admin-voicemail-reports-health', 'voicemail', 'blocklist']))
            ->toBe(['blocklist', 'voicemail-notifications', 'admin-voicemail', 'admin-reports', 'system-health']);
        RehearsalRegistry::resolve(['nope']);
    })->throws(InvalidArgumentException::class, 'Unknown scenario or row: nope');
});
