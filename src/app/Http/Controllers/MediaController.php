<?php

namespace App\Http\Controllers;

use App\Services\FakeTwilio\FakeTwilioStore;
use App\Services\RecordingCredentialsService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Proxies Twilio-hosted media (call recordings / voicemails) so that browsers
 * and email clients never talk to api.twilio.com directly.
 *
 * Twilio now enforces HTTP Basic Auth on stored media URLs, so a raw
 * api.twilio.com recording link returns a 401 to anyone clicking it from an
 * email, SMS, or the admin UI. This endpoint authenticates to Twilio
 * server-side and streams the audio back to the client. The link's `source`
 * decides whose credentials are used: see RecordingCredentialsService.
 *
 * The endpoint is public (recipients of voicemail notifications are not logged
 * in) but is protected by a Laravel signed URL: the parameters are
 * HMAC-signed with the app key, so they cannot be tampered with or forged to
 * proxy an arbitrary URL. The signature only proves that Yap built the link,
 * and the URL in it came from a webhook, so anything that isn't exactly a
 * Twilio recording is refused before any credentials are used.
 *
 * This is not a Twilio webhook, so it sits outside the twilio.signature
 * middleware group in routes/web.php.
 */
class MediaController extends Controller
{
    // RecordingUrl values in webhook callbacks look like:
    //   https://api.twilio.com/2010-04-01/Accounts/AC.../Recordings/RE...
    // The whole URL has to match: this endpoint holds the credentials of every
    // service body's account, which open far more than recordings.
    private const RECORDING_URL_PATTERN =
        '~^https://api\.twilio\.com/2010-04-01/Accounts/(?<account>AC[0-9A-Za-z]+)/Recordings/RE[0-9A-Za-z]+$~D';

    public const FAKE_RECORDING_BODY = "FAKE-TWILIO-RECORDING";

    protected RecordingCredentialsService $credentials;

    public function __construct(RecordingCredentialsService $credentials)
    {
        $this->credentials = $credentials;
    }

    /**
     * Build a signed proxy URL for a raw Twilio recording URL. The generated
     * link points at this controller and can be safely embedded in emails,
     * SMS, and the admin UI. Returns an empty string when no recording is
     * available so callers can render nothing rather than a broken link.
     *
     * $source is the service body whose Twilio token may fetch the recording,
     * from RecordingCredentialsService.
     */
    public static function proxyUrl(?string $recordingUrl, int $source): string
    {
        if (empty($recordingUrl)) {
            return "";
        }

        return URL::signedRoute("media", ["recording" => $recordingUrl, "source" => $source]);
    }

    public function stream(Request $request)
    {
        if (!$request->hasValidSignature()) {
            abort(403, "Invalid or missing signature.");
        }

        $recordingUrl = $request->query("recording");
        if (!is_string($recordingUrl)
            || !preg_match(self::RECORDING_URL_PATTERN, $recordingUrl, $matches)) {
            abort(403, "Unsupported media URL.");
        }

        // Links sent before #1744 have no source.
        $source = $request->query("source");
        $mediaUrl = sprintf("%s.mp3", $recordingUrl);
        $response = FakeTwilioStore::enabled()
            ? $this->fakeRecording($mediaUrl)
            : $this->fetchRecording(
                $this->credentials->candidates($matches["account"], $source === null ? null : intval($source)),
                $mediaUrl
            );

        if (!$response->successful()) {
            Log::error(sprintf(
                "Failed to fetch Twilio media (%d) for %s",
                $response->status(),
                $recordingUrl
            ));
            abort(502, "Unable to retrieve recording.");
        }

        return response($response->body(), 200)
            ->header("Content-Type", "audio/mpeg")
            ->header("Content-Disposition", 'inline; filename="recording.mp3"')
            ->header("Cache-Control", "private, max-age=3600");
    }

    /**
     * Fetch the recording, moving on to the next credentials only when Twilio
     * rejects the current ones. With none to try, that counts as a rejection.
     *
     * @param list<array{string, string}> $candidates
     */
    private function fetchRecording(array $candidates, string $mediaUrl): Response
    {
        $response = new Response(new Psr7Response(401));
        foreach ($candidates as [$username, $authToken]) {
            $response = Http::withBasicAuth($username, $authToken)->get($mediaUrl);
            if (!in_array($response->status(), [401, 403], true)) {
                break;
            }
        }

        return $response;
    }

    /**
     * Fake Twilio mode (development/CI only): record the fetch alongside the
     * fake REST client's requests and answer with placeholder audio, so the
     * admin UI's Play button works without a Twilio account.
     */
    private function fakeRecording(string $mediaUrl): Response
    {
        (new FakeTwilioStore())->recordRequest("GET", $mediaUrl, "recordings.media", [], [], 200, null);

        return new Response(new Psr7Response(200, ["Content-Type" => "audio/mpeg"], self::FAKE_RECORDING_BODY));
    }
}
