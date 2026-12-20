<?php

use App\Constants\CycleAlgorithm;
use App\Services\FakeTwilio\FakeTwilioStore;
use App\Simulator\Scenarios\ScenarioSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\FakeHttp;
use Tests\Support\WebhookProcess;

/*
 * All the webhooks of one call share the session named by `ysk`, one at a time
 * (#1728). See App\Http\Middleware\StartSession.
 */

const CALL_SERVICE_BODY = 1006;
const CALLER_SID = 'CA00000000000000000000000000001728';
const CALL_CONFERENCE = 'conference-1728';

beforeEach(function () {
    FakeHttp::install();
});

/** What is saved for a session id, as the next request would load it. */
function savedSession(string $id): array
{
    return unserialize(app('session.store')->getHandler()->read($id) ?: serialize([]));
}

test('a webhook saves to the session its ysk names, with no cookie to help', function () {
    $ysk = Str::random(40);
    app('session.store')->getHandler()->write($ysk, serialize(['call_state' => 'STARTED']));

    $response = $this->call('GET', '/gender-routing-response.php', ['Digits' => '2', 'ysk' => $ysk]);

    $response->assertStatus(200);
    expect(savedSession($ysk))->toHaveKeys(['call_state', 'Gender']);
});

test('a webhook with a ysk does not put the session id in a cookie', function () {
    $cookies = $this->call('GET', '/gender-routing-response.php', ['Digits' => '2', 'ysk' => Str::random(40)])
        ->headers->getCookies();

    expect(array_map(fn ($cookie) => $cookie->getName(), $cookies))->not->toContain('laravel_session');
});

test('a session started without a ysk keeps its id from one request to the next', function () {
    $id = getSessionCookieValue($this->call('GET', '/gender-routing-response.php', ['Digits' => '2']));
    $next = $this->call('GET', '/gender-routing-response.php', ['Digits' => '3'], ['laravel_session' => $id]);

    expect(getSessionCookieValue($next))->toBe($id);
});

test('only Twilio webhooks run on the session a ysk names', function () {
    $ysk = Str::random(40);

    $response = $this->call('GET', '/admin', ['ysk' => $ysk]);

    expect(getSessionCookieValue($response))->not->toBe($ysk)
        ->and(savedSession($ysk))->toBe([]);
});

test('a webhook holds the lock on its session until it is done', function () {
    $ysk = Str::random(40);
    $isFree = fn () => Cache::lock("session:{$ysk}", 5)->get(fn () => true);
    $freeDuringRequest = null;
    Route::middleware(['web', 'twilio.signature'])->get('/lock-probe', function () use ($isFree, &$freeDuringRequest) {
        $freeDuringRequest = $isFree();
        return 'ok';
    });

    $this->call('GET', '/lock-probe', ['ysk' => $ysk])->assertStatus(200);

    expect($freeDuringRequest)->toBeFalse()
        ->and($isFree())->toBeTrue();
});

test('a webhook that waited for the lock does not bring back what was removed meanwhile', function () {
    $ysk = Str::random(40);
    $handler = app('session.store')->getHandler();
    $handler->write($ysk, serialize(['call_state' => 'STARTED', 'removed' => 'old']));
    $lock = Cache::lock("session:{$ysk}", 60);
    $lock->get();
    // The webhook holding the lock removes the key and finishes while this one waits.
    $waited = false;
    Sleep::whenFakingSleep(function () use ($handler, $ysk, $lock, &$waited) {
        $waited = true;
        $handler->write($ysk, serialize(['call_state' => 'STARTED']));
        $lock->release();
    });

    $this->call('GET', '/gender-routing-response.php', ['Digits' => '2', 'ysk' => $ysk])->assertStatus(200);

    expect($waited)->toBeTrue()
        ->and(savedSession($ysk))->toHaveKey('Gender')->not->toHaveKey('removed');
});

test('a webhook that cannot get the lock still answers the call', function (array $config) {
    $ysk = Str::random(40);
    config($config);
    Cache::lock("session:{$ysk}", 60)->get();

    $this->call('GET', '/gender-routing-response.php', ['Digits' => '2', 'ysk' => $ysk])->assertStatus(200);

    expect(savedSession($ysk))->toHaveKey('Gender');
})->with([
    'another webhook holds it too long' => [['session.block_wait_seconds' => 0]],
    'the lock store is broken' => [['session.block_store' => 'no-such-store']],
]);

describe('overlapping webhooks', function () {
    beforeEach(function () {
        $this->storage = sys_get_temp_dir() . '/yap-overlap-' . Str::random(8);
        $this->ysk = Str::random(40);
        File::ensureDirectoryExists("{$this->storage}/framework/sessions");
        File::put("{$this->storage}/framework/sessions/{$this->ysk}", serialize(['call_state' => 'STARTED']));
    });

    afterEach(function () {
        File::deleteDirectory($this->storage);
    });

    /**
     * Put the caller alone in the helpline conference. Commits, so the webhook
     * processes can see it: RefreshDatabase then rebuilds the schema before the
     * next test.
     */
    function callerInConference(array $callHandling, array $volunteers): void
    {
        ScenarioSeeder::helpline(CALL_SERVICE_BODY, $callHandling, $volunteers);
        $twilio = new FakeTwilioStore();
        $twilio->saveCall(CALLER_SID, ['from' => '+17325551212', 'to' => '+12125551212']);
        $twilio->joinConference(CALL_CONFERENCE, CALLER_SID);
        DB::commit();
    }

    function webhook(string $path, array $params): WebhookProcess
    {
        return new WebhookProcess(test()->storage, $path, $params + [
            'CallSid' => CALLER_SID,
            'service_body_id' => CALL_SERVICE_BODY,
            'ysk' => test()->ysk,
        ]);
    }

    /**
     * Start $second while $first is still running with its session loaded, then
     * let them finish in that order. Without a lock $second has loaded the
     * session before $first saves it, and saves its old copy over the top.
     */
    function overlap(Closure $first, Closure $second): void
    {
        $first = $first();
        expect($first->loadsSessionWithin(20))->toBeTrue();
        $second = $second();
        $second->loadsSessionWithin(1.5);
        $first->finish();
        $second->finish();
    }

    $participantJoin = fn () => webhook('/helpline-dialer.php', [
        'StatusCallbackEvent' => 'participant-join',
        'SequenceNumber' => '1',
        'FriendlyName' => CALL_CONFERENCE,
        'Caller' => '+12125551212',
    ]);

    test('voicemail still texts the responders when its webhook overlaps the dialer', function () use ($participantJoin) {
        callerInConference([], [ScenarioSeeder::volunteer('Responder', '+15555550701', responder: true)]);

        overlap($participantJoin, fn () => webhook('/voicemail.php', ['caller_id' => '+12125551212', 'Caller' => '+17325551212']));

        $session = unserialize(
            File::get("{$this->storage}/framework/sessions/{$this->ysk}"),
            ['allowed_classes' => false],
        );
        expect($session)->toHaveKeys(['volunteer_routing_parameters', 'no_answer_max', 'master_callersid', 'ActiveVolunteer']);

        webhook('/voicemail-complete.php', [
            'caller_id' => '+12125551212',
            'caller_number' => '+17325551212',
            'RecordingUrl' => 'https://api.twilio.com/2010-04-01/Accounts/AC1/Recordings/RE1',
        ])->finish();

        $texts = (new FakeTwilioStore())->requests(resource: 'messages.create');
        expect(array_map(fn (array $text) => $text['data']['To'], $texts))->toBe(['+15555550701']);
    });

    test('blasted volunteers who ring out together still send the caller to voicemail', function () use ($participantJoin) {
        callerInConference(['call_strategy' => CycleAlgorithm::BLASTING], [
            ScenarioSeeder::volunteer('First', '+15555550701'),
            ScenarioSeeder::volunteer('Second', '+15555550702'),
        ]);
        $participantJoin()->finish();

        $ringsOut = fn (string $sid) => fn () => webhook('/helpline-dialer.php', ['noop' => '1', 'CallSid' => $sid, 'CallStatus' => 'no-answer']);
        overlap($ringsOut('CA-first'), $ringsOut('CA-second'));

        $redirects = array_filter(
            (new FakeTwilioStore())->requests(resource: 'calls.update'),
            fn (array $update) => str_contains($update['data']['Url'] ?? '', 'voicemail.php'),
        );
        expect($redirects)->toHaveCount(1);
    });
});
