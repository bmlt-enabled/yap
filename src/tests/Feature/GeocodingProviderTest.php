<?php

use App\Constants\GeocodingProvider;
use App\Services\Geo\BmltGeoProvider;
use App\Services\Geo\GeoProvider;
use App\Services\Geo\GoogleMapsGeoProvider;
use App\Services\GeocodingService;
use App\Services\SettingsService;
use App\Services\TimeZoneService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\FakeHttp;

const FAKE_GEO_KEY = 'geo_TESTTESTTEST';

beforeEach(function () {
    cache()->flush();
});

function useBmltGeo(array $extra = []): SettingsService
{
    $settings = new SettingsService();
    $settings->set('geocoding_provider', GeocodingProvider::BMLT_GEO);
    $settings->set('bmlt_geo_api_key', FAKE_GEO_KEY);
    foreach ($extra as $name => $value) {
        $settings->set($name, $value);
    }
    app()->instance(SettingsService::class, $settings);

    return $settings;
}

function sentToGoogle(): bool
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'maps.googleapis.com'))->isNotEmpty();
}

function sentToBmltGeo(): int
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'geo.aws.bmlt.app'))->count();
}

// --- an existing Google install ---------------------------------------------

test('an install with no geocoding settings keeps using Google Maps', function () {
    FakeHttp::install();
    app()->instance(SettingsService::class, new SettingsService());

    expect(app(SettingsService::class)->geocodingProvider())->toBe(GeocodingProvider::GOOGLE)
        ->and(app(GeoProvider::class))->toBeInstanceOf(GoogleMapsGeoProvider::class)
        ->and(app(SettingsService::class)->minimalRequiredSettings())
            ->toContain('google_maps_api_key')
            ->not->toContain('bmlt_geo_api_key');

    $coordinates = app(GeocodingService::class)->getCoordinatesForAddress('Raleigh, NC');

    expect($coordinates->location)->toBe('Raleigh, NC, USA')
        ->and($coordinates->latitude)->toBe(35.7795897)
        ->and($coordinates->longitude)->toBe(-78.6381787);

    // The same request Yap made before providers existed: key and bias in the query.
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://maps.googleapis.com/maps/api/geocode/json?key=not-a-real-key&address=Raleigh%2C+NC&components=country%3Aus'));
    expect(sentToBmltGeo())->toBe(0);
});

test('an unknown provider falls back to Google Maps for lookups', function () {
    $settings = new SettingsService();
    $settings->set('geocoding_provider', 'mapquest');
    app()->instance(SettingsService::class, $settings);

    expect(app(GeoProvider::class))->toBeInstanceOf(GoogleMapsGeoProvider::class);
});

test('the provider setting is case and space insensitive', function () {
    $settings = useBmltGeo(['geocoding_provider' => ' BMLT_Geo ']);

    expect($settings->geocodingProvider())->toBe(GeocodingProvider::BMLT_GEO)
        ->and(app(GeoProvider::class))->toBeInstanceOf(BmltGeoProvider::class);
});

// --- BMLT Geo lookups --------------------------------------------------------

test('BMLT Geo geocodes an address without a Google key', function () {
    FakeHttp::install();
    useBmltGeo(['google_maps_api_key' => '']);

    $coordinates = app(GeocodingService::class)->getCoordinatesForAddress('Raleigh, NC');

    expect($coordinates->location)->toBe('Raleigh, NC, USA')
        ->and($coordinates->latitude)->toBe(35.7795897)
        ->and($coordinates->longitude)->toBe(-78.6381787)
        ->and(sentToGoogle())->toBeFalse();

    Http::assertSent(function (Request $request) {
        return str_starts_with($request->url(), 'https://geo.aws.bmlt.app/api/geocode?')
            && $request->hasHeader('Authorization', 'Bearer ' . FAKE_GEO_KEY)
            && !str_contains($request->url(), FAKE_GEO_KEY)
            && $request['application'] === 'yap'
            && $request['search'] === 'Raleigh, NC'
            && $request['region'] === 'us'
            && $request['referrer'] === rtrim(url('/'), '/');
    });
});

test('BMLT Geo returns empty coordinates when nothing matches', function () {
    FakeHttp::install();
    useBmltGeo();

    $coordinates = app(GeocodingService::class)->getCoordinatesForAddress('Nowhere At All');

    expect($coordinates->latitude)->toBeNull()
        ->and($coordinates->longitude)->toBeNull();
});

test('BMLT Geo looks up time zones', function () {
    FakeHttp::install();
    useBmltGeo();

    $timeZone = app(TimeZoneService::class)->getTimeZoneForCoordinates('34.2011137', '-118.475058');

    expect($timeZone->status)->toBe('OK')
        ->and($timeZone->timeZoneId)->toBe('America/Los_Angeles')
        ->and(sentToGoogle())->toBeFalse();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://geo.aws.bmlt.app/api/timezone?')
        && $request['location'] === '34.2011137,-118.475058'
        && $request->hasHeader('Authorization', 'Bearer ' . FAKE_GEO_KEY));
});

test('the key can come from the BMLT_GEO_API_KEY environment variable', function () {
    FakeHttp::install();
    putenv('BMLT_GEO_API_KEY=geo_FROMENVIRONMENT');
    try {
        useBmltGeo(['bmlt_geo_api_key' => '']);

        app(GeocodingService::class)->getCoordinatesForAddress('Raleigh, NC');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer geo_FROMENVIRONMENT'));
    } finally {
        putenv('BMLT_GEO_API_KEY');
    }
});

test('bmlt_geo_url points lookups at another BMLT Geo server', function () {
    Http::fake(['https://geo.example.org/api/timezone*' => Http::response(FakeHttp::fixture('bmlt-geo/timezone.json'))]);
    useBmltGeo(['bmlt_geo_url' => 'https://geo.example.org/']);

    expect(app(TimeZoneService::class)->getTimeZoneForCoordinates('1', '2')->timeZoneId)->toBe('America/Los_Angeles');
});

// --- what still comes first -------------------------------------------------

test('custom_geocoding is used before BMLT Geo', function () {
    Http::fake();
    useBmltGeo(['custom_geocoding' => [['location' => 'Pasco County, FL', 'latitude' => '28.3', 'longitude' => '-82.4']]]);

    $coordinates = app(GeocodingService::class)->getCoordinatesForAddress('Pasco County, FL');

    expect($coordinates->location)->toBe('Pasco County, FL')
        ->and($coordinates->latitude)->toBe('28.3')
        ->and($coordinates->longitude)->toBe('-82.4');
    Http::assertNothingSent();
});

test('timezone_default is used instead of a BMLT Geo lookup', function () {
    Http::fake();
    useBmltGeo(['timezone_default' => ['timeZoneId' => 'America/Chicago']]);

    expect(app(TimeZoneService::class)->getTimeZoneForCoordinates('34.2', '-118.4')->timeZoneId)->toBe('America/Chicago');
    Http::assertNothingSent();
});

// --- required settings -------------------------------------------------------

test('with BMLT Geo selected the BMLT Geo key is required instead of the Google key', function () {
    $settings = useBmltGeo();

    expect($settings->minimalRequiredSettings())
        ->toContain('bmlt_geo_api_key')
        ->not->toContain('google_maps_api_key');
});

test('the BMLT Geo key is never shown in the settings list', function () {
    $settings = new SettingsService();
    $allowlist = $settings->allowlist();

    expect($allowlist['bmlt_geo_api_key']['hidden'])->toBeTrue()
        ->and($allowlist['bmlt_geo_api_key']['overridable'])->toBeFalse()
        ->and($allowlist['geocoding_provider']['overridable'])->toBeFalse()
        ->and($allowlist['geocoding_provider']['default'])->toBe(GeocodingProvider::GOOGLE);
});

// --- errors ------------------------------------------------------------------

test('BMLT Geo errors without a code (a server older than geo-api#1) still get a status and message', function ($response, string $status, string $message) {
    Http::fake(['*geo.aws.bmlt.app/api/geocode*' => $response]);
    useBmltGeo();

    $result = app(GeoProvider::class)->geocode('Raleigh, NC');

    expect($result->status)->toBe($status)
        ->and($result->results)->toBe([])
        ->and($result->error_message)->toContain($message)
        ->and($result->error_message)->not->toContain(FAKE_GEO_KEY);
})->with([
    'invalid key' => [fn () => Http::response(['message' => 'Invalid or revoked API key.'], 401), 'REQUEST_DENIED', 'BMLT Geo rejected the API key (HTTP 401: Invalid or revoked API key.)'],
    'unapproved account' => [fn () => Http::response(['message' => 'Your account has not been approved yet.'], 403), 'REQUEST_DENIED', 'A BMLT Geo admin approves new accounts by hand'],
    'bad request' => [fn () => Http::response(['message' => 'The selected region is invalid.'], 422), 'INVALID_REQUEST', 'HTTP 422: The selected region is invalid.'],
    'rate limited' => [fn () => Http::response(['message' => 'Too many requests.'], 429, ['Retry-After' => '42']), 'OVER_QUERY_LIMIT', 'Try again in 42 seconds.'],
    'upstream quota' => [fn () => Http::response(['status' => 'error', 'reason' => 'Upstream geocoding quota exceeded. Please retry later.'], 503, ['Retry-After' => '60']), 'OVER_QUERY_LIMIT', 'BMLT Geo is temporarily unavailable (HTTP 503: Upstream geocoding quota exceeded. Please retry later.). Try again in 60 seconds.'],
    'lookup already in progress' => [fn () => Http::response(['status' => 'error', 'reason' => 'Geocoding this request is already in progress. Please retry shortly.'], 503, ['Retry-After' => '1']), 'OVER_QUERY_LIMIT', 'BMLT Geo is temporarily unavailable (HTTP 503: Geocoding this request is already in progress. Please retry shortly.). Try again in 1 second.'],
    'upstream error' => [fn () => Http::response(['status' => 'error', 'reason' => 'Upstream geocoding service error: UNKNOWN_ERROR'], 502), 'UNKNOWN_ERROR', 'BMLT Geo returned an error (HTTP 502: Upstream geocoding service error'],
    'not JSON' => [fn () => Http::response('<html>gateway</html>', 200), 'UNREADABLE_RESPONSE', 'not JSON'],
]);

// The bodies bmlt-enabled/geo-api sends since geo-api#1 (aa35034c): the same
// HTTP statuses and text as before, plus a stable `code`.
test('BMLT Geo error codes pick the message, and the HTTP status picks the status', function (string $path, $response, string $status, string $code, string $message) {
    Http::fake(['*geo.aws.bmlt.app/*' => $response]);
    useBmltGeo();

    $result = $path === 'geocode'
        ? app(GeoProvider::class)->geocode('Raleigh, NC')
        : app(GeoProvider::class)->timezone('0', '-150');
    $text = $path === 'geocode' ? $result->error_message : $result->errorMessage;

    expect($result->status)->toBe($status)
        ->and($result->bmlt_geo_code)->toBe($code)
        ->and($text)->toBe($message)
        ->and($text)->not->toContain(FAKE_GEO_KEY);
})->with([
    'missing key' => ['geocode', fn () => Http::response(['code' => 'api_key_missing', 'message' => 'API key required.'], 401), 'REQUEST_DENIED', 'api_key_missing',
        'BMLT Geo rejected the API key (HTTP 401 api_key_missing: API key required.). Check bmlt_geo_api_key.'],
    'invalid key' => ['geocode', fn () => Http::response(['code' => 'api_key_invalid', 'message' => 'Invalid or revoked API key.'], 401), 'REQUEST_DENIED', 'api_key_invalid',
        'BMLT Geo rejected the API key (HTTP 401 api_key_invalid: Invalid or revoked API key.). Check bmlt_geo_api_key, or create a new key in BMLT Geo if it was revoked.'],
    'account not approved' => ['geocode', fn () => Http::response(['code' => 'account_not_approved', 'message' => 'Your account has not been approved yet.'], 403), 'REQUEST_DENIED', 'account_not_approved',
        'BMLT Geo refused the API key (HTTP 403 account_not_approved: Your account has not been approved yet.). The BMLT Geo account has not been approved yet; a BMLT Geo admin approves new accounts by hand.'],
    'email not verified' => ['geocode', fn () => Http::response(['code' => 'email_not_verified', 'message' => 'Your email address has not been verified.'], 403), 'REQUEST_DENIED', 'email_not_verified',
        "BMLT Geo refused the API key (HTTP 403 email_not_verified: Your email address has not been verified.). Verify the BMLT Geo account's email address with the link BMLT Geo sent."],
    'validation failed' => ['geocode', fn () => Http::response(['code' => 'validation_failed', 'message' => 'The selected region is invalid.', 'errors' => ['region' => ['The selected region is invalid.']]], 422), 'INVALID_REQUEST', 'validation_failed',
        'BMLT Geo could not answer the request (HTTP 422 validation_failed: The selected region is invalid.). Check location_lookup_bias.'],
    'no time zone there' => ['timezone', fn () => Http::response(['status' => 'error', 'code' => 'timezone_not_found', 'reason' => 'No timezone data available for this location.'], 422), 'INVALID_REQUEST', 'timezone_not_found',
        'BMLT Geo has no time zone for that location (HTTP 422 timezone_not_found: No timezone data available for this location.).'],
    'key rate limited' => ['geocode', fn () => Http::response(['code' => 'key_rate_limited', 'message' => 'Too many requests.'], 429, ['Retry-After' => '42']), 'OVER_QUERY_LIMIT', 'key_rate_limited',
        'BMLT Geo rate limit reached for this API key (HTTP 429 key_rate_limited: Too many requests.). Try again in 42 seconds.'],
    'account rate limited' => ['timezone', fn () => Http::response(['code' => 'account_rate_limited', 'message' => 'Account rate limit exceeded.'], 429, ['Retry-After' => '7']), 'OVER_QUERY_LIMIT', 'account_rate_limited',
        'BMLT Geo rate limit reached for this BMLT Geo account, across all its keys (HTTP 429 account_rate_limited: Account rate limit exceeded.). Try again in 7 seconds.'],
    'upstream quota exceeded' => ['geocode', fn () => Http::response(['status' => 'error', 'code' => 'upstream_quota_exceeded', 'reason' => 'Upstream geocoding quota exceeded. Please retry later.'], 503, ['Retry-After' => '60']), 'OVER_QUERY_LIMIT', 'upstream_quota_exceeded',
        "BMLT Geo's Google quota is used up, for every BMLT Geo user, not just this key (HTTP 503 upstream_quota_exceeded: Upstream geocoding quota exceeded. Please retry later.). Try again in 60 seconds."],
    'lookup in progress' => ['geocode', fn () => Http::response(['status' => 'error', 'code' => 'lookup_in_progress', 'reason' => 'Geocoding this request is already in progress. Please retry shortly.'], 503, ['Retry-After' => '1']), 'OVER_QUERY_LIMIT', 'lookup_in_progress',
        'BMLT Geo was already looking up the same location for another request (HTTP 503 lookup_in_progress: Geocoding this request is already in progress. Please retry shortly.). The next try is answered from its cache. Try again in 1 second.'],
    'upstream error' => ['geocode', fn () => Http::response(['status' => 'error', 'code' => 'upstream_error', 'reason' => 'Upstream geocoding service error: UNKNOWN_ERROR'], 502), 'UNKNOWN_ERROR', 'upstream_error',
        'BMLT Geo got an error from Google (HTTP 502 upstream_error: Upstream geocoding service error: UNKNOWN_ERROR). This is usually temporary.'],
    'upstream invalid response' => ['timezone', fn () => Http::response(['status' => 'error', 'code' => 'upstream_invalid_response', 'reason' => 'Upstream geocoding service returned an invalid response.'], 502), 'UNKNOWN_ERROR', 'upstream_invalid_response',
        'BMLT Geo got an unreadable answer from Google (HTTP 502 upstream_invalid_response: Upstream geocoding service returned an invalid response.). This is usually temporary.'],
    'upstream timeout' => ['geocode', fn () => Http::response(['status' => 'error', 'code' => 'upstream_timeout', 'reason' => 'Upstream geocoding service did not respond in time.'], 504), 'UNKNOWN_ERROR', 'upstream_timeout',
        'BMLT Geo got no answer from Google in time (HTTP 504 upstream_timeout: Upstream geocoding service did not respond in time.). This is usually temporary.'],
]);

test('a BMLT Geo error code Yap does not know yet falls back to the message for its HTTP status', function () {
    Http::fake(['*geo.aws.bmlt.app/*' => Http::response(['code' => 'some_future_code', 'message' => 'Something new.'], 403)]);
    useBmltGeo();

    $result = app(GeoProvider::class)->geocode('Raleigh, NC');

    expect($result->status)->toBe('REQUEST_DENIED')
        ->and($result->bmlt_geo_code)->toBe('some_future_code')
        ->and($result->error_message)->toBe("BMLT Geo refused the API key (HTTP 403 some_future_code: Something new.). A BMLT Geo admin approves new accounts by hand, and the account's email address must be verified.");
});

test('an unreachable BMLT Geo is reported, not thrown', function () {
    Http::fake(['*geo.aws.bmlt.app/*' => Http::failedConnection('cURL error 28: Operation timed out')]);
    useBmltGeo();

    $geocode = app(GeoProvider::class)->geocode('Raleigh, NC');
    $timeZone = app(GeoProvider::class)->timezone('1', '2');

    expect($geocode->status)->toBe('UNREACHABLE')
        ->and($geocode->error_message)->toContain('Could not reach BMLT Geo at https://geo.aws.bmlt.app')
        ->and($timeZone->status)->toBe('UNREACHABLE')
        ->and($timeZone->errorMessage)->toContain('Could not reach BMLT Geo');
});

test('a time zone lookup BMLT Geo cannot answer is reported', function () {
    Http::fake(['*geo.aws.bmlt.app/api/timezone*' => Http::response(['status' => 'error', 'reason' => 'No timezone data available for this location.'], 422)]);
    useBmltGeo();

    $timeZone = app(TimeZoneService::class)->getTimeZoneForCoordinates('0', '-150');

    expect($timeZone->status)->toBe('INVALID_REQUEST')
        ->and($timeZone->errorMessage)->toContain('No timezone data available for this location.')
        ->and($timeZone)->not->toHaveProperty('timeZoneId');
});

test('no BMLT Geo key means no request', function () {
    Http::fake();
    useBmltGeo(['bmlt_geo_api_key' => '']);

    $result = app(GeoProvider::class)->geocode('Raleigh, NC');

    expect($result->status)->toBe('REQUEST_DENIED')
        ->and($result->error_message)->toContain('No BMLT Geo API key is set');
    Http::assertNothingSent();
});

test('failed lookups are logged with the provider name and without the address or key', function () {
    Http::fake(['*geo.aws.bmlt.app/*' => Http::response(['message' => 'Your account has not been approved yet.'], 403)]);
    useBmltGeo();
    Log::spy();

    app(GeocodingService::class)->getCoordinatesForAddress('123 Secret Street');
    app(TimeZoneService::class)->getTimeZoneForCoordinates('1', '2');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, 'BMLT Geo geocoding failed: REQUEST_DENIED')
        && !str_contains($message, 'Secret')
        && !str_contains($message, FAKE_GEO_KEY))->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, 'BMLT Geo time zone lookup failed: REQUEST_DENIED'))->once();
});

// --- caching -----------------------------------------------------------------

test('BMLT Geo answers are cached for each key, and failures are not cached', function () {
    Http::fakeSequence('*geo.aws.bmlt.app/api/geocode*')
        ->push(['message' => 'Your account has not been approved yet.'], 403)
        ->push(json_decode(FakeHttp::fixture('google/geocode-raleigh-nc.json'), true))
        ->push(json_decode(FakeHttp::fixture('google/geocode-buffalo-ny.json'), true));
    useBmltGeo();

    // The 403 is not cached, so approving the account takes effect at once.
    expect(app(GeoProvider::class)->geocode('Raleigh, NC')->status)->toBe('REQUEST_DENIED');
    expect(app(GeoProvider::class)->geocode('Raleigh, NC')->results[0]->formatted_address)->toBe('Raleigh, NC, USA');
    // The answer is cached...
    expect(app(GeoProvider::class)->geocode('Raleigh, NC')->results[0]->formatted_address)->toBe('Raleigh, NC, USA');
    expect(sentToBmltGeo())->toBe(2);

    // ...but only for the key that fetched it.
    useBmltGeo(['bmlt_geo_api_key' => 'geo_ANOTHERKEY']);
    expect(app(GeoProvider::class)->geocode('Raleigh, NC')->results[0]->formatted_address)->toBe('Buffalo, NY, USA');
    expect(sentToBmltGeo())->toBe(3);
});

test('switching provider never serves the other provider\'s cached answer', function () {
    FakeHttp::install();
    app()->instance(SettingsService::class, new SettingsService());
    app(GeocodingService::class)->getCoordinatesForAddress('Raleigh, NC');

    useBmltGeo();
    app(GeocodingService::class)->getCoordinatesForAddress('Raleigh, NC');

    expect(sentToGoogle())->toBeTrue()
        ->and(sentToBmltGeo())->toBe(1);
});

// --- location_lookup_bias ----------------------------------------------------

test('location_lookup_bias becomes a BMLT Geo region only for a two-letter country', function (string $bias, ?string $region) {
    expect(BmltGeoProvider::regionFromLocationLookupBias($bias))->toBe($region);
})->with([
    ['country:us', 'us'],
    ['country:CA', 'ca'],
    // ISO 3166-1 says GB; the UK's ccTLD, which region takes, is uk.
    ['country:GB', 'uk'],
    [' country : gb ', 'uk'],
    ['country:uk', 'uk'],
    ['administrative_area:NY|country:au', 'au'],
    ['country:France', null],
    ['administrative_area:NY', null],
    ['', null],
]);

test('BMLT Geo leaves out the region when location_lookup_bias has no country code', function () {
    FakeHttp::install();
    useBmltGeo(['location_lookup_bias' => 'country:France']);

    app(GeocodingService::class)->getCoordinatesForAddress('Raleigh, NC');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/geocode')
        && !str_contains($request->url(), 'region='));
});
