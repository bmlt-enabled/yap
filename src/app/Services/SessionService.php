<?php

namespace App\Services;

use Illuminate\Support\Facades\App;
use stdClass;

class SessionService extends Service
{
    protected ConfigService $config;
    protected RootServerService $rootServer;

    /** Session key: the service body the call's Twilio token came from, maybe a parent. */
    public const TOKEN_SERVICE_BODY = 'twilio_token_service_body_id';

    private ?int $tokenServiceBodyId = null;

    public function __construct(ConfigService $config, RootServerService $rootServer)
    {
        parent::__construct(App::make(SettingsService::class));
        $this->config = $config;
        $this->rootServer = $rootServer;
    }

    public function setConfigForService($service_body_id): void
    {
        if (intval($service_body_id) > 0) {
            $service_body_config = $this->getServiceBodyConfig($service_body_id);

            if (isset($service_body_config)) {
                foreach ($service_body_config as $item => $value) {
                    // Skip Twilio credentials mid-call so a service-body override cannot swap the
                    // auth token after the first webhook. ValidateTwilioSignature reads
                    // twilio_auth_token on every request: per-service-body subaccount tokens apply
                    // only when override_service_body_id is present on the *first* webhook (before
                    // call_state is set). Later hops keep the token established at call start.
                    if (($item == "twilio_account_sid" || $item == "twilio_auth_token") && session()->has('call_state')) {
                        continue;
                    }
                    session()->put("override_" . $item, $value);
                    if ($item == "twilio_auth_token") {
                        session()->put(self::TOKEN_SERVICE_BODY, $this->tokenServiceBodyId);
                    }
                }
            }
        }
    }

    private function getServiceBodyConfig($service_body_id): ?stdClass
    {
        $lookup_id = $service_body_id;
        $config = new StdClass();

        while (true) {
            $config_from_db = $this->config->getConfig($lookup_id);
            if (isset($config_from_db)) {
                $config_obj = json_decode($config_from_db->data);
                foreach ($this->settings->allowlist() as $setting => $value) {
                    if (isset($config_obj[0]->$setting) && !isset($config->$setting)) {
                        if (gettype($value['default']) === "array") {
                            $config->$setting = (array) json_decode(str_replace("'", "\"", $config_obj[0]->$setting));
                        } else {
                            $config->$setting = $config_obj[0]->$setting;
                        }
                        if ($setting == "twilio_auth_token") {
                            $this->tokenServiceBodyId = intval($lookup_id);
                        }
                    }
                }
            }

            $found_service_body = $this->rootServer->getServiceBody($lookup_id);
            if (!isset($found_service_body)) {
                return null;
            }
            $lookup_id = $found_service_body->parent_id;
            if ($lookup_id == 0) {
                return $config;
            }
        }
    }
}
