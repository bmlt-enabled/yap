<?php

use App\Services\SettingsService;
use App\Services\TwilioService;
use Tests\FakeTwilioHttpClient;
use Twilio\Security\RequestValidator;

beforeEach(function () {
    @session_start();
    $_SERVER['REQUEST_URI'] = "/";
    $_REQUEST = null;
    $_SESSION = null;

    // Exercise the real middleware: turn the non-production dev bypass off so
    // signature validation actually runs for the tests in this file.
    config(['twilio.disable_signature_validation' => false]);
});

test('rejects a Twilio route with a missing signature', function ($method) {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    $response = $this->call($method, '/');

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('rejects a Twilio route with an invalid signature', function ($method) {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    $response = $this->call($method, '/', [], [], [], ['HTTP_X_TWILIO_SIGNATURE' => 'not-a-valid-signature']);

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('fails closed when no auth token is configured', function ($method) {
    // No override_twilio_auth_token set -> SettingsService returns '' (empty),
    // so the middleware must reject rather than skip validation.
    $response = $this->call($method, '/');

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('allows a genuinely signed Twilio request', function ($method) {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    // The middleware validates against the request URL; in the test harness
    // (no forwarded headers) that is http://localhost for "/", with no params.
    $signature = (new RequestValidator("testtoken"))->computeSignature('http://localhost', []);

    $response = $this->call($method, '/', [], [], [], ['HTTP_X_TWILIO_SIGNATURE' => $signature]);

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('allows a genuinely signed Twilio POST that carries body params', function () {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    // A real Twilio webhook always POSTs body params (CallSid, From, ...). The
    // middleware signs against $request->post() (POST body only) — never
    // $request->all() — so a request bearing these params must still validate.
    // This guards the exact regression where body-param handling breaks.
    $params = [
        'CallSid' => 'CA00000000000000000000000000000000',
        'From' => '+15555550123',
        'To' => '+15555550100',
        'Digits' => '1',
    ];

    // CallFlowController@index fetches the call + incoming-number records from
    // Twilio whenever CallSid is present. Mock the client so the controller
    // succeeds without hitting the live API (which 401s under test creds).
    $settingsService = new SettingsService();
    $twilioClient = mock('Twilio\Rest\Client', [
        "username" => "fake",
        "password" => "fake",
        "httpClient" => new FakeTwilioHttpClient()
    ])->makePartial();
    $twilioService = mock(TwilioService::class)->makePartial();
    $twilioService->shouldReceive("client")->withArgs([])->andReturn($twilioClient);
    $twilioService->shouldReceive("settings")->andReturn($settingsService);
    app()->instance(SettingsService::class, $settingsService);

    $callInstance = mock('\Twilio\Rest\Api\V2010\Account\CallInstance');
    $callInstance->phoneNumberSid = "fakePhoneNumberSid";
    $callContext = mock('\Twilio\Rest\Api\V2010\Account\CallContext');
    $callContext->shouldReceive('fetch')->withNoArgs()->andReturn($callInstance);
    $twilioClient->shouldReceive('calls')
        ->withArgs([$params['CallSid']])->andReturn($callContext);

    $incomingPhoneNumberInstance = mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberInstance');
    // Status callback already points at status.php, so no misconfiguration alert.
    $incomingPhoneNumberInstance->statusCallback = "https://example.org/status.php";
    $incomingPhoneNumberInstance->phoneNumber = "5556661212";
    $incomingPhoneNumberContext = mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberContext');
    $incomingPhoneNumberContext->shouldReceive('fetch')->withNoArgs()
        ->andReturn($incomingPhoneNumberInstance);
    $twilioClient->shouldReceive('incomingPhoneNumbers')
        ->withArgs(["fakePhoneNumberSid"])->andReturn($incomingPhoneNumberContext);

    app()->instance(TwilioService::class, $twilioService);

    $signature = (new RequestValidator("testtoken"))->computeSignature('http://localhost', $params);

    $response = $this->call('POST', '/', $params, [], [], ['HTTP_X_TWILIO_SIGNATURE' => $signature]);

    $response->assertStatus(200);
});

// Regression coverage for #1573: every Gather action and status callback in the
// IVR is a URL with a query string, and Twilio signs those bytes exactly as it
// sends them. Validating against $request->fullUrl() re-sorted the parameters
// alphabetically and re-encoded "+" as "%20", so the computed HMAC never matched
// and the whole call flow past the first prompt 403'd.
test('allows a genuinely signed GET whose query string is not normalized', function () {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    // Parameters in Twilio's order (action-URL params first, then Twilio's own)
    // rather than alphabetical, and a space encoded as "+" — both of which
    // fullUrl() rewrites.
    $query = 'Retry=1&RetryMessage=Couldn%27t+find+that+location.&Digits=2&AccountSid=AC00000000000000000000000000000000';
    $url = 'http://localhost/input-method.php?' . $query;

    $signature = (new RequestValidator("testtoken"))->computeSignature($url, []);

    $response = $this->call('GET', '/input-method.php?' . $query, [], [], [], [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]);

    $response->assertStatus(200);
});

test('allows a genuinely signed POST to a URL that carries a query string', function () {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    // Twilio signs the full URL (query string included) concatenated with the
    // sorted POST body params, so both halves have to be reproduced verbatim.
    $query = 'SearchType=1&Retry=1';
    $url = 'http://localhost/input-method.php?' . $query;
    $params = [
        'Digits' => '2',
        'From' => '+15555550123',
        'To' => '+15555550100',
    ];

    $signature = (new RequestValidator("testtoken"))->computeSignature($url, $params);

    $response = $this->call('POST', '/input-method.php?' . $query, $params, [], [], [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]);

    $response->assertStatus(200);
});

test('rejects a request signed for a different URL', function () {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    // The signature is valid, but for another path — accepting more than one
    // candidate URL must not turn into accepting any URL.
    $signature = (new RequestValidator("testtoken"))
        ->computeSignature('http://localhost/somewhere-else.php?Digits=2', []);

    $response = $this->call('GET', '/input-method.php?Digits=2', [], [], [], [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]);

    $response->assertStatus(403);
});

test('dev bypass skips validation for unsigned requests in non-production', function ($method) {
    config(['twilio.disable_signature_validation' => true]);

    $response = $this->call($method, '/');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

// Regression coverage for the disclosed PoC (issue #1566): forged, unsigned
// POSTs to the SMS gateway and the dialback dialer previously reached the
// controller and drove call/SMS logic (persisting attacker-controlled rows).
// With an auth token configured, the middleware must now reject these before
// the controller runs. A 403 here means the controller never executed and
// nothing was persisted.
test('forged unsigned PoC POST to /sms-gateway is rejected', function () {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    $response = $this->call('POST', '/sms-gateway.php', [
        'SmsSid' => 'SMforgedATTACKER0001',
        'From' => '+15005550001',
        'To' => '+15005550002',
        'Body' => 'FORGED-NO-SIGNATURE-PAYLOAD',
    ]);

    $response->assertStatus(403);
});

test('forged unsigned PoC POST to /dialback-dialer is rejected', function () {
    $_SESSION["override_twilio_auth_token"] = "testtoken";

    $response = $this->call('POST', '/dialback-dialer.php', [
        'Digits' => '0000',
        'Called' => '+15005550002',
    ]);

    $response->assertStatus(403);
});

test('a request cannot supply the auth token its own signature is checked with', function ($method) {
    $settingsService = new SettingsService();
    $settingsService->set('twilio_auth_token', 'testtoken');
    app()->instance(SettingsService::class, $settingsService);

    $params = ['override_twilio_auth_token' => 'forged-token'];
    $signature = (new RequestValidator('forged-token'))->computeSignature(
        'http://localhost/input-method.php' . ($method === 'GET' ? '?' . http_build_query($params) : ''),
        $method === 'GET' ? [] : $params
    );

    $response = $this->call(
        $method,
        '/input-method.php',
        $params,
        [],
        [],
        ['HTTP_X_TWILIO_SIGNATURE' => $signature]
    );

    $response->assertStatus(403);
    expect($_SESSION)->not->toHaveKey('override_twilio_auth_token');
})->with(['GET', 'POST']);

test('a request without a signature cannot leave credentials in the session for a later one', function () {
    // Not a Twilio route, so nothing checks a signature here.
    $this->get('/version?override_twilio_auth_token=forged-token&override_twilio_account_sid=ACforged');

    expect($_SESSION)->not->toHaveKey('override_twilio_auth_token')
        ->not->toHaveKey('override_twilio_account_sid');
});

test('a request cannot replace the credentials the call already has', function () {
    $_SESSION['override_twilio_account_sid'] = 'ACservicebody';
    $_SESSION['override_twilio_auth_token'] = 'testtoken';

    $this->get('/version?override_twilio_auth_token=forged-token&override_twilio_account_sid=ACforged');

    expect($_SESSION['override_twilio_account_sid'])->toBe('ACservicebody')
        ->and($_SESSION['override_twilio_auth_token'])->toBe('testtoken');
});

test('a request can still override other settings for the call', function () {
    $this->get('/version?override_title=Another+title');

    expect($_SESSION['override_title'])->toBe('Another title');
});
