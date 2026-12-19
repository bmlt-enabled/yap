<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\VolunteerGender;
use App\Rehearsal\Audio;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Telephony\MessageInfo;
use Illuminate\Support\Facades\Http;

/**
 * Live twin of yap:simulate voicemail-notifications: no volunteer answers,
 * the caller leaves a message, and real Twilio delivers the recording. Then:
 *
 * - the primary contact (volunteer 1's number) and the on-shift responder
 *   (volunteer 2) are texted a link to the signed /media proxy with a PIN;
 * - the primary contact email lands in Mailpit with the recording attached,
 *   and the attachment really is audio;
 * - the /media link plays audio over the public URL, and a tampered signature
 *   is refused.
 */
class VoicemailNotificationsRehearsal extends BaseRehearsalScenario
{
    public const MESSAGE = 'This is the yap release rehearsal leaving a voicemail. Pineapple.';

    public function name(): string
    {
        return 'voicemail-notifications';
    }

    public function description(): string
    {
        return 'Call: no answer → voicemail → SMS and email with a playable signed /media link';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        if ($rehearsal->mailpit === null) {
            return 'set REHEARSAL_MAILPIT_URL to the staging install\'s Mailpit to check the email';
        }

        return null;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $config = $rehearsal->config;
        $this->seed($rehearsal, [
            'primary_contact' => $config->volunteerMale,
            'primary_contact_email' => $config->voicemailEmail,
        ], [
            $this->volunteer($rehearsal, 'volunteerFemale', VolunteerGender::FEMALE, responder: true),
        ]);
        $rehearsal->pointRobot('volunteerMale', 'reject');
        $rehearsal->pointRobot('volunteerFemale', 'reject');
        $rehearsal->mailpit->clear();

        $since = Rehearsal::now();
        // sms_dialback_options=2: voicemail notifications carry a dialback PIN.
        $caller = $this->callForSomeone($rehearsal, $outcome, ['override_sms_dialback_options' => 2]);
        $caller->waitHeard('leave a message after the tone', 120);
        $outcome->check('volunteer rejected → caller sent to voicemail ("please leave a message after the tone")');
        $caller->sayThenHangUp(self::MESSAGE);
        $caller->waitOver(60, 'the voicemail to be recorded and the call to end');
        // Without it, admin-voicemail finds the newest voicemail from the caller.
        $rehearsal->voicemailCallSid = $this->track($rehearsal, $outcome, $caller, 'helpline leg (voicemail)');

        $link = $this->expectLink($this->waitForMediaText($rehearsal, $config->volunteerMale, $since), 'the primary contact SMS');
        $responderLink = $this->expectLink($this->waitForMediaText($rehearsal, $config->volunteerFemale, $since), 'the responder SMS');
        if ($link !== $responderLink) {
            throw new RehearsalFailed("Expected the responder to get the same /media link as the primary contact:\n  {$link}\n  {$responderLink}");
        }
        $outcome->check('primary contact and responder texted the same signed /media link with a PIN');
        $outcome->evidence('/media link', $link);

        $email = $this->waitForEmail($rehearsal);
        if (!str_contains($email['html'] . $email['text'], $link) && !str_contains($email['html'], htmlspecialchars($link, ENT_QUOTES))) {
            throw new RehearsalFailed("Expected the voicemail email to carry the same /media link {$link}");
        }
        $attachment = $email['attachments'][0] ?? null;
        $bytes = $attachment === null ? '' : $rehearsal->mailpit->attachment($email['id'], $attachment['part']);
        $format = Audio::format($bytes);
        if ($format === null) {
            throw new RehearsalFailed(sprintf('Expected the voicemail email to attach the recording as audio, got %s (%d bytes).', $attachment['name'] ?? 'no attachment', strlen($bytes)));
        }
        $outcome->check(sprintf('voicemail emailed to %s with a playable %s attachment (%d bytes) and the same link', $config->voicemailEmail, $format, strlen($bytes)));

        $played = Http::timeout(60)->withHeaders(['ngrok-skip-browser-warning' => '1'])->get($link);
        if (!$played->successful() || Audio::format($played->body()) === null) {
            throw new RehearsalFailed("Expected the /media link to play the recording, got HTTP {$played->status()} {$played->header('Content-Type')}.");
        }
        $tampered = Http::timeout(30)->withHeaders(['ngrok-skip-browser-warning' => '1'])->get(substr($link, 0, -1) . (str_ends_with($link, '0') ? '1' : '0'));
        if ($tampered->status() !== 403) {
            throw new RehearsalFailed("Expected a /media link with a tampered signature to be refused with 403, got HTTP {$tampered->status()}.");
        }
        $outcome->check(sprintf('/media link plays (%d bytes of %s); a tampered signature is refused (403)', strlen($played->body()), Audio::format($played->body())));
    }

    private function waitForMediaText(Rehearsal $rehearsal, string $to, \DateTimeImmutable $since): MessageInfo
    {
        return $this->waitForTexts(
            $rehearsal,
            $rehearsal->config->helpline,
            $to,
            $since,
            "a voicemail notification texted to {$to}",
            timeout: 120,
            filter: fn (MessageInfo $m) => str_contains($m->body, '/media'),
        )[0];
    }

    private function expectLink(MessageInfo $text, string $what): string
    {
        if (!preg_match('#(https://\S+?/media\?\S+?)\.?(?:\s|$)#', $text->body, $m)) {
            throw new RehearsalFailed("Expected {$what} to contain an https /media link:\n  {$text->body}");
        }
        parse_str((string) parse_url($m[1], PHP_URL_QUERY), $query);
        if (empty($query['recording']) || empty($query['signature'])) {
            throw new RehearsalFailed("Expected {$what} to carry a signed /media link, got {$m[1]}");
        }
        if (!str_contains($text->body, 'PIN')) {
            throw new RehearsalFailed("Expected {$what} to carry a dialback PIN:\n  {$text->body}");
        }

        return $m[1];
    }

    /** @return array{id: string, subject: string, html: string, text: string, attachments: list<array{part: string, name: string, type: string, size: int}>} */
    private function waitForEmail(Rehearsal $rehearsal): array
    {
        return $rehearsal->waitFor(
            "the voicemail email to {$rehearsal->config->voicemailEmail} in Mailpit",
            120,
            fn () => $rehearsal->mailpit->messagesTo($rehearsal->config->voicemailEmail)[0] ?? null,
            fn () => 'Check the staging install\'s smtp_* settings and storage/logs/laravel.log ("Message could not be sent").',
        );
    }
}
