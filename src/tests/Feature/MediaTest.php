<?php

use App\Constants\DataType;
use App\Http\Controllers\MediaController;
use App\Models\ConfigData;
use Illuminate\Support\Facades\Http;

beforeAll(function () {
    putenv("ENVIRONMENT=test");
});

beforeEach(function () {
    @session_start();
    $_SERVER['REQUEST_URI'] = "/";
    $_SESSION = null;
    $this->utility = setupTwilioService();
    $this->recordingUrl = "https://api.twilio.com/2010-04-01/Accounts/AC222a79bf52fdc8c3cf463b2846582b83/Recordings/RE123";
});

test('media proxy streams the recording with twilio basic auth for a valid signed url', function () {
    Http::fake([
        "api.twilio.com/*" => Http::response("FAKEMP3BYTES", 200, ["Content-Type" => "audio/mpeg"]),
    ]);

    $signedUrl = MediaController::proxyUrl($this->recordingUrl);

    $response = $this->get($signedUrl);

    $response
        ->assertStatus(200)
        ->assertHeader("Content-Type", "audio/mpeg");
    expect($response->getContent())->toBe("FAKEMP3BYTES");

    // Fetches the .mp3 rendition from Twilio, authenticated server-side.
    Http::assertSent(function ($request) {
        return $request->url() === $this->recordingUrl . ".mp3"
            && $request->hasHeader("Authorization");
    });
});

function serviceBodyTwilioCredentials(int $serviceBodyId, string $accountSid, string $authToken): void
{
    ConfigData::create([
        "service_body_id" => $serviceBodyId,
        "parent_id" => 0,
        "data" => json_encode([["twilio_account_sid" => $accountSid, "twilio_auth_token" => $authToken]]),
        "data_type" => DataType::YAP_CONFIG_V2,
    ]);
}

test('media proxy uses the credentials of the service body whose account owns the recording', function () {
    // An install with no usable account of its own: every service body brings one.
    $this->utility->settings->set("twilio_account_sid", "none");
    $this->utility->settings->set("twilio_auth_token", "none");
    $owner = "AC222a79bf52fdc8c3cf463b2846582b83";
    serviceBodyTwilioCredentials(9101, "AC" . str_repeat("1", 32), "othertoken");
    serviceBodyTwilioCredentials(9102, $owner, "ownertoken");
    Http::fake(fn ($request) => $request->hasHeader("Authorization", "Basic " . base64_encode("$owner:ownertoken"))
        ? Http::response("FAKEMP3BYTES", 200)
        : Http::response("Unauthorized", 401));

    $response = $this->get(MediaController::proxyUrl($this->recordingUrl));

    $response->assertStatus(200);
    expect($response->getContent())->toBe("FAKEMP3BYTES");
    // The other service body's token is never sent.
    Http::assertSentCount(1);
});

test('media proxy tries the next credentials for the account when twilio rejects a stale token', function () {
    $this->utility->settings->set("twilio_account_sid", "none");
    $this->utility->settings->set("twilio_auth_token", "none");
    $owner = "AC222a79bf52fdc8c3cf463b2846582b83";
    serviceBodyTwilioCredentials(9101, $owner, "staletoken");
    serviceBodyTwilioCredentials(9102, $owner, "currenttoken");
    Http::fake(fn ($request) => $request->hasHeader("Authorization", "Basic " . base64_encode("$owner:currenttoken"))
        ? Http::response("FAKEMP3BYTES", 200)
        : Http::response("Unauthorized", 401));

    $this->get(MediaController::proxyUrl($this->recordingUrl))->assertStatus(200);
    Http::assertSentCount(2);
});

test('media proxy rejects an unsigned request', function () {
    Http::fake();

    $response = $this->get("/media?recording=" . urlencode($this->recordingUrl));

    $response->assertStatus(403);
    Http::assertNothingSent();
});

test('media proxy rejects a tampered signed url', function () {
    Http::fake();

    $signedUrl = MediaController::proxyUrl($this->recordingUrl);
    // Swap the recording out from under a signature generated for a different one.
    $tamperedUrl = str_replace("RE123", "RE999", $signedUrl);

    $response = $this->get($tamperedUrl);

    $response->assertStatus(403);
    Http::assertNothingSent();
});

test('media proxy rejects a non-twilio host even when the signature is valid', function () {
    Http::fake();

    $signedUrl = MediaController::proxyUrl("https://evil.example.com/Recordings/RE123");

    $response = $this->get($signedUrl);

    $response->assertStatus(403);
    Http::assertNothingSent();
});

test('media proxy returns a bad gateway when the twilio fetch fails', function () {
    Http::fake([
        "api.twilio.com/*" => Http::response("Unauthorized", 401),
    ]);

    $signedUrl = MediaController::proxyUrl($this->recordingUrl);

    $response = $this->get($signedUrl);

    $response->assertStatus(502);
});

test('media proxy builds an empty url when there is no recording', function () {
    expect(MediaController::proxyUrl(null))->toBe("");
    expect(MediaController::proxyUrl(""))->toBe("");
});
