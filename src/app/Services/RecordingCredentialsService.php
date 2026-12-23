<?php

namespace App\Services;

use App\Models\ConfigData;

/**
 * Which Twilio credentials may play or delete a voicemail recording (#1744).
 *
 * A voicemail's recording URL comes from a webhook, and an admin controls the
 * webhooks their own service body signs. So neither the account in the URL nor
 * an account SID saved on a service body proves whose recording it is; only the
 * auth token does. Each link therefore names its source, which is whose token
 * vouched for the recording: a service body's id, CONFIG or NOBODY. Only that
 * token is used to fetch it, whatever is configured later.
 */
class RecordingCredentialsService extends Service
{
    /** The account in config.php. */
    public const CONFIG = 0;

    /** A token Yap doesn't know, so no credentials are used. */
    public const NOBODY = -1;

    // RecordingUrl values in webhook callbacks look like:
    //   https://api.twilio.com/2010-04-01/Accounts/AC.../Recordings/RE...
    // The whole URL has to match: Yap holds the credentials of every service
    // body's account, which open far more than recordings.
    private const RECORDING_URL_PATTERN =
        '~^https://api\.twilio\.com/2010-04-01/Accounts/(AC[0-9A-Za-z]+)/Recordings/(RE[0-9A-Za-z]+)$~D';

    /** @var array<int, array{sid: string, token: string}>|null */
    private ?array $configured = null;

    /**
     * The only definition of a recording URL, for playing and deleting alike.
     *
     * @return array{account: string, recording: string}|null null when it isn't one
     */
    public static function parseUrl(mixed $url): ?array
    {
        return is_string($url) && preg_match(self::RECORDING_URL_PATTERN, $url, $matches)
            ? ['account' => $matches[1], 'recording' => $matches[2]]
            : null;
    }

    /**
     * The source of a recording Twilio is reporting in the current webhook:
     * whose token validated it. That isn't always the service body the
     * voicemail is for, because a call can be routed on to another one.
     */
    public function sourceOfCurrentCall(): int
    {
        $tokenInUse = (string) $this->settings->get('twilio_auth_token');
        if ($tokenInUse === $this->defaultCredentials()[1]) {
            return self::CONFIG;
        }

        $matches = array_keys(array_filter(
            $this->configured(),
            fn (array $credentials) => $credentials['token'] !== '' && hash_equals($credentials['token'], $tokenInUse)
        ));
        // Service bodies can have the same token. Prefer the voicemail's own,
        // then the one the call got it from, so that a voicemail doesn't depend
        // on the settings of a service body that only shares the account.
        $preferred = [
            intval($this->settings->get('service_body_id')),
            session()->get(SessionService::TOKEN_SERVICE_BODY),
        ];

        return array_values(array_intersect($preferred, $matches))[0] ?? $matches[0] ?? self::NOBODY;
    }

    /**
     * The source of a voicemail stored before sources were (#1744): the service
     * body's own token, or config.php, which every voicemail used until then.
     * Never a parent's token: nothing shows that it vouched for the recording.
     *
     * DEFERRED(#1747): this can differ from the token that did vouch for it.
     * VoicemailRepository::sources() catches another's recording
     * while its original voicemail is still stored.
     */
    public function sourceOfOldVoicemail(int $serviceBodyId): int
    {
        return ($this->configured()[$serviceBodyId]['token'] ?? '') !== '' ? $serviceBodyId : self::CONFIG;
    }

    /**
     * The credentials to try for an account's recording, best match first.
     *
     * @param int|null $source null for a link sent before links named their
     *     source. Yap can't make those any more, so they may use the token of
     *     any service body that has the account. DEFERRED(#1747): nothing in
     *     such a link shows which service body it was made for.
     * @return list<array{string, string}>
     */
    public function candidates(string $accountSid, ?int $source): array
    {
        $default = $this->defaultCredentials();
        if ($source === self::CONFIG) {
            return in_array('', $default, true) ? [] : [$default];
        }

        $configured = $this->configured();
        if ($source !== null) {
            $token = $configured[$source]['token'] ?? '';

            return $token === '' ? [] : [[$accountSid, $token]];
        }

        $candidates = [];
        foreach ($configured as $credentials) {
            if ($credentials['sid'] === $accountSid && $credentials['token'] !== '') {
                $candidates[] = [$accountSid, $credentials['token']];
            }
        }
        if ($default[0] === $accountSid) {
            array_unshift($candidates, $default);
        } else {
            // A parent account's credentials also open its subaccounts' recordings.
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
