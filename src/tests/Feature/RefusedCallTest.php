<?php

use App\Constants\AlertId;
use App\Constants\CycleAlgorithm;
use App\Constants\EventId;
use App\Constants\VolunteerGender;
use App\Constants\VolunteerResponderOption;
use App\Constants\VolunteerRoutingType;
use App\Models\Alert;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Services\GeocodingService;
use App\Services\RefusedCallService;
use App\Services\RootServerService;
use App\Services\TimeZoneService;
use App\Services\TwilioService;
use App\Services\VolunteerClaimService;
use App\Structures\ServiceBodyCallHandling;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\CallScenario;
use Tests\FakeHttp;
use Tests\RootServerMocks;
use Tests\Support\TwilioComplianceMocks;
use Twilio\Exceptions\RestException;

/**
 * bmlt-enabled/yap#1276: Twilio refuses to place a volunteer's call. No leg
 * exists, so no status callback comes: yap must move the caller on itself,
 * and say what happened on System Health.
 */

const REFUSED_V1 = '(555) 111-1271';
const REFUSED_V2 = '(555) 111-1272';
const REFUSED_V3 = '(555) 111-1273';
const REFUSED_ALL = [REFUSED_V1, REFUSED_V2, REFUSED_V3];

function refusal(string $number = '+15551111271', int $code = 21216): RestException
{
    return new RestException("[HTTP 400] Unable to create record: Account not allowed to call {$number}", $code, 400);
}

function refusedVolunteer(string $number): array
{
    $shifts = array_map(fn (int $day) => [
        'day' => $day, 'tz' => 'America/New_York', 'start_time' => '12:00 AM', 'end_time' => '11:59 PM',
    ], range(1, 7));

    return [
        'volunteer_name' => $number,
        'volunteer_phone_number' => $number,
        'volunteer_gender' => VolunteerGender::UNSPECIFIED,
        'volunteer_responder' => VolunteerResponderOption::UNSPECIFIED,
        'volunteer_notes' => '',
        'volunteer_enabled' => true,
        'volunteer_shift_schedule' => base64_encode(json_encode($shifts)),
    ];
}

/** @return list<array{number: string, code: int, message: string, count: int}> */
function refusedAlerts(): array
{
    return Alert::where('alert_id', AlertId::TWILIO_CALL_REFUSED)->orderBy('id')->get()
        ->map(fn (Alert $alert) => json_decode($alert->payload, true))->all();
}

function currentClaims(): array
{
    return app(VolunteerClaimService::class)->claimedNumbers(test()->serviceBodyId);
}

/** A caller asks for a volunteer; $refused maps numbers to what Twilio answers. */
function askWhileRefusing(int $algorithm, array $refused, array $volunteers = REFUSED_ALL, bool $sms = false): CallScenario
{
    $callHandling = new ServiceBodyCallHandling();
    $callHandling->volunteer_routing = VolunteerRoutingType::VOLUNTEERS;
    $callHandling->service_body_id = (int) test()->serviceBodyId;
    $callHandling->volunteer_routing_enabled = true;
    $callHandling->call_strategy = $algorithm;
    if ($sms) {
        $callHandling->volunteer_sms_notification = 'sms_notification';
        $callHandling->volunteer_sms_notification_enabled = true;
    }
    ConfigData::createServiceBodyCallHandling((int) test()->serviceBodyId, $callHandling);
    ConfigData::createVolunteers((int) test()->serviceBodyId, array_map(refusedVolunteer(...), $volunteers));

    $scenario = new CallScenario();
    $scenario->twilio->refusedCalls = $refused;

    return $scenario->startCall('+17325551212', '+12125551276')->navigateToHelplineConference()->joinConference();
}

/** What GET /api/v1/upgrade answers with every other check passing. */
function systemHealth(): array
{
    $utility = setupTwilioService();
    TwilioComplianceMocks::apply($utility->client);
    $utility->client->shouldReceive('getAccountSid')->andReturn('123');
    $numbers = mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberList');
    $numbers->shouldReceive('read')->andReturn([]);
    $utility->client->incomingPhoneNumbers = $numbers;
    $geocoding = mock(GeocodingService::class)->makePartial();
    $geocoding->shouldReceive('ping')->andReturn((object) ['status' => 'OK']);
    app()->instance(GeocodingService::class, $geocoding);
    $timeZone = mock(TimeZoneService::class)->makePartial();
    $timeZone->shouldReceive('getTimeZoneForCoordinates')->andReturn((object) ['status' => 'OK']);
    app()->instance(TimeZoneService::class, $timeZone);

    return test()->get('/api/v1/upgrade')->assertStatus(200)->json();
}

function refusedCheck(array $health): ?array
{
    return collect($health['checks'])->firstWhere('id', 'twilio_refused_calls');
}

beforeEach(function () {
    FakeHttp::install();
    $this->serviceBodyId = '1053';
    session()->put('override_service_body_id', $this->serviceBodyId);
    app()->instance(RootServerService::class, (new RootServerMocks())->getService());
    Cache::store(config('session.block_store'))->flush();
});

test('a refused volunteer is passed over in the same webhook', function (int $algorithm) {
    $scenario = askWhileRefusing($algorithm, [REFUSED_V1 => refusal(), REFUSED_V2 => refusal('+15551111272', 21215)]);

    expect($scenario->twilio->dialedNumbers())->toBe([REFUSED_V3])
        ->and(array_map('strval', array_keys(currentClaims())))->toBe([REFUSED_V3]);

    // What the caller's reports and System Health say about it.
    foreach ($scenario->twilio->refusedAttempts as $number) {
        $bad = RecordEvent::where('event_id', EventId::VOLUNTEER_NUMBER_BAD)->get()
            ->map(fn ($event) => json_decode($event->meta, true))->firstWhere('to_number', $number);
        expect($bad['error'])->toContain('Account not allowed to call')
            ->and($bad['code'])->toBe($number === REFUSED_V1 ? 21216 : 21215);
    }
    expect(refusedAlerts())->toHaveCount(count($scenario->twilio->refusedAttempts));

    // The volunteer who rang is live: answering connects them.
    $scenario->answerVolunteer(1)->assertHasEvent(EventId::VOLUNTEER_IN_CONFERENCE);
})->with([
    'linear, loop forever' => CycleAlgorithm::LINEAR_LOOP_FOREVER,
    'linear, then voicemail' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
    'random, loop forever' => CycleAlgorithm::RANDOM_LOOP_FOREVER,
    'random, then voicemail' => CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
]);

test('linear: the next step carries on after the volunteer who rang', function () {
    $scenario = askWhileRefusing(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [REFUSED_V1 => refusal()]);
    expect($scenario->twilio->dialedNumbers())->toBe([REFUSED_V2]);

    $scenario->volunteerNoAnswer(1);
    expect($scenario->twilio->dialedNumbers())->toBe([REFUSED_V2, REFUSED_V3])
        ->and($scenario->twilio->refusedAttempts)->toBe([REFUSED_V1]);

    $scenario->volunteerNoAnswer(2)->assertRedirectedToVoicemail();
});

test('a volunteer refused after another did not answer sends the caller on too', function () {
    $scenario = askWhileRefusing(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [REFUSED_V2 => refusal(), REFUSED_V3 => refusal()]);

    $scenario->volunteerNoAnswer(1)->assertRedirectedToVoicemail();
    expect($scenario->twilio->refusedAttempts)->toBe([REFUSED_V2, REFUSED_V3]);
});

test('every volunteer refused: voicemail, trying each number once', function (int $algorithm) {
    $scenario = askWhileRefusing($algorithm, ['*' => refusal()]);

    $scenario->assertRedirectedToVoicemail();
    expect($scenario->twilio->dialedNumbers())->toBe([])
        ->and($scenario->twilio->refusedAttempts)->toEqualCanonicalizing(REFUSED_ALL)
        ->and($scenario->twilio->callUpdates)->toHaveCount(1)
        ->and(currentClaims())->toBe([])
        ->and(array_column(refusedAlerts(), 'number'))->toEqualCanonicalizing(REFUSED_ALL);
})->with([
    'linear, loop forever' => CycleAlgorithm::LINEAR_LOOP_FOREVER,
    'linear, then voicemail' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
    'random, loop forever' => CycleAlgorithm::RANDOM_LOOP_FOREVER,
    'random, then voicemail' => CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
    'blasting' => CycleAlgorithm::BLASTING,
]);

test('a number that is not dialable at all cannot keep the caller waiting', function (int $algorithm) {
    askWhileRefusing($algorithm, [], [','])->assertRedirectedToVoicemail();
})->with([
    'linear, loop forever' => CycleAlgorithm::LINEAR_LOOP_FOREVER,
    'random, loop forever' => CycleAlgorithm::RANDOM_LOOP_FOREVER,
]);

test('blasting: voicemail waits only for the phones that ring', function () {
    $scenario = askWhileRefusing(CycleAlgorithm::BLASTING, [REFUSED_V2 => refusal()]);
    expect($scenario->twilio->dialedNumbers())->toBe([REFUSED_V1, REFUSED_V3])
        ->and(array_map('strval', array_keys(currentClaims())))->toBe([REFUSED_V1, REFUSED_V3]);

    $scenario->volunteerNoAnswer(1);
    expect($scenario->twilio->callUpdates)->toBe([]);
    $scenario->volunteerNoAnswer(2)->assertRedirectedToVoicemail();
});

test('a failed SMS notification does not stop the call it announces', function () {
    $scenario = askWhileRefusing(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [], sms: true);
    expect($scenario->twilio->messages)->toHaveCount(1);

    app(TwilioService::class)->client()->messages = new class {
        public function create(): never
        {
            throw new RestException('[HTTP 400] Unable to create record: Attempt to send to unsubscribed recipient', 21610, 400);
        }
    };
    $scenario->volunteerNoAnswer(1);

    expect($scenario->twilio->dialedNumbers())->toBe([REFUSED_V1, REFUSED_V2])
        ->and(refusedAlerts())->toBe([]);
});

test('voicemail refused too: the caller hears goodbye, once, and the alert stays', function () {
    $scenario = askWhileRefusing(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [REFUSED_V2 => refusal(), REFUSED_V3 => refusal()]);
    $scenario->twilio->refusedUpdates = ['url'];
    $scenario->volunteerNoAnswer(1);

    expect($scenario->twilio->failedCallUpdates)->toHaveCount(1)
        ->and($scenario->twilio->callUpdates)->toHaveCount(1)
        ->and($scenario->twilio->callUpdates[0]['sid'])->toBe($scenario->getCallSid())
        ->and($scenario->twilio->callUpdates[0]['twiml'])->toContain('thank you for calling, goodbye')->toContain('<Hangup')
        ->and(refusedAlerts())->toHaveCount(2);
});

test('blasting: voicemail refused after nobody answered ends the call politely, without an error', function () {
    $scenario = askWhileRefusing(CycleAlgorithm::BLASTING, [REFUSED_V2 => refusal(), REFUSED_V3 => refusal()]);
    $scenario->twilio->refusedUpdates = ['url', 'twiml'];

    // volunteerNoAnswer() asserts the webhook answered 200.
    $scenario->volunteerNoAnswer(1)->assertHungUp($scenario->getCallSid());
    expect($scenario->twilio->failedCallUpdates)->toHaveCount(2);
});

test('one alert per number and error, counted, and cleared once Twilio accepts the number', function () {
    $alerts = app(RefusedCallService::class);
    $alerts->refused(REFUSED_V1, refusal());
    Carbon::setTestNow(Carbon::now()->addHour());
    $alerts->refused(REFUSED_V1, refusal());
    $alerts->refused(REFUSED_V1, refusal(code: 21215));
    $alerts->refused(REFUSED_V2, refusal('+15551111272'));

    expect(array_map(fn ($a) => [$a['number'], $a['code'], $a['count']], refusedAlerts()))->toBe([
        [REFUSED_V1, 21216, 2], [REFUSED_V1, 21215, 1], [REFUSED_V2, 21216, 1],
    ])->and(Alert::orderBy('id')->first()->timestamp)->toBe('2024-02-19 21:00:00');

    $alerts->accepted([REFUSED_V1]);
    expect(array_column(refusedAlerts(), 'number'))->toBe([REFUSED_V2]);
});

test('Twilio accepting a call again clears the alert', function () {
    app(RefusedCallService::class)->refused(REFUSED_V1, refusal());
    app(RefusedCallService::class)->refused(REFUSED_V2, refusal());
    Alert::createMisconfiguredPhoneNumberAlert(REFUSED_V1);

    askWhileRefusing(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, []);

    expect(array_column(refusedAlerts(), 'number'))->toBe([REFUSED_V2])
        ->and(Alert::where('alert_id', AlertId::STATUS_CALLBACK_MISSING)->count())->toBe(1);
});

test('an alerts table that cannot be written or read never stops a call', function () {
    app(RefusedCallService::class)->refused(REFUSED_V2, refusal());
    $broken = fn () => throw new RuntimeException('alerts is broken');
    Alert::retrieved($broken);
    Alert::saving($broken);

    $scenario = askWhileRefusing(CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [REFUSED_V1 => refusal()]);

    expect($scenario->twilio->dialedNumbers())->toBe([REFUSED_V2])
        ->and(app(RefusedCallService::class)->summary())->toBeNull();
});

test('System Health names the refused volunteer, the error, the count and the time', function (int $algorithm, array $refused, array $endings) {
    askWhileRefusing($algorithm, $refused);

    $health = systemHealth();
    $check = refusedCheck($health);

    expect($health['status'])->toBeTrue()
        ->and($check['status'])->toBe('warn')
        // The dashboard banner shows the warnings.
        ->and($health['warnings'])->toContain($check['message']);
    foreach ($endings as $ending) {
        expect($check['message'])->toContain(
            "Twilio refused calls to volunteer number ending in {$ending}: 21216 [HTTP 400] Unable to create record: "
            . 'Account not allowed to call [number] (once, last 2024-02-19 20:00 UTC).'
        );
    }
    expect(substr_count($check['message'], 'Twilio refused calls'))->toBe(count($endings));
})->with([
    'linear' => [CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [REFUSED_V1 => refusal()], ['1271']],
    'blasting, some refused' => [CycleAlgorithm::BLASTING, [REFUSED_V1 => refusal(), REFUSED_V3 => refusal()], ['1271', '1273']],
    'blasting, all refused' => [CycleAlgorithm::BLASTING, ['*' => refusal()], ['1271', '1272', '1273']],
    'random, all refused' => [CycleAlgorithm::RANDOM_LOOP_FOREVER, ['*' => refusal()], ['1271', '1272', '1273']],
]);

test('System Health never shows a volunteer number in full: it answers without a login', function () {
    app(RefusedCallService::class)->refused('+44 7700 900123', refusal('+44 7700 900123'));
    app(RefusedCallService::class)->refused(REFUSED_V1, refusal('(555) 111-1271'));

    $digits = preg_replace('/\D/', '', json_encode(refusedCheck(systemHealth())));
    expect($digits)->not->toContain('7700900')->not->toContain('5551111');
});

test('System Health hides the refused number however it was typed', function (string $typed) {
    app(RefusedCallService::class)->refused($typed, new RestException("[HTTP 400] Unable to create record: The 'To' number {$typed} is not a valid phone number.", 21211, 400));
    // Twilio may also quote it in another format than the one dialed.
    app(RefusedCallService::class)->refused(REFUSED_V2, new RestException("[HTTP 400] The 'To' number {$typed} is not a valid phone number.", 21211, 400));

    $summary = refusedCheck(systemHealth())['message'];
    expect($summary)->not->toContain($typed)
        ->toContain("Unable to create record: The 'To' number [number] is not a valid phone number (once")
        ->toContain("[HTTP 400] The 'To' number [number] is not a valid phone number (once")
        ->and(preg_replace('/\D/', '', $summary))->not->toContain('555111');
})->with([
    'slashes' => '555/111/1271',
    'non-breaking spaces' => "555\u{A0}111\u{A0}1271",
    'non-breaking hyphens' => "555\u{2011}111\u{2011}1271",
    'spaced dashes' => '(555) - 111 - 1271',
    'E.164' => '+15551111271',
]);

test('System Health is quiet without refusals, or once the last one is 30 days old', function () {
    app(RefusedCallService::class)->refused(REFUSED_V1, refusal());
    app(RefusedCallService::class)->refused(REFUSED_V2, refusal());
    Carbon::setTestNow(Carbon::now()->addDays(31));
    expect(refusedCheck(systemHealth()))->toBeNull();

    // It happens again: a new count, and other expired alerts are deleted.
    app(RefusedCallService::class)->refused(REFUSED_V1, refusal());
    expect(refusedAlerts())->toHaveCount(1)
        ->and(refusedAlerts()[0]['count'])->toBe(1);
});

test('System Health names five numbers and counts the rest', function () {
    foreach (range(1, 7) as $i) {
        app(RefusedCallService::class)->refused("+1555111000{$i}", refusal());
    }

    $summary = app(RefusedCallService::class)->summary();
    expect(substr_count($summary, 'Twilio refused calls'))->toBe(5)
        ->and($summary)->toEndWith('And 2 more.');
});
