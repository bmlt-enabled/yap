<?php

use App\Services\SettingsService;
use Illuminate\Http\Middleware\TrustProxies as IlluminateTrustProxies;
use Illuminate\Http\Request;
use Tests\Support\TwilioSignatureTestHelper;
use Twilio\Security\RequestValidator;

const TWILIO_SIG_TOKEN = TwilioSignatureTestHelper::AUTH_TOKEN;

beforeEach(function () {
    // Exercise the real middleware: turn the non-production dev bypass off (it is
    // enabled globally via phpunit.xml) so signature validation actually runs for
    // the tests in this file.
    config(['twilio.disable_signature_validation' => false]);
    putenv('TRUSTED_PROXIES');
    unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    config(['trustedproxy.proxies' => null]);

    session()->put('override_twilio_auth_token', TWILIO_SIG_TOKEN);
    stubTwilioForInboundWebhook();
    IlluminateTrustProxies::flushState();
});

afterEach(function () {
    putenv('TRUSTED_PROXIES');
    unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    config(['trustedproxy.proxies' => null]);
    IlluminateTrustProxies::flushState();
});

function stubTwilioForInboundWebhook(): void
{
    $utility = setupTwilioService();
    $utility->twilio->client()->shouldReceive('getAccountSid')->andReturn('123');

    $callInstance = mock('\Twilio\Rest\Api\V2010\Account\CallInstance');
    $callInstance->phoneNumberSid = 'PNtest';

    $callContext = mock('\Twilio\Rest\Api\V2010\Account\CallContext');
    $callContext->shouldReceive('fetch')->withNoArgs()->andReturn($callInstance);
    $utility->twilio->client()->shouldReceive('calls')->andReturn($callContext);

    $incomingPhoneNumberContext = mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberContext');
    $incomingPhoneNumberInstance = mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberInstance');
    $incomingPhoneNumberInstance->statusCallback = 'https://example.org/status.php';
    $incomingPhoneNumberInstance->phoneNumber = '+15559876543';
    $incomingPhoneNumberContext->shouldReceive('fetch')->withNoArgs()->andReturn($incomingPhoneNumberInstance);
    $utility->twilio->client()->shouldReceive('incomingPhoneNumbers')->andReturn($incomingPhoneNumberContext);
}

/** @return array<string, mixed> */
function twilioWebhookParameters(): array
{
    return [
        'CallSid' => 'CA123',
        'From' => '+15551234567',
        'To' => '+15559876543',
    ];
}

/**
 * @param  array<string, mixed>  $parameters
 * @param  array<string, string>  $server
 */
function callTwilioRoute(string $method, string $uri, array $parameters = [], array $server = [])
{
    return test()->call($method, $uri, $parameters, [], [], $server);
}

/**
 * @param  array<string, mixed>  $parameters
 * @param  array<string, string>  $server
 */
function callSignedTwilioRoute(
    string $method,
    string $uri,
    array $parameters = [],
    array $server = [],
    ?string $trustedProxies = null,
) {
    $server = TwilioSignatureTestHelper::signedServer(
        $method,
        $uri,
        $parameters,
        $server,
        $trustedProxies,
    );

    if ($trustedProxies !== null && $trustedProxies !== '') {
        putenv('TRUSTED_PROXIES=' . $trustedProxies);
        $_ENV['TRUSTED_PROXIES'] = $trustedProxies;
        $_SERVER['TRUSTED_PROXIES'] = $trustedProxies;
        config(['trustedproxy.proxies' => $trustedProxies]);
    }

    return callTwilioRoute($method, $uri, $parameters, $server);
}

/**
 * Issue #1627: Twilio appends params (e.g. StirVerstat) at the end of the query
 * string; fullUrl() ksort()s them alphabetically and breaks GET validation.
 *
 * @return array{path: string, signingUrl: string, signature: string}
 */
function twilioGetWebhookWithRawQueryString(string $queryString): array
{
    $path = '/?' . $queryString;
    $signingUrl = 'http://localhost' . $path;
    $signature = (new RequestValidator(TWILIO_SIG_TOKEN))->computeSignature($signingUrl, []);

    return compact('path', 'signingUrl', 'signature');
}

/**
 * @param  array<string, string>  $server
 */
function callSignedTwilioGetWithRawQueryString(string $queryString, array $server = [])
{
    ['path' => $path, 'signature' => $signature] = twilioGetWebhookWithRawQueryString($queryString);

    return callTwilioRoute('GET', $path, [], array_merge($server, [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]));
}

test('allows a GET webhook when the query string preserves Twilio parameter order', function () {
    // StirVerstat is appended last by Twilio; alphabetically it sits before To.
    $queryString = 'CallSid=CA123&FromZip=94105&From=%2B15551234567&To=%2B15559876543&StirVerstat=TN-Validation-Passed-A';
    ['path' => $path, 'signingUrl' => $signingUrl, 'signature' => $signature] =
        twilioGetWebhookWithRawQueryString($queryString);

    $request = Request::create($path, 'GET');
    $fullUrl = $request->fullUrl();
    $fixedUrl = $request->getSchemeAndHttpHost() . $request->getRequestUri();

    expect($fullUrl)->not->toBe($signingUrl)
        ->and(strpos($fullUrl, 'StirVerstat') < strpos($fullUrl, 'To='))->toBeTrue()
        ->and($fixedUrl)->toBe($signingUrl)
        ->and((new RequestValidator(TWILIO_SIG_TOKEN))->validate($signature, $fullUrl, []))->toBeFalse()
        ->and((new RequestValidator(TWILIO_SIG_TOKEN))->validate($signature, $fixedUrl, []))->toBeTrue();

    callSignedTwilioGetWithRawQueryString($queryString)->assertStatus(200);
});

test('allows a GET webhook with percent-encoded values and empty parameters', function () {
    $queryString = 'CallSid=CA123&CalledCity=&CallerCity=San%20Francisco&From=%2B15551234567&To=%2B15559876543&StirVerstat=TN-Validation-Passed-A';

    callSignedTwilioGetWithRawQueryString($queryString)->assertStatus(200);
});

test('rejects a Twilio route with a missing signature', function ($method) {
    $response = callTwilioRoute($method, '/');

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('rejects a Twilio route with an invalid signature', function ($method) {
    $response = callTwilioRoute($method, '/', [], ['HTTP_X_TWILIO_SIGNATURE' => 'not-a-valid-signature']);

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('fails closed when no auth token is configured', function ($method) {
    app(SettingsService::class)->set('twilio_auth_token', '');
    session()->forget('override_twilio_auth_token');

    $response = callTwilioRoute($method, '/');

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('allows a genuinely signed Twilio request without proxy headers', function ($method) {
    $parameters = $method === 'POST' ? twilioWebhookParameters() : twilioWebhookParameters();

    $response = callSignedTwilioRoute($method, '/', $parameters);

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('allows a signed request behind X-Forwarded-Host and X-Forwarded-Proto', function ($method) {
    $parameters = twilioWebhookParameters();

    $server = [
        'HTTP_X_FORWARDED_HOST' => 'yap.example.org',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ];

    $response = callSignedTwilioRoute($method, '/', $parameters, $server, '*');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('allows a signed request with chained X-Forwarded-Host values', function ($method) {
    $parameters = twilioWebhookParameters();

    $server = [
        'HTTP_X_FORWARDED_HOST' => 'a.example.org, edge.internal',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ];

    $response = callSignedTwilioRoute($method, '/', $parameters, $server, '*');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('allows a signed request when X-Forwarded-Host is present but empty', function ($method) {
    $parameters = twilioWebhookParameters();

    // Without TRUSTED_PROXIES the empty header is ignored and validation uses Host.
    $signature = TwilioSignatureTestHelper::signature($method, '/', $parameters, [], null);

    $response = callTwilioRoute($method, '/', $parameters, [
        'HTTP_X_FORWARDED_HOST' => '',
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]);

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('allows a signed request with a non-standard X-Forwarded-Port', function ($method) {
    $parameters = twilioWebhookParameters();

    $server = [
        'HTTP_X_FORWARDED_HOST' => 'yap.example.org',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_PORT' => '8443',
    ];

    $response = callSignedTwilioRoute($method, '/', $parameters, $server, '*');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('rejects a signed request when the proxy strips a path prefix without X-Forwarded-Prefix', function ($method) {
    $parameters = twilioWebhookParameters();

    putenv('TRUSTED_PROXIES=*');
    $_ENV['TRUSTED_PROXIES'] = '*';
    config(['trustedproxy.proxies' => '*']);

    // Twilio signs the public URL including /yap; the app only sees /index.php.
    $server = [
        'HTTP_X_FORWARDED_HOST' => 'yap.example.org',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ];

    $signature = (new RequestValidator(TWILIO_SIG_TOKEN))->computeSignature(
        'https://yap.example.org/yap/index.php',
        $method === 'POST' ? $parameters : [],
    );

    $response = callTwilioRoute($method, '/index.php', $parameters, array_merge($server, [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]));

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('allows a signed request when the proxy strips a path prefix and sends X-Forwarded-Prefix', function ($method) {
    $parameters = twilioWebhookParameters();

    $server = [
        'HTTP_X_FORWARDED_HOST' => 'yap.example.org',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_PREFIX' => '/yap',
    ];

    $response = callSignedTwilioRoute($method, '/index.php', $parameters, $server, '*');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('allows a signed request when X-Original-Host differs from X-Forwarded-Host', function ($method) {
    $parameters = twilioWebhookParameters();

    $server = [
        'HTTP_X_FORWARDED_HOST' => 'yap.example.org',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_ORIGINAL_HOST' => 'legacy.example.org',
    ];

    $response = callSignedTwilioRoute($method, '/', $parameters, $server, '*');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('rejects forwarded-host signatures when TRUSTED_PROXIES is not configured', function ($method) {
    $parameters = twilioWebhookParameters();

    $server = [
        'HTTP_X_FORWARDED_HOST' => 'yap.example.org',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ];

    // Twilio signed the public URL; without TRUSTED_PROXIES Yap validates against localhost.
    $publicUrl = $method === 'POST'
        ? 'https://yap.example.org/'
        : 'https://yap.example.org/?' . http_build_query($parameters);
    $bodyParams = $method === 'POST' ? $parameters : [];
    $signature = (new RequestValidator(TWILIO_SIG_TOKEN))->computeSignature($publicUrl, $bodyParams);

    $response = callTwilioRoute($method, '/', $parameters, array_merge($server, [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]));

    $response->assertStatus(403);
})->with(['GET', 'POST']);

test('dev bypass skips validation for unsigned requests in non-production', function ($method) {
    config(['twilio.disable_signature_validation' => true]);

    $response = callTwilioRoute($method, '/');

    $response->assertStatus(200);
})->with(['GET', 'POST']);

test('per-service-body auth token is used on the first webhook when override_service_body_id is present', function () {
    $serviceToken = 'service-body-token';
    session()->put('override_twilio_auth_token', $serviceToken);

    $parameters = twilioWebhookParameters();
    $signature = (new RequestValidator($serviceToken))->computeSignature('http://localhost/', $parameters);

    $response = callTwilioRoute('POST', '/', $parameters, [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]);

    $response->assertStatus(200);
});

test('per-service-body auth token is not re-applied mid-call once call_state exists', function () {
    session()->put('call_state', 'STARTED');
    session()->put('override_twilio_auth_token', 'stale-token');

    $parameters = twilioWebhookParameters();
    $signature = (new RequestValidator(TWILIO_SIG_TOKEN))->computeSignature('http://localhost', $parameters);

    $response = callTwilioRoute('POST', '/input-method.php', $parameters, [
        'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ]);

    // Signed with the global token, but session still holds a stale override.
    $response->assertStatus(403);
});

/**
 * A POST signed with a token the sender made up, on an install with its own token.
 *
 * @param  array<string, mixed>  $overrides
 */
function callRouteSignedWithForgedToken(string $method, string $uri, array $overrides)
{
    session()->forget('override_twilio_auth_token');
    app(SettingsService::class)->set('twilio_auth_token', TWILIO_SIG_TOKEN);

    $parameters = array_merge(twilioWebhookParameters(), $overrides);
    $signedUrl = 'http://localhost' . $uri . ($method === 'GET' ? '?' . http_build_query($parameters) : '');
    $signature = (new RequestValidator('forged-token'))
        ->computeSignature($signedUrl, $method === 'GET' ? [] : $parameters);

    return callTwilioRoute($method, $uri, $parameters, ['HTTP_X_TWILIO_SIGNATURE' => $signature]);
}

test('a request cannot supply the auth token its own signature is checked with', function ($method) {
    callRouteSignedWithForgedToken($method, '/input-method.php', ['override_twilio_auth_token' => 'forged-token'])
        ->assertStatus(403);

    expect(session()->has('override_twilio_auth_token'))->toBeFalse();
})->with(['GET', 'POST']);

test('a request without a signature cannot leave credentials in the session for a later one', function () {
    session()->forget('override_twilio_auth_token');

    // Not a Twilio route, so nothing checks a signature here.
    $this->get('/api/v1/version?override_twilio_auth_token=forged-token&override_twilio_account_sid=ACforged');

    expect(session()->has('override_twilio_auth_token'))->toBeFalse()
        ->and(session()->has('override_twilio_account_sid'))->toBeFalse();
});

test('a request cannot replace the credentials the call already has', function () {
    session()->put('override_twilio_account_sid', 'ACservicebody');

    callSignedTwilioRoute('POST', '/', twilioWebhookParameters() + [
        'override_twilio_account_sid' => 'ACforged',
        'override_twilio_auth_token' => 'forged-token',
    ])->assertStatus(200);

    expect(session()->get('override_twilio_auth_token'))->toBe(TWILIO_SIG_TOKEN)
        ->and(session()->get('override_twilio_account_sid'))->toBe('ACservicebody');
});

// The session store reads a dot in a key as nesting, and JSON keys can hold one.
test('a JSON key with a dot cannot reach the credentials or other session values', function () {
    session()->forget('override_twilio_auth_token');

    $this->postJson('/api/v1/login', [
        'override_twilio_auth_token.x' => 'forged-token',
        'call_token.override_' => 'forged',
    ]);

    expect(session()->has('override_twilio_auth_token'))->toBeFalse()
        ->and(session()->has('call_token'))->toBeFalse();
});

test('a request can still override other settings for the call', function () {
    callSignedTwilioRoute('POST', '/', twilioWebhookParameters() + ['override_title' => 'Another title'])
        ->assertStatus(200);

    expect(session()->get('override_title'))->toBe('Another title');
});
