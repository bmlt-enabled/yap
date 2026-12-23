<?php

use App\Constants\EventId;
use App\Constants\EventStatusId;
use App\Http\Controllers\MediaController;
use App\Models\EventStatus;
use App\Models\Record;
use App\Models\RecordEvent;
use App\Models\User;
use App\Repositories\VoicemailRepository;
use App\Services\RecordingCredentialsService;
use App\Services\TwilioService;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\FakeHttp;
use Twilio\Exceptions\RestException;

// Service body rights resolve against the BMLT service body list.
beforeEach(function () {
    FakeHttp::install();
});

function insertVoicemailEvent(
    string $callsid,
    int $serviceBodyId = 44,
    ?string $recordingSid = 'RE0123456789abcdef0123456789abcdef',
    bool $withRecord = false,
    ?string $url = null
): void {
    if ($url === null && $recordingSid !== null) {
        $url = 'https://api.twilio.com/2010-04-01/Accounts/AC222a79bf52fdc8c3cf463b2846582b83/Recordings/' . $recordingSid;
    }
    RecordEvent::generate(
        $callsid,
        EventId::VOICEMAIL,
        Carbon::now(),
        $serviceBodyId,
        json_encode(['url' => $url]),
        null
    );
    if ($withRecord) {
        Record::generate(
            $callsid,
            Carbon::now(),
            Carbon::now(),
            '+15551110000',
            '+15552220000',
            '',
            5,
            1
        );
    }
}

function mockRecordingDeletes(array $results): void
{
    $client = Mockery::mock(\Twilio\Rest\Client::class);
    foreach ($results as $sid => $status) {
        $context = Mockery::mock();
        if ($status === 404 || $status === 500) {
            $context->shouldReceive('delete')->once()->andThrow(
                new RestException('[HTTP ' . $status . ']', $status, $status)
            );
        } else {
            $context->shouldReceive('delete')->once()->andReturn(true);
        }
        $client->shouldReceive('recordings')->once()->with($sid)->andReturn($context);
    }
    $twilio = Mockery::mock(TwilioService::class)->makePartial();
    $twilio->shouldReceive('clientFor')->andReturn($client);
    app()->instance(TwilioService::class, $twilio);
}

function actAsVoicemailAdmin(): void
{
    Sanctum::actingAs(User::factory()->admin()->create());
}

test('voicemail list uses the event callsid when there is no call record', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA11111111111111111111111111111111';
    insertVoicemailEvent($callsid);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('data.0.callsid', $callsid)
        ->assertJsonPath('data.0.from_number', null)
        ->assertJsonPath('data.0.to_number', null)
        ->assertJsonPath('data.0.pin', null);
});

test('voicemail list keeps caller fields when a call record exists', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA22222222222222222222222222222222';
    insertVoicemailEvent($callsid, 44, 'RE0123456789abcdef0123456789abcdef', true);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('data.0.callsid', $callsid)
        ->assertJsonPath('data.0.from_number', '+15551110000')
        ->assertJsonPath('data.0.to_number', '+15552220000');
});

test('voicemail list returns a signed media proxy url for playback', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA33333333333333333333333333333333';
    insertVoicemailEvent($callsid);
    $twilioUrl = 'https://api.twilio.com/2010-04-01/Accounts/AC222a79bf52fdc8c3cf463b2846582b83/Recordings/RE0123456789abcdef0123456789abcdef';

    $recordingUrl = $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->json('data.0.recording_url');

    // Twilio media needs Basic Auth, so the SPA gets the /media proxy, never the raw URL.
    expect($recordingUrl)->toBe(MediaController::proxyUrl($twilioUrl, RecordingCredentialsService::CONFIG));
    expect(parse_url($recordingUrl, PHP_URL_PATH))->toBe('/media');
    parse_str(parse_url($recordingUrl, PHP_URL_QUERY), $query);
    expect($query['recording'])->toBe($twilioUrl);
    expect($query)->toHaveKey('signature');
});

test('voicemail list has no recording url when the meta has none', function () {
    actAsVoicemailAdmin();
    insertVoicemailEvent('CA44444444444444444444444444444444', 44, null);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('data.0.recording_url', null);
});

test('recording is taken from the voicemail meta url', function () {
    $sid = 'RE0123456789abcdef0123456789abcdef';
    $meta = json_encode([
        'url' => 'https://api.twilio.com/2010-04-01/Accounts/ACxx/Recordings/' . $sid,
    ]);

    expect(VoicemailRepository::recordingFromMeta($meta))->toBe(['account' => 'ACxx', 'recording' => $sid]);
    expect(VoicemailRepository::recordingFromMeta(json_encode(['url' => null])))->toBeNull();
    expect(fn () => VoicemailRepository::recordingFromMeta(json_encode(['url' => 'https://example.com/nope'])))
        ->toThrow(RuntimeException::class);
});

test('deleting a voicemail with no call record removes the Twilio recording and hides the row', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA33333333333333333333333333333333';
    $recordingSid = 'REaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    insertVoicemailEvent(
        $callsid,
        44,
        $recordingSid,
        false,
        'https://api.twilio.com/2010-04-01/Accounts/ACxx/Recordings/' . $recordingSid
    );
    mockRecordingDeletes([$recordingSid => 200]);

    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')
        ->assertOk()
        ->assertJson(['message' => 'Voicemail recording permanently deleted from Twilio']);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data');
    $status = EventStatus::where('callsid', $callsid)->first();
    expect($status->event_id)->toBe(EventId::VOICEMAIL);
    expect((int) $status->status)->toBe(EventStatusId::VOICEMAIL_RECORDING_DELETED);
});

test('deleting a voicemail that has a call record still removes the Twilio recording', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA44444444444444444444444444444444';
    $recordingSid = 'REbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    insertVoicemailEvent($callsid, 44, $recordingSid, true);
    mockRecordingDeletes([$recordingSid => 200]);

    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')->assertOk();

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('a Twilio 404 is treated as a successful voicemail delete', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA55555555555555555555555555555555';
    $recordingSid = 'REcccccccccccccccccccccccccccccccc';
    insertVoicemailEvent($callsid, 44, $recordingSid);
    mockRecordingDeletes([$recordingSid => 404]);

    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')->assertOk();

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('a Twilio error leaves the voicemail in the list', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA66666666666666666666666666666666';
    $recordingSid = 'REdddddddddddddddddddddddddddddddd';
    insertVoicemailEvent($callsid, 44, $recordingSid);
    mockRecordingDeletes([$recordingSid => 500]);

    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')
        ->assertStatus(502);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('data.0.callsid', $callsid);
    expect(EventStatus::where('callsid', $callsid)->count())->toBe(0);
});

test('an unreadable recording url does not hide the voicemail', function () {
    actAsVoicemailAdmin();
    $callsid = 'CA77777777777777777777777777777777';
    insertVoicemailEvent($callsid, 44, null, false, 'https://example.com/not-a-recording');
    $twilio = Mockery::mock(TwilioService::class);
    $twilio->shouldReceive('deleteRecording')->never();
    app()->instance(TwilioService::class, $twilio);

    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')
        ->assertStatus(422);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertJsonPath('data.0.callsid', $callsid);
});

test('delete is rejected when the service body is not authorized', function () {
    Sanctum::actingAs(User::factory()->create());
    $callsid = 'CA88888888888888888888888888888888';
    insertVoicemailEvent($callsid, 44, 'REeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee');
    $twilio = Mockery::mock(TwilioService::class);
    $twilio->shouldReceive('deleteRecording')->never();
    app()->instance(TwilioService::class, $twilio);

    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')
        ->assertStatus(403);

    expect(EventStatus::where('callsid', $callsid)->count())->toBe(0);
});

test('bulk delete removes each selected voicemail recording', function () {
    actAsVoicemailAdmin();
    $first = 'CA99999999999999999999999999999991';
    $second = 'CA99999999999999999999999999999992';
    $firstRecording = 'REffffffffffffffffffffffffffffffff';
    $secondRecording = 'RE00000000000000000000000000000000';
    insertVoicemailEvent($first, 44, $firstRecording);
    insertVoicemailEvent($second, 44, $secondRecording, true);
    mockRecordingDeletes([
        $firstRecording => 200,
        $secondRecording => 200,
    ]);

    $this->postJson('/api/v1/voicemail/delete?serviceBodyId=44', [
        'callsids' => [$first, $second],
    ])->assertOk()->assertJson([
        'deleted' => [$first, $second],
        'failed' => [],
    ]);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('bulk delete reports a Twilio failure without hiding that voicemail', function () {
    actAsVoicemailAdmin();
    $first = 'CAaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1';
    $second = 'CAaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2';
    $firstRecording = 'RE11111111111111111111111111111111';
    $secondRecording = 'RE22222222222222222222222222222222';
    insertVoicemailEvent($first, 44, $firstRecording);
    insertVoicemailEvent($second, 44, $secondRecording);
    mockRecordingDeletes([
        $firstRecording => 200,
        $secondRecording => 500,
    ]);

    $this->postJson('/api/v1/voicemail/delete?serviceBodyId=44', [
        'callsids' => [$first, $second],
    ])->assertOk()->assertJson([
        'deleted' => [$first],
        'failed' => [[
            'callsid' => $second,
            'message' => 'Could not delete the Twilio recording',
        ]],
    ]);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.callsid', $second);
});

test('bulk delete does not remove a voicemail from another service body', function () {
    actAsVoicemailAdmin();
    $allowed = 'CAbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb1';
    $blocked = 'CAbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2';
    $allowedRecording = 'RE33333333333333333333333333333333';
    insertVoicemailEvent($allowed, 44, $allowedRecording);
    insertVoicemailEvent($blocked, 55, 'RE44444444444444444444444444444444');
    mockRecordingDeletes([$allowedRecording => 200]);

    $this->postJson('/api/v1/voicemail/delete?serviceBodyId=44', [
        'callsids' => [$allowed, $blocked],
    ])->assertOk()->assertJson([
        'deleted' => [$allowed],
        'failed' => [[
            'callsid' => $blocked,
            'message' => 'Voicemail not found',
        ]],
    ]);

    Sanctum::actingAs(User::factory()->admin()->create());
    $this->getJson('/api/v1/voicemail?serviceBodyId=55')
        ->assertOk()
        ->assertJsonPath('data.0.callsid', $blocked);
});

test('voicemail undelete restores hidden voicemails and leaves other status rows', function () {
    $callsid = 'CAccccccccccccccccccccccccccccccc1';
    insertVoicemailEvent($callsid);
    EventStatus::create([
        'callsid' => $callsid,
        'event_id' => EventId::VOICEMAIL,
        'status' => EventStatusId::VOICEMAIL_DELETED,
    ]);
    EventStatus::create([
        'callsid' => 'CAother',
        'event_id' => EventId::VOLUNTEER_SEARCH,
        'status' => EventStatusId::VOICEMAIL_DELETED,
    ]);

    actAsVoicemailAdmin();
    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->artisan('yap:voicemail-undelete', ['--force' => true])->assertSuccessful();

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.callsid', $callsid);
    expect(EventStatus::where('event_id', EventId::VOICEMAIL)->count())->toBe(0);
    expect(EventStatus::where('event_id', EventId::VOLUNTEER_SEARCH)->count())->toBe(1);
});

test('voicemail undelete prompts before restoring', function () {
    $callsid = 'CAddddddddddddddddddddddddddddddd1';
    insertVoicemailEvent($callsid);
    EventStatus::create([
        'callsid' => $callsid,
        'event_id' => EventId::VOICEMAIL,
        'status' => EventStatusId::VOICEMAIL_DELETED,
    ]);

    $this->artisan('yap:voicemail-undelete')
        ->expectsConfirmation('Restore 1 hidden voicemail(s) to the admin list?', 'no')
        ->assertSuccessful();

    actAsVoicemailAdmin();
    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

function hideVoicemail(string $callsid, int $status = EventStatusId::VOICEMAIL_DELETED): void
{
    EventStatus::create([
        'callsid' => $callsid,
        'event_id' => EventId::VOICEMAIL,
        'status' => $status,
    ]);
}

test('voicemail list counts the voicemails that are only hidden', function () {
    actAsVoicemailAdmin();
    $visible = 'CAeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee1';
    $hidden = 'CAeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee2';
    $recordingDeleted = 'CAeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee3';
    $otherBody = 'CAeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee4';
    insertVoicemailEvent($visible);
    insertVoicemailEvent($hidden);
    insertVoicemailEvent($recordingDeleted);
    insertVoicemailEvent($otherBody, 55);
    hideVoicemail($hidden);
    hideVoicemail($recordingDeleted, EventStatusId::VOICEMAIL_RECORDING_DELETED);
    hideVoicemail($otherBody);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.callsid', $visible)
        ->assertJsonPath('hidden_count', 1);
});

test('restore puts back only this service body\'s hidden voicemails', function () {
    actAsVoicemailAdmin();
    $hidden = 'CAffffffffffffffffffffffffffffff1';
    $hiddenNoRecord = 'CAffffffffffffffffffffffffffffff2';
    $recordingDeleted = 'CAffffffffffffffffffffffffffffff3';
    $otherBody = 'CAffffffffffffffffffffffffffffff4';
    insertVoicemailEvent($hidden, 44, 'REffffffffffffffffffffffffffffff01', true);
    insertVoicemailEvent($hiddenNoRecord, 44, 'REffffffffffffffffffffffffffffff02');
    insertVoicemailEvent($recordingDeleted);
    insertVoicemailEvent($otherBody, 55);
    hideVoicemail($hidden);
    hideVoicemail($hiddenNoRecord);
    hideVoicemail($recordingDeleted, EventStatusId::VOICEMAIL_RECORDING_DELETED);
    hideVoicemail($otherBody);
    EventStatus::create([
        'callsid' => $hidden,
        'event_id' => EventId::VOLUNTEER_SEARCH,
        'status' => EventStatusId::VOICEMAIL_DELETED,
    ]);

    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=44')
        ->assertOk()
        ->assertExactJson(['restored' => 2]);

    $response = $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('hidden_count', 0);
    expect(collect($response->json('data'))->pluck('callsid')->sort()->values()->all())
        ->toBe([$hidden, $hiddenNoRecord]);

    expect(EventStatus::where('callsid', $recordingDeleted)->value('status'))
        ->toEqual(EventStatusId::VOICEMAIL_RECORDING_DELETED);
    expect(EventStatus::where('callsid', $otherBody)->value('status'))
        ->toEqual(EventStatusId::VOICEMAIL_DELETED);
    expect(EventStatus::where('callsid', $hidden)->where('event_id', EventId::VOLUNTEER_SEARCH)->count())
        ->toBe(1);

    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=44')
        ->assertOk()
        ->assertExactJson(['restored' => 0]);
});

test('restore handles more hidden voicemails than fit in one chunk', function () {
    actAsVoicemailAdmin();
    $now = Carbon::now();
    $events = [];
    $statuses = [];
    // More than the repository's 500-callsid chunk, so restore spans chunks.
    for ($i = 0; $i < 1203; $i++) {
        $callsid = sprintf('CAmm%030d', $i);
        $events[] = [
            'callsid' => $callsid,
            'event_time' => $now,
            'event_id' => EventId::VOICEMAIL,
            'service_body_id' => 44,
            'meta' => json_encode(['url' => null]),
        ];
        // Every third one stays visible.
        if ($i % 3 !== 0) {
            $statuses[] = [
                'callsid' => $callsid,
                'event_id' => EventId::VOICEMAIL,
                'status' => EventStatusId::VOICEMAIL_DELETED,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }
    foreach (array_chunk($events, 200) as $chunk) {
        RecordEvent::insert($chunk);
    }
    foreach (array_chunk($statuses, 200) as $chunk) {
        EventStatus::insert($chunk);
    }
    // A duplicate voicemail event for a hidden call is counted once.
    insertVoicemailEvent(sprintf('CAmm%030d', 1));
    // Another service body's hidden voicemail stays hidden.
    $otherBody = 'CAmmmmmmmmmmmmmmmmmmmmmmmmmmmmmm9';
    insertVoicemailEvent($otherBody, 55);
    hideVoicemail($otherBody);

    expect((new VoicemailRepository())->hiddenCount(44))->toBe(802);
    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('hidden_count', 802);

    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=44')
        ->assertOk()
        ->assertExactJson(['restored' => 802]);

    expect((new VoicemailRepository())->hiddenCount(44))->toBe(0);
    expect(EventStatus::where('event_id', EventId::VOICEMAIL)->count())->toBe(1);
    expect((int) EventStatus::where('callsid', $otherBody)->value('status'))
        ->toBe(EventStatusId::VOICEMAIL_DELETED);
});

test('a restored voicemail can be deleted for real', function () {
    actAsVoicemailAdmin();
    $callsid = 'CAffffffffffffffffffffffffffffff5';
    $recordingSid = 'REffffffffffffffffffffffffffffff05';
    insertVoicemailEvent($callsid, 44, $recordingSid);
    hideVoicemail($callsid);

    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=44')
        ->assertOk()
        ->assertExactJson(['restored' => 1]);

    mockRecordingDeletes([$recordingSid => 200]);
    $this->deleteJson('/api/v1/voicemail/' . $callsid . '?serviceBodyId=44')->assertOk();

    // Deleted for real now, so it no longer counts as hidden.
    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('hidden_count', 0);
});

test('restore is rejected when the service body is not authorized', function () {
    Sanctum::actingAs(User::factory()->create());
    $callsid = 'CAffffffffffffffffffffffffffffff6';
    insertVoicemailEvent($callsid);
    hideVoicemail($callsid);

    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=44')
        ->assertStatus(403);

    expect(EventStatus::where('callsid', $callsid)->count())->toBe(1);
});

test('restore requires a valid service body id', function () {
    actAsVoicemailAdmin();

    $this->postJson('/api/v1/voicemail/restore')->assertStatus(400);
    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=abc')->assertStatus(400);
});
