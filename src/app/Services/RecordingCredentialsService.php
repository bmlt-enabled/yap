<?php

namespace App\Services;

use App\Models\ConfigData;

/**
 * Which Twilio credentials may open a voicemail recording (#1744).
 *
 * A voicemail's recording URL comes from a webhook, and an admin controls the
 * webhooks their own service body signs. So neither the account in the URL nor
 * an account SID saved on a service body proves whose recording it is; only the
 * auth token does. Each link therefore names its source: the service body whose
 * token vouches for the recording. Only that token, never another service
 * body's, is used to fetch it.
 */
class RecordingCredentialsService extends Service
{
    private RootServerService $rootServer;

    /** @var array<int, array{sid: string, token: string}>|null */
    private ?array $configured = null;

    public function __construct(SettingsService $settings, RootServerService $rootServer)
    {
        parent::__construct($settings);
        $this->rootServer = $rootServer;
    }

    /**
     * The source of a recording Twilio is reporting in the current webhook: the
     * service body whose token validated it. That isn't always the one the
     * voicemail is for, because a call can be routed on to another service body.
     */
    public function sourceOfCurrentCall(): int
    {
        $tokenInUse = (string) $this->settings->get('twilio_auth_token');
        if ($tokenInUse !== '' && $tokenInUse !== $this->defaultCredentials()[1]) {
            foreach ($this->configured() as $serviceBodyId => $credentials) {
                if (hash_equals($credentials['token'], $tokenInUse)) {
                    return $serviceBodyId;
                }
            }
        }

        return intval($this->settings->get('service_body_id'));
    }

    /**
     * The service body that supplies this one's token: itself or the nearest
     * parent that has one, as in SessionService. Itself when none has.
     */
    public function sourceFor(int $serviceBodyId): int
    {
        $configured = $this->configured();
        if (array_filter(array_column($configured, 'token')) === []) {
            return $serviceBodyId;
        }

        $visited = [];
        $id = $serviceBodyId;
        while ($id > 0 && !isset($visited[$id])) {
            if (($configured[$id]['token'] ?? '') !== '') {
                return $id;
            }
            $visited[$id] = true;
            $id = intval($this->rootServer->getServiceBody($id)?->parent_id);
        }

        return $serviceBodyId;
    }

    /**
     * The credentials to try for an account's recording, best match first.
     *
     * @param int|null $source null for a link sent before links named their
     *     source. Yap can't make those any more, so they may use the token of
     *     any service body that has the account.
     * @return list<array{string, string}>
     */
    public function candidates(string $accountSid, ?int $source): array
    {
        $default = $this->defaultCredentials();
        $configured = $this->configured();
        $owners = array_filter($configured, fn (array $credentials) => $credentials['sid'] === $accountSid);

        $tokens = $source === null
            ? array_column($owners, 'token')
            : [$configured[$source]['token'] ?? ''];
        $candidates = array_map(
            fn (string $token) => [$accountSid, $token],
            array_values(array_filter($tokens, fn (string $token) => $token !== ''))
        );

        if ($default[0] === $accountSid) {
            array_unshift($candidates, $default);
        } elseif ($source === null || $owners === []) {
            // A parent account's credentials also open its subaccounts'
            // recordings, so not when the account is a service body's own.
            $candidates[] = $default;
        }

        return array_values(array_unique($candidates, SORT_REGULAR));
    }

    /**
     * The config.php credentials, without session overrides: anyone can load a
     * service body's overrides into their own session by naming it in a request.
     *
     * @return array{string, string}
     */
    private function defaultCredentials(): array
    {
        return [
            (string) $this->settings->getConfigured('twilio_account_sid'),
            (string) $this->settings->getConfigured('twilio_auth_token'),
        ];
    }

    /** @return array<int, array{sid: string, token: string}> */
    private function configured(): array
    {
        if ($this->configured === null) {
            $this->configured = [];
            foreach (ConfigData::getAllServiceBodyConfiguration() as $row) {
                $config = json_decode($row->data)[0] ?? null;
                $sid = $config->twilio_account_sid ?? '';
                $token = $config->twilio_auth_token ?? '';
                // The first row wins, as in ConfigService::getConfig().
                $this->configured[intval($row->service_body_id)] ??= [
                    'sid' => is_string($sid) ? $sid : '',
                    'token' => is_string($token) ? $token : '',
                ];
            }
        }

        return $this->configured;
    }
}
