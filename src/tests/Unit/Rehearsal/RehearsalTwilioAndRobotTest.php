<?php

use App\Rehearsal\Audio;
use App\Rehearsal\NumberGuard;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Telephony\MessageInfo;
use App\Rehearsal\Telephony\NumberConfig;
use App\Rehearsal\Telephony\TwilioTelephony;
use Tests\Fakes\Rehearsal\FakeRehearsalWorld;
use Tests\Fakes\Rehearsal\RecordingTwilioHttp;
use Twilio\Rest\Client;

require_once __DIR__ . '/../../../../docker/rehearsal/robot/lib.php';

function twilioTelephony(RecordingTwilioHttp $http): TwilioTelephony
{
    return new TwilioTelephony(new Client('AC' . str_repeat('0', 32), 'token', null, null, $http));
}

describe('TwilioTelephony', function () {
    test('places a call that runs the given TwiML, capped by a time limit', function () {
        $http = new RecordingTwilioHttp([[201, ['sid' => 'CA1', 'status' => 'queued']]]);

        expect(twilioTelephony($http)->placeCall('+15550000002', '+15550000001', '<Response/>', 240))->toBe('CA1');
        expect($http->requests[0]['method'])->toBe('POST')
            ->and($http->requests[0]['url'])->toEndWith('/Calls.json')
            ->and($http->requests[0]['data'])->toMatchArray(['To' => '+15550000001', 'From' => '+15550000002', 'Twiml' => '<Response/>', 'TimeLimit' => 240]);
    });

    test('repoints a number with the given webhook fields', function () {
        $http = new RecordingTwilioHttp([[200, ['sid' => 'PN1']]]);
        twilioTelephony($http)->updateNumber('PN1', ['voiceUrl' => 'https://x.test/index.php', 'voiceApplicationSid' => '']);

        expect($http->requests[0]['url'])->toEndWith('/IncomingPhoneNumbers/PN1.json')
            ->and($http->requests[0]['data'])->toMatchArray(['VoiceUrl' => 'https://x.test/index.php', 'VoiceApplicationSid' => '']);
    });

    test('reads a number\'s webhook configuration', function () {
        $http = new RecordingTwilioHttp([[200, ['incoming_phone_numbers' => [[
            'sid' => 'PN1', 'phone_number' => '+15550000001', 'friendly_name' => 'Localhost Demo',
            'voice_url' => 'https://prod.example/index.php', 'voice_method' => 'POST', 'sms_url' => 'https://prod.example/sms-gateway.php',
            'status_callback' => 'https://prod.example/status.php', 'trunk_sid' => null,
        ]], 'next_page_uri' => null]]]);

        $config = twilioTelephony($http)->findNumber('+15550000001');

        expect($config->sid)->toBe('PN1')
            ->and($config->fields['voiceUrl'])->toBe('https://prod.example/index.php')
            ->and($config->fields['statusCallback'])->toBe('https://prod.example/status.php')
            ->and($config->fields)->toHaveKeys(NumberConfig::FIELDS)
            ->and($http->requests[0]['params'])->toMatchArray(['PhoneNumber' => '+15550000001']);
    });

    test('only returns live conferences one of the given numbers is in', function () {
        $http = new RecordingTwilioHttp([
            [200, ['conferences' => [
                ['sid' => 'CFlive', 'friendly_name' => '1006_1_1', 'status' => 'in-progress', 'date_created' => 'Fri, 18 Dec 2026 22:10:00 +0000'],
                ['sid' => 'CFours', 'friendly_name' => '1006_2_2', 'status' => 'in-progress', 'date_created' => 'Fri, 18 Dec 2026 22:11:00 +0000'],
            ], 'next_page_uri' => null]],
            [200, ['participants' => [['call_sid' => 'CAlive1', 'conference_sid' => 'CFlive']], 'next_page_uri' => null]],
            [200, ['sid' => 'CAlive1', 'from' => '+15559999999', 'to' => '+15558888888', 'status' => 'in-progress']],
            [200, ['participants' => [['call_sid' => 'CAours1', 'conference_sid' => 'CFours']], 'next_page_uri' => null]],
            [200, ['sid' => 'CAours1', 'from' => '+15550000002', 'to' => '+15550000001', 'status' => 'in-progress']],
        ]);

        $live = twilioTelephony($http)->liveConferences(new DateTimeImmutable('2026-12-18 22:00:00 UTC'), ['+15550000001', '+15550000002']);

        expect($live)->toBe(['CFours' => '1006_2_2'])
            ->and($http->requests[0]['params'])->toMatchArray(['Status' => 'in-progress'])
            // A same-day conference must not be filtered out by the query
            // (the SDK's dateCreatedAfter means "after that whole day").
            ->and(array_keys($http->requests[0]['params']))->not->toContain('DateCreated>')
            ->and($http->requests[1]['url'])->toEndWith('/Conferences/CFlive/Participants.json');
    });

    test('a number lookup only accepts the exact number, not Twilio\'s partial matches', function () {
        $http = new RecordingTwilioHttp([[200, ['incoming_phone_numbers' => [[
            'sid' => 'PN9', 'phone_number' => '+15550000019', 'voice_url' => 'https://prod.example/index.php', 'trunk_sid' => null,
        ]], 'next_page_uri' => null]]]);

        expect(twilioTelephony($http)->findNumber('+1555000001'))->toBeNull();
    });

    test('hanging up a call that already ended is not an error', function () {
        $http = new RecordingTwilioHttp([[400, ['code' => 21220, 'message' => 'Call is not in-progress. Cannot redirect.', 'status' => 400]]]);

        twilioTelephony($http)->hangUp('CA1');

        expect($http->requests[0]['data'])->toMatchArray(['Status' => 'completed']);
    });
});

describe('TwilioTelephony texts', function () {
    $record = fn (string $sid, string $direction, string $status, string $body, ?int $error = null) => [
        'sid' => $sid, 'from' => '+15550000001', 'to' => '+15550000002', 'body' => $body,
        'direction' => $direction, 'status' => $status, 'error_code' => $error,
        'date_created' => 'Fri, 18 Dec 2026 22:00:00 +0000',
    ];

    test('counts a text between two of the account\'s numbers once, and as arrived when it was received', function () use ($record) {
        $http = new RecordingTwilioHttp([[200, ['messages' => [
            $record('SMin1', 'inbound', 'received', 'Geneva Group 7:00 PM'),
            $record('SMout2', 'outbound-api', 'sent', 'Lakeside 8:00 PM'),
            $record('SMout1', 'outbound-api', 'sent', 'Geneva Group 7:00 PM'),
        ], 'next_page_uri' => null]]]);

        $texts = twilioTelephony($http)->messages('+15550000001', '+15550000002', new DateTimeImmutable('2026-12-18 21:00:00 UTC'));

        expect(array_map(fn ($m) => [$m->sid, $m->status], $texts))->toEqualCanonicalizing([
            ['SMout1', MessageInfo::ARRIVED],
            ['SMout2', MessageInfo::PENDING],
        ]);
    });

    test('a text carriers refused is failed, with what the error code means', function () use ($record) {
        $http = new RecordingTwilioHttp([[200, ['messages' => [
            $record('SMout1', 'outbound-api', 'undelivered', 'Geneva Group 7:00 PM', 30034),
        ], 'next_page_uri' => null]]]);

        $text = twilioTelephony($http)->messages('+15550000001', '+15550000002', new DateTimeImmutable('2026-12-18 21:00:00 UTC'))[0];

        expect($text->failed())->toBeTrue()
            ->and($text->failure())->toBe('error 30034: the sending number is not registered on an A2P 10DLC campaign');
    });

    test('finds the messaging service a number sends through, and its A2P campaign', function () {
        $http = new RecordingTwilioHttp([
            [200, ['services' => [['sid' => 'MG1', 'friendly_name' => 'Low Volume Mixed']]]],
            [200, ['phone_numbers' => [['sid' => 'PN1', 'phone_number' => '+15550000001']]]],
            [200, ['compliance' => [['sid' => 'QE1', 'us_app_to_person_usecase' => 'LOW_VOLUME', 'campaign_status' => 'VERIFIED']]]],
        ]);

        expect(twilioTelephony($http)->smsCampaign('PN1'))->toBe(['service' => 'Low Volume Mixed (MG1)', 'campaign' => 'LOW_VOLUME', 'status' => 'VERIFIED'])
            ->and($http->requests[2]['url'])->toEndWith('/Services/MG1/Compliance/Usa2p');
    });

    test('knows when a messaging service takes the helpline\'s inbound texts instead of its own webhook', function () {
        $http = new RecordingTwilioHttp([
            [200, ['services' => [['sid' => 'MG1', 'friendly_name' => 'Sole Proprietor', 'use_inbound_webhook_on_number' => false]]]],
            [200, ['phone_numbers' => [['sid' => 'PN1', 'phone_number' => '+15550000001']]]],
        ]);

        expect(twilioTelephony($http)->inboundSmsHandledBy('PN1'))->toBe('Sole Proprietor (MG1)');
    });

    test('a number in no messaging service has no campaign', function () {
        $http = new RecordingTwilioHttp([
            [200, ['services' => [['sid' => 'MG1', 'friendly_name' => 'Low Volume Mixed']]]],
            [200, ['phone_numbers' => [['sid' => 'PN2', 'phone_number' => '+15550000003']]]],
        ]);

        expect(twilioTelephony($http)->smsCampaign('PN1'))->toBeNull();
    });
});

describe('NumberGuard', function () {
    beforeEach(function () {
        $this->world = new FakeRehearsalWorld(['+15550000001', '+15550000002', '+15550000099']);
        $this->guard = new NumberGuard($this->world);
        $this->file = sys_get_temp_dir() . '/rehearsal-guard-' . uniqid() . '/snapshot.json';
    });

    afterEach(function () {
        @unlink($this->file);
        @rmdir(dirname($this->file));
    });

    test('writes every number\'s configuration down before anything changes', function () {
        $this->guard->snapshot(['helpline' => '+15550000001', 'caller' => '+15550000002'], $this->file);

        $saved = json_decode(file_get_contents($this->file), true);
        expect(array_keys($saved))->toBe(['helpline', 'caller'])
            ->and($saved['helpline']['fields']['voiceUrl'])->toBe('https://original.example/+15550000001/voice')
            ->and($this->world->numberUpdates)->toBe([])
            ->and(substr(sprintf('%o', fileperms($this->file)), -3))->toBe('600');
    });

    test('refuses a number the account does not own', function () {
        $this->guard->snapshot(['helpline' => '+15550000001', 'caller' => '+15550000050'], $this->file);
    })->throws(RehearsalFailed::class, '+15550000050 (caller) is not an incoming phone number on this Twilio account');

    test('refuses a number Twilio resolved to a different one, such as a partial match', function () {
        $this->world->partialNumberLookup = true;
        $this->guard->snapshot(['helpline' => '+1555000009'], $this->file);
    })->throws(RehearsalFailed::class, 'found +15550000099, a different number');

    test('refuses a number that resolves to a protected one', function () {
        $this->guard->snapshot(['helpline' => '+15550000099'], $this->file, ['+15550000099']);
    })->throws(RehearsalFailed::class, 'is in REHEARSAL_PROTECTED_NUMBERS');

    test('refuses to take a number still pointing at a rehearsal robot as its original', function () {
        $this->world->numbers['+15550000002']->fields['voiceUrl'] = 'https://dead.ngrok.app/__rehearsal/index.php?action=voice';
        $this->guard->snapshot(['helpline' => '+15550000001', 'caller' => '+15550000002'], $this->file);
    })->throws(RehearsalFailed::class, '+15550000002 (caller) still points at a rehearsal (voiceUrl: https://dead.ngrok.app/__rehearsal/index.php?action=voice)');

    test('restores the helpline before the robot numbers', function () {
        $this->guard->snapshot(['caller' => '+15550000002', 'helpline' => '+15550000001'], $this->file);
        $this->guard->point('caller', ['voiceUrl' => 'https://staging.test/__rehearsal/index.php']);
        $this->guard->point('helpline', ['voiceUrl' => 'https://staging.test/index.php']);
        $this->world->numberUpdates = [];

        $this->guard->restore();

        expect(array_column($this->world->numberUpdates, 'sid'))->toBe([$this->world->numbers['+15550000001']->sid, $this->world->numbers['+15550000002']->sid]);
    });

    test('never replaces a snapshot an earlier run left behind', function () {
        mkdir(dirname($this->file), 0700, true);
        file_put_contents($this->file, '{"helpline":"the original configuration"}');

        expect(fn () => $this->guard->snapshot(['helpline' => '+15550000001'], $this->file))
            ->toThrow(RehearsalFailed::class, 'An earlier run left the numbers\' original configuration');
        expect(file_get_contents($this->file))->toBe('{"helpline":"the original configuration"}')
            ->and($this->world->numberUpdates)->toBe([]);
    });

    test('refuses a number on a SIP trunk', function () {
        $this->world->numbers['+15550000001']->trunkSid = 'TK123';
        $this->guard->snapshot(['helpline' => '+15550000001'], $this->file);
    })->throws(RehearsalFailed::class, 'SIP trunk');

    test('only repoints numbers from the snapshot, and clears an application SID and the fallback', function () {
        $this->guard->snapshot(['helpline' => '+15550000001'], $this->file);
        $this->guard->point('helpline', ['voiceUrl' => 'https://staging.test/index.php']);

        expect($this->world->numberUpdates[0]['fields'])->toBe([
            'voiceUrl' => 'https://staging.test/index.php', 'voiceMethod' => 'POST', 'voiceApplicationSid' => '', 'voiceFallbackUrl' => '',
        ]);

        $this->guard->point('production', ['voiceUrl' => 'https://staging.test/index.php']);
    })->throws(RehearsalFailed::class, 'Refusing to change the production number');

    test('a live fallback URL is off while the number is in the rehearsal, and back afterwards', function () {
        foreach (['voiceFallbackUrl', 'smsFallbackUrl'] as $field) {
            $this->world->numbers['+15550000001']->fields[$field] = 'https://production.example/index.php';
        }
        $this->guard->snapshot(['helpline' => '+15550000001'], $this->file);
        $this->guard->point('helpline', ['voiceUrl' => 'https://staging.test/index.php', 'smsUrl' => 'https://staging.test/sms-gateway.php']);

        $during = $this->world->numbers['+15550000001']->fields;
        expect($during['voiceFallbackUrl'])->toBe('')->and($during['smsFallbackUrl'])->toBe('');

        $this->guard->restore();
        $after = $this->world->numbers['+15550000001']->fields;
        expect($after['voiceFallbackUrl'])->toBe('https://production.example/index.php')
            ->and($after['smsFallbackUrl'])->toBe('https://production.example/index.php');
    });

    test('restores the numbers it changed, and leaves the rest alone', function () {
        $this->guard->snapshot(['helpline' => '+15550000001', 'caller' => '+15550000002'], $this->file);
        $this->guard->point('helpline', ['voiceUrl' => 'https://staging.test/index.php', 'smsUrl' => 'https://staging.test/sms-gateway.php']);

        expect($this->guard->restore())->toBe(['+15550000001 (helpline)']);
        expect($this->world->numbers['+15550000001']->fields['voiceUrl'])->toBe('https://original.example/+15550000001/voice')
            ->and($this->world->numbers['+15550000001']->fields['smsUrl'])->toBe('https://original.example/+15550000001/sms')
            ->and($this->world->numbers['+15550000099']->fields['voiceUrl'])->toBe('https://original.example/+15550000099/voice')
            ->and(collect($this->world->numberUpdates)->pluck('sid')->unique()->all())->toBe(['PN' . md5('+15550000001')]);
    });

    test('restores from the snapshot file after a crash', function () {
        $this->guard->snapshot(['helpline' => '+15550000001'], $this->file);
        $this->guard->point('helpline', ['voiceUrl' => 'https://staging.test/index.php']);

        $restored = (new NumberGuard($this->world))->restoreFromFile($this->file);

        expect($restored)->toBe(['+15550000001 (helpline)'])
            ->and($this->world->numbers['+15550000001']->fields['voiceUrl'])->toBe('https://original.example/+15550000001/voice');
    });
});

describe('the rehearsal robot', function () {
    test('only answers with the token', function () {
        expect(YapRehearsalRobot\authorized('secret', 'secret'))->toBeTrue()
            ->and(YapRehearsalRobot\authorized('secret', 'nope'))->toBeFalse()
            ->and(YapRehearsalRobot\authorized('', ''))->toBeFalse()
            ->and(YapRehearsalRobot\authorized(null, null))->toBeFalse();
    });

    test('answers a volunteer call the way the scenario asked', function () {
        $listen = YapRehearsalRobot\voiceTwiml('listen', 'volunteerMale', 'https://s.test/r?action=transcript&token=t', 'en-US', 90);

        expect($listen)->toContain('<Transcription name="robot-volunteerMale" statusCallbackUrl="https://s.test/r?action=transcript&amp;token=t" track="inbound_track"')
            ->toContain('<Pause length="60"/><Pause length="30"/>')
            ->and(simplexml_load_string($listen))->not->toBeFalse()
            ->and(YapRehearsalRobot\voiceTwiml('reject', 'x', ''))->toContain('<Reject reason="busy"/>')
            ->and(YapRehearsalRobot\voiceTwiml('hangup', 'x', ''))->toContain('<Hangup/>');

        YapRehearsalRobot\voiceTwiml('dance', 'x', '');
    })->throws(InvalidArgumentException::class);

    test('a one-line number answers when free and is busy while it is on a call', function () {
        $dir = sys_get_temp_dir() . '/robot-lines-' . uniqid();
        mkdir($dir);
        try {
            expect(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L1', 'CA1', 100.0))->toBeTrue()
                // The same call again (Twilio retrying the webhook) keeps its line.
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L1', 'CA1', 101.0))->toBeTrue()
                // A second call while the first is up: busy.
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L1', 'CA2', 102.0))->toBeFalse()
                // Another number's line is its own.
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerFemale', 'L1', 'CA2', 102.0))->toBeTrue()
                // Status callbacks that don't end the holding call free nothing.
                ->and(YapRehearsalRobot\releaseLine($dir, 'volunteerMale', 'CA1', 'in-progress'))->toBeFalse()
                ->and(YapRehearsalRobot\releaseLine($dir, 'volunteerMale', 'CA2', 'busy'))->toBeFalse()
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L1', 'CA3', 103.0))->toBeFalse()
                // The holding call ends: the line is free for the next one.
                ->and(YapRehearsalRobot\releaseLine($dir, 'volunteerMale', 'CA1', 'completed'))->toBeTrue()
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L1', 'CA3', 104.0))->toBeTrue();
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    });

    test('a one-line number pointed anew, or held past a lost status callback, is free again', function () {
        $dir = sys_get_temp_dir() . '/robot-lines-' . uniqid();
        mkdir($dir);
        try {
            YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L1', 'CA1', 100.0);

            expect(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L2', 'CA2', 101.0))->toBeTrue()
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L2', 'CA3', 102.0))->toBeFalse()
                ->and(YapRehearsalRobot\claimLine($dir, 'volunteerMale', 'L2', 'CA3', 101.0 + YapRehearsalRobot\LINE_STALE_SECONDS))->toBeTrue();
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    });

    test('a one-line pointing names its line and has the robot told when its calls end', function () {
        $robot = new \App\Rehearsal\Robot\HttpRobot('https://staging.test/__rehearsal/index.php', 'token');
        parse_str((string) parse_url($robot->voiceUrl('volunteerMale', 'one-line'), PHP_URL_QUERY), $oneLine);
        parse_str((string) parse_url($robot->voiceUrl('volunteerMale', 'listen'), PHP_URL_QUERY), $listen);
        parse_str((string) parse_url($robot->statusUrl('volunteerMale'), PHP_URL_QUERY), $status);

        expect($oneLine)->toMatchArray(['action' => 'voice', 'party' => 'volunteerMale', 'behaviour' => 'one-line'])
            ->and($oneLine['line'] ?? '')->toMatch('/^[0-9a-f]{8}$/')
            ->and($listen)->not->toHaveKey('line')
            ->and($status)->toMatchArray(['action' => 'status', 'party' => 'volunteerMale', 'token' => 'token']);
    });

    test('logs transcripts from Twilio\'s real-time transcription callback', function () {
        $event = YapRehearsalRobot\eventFor('transcript', ['party' => 'caller'], [
            'CallSid' => 'CA1',
            'TranscriptionEvent' => 'transcription-content',
            'TranscriptionData' => json_encode(['transcript' => ' press two to search for meetings ', 'confidence' => 0.9]),
            'Final' => 'true',
            'Track' => 'inbound_track',
            'LanguageCode' => 'en-US',
        ], 10.0);

        expect($event)->toMatchArray(['type' => 'transcript', 'party' => 'caller', 'call_sid' => 'CA1', 'text' => 'press two to search for meetings', 'final' => true]);
        expect(YapRehearsalRobot\eventFor('transcript', [], ['TranscriptionEvent' => 'transcription-content', 'TranscriptionData' => '{}'], 1.0))->toBeNull();
    });

    test('keeps a sequenced event log', function () {
        $file = sys_get_temp_dir() . '/robot-' . uniqid() . '.jsonl';
        try {
            expect(YapRehearsalRobot\append($file, ['type' => 'call']))->toBe(1)
                ->and(YapRehearsalRobot\append($file, ['type' => 'sms']))->toBe(2)
                ->and(array_column(YapRehearsalRobot\read($file, 1), 'type'))->toBe(['sms'])
                ->and(YapRehearsalRobot\read($file . '.missing'))->toBe([]);
        } finally {
            @unlink($file);
        }
    });

    test('serves a playable tone for the custom extensions greeting, and logs each fetch', function () {
        expect(Audio::format(YapRehearsalRobot\tone()))->toBe('wav')
            ->and(YapRehearsalRobot\eventFor('tone', ['action' => 'tone'], [], 5.0))->toMatchArray(['type' => 'tone', 'at' => 5.0]);
    });

    test('an HTTP error reading the install outcome fails, rather than reading as "nothing recorded"', function () {
        \Illuminate\Support\Facades\Http::fake(['*action=install*' => \Illuminate\Support\Facades\Http::response('Bad gateway', 502)]);

        (new \App\Rehearsal\Robot\HttpRobot('https://staging.test/__rehearsal/index.php', 'token'))->install();
    })->throws(RehearsalFailed::class, 'HTTP 502');
});

/**
 * Run write-config.php on an old install's config.php.
 *
 * @param list<string> $old the old file's lines
 * @param array<string, string> $env
 * @return array{0: array<string, mixed>, 1: list<string>, 2: string} the settings written, the reset list, the log
 */
function rehearsalUpgradeConfig(array $old, array $env): array
{
    $dir = sys_get_temp_dir() . '/rehearsal-config-' . uniqid();
    mkdir($dir);
    file_put_contents("{$dir}/old.php", implode("\n", ['<?php', ...$old]));
    $env += ['PATH' => getenv('PATH'), 'YAP_REHEARSAL_CONFIG_RESET_FILE' => "{$dir}/reset.json"];

    $process = proc_open([PHP_BINARY, __DIR__ . '/../../../../docker/rehearsal/write-config.php', "{$dir}/config.php", "{$dir}/old.php"], [2 => ['pipe', 'w']], $pipes, null, $env);
    $log = stream_get_contents($pipes[2]);
    proc_close($process);
    $reset = json_decode((string) file_get_contents("{$dir}/reset.json"), true);
    $written = (static function (string $file) {
        include $file;

        return get_defined_vars();
    })("{$dir}/config.php");
    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);

    return [$written, $reset, $log];
}

describe('write-config.php', function () {
    test('classifies every yap setting: forced, dropped, reset or kept', function () {
        require_once __DIR__ . '/../../../../docker/rehearsal/write-config.php';
        $allowlist = (new ReflectionProperty(\App\Services\SettingsService::class, 'allowlist'))
            ->getDefaultValue();
        $lists = [
            'forced' => array_values(YAP_REHEARSAL_CONFIG_FORCED),
            'dropped' => YAP_REHEARSAL_CONFIG_DROPPED,
            'reset' => YAP_REHEARSAL_CONFIG_RESET,
            'kept' => YAP_REHEARSAL_CONFIG_KEPT,
            'geocoding' => YAP_REHEARSAL_CONFIG_GEOCODING,
            // From the rehearsal's environment, or kept from the old install.
            'defaults' => array_values(array_diff(YAP_REHEARSAL_CONFIG_DEFAULTS, YAP_REHEARSAL_CONFIG_DROPPED)),
        ];

        $unclassified = [];
        $twice = [];
        foreach (array_keys($allowlist) as $setting) {
            $in = array_keys(array_filter($lists, fn (array $list) => in_array($setting, $list, true)));
            if ($in === []) {
                $unclassified[] = $setting;
            } elseif (count($in) > 1) {
                $twice[$setting] = $in;
            }
        }

        expect($unclassified)->toBe([], 'Add each new setting to one of write-config.php\'s lists: reset it if it changes what a caller or texter hears, presses or receives')
            ->and($twice)->toBe([]);
    });

    test('an upgraded copy keeps its settings but not what dials, texts or logs in somewhere real', function () {
        [$written, $reset, $log] = rehearsalUpgradeConfig([
            'static $title = "Old helpline";',
            'static $bmlt_root_server = "https://production.example/main_server";',
            'static $bmlt_username = "prod-user";',
            'static $twilio_account_sid = "ACprod";',
            'static $helpline_fallback = "+15550001111";',
            'static $custom_extensions = [1 => "+15550002222"];',
            'static $some_contact = "(555) 000-3333";',
            'static $numeric_contact = 15550003333;',
            'static $language_selections = "en-US,es-US";',
            'static $en_US_greeting = "https://production.example/greeting.mp3";',
            'static $digit_map_search_type = ["1" => 2, "2" => 1];',
            'static $language = "en-US";',
            'static $time_format = "H:i";',
            'static $bmlt_auth = false;',
            'static $webchat_enabled = true;',
            'static $google_maps_api_key = "production-key";',
        ], ['BMLT_ROOT_SERVER' => 'https://rehearsal.example/main_server', 'TWILIO_ACCOUNT_SID' => 'ACrehearsal', 'GOOGLE_MAPS_API_KEY' => 'rehearsal-key']);

        expect($written)->toMatchArray([
            'title' => 'Old helpline',
            'bmlt_root_server' => 'https://rehearsal.example/main_server',
            'twilio_account_sid' => 'ACrehearsal',
            'google_maps_api_key' => 'rehearsal-key',
            'webchat_enabled' => true,
            // Off until sanitize.php has cleared the copy, whatever the old install had.
            'bmlt_auth' => false,
        ])->not->toHaveKeys(['helpline_fallback', 'custom_extensions', 'some_contact', 'numeric_contact', 'bmlt_username'])
            // The rows follow yap's default menu: the copy's own is reset, and listed.
            ->not->toHaveKeys(['language', 'language_selections', 'en_US_greeting', 'digit_map_search_type', 'time_format'])
            ->and($reset)->toBe(['language_selections', 'en_US_greeting', 'digit_map_search_type', 'language', 'time_format', 'bmlt_auth'])
            ->and($log)->toContain("rehearsal: reset language_selections to yap's default")
            ->and($log)->toContain('dropped some_contact from the old config.php (it holds a phone number)');
    });

    test('an upgraded copy geocodes with the rehearsal\'s provider and key, never the old install\'s BMLT Geo key', function () {
        $old = [
            'static $geocoding_provider = "bmlt_geo";',
            'static $bmlt_geo_api_key = "geo_production";',
            'static $bmlt_geo_url = "https://geo.production.example";',
            'static $google_maps_api_key = "production-google";',
        ];
        $geocoding = fn (array $written) => array_intersect_key($written, array_flip(['geocoding_provider', 'bmlt_geo_api_key', 'bmlt_geo_url', 'google_maps_api_key']));

        // BMLT Geo: its key, and no Google key at all, not even the old one.
        [$bmltGeo, , $log] = rehearsalUpgradeConfig($old, ['YAP_SETTING_GEOCODING_PROVIDER' => 'bmlt_geo', 'BMLT_GEO_API_KEY' => 'geo_rehearsal', 'GOOGLE_MAPS_API_KEY' => 'rehearsal-google']);
        expect($geocoding($bmltGeo))->toEqual(['geocoding_provider' => 'bmlt_geo', 'bmlt_geo_api_key' => 'geo_rehearsal'])
            ->and($log)->toContain('dropped bmlt_geo_api_key from the old config.php')
            ->not->toContain('geo_production')->not->toContain('geo_rehearsal');

        // Google: yap's default, whatever the old install chose, and no BMLT Geo key even when one is given.
        [$google] = rehearsalUpgradeConfig($old, ['YAP_SETTING_GEOCODING_PROVIDER' => 'google', 'BMLT_GEO_API_KEY' => 'geo_rehearsal', 'GOOGLE_MAPS_API_KEY' => 'rehearsal-google']);
        expect($geocoding($google))->toBe(['google_maps_api_key' => 'rehearsal-google']);

        // Google without a rehearsal key: the old install's Google key is kept, its BMLT Geo key still isn't.
        [$keyless] = rehearsalUpgradeConfig($old, ['YAP_SETTING_GEOCODING_PROVIDER' => 'google', 'BMLT_GEO_API_KEY' => '', 'GOOGLE_MAPS_API_KEY' => '']);
        expect($geocoding($keyless))->toBe(['google_maps_api_key' => 'production-google']);
    });
});

describe('rehearse.sh and docker-compose.yml', function () {
    test('redact() masks the rehearsal\'s numbers and secrets, and any other number however it is written', function () {
        $script = file_get_contents(__DIR__ . '/../../../../docker/rehearsal/rehearse.sh');
        expect(preg_match('/^redact\(\) \{\n.*?^\}\n/ms', $script, $function))->toBe(1);

        $process = proc_open(['bash', '-c', $function[0] . 'redact'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, [
            'PATH' => getenv('PATH'),
            'REHEARSAL_HELPLINE_NUMBER' => '+15550000001',
            'REHEARSAL_TWILIO_AUTH_TOKEN' => 'auth-token-abcdef',
            'REHEARSAL_BMLT_GEO_API_KEY' => 'geo_rehearsal_key',
            'NGROK_DOMAIN' => 'https://rehearsal.ngrok.app',
        ]);
        fwrite($pipes[0], "GET /index.php?Called=%2B15550000001&Caller=%2B19195550123&caller_number=%2b447700900123 token auth-token-abcdef key geo_rehearsal_key host rehearsal.ngrok.app\n");
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        expect(proc_close($process))->toBe(0, $err)
            ->and($out)->toBe("GET /index.php?Called=[HELPLINE_NUMBER]&Caller=[other number]&caller_number=[other number] token [secret] key [secret] host [staging host]\n");
    });

    test('both redactors mask the same secrets', function () {
        $script = file_get_contents(__DIR__ . '/../../../../docker/rehearsal/rehearse.sh');
        expect(preg_match('/for my \$var \(qw\((REHEARSAL_TWILIO_ACCOUNT_SID[^)]*)\)/', $script, $list))->toBe(1);

        // rehearse.sh masks the account SID as a secret, the PHP redactor by its own label.
        expect(array_values(array_diff(preg_split('/\s+/', $list[1]), ['REHEARSAL_TWILIO_ACCOUNT_SID'])))
            ->toEqualCanonicalizing(App\Rehearsal\RehearsalConfig::MASKED_SECRETS);
    });

    test('rehearse.sh refuses an unknown geocoding provider, and BMLT Geo without its key, before it starts anything', function (string $provider, string $key, string $message) {
        $process = proc_open(['bash', __DIR__ . '/../../../../docker/rehearsal/rehearse.sh', '--release', 'none'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, [
            'PATH' => getenv('PATH'), 'HOME' => '/nonexistent', 'REHEARSAL_ENV_FILE' => '/dev/null',
            'REHEARSAL_TWILIO_ACCOUNT_SID' => 'fake', 'REHEARSAL_TWILIO_AUTH_TOKEN' => 'fake',
            // Missing on purpose: whatever else breaks, this run stops here.
            'NGROK_AUTHTOKEN' => '',
            'REHEARSAL_GEOCODING_PROVIDER' => $provider, 'REHEARSAL_BMLT_GEO_API_KEY' => $key,
        ]);
        $out = stream_get_contents($pipes[1]);

        expect(proc_close($process))->toBe(2)->and($out)->toContain($message)->not->toContain('downloading');
    })->with([
        'unknown' => ['bing', '', 'REHEARSAL_GEOCODING_PROVIDER must be google or bmlt_geo'],
        'BMLT Geo, any case, no key' => ['BMLT_Geo', '', 'Set NGROK_AUTHTOKEN REHEARSAL_BMLT_GEO_API_KEY (see'],
        'BMLT Geo with its key' => ['bmlt_geo', 'geo_fake', 'Set NGROK_AUTHTOKEN (see'],
        'Google needs no BMLT Geo key' => ['', '', 'Set NGROK_AUTHTOKEN (see'],
    ]);

    test('rehearse.sh refuses a subfolder that could leave the web root or hit the robot, before it starts anything', function (string $folder) {
        $process = proc_open(['bash', __DIR__ . '/../../../../docker/rehearsal/rehearse.sh', '--release', 'none', '--subfolder', $folder], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, [
            'PATH' => getenv('PATH'), 'HOME' => '/nonexistent', 'REHEARSAL_ENV_FILE' => '/dev/null',
            'REHEARSAL_TWILIO_ACCOUNT_SID' => 'fake', 'REHEARSAL_TWILIO_AUTH_TOKEN' => 'fake', 'NGROK_AUTHTOKEN' => 'fake',
        ]);
        $out = stream_get_contents($pipes[1]);

        expect(proc_close($process))->toBe(2)->and($out)->toContain('--subfolder takes a path like yap')->not->toContain('downloading');
    })->with(['../etc', 'yap/../..', '__rehearsal', 'my yap', '.hidden']);

    test('the staging container installs yap, writes its config and pings it in the subfolder', function () {
        $root = __DIR__ . '/../../../../docker/rehearsal';
        $entrypoint = file_get_contents("{$root}/entrypoint.sh");
        $compose = file_get_contents("{$root}/docker-compose.yml");
        $script = file_get_contents("{$root}/rehearse.sh");
        $spec = file_get_contents(__DIR__ . '/../../../e2e/rehearsal/admin.spec.js');

        expect($entrypoint)->toContain('YAP_DIR="$DOCROOT${YAP_SUBFOLDER:+/$YAP_SUBFOLDER}"')
            ->toContain('cp -a "$package"/. "$YAP_DIR"/')
            ->toContain('yap-rehearsal-write-config.php "$YAP_DIR/config.php"')
            ->toContain('"http://127.0.0.1$YAP_PATH/ping"')
            ->not->toContain('http://127.0.0.1/ping')
            ->not->toContain('"$DOCROOT/config.php"')
            ->and($compose)->toContain('YAP_SUBFOLDER: ${YAP_SUBFOLDER:-}')
            ->toContain('YAP_REHEARSAL_CONFIG: ${YAP_REHEARSAL_CONFIG:-/var/www/html/config.php}')
            // Twilio, the admin API and the browser all reach yap in the subfolder; the robot stays at the root.
            ->and($script)->toContain('export REHEARSAL_BASE_URL="$PUBLIC_URL$SUB_PATH"')
            ->toContain('export REHEARSAL_ADMIN_URL="$LOCAL_URL$SUB_PATH"')
            ->toContain('export REHEARSAL_ROBOT_URL="$PUBLIC_URL/__rehearsal/index.php"')
            ->not->toContain('include "/var/www/html/config.php"')
            // A path from the site root would leave the subfolder.
            ->and($spec)->not->toMatch("/goto\\('\\//")
            ->not->toContain("fetch('/");
    });

    test('the staging container keeps only the selected provider\'s key in its environment', function (string $provider, string $expected) {
        $entrypoint = file_get_contents(__DIR__ . '/../../../../docker/rehearsal/entrypoint.sh');
        expect(preg_match('/^case "\$\{YAP_SETTING_GEOCODING_PROVIDER.*?^esac\n/ms', $entrypoint, $case))->toBe(1);

        $process = proc_open(['sh', '-c', $case[0] . 'printf "%s|%s" "${GOOGLE_MAPS_API_KEY-unset}" "${BMLT_GEO_API_KEY-unset}"'], [1 => ['pipe', 'w']], $pipes, null, [
            'PATH' => getenv('PATH'), 'YAP_SETTING_GEOCODING_PROVIDER' => $provider, 'GOOGLE_MAPS_API_KEY' => 'g', 'BMLT_GEO_API_KEY' => 'b',
        ]);
        $out = stream_get_contents($pipes[1]);

        expect(proc_close($process))->toBe(0)->and($out)->toBe($expected);
    })->with([['google', 'g|unset'], ['bmlt_geo', 'unset|b']]);

    test('ngrok loads the image\'s config, so its API listens where the published port reaches it', function () {
        $compose = file_get_contents(__DIR__ . '/../../../../docker/rehearsal/docker-compose.yml');
        expect(preg_match('/^  ngrok:\n(.*?)(?=^  \S|\z)/ms', $compose, $service))->toBe(1);
        preg_match_all('/exec ngrok [^;]*/', $service[1], $commands);

        // With the image's entrypoint replaced, every ngrok command must pass
        // the config that sets web_addr 0.0.0.0:4040 (ngrok 3 has no flag for it).
        expect($commands[0])->not->toBeEmpty();
        foreach ($commands[0] as $command) {
            expect($command)->toContain('--config /var/lib/ngrok/ngrok.yml');
        }
    });

    test('--down stubs every variable docker-compose.yml requires, so it works in a fresh shell', function () {
        $root = __DIR__ . '/../../../../docker/rehearsal';
        preg_match_all('/\$\{([A-Z_]+):\?/', file_get_contents("{$root}/docker-compose.yml"), $required);
        expect(preg_match('/^tear_down_kept\(\) \{\n(.*?)"\$\{COMPOSE\[@\]\}" down/ms', file_get_contents("{$root}/rehearse.sh"), $stubs))->toBe(1);
        preg_match_all('/([A-Z_]+)=\S/', $stubs[1], $stubbed);

        expect($required[1])->not->toBeEmpty()
            ->and(array_values(array_diff(array_unique($required[1]), $stubbed[1])))->toBe([]);
    });

    test('every line of rehearsal.env.example loads in bash once uncommented', function () {
        $example = file_get_contents(__DIR__ . '/../../../../docker/rehearsal/rehearsal.env.example');
        $uncommented = preg_replace('/^# (REHEARSAL_[A-Z_]+=)/m', '$1', $example);
        $file = tempnam(sys_get_temp_dir(), 'rehearsal-env');
        file_put_contents($file, $uncommented);

        $process = proc_open(['bash', '-c', 'set -eu; set -a; source "$1"; set +a; printf "%s|%s" "$REHEARSAL_PROVINCE" "$REHEARSAL_CITY"', 'bash', $file], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['PATH' => getenv('PATH')]);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $status = proc_close($process);
        unlink($file);

        expect($status)->toBe(0, $err)->and($out)->toBe('New York|Geneva');
    });

    test('never set a variable yap:rehearse reads for anything but what yap:rehearse reads it as', function () {
        $root = __DIR__ . '/../../../..';
        preg_match_all("/\\\$env\\('([A-Z_]+)'/", file_get_contents("{$root}/src/app/Rehearsal/RehearsalConfig.php"), $read);
        $script = file_get_contents("{$root}/docker/rehearsal/rehearse.sh");
        preg_match_all('/(?:^|\s|export\s+)(REHEARSAL_[A-Z_]+)=/m', $script, $assigned);
        preg_match_all('/\$\{(REHEARSAL_[A-Z_]+)/', file_get_contents("{$root}/docker/rehearsal/docker-compose.yml"), $interpolated);

        // Handed from the script to yap:rehearse on purpose, or given to the
        // container with the same meaning.
        $handoffs = [
            'REHEARSAL_BASE_URL', 'REHEARSAL_ADMIN_URL', 'REHEARSAL_ROBOT_URL', 'REHEARSAL_ROBOT_POLL_URL', 'REHEARSAL_MAILPIT_URL',
            'REHEARSAL_ROBOT_TOKEN', 'REHEARSAL_ADMIN_USERNAME', 'REHEARSAL_ADMIN_PASSWORD',
            'REHEARSAL_TWILIO_ACCOUNT_SID', 'REHEARSAL_TWILIO_AUTH_TOKEN', 'REHEARSAL_GOOGLE_MAPS_API_KEY',
            'REHEARSAL_GEOCODING_PROVIDER', 'REHEARSAL_BMLT_GEO_API_KEY',
        ];
        $shared = array_values(array_intersect(array_unique([...$assigned[1], ...$interpolated[1]]), $read[1]));

        expect(array_diff($shared, $handoffs))->toBe([])
            ->and($read[1])->toContain('REHEARSAL_ZIP')
            ->and($assigned[1])->toContain('REHEARSAL_RELEASE_ZIP');
    });
});
