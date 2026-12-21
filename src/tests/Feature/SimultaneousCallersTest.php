<?php

use App\Constants\CycleAlgorithm;
use App\Constants\TwilioCallStatus;
use App\Constants\VolunteerGender;
use App\Constants\VolunteerResponderOption;
use App\Constants\VolunteerRoutingType;
use App\Models\ConfigData;
use App\Services\SettingsService;
use App\Services\TwilioService;
use App\Services\VolunteerClaimService;
use App\Structures\ServiceBodyCallHandling;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\FakeTwilioHttpClient;

/**
 * bmlt-enabled/yap#540: callers who ask for a volunteer at the same moment
 * get different volunteers. Twilio lists a call as in-progress only once the
 * volunteer answers, so yap claims a volunteer when it dials them.
 */

const CLAIM_V1 = '(555) 111-5401';
const CLAIM_V2 = '(555) 111-5402';
const CLAIM_V3 = '(555) 111-5403';
const CLAIM_V1_E164 = '+15551115401';
const CLAIM_V2_E164 = '+15551115402';
const CLAIM_HELPLINE = '+12125551540';

function claimVolunteer(string $name, string $phoneNumber): array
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

beforeEach(function () {
    $this->serviceBodyId = '4540';
    session()->put('override_service_body_id', $this->serviceBodyId);

    $this->twilioClient = mock('Twilio\Rest\Client', [
        'username' => 'fake',
        'password' => 'fake',
        'httpClient' => new FakeTwilioHttpClient(),
    ])->makePartial();
    $twilioService = mock(TwilioService::class)->makePartial();
    $settingsService = new SettingsService();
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
        $callHandling->volunteer_sms_notification_enabled = false;

        ConfigData::createServiceBodyCallHandling($this->serviceBodyId, $callHandling);
    };

    ConfigData::createVolunteers($this->serviceBodyId, [
        claimVolunteer('One', CLAIM_V1),
        claimVolunteer('Two', CLAIM_V2),
        claimVolunteer('Three', CLAIM_V3),
    ]);

    // Every caller's conference exists and holds just that caller, unless
    // $this->participants says otherwise.
    $this->participants = 1;
    $conferenceList = mock('Twilio\Rest\Api\V2010\Account\ConferenceList');
    $conferenceList->shouldReceive('read')->andReturnUsing(
        fn (array $filter) => [(object) ['status' => 'in-progress', 'sid' => $filter['friendlyName']]]
    );
    $this->twilioClient->conferences = $conferenceList;
    $this->twilioClient->shouldReceive('conferences')->andReturnUsing(function (string $sid) {
        $participants = mock('Twilio\Rest\Api\V2010\Account\Conference\ParticipantList');
        $participants->shouldReceive('read')->andReturnUsing(
            fn () => array_fill(0, $this->participants, (object) ['callSid' => "caller-{$sid}"])
        );
        $context = mock('Twilio\Rest\Api\V2010\Account\ConferenceContext');
        $context->participants = $participants;

        return $context;
    });

    // Each caller's own call: fetched for its number, updated to send it to voicemail.
    $this->voicemail = [];
    $this->twilioClient->shouldReceive('calls')->andReturnUsing(function (string $sid) {
        $call = mock('Twilio\Rest\Api\V2010\Account\CallInstance')->makePartial();
        $call->from = '+17775550000';
        $context = mock('Twilio\Rest\Api\V2010\Account\CallContext');
        $context->shouldReceive('fetch')->andReturn($call);
        $context->shouldReceive('update')->andReturnUsing(function (array $options) use ($sid) {
            $this->voicemail[] = $sid;
            return mock('Twilio\Rest\Api\V2010\Account\CallInstance');
        });

        return $context;
    });

    // Nobody has answered yet: Twilio lists no in-progress call. Every
    // volunteer yap dials is recorded in $this->dialed.
    $this->dialed = [];
    $callList = mock('Twilio\Rest\Api\V2010\Account\CallList');
    $callList->shouldReceive('read')->with(['status' => TwilioCallStatus::INPROGRESS])->andReturn([]);
    $callList->shouldReceive('create')->andReturnUsing(function ($to, $from, $options) {
        $this->dialed[] = $to;
        return mock('Twilio\Rest\Api\V2010\Account\CallInstance');
    });
    $this->twilioClient->calls = $callList;

    // A caller joins their conference and asks for a volunteer (the
    // conference's first participant-join callback).
    $this->askForVolunteer = function (string $conference) {
        $this->call('GET', '/helpline-dialer.php', [
            'CallSid' => "caller-{$conference}",
            'SearchType' => '1',
            'Called' => CLAIM_HELPLINE,
            'FriendlyName' => $conference,
            'StatusCallbackEvent' => 'participant-join',
            'SequenceNumber' => 1,
        ])->assertStatus(200);
    };

    // A volunteer leg ends, reported to the status callback yap gave it.
    $this->legEnded = function (string $conference, string $volunteerE164, string $status, int $tracker) {
        $this->call('GET', '/helpline-dialer.php', [
            'service_body_id' => $this->serviceBodyId,
            'tracker' => $tracker,
            'FriendlyName' => $conference,
            'OriginalCallerId' => '+17775550000',
            'CallSid' => "leg-{$conference}-{$tracker}",
            'CallStatus' => $status,
            'From' => CLAIM_HELPLINE,
            'Caller' => CLAIM_HELPLINE,
            'To' => $volunteerE164,
            'Called' => $volunteerE164,
        ])->assertStatus(200);
    };

    $this->claimed = fn () => array_map('strval', array_keys(app(VolunteerClaimService::class)->claimedNumbers($this->serviceBodyId)));
});

test('two callers asking at the same moment get different volunteers', function (int $algorithm) {
    ($this->seedCallHandling)($algorithm);

    ($this->askForVolunteer)('first');
    ($this->askForVolunteer)('second');

    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V2])
        ->and(($this->claimed)())->toBe([CLAIM_V1, CLAIM_V2]);
})->with([
    'linear, then voicemail' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
    'linear, loop forever' => CycleAlgorithm::LINEAR_LOOP_FOREVER,
]);

test('random: three callers at the same moment get three different volunteers', function (int $algorithm) {
    ($this->seedCallHandling)($algorithm);

    ($this->askForVolunteer)('first');
    ($this->askForVolunteer)('second');
    ($this->askForVolunteer)('third');

    expect($this->dialed)->toHaveCount(3)
        ->and(array_unique($this->dialed))->toEqualCanonicalizing([CLAIM_V1, CLAIM_V2, CLAIM_V3]);
})->with([
    'random, loop forever' => CycleAlgorithm::RANDOM_LOOP_FOREVER,
    'random, then voicemail' => CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
]);

test('a volunteer is free again once their leg ends, so a loop can come back to them', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_LOOP_FOREVER);

    ($this->askForVolunteer)('first');   // volunteer 1
    ($this->askForVolunteer)('second');  // volunteer 2

    // Volunteer 1 does not answer the first caller: volunteer 2 is ringing for
    // the second caller, so the first caller gets volunteer 3.
    ($this->legEnded)('first', CLAIM_V1_E164, TwilioCallStatus::NOANSWER, tracker: 1);
    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V2, CLAIM_V3])
        ->and(($this->claimed)())->toBe([CLAIM_V2, CLAIM_V3]);

    // Volunteer 3 does not answer either: volunteer 1 is free again.
    ($this->legEnded)('first', '+15551115403', TwilioCallStatus::NOANSWER, tracker: 3);
    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V2, CLAIM_V3, CLAIM_V1]);
});

test('each final status of a volunteer leg releases its claim', function (string $status) {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    ($this->askForVolunteer)('first');
    expect(($this->claimed)())->toBe([CLAIM_V1]);

    // Blasted legs report to the noop callback, which carries the service body.
    $this->call('GET', '/helpline-dialer.php', [
        'noop' => '1',
        'service_body_id' => $this->serviceBodyId,
        'CallSid' => 'leg',
        'CallStatus' => $status,
        'From' => CLAIM_HELPLINE,
        'To' => CLAIM_V1_E164,
    ])->assertStatus(200);

    expect(($this->claimed)())->toBe([]);
})->with([
    TwilioCallStatus::COMPLETED,
    TwilioCallStatus::BUSY,
    TwilioCallStatus::NOANSWER,
    TwilioCallStatus::FAILED,
    TwilioCallStatus::CANCELED,
]);

test('a status that is not final keeps the claim', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    ($this->askForVolunteer)('first');

    $this->call('GET', '/helpline-dialer.php', [
        'noop' => '1',
        'service_body_id' => $this->serviceBodyId,
        'CallStatus' => TwilioCallStatus::RINGING,
        'From' => CLAIM_HELPLINE,
        'To' => CLAIM_V1_E164,
    ])->assertStatus(200);

    expect(($this->claimed)())->toBe([CLAIM_V1]);
});

test('a canceled leg on the regular status callback releases its claim', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    ($this->askForVolunteer)('first');

    ($this->legEnded)('first', CLAIM_V1_E164, TwilioCallStatus::CANCELED, tracker: 1);

    expect(($this->claimed)())->toBe([])
        ->and($this->dialed)->toBe([CLAIM_V1]);
});

test('blasting: numbers another blast is ringing are left out, and freed when their leg ends', function () {
    ($this->seedCallHandling)(CycleAlgorithm::BLASTING);

    ($this->askForVolunteer)('first');
    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V2, CLAIM_V3]);

    // Everyone is ringing for the first caller: the second goes to voicemail.
    ($this->askForVolunteer)('second');
    expect($this->dialed)->toHaveCount(3)
        ->and($this->voicemail)->toBe(['caller-second']);

    // Volunteer 2 turns the first blast down: a third caller rings only them.
    $this->call('GET', '/helpline-dialer.php', [
        'noop' => '1',
        'service_body_id' => $this->serviceBodyId,
        'CallStatus' => TwilioCallStatus::COMPLETED,
        'From' => CLAIM_HELPLINE,
        'To' => CLAIM_V2_E164,
    ])->assertStatus(200);
    ($this->askForVolunteer)('third');

    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V2, CLAIM_V3, CLAIM_V2]);
});

test('an expired claim frees the volunteer', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    ($this->askForVolunteer)('first');

    // The default ring timeout is 20 seconds.
    $this->travel(20 + VolunteerClaimService::GRACE_SECONDS + 1)->seconds();
    ($this->askForVolunteer)('second');

    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V1]);
});

test('if the lock cannot be taken the volunteer is still dialed', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    Sleep::fake(syncWithCarbon: true);
    Cache::lock(VolunteerClaimService::lockKey($this->serviceBodyId), 60)->acquire();

    ($this->askForVolunteer)('first');

    expect($this->dialed)->toBe([CLAIM_V1]);
});

test('if the cache cannot hold claims calls route as before', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    Cache::partialMock()->shouldReceive('get')
        ->with(VolunteerClaimService::claimsKey($this->serviceBodyId))
        ->andThrow(new RuntimeException('cache is down'));

    ($this->askForVolunteer)('first');
    ($this->askForVolunteer)('second');

    expect($this->dialed)->toBe([CLAIM_V1, CLAIM_V1]);
});

test('a volunteer chosen for a caller who already hung up is not left claimed', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    $this->participants = 0;

    ($this->askForVolunteer)('first');

    expect($this->dialed)->toBe([])
        ->and(($this->claimed)())->toBe([]);
});

test('the debug view of the call config claims nobody', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);

    $config = $this->call('GET', '/helpline-dialer.php', [
        'Debug' => '1',
        'SearchType' => '1',
        'Called' => CLAIM_HELPLINE,
        'FriendlyName' => 'first',
    ])->assertStatus(200)->json();

    expect($config['volunteer']['phoneNumber'])->toBe(CLAIM_V1)
        ->and(($this->claimed)())->toBe([]);
});

test('the debug view skips volunteers another call has claimed', function () {
    ($this->seedCallHandling)(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL);
    app(VolunteerClaimService::class)->claim($this->serviceBodyId, [CLAIM_V1], 20);

    $config = $this->call('GET', '/helpline-dialer.php', [
        'Debug' => '1',
        'SearchType' => '1',
        'Called' => CLAIM_HELPLINE,
        'FriendlyName' => 'first',
    ])->assertStatus(200)->json();

    expect($config['volunteer']['phoneNumber'])->toBe(CLAIM_V2)
        ->and($config['options']['statusCallback'])->toContain('&tracker=2&');
});

test('a volunteer dialed twice holds two claims, and each leg releases one', function () {
    $claims = app(VolunteerClaimService::class);
    $claims->claim($this->serviceBodyId, [CLAIM_V1, CLAIM_V1], 20);

    $claims->legEnded($this->serviceBodyId, CLAIM_V1_E164, [CLAIM_HELPLINE]);
    expect(($this->claimed)())->toBe([CLAIM_V1]);

    $claims->legEnded($this->serviceBodyId, CLAIM_V1_E164, [CLAIM_HELPLINE]);
    expect(($this->claimed)())->toBe([]);
});

test('claims belong to their service body', function () {
    $claims = app(VolunteerClaimService::class);
    $claims->claim('1', [CLAIM_V1], 20);

    expect($claims->claimedNumbers('2'))->toBe([])
        ->and(array_keys($claims->claimedNumbers('1')))->toBe([CLAIM_V1]);
});
