<?php

use App\Constants\CycleAlgorithm;
use App\Constants\SpecialPhoneNumber;
use App\Constants\TwilioCallStatus;
use App\Constants\VolunteerGender;
use App\Constants\VolunteerResponderOption;
use App\Constants\VolunteerRoutingType;
use App\Constants\VolunteerType;
use App\Http\Controllers\CallFlowController;
use App\Models\ConfigData;
use App\Services\ChatSessionService;
use App\Services\MeetingResultsService;
use App\Services\RootServerService;
use App\Services\SettingsService;
use App\Services\TwilioService;
use App\Services\VolunteerClaimService;
use App\Services\VolunteerService;
use App\Structures\Group;
use App\Structures\ServiceBodyCallHandling;
use App\Structures\VolunteerRoutingParameters;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\FakeTwilioHttpClient;
use Twilio\Exceptions\RestException;

/**
 * bmlt-enabled/yap#1331: a helpline call texts and calls each volunteer once.
 * A volunteer on two overlapping shifts was in the dial list twice, and a
 * dialer callback Twilio delivered twice was acted on twice.
 */

const DUP_V1 = '(555) 111-1331';
const DUP_V1_E164 = '+15551111331';
const DUP_V2 = '(555) 111-1332';
const DUP_V3 = '(555) 111-1333';
const DUP_HELPLINE = '+12125551331';
const DUP_CALLER = '+17775551331';

/** A volunteer on shift all day, every day, $shiftsPerDay times over. */
function dupVolunteer(string $name, string $phoneNumber, int $shiftsPerDay = 1, int $responder = VolunteerResponderOption::UNSPECIFIED, string $type = VolunteerType::PHONE): array
{
    $shifts = [];
    foreach (range(1, 7) as $day) {
        foreach (range(1, $shiftsPerDay) as $ignored) {
            $shifts[] = ['day' => $day, 'tz' => 'America/New_York', 'start_time' => '12:00 AM', 'end_time' => '11:59 PM', 'type' => $type];
        }
    }

    return [
        'volunteer_name' => $name,
        'volunteer_phone_number' => $phoneNumber,
        'volunteer_gender' => VolunteerGender::UNSPECIFIED,
        'volunteer_responder' => $responder,
        'volunteer_notes' => '',
        'volunteer_enabled' => true,
        'volunteer_shift_schedule' => base64_encode(json_encode($shifts)),
    ];
}

function dupRoutingParameters(string $serviceBodyId, int $algorithm, int $tracker = 0): VolunteerRoutingParameters
{
    $params = new VolunteerRoutingParameters();
    $params->service_body_id = $serviceBodyId;
    $params->tracker = $tracker;
    $params->cycle_algorithm = $algorithm;
    $params->volunteer_type = VolunteerType::PHONE;
    $params->volunteer_language = 'en-US';

    return $params;
}

beforeEach(function () {
    $this->serviceBodyId = '1331';
    session()->put('override_service_body_id', $this->serviceBodyId);

    $this->twilioClient = mock('Twilio\Rest\Client', [
        'username' => 'fake',
        'password' => 'fake',
        'httpClient' => new FakeTwilioHttpClient(),
    ])->makePartial();
    $twilioService = mock(TwilioService::class)->makePartial();
    $settingsService = $this->settingsService = new SettingsService();
    app()->instance(SettingsService::class, $settingsService);
    app()->instance(TwilioService::class, $twilioService);
    $twilioService->shouldReceive('client')->withArgs([])->andReturn($this->twilioClient);
    $twilioService->shouldReceive('settings')->andReturn($settingsService);

    $this->seedCallHandling = function (int $algorithm) {
        $callHandling = new ServiceBodyCallHandling();
        $callHandling->volunteer_routing = VolunteerRoutingType::VOLUNTEERS;
        $callHandling->service_body_id = $this->serviceBodyId;
        $callHandling->volunteer_routing_enabled = true;
        $callHandling->call_strategy = $algorithm;
        $callHandling->volunteer_sms_notification = 'send_sms';
        ConfigData::createServiceBodyCallHandling($this->serviceBodyId, $callHandling);
    };
    $this->seedVolunteers = fn (array $volunteers) => ConfigData::createVolunteers($this->serviceBodyId, $volunteers);

    // The caller is alone in the conference; reading it, or the caller's own
    // call, can be made to fail.
    $this->participantsError = null;
    $this->callerFetchError = null;
    $conferenceList = mock('Twilio\Rest\Api\V2010\Account\ConferenceList');
    $conferenceList->shouldReceive('read')->andReturnUsing(
        fn (array $filter) => [(object) ['status' => 'in-progress', 'sid' => "CF-{$filter['friendlyName']}"]]
    );
    $this->twilioClient->conferences = $conferenceList;
    $this->twilioClient->shouldReceive('conferences')->andReturnUsing(function () {
        $participants = mock('Twilio\Rest\Api\V2010\Account\Conference\ParticipantList');
        $participants->shouldReceive('read')->andReturnUsing(
            fn () => $this->participantsError !== null ? throw $this->participantsError : [(object) ['callSid' => 'caller']]
        );
        $context = mock('Twilio\Rest\Api\V2010\Account\ConferenceContext');
        $context->participants = $participants;

        return $context;
    });

    $this->voicemails = 0;
    $this->twilioClient->shouldReceive('calls')->andReturnUsing(function () {
        $call = mock('Twilio\Rest\Api\V2010\Account\CallInstance')->makePartial();
        $call->from = DUP_CALLER;
        $call->status = TwilioCallStatus::INPROGRESS;
        $context = mock('Twilio\Rest\Api\V2010\Account\CallContext');
        $context->shouldReceive('fetch')->andReturnUsing(
            fn () => $this->callerFetchError !== null ? throw $this->callerFetchError : $call
        );
        $context->shouldReceive('update')->andReturnUsing(function () use ($call) {
            $this->voicemails++;
            return $call;
        });

        return $context;
    });

    // Every volunteer yap dials and texts, and the status callback of each leg.
    $this->dialed = [];
    $this->texted = [];
    $this->legCallbacks = [];
    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')->with(['status' => TwilioCallStatus::INPROGRESS])->andReturn([]);
    $callList->shouldReceive('create')->andReturnUsing(function ($to, $from, $options) {
        $this->dialed[] = $to;
        $this->legCallbacks[] = $options['statusCallback'];
        return mock('Twilio\Rest\Api\V2010\Account\CallInstance');
    });
    $this->twilioClient->calls = $callList;
    $messageList = mock('Twilio\Rest\Api\V2010\Account\MessageList');
    $messageList->shouldReceive('create')->andReturnUsing(function ($to) {
        $this->texted[] = $to;
        return mock('Twilio\Rest\Api\V2010\Account\MessageInstance');
    });
    $this->twilioClient->messages = $messageList;

    // The conference's first participant-join, which starts the dialer.
    $this->callerJoins = fn (string $conference = 'first') => $this->call('GET', '/helpline-dialer.php', [
        'CallSid' => 'caller',
        'Caller' => DUP_HELPLINE,
        'FriendlyName' => $conference,
        'StatusCallbackEvent' => 'participant-join',
        'SequenceNumber' => 1,
    ]);

    // The $nth leg yap dialed (from 0) ends with $status, or rings out.
    $this->legEnds = function (int $nth, string $status) {
        parse_str((string) parse_url($this->legCallbacks[$nth], PHP_URL_QUERY), $query);
        return $this->call('GET', '/helpline-dialer.php', $query + [
            'CallSid' => "leg-{$nth}",
            'CallStatus' => $status,
            'From' => DUP_HELPLINE,
            'To' => $this->dialed[$nth],
            'Called' => $this->dialed[$nth],
        ]);
    };
    $this->legRingsOut = fn (int $nth) => ($this->legEnds)($nth, TwilioCallStatus::NOANSWER)->assertStatus(200);
});

/*
|--------------------------------------------------------------------------
| A volunteer listed twice
|--------------------------------------------------------------------------
*/

test('blasting: a volunteer on two overlapping shifts gets one text and one call', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1, shiftsPerDay: 2), dupVolunteer('Two', DUP_V2)]);

    ($this->callerJoins)()->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1, DUP_V2])
        ->and($this->texted)->toBe([DUP_V1, DUP_V2]);

    // Everyone rang out: the caller still goes to voicemail, once.
    ($this->legRingsOut)(0);
    expect($this->voicemails)->toBe(0);
    ($this->legRingsOut)(1);
    expect($this->voicemails)->toBe(1)
        ->and($this->dialed)->toHaveCount(2);
});

test('linear: a volunteer on two overlapping shifts gets one text and one call, then the next is dialed', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1, shiftsPerDay: 2), dupVolunteer('Two', DUP_V2)]);

    ($this->callerJoins)()->assertStatus(200);
    ($this->legRingsOut)(0);

    expect($this->dialed)->toBe([DUP_V1, DUP_V2])
        ->and($this->texted)->toBe([DUP_V1, DUP_V2]);

    ($this->legRingsOut)(1);
    expect($this->dialed)->toHaveCount(2)
        ->and($this->voicemails)->toBe(1);
});

test('a volunteer listed alone and in a group, with the number typed differently, gets one text and one call', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    $groupId = ConfigData::createGroup($this->serviceBodyId, new Group((object) ['group_name' => 'Group']));
    ConfigData::createGroupVolunteers($this->serviceBodyId, $groupId, [dupVolunteer('One', DUP_V1_E164), dupVolunteer('Two', DUP_V2)]);
    ($this->seedVolunteers)([
        dupVolunteer('One', DUP_V1),
        ['group_id' => $groupId, 'group_enabled' => true],
    ]);

    ($this->callerJoins)()->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1, DUP_V2])
        ->and($this->texted)->toBe([DUP_V1, DUP_V2]);
});

test('each strategy picks from a list with each volunteer once', function (int $algorithm, array $expected) {
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1, shiftsPerDay: 3), dupVolunteer('Two', DUP_V2)]);

    $picked = [];
    foreach (array_keys($expected) as $tracker) {
        $picked[] = app(VolunteerService::class)
            ->getHelplineVolunteer(dupRoutingParameters($this->serviceBodyId, $algorithm, $tracker))->phoneNumber;
    }
    if ($algorithm === CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL) {
        sort($picked);
    }

    expect($picked)->toBe($expected);
})->with([
    'linear, loop forever' => [CycleAlgorithm::LINEAR_LOOP_FOREVER, [DUP_V1, DUP_V2, DUP_V1, DUP_V2]],
    'linear, then voicemail' => [CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [DUP_V1, DUP_V2, SpecialPhoneNumber::VOICE_MAIL]],
    'random, then voicemail' => [CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL, [DUP_V1, DUP_V2, SpecialPhoneNumber::VOICE_MAIL]],
]);

test('a responder on two overlapping shifts is listed once for the voicemail text', function () {
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1, shiftsPerDay: 2, responder: VolunteerResponderOption::ENABLED)]);
    $params = dupRoutingParameters($this->serviceBodyId, CycleAlgorithm::BLASTING);
    $params->volunteer_responder = VolunteerResponderOption::ENABLED;

    expect(array_column(app(VolunteerService::class)->getHelplineVolunteersActiveNow($params), 'contact'))->toBe([DUP_V1]);
});

test('volunteers in two countries whose national digits match are both called', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', '+52 555 111 1331')]);

    ($this->callerJoins)()->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1, '+52 555 111 1331']);
});

/*
|--------------------------------------------------------------------------
| The first participant-join delivered twice
|--------------------------------------------------------------------------
*/

test('the same participant-join delivered twice starts the dialer once', function (int $algorithm, array $expected) {
    ($this->seedCallHandling)($algorithm);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', DUP_V2), dupVolunteer('Three', DUP_V3)]);

    ($this->callerJoins)()->assertStatus(200);
    // Whoever the first delivery rang is free again, so the claims (#540)
    // can't be what keeps the second one from dialing.
    Cache::store(config('session.block_store'))->forget(VolunteerClaimService::claimsKey($this->serviceBodyId));
    ($this->callerJoins)()->assertStatus(200);

    expect($this->dialed)->toBe($expected)
        ->and($this->texted)->toBe($expected);
})->with([
    'blasting' => [CycleAlgorithm::BLASTING, [DUP_V1, DUP_V2, DUP_V3]],
    'linear' => [CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [DUP_V1]],
]);

test('blasting: a repeated participant-join while the volunteers still ring does not send the caller to voicemail', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', DUP_V2)]);

    ($this->callerJoins)()->assertStatus(200);
    ($this->callerJoins)()->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1, DUP_V2])
        ->and($this->voicemails)->toBe(0);
});

test('two callers in two conferences each start the dialer', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', DUP_V2)]);

    ($this->callerJoins)('first')->assertStatus(200);
    ($this->callerJoins)('second')->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1, DUP_V2]);
});

test('a participant-join that failed before anyone was dialed may start the dialer when repeated', function (string $error, int $status) {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1)]);

    $this->$error = new RestException('[HTTP 503] Service unavailable', 503, 503);
    ($this->callerJoins)()->assertStatus($status);
    expect($this->dialed)->toBe([]);

    $this->$error = null;
    ($this->callerJoins)()->assertStatus(200);
    expect($this->dialed)->toBe([DUP_V1])
        ->and($this->texted)->toBe([DUP_V1]);
})->with([
    'reading the conference fails' => ['participantsError', 500],
    'reading the caller fails' => ['callerFetchError', 200],
]);

test('the dialer still starts when the cache cannot be used', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1)]);
    Cache::extend('dup-broken', fn () => Cache::repository(new class extends ArrayStore {
        public function get($key)
        {
            throw new RuntimeException('cache down');
        }

        public function lock($name, $seconds = 0, $owner = null)
        {
            throw new RuntimeException('cache down');
        }
    }));
    config(['cache.stores.dup-broken' => ['driver' => 'dup-broken'], 'session.block_store' => 'dup-broken']);

    ($this->callerJoins)()->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1]);
});

test('a callback is forgotten after an hour, so the list does not grow', function () {
    $claims = app(VolunteerClaimService::class);
    expect($claims->actOnce('1331', 'leg:old'))->toBeTrue()
        ->and($claims->actOnce('1331', 'leg:old'))->toBeFalse();

    $this->travel(VolunteerClaimService::SEEN_SECONDS + 1)->seconds();
    expect($claims->actOnce('1331', 'leg:new'))->toBeTrue()
        ->and(array_keys(Cache::store(config('session.block_store'))->get(VolunteerClaimService::seenKey('1331'))))->toBe(['leg:new']);
});

/*
|--------------------------------------------------------------------------
| A volunteer leg's final status delivered twice
|--------------------------------------------------------------------------
*/

test('a leg\'s final status delivered twice moves on to the next volunteer once', function (int $algorithm, string $status) {
    ($this->seedCallHandling)($algorithm);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', DUP_V2)]);
    ($this->callerJoins)()->assertStatus(200);

    ($this->legEnds)(0, $status)->assertStatus(200);
    ($this->legEnds)(0, $status)->assertStatus(200);

    expect($this->dialed)->toBe([DUP_V1, DUP_V2])
        ->and($this->texted)->toBe([DUP_V1, DUP_V2])
        ->and($this->voicemails)->toBe(0);

    // The next leg's own final status still counts.
    ($this->legEnds)(1, $status)->assertStatus(200);
    expect(count($this->dialed) + $this->voicemails)->toBe(3);
})->with([
    'linear, then voicemail' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
    'linear, loop forever' => CycleAlgorithm::LINEAR_LOOP_FOREVER,
])->with([TwilioCallStatus::NOANSWER, TwilioCallStatus::BUSY, TwilioCallStatus::FAILED, TwilioCallStatus::COMPLETED]);

test('blasting: a no-answer delivered twice counts once, so the caller waits for whoever still rings', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', DUP_V2)]);
    ($this->callerJoins)()->assertStatus(200);

    ($this->legRingsOut)(0);
    ($this->legRingsOut)(0);
    expect($this->voicemails)->toBe(0);

    ($this->legRingsOut)(1);
    ($this->legRingsOut)(1);
    expect($this->voicemails)->toBe(1);
});

test('a leg\'s final status that failed before reaching anyone is acted on when repeated', function (int $algorithm, string $error) {
    ($this->seedCallHandling)($algorithm);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1)]);
    ($this->callerJoins)()->assertStatus(200);

    $this->$error = new RestException('[HTTP 503] Service unavailable', 503, 503);
    ($this->legEnds)(0, TwilioCallStatus::NOANSWER)->assertStatus(500);
    expect($this->voicemails)->toBe(0);

    $this->$error = null;
    ($this->legRingsOut)(0);
    expect($this->voicemails)->toBe(1);
})->with([
    'linear' => [CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, 'participantsError'],
    'blasting' => [CycleAlgorithm::BLASTING, 'callerFetchError'],
]);

/*
|--------------------------------------------------------------------------
| SMS, web chat and voicemail texts
|--------------------------------------------------------------------------
|
| Each says which number it texts from, so a number typed in national format
| is compared in that country: +52 555 111 1331 is not (555) 111-1331.
*/

test('SMS routing and web chat text each volunteer once, and nobody in another country is dropped', function (Closure $request) {
    $callHandling = new ServiceBodyCallHandling();
    $callHandling->volunteer_routing = VolunteerRoutingType::VOLUNTEERS_AND_SMS;
    $callHandling->service_body_id = $this->serviceBodyId;
    $callHandling->sms_strategy = CycleAlgorithm::BLASTING;
    ConfigData::createServiceBodyCallHandling($this->serviceBodyId, $callHandling);
    ($this->seedVolunteers)([
        dupVolunteer('One', DUP_V1, shiftsPerDay: 2, type: VolunteerType::SMS),
        dupVolunteer('One', DUP_V1_E164, type: VolunteerType::SMS),
        dupVolunteer('Two', '+52 555 111 1331', type: VolunteerType::SMS),
    ]);
    $meetingResults = mock(MeetingResultsService::class)->makePartial();
    $meetingResults->shouldReceive('getServiceBodyCoverage')->andReturn((object) ['id' => $this->serviceBodyId, 'name' => 'Area']);
    app()->instance(MeetingResultsService::class, $meetingResults);

    $request->call($this);

    expect(array_values(array_diff($this->texted, [DUP_CALLER])))->toBe([DUP_V1, '+52 555 111 1331']);
})->with([
    'SMS routing' => [function () {
        app(CallFlowController::class)->helplineSms(new Request(['From' => DUP_CALLER, 'To' => DUP_HELPLINE]), 1.0, 1.0);
    }],
    'web chat' => [function () {
        $this->settingsService->set('twilio_number', DUP_HELPLINE);
        expect(app(ChatSessionService::class)->createSession('client', 1.0, 1.0, 'Somewhere', 'hello')['success'])->toBeTrue();
    }],
]);

test('a responder who is also a primary contact gets one voicemail text', function () {
    $callHandling = new ServiceBodyCallHandling();
    $callHandling->volunteer_routing = VolunteerRoutingType::VOLUNTEERS;
    $callHandling->service_body_id = $this->serviceBodyId;
    $callHandling->primary_contact = DUP_V1_E164 . ',' . DUP_V3;
    ConfigData::createServiceBodyCallHandling($this->serviceBodyId, $callHandling);
    ($this->seedVolunteers)([
        dupVolunteer('One', DUP_V1, responder: VolunteerResponderOption::ENABLED),
        dupVolunteer('Two', DUP_V2, responder: VolunteerResponderOption::ENABLED),
    ]);
    $params = dupRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    $params->dialed_from = DUP_HELPLINE;
    session()->put('volunteer_routing_parameters', $params);
    $rootServer = mock(RootServerService::class)->makePartial();
    $rootServer->shouldReceive('getServiceBody')->andReturn((object) ['name' => 'Area']);
    app()->instance(RootServerService::class, $rootServer);

    $this->call('GET', '/voicemail-complete.php', [
        'CallSid' => 'caller',
        'caller_id' => DUP_HELPLINE,
        'caller_number' => DUP_CALLER,
        'RecordingUrl' => 'https://example.org/recording',
    ])->assertStatus(200);

    expect($this->texted)->toBe([DUP_V1_E164, DUP_V3, DUP_V2]);
});

/*
|--------------------------------------------------------------------------
| Re-entry from a blasted leg's callback
|--------------------------------------------------------------------------
*/

test('blasting: a blasted leg ending never dials or texts anyone again', function (string $status) {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);
    ($this->seedVolunteers)([dupVolunteer('One', DUP_V1), dupVolunteer('Two', DUP_V2)]);
    ($this->callerJoins)()->assertStatus(200);

    foreach ([0, 1] as $nth) {
        parse_str((string) parse_url($this->legCallbacks[$nth], PHP_URL_QUERY), $query);
        // Even one carrying what would otherwise start the dialer.
        $this->call('GET', '/helpline-dialer.php', $query + [
            'CallStatus' => $status,
            'SequenceNumber' => 1,
            'FriendlyName' => 'first',
            'From' => DUP_HELPLINE,
            'To' => $this->dialed[$nth],
        ])->assertStatus(200);
    }

    expect($this->dialed)->toHaveCount(2)
        ->and($this->texted)->toHaveCount(2);
})->with(VolunteerClaimService::FINAL_STATUSES);
