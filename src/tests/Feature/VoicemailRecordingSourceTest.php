<?php

use App\Constants\EventId;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Models\User;
use App\Services\TwilioService;
use App\Structures\Settings;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\FakeHttp;
use Tests\Support\TwilioSignatureTestHelper;

// Service bodies are tenants: an admin of one must not reach another's
// voicemail through /media (#1744). These are siblings in the BMLT fixture,
// and SOURCE_PARENT is the parent of both.
const SOURCE_A = 1005;
const SOURCE_B = 1006;
const SOURCE_PARENT = 1;

const SOURCE_RECORDING_A = 'https://api.twilio.com/2010-04-01/Accounts/ACaaa/Recordings/RE0a';
const SOURCE_RECORDING_B = 'https://api.twilio.com/2010-04-01/Accounts/ACbbb/Recordings/RE0b';

function sourceCredentials(int $serviceBodyId, string $sid, string $token): void
{
    ConfigData::createServiceBodyConfiguration($serviceBodyId, new Settings((object) [
        'twilio_account_sid' => $sid,
        'twilio_auth_token' => $token,
    ]));
}

/** Deliver voicemail-complete in a call of its own, signed with $token as Twilio would. */
function completeVoicemail(array $params, string $token)
{
    config(['twilio.disable_signature_validation' => false]);
    $params += ['CallSid' => 'CA' . bin2hex(random_bytes(16)), 'caller_id' => '+12125551212', 'caller_number' => '+17325551212'];
    $response = test()->call('POST', '/voicemail-complete.php', $params, [], [], TwilioSignatureTestHelper::signedServer(
        'POST',
        '/voicemail-complete.php',
        $params,
        [],
        null,
        $token
    ));
    session()->flush();

    return $response;
}

/** The /media link the admin voicemail list gives a non-admin user of $serviceBodyId. */
function listedLink(int $serviceBodyId): string
{
    Sanctum::actingAs(User::factory()->create(['service_bodies' => (string) $serviceBodyId]));

    return test()->getJson("/api/v1/voicemail?serviceBodyId={$serviceBodyId}")->assertOk()->json('data.0.recording_url');
}

beforeEach(function () {
    FakeHttp::install();
    $twilio = Mockery::mock(TwilioService::class)->makePartial();
    $twilio->shouldReceive('hup');
    app()->instance(TwilioService::class, $twilio);
    // Twilio accepts each account's own token only.
    Http::fake(['api.twilio.com/*' => fn ($request) => in_array(
        $request->header('Authorization')[0] ?? '',
        ['Basic ' . base64_encode('ACaaa:token-a'), 'Basic ' . base64_encode('ACbbb:token-b')],
        true
    ) ? Http::response('AUDIO', 200) : Http::response('Unauthorized', 401)]);
});

test('a voicemail filed under one service body cannot play another\'s recording', function (string $sidOnA) {
    sourceCredentials(SOURCE_A, $sidOnA, 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');

    completeVoicemail(['service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_B], 'token-a')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
})->with(['own account' => 'ACaaa', 'claiming the other account' => 'ACbbb']);

test('a voicemail stored before links named their source cannot play another\'s recording', function () {
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_B]), null);

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
});

test('a service body plays its own voicemail', function () {
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');

    completeVoicemail(['service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertOk();
});

test('a service body that inherits its parent\'s credentials plays its voicemail', function (bool $storedBefore) {
    sourceCredentials(SOURCE_PARENT, 'ACaaa', 'token-a');

    if ($storedBefore) {
        RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_A]), null);
    } else {
        completeVoicemail(['service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();
    }

    $this->get(listedLink(SOURCE_A))->assertOk();
})->with(['stored before' => true, 'new' => false]);

test('a call routed on to another service body keeps the account it came in on', function () {
    // The call came in on B's number and was routed to A, which has its own account.
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');
    session()->put('override_service_body_id', SOURCE_A);
    session()->put('override_twilio_account_sid', 'ACbbb');
    session()->put('override_twilio_auth_token', 'token-b');

    completeVoicemail(['RecordingUrl' => SOURCE_RECORDING_B], 'token-b')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertOk();
});

test('a token no service body has does not vouch for another\'s recording', function () {
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');
    session()->put('override_service_body_id', SOURCE_A);
    session()->put('override_twilio_account_sid', 'ACbbb');
    session()->put('override_twilio_auth_token', 'unknown-token');

    completeVoicemail(['RecordingUrl' => SOURCE_RECORDING_B], 'unknown-token')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
});

test('reports refuse a service body the user has no rights to', function (string $report, string $recurse) {
    Sanctum::actingAs(User::factory()->create(['service_bodies' => (string) SOURCE_A]));
    $query = "date_range_start=2023-01-01&date_range_end=2023-01-07&recurse={$recurse}";

    $this->getJson("/api/v1/reports/{$report}?service_body_id=" . SOURCE_B . "&{$query}")->assertStatus(403);
    $this->getJson("/api/v1/reports/{$report}?service_body_id=" . SOURCE_A . "&{$query}")->assertOk();
})->with(['cdr', 'metrics', 'mapmetrics'], ['false', 'true']);
