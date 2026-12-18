<?php

namespace App\Services;

use App\Services\Geo\GeoProvider;
use App\Structures\Coordinates;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;

class GeocodingService extends Service
{
    protected GeoProvider $provider;

    public function __construct(GeoProvider $provider)
    {
        parent::__construct(App::make(SettingsService::class));
        $this->provider = $provider;
    }

    public function ping($address)
    {
        return $this->provider->ping($address);
    }

    public function getCoordinatesForAddress($address): Coordinates
    {
        $coordinates = new Coordinates();

        if (strlen($address) > 0) {
            foreach ($this->settings->get("custom_geocoding") as $item) {
                $arr_item = (array) $item;
                if ($arr_item["location"] == $address) {
                    $coordinates->location = $arr_item["location"];
                    $coordinates->latitude = $arr_item["latitude"];
                    $coordinates->longitude = $arr_item["longitude"];

                    return $coordinates;
                }
            }

            $map_details = $this->provider->geocode($address);
            $status = $map_details->status ?? null;

            // The caller's address stays out of the log: it is caller input.
            if ($status === "ZERO_RESULTS") {
                Log::info(sprintf("%s found no results for a location lookup.", $this->provider->name()));
            } elseif ($status !== "OK") {
                Log::warning(sprintf(
                    "%s geocoding failed: %s: %s",
                    $this->provider->name(),
                    $status ?? "no status",
                    $map_details->error_message ?? ""
                ));
            }

            if (!empty($map_details->results)) {
                $coordinates->location = $map_details->results[0]->formatted_address;
                $geometry = $map_details->results[0]->geometry->location;
                $coordinates->latitude = $geometry->lat;
                $coordinates->longitude = $geometry->lng;
            }
        }

        return $coordinates;
    }
}
