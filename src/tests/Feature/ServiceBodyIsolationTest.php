<?php

use App\Constants\EventId;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Models\User;
use App\Services\RootServerService;
use App\Services\SettingsService;
use App\Structures\Group;
use App\Structures\RecordType;
use App\Structures\VolunteerData;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\FakeHttp;
use Tests\RootServerMocks;

/** A user with rights to service body 1053 only. */
function signInToOneServiceBody(): void
{
    FakeHttp::install();
    app()->instance(RootServerService::class, (new RootServerMocks())->getService());
    Sanctum::actingAs(User::factory()->create(['is_admin' => false, 'service_bodies' => '1053']));
}

function secretVolunteer(): VolunteerData
{
    $volunteer = new VolunteerData();
    $volunteer->volunteer_name = 'Secret Person';
    $volunteer->volunteer_phone_number = '(555) 111-2222';
    $volunteer->volunteer_enabled = true;
    $volunteer->volunteer_gender = '0';

    return $volunteer;
}

/** @param  string[]  $sharedWith */
function groupOf(int $serviceBodyId, array $sharedWith = []): int
{
    $group = new Group();
    $group->group_name = 'Night shift';
    $group->group_shared_service_bodies = $sharedWith;
    $id = ConfigData::createGroup($serviceBodyId, $group);
    ConfigData::createGroupVolunteers($serviceBodyId, $id, [secretVolunteer()]);

    return $id;
}

test("another service body's data is refused", function (string $uri) {
    signInToOneServiceBody();

    $this->get($uri . '=1060')->assertStatus(403);
})->with([
    '/api/v1/reports/cdr?service_body_id',
    '/api/v1/reports/metrics?service_body_id',
    '/api/v1/reports/mapmetrics?service_body_id',
    '/api/v1/reports/cdr?recurse=true&service_body_id',
    '/api/v1/volunteers/download?fmt=json&service_body_id',
    '/api/v1/volunteers/schedule?service_body_id',
    '/api/v1/groups?serviceBodyId',
    '/api/v1/volunteers?serviceBodyId',
    '/api/v1/callHandling?serviceBodyId',
]);

test("the user's own service body still works", function (string $uri) {
    signInToOneServiceBody();

    $this->get($uri . '=1053')->assertStatus(200);
})->with([
    '/api/v1/reports/cdr?service_body_id',
    '/api/v1/reports/metrics?service_body_id',
    '/api/v1/reports/mapmetrics?service_body_id',
    '/api/v1/volunteers/download?fmt=json&service_body_id',
    '/api/v1/volunteers/schedule?service_body_id',
    '/api/v1/groups?serviceBodyId',
    '/api/v1/volunteers?serviceBodyId',
    '/api/v1/callHandling?serviceBodyId',
]);

test("another service body's group cannot be changed", function () {
    signInToOneServiceBody();
    $id = groupOf(1060, ['1053']);
    $before = ConfigData::all()->toArray();

    $this->delete("/api/v1/groups/$id")->assertStatus(403);
    $this->call('PUT', "/api/v1/groups/$id", content: '{"group_name":"Mine"}')->assertStatus(403);
    $this->call('POST', '/api/v1/groups', ['serviceBodyId' => 1060], content: '{"group_name":"Mine"}')
        ->assertStatus(403);
    $this->call('POST', '/api/v1/groups/volunteers', ['groupId' => $id, 'serviceBodyId' => 1053], content: '[]')
        ->assertStatus(403);

    expect(ConfigData::all()->toArray())->toBe($before);
});

test("a group's volunteers are shown only to its owner and those it is shared with", function () {
    signInToOneServiceBody();

    $this->get('/api/v1/groups/volunteers?groupId=' . groupOf(1060))->assertStatus(403);
    $this->get('/api/v1/groups/volunteers?groupId=' . groupOf(1060, ['1053']))
        ->assertStatus(200)->assertSee('Secret Person');
    $this->get('/api/v1/groups/volunteers?groupId=' . groupOf(1053))
        ->assertStatus(200)->assertSee('Secret Person');
});

test('a group can be changed through its own service body', function () {
    signInToOneServiceBody();
    $id = groupOf(1053);

    $this->call('POST', '/api/v1/groups/volunteers', ['groupId' => $id, 'serviceBodyId' => 1053], content: '[]')
        ->assertStatus(200);
    $this->delete("/api/v1/groups/$id")->assertStatus(200);
});

test('a service body id never reaches the report query as SQL', function () {
    FakeHttp::install();
    app()->instance(RootServerService::class, (new RootServerMocks())->getService());
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->get('/api/v1/reports/cdr?date_range_start=2023-01-01&date_range_end=2023-01-02&service_body_id='
        . urlencode('1053) AND (SELECT 1 FROM no_such_table'))->assertStatus(200);
});

test('the map export covers every service body asked for', function () {
    FakeHttp::install();
    app()->instance(RootServerService::class, (new RootServerMocks())->getService());
    Sanctum::actingAs(User::factory()->admin()->create());
    foreach ([1053, 1060] as $serviceBodyId) {
        RecordEvent::generate(
            "CA$serviceBodyId",
            EventId::VOLUNTEER_SEARCH,
            '2023-01-01 20:00:00',
            $serviceBodyId,
            json_encode(['coordinates' => ['location' => "Place $serviceBodyId", 'latitude' => 1, 'longitude' => 2]]),
            RecordType::PHONE
        );
    }

    $csv = app(\App\Repositories\ReportsRepository::class)->getMapMetricByType(
        [1053, 1060],
        EventId::VOLUNTEER_SEARCH,
        '2023-01-01 00:00:00',
        '2023-01-02 00:00:00'
    );

    expect($csv)->toHaveCount(2);
});

/** @return string[] the URLs yap asked for while searching for meetings */
function urlsForMeetingSearch(string $query): array
{
    Http::fake([
        'maps.googleapis.com/*' => Http::response([
            'status' => 'OK', 'timeZoneId' => 'America/New_York', 'timeZoneName' => 'x',
            'dstOffset' => 0, 'rawOffset' => -18000,
        ]),
        '*' => Http::response('[]'),
    ]);
    foreach (['getMeetings', 'getServiceBodyCoverage'] as $endpoint) {
        test()->get("/bots/$endpoint?latitude=35.5&longitude=-78.6&$query");
    }

    return Http::recorded()->map(fn ($exchange) => $exchange[0]->url())->all();
}

test('a request cannot choose the server yap sends queries to', function (string $prefix) {
    $urls = urlsForMeetingSearch(
        "{$prefix}tomato_meeting_search=true&{$prefix}tomato_helpline_routing=true"
        . "&{$prefix}tomato_url=https://attacker.invalid"
    );

    expect(implode(' ', $urls))->toContain('aggregator.bmltenabled.org')->not->toContain('attacker.invalid');
})->with(['', 'override_']);

test('a custom query cannot contain a secret setting', function (string $name) {
    $settings = new SettingsService();
    $settings->set($name, 'SECRETVALUE');
    app()->instance(SettingsService::class, $settings);

    $urls = urlsForMeetingSearch(
        'custom_query=' . urlencode('&probe={SETTING_' . strtoupper($name) . '}&lat_val={LATITUDE}')
    );

    expect(implode(' ', $urls))->toContain('&probe=&lat_val=35.5')->not->toContain('SECRETVALUE');
})->with(['twilio_auth_token', 'mysql_password']);

test('a custom query can contain an ordinary setting', function () {
    $urls = urlsForMeetingSearch('service_body_id=1053&custom_query=' . urlencode('&svc={SETTING_SERVICE_BODY_ID}'));

    expect(implode(' ', $urls))->toContain('&svc=1053');
});
