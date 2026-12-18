<?php

namespace App\Constants;

/**
 * The services Yap can use for address geocoding and time zone lookups, chosen
 * with the install-level `geocoding_provider` setting.
 */
class GeocodingProvider
{
    /** Google Maps Geocoding and Time Zone APIs, called with `google_maps_api_key`. The default. */
    const GOOGLE = "google";

    /** BMLT Geo (https://geo.aws.bmlt.app), called with `bmlt_geo_api_key`. */
    const BMLT_GEO = "bmlt_geo";

    const DEFAULT = self::GOOGLE;

    /**
     * The setting that holds each provider's API key.
     */
    const API_KEY_SETTINGS = [
        self::GOOGLE => "google_maps_api_key",
        self::BMLT_GEO => "bmlt_geo_api_key",
    ];

    const LABELS = [
        self::GOOGLE => "Google Maps",
        self::BMLT_GEO => "BMLT Geo",
    ];

    public static function isKnown(string $provider): bool
    {
        return array_key_exists($provider, self::LABELS);
    }

    public static function label(string $provider): string
    {
        return self::LABELS[$provider] ?? $provider;
    }
}
