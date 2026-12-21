<?php

namespace App\Rehearsal\Robot;

/**
 * The robot endpoint the rehearsal's own numbers point at
 * (docker/rehearsal/robot/): it answers calls to the volunteer numbers the way
 * a scenario asks, and logs calls, SMS and live transcripts of what each leg
 * hears for the harness to read.
 */
interface Robot
{
    /**
     * Voice webhook for a robot number.
     *
     * @param string $behaviour listen | reject | hangup | one-line (answers when
     *                          free, busy while on a call; needs statusUrl() as
     *                          the number's status callback to free its line)
     * @param int $delay seconds to let it ring before answering
     */
    public function voiceUrl(string $party, string $behaviour, int $delay = 0, string $language = 'en-US'): string;

    public function smsUrl(string $party): string;

    /** Status callback for a robot number: a one-line number's line is freed when its call ends. */
    public function statusUrl(string $party): string;

    /** Where a leg the harness placed sends its live transcription. */
    public function transcriptUrl(string $party): string;

    /** A short playable tone (WAV). */
    public function toneUrl(): string;

    /** @return list<RobotEvent> events logged after sequence number $after */
    public function events(int $after = 0): array;

    public function reset(): void;

    /**
     * How the staging install's first request went:
     * {ok: bool, mode: fresh|upgrade, detail: string, workaround: string},
     * or [] when the install did not say.
     *
     * @return array<string, mixed>
     */
    public function install(): array;
}
