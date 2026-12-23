<?php

namespace App\Http\Middleware;

use App\Repositories\ReportsRepository;
use App\Services\SessionService;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class CallSession
{
    private SessionService $session;
    private ReportsRepository $reportsRepository;

    public function __construct(SessionService $session, ReportsRepository $reportsRepository)
    {
        $this->session = $session;
        $this->reportsRepository = $reportsRepository;
    }

    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure(Request): (Response|RedirectResponse) $next
     * @return Response|RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        // Establish the pin for the callsid in the database if not set yet.
        if ($request->has("CallSid")) {
            $this->reportsRepository->insertSession($request->get("CallSid"));
        }

        // Set the configuration for service bodies overrides
        if (!$request->session()->has('override_service_body_id') && !$request->session()->has('override_service_body_config_id')) {
            $service_body_id = 0;
            if ($request->has("service_body_id") || $request->has("override_service_body_id")) {
                $service_body_id = $request->has("service_body_id")
                    ? $request->get("service_body_id")
                    : $request->get("override_service_body_id");
            } elseif ($request->has("override_service_body_config_id")) {
                $service_body_id = $request->get("override_service_body_config_id");
            }

            $this->session->setConfigForService($service_body_id);
        }

        // Set the call state
        if (!$request->session()->has('call_state')) {
            $request->session()->put('call_state', 'STARTED');
        }

        // Set the initial webhook for the session
        if (!$request->session()->has('initial_webhook')) {
            $webhook_array = explode("/", $request->getRequestUri());
            $initial_webhook = str_replace("&", "&amp;", end($webhook_array));
            $request->session()->put('initial_webhook', $initial_webhook);
        }

        // SHAKEN/STIR CallToken for authenticated call forwarding on volunteer outdial
        if ($request->has('CallToken') && !$request->session()->has('call_token')) {
            $request->session()->put('call_token', $request->get('CallToken'));
        }

        // Override specific values for the session
        foreach ($request->all() as $key => $value) {
            if ($this->isRequestOverride((string) $key)) {
                $request->session()->put($key, $value);
            }
        }

        return $next($request);
    }

    /**
     * Whether a request parameter is a setting override the session may keep.
     * The session reads a dot in a key as nesting, so the part before the first
     * dot is the value it would change. This runs before the request's signature
     * is checked.
     */
    private function isRequestOverride(string $key): bool
    {
        $name = explode('.', $key, 2)[0];
        if (!str_starts_with($name, 'override_')) {
            return false;
        }

        if (in_array(substr($name, strlen('override_')), SettingsService::NOT_FROM_REQUEST, true)) {
            Log::warning("Ignored $name in a request: it can only be set in config.php or on a service body");
            return false;
        }

        return true;
    }
}
