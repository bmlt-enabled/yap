<?php

namespace App\Services\Geo;

use App\Constants\GeocodingProvider;
use App\Services\HttpService;
use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * BMLT Geo (https://github.com/bmlt-enabled/geo-api), BMLT's hosted wrapper
 * around Google's Geocoding and Time Zone APIs, called directly with
 * `bmlt_geo_api_key`.
 *
 * Its answers are Google's own response bodies, so they parse like the Google
 * provider's. Errors come back as HTTP statuses instead (401 bad key, 403
 * account not approved, 422 bad request, 429 rate limited, 5xx upstream), with
 * a machine-readable `code` in the body since bmlt-enabled/geo-api#1. This
 * class turns each into a Google-style `status`, chosen by HTTP status, and a
 * message, chosen by code, that says what to do about it.
 *
 * The key goes in an `Authorization: Bearer` header, never the query string,
 * and never appears in a message. GeocodingService and TimeZoneService log the
 * failures. Because it isn't in the URL, HttpService's URL-keyed
 * cache can't be used: answers are cached here instead, under a key built from
 * the endpoint, the query and a hash of the API key. Only successful answers
 * are cached, so a fixed key or an approved account takes effect at once.
 */
class BmltGeoProvider implements GeoProvider
{
    /** Sent as `application`, which geo-api requires and records for its usage stats. */
    public const APPLICATION = 'yap';

    /** ISO 3166-1 codes whose ccTLD differs (see regionFromLocationLookupBias()). */
    private const ISO_TO_CCTLD = ['gb' => 'uk'];

    private const CACHE_TTL = 3600;
    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private HttpService $http,
        private SettingsService $settings,
    ) {
    }

    public function name(): string
    {
        return GeocodingProvider::label(GeocodingProvider::BMLT_GEO);
    }

    public function geocode(string $address): object
    {
        $query = [
            'application' => self::APPLICATION,
            'search' => $address,
            'referrer' => $this->referrer(),
        ];

        $region = self::regionFromLocationLookupBias((string) $this->settings->get('location_lookup_bias'));
        if ($region !== null) {
            $query['region'] = $region;
        }

        return $this->request('/api/geocode', $query, 'error_message');
    }

    /**
     * The same request as a caller's lookup, region bias included, so a
     * `location_lookup_bias` that geo-api rejects shows up on System Health.
     */
    public function ping(string $address): object
    {
        return $this->geocode($address);
    }

    public function timezone(string $latitude, string $longitude): object
    {
        return $this->request('/api/timezone', ['location' => sprintf('%s,%s', $latitude, $longitude)], 'errorMessage');
    }

    /**
     * Turn `location_lookup_bias`, a Google `components` filter such as
     * `country:us|administrative_area:NY`, into the region bias geo-api takes.
     *
     * geo-api has no component filters. It takes a `region` (a country code
     * top-level domain such as `us` or `fr`) and viewport bounds. So only a
     * two-letter `country:` component carries over; a country given by name
     * (`country:France`) and every other component are ignored. A region is a
     * preference, not a filter: Google can still return a match outside it
     * when nothing inside fits.
     *
     * `country:` takes an ISO 3166-1 code and `region` a ccTLD. They are the
     * same two letters for every country but the United Kingdom, whose ISO
     * code is `gb` and whose ccTLD is `uk`, as Google's region-biasing docs
     * point out: https://developers.google.com/maps/documentation/geocoding/requests-geocoding
     */
    public static function regionFromLocationLookupBias(string $bias): ?string
    {
        foreach (explode('|', $bias) as $component) {
            $parts = explode(':', $component, 2);
            if (count($parts) === 2
                && strtolower(trim($parts[0])) === 'country'
                && preg_match('/^[A-Za-z]{2}$/', trim($parts[1]))) {
                $code = strtolower(trim($parts[1]));

                return self::ISO_TO_CCTLD[$code] ?? $code;
            }
        }

        return null;
    }

    /**
     * The `referrer` geo-api requires: this install's base URL. geo-api uses it
     * for its usage stats and, when no region is sent, infers a region bias
     * from the domain's country code.
     */
    private function referrer(): string
    {
        return rtrim(url('/'), '/');
    }

    private function baseUrl(): string
    {
        return rtrim((string) $this->settings->get('bmlt_geo_url'), '/');
    }

    /**
     * @param string $messageField `error_message` for geocoding, `errorMessage` for time zones, as Google names them.
     */
    private function request(string $path, array $query, string $messageField): object
    {
        $apiKey = trim((string) $this->settings->get('bmlt_geo_api_key'));
        if ($apiKey === '') {
            return $this->failure(
                $path,
                'REQUEST_DENIED',
                'No BMLT Geo API key is set. Set bmlt_geo_api_key in config.php or the BMLT_GEO_API_KEY environment variable.',
                $messageField
            );
        }

        $url = $this->baseUrl() . $path;
        $cacheKey = 'bmlt_geo_' . hash('sha256', json_encode([$url, $query, hash('sha256', $apiKey)]));

        $cached = cache()->get($cacheKey);
        if (is_string($cached) && is_object($decoded = json_decode($cached))) {
            return $decoded;
        }

        try {
            $response = $this->http->getResponse(
                $url,
                $query,
                ['Authorization' => 'Bearer ' . $apiKey, 'Accept' => 'application/json'],
                self::TIMEOUT_SECONDS
            );
        } catch (ConnectionException $e) {
            return $this->failure(
                $path,
                'UNREACHABLE',
                sprintf('Could not reach BMLT Geo at %s. Check the server\'s network access and the bmlt_geo_url setting.', $this->baseUrl()),
                $messageField
            );
        }

        if ($response->successful()) {
            return $this->success($path, $response, $cacheKey, $messageField);
        }

        return $this->errorFailure($path, $response, $messageField);
    }

    /**
     * What to tell an operator for each `code` geo-api puts in its error
     * bodies (bmlt-enabled/geo-api#1). `%s` is filled with the HTTP status,
     * the code and geo-api's own text. geo-api promises not to rename or
     * repurpose these codes; its text may change.
     */
    private const ERROR_ADVICE = [
        'api_key_missing' => 'BMLT Geo rejected the API key (%s). Check bmlt_geo_api_key.',
        'api_key_invalid' => 'BMLT Geo rejected the API key (%s). Check bmlt_geo_api_key, or create a new key in BMLT Geo if it was revoked.',
        'account_not_approved' => 'BMLT Geo refused the API key (%s). The BMLT Geo account has not been approved yet; a BMLT Geo admin approves new accounts by hand.',
        'email_not_verified' => 'BMLT Geo refused the API key (%s). Verify the BMLT Geo account\'s email address with the link BMLT Geo sent.',
        'validation_failed' => 'BMLT Geo could not answer the request (%s). Check location_lookup_bias.',
        'address_not_found' => 'BMLT Geo could not find that address (%s).',
        'timezone_not_found' => 'BMLT Geo has no time zone for that location (%s).',
        'key_rate_limited' => 'BMLT Geo rate limit reached for this API key (%s).',
        'account_rate_limited' => 'BMLT Geo rate limit reached for this BMLT Geo account, across all its keys (%s).',
        'upstream_quota_exceeded' => 'BMLT Geo\'s Google quota is used up, for every BMLT Geo user, not just this key (%s).',
        'lookup_in_progress' => 'BMLT Geo was already looking up the same location for another request (%s). The next try is answered from its cache.',
        'upstream_error' => 'BMLT Geo got an error from Google (%s). This is usually temporary.',
        'upstream_invalid_response' => 'BMLT Geo got an unreadable answer from Google (%s). This is usually temporary.',
        'upstream_timeout' => 'BMLT Geo got no answer from Google in time (%s). This is usually temporary.',
    ];

    /**
     * The same, by HTTP status, for a BMLT Geo server that sends no `code`
     * (one older than geo-api#1, such as a self-hosted bmlt_geo_url) or a
     * code this list doesn't know yet.
     */
    private const STATUS_ADVICE = [
        401 => 'BMLT Geo rejected the API key (%s). Check bmlt_geo_api_key.',
        403 => 'BMLT Geo refused the API key (%s). A BMLT Geo admin approves new accounts by hand, and the account\'s email address must be verified.',
        422 => 'BMLT Geo could not answer the request (%s).',
        429 => 'BMLT Geo rate limit reached for this API key (%s).',
        503 => 'BMLT Geo is temporarily unavailable (%s).',
    ];

    /**
     * Turn a geo-api error response into a Google-style failure. The status
     * comes from the HTTP status, which geo-api#1 left unchanged: 401/403 are
     * a key problem, 422 a request it can't answer, 429/503 a limit that
     * clears on its own (a System Health warning), anything else an error.
     */
    private function errorFailure(string $path, Response $response, string $messageField): object
    {
        $httpStatus = $response->status();
        $code = $this->errorCode($response);
        $reason = $this->reason($response);

        $status = match (true) {
            in_array($httpStatus, [401, 403], true) => 'REQUEST_DENIED',
            $httpStatus === 422 => 'INVALID_REQUEST',
            in_array($httpStatus, [429, 503], true) => 'OVER_QUERY_LIMIT',
            default => 'UNKNOWN_ERROR',
        };

        $detail = sprintf('HTTP %d%s%s', $httpStatus, $code !== null ? ' ' . $code : '', $reason !== null ? ': ' . $reason : '');
        $advice = self::ERROR_ADVICE[$code] ?? self::STATUS_ADVICE[$httpStatus] ?? 'BMLT Geo returned an error (%s).';
        $message = sprintf($advice, $detail);

        if ($status === 'OVER_QUERY_LIMIT') {
            $retryAfter = $response->header('Retry-After');
            $message .= is_numeric($retryAfter)
                ? sprintf(' Try again in %d second%s.', (int) $retryAfter, (int) $retryAfter === 1 ? '' : 's')
                : ' Try again later.';
        }

        return $this->failure($path, $status, $message, $messageField, $code);
    }

    private function success(string $path, Response $response, string $cacheKey, string $messageField): object
    {
        $decoded = json_decode($response->body());

        if (!is_object($decoded)) {
            return $this->failure($path, GeoProvider::STATUS_UNREADABLE, 'BMLT Geo returned a response that is not JSON.', $messageField);
        }

        if ($path === '/api/timezone') {
            // geo-api's time zone answer has Google's fields except `status`.
            if (empty($decoded->timeZoneId)) {
                return $this->failure($path, 'UNKNOWN_ERROR', 'BMLT Geo returned no timeZoneId.', $messageField);
            }
            $decoded->status = 'OK';
        } elseif (!isset($decoded->status) || !in_array($decoded->status, ['OK', 'ZERO_RESULTS'], true)) {
            return $this->failure(
                $path,
                'UNKNOWN_ERROR',
                sprintf('BMLT Geo returned an unexpected geocoding status: %s.', $decoded->status ?? 'none'),
                $messageField
            );
        } elseif (!isset($decoded->results) || !is_array($decoded->results)) {
            $decoded->results = [];
        }

        cache()->put($cacheKey, json_encode($decoded), self::CACHE_TTL);

        return $decoded;
    }

    /**
     * The machine-readable `code` geo-api sends with every error, or null from
     * a server older than bmlt-enabled/geo-api#1.
     */
    private function errorCode(Response $response): ?string
    {
        $body = $response->json();
        $code = is_array($body) ? ($body['code'] ?? null) : null;

        return is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/', $code) ? $code : null;
    }

    /**
     * geo-api explains its errors in `reason` (validation, upstream) or
     * `message` (auth, rate limit).
     */
    private function reason(Response $response): ?string
    {
        $body = $response->json();
        if (!is_array($body)) {
            return null;
        }

        foreach (['reason', 'message'] as $field) {
            if (isset($body[$field]) && is_string($body[$field]) && $body[$field] !== '') {
                return $body[$field];
            }
        }

        return null;
    }

    /**
     * @param ?string $code geo-api's error code, kept as `bmlt_geo_code` so callers can tell the cases apart.
     */
    private function failure(string $path, string $status, string $message, string $messageField, ?string $code = null): object
    {
        $failure = ['status' => $status, $messageField => $message];
        if ($code !== null) {
            $failure['bmlt_geo_code'] = $code;
        }
        if ($path !== '/api/timezone') {
            $failure['results'] = [];
        }

        return (object) $failure;
    }
}
