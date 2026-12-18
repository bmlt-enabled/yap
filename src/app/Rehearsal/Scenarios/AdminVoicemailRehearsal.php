<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Audio;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\RehearsalFailed;
use Illuminate\Support\Facades\Http;

/**
 * Admin: the voicemail voicemail-notifications left is listed for the service
 * body, its recording plays through the admin API's signed link, and deleting
 * it removes it from the list (and from Twilio, which yap reports in the
 * response).
 */
class AdminVoicemailRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'admin-voicemail';
    }

    public function description(): string
    {
        return 'Admin: the rehearsal voicemail is listed, plays, and deletes';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $serviceBody = $rehearsal->config->serviceBodyId;
        $voicemail = $this->findVoicemail($rehearsal, $rehearsal->admin->voicemails($serviceBody));
        $callSid = (string) $voicemail['callsid'];
        $outcome->check("voicemail {$callSid} from {$voicemail['from_number']} listed for service body {$serviceBody}");
        $outcome->evidence('voicemail', $callSid);

        $url = (string) ($voicemail['recording_url'] ?? '');
        if ($url === '') {
            throw new RehearsalFailed("The voicemail list gave no recording_url for {$callSid}.");
        }
        $played = Http::timeout(60)->withHeaders(['ngrok-skip-browser-warning' => '1'])->get($url);
        $format = Audio::format($played->body());
        if (!$played->successful() || $format === null) {
            throw new RehearsalFailed("Expected the voicemail's recording_url to play audio, got HTTP {$played->status()} {$played->header('Content-Type')}.");
        }
        $outcome->check(sprintf('Play: the recording streams through /media (%s, %d bytes)', $format, strlen($played->body())));

        $deleted = $rehearsal->admin->expectOk(
            $rehearsal->admin->delete('/api/v1/voicemail/' . rawurlencode($callSid), ['serviceBodyId' => $serviceBody]),
            'deleting the voicemail',
        );
        $left = array_filter($rehearsal->admin->voicemails($serviceBody), fn (array $v) => $v['callsid'] === $callSid);
        if ($left !== []) {
            throw new RehearsalFailed("Voicemail {$callSid} is still listed after deleting it.");
        }
        $outcome->check('Delete: ' . ($deleted->json('message') ?? 'deleted') . '; no longer listed');
    }

    /** @param list<array<string, mixed>> $voicemails */
    private function findVoicemail(Rehearsal $rehearsal, array $voicemails): array
    {
        foreach ($voicemails as $voicemail) {
            if ($rehearsal->voicemailCallSid !== null && $voicemail['callsid'] === $rehearsal->voicemailCallSid) {
                return $voicemail;
            }
        }
        // Run on its own: the newest voicemail from the rehearsal caller.
        $ours = array_values(array_filter($voicemails, fn (array $v) => RehearsalConfig::sameNumber((string) ($v['from_number'] ?? ''), $rehearsal->config->caller)));
        usort($ours, fn (array $a, array $b) => strcmp((string) $b['event_time'], (string) $a['event_time']));
        if ($ours === []) {
            throw new RehearsalFailed(sprintf(
                'No voicemail from %s is listed for service body %d (%d voicemails in all). Run voicemail-notifications first.',
                $rehearsal->config->caller,
                $rehearsal->config->serviceBodyId,
                count($voicemails),
            ));
        }

        return $ours[0];
    }
}
