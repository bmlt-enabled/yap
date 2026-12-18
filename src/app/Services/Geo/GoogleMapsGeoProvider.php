<?php

namespace App\Services\Geo;

use App\Constants\GeocodingProvider;
use App\Services\HttpService;
use App\Services\SettingsService;

/**
 * Google Maps Geocoding and Time Zone APIs, called with `google_maps_api_key`.
 *
 * The requests, and so HttpService's URL-keyed cache entries, are exactly what
 * Yap sent before providers were selectable, so an existing install sees no
 * change. The key is part of the URL, which keeps one key's cached answers
 * from being served for another.
 */
class GoogleMapsGeoProvider implements GeoProvider
{
    private const CACHE_TTL = 3600;

    public function __construct(
        private HttpService $http,
        private SettingsService $settings,
    ) {
    }

    public function name(): string
    {
        return GeocodingProvider::label(GeocodingProvider::GOOGLE);
    }

    public function geocode(string $address): object
    {
        return $this->decode($this->http->get($this->settings->geocodingApiUri()
            . "&address="
            . urlencode($address)
            . "&components=" . urlencode($this->settings->get('location_lookup_bias')), self::CACHE_TTL));
    }

    public function ping(string $address): object
    {
        return $this->decode($this->http->get($this->settings->geocodingApiUri()
            . "&address="
            . urlencode($address), self::CACHE_TTL));
    }

    public function timezone(string $latitude, string $longitude): object
    {
        return $this->decode($this->http->get(sprintf(
            "%s&location=%s,%s&timestamp=%d",
            $this->settings->timezoneApiUri(),
            $latitude,
            $longitude,
            time() - (time() % 1800)
        ), self::CACHE_TTL));
    }

    private function decode(string $body): object
    {
        $decoded = json_decode($body);

        return is_object($decoded)
            ? $decoded
            : (object) [
                'status' => GeoProvider::STATUS_UNREADABLE,
                'results' => [],
                'error_message' => 'Google Maps returned a response that is not JSON.',
                'errorMessage' => 'Google Maps returned a response that is not JSON.',
            ];
    }
}
