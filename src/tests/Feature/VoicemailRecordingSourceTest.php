<?php

use App\Constants\EventId;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Models\User;
use App\Services\FakeTwilio\FakeTwilioStore;
use App\Services\RecordingCredentialsService;
use App\Services\SessionService;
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

/** Twilio's side of a delete: records the credentials and account used, and answers $status. */
function recordRecordingDeletes(int $status = 204): ArrayObject
{
    $deletes = new ArrayObject();
    $http = Mockery::mock(\Twilio\Http\Client::class);
    $http->shouldReceive('request')->andReturnUsing(function ($method, $url, $params, $data, $headers, $user, $password) use ($deletes, $status) {
        $deletes->append("{$method} {$user}:{$password} " . parse_url($url, PHP_URL_PATH));
        return new \Twilio\Http\Response($status, $status === 204 ? null : '{}');
    });
    $twilio = Mockery::mock(TwilioService::class)->makePartial();
    $twilio->shouldReceive('hup');
    $twilio->shouldReceive('clientFor')->andReturnUsing(
        fn ($username, $token, $account) => new \Twilio\Rest\Client($username, $token, $account, null, $http)
    );
    app()->instance(TwilioService::class, $twilio);

    return $deletes;
}

function deleteVoicemail(string $callSid, bool $bulk)
{
    Sanctum::actingAs(User::factory()->create(['service_bodies' => (string) SOURCE_A]));

    return $bulk
        ? test()->postJson('/api/v1/voicemail/delete?serviceBodyId=' . SOURCE_A, ['callsids' => [$callSid]])
        : test()->deleteJson("/api/v1/voicemail/{$callSid}?serviceBodyId=" . SOURCE_A);
}

test('deleting a voicemail uses its source\'s token, never another\'s', function (bool $bulk) {
    sourceConfigAccount('ACconfig', 'token-config');
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');
    $deletes = recordRecordingDeletes();
    completeVoicemail(['CallSid' => 'CA1', 'service_body_id' => SOURCE_A, 'RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();
    // Even with B's credentials loaded into the session.
    session()->put('override_twilio_account_sid', 'ACbbb');
    session()->put('override_twilio_auth_token', 'token-b');

    deleteVoicemail('CA1', $bulk)->assertOk();

    expect($deletes->getArrayCopy())->toBe(['DELETE ACaaa:token-a /2010-04-01/Accounts/ACaaa/Recordings/RE0a.json']);
})->with(['one' => false, 'selected' => true]);

test('a voicemail filed under one service body cannot delete another\'s recording', function (string $recordingAccount) {
    sourceConfigAccount('ACconfig', 'token-config');
    sourceCredentials(SOURCE_A, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACbbb', 'token-b');
    // Twilio refuses A's token for any other account.
    $deletes = recordRecordingDeletes(401);
    $url = "https://api.twilio.com/2010-04-01/Accounts/{$recordingAccount}/Recordings/RE0b";
    completeVoicemail(['CallSid' => 'CA1', 'service_body_id' => SOURCE_A, 'RecordingUrl' => $url], 'token-a')->assertOk();

    deleteVoicemail('CA1', false)->assertStatus(502);

    expect($deletes->getArrayCopy())->toBe(["DELETE {$recordingAccount}:token-a /2010-04-01/Accounts/{$recordingAccount}/Recordings/RE0b.json"]);
})->with(['in its own account' => 'ACbbb', 'in the config.php account' => 'ACconfig']);

test('an old voicemail cannot delete a recording another service body stored first', function (bool $bulk) {
    sourceConfigAccount('ACbbb', 'token-b');
    $deletes = recordRecordingDeletes();
    $meta = json_encode(['url' => SOURCE_RECORDING_B]);
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_B, $meta, null);
    RecordEvent::generate('CA2', EventId::VOICEMAIL, now(), SOURCE_A, $meta, null);

    $response = deleteVoicemail('CA2', $bulk);

    $bulk ? $response->assertJsonPath('deleted', []) : $response->assertStatus(422);
    expect($deletes->getArrayCopy())->toBe([]);
})->with(['one' => false, 'selected' => true]);

test('a voicemail names the service body its token came from, not another with the same token', function (bool $siblingFirst) {
    foreach ($siblingFirst ? [SOURCE_A, SOURCE_PARENT] : [SOURCE_PARENT, SOURCE_A] as $serviceBodyId) {
        sourceCredentials($serviceBodyId, 'ACaaa', 'token-a');
    }
    // B inherits from the parent.
    completeVoicemail(['service_body_id' => SOURCE_B, 'RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();

    ConfigData::updateServiceBodyConfiguration(SOURCE_A, new Settings((object) [
        'twilio_account_sid' => 'ACother',
        'twilio_auth_token' => 'token-other',
    ]));

    expect(json_decode(RecordEvent::where('event_id', EventId::VOICEMAIL)->sole()->meta)->source)->toBe(SOURCE_PARENT);
    $this->get(listedLink(SOURCE_B))->assertOk();
})->with(['sibling stored first' => true, 'parent stored first' => false]);

test('a routed call names the service body it came in on, not another with the same token', function () {
    sourceCredentials(SOURCE_PARENT, 'ACaaa', 'token-a');
    sourceCredentials(SOURCE_B, 'ACaaa', 'token-a');
    // The call starts on B's number and is routed to A, whose account differs.
    sourceCredentials(SOURCE_A, 'ACbbb', 'token-b');
    app(SessionService::class)->setConfigForService(SOURCE_B);
    session()->put('call_state', 'STARTED');
    session()->put('override_service_body_id', SOURCE_A);

    completeVoicemail(['RecordingUrl' => SOURCE_RECORDING_A], 'token-a')->assertOk();

    expect(json_decode(RecordEvent::where('event_id', EventId::VOICEMAIL)->sole()->meta)->source)->toBe(SOURCE_B);
});

test('an old voicemail without usable credentials does not stop other deletes when config.php has none', function () {
    config(['twilio.fake_mode' => true]);
    app()->forgetInstance(TwilioService::class);
    sourceConfigAccount('', '');
    sourceCredentials(SOURCE_PARENT, 'ACaaa', 'token-a');
    $new = json_encode(['url' => SOURCE_RECORDING_A, 'source' => SOURCE_PARENT]);
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_A, $new, null);
    RecordEvent::generate('CA2', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_B]), null);
    RecordEvent::generate('CA3', EventId::VOICEMAIL, now(), SOURCE_A, $new, null);

    deleteVoicemail('CA2', false)->assertStatus(422);
    $this->postJson('/api/v1/voicemail/delete?serviceBodyId=' . SOURCE_A, ['callsids' => ['CA1', 'CA2', 'CA3']])
        ->assertOk()
        ->assertJsonPath('deleted', ['CA1', 'CA3'])
        ->assertJsonPath('failed.0.callsid', 'CA2');

    expect((new FakeTwilioStore())->requests(0, 'recordings.delete'))->toHaveCount(2);
});

test('a url that /media refuses is never deleted', function (string $url, bool $bulk) {
    sourceConfigAccount('ACbbb', 'token-b');
    $deletes = recordRecordingDeletes();
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_B, json_encode(['url' => SOURCE_RECORDING_B]), null);
    RecordEvent::generate('CA2', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => $url]), null);

    $this->get(listedLink(SOURCE_A))->assertStatus(403);
    $response = deleteVoicemail('CA2', $bulk);

    $bulk ? $response->assertJsonPath('deleted', []) : $response->assertStatus(422);
    expect($deletes->getArrayCopy())->toBe([]);
})->with([
    'suffix' => SOURCE_RECORDING_B . '.mp3',
    'query' => SOURCE_RECORDING_B . '?x',
    'other host' => str_replace('api.twilio.com', 'example.org', SOURCE_RECORDING_B),
    'http' => str_replace('https:', 'http:', SOURCE_RECORDING_B),
])->with(['one' => false, 'selected' => true]);

test('another service body\'s original is recognised however its url was written', function (string $original) {
    sourceConfigAccount('ACbbb', 'token-b');
    $deletes = recordRecordingDeletes();
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_B, json_encode(['url' => $original]), null);
    RecordEvent::generate('CA2', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_B]), null);

    $this->get(listedLink(SOURCE_A))->assertStatus(502);
    deleteVoicemail('CA2', false)->assertStatus(422);
    expect($deletes->getArrayCopy())->toBe([]);
})->with([
    'http' => str_replace('https:', 'http:', SOURCE_RECORDING_B),
    'other case' => str_replace('RE0b', 'RE0B', SOURCE_RECORDING_B),
]);

test('a recording the credentials cannot see is not reported as deleted', function () {
    sourceConfigAccount('ACconfig', 'token-config');
    recordRecordingDeletes(404);
    RecordEvent::generate('CA1', EventId::VOICEMAIL, now(), SOURCE_A, json_encode(['url' => SOURCE_RECORDING_A]), null);

    deleteVoicemail('CA1', false)->assertStatus(502);
});

test('reports refuse a service body the user has no rights to', function (string $report, string $recurse) {
    Sanctum::actingAs(User::factory()->create(['service_bodies' => (string) SOURCE_A]));
    $query = "date_range_start=2023-01-01&date_range_end=2023-01-07&recurse={$recurse}";

    $this->getJson("/api/v1/reports/{$report}?service_body_id=" . SOURCE_B . "&{$query}")->assertStatus(403);
    $this->getJson("/api/v1/reports/{$report}?service_body_id=" . SOURCE_A . "&{$query}")->assertOk();
})->with(['cdr', 'metrics', 'mapmetrics'], ['false', 'true']);
