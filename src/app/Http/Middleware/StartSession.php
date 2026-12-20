<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession as Middleware;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Laravel's StartSession, plus what a phone call needs from a session (#1728).
 *
 * All the webhooks of one call share one session. Twilio sends many of them at
 * the same time, and on status callbacks the only link to the call is the `ysk`
 * parameter yap puts in the URL. So on Twilio webhook routes:
 *
 * - `ysk` is the session: it is loaded from there and saved back there, as
 *   session_id($ysk) did in 4.x. Without this, a callback works on a copy that
 *   is saved under another id, and the call never sees what it wrote.
 * - The session is locked from before it is loaded until after it is saved, as
 *   session_start() did in 4.x. Without this, overlapping callbacks save over
 *   each other. Nothing may load it earlier: loading merges into what is already
 *   there, so a key removed while a webhook waited would come back.
 *
 * Laravel's own ->block() on the routes can't do this: this middleware runs in
 * the global stack, before a route is assigned to the request, because
 * CallSession and SettingsService need the session there. Run it only there. A
 * second run inside a route group would save outside the lock.
 */
class StartSession extends Middleware
{
    private const TWILIO_MIDDLEWARE = 'twilio.signature';

    public function __construct(
        SessionManager $manager,
        private CacheFactory $cache,
        private Router $router,
    ) {
        parent::__construct($manager, fn () => $cache);
    }

    public function handle($request, Closure $next)
    {
        if (!$this->sessionConfigured()) {
            return $next($request);
        }

        if (!$this->isTwilioWebhook($request)) {
            // Elsewhere a ysk only lends its values: they are copied into the
            // request's own session.
            if ($request->has('ysk')) {
                $session = $this->manager->driver();
                $session->setId($request->input('ysk'));
                $session->start();
            }

            return parent::handle($request, $next);
        }

        $session = $this->getSession($request);
        $ysk = $request->input('ysk');
        $isCallSession = is_string($ysk) && $session->isValidId($ysk);
        if ($isCallSession) {
            $session->setId($ysk);
        }

        $lock = $this->lock($session);
        try {
            $response = $this->handleStatefulRequest($request, $session, $next);
        } finally {
            $lock?->release();
        }

        // Twilio already has the session id in the URL. Don't also hand it out
        // as a cookie, or a link with a chosen ysk would put a browser (an
        // admin's, say) on a session someone else knows.
        if ($isCallSession) {
            $config = $this->manager->getSessionConfig();
            $response->headers->removeCookie($session->getName(), $config['path'], $config['domain']);
        }

        return $response;
    }

    /**
     * Wait for the session's lock. If it can't be had, carry on without it: the
     * caller is on the line, and losing a session write is better than Twilio
     * playing them "an application error has occurred".
     */
    private function lock(Session $session): ?Lock
    {
        try {
            $lock = $this->cache->store($this->manager->blockDriver())
                ->lock('session:' . $session->getId(), $this->manager->defaultRouteBlockLockSeconds())
                ->betweenBlockedAttemptsSleepFor(50);
            $lock->block($this->manager->defaultRouteBlockWaitSeconds());

            return $lock;
        } catch (LockTimeoutException) {
            Log::warning('Call session not locked: timed out waiting for another webhook of the same call');
        } catch (Throwable $e) {
            Log::error('Call session not locked: ' . $e->getMessage());
        }

        return null;
    }

    private function isTwilioWebhook(Request $request): bool
    {
        try {
            $route = $this->router->getRoutes()->match($request);
        } catch (HttpExceptionInterface) {
            return false; // 404 or 405: the router reports it later.
        }

        // Not gatherMiddleware(): that builds the controller, whose services
        // read the session when constructed.
        return in_array(self::TWILIO_MIDDLEWARE, (array) $route->middleware(), true);
    }
}
