<?php

namespace App\Services\Geo;

/**
 * A geocoding and time zone service. The one in use is picked by the
 * `geocoding_provider` setting (see AppServiceProvider).
 *
 * Every provider answers in Google's response shapes, because that is what the
 * rest of Yap already parses and both supported services return them:
 *
 * - geocode()/ping() return a Geocoding API object: `status` (OK,
 *   ZERO_RESULTS, REQUEST_DENIED, ...), `results` and, on failure,
 *   `error_message`.
 * - timezone() returns a Time Zone API object: `status`, `timeZoneId` and, on
 *   failure, `errorMessage`.
 */
interface GeoProvider
{
    /**
     * The `status` of an answer whose body could not be read as JSON (an HTML
     * error page from a proxy or firewall, an empty 502). Not a Google status:
     * Google always answers in JSON, so this means the request never reached
     * it, and System Health fails on it.
     */
    public const STATUS_UNREADABLE = 'UNREADABLE_RESPONSE';

    /**
     * The provider's name as operators know it, for logs and System Health.
     */
    public function name(): string;

    /**
     * Geocode an address a caller gave, applying `location_lookup_bias`.
     */
    public function geocode(string $address): object;

    /**
     * Geocode a fixed address to check that the provider is reachable and the
     * key is accepted.
     */
    public function ping(string $address): object;

    /**
     * Look up the time zone at the given coordinates.
     */
    public function timezone(string $latitude, string $longitude): object;
}
