<?php

use App\Constants\CycleAlgorithm;
use App\Constants\SpecialPhoneNumber;
use App\Constants\TwilioCallStatus;
use App\Constants\VolunteerGender;
use App\Constants\VolunteerResponderOption;
use App\Constants\VolunteerRoutingType;
use App\Constants\VolunteerType;
use App\Models\ConfigData;
use App\Services\SettingsService;
use App\Services\TwilioService;
use App\Services\VolunteerService;
use App\Structures\ServiceBodyCallHandling;
use App\Structures\VolunteerRoutingParameters;
use Tests\FakeTwilioHttpClient;
use Twilio\Exceptions\RestException;

/**
 * bmlt-enabled/yap#1738: a volunteer yap already has on a call is skipped
 * instead of being dialed for a second caller.
 */

const BUSY_V1 = '(555) 111-3001';
const BUSY_V2 = '(555) 111-3002';
const BUSY_V3 = '(555) 111-3003';
const BUSY_V1_E164 = '+15551113001';
const BUSY_V2_E164 = '+15551113002';
const BUSY_V3_E164 = '+15551113003';
const BUSY_HELPLINE = '+12125551212';
const BUSY_CALLER = '+17778889999';

function busyVolunteer(string $name, string $phoneNumber): array
{
    $shifts = [];
    foreach (range(1, 7) as $day) {
        $shifts[] = [
            'day' => $day,
            'tz' => 'America/New_York',
            'start_time' => '12:00 AM',
            'end_time' => '11:59 PM',
        ];
    }

    return [
        'volunteer_name' => $name,
        'volunteer_phone_number' => $phoneNumber,
        'volunteer_gender' => VolunteerGender::UNSPECIFIED,
        'volunteer_responder' => VolunteerResponderOption::UNSPECIFIED,
        'volunteer_notes' => '',
        'volunteer_enabled' => true,
        'volunteer_shift_schedule' => base64_encode(json_encode($shifts)),
    ];
}

function busyRoutingParameters(string $serviceBodyId, int $algorithm, int $tracker = 0): VolunteerRoutingParameters
{
    $params = new VolunteerRoutingParameters();
    $params->service_body_id = $serviceBodyId;
    $params->tracker = $tracker;
    $params->cycle_algorithm = $algorithm;
    $params->volunteer_type = VolunteerType::PHONE;
    $params->volunteer_gender = VolunteerGender::UNSPECIFIED;
    $params->volunteer_responder = VolunteerResponderOption::UNSPECIFIED;
    $params->volunteer_language = 'en-US';

    return $params;
}

/** A call as CallList::read() returns it: only to and from are read. */
function busyCall(string $to, string $from): object
{
    return (object) ['to' => $to, 'from' => $from, 'status' => TwilioCallStatus::INPROGRESS];
}

beforeEach(function () {
    $this->twilioClient = mock('Twilio\Rest\Client', [
        'username' => 'fake',
        'password' => 'fake',
        'httpClient' => new FakeTwilioHttpClient(),
    ])->makePartial();
    $this->twilioService = mock(TwilioService::class)->makePartial();
    $this->serviceBodyId = '4400';
    $this->conferenceName = 'abc';
    $this->callSid = 'abc';

    $settingsService = new SettingsService();
    app()->instance(SettingsService::class, $settingsService);
    app()->instance(TwilioService::class, $this->twilioService);
    $this->twilioService->shouldReceive('client')->withArgs([])->andReturn($this->twilioClient);
    $this->twilioService->shouldReceive('settings')->andReturn($settingsService);

    $this->seedCallHandling = function (int $algorithm, bool $smsNotification = false) {
        $callHandling = new ServiceBodyCallHandling();
        $callHandling->volunteer_routing = VolunteerRoutingType::VOLUNTEERS;
        $callHandling->service_body_id = $this->serviceBodyId;
        $callHandling->volunteer_routing_enabled = true;
        $callHandling->call_strategy = $algorithm;
        $callHandling->volunteer_sms_notification_enabled = $smsNotification;
        if ($smsNotification) {
            $callHandling->volunteer_sms_notification = 'sms_notification';
        }

        ConfigData::createServiceBodyCallHandling($this->serviceBodyId, $callHandling);
    };

    ConfigData::createVolunteers($this->serviceBodyId, [
        busyVolunteer('One', BUSY_V1),
        busyVolunteer('Two', BUSY_V2),
        busyVolunteer('Three', BUSY_V3),
    ]);

    // Picks the next volunteer with $busy as the numbers on calls, each on a call with the helpline.
    $this->pick = function (VolunteerRoutingParameters $params, array $busy) {
        return app(VolunteerService::class)->getHelplineVolunteer($params, fn () => array_fill_keys($busy, [BUSY_HELPLINE]));
    };
});

/*
|--------------------------------------------------------------------------
| Linear, then voicemail
|--------------------------------------------------------------------------
*/

test('linear: a busy volunteer is skipped and the tracker moves to the next one', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);

    $volunteer = ($this->pick)($params, [BUSY_V1_E164, BUSY_HELPLINE]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V2)
        ->and($params->tracker)->toBe(1);
});

test('linear: several busy volunteers in a row are all skipped', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);

    $volunteer = ($this->pick)($params, [BUSY_V1_E164, BUSY_V2_E164]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V3)
        ->and($params->tracker)->toBe(2);
});

test('linear: a busy volunteer later in the list is skipped from the tracker on', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, tracker: 1);

    $volunteer = ($this->pick)($params, [BUSY_V2_E164]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V3)
        ->and($params->tracker)->toBe(2);
});

test('linear: when everyone left is busy the caller goes to voicemail', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, tracker: 1);

    $volunteer = ($this->pick)($params, [BUSY_V2_E164, BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBe(SpecialPhoneNumber::VOICE_MAIL);
});

test('then voicemail: when everyone is busy the caller goes to voicemail', function (int $algorithm) {
    $params = busyRoutingParameters($this->serviceBodyId, $algorithm);

    $volunteer = ($this->pick)($params, [BUSY_V1_E164, BUSY_V2_E164, BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBe(SpecialPhoneNumber::VOICE_MAIL);
})->with([
    'linear' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
    'random' => CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
]);

test('linear: nobody busy dials the volunteer at the tracker, as before', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, tracker: 1);

    $volunteer = ($this->pick)($params, [BUSY_HELPLINE, BUSY_CALLER]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V2)
        ->and($params->tracker)->toBe(1);
});

test('linear: past the end of the list goes to voicemail without asking who is busy', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, tracker: 3);
    $asked = 0;

    $volunteer = app(VolunteerService::class)->getHelplineVolunteer($params, function () use (&$asked) {
        $asked++;
        return [];
    });

    expect($volunteer->phoneNumber)->toBe(SpecialPhoneNumber::VOICE_MAIL)
        ->and($asked)->toBe(0);
});

test('the busy numbers are asked for once per dial step', function (int $algorithm) {
    $params = busyRoutingParameters($this->serviceBodyId, $algorithm);
    $asked = 0;

    app(VolunteerService::class)->getHelplineVolunteer($params, function () use (&$asked) {
        $asked++;
        return [BUSY_V1_E164 => [BUSY_HELPLINE], BUSY_V2_E164 => [BUSY_HELPLINE]];
    });

    expect($asked)->toBe(1);
})->with([
    'linear' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
    'linear, loop forever' => CycleAlgorithm::LINEAR_LOOP_FOREVER,
    'random, loop forever' => CycleAlgorithm::RANDOM_LOOP_FOREVER,
    'random, then voicemail' => CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
    'blasting' => CycleAlgorithm::BLASTING,
]);

/*
|--------------------------------------------------------------------------
| Random, then voicemail
|--------------------------------------------------------------------------
*/

test('random: a busy volunteer in the shuffled order is skipped', function () {
    // The order is shuffled once per call and kept in the session.
    $active = app(VolunteerService::class)->getHelplineVolunteersActiveNow(
        busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL)
    );
    $byNumber = collect($active)->keyBy('contact');
    session()->put('volunteers_randomized', [$byNumber[BUSY_V3], $byNumber[BUSY_V1], $byNumber[BUSY_V2]]);

    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL);
    $volunteer = ($this->pick)($params, [BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V1)
        ->and($params->tracker)->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Loop forever
|--------------------------------------------------------------------------
*/

test('linear, loop forever: a busy volunteer is skipped, wrapping round the list', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_LOOP_FOREVER, tracker: 5);

    // Tracker 5 is volunteer 3 (5 % 3 == 2), who is busy; next round is volunteer 1.
    $volunteer = ($this->pick)($params, [BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V1)
        ->and($params->tracker)->toBe(6);
});

test('linear, loop forever: when everyone is busy the volunteer at the tracker is dialed as before', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::LINEAR_LOOP_FOREVER, tracker: 4);

    $volunteer = ($this->pick)($params, [BUSY_V1_E164, BUSY_V2_E164, BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V2)
        ->and($params->tracker)->toBe(4);
});

test('random, loop forever: only volunteers who are free are picked', function () {
    foreach (range(1, 20) as $attempt) {
        $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::RANDOM_LOOP_FOREVER, tracker: $attempt);

        expect(($this->pick)($params, [BUSY_V1_E164, BUSY_V3_E164])->phoneNumber)->toBe(BUSY_V2);
    }
});

test('random, loop forever: when everyone is busy someone is still dialed', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::RANDOM_LOOP_FOREVER);

    $volunteer = ($this->pick)($params, [BUSY_V1_E164, BUSY_V2_E164, BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBeIn([BUSY_V1, BUSY_V2, BUSY_V3]);
});

/*
|--------------------------------------------------------------------------
| Blasting
|--------------------------------------------------------------------------
*/

test('blasting: busy volunteers are left out of the blast', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::BLASTING);

    $volunteer = ($this->pick)($params, [BUSY_V2_E164]);

    expect($volunteer->phoneNumber)->toBe(BUSY_V1 . ',' . BUSY_V3);
});

test('blasting: when everyone is busy the caller goes to voicemail', function () {
    $params = busyRoutingParameters($this->serviceBodyId, CycleAlgorithm::BLASTING);

    $volunteer = ($this->pick)($params, [BUSY_V1_E164, BUSY_V2_E164, BUSY_V3_E164]);

    expect($volunteer->phoneNumber)->toBe(SpecialPhoneNumber::VOICE_MAIL);
});

/*
|--------------------------------------------------------------------------
| TwilioService::busyNumbers()
|--------------------------------------------------------------------------
*/

test('busy numbers are both ends of every in-progress call on the account, each with who it is talking to', function () {
    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')
        ->with(['status' => TwilioCallStatus::INPROGRESS])
        ->once()
        ->andReturn([
            busyCall(BUSY_V1_E164, BUSY_HELPLINE),
            busyCall(BUSY_HELPLINE, BUSY_CALLER),
            busyCall(BUSY_V1_E164, BUSY_HELPLINE),
        ]);
    $this->twilioClient->calls = $callList;

    expect(app(TwilioService::class)->busyNumbers())->toBe([
        BUSY_V1_E164 => [BUSY_HELPLINE],
        BUSY_HELPLINE => [BUSY_V1_E164, BUSY_CALLER],
        BUSY_CALLER => [BUSY_HELPLINE],
    ]);
});

test('busy numbers fail open: a failed lookup means nobody is busy', function () {
    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')
        ->andThrow(new RestException('[HTTP 503] Unable to fetch page', 503, 503));
    $this->twilioClient->calls = $callList;

    expect(app(TwilioService::class)->busyNumbers())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Through the dialer
|--------------------------------------------------------------------------
*/

test('the dialer skips a busy volunteer and the next status callback carries on after them', function () {
    session()->put('override_service_body_id', $this->serviceBodyId);
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);

    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')
        ->with(['status' => TwilioCallStatus::INPROGRESS])
        ->once()
        ->andReturn([busyCall(BUSY_V1_E164, BUSY_HELPLINE)]);
    $this->twilioClient->calls = $callList;

    $config = $this->call('GET', '/helpline-dialer.php', [
        'Debug' => '1',
        'SearchType' => '1',
        'Called' => BUSY_HELPLINE,
        'FriendlyName' => $this->conferenceName,
    ])->assertStatus(200)->json();

    expect($config['volunteer']['phoneNumber'])->toBe(BUSY_V2)
        ->and($config['options']['statusCallback'])->toContain('&tracker=2&');
});

test('the dialer fails open when the busy lookup fails', function () {
    session()->put('override_service_body_id', $this->serviceBodyId);
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);

    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')
        ->andThrow(new RestException('[HTTP 503] Unable to fetch page', 503, 503));
    $this->twilioClient->calls = $callList;

    $config = $this->call('GET', '/helpline-dialer.php', [
        'Debug' => '1',
        'SearchType' => '1',
        'Called' => BUSY_HELPLINE,
        'FriendlyName' => $this->conferenceName,
    ])->assertStatus(200)->json();

    expect($config['volunteer']['phoneNumber'])->toBe(BUSY_V1)
        ->and($config['options']['statusCallback'])->toContain('&tracker=1&');
});

test('a skipped volunteer is neither dialed nor sent the incoming call text', function () {
    session()->put('override_service_body_id', $this->serviceBodyId);
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, smsNotification: true);

    $conferenceList = mock('Twilio\Rest\Api\V2010\Account\ConferenceList');
    $conferenceList->shouldReceive('read')
        ->with(['friendlyName' => $this->conferenceName, 'status' => 'in-progress'])
        ->andReturn([(object) ['status' => 'in-progress', 'sid' => $this->conferenceName]]);
    $this->twilioClient->conferences = $conferenceList;

    $conferenceContext = mock('Twilio\Rest\Api\V2010\Account\ConferenceContext');
    $participantList = mock('Twilio\Rest\Api\V2010\Account\Conference\ParticipantList');
    $participantList->shouldReceive('read')->andReturn([(object) ['callSid' => $this->callSid]]);
    $conferenceContext->participants = $participantList;
    $this->twilioClient->shouldReceive('conferences')->with($this->conferenceName)->andReturn($conferenceContext);

    $callerCall = mock('Twilio\Rest\Api\V2010\Account\CallInstance')->makePartial();
    $callerCall->from = BUSY_CALLER;
    $callContext = mock('Twilio\Rest\Api\V2010\Account\CallContext');
    $callContext->shouldReceive('fetch')->andReturn($callerCall);
    $this->twilioClient->shouldReceive('calls')->with($this->callSid)->andReturn($callContext);

    // Volunteer 1 is on another caller's call; nobody else is.
    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')
        ->with(['status' => TwilioCallStatus::INPROGRESS])
        ->once()
        ->andReturn([
            busyCall(BUSY_V1_E164, BUSY_HELPLINE),
            busyCall(BUSY_HELPLINE, '+16665554444'),
            busyCall(BUSY_HELPLINE, BUSY_CALLER),
        ]);
    $callList->shouldReceive('create')
        ->once()
        ->withArgs(function ($to, $from, $options) {
            return $to === BUSY_V2 && str_contains($options['statusCallback'], '&tracker=2&');
        });
    $this->twilioClient->calls = $callList;

    $messageList = mock('Twilio\Rest\Api\V2010\Account\MessageList');
    $messageList->shouldReceive('create')->once()->with(BUSY_V2, Mockery::any());
    $this->twilioClient->messages = $messageList;

    $this->call('GET', '/helpline-dialer.php', [
        'CallSid' => $this->callSid,
        'SearchType' => '1',
        'Called' => BUSY_HELPLINE,
        'Caller' => BUSY_CALLER,
        'FriendlyName' => $this->conferenceName,
        'StatusCallbackEvent' => 'participant-join',
        'SequenceNumber' => 1,
    ])->assertStatus(200);
});
