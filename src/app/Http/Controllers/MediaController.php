<?php

namespace App\Http\Controllers;

use App\Models\ConfigData;
use App\Services\FakeTwilio\FakeTwilioStore;
use App\Services\SettingsService;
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
 * server-side with the credentials of the account that owns the recording and
 * streams the audio back to the client.
 *
 * The endpoint is public (recipients of voicemail notifications are not logged
 * in) but is protected by a Laravel signed URL: the `recording` parameter is
 * HMAC-signed with the app key, so it cannot be tampered with or forged to
 * proxy an arbitrary URL. As defense-in-depth the recording host is also
 * restricted to Twilio.
 *
 * This is not a Twilio webhook, so it sits outside the twilio.signature
 * middleware group in routes/web.php.
 */
class MediaController extends Controller
{
    // Twilio serves stored recordings from this host. RecordingUrl values in
    // webhook callbacks look like:
    //   https://api.twilio.com/2010-04-01/Accounts/AC.../Recordings/RE...
    private const TWILIO_MEDIA_HOST = "api.twilio.com";

    public const FAKE_RECORDING_BODY = "FAKE-TWILIO-RECORDING";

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
        if (!is_string($recordingUrl)
            || $recordingUrl === ""
            || parse_url($recordingUrl, PHP_URL_SCHEME) !== "https"
            || parse_url($recordingUrl, PHP_URL_HOST) !== self::TWILIO_MEDIA_HOST) {
            abort(403, "Unsupported media host.");
        }

        $mediaUrl = sprintf("%s.mp3", $recordingUrl);
        $response = FakeTwilioStore::enabled()
            ? $this->fakeRecording($mediaUrl)
            : $this->fetchRecording($recordingUrl, $mediaUrl);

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
     * rejects the current ones.
     */
    private function fetchRecording(string $recordingUrl, string $mediaUrl): Response
    {
        foreach ($this->credentialsFor($recordingUrl) as [$accountSid, $authToken]) {
            $response = Http::withBasicAuth($accountSid, $authToken)->get($mediaUrl);
            if (!in_array($response->status(), [401, 403], true)) {
                break;
            }
        }

        return $response;
    }

    /**
     * The credentials to try for a recording, best match first. Whoever opens
     * the link has no call session, so service body overrides aren't loaded
     * (#1744); the owning account is read from the signed recording URL instead.
     *
     * Two service bodies can hold different tokens for one account, e.g. when
     * only one was updated after a rotation, so every match is a candidate. The
     * default credentials are always included: a parent account's credentials
     * also open its subaccounts' recordings.
     *
     * @return non-empty-list<array{string, string}>
     */
    private function credentialsFor(string $recordingUrl): array
    {
        $default = [
            (string) $this->settings->get("twilio_account_sid"),
            (string) $this->settings->get("twilio_auth_token"),
        ];

        $path = (string) parse_url($recordingUrl, PHP_URL_PATH);
        if (!preg_match('~/Accounts/([^/]+)/~', $path, $matches)) {
            return [$default];
        }
        $accountSid = $matches[1];

        $credentials = [];
        foreach (ConfigData::getAllServiceBodyConfiguration() as $row) {
            $config = json_decode($row->data)[0] ?? null;
            $authToken = $config->twilio_auth_token ?? "";
            if (($config->twilio_account_sid ?? null) === $accountSid
                && is_string($authToken)
                && $authToken !== "") {
                $credentials[] = [$accountSid, $authToken];
            }
        }

        if ($default[0] === $accountSid) {
            array_unshift($credentials, $default);
        } else {
            $credentials[] = $default;
        }

        return array_values(array_unique($credentials, SORT_REGULAR));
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
