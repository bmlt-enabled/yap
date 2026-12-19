<?php

namespace App\Rehearsal;

use App\Constants\GeocodingProvider;
use App\Simulator\Scenarios\ScenarioSeeder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The staging install's admin API (/api/v1, Sanctum bearer tokens): how the
 * rehearsal seeds call handling and volunteers, and how it checks reports,
 * voicemail and System Health.
 */
class YapAdmin
{
    private ?string $token = null;

    public function __construct(private string $url, private string $username, private string $password)
    {
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * Log in and return the token and the user, or throw. Logging in as the
     * rehearsal admin keeps the token for the calls that follow: yap allows
     * five logins a minute from one address, and the Playwright spec signs
     * in after the API checks.
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    public function login(?string $username = null, ?string $password = null): array
    {
        $response = $this->http()->post('/api/v1/login', [
            'username' => $username ?? $this->username,
            'password' => $password ?? $this->password,
        ]);
        if (!$response->successful() || !is_string($response->json('token'))) {
            throw new RehearsalFailed(sprintf(
                'Logging in to %s as %s failed: HTTP %d %s',
                $this->url,
                $username ?? $this->username,
                $response->status(),
                mb_substr($response->body(), 0, 300),
            ));
        }

        if ($username === null) {
            $this->token = $response->json('token');
        }

        return ['token' => $response->json('token'), 'user' => (array) $response->json('user')];
    }

    /** GET as the admin, or as $token. */
    public function get(string $path, array $query = [], ?string $token = null): Response
    {
        return $this->http($token ?? $this->token())->get($path, $query);
    }

    public function postJson(string $path, mixed $body, array $query = [], ?string $token = null): Response
    {
        $path .= $query === [] ? '' : '?' . http_build_query($query);

        return $this->http($token ?? $this->token())->withBody(json_encode($body), 'application/json')->post($path);
    }

    public function delete(string $path, array $query = []): Response
    {
        return $this->http($this->token())->delete($path . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    /**
     * Replace a service body's call handling and volunteers, the way the admin
     * UI saves them.
     *
     * @param array<string, mixed> $callHandling fields on top of ScenarioSeeder's defaults
     * @param list<array<string, mixed>> $volunteers from ScenarioSeeder::volunteer()
     */
    public function seedHelpline(int $serviceBodyId, array $callHandling, array $volunteers): void
    {
        $record = ScenarioSeeder::callHandlingRecord($serviceBodyId, $callHandling);
        $this->expectOk($this->postJson('/api/v1/callHandling', $record, ['serviceBodyId' => $serviceBodyId]), 'saving call handling');
        $this->expectOk($this->postJson('/api/v1/volunteers', $volunteers, ['serviceBodyId' => $serviceBodyId]), 'saving volunteers');
    }

    /**
     * Call detail records for today and yesterday (UTC), so a run that crosses
     * midnight still finds its calls.
     *
     * @return list<array<string, mixed>>
     */
    public function callRecords(int $serviceBodyId): array
    {
        $response = $this->get('/api/v1/reports/cdr', [
            'service_body_id' => $serviceBodyId,
            'date_range_start' => gmdate('Y-m-d 00:00:00', time() - 86400),
            'date_range_end' => gmdate('Y-m-d 23:59:59', time() + 86400),
            'recurse' => 'true',
        ]);
        $this->expectOk($response, 'reading call detail records');

        return array_values((array) $response->json('data', []));
    }

    /**
     * The geocoding provider the install uses, or null when the release has no
     * such setting (before 5.0.0-beta8) and so always uses Google Maps.
     */
    public function geocodingProvider(): ?string
    {
        $settings = (array) $this->expectOk($this->get('/api/v1/settings'), 'reading the settings')->json('settings', []);
        foreach ($settings as $setting) {
            if (($setting['key'] ?? null) === 'geocoding_provider') {
                return strtolower(trim((string) $setting['value'])) ?: GeocodingProvider::DEFAULT;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function voicemails(int $serviceBodyId): array
    {
        $response = $this->get('/api/v1/voicemail', ['serviceBodyId' => $serviceBodyId]);
        $this->expectOk($response, 'listing voicemail');

        return array_values((array) $response->json('data', []));
    }

    public function expectOk(Response $response, string $what): Response
    {
        if (!$response->successful()) {
            throw new RehearsalFailed(sprintf('%s on %s failed: HTTP %d %s', ucfirst($what), $this->url, $response->status(), mb_substr($response->body(), 0, 300)));
        }

        return $response;
    }

    private function token(): string
    {
        return $this->token ??= $this->login()['token'];
    }

    private function http(?string $token = null): PendingRequest
    {
        $request = Http::baseUrl($this->url)
            ->acceptJson()
            ->timeout(120)
            // A free ngrok domain shows browsers an interstitial page; this skips it.
            ->withHeaders(['ngrok-skip-browser-warning' => '1']);

        return $token === null ? $request : $request->withToken($token);
    }
}
