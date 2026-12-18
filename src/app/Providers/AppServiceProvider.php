<?php

namespace App\Providers;

use App\Auth\CustomUserProvider;
use App\Constants\GeocodingProvider;
use App\Listeners\RecordWebhookFailure;
use App\Services\AuthenticationService;
use App\Services\FakeTwilio\FakeTwilioMode;
use App\Services\FakeTwilio\FakeTwilioStore;
use App\Services\Geo\BmltGeoProvider;
use App\Services\Geo\GeoProvider;
use App\Services\Geo\GoogleMapsGeoProvider;
use App\Services\SettingsService;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // The geocoding_provider setting picks the service behind every
        // location and time zone lookup. Bound, not a singleton, so it follows
        // the SettingsService in the container (tests swap that per case).
        // An unknown value falls back to Google; System Health reports it.
        $this->app->bind(GeoProvider::class, function ($app) {
            return $app->make(SettingsService::class)->geocodingProvider() === GeocodingProvider::BMLT_GEO
                ? $app->make(BmltGeoProvider::class)
                : $app->make(GoogleMapsGeoProvider::class);
        });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Auth::provider('custom', function ($app, array $config) {
            return new CustomUserProvider($app->make(AuthenticationService::class));
        });

        // Surface Twilio webhook 5xx on System Health (bmlt-enabled/yap#1686).
        Event::listen(RequestHandled::class, RecordWebhookFailure::class);

        // Development/CI only: keep simulated calls from emailing, downloading
        // recordings or fetching the daily readings for real.
        if (FakeTwilioStore::enabled()) {
            FakeTwilioMode::install($this->app);
        }
    }
}
