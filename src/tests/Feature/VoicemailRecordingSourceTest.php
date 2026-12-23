<?php

use App\Constants\EventId;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Models\User;
use App\Services\RecordingCredentialsService;
use App\Services\SettingsService;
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

function sourceConfigAccount(string $sid, string $token): void
{
    $settings = new SettingsService();
    $settings->set('twilio_account_sid', $sid);
    $settings->set('twilio_auth_token', $token);
    app()->instance(SettingsService::class, $settings);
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

/** The /media link in the admin voicemail list of a service body. */
function listedLink(int $serviceBodyId): string
{
    Sanctum::actingAs(User::factory()->create(['service_bodies' => SOURCE_A . ',' . SOURCE_B]));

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

test('a service body that inherits its parent\'s credentials plays its voicemail', function () {
    sourceCredentials(SOURCE_PARENT, 'ACaaa', 'token-a');

    completeVoicemail(['service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertOk();
});

test('a service body that clears its credentials does not gain its parent\'s or config.php\'s', function () {
    sourceConfigAccount('ACbbb', 'token-b');
    sourceCredentials(SOURCE_PARENT, 'ACbbb', 'token-b');
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    completeVoicemail(['service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_B], 'token-a')->assertOk();

    ConfigData::updateServiceBodyConfiguration(SOURCE_A, new Settings((object) ['title' => 'cleared']));

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
});

test('a voicemail stored without a source never uses the parent\'s token', function () {
    sourceCredentials(SOURCE_PARENT, 'ACbbb', 'token-b');
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_B]), null);

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
});

test('a voicemail stored without a source plays from the config.php account as before', function () {
    sourceConfigAccount('ACbbb', 'token-b');
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_B]), null);

    $this->get(listedLink(SOURCE_A))->assertOk();
});

test('a voicemail stored without a source cannot play a recording another service body stored first', function (bool $clears) {
    sourceConfigAccount('ACbbb', 'token-b');
    $meta = json_encode(['url' => SOURCE_RECORDING_B]);
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_B, $meta, null);
    RecordEvent::generate('CA2', EventId::VOICEMAIL, now(), SOURCE_A, $meta, null);
    if ($clears) {
        sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
        $this->get(listedLink(SOURCE_A))->assertStatus(502);
        ConfigData::updateServiceBodyConfiguration(SOURCE_A, new Settings((object) ['title' => 'cleared']));
    }

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
    // The copy doesn't stop the service body it was left for.
    $this->get(listedLink(SOURCE_B))->assertOk();
})->with(['after clearing its credentials' => true, 'never had credentials' => false]);

test('a service body with its own account cannot play the config.php account\'s recordings', function () {
    sourceConfigAccount('ACbbb', 'token-b');
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');

    completeVoicemail(['service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_B], 'token-a')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
});

test('a call that came in on the config.php account plays after being routed on', function () {
    sourceConfigAccount('ACbbb', 'token-b');
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    session()->put('override_service_body_id', SOURCE_A);

    completeVoicemail(['RecordingUrl' => SOURCE_RECORDING_B], 'token-b')->assertOk();

    $this->get(listedLink(SOURCE_A))->assertOk();
});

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

test('a token no service body has vouches for nobody', function (int $serviceBodyId) {
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');
    // As when a service body's token is changed during a call.
    session()->put('override_twilio_account_sid', 'ACaaa');
    session()->put('override_twilio_auth_token', 'unknown-token');
    session()->put('call_state', 'STARTED');

    completeVoicemail(['service_body_id' => $serviceBodyId, 'RecordingUrl' => SOURCE_RECORDING_B], 'unknown-token')->assertOk();

    $meta = json_decode(RecordEvent::where('event_id', EventId::VOICEMAIL)->sole()->meta);
    expect($meta->source)->toBe(RecordingCredentialsService::NOBODY);
    $this->get(listedLink($serviceBodyId))->assertStatus(502);
})->with(['naming itself' => SOURCE_A, 'naming the other' => SOURCE_B]);

test('service bodies sharing an account each vouch for their own voicemail', function () {
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACaaa', 'token-a');
    completeVoicemail(['service_body_id' => SOURCE_B, 'RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();

    ConfigData::updateServiceBodyConfiguration(SOURCE_A, new Settings((object) ['title' => 'cleared']));

    $this->get(listedLink(SOURCE_B))->assertOk();
});

test('reports refuse a service body the user has no rights to', function (string $report, string $recurse) {
    Sanctum::actingAs(User::factory()->create(['service_bodies' => (string) SOURCE_A]));
    $query = "date_range_start=2023-01-01&date_range_end=2023-01-07&recurse={$recurse}";

    $this->getJson("/api/v1/reports/{$report}?service_body_id=" . SOURCE_B . "&{$query}")->assertStatus(403);
    $this->getJson("/api/v1/reports/{$report}?service_body_id=" . SOURCE_A . "&{$query}")->assertOk();
})->with(['cdr', 'metrics', 'mapmetrics'], ['false', 'true']);
