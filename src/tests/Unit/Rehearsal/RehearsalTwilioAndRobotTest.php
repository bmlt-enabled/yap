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

    test('refuses a number on a SIP trunk', function () {
        $this->world->numbers['+15550000001']->trunkSid = 'TK123';
        $this->guard->snapshot(['helpline' => '+15550000001'], $this->file);
    })->throws(RehearsalFailed::class, 'SIP trunk');

    test('only repoints numbers from the snapshot, and clears an application SID', function () {
        $this->guard->snapshot(['helpline' => '+15550000001'], $this->file);
        $this->guard->point('helpline', ['voiceUrl' => 'https://staging.test/index.php']);

        expect($this->world->numberUpdates[0]['fields'])->toBe([
            'voiceUrl' => 'https://staging.test/index.php', 'voiceMethod' => 'POST', 'voiceApplicationSid' => '',
        ]);

        $this->guard->point('production', ['voiceUrl' => 'https://staging.test/index.php']);
    })->throws(RehearsalFailed::class, 'Refusing to change the production number');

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

    test('serves a playable tone for the custom extensions greeting', function () {
        expect(Audio::format(YapRehearsalRobot\tone()))->toBe('wav');
    });
});
