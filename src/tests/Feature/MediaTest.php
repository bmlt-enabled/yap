<?php

use App\Http\Controllers\MediaController;
use App\Models\ConfigData;
use App\Services\FakeTwilio\FakeTwilioStore;
use App\Structures\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

function mediaRecordingUrl(string $accountSid): string
{
    return "https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Recordings/RE123";
}

function configureServiceBodyTwilio(int $serviceBodyId, string $accountSid, string $authToken): void
{
    ConfigData::createServiceBodyConfiguration($serviceBodyId, new Settings((object) [
        "twilio_account_sid" => $accountSid,
        "twilio_auth_token" => $authToken,
    ]));
}

/** Answer like Twilio: audio for the accepted "sid:token" pairs, 401 for any other. */
function fakeTwilioMediaAccepting(string ...$accepted): void
{
    $headers = array_map(fn ($pair) => "Basic " . base64_encode($pair), $accepted);
    Http::fake([
        "api.twilio.com/*" => fn ($request) => in_array($request->header("Authorization")[0] ?? "", $headers, true)
            ? Http::response("FAKEMP3BYTES", 200)
            : Http::response("Unauthorized", 401),
    ]);
}

beforeEach(function () {
    $this->utility = setupTwilioService();
    $this->recordingUrl = "https://api.twilio.com/2010-04-01/Accounts/AC222a79bf52fdc8c3cf463b2846582b83/Recordings/RE123";
});

test('media proxy streams the recording with twilio basic auth for a valid signed url', function () {
    Http::fake([
        "api.twilio.com/*" => Http::response("FAKEMP3BYTES", 200, ["Content-Type" => "audio/mpeg"]),
    ]);

    $response = $this->get(MediaController::proxyUrl($this->recordingUrl));

    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "audio/mpeg");
    expect($response->getContent())->toBe("FAKEMP3BYTES");

    // Fetches the .mp3 rendition from Twilio, authenticated server-side.
    Http::assertSent(function ($request) {
        return $request->url() === $this->recordingUrl . ".mp3"
            && str_starts_with($request->header("Authorization")[0] ?? "", "Basic ");
    });
});

test('media proxy does not require a twilio signature', function () {
    // /media is opened by browsers and email clients, never by Twilio, so the
    // twilio.signature middleware must not apply to it.
    Http::fake([
        "api.twilio.com/*" => Http::response("FAKEMP3BYTES", 200),
    ]);
    $this->utility->settings->set("twilio_auth_token", "testtoken");

    $this->get(MediaController::proxyUrl($this->recordingUrl))->assertStatus(200);
});

test('media proxy rejects an unsigned request', function () {
    Http::fake();

    $this->get("/media?recording=" . urlencode($this->recordingUrl))->assertStatus(403);
    Http::assertNothingSent();
});

test('media proxy rejects a tampered signed url', function () {
    Http::fake();

    // Swap the recording out from under a signature generated for a different one.
    $tamperedUrl = str_replace("RE123", "RE999", MediaController::proxyUrl($this->recordingUrl));

    $this->get($tamperedUrl)->assertStatus(403);
    Http::assertNothingSent();
});

test('media proxy rejects an expired signed url', function () {
    Http::fake();

    $expiredUrl = URL::temporarySignedRoute("media", now()->subMinute(), ["recording" => $this->recordingUrl]);

    $this->get($expiredUrl)->assertStatus(403);
    Http::assertNothingSent();
});

test('media proxy rejects a non-twilio host even when the signature is valid', function ($url) {
    Http::fake();

    $this->get(MediaController::proxyUrl($url))->assertStatus(403);
    Http::assertNothingSent();
})->with([
    "https://evil.example.com/Recordings/RE123",
    "https://api.twilio.com.evil.example.com/Recordings/RE123",
    "http://api.twilio.com/2010-04-01/Accounts/AC222a79bf52fdc8c3cf463b2846582b83/Recordings/RE123",
]);

test('media proxy returns a bad gateway when the twilio fetch fails', function () {
    Http::fake([
        "api.twilio.com/*" => Http::response("Unauthorized", 401),
    ]);

    $this->get(MediaController::proxyUrl($this->recordingUrl))->assertStatus(502);
});

test('media proxy builds an empty url when there is no recording', function () {
    expect(MediaController::proxyUrl(null))->toBe("");
    expect(MediaController::proxyUrl(""))->toBe("");
});

test('media proxy serves placeholder audio in fake twilio mode without calling twilio', function () {
    config(['twilio.fake_mode' => true]);
    Http::fake();

    $response = $this->get(MediaController::proxyUrl($this->recordingUrl));

    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "audio/mpeg");
    expect($response->getContent())->toBe(MediaController::FAKE_RECORDING_BODY);
    Http::assertNothingSent();

    $requests = (new FakeTwilioStore())->requests(0, "recordings.media");
    expect($requests)->toHaveCount(1)
        ->and($requests[0]['method'])->toBe("GET")
        ->and($requests[0]['url'])->toBe($this->recordingUrl . ".mp3");
});

test('media proxy still checks the signature in fake twilio mode', function () {
    config(['twilio.fake_mode' => true]);

    $this->get("/media?recording=" . urlencode($this->recordingUrl))->assertStatus(403);
    expect((new FakeTwilioStore())->requests(0, "recordings.media"))->toBeEmpty();
});

test('media proxy uses the credentials of the service body that owns the recording', function () {
    $this->utility->settings->set("twilio_account_sid", "placeholder");
    $this->utility->settings->set("twilio_auth_token", "placeholder");
    configureServiceBodyTwilio(1, "ACone", "token-one");
    configureServiceBodyTwilio(2, "ACtwo", "token-two");
    fakeTwilioMediaAccepting("ACone:token-one", "ACtwo:token-two");

    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACone")))->assertStatus(200);
    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACtwo")))->assertStatus(200);

    // The right credentials the first time, never another account's.
    Http::assertSentCount(2);
});

test('media proxy uses the config.php credentials first for their own account', function () {
    $this->utility->settings->set("twilio_account_sid", "ACmain");
    $this->utility->settings->set("twilio_auth_token", "main-token");
    configureServiceBodyTwilio(1, "ACmain", "stale-token");
    configureServiceBodyTwilio(2, "ACother", "other-token");
    fakeTwilioMediaAccepting("ACmain:main-token");

    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACmain")))->assertStatus(200);
    Http::assertSentCount(1);
});

test('media proxy falls back to the config.php credentials for an account no service body has', function () {
    $this->utility->settings->set("twilio_account_sid", "ACparent");
    $this->utility->settings->set("twilio_auth_token", "parent-token");
    configureServiceBodyTwilio(1, "ACother", "other-token");
    fakeTwilioMediaAccepting("ACparent:parent-token");

    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACsubaccount")))->assertStatus(200);
    Http::assertSentCount(1);
});

test('media proxy tries the next token when one service body has a stale one', function () {
    configureServiceBodyTwilio(1, "ACshared", "stale-token");
    configureServiceBodyTwilio(2, "ACshared", "current-token");
    fakeTwilioMediaAccepting("ACshared:current-token");

    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACshared")))->assertStatus(200);
    Http::assertSentCount(2);
});

test('media proxy ignores service body configurations without usable twilio credentials', function () {
    ConfigData::createServiceBodyConfiguration(1, new Settings((object) ["title" => "No Twilio"]));
    configureServiceBodyTwilio(2, "ACone", "");
    fakeTwilioMediaAccepting("ACone:");

    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACone")))->assertStatus(502);
    Http::assertSentCount(1);
});

test('media proxy does not retry other credentials when the recording is missing', function () {
    configureServiceBodyTwilio(1, "ACone", "token-one");
    Http::fake(["api.twilio.com/*" => Http::response("Not Found", 404)]);

    $this->get(MediaController::proxyUrl(mediaRecordingUrl("ACone")))->assertStatus(502);
    Http::assertSentCount(1);
});

test('media proxy never uses twilio credentials for anything but a recording', function (string $url) {
    configureServiceBodyTwilio(1, "ACone", "token-one");
    fakeTwilioMediaAccepting("ACone:token-one");

    $this->get(MediaController::proxyUrl($url))->assertStatus(403);
    Http::assertNothingSent();
})->with([
    "call log" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Calls",
    "one call" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Calls/CA123",
    "account" => "https://api.twilio.com/2010-04-01/Accounts/ACone",
    "recording list" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings",
    "recording subresource" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings/RE123/Transcriptions",
    "query string hiding the .mp3 suffix" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings/RE123.json?x=",
    "query string on a recording" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings/RE123?x=",
    "fragment" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Calls.json#/Recordings/RE123",
    "path traversal" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings/../Calls",
    "encoded path traversal" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings/RE123%2F..%2F..%2FCalls",
    "second account in the path" => "https://api.twilio.com/2010-04-01/Accounts/ACtwo/Accounts/ACone/Recordings/RE123",
    "user info" => "https://user@api.twilio.com/2010-04-01/Accounts/ACone/Recordings/RE123",
    "other port" => "https://api.twilio.com:8443/2010-04-01/Accounts/ACone/Recordings/RE123",
    "newline inside" => "https://api.twilio.com/2010-04-01/Accounts/ACone/Recordings/RE123\nRE456",
]);
