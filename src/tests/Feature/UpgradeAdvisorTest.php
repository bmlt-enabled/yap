<?php

use App\Models\Alert;
use App\Services\GeocodingService;
use App\Services\HttpService;
use App\Services\SettingsService;
use App\Services\TimeZoneService;
use App\Services\TwilioService;
use Illuminate\Support\Facades\Http;
use Tests\FakeHttp;
use Tests\FakeTwilioHttpClient;

use Tests\Support\TwilioComplianceMocks;

beforeEach(function () {
    FakeHttp::install();
    $fakeHttpClient = new FakeTwilioHttpClient();
    $this->twilioClient = mock('Twilio\Rest\Client', [
        "username" => "fake",
        "password" => "fake",
        "httpClient" => $fakeHttpClient
    ])->makePartial();
    TwilioComplianceMocks::apply($this->twilioClient);
    $this->twilioService = mock(TwilioService::class)->makePartial();
});

test('version test', function ($method) {
    $settings = new SettingsService();
    app()->instance(SettingsService::class, $settings);
    $response = $this->call($method, '/api/v1/version');
    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "application/json")
        ->assertJsonStructure([
            'version',
        ])
        ->assertJson([
            'version' => $settings->version(),
        ]);
})->with(['GET']);

test('version test as jsonp', function ($method) {
    $settings = new SettingsService();
    app()->instance(SettingsService::class, $settings);
    $response = $this->call($method, '/api/v1/version?callback=bro');

    $responseData = $response->getContent();

    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "application/javascript");

    // Extract the JSON data from JSONP callback
    expect($responseData)->toStartWith('bro(');
    expect($responseData)->toEndWith(');');

    // Parse the JSON inside the callback
    $jsonString = substr($responseData, 4, -2); // Remove "bro(" and ");"
    $data = json_decode($jsonString, true);

    // Assert the structure and version
    expect($data)->toHaveKeys(['version']);
    expect($data['version'])->toBe($settings->version());
})->with(['GET']);

test('fake twilio credentials should return a rest error', function ($method) {
    $settings = new SettingsService();
    $settings->set("twilio_account_sid", "fake");
    $settings->set("twilio_auth_token", "fake");
    app()->instance(SettingsService::class, $settings);
    useUnauthorizedTwilioClient();
    $response = $this->call($method, '/api/v1/upgrade');
    # should return a rest error simliar to this
    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "application/json")
        ->assertJson([
            'status' => false,
            'message' => "Twilio Rest Error: [HTTP 401] Unable to fetch page: Authentication Error - invalid username",
        ]);
})->with(['GET']);

test('fake twilio credentials should return a rest error but suppress it', function ($method) {
    $settings = new SettingsService();
    $settings->set("twilio_account_sid", "fake");
    $settings->set("twilio_auth_token", "fake");
    $settings->set("exclude_errors_on_login_page", ["twilioFakeCredentials"]);
    app()->instance(SettingsService::class, $settings);
    useUnauthorizedTwilioClient();
    $response = $this->call($method, '/api/v1/upgrade');
    # should return a rest error simliar to this
    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "application/json")
        ->assertJson([
            'status' => true,
        ]);
})->with(['GET']);

test('version test check cors headers', function ($method) {
    $settings = new SettingsService();
    app()->instance(SettingsService::class, $settings);
    $response = $this->call($method, '/api/v1/version');

    $data = json_decode($response->getContent(), true);

    $response
        ->assertStatus(200)
        ->assertHeader("Access-Control-Allow-Origin", "*")
        ->assertJsonStructure([
            'version',
        ]);

    // Verify the version is in the response
    expect($data['version'])->toBe($settings->version());
})->with(['GET']);

test('test with misconfigured phone number', function ($method) {
    $misconfiguredNumber = "+18889822614";
    $settingsService = new SettingsService();
    $this->twilioService->shouldReceive("client")->withArgs([])->andReturn($this->twilioClient);
    $this->twilioService->shouldReceive("settings")->andReturn($settingsService);
    $geocodingService = mock(GeocodingService::class)->makePartial();
    app()->instance(SettingsService::class, instance: $settingsService);

    $geocodingService
        ->shouldReceive("ping")
        ->withArgs(["91409"])
        ->andReturn((object)['status' => 'OK'])
        ->once();
    app()->instance(GeocodingService::class, $geocodingService);

    $timezoneService = mock(TimeZoneService::class)->makePartial();
    $timezoneService
        ->shouldReceive("getTimeZoneForCoordinates")
        ->withAnyArgs()
        ->andReturn((object)['status' => 'OK'])
        ->once();
    app()->instance(TimeZoneService::class, $timezoneService);

    Alert::createMisconfiguredPhoneNumberAlert($misconfiguredNumber);

    $this->twilioService->client()->shouldReceive('getAccountSid')->andReturn("123");
    $incomingPhoneNumberContext = mock('\Twilio\Rest\Api\V2010\Account\InstanceContext');
    $incomingPhoneNumberInstance= mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberInstance');
    $incomingPhoneNumberInstance->voiceUrl = "http://localhost:3100/yap/index.php";
    $incomingPhoneNumberInstance->phoneNumber = "+12125551212";
    $incomingPhoneNumberInstance->sid = "PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    $incomingPhoneNumberContext->shouldReceive('read')->withNoArgs()
        ->andReturn([$incomingPhoneNumberInstance])->zeroOrMoreTimes();

    // mocking TwilioRestClient->incomingPhoneNumbers->read();
    $this->twilioService->client()->incomingPhoneNumbers = $incomingPhoneNumberContext;

    app()->instance(TwilioService::class, $this->twilioService);

    $response = $this->call($method, '/api/v1/upgrade');
    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "application/json")
        ->assertJson(
            [
                "status"=>true,
                "message"=>"Ready To Yap!",
                "warnings"=>sprintf("%s is/are phone numbers that are missing Twilio Call Status Changes Callback status.php webhook. This will not allow call reporting to work correctly.  For more information review the documentation page https://yap.bmlt.app/general/reports.", $misconfiguredNumber),
                "version"=>$settingsService->version(),
                "build"=>"local"
            ]
        );
})->with(['GET']);

test('test with smtp settings missing', function ($method) {
    $settingsService = new SettingsService();
    $settingsService->set("smtp_host", "bro");
    $settingsService->set("smtp_username", "bro");
    $settingsService->set("smtp_password", "bro");
    $settingsService->set("smtp_secure", false);
    $settingsService->set("smtp_from_address", "bro@bro.com");
    $settingsService->set("smtp_from_name", "name");
    $this->twilioService->shouldReceive("client")->withArgs([])->andReturn($this->twilioClient);
    $this->twilioService->shouldReceive("settings")->andReturn($settingsService);
    $geocodingService = mock(GeocodingService::class)->makePartial();
    app()->instance(SettingsService::class, instance: $settingsService);

    $geocodingService
        ->shouldReceive("ping")
        ->withArgs(["91409"])
        ->andReturn((object)['status' => 'OK'])
        ->once();
    app()->instance(GeocodingService::class, $geocodingService);

    $timezoneService = mock(TimeZoneService::class)->makePartial();
    $timezoneService
        ->shouldReceive("getTimeZoneForCoordinates")
        ->withAnyArgs()
        ->andReturn((object)['status' => 'OK'])
        ->once();
    app()->instance(TimeZoneService::class, $timezoneService);

    $this->twilioService->client()->shouldReceive('getAccountSid')->andReturn("123");
    $incomingPhoneNumberContext = mock('\Twilio\Rest\Api\V2010\Account\InstanceContext');
    $incomingPhoneNumberInstance= mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberInstance');
    $incomingPhoneNumberInstance->voiceUrl = "http://localhost:3100/yap/index.php";
    $incomingPhoneNumberInstance->phoneNumber = "+12125551212";
    $incomingPhoneNumberInstance->sid = "PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    $incomingPhoneNumberContext->shouldReceive('read')->withNoArgs()
        ->andReturn([$incomingPhoneNumberInstance])->zeroOrMoreTimes();

    // mocking TwilioRestClient->incomingPhoneNumbers->read();
    $this->twilioService->client()->incomingPhoneNumbers = $incomingPhoneNumberContext;

    app()->instance(TwilioService::class, $this->twilioService);

    $response = $this->call($method, 'api/v1/upgrade');
    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "application/json")
        ->assertJson(
            [
                "status"=>true,
                "message"=>"Ready To Yap!",
                "warnings"=>sprintf(""),
                "version"=>$settingsService->version(),
                "build"=>"local"
            ]
        );
})->with(['GET']);

//test('bad google maps api key', function () {
//    $settings = new SettingsService();
//    $GLOBALS['google_maps_endpoint'] = 'https://maps.googleapis.com/maps/api/geocode/json?key=bad_key';
//    app()->instance(SettingsService::class, $settings);
//    $response = $this->get('/api/v1/upgrade');
//    $response
//        ->assertStatus(200)
//        ->assertHeader("Content-Type", "application/json")
//        ->assertJson([
//            'status' => false,
//            'message' => 'Your Google Maps API key came back with the following error. The provided API key is invalid.  Please make sure you have the Google Maps Geocoding API enabled and that the API key is entered properly and has no referer restrictions. You can check your key at the Google API console here: https://console.cloud.google.com/apis/',
//            'warnings' => '',
//            'version' => $settings->version(),
//            'build' => 'local'
//        ]);
//});

//test('bad timezone api key', function () {
//    $GLOBALS['google_maps_endpoint'] = 'http://localhost:3100/yap/stub/geocode?key=stub';
//    $response = $this->get('/api/v1/upgrade');
//    $response
//        ->assertStatus(200)
//        ->assertHeader("Content-Type", "application/json")
//        ->assertJson([
//            'status' => false,
//            'message' => 'Your Google Maps API key came back with the following error. The provided API key is invalid. Please make sure you have the Google Time Zone API enabled and that the API key is entered properly and has no referer restrictions. You can check your key at the Google API console here: https://console.cloud.google.com/apis/',
//            'warnings' => '',
//            'version' => $GLOBALS['version'],
//            'build' => 'local'
//        ]);
//});

// --- geocoding_provider = bmlt_geo (#1714) ----------------------------------

/**
 * Twilio answers with one correctly configured number, so the advisor gets
 * past its Twilio checks and reports on everything before them.
 */
function twilioWithOneNumber($test, SettingsService $settings): void
{
    $test->twilioService->shouldReceive("client")->withArgs([])->andReturn($test->twilioClient);
    $test->twilioService->shouldReceive("settings")->andReturn($settings);
    $test->twilioService->client()->shouldReceive('getAccountSid')->andReturn("123");
    $incomingPhoneNumberContext = mock('\Twilio\Rest\Api\V2010\Account\InstanceContext');
    $incomingPhoneNumberInstance = mock('\Twilio\Rest\Api\V2010\Account\IncomingPhoneNumberInstance');
    $incomingPhoneNumberInstance->voiceUrl = "http://localhost:3100/yap/index.php";
    $incomingPhoneNumberInstance->phoneNumber = "+12125551212";
    $incomingPhoneNumberInstance->sid = "PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    $incomingPhoneNumberContext->shouldReceive('read')->withNoArgs()
        ->andReturn([$incomingPhoneNumberInstance])->zeroOrMoreTimes();
    $test->twilioService->client()->incomingPhoneNumbers = $incomingPhoneNumberContext;
    app()->instance(TwilioService::class, $test->twilioService);
}

/**
 * BMLT Geo settings with no Google key. With $geoHost, BMLT Geo is looked for
 * there instead of geo.aws.bmlt.app: Http::fake keeps the first stub that
 * matches, so a test can't override FakeHttp's BMLT Geo stubs, but it can fake
 * a host FakeHttp doesn't know.
 */
function bmltGeoSettings(?string $geoHost = null): SettingsService
{
    cache()->flush();
    $settings = new SettingsService();
    $settings->set("geocoding_provider", "bmlt_geo");
    $settings->set("bmlt_geo_api_key", "geo_TESTTESTTEST");
    $settings->set("google_maps_api_key", "");
    if ($geoHost !== null) {
        $settings->set("bmlt_geo_url", "https://" . $geoHost);
    }
    app()->instance(SettingsService::class, $settings);

    return $settings;
}

test('System Health checks BMLT Geo and never calls Google when it is selected', function () {
    $settings = bmltGeoSettings();
    twilioWithOneNumber($this, $settings);

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson([
            "status" => true,
            "message" => "Ready To Yap!",
            "warnings" => "",
        ]);

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://geo.aws.bmlt.app/api/geocode?'));
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://geo.aws.bmlt.app/api/timezone?'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'maps.googleapis.com'));
});

test('System Health reports a BMLT Geo key problem by name', function (int $httpStatus, string $body, string $message) {
    Http::fake(['geo-errors.test/*' => Http::response($body, $httpStatus)]);
    bmltGeoSettings('geo-errors.test');

    $response = $this->get('/api/v1/upgrade')->assertStatus(200)->json();

    expect($response['status'])->toBeFalse()
        ->and($response['message'])->toStartWith('BMLT Geo geocoding check failed (geocoding_provider is bmlt_geo).')
        ->and($response['message'])->toContain($message)
        ->and($response['message'])->toContain('https://yap.bmlt.app/general/geocoding-providers')
        ->and($response['message'])->not->toContain('Google');
})->with([
    'invalid key' => [401, '{"code":"api_key_invalid","message":"Invalid or revoked API key."}', 'BMLT Geo rejected the API key (HTTP 401 api_key_invalid: Invalid or revoked API key.)'],
    'unapproved account' => [403, '{"code":"account_not_approved","message":"Your account has not been approved yet."}', 'The BMLT Geo account has not been approved yet'],
    'unverified email' => [403, '{"code":"email_not_verified","message":"Your email address has not been verified."}', "Verify the BMLT Geo account's email address"],
    'bad region' => [422, '{"code":"validation_failed","message":"The selected region is invalid.","errors":{"region":["The selected region is invalid."]}}', 'HTTP 422 validation_failed: The selected region is invalid.). Check location_lookup_bias.'],
    // A BMLT Geo server older than geo-api#1 sends no code.
    'invalid key, no code' => [401, '{"message":"Invalid or revoked API key."}', 'BMLT Geo rejected the API key (HTTP 401: Invalid or revoked API key.)'],
]);

test('System Health reports a missing BMLT Geo key as a missing required setting', function () {
    $settings = bmltGeoSettings();
    $settings->set("bmlt_geo_api_key", "");

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson([
            "status" => false,
            "message" => "Missing required setting(s): bmlt_geo_api_key.",
        ]);
});

test('System Health reports an unreachable BMLT Geo', function () {
    Http::fake(['geo-down.test/*' => Http::failedConnection()]);
    bmltGeoSettings('geo-down.test');

    $response = $this->get('/api/v1/upgrade')->assertStatus(200)->json();

    expect($response['status'])->toBeFalse()
        ->and($response['message'])->toContain('Could not reach BMLT Geo at https://geo-down.test');
});

test('System Health reports a BMLT Geo time zone failure', function () {
    Http::fake([
        'geo-tz.test/api/geocode*' => Http::response(FakeHttp::fixture('google/geocode-91409.json')),
        'geo-tz.test/api/timezone*' => Http::response('{"message":"Your account has not been approved yet."}', 403),
    ]);
    bmltGeoSettings('geo-tz.test');

    $response = $this->get('/api/v1/upgrade')->assertStatus(200)->json();

    expect($response['status'])->toBeFalse()
        ->and($response['message'])->toStartWith('BMLT Geo time zone check failed (geocoding_provider is bmlt_geo).')
        ->and($response['message'])->toContain('HTTP 403');
});

test('a BMLT Geo rate limit or busy lookup is a System Health warning, not a failure', function (int $httpStatus, string $body, string $retryAfter, string $warning) {
    Http::fake([
        'geo-busy.test/api/geocode*' => Http::response($body, $httpStatus, ['Retry-After' => $retryAfter]),
        'geo-busy.test/api/timezone*' => Http::response(FakeHttp::fixture('bmlt-geo/timezone.json')),
    ]);
    $settings = bmltGeoSettings('geo-busy.test');
    twilioWithOneNumber($this, $settings);

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson([
            "status" => true,
            "message" => "Ready To Yap!",
            "warnings" => "BMLT Geo geocoding check: " . $warning,
        ]);
})->with([
    'key rate limited' => [429, '{"code":"key_rate_limited","message":"Too many requests."}', '30',
        'BMLT Geo rate limit reached for this API key (HTTP 429 key_rate_limited: Too many requests.). Try again in 30 seconds.'],
    'upstream quota exceeded' => [503, '{"status":"error","code":"upstream_quota_exceeded","reason":"Upstream geocoding quota exceeded. Please retry later."}', '60',
        "BMLT Geo's Google quota is used up, for every BMLT Geo user, not just this key (HTTP 503 upstream_quota_exceeded: Upstream geocoding quota exceeded. Please retry later.). Try again in 60 seconds."],
    'lookup in progress' => [503, '{"status":"error","code":"lookup_in_progress","reason":"Geocoding this request is already in progress. Please retry shortly."}', '1',
        'BMLT Geo was already looking up the same location for another request (HTTP 503 lookup_in_progress: Geocoding this request is already in progress. Please retry shortly.). The next try is answered from its cache. Try again in 1 second.'],
]);

test('System Health rejects an unknown geocoding_provider', function () {
    $settings = new SettingsService();
    $settings->set("geocoding_provider", "mapquest");
    app()->instance(SettingsService::class, $settings);

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson([
            "status" => false,
            "message" => 'Unknown geocoding_provider "mapquest". Set it to "google" (Google Maps, the default) or "bmlt_geo" (BMLT Geo). See https://yap.bmlt.app/general/geocoding-providers',
        ]);
});

test('System Health still checks Google for an install with no geocoding settings', function () {
    cache()->flush();
    $settings = new SettingsService();
    app()->instance(SettingsService::class, $settings);
    twilioWithOneNumber($this, $settings);

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson(["status" => true, "message" => "Ready To Yap!"]);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'maps.googleapis.com/maps/api/geocode/json?key=not-a-real-key&address=91409'));
    Http::assertSent(fn ($request) => str_contains($request->url(), 'maps.googleapis.com/maps/api/timezone/json?key=not-a-real-key'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'geo.aws.bmlt.app'));
});

test('System Health warns when BMLT Geo finds no match for the test address', function () {
    Http::fake([
        'geo-zero.test/api/geocode*' => Http::response(FakeHttp::fixture('google/geocode-no-results.json')),
        'geo-zero.test/api/timezone*' => Http::response(FakeHttp::fixture('bmlt-geo/timezone.json')),
    ]);
    $settings = bmltGeoSettings('geo-zero.test');
    twilioWithOneNumber($this, $settings);

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson([
            "status" => true,
            "message" => "Ready To Yap!",
            "warnings" => "BMLT Geo found no match for the test address 91409. Check location_lookup_bias. See https://yap.bmlt.app/general/geocoding-providers",
        ]);
});

test('System Health fails when a Google reply is not JSON, as before BMLT Geo', function (string $failingApi) {
    cache()->flush();
    $settings = new SettingsService();
    app()->instance(SettingsService::class, $settings);
    twilioWithOneNumber($this, $settings);

    // What a blocking proxy or firewall sends back: an HTML page or an empty
    // body. Everything else (the BMLT root server, the other Google API) is
    // served by FakeHttp as usual.
    $real = new HttpService();
    $http = mock(HttpService::class)->makePartial();
    $http->shouldReceive('get')->andReturnUsing(
        fn ($url, $ttl = 0, $extraHeaders = []) => str_contains($url, "maps.googleapis.com/maps/api/{$failingApi}/json")
            ? ($failingApi === 'geocode' ? '<html><body>403 Forbidden by proxy</body></html>' : '')
            : $real->get($url, $ttl, $extraHeaders)
    );
    app()->instance(HttpService::class, $http);

    $this->get('/api/v1/upgrade')
        ->assertStatus(200)
        ->assertJson([
            "status" => false,
            "message" => "HTTP Error connecting to Google Maps API, check your network settings.",
        ]);
})->with(['geocode', 'timezone']);
