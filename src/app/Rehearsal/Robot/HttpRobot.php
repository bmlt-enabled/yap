<?php

namespace App\Rehearsal\Robot;

use App\Rehearsal\RehearsalFailed;
use Illuminate\Support\Facades\Http;

/**
 * The robot endpoint served next to the staging install, over HTTP.
 */
class HttpRobot implements Robot
{
    /**
     * @param string $url the public URL Twilio reaches the robot on, e.g.
     *                    https://example.ngrok.app/__rehearsal/index.php
     * @param ?string $pollUrl where the harness reads the log, when it can
     *                         skip the tunnel (http://127.0.0.1:8080/__rehearsal/index.php)
     */
    public function __construct(private string $url, private string $token, private ?string $pollUrl = null)
    {
        $this->pollUrl ??= $url;
    }

    public function voiceUrl(string $party, string $behaviour, int $delay = 0, string $language = 'en-US'): string
    {
        return $this->link(array_filter([
            'action' => 'voice',
            'party' => $party,
            'behaviour' => $behaviour,
            'delay' => $delay ?: null,
            'language' => $language === 'en-US' ? null : $language,
            // A new line each time the number is pointed: a call still held
            // under an earlier pointing never makes this one busy.
            'line' => $behaviour === 'one-line' ? bin2hex(random_bytes(4)) : null,
        ]));
    }

    public function smsUrl(string $party): string
    {
        return $this->link(['action' => 'sms', 'party' => $party]);
    }

    public function statusUrl(string $party): string
    {
        return $this->link(['action' => 'status', 'party' => $party]);
    }

    public function transcriptUrl(string $party): string
    {
        return $this->link(['action' => 'transcript', 'party' => $party]);
    }

    public function toneUrl(): string
    {
        return $this->link(['action' => 'tone']);
    }

    public function events(int $after = 0): array
    {
        $response = Http::timeout(15)->withHeaders(['ngrok-skip-browser-warning' => '1'])
            ->get($this->pollUrl, ['action' => 'events', 'after' => $after, 'token' => $this->token]);
        if (!$response->successful()) {
            throw new RehearsalFailed("The rehearsal robot at {$this->pollUrl} answered HTTP {$response->status()} for its event log.");
        }

        return array_map(fn (array $event) => RobotEvent::fromArray($event), (array) $response->json('events', []));
    }

    public function reset(): void
    {
        // Through the public URL on purpose: this proves Twilio can reach it.
        $response = Http::timeout(15)->withHeaders(['ngrok-skip-browser-warning' => '1'])
            ->asForm()->post($this->url . '?' . http_build_query(['action' => 'reset', 'token' => $this->token]));
        if (!$response->successful()) {
            throw new RehearsalFailed("Could not reset the rehearsal robot at {$this->url}: HTTP {$response->status()}. Is it served at /__rehearsal/ with YAP_REHEARSAL_ROBOT_TOKEN set?");
        }
    }

    public function install(): array
    {
        $response = Http::timeout(15)->withHeaders(['ngrok-skip-browser-warning' => '1'])
            ->get($this->pollUrl, ['action' => 'install', 'token' => $this->token]);

        // {} means entrypoint.sh recorded nothing; an error must not look like that.
        if (!$response->successful()) {
            throw new RehearsalFailed("Reading how the staging install went from the robot failed: HTTP {$response->status()}.");
        }

        return (array) $response->json();
    }

    /** @param array<string, mixed> $query */
    private function link(array $query): string
    {
        return $this->url . '?' . http_build_query($query + ['token' => $this->token]);
    }
}
