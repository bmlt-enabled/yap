<?php

namespace App\Services;

use App\Services\Geo\GeoProvider;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;

class TimeZoneService extends Service
{
    protected GeoProvider $provider;

    public function __construct(GeoProvider $provider)
    {
        parent::__construct(App::make(SettingsService::class));
        $this->provider = $provider;
    }

    public function getTimeZoneForCoordinates($latitude, $longitude)
    {
        // Cast so the setting also works as an array, e.g. an
        // override_timezone_default[timeZoneId]=America/New_York query param.
        if ($this->settings->has("timezone_default")) {
            return (object) $this->settings->get("timezone_default");
        }

        $timeZone = $this->provider->timezone((string) $latitude, (string) $longitude);

        if (($timeZone->status ?? null) !== "OK") {
            Log::warning(sprintf(
                "%s time zone lookup failed: %s: %s",
                $this->provider->name(),
                $timeZone->status ?? "no status",
                $timeZone->errorMessage ?? ""
            ));
        }

        return $timeZone;
    }
}
