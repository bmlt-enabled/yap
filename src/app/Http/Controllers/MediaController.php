<?php

namespace App\Http\Controllers;

use App\Models\ConfigData;
use App\Services\SettingsService;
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
 * server-side with the credentials of the account that owns the recording and
 * streams the audio back to the client.
 *
 * The endpoint is public (recipients of voicemail notifications are not logged
 * in) but is protected by a Laravel signed URL: the `recording` parameter is
 * HMAC-signed with the app key, so it cannot be tampered with or forged to
 * proxy an arbitrary URL. As defense-in-depth the recording host is also
 * restricted to Twilio.
 */
class MediaController extends Controller
{
    // Twilio serves stored recordings from this host. RecordingUrl values in
    // webhook callbacks look like:
    //   https://api.twilio.com/2010-04-01/Accounts/AC.../Recordings/RE...
    private const TWILIO_MEDIA_HOST = "api.twilio.com";

    protected SettingsService $settings;

    public function __construct(SettingsService $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Build a signed proxy URL for a raw Twilio recording URL. The generated
     * link points at this controller and can be safely embedded in emails,
     * SMS, and the admin UI. Returns an empty string when no recording is
     * available so callers can render nothing rather than a broken link.
     */
    public static function proxyUrl(?string $recordingUrl): string
    {
        if (empty($recordingUrl)) {
            return "";
        }

        return URL::signedRoute("media", ["recording" => $recordingUrl]);
    }

    public function stream(Request $request)
    {
        if (!$request->hasValidSignature()) {
            abort(403, "Invalid or missing signature.");
        }

        $recordingUrl = $request->query("recording");
        if (empty($recordingUrl) || parse_url($recordingUrl, PHP_URL_HOST) !== self::TWILIO_MEDIA_HOST) {
            abort(403, "Unsupported media host.");
        }

        $response = $this->fetchRecording($recordingUrl, sprintf("%s.mp3", $recordingUrl));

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
     * Fetch the recording, trying each set of credentials for its account until
     * Twilio accepts one: a service body may still hold a rotated-out token.
     */
    private function fetchRecording(string $recordingUrl, string $mediaUrl): Response
    {
        foreach ($this->credentialsFor($recordingUrl) as [$accountSid, $authToken]) {
            $response = Http::withBasicAuth($accountSid, $authToken)->get($mediaUrl);
            if ($response->status() !== 401) {
                break;
            }
        }

        return $response;
    }

    /**
     * Credentials to try for a recording, best first. Service bodies can have
     * their own Twilio account, but whoever opens the link has no call session
     * to say which one, so go by the account SID in the recording URL. The
     * install's own credentials come first when they are for that account, and
     * last otherwise (a main account can read its subaccounts' recordings).
     *
     * @return non-empty-list<array{string, string}>
     */
    private function credentialsFor(string $recordingUrl): array
    {
        $default = [
            (string) $this->settings->get("twilio_account_sid"),
            (string) $this->settings->get("twilio_auth_token"),
        ];

        if (!preg_match('#/Accounts/(AC[0-9a-f]{32})/#i', $recordingUrl, $matches)) {
            return [$default];
        }

        $accountSid = $matches[1];
        $credentials = array_map(
            fn (string $authToken) => [$accountSid, $authToken],
            ConfigData::getTwilioAuthTokens($accountSid)
        );

        return $default[0] === $accountSid ? [$default, ...$credentials] : [...$credentials, $default];
    }
}
