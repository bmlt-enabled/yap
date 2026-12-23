<?php

use App\Constants\CallRole;
use App\Constants\EventId;
use App\Models\ConferenceParticipant;
use App\Models\Record;
use App\Models\RecordEvent;
use App\Models\User;
use App\Services\RootServerService;
use App\Services\SettingsService;
use App\Structures\RecordType;
use Laravel\Sanctum\Sanctum;
use Tests\FakeHttp;
use Tests\RootServerMocks;

beforeEach(function () {
    FakeHttp::install();
    $this->rootServerMocks = new RootServerMocks();

    $this->id = "200";
    $this->serviceBodyId = "44";
    $this->parentServiceBodyId = "43";
    $this->settings = new SettingsService();
});


test('get cdr no auth', function () {
    $response = $this->call('GET', '/api/v1/reports/cdr', [
        "service_body_id" => '',
        "date_range_start" => '',
        "date_range_end" => '',
    ]);
    $response
        ->assertHeader("Location", "http://localhost/api/v1/login")
        ->assertHeader("Content-Type", "text/html; charset=utf-8")
        ->assertStatus(302);
});

test('validate sample cdr phone', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    ;
    app()->instance(RootServerService::class, $this->rootServerMocks->getService());

    $callSid = "abc123";
    $service_body_id = 44;
    $date_range_start = "2023-01-01T00:00:00";
    $date_range_end = "2023-01-07 23:59:59";
    $start_time = "2023-01-01 20:43:56";
    $end_time = "2023-01-01 20:45:00";
    $duration = 22;
    $from_number = "+15555555555";
    $to_number = "+18331112222";

    ConferenceParticipant::generate("conf123", $callSid, "fake_conference", CallRole::CALLER);
    RecordEvent::generate(
        $callSid,
        EventId::VOICEMAIL,
        "2023-01-01 20:44:53",
        $service_body_id,
        json_encode(["url"=>"fake.mp3"]),
        RecordType::PHONE
    );
    Record::generate($callSid, $start_time, $end_time, $from_number, $to_number, "", $duration, RecordType::PHONE);
    $id = Record::where('callsid', $callSid)->sole()->id;

    $response = $this->call('GET', '/api/v1/reports/cdr', [
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
    ]);
    $sample_call_event = ([[
        "event_id"=>EventId::VOICEMAIL,
        "event_time"=>"2023-01-01 20:44:53Z",
        "service_body_id"=>$service_body_id,
        "meta"=>[
            "url"=>"fake.mp3"
        ]
    ]]);
    $sample_call_event[0]['parent_callsid'] = $callSid;
    $sample_call_event[0]['event_name'] = EventId::getEventById($sample_call_event[0]['event_id']);
    $sample_call_event[0]['meta'] = json_encode($sample_call_event[0]['meta']);
    $response
        ->assertJson([
            "data" => [[
                "call_events" => $sample_call_event,
                "start_time" => sprintf("%sZ", $start_time),
                "end_time" => sprintf("%sZ", $end_time),
                "id" => $id,
                "duration" => $duration,
                "from_number" => $from_number,
                "to_number" => $to_number,
                "callsid" => $callSid,
                "service_body_id" => $service_body_id,
                "type" => RecordType::PHONE,
                "type_name" => RecordType::getTypeById(RecordType::PHONE),
            ]],
            "last_page" => 1
        ])
        ->assertHeader("Content-Type", "application/json")
        ->assertStatus(200);
});

test('validate sample cdr sms', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    ;
    app()->instance(RootServerService::class, $this->rootServerMocks->getService());
    $service_body_id = 44;
    $date_range_start = "2023-01-01 000:00:00";
    $date_range_end = "2023-01-07 23:59:59";
    $start_time = "2023-01-01 20:43:56";
    $end_time = "2023-01-01 20:45:00";
    $duration = 22;
    $from_number = "+15555555555";
    $to_number = "+18331112222";
    $callSid = "abc123";
    $sample_call_event = ([[
        "event_id"=>EventId::VOICEMAIL,
        "event_time"=>"2023-01-01 20:44:53Z",
        "service_body_id"=>$service_body_id,
        "meta"=>[
            "url"=>"fake.mp3"
        ]
    ]]);

    ConferenceParticipant::generate("conf123", $callSid, "fake_conference", CallRole::CALLER);
    RecordEvent::generate(
        $callSid,
        EventId::VOICEMAIL,
        "2023-01-01 20:44:53",
        $service_body_id,
        json_encode(["url"=>"fake.mp3"]),
        RecordType::SMS
    );
    Record::generate($callSid, $start_time, $end_time, $from_number, $to_number, "", $duration, RecordType::SMS);
    $id = Record::where('callsid', $callSid)->sole()->id;

    $response = $this->call('GET', '/api/v1/reports/cdr', [
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
    ]);
    $sample_call_event[0]['parent_callsid'] = $callSid;
    $sample_call_event[0]['event_name'] = EventId::getEventById($sample_call_event[0]['event_id']);
    $sample_call_event[0]['meta'] = json_encode($sample_call_event[0]['meta']);
    $response
        ->assertJson([
            "data" => [[
                "call_events" => $sample_call_event,
                "start_time" => sprintf("%sZ", $start_time),
                "end_time" => sprintf("%sZ", $end_time),
                "id" => $id,
                "duration" => $duration,
                "from_number" => $from_number,
                "to_number" => $to_number,
                "callsid" => $callSid,
                "service_body_id" => $service_body_id,
                "type" => RecordType::SMS,
                "type_name" => RecordType::getTypeById(RecordType::SMS),
            ]],
            "last_page" => 1
        ])
        ->assertHeader("Content-Type", "application/json")
        ->assertStatus(200);
});

test('validate sample cdr sms with caller consent event', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    ;
    app()->instance(RootServerService::class, $this->rootServerMocks->getService());
    $service_body_id = 44;
    $date_range_start = "2023-01-01 000:00:00";
    $date_range_end = "2023-01-07 23:59:59";
    $start_time = "2023-01-01 20:43:56";
    $end_time = "2023-01-01 20:45:00";
    $duration = 22;
    $from_number = "+15555555555";
    $to_number = "+18331112222";
    $callSid = "abc123";
    $locationMeta = json_encode([[
        "gather"=>"23510",
        "coordinates"=>[
            "location"=>"Norfolk, VA 23510, USA",
            "latitude"=>36.8488728,
            "longitude"=>-76.291355,
        ]
    ]]);
    $sample_call_event = ([[
        "event_id"=>EventId::MEETING_SEARCH_LOCATION_GATHERED,
        "event_time"=>"2023-01-01 20:44:53Z",
        "service_body_id"=>$service_body_id,
        "meta"=>$locationMeta,
    ]]);

    ConferenceParticipant::generate("conf123", $callSid, "fake_conference", CallRole::CALLER);
    RecordEvent::generate(
        $callSid,
        EventId::MEETING_SEARCH_LOCATION_GATHERED,
        "2023-01-01 20:44:53",
        $service_body_id,
        $locationMeta,
        RecordType::SMS
    );
    Record::generate($callSid, $start_time, $end_time, $from_number, $to_number, "", $duration, RecordType::SMS);
    $id = Record::where('callsid', $callSid)->sole()->id;

    $response = $this->call('GET', '/api/v1/reports/cdr', [
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
    ]);
    $sample_call_event[0]['parent_callsid'] = $callSid;
    $sample_call_event[0]['event_name'] = "Caller Consented to Receive SMS; Meeting Search Location Gathered";
    $sample_call_event[0]['meta'] = $sample_call_event[0]['meta'];
    $response
        ->assertJson([
            "data" => [[
                "call_events" => $sample_call_event,
                "start_time" => sprintf("%sZ", $start_time),
                "end_time" => sprintf("%sZ", $end_time),
                "id" => $id,
                "duration" => $duration,
                "from_number" => $from_number,
                "to_number" => $to_number,
                "callsid" => $callSid,
                "service_body_id" => $service_body_id,
                "type" => RecordType::SMS,
                "type_name" => RecordType::getTypeById(RecordType::SMS),
            ]],
            "last_page" => 1
        ])
        ->assertHeader("Content-Type", "application/json")
        ->assertStatus(200);
});

test('validate sample map metrics', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    ;
    app()->instance(RootServerService::class, $this->rootServerMocks->getService());
    $service_body_id = "44";
    $date_range_start = $this->settings->getCurrentTime();
    $date_range_end = date('Y-m-d H:i:s', strtotime($this->settings->getCurrentTime() . ' + 30 seconds'));
    $meta_sample = [
        "gather"=>"Raleigh, NC",
        "coordinates"=>[
            "location"=>"Raleigh, NC, USA",
            "latitude"=>35.7795897,
            "longitude"=>-78.638178,
        ]
    ];

    RecordEvent::generate(
        "dude",
        EventId::VOLUNTEER_SEARCH,
        gmdate("Y-m-d H:i:s"),
        $service_body_id,
        json_encode($meta_sample),
        RecordType::PHONE
    );

    $response = $this->call('GET', '/api/v1/reports/mapmetrics', [
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
        "event_id" => EventId::VOLUNTEER_SEARCH
    ]);
    $expectedContent = sprintf(
        '[{"event_id":%s,"meta":"{\"gather\":\"%s\",\"coordinates\":{\"location\":\"%s\",\"latitude\":%s,\"longitude\":%s}}"}]',
        EventId::VOLUNTEER_SEARCH,
        $meta_sample['gather'],
        $meta_sample['coordinates']['location'],
        $meta_sample['coordinates']['latitude'],
        $meta_sample['coordinates']['longitude'],
    );
    $response
        ->assertContent($expectedContent)
        ->assertHeader("Content-Type", "application/json")
        ->assertStatus(200);
});

test('validate sample map metrics poi csv', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    ;

    $service_body_id = "44";
    $date_range_start = $this->settings->getCurrentTime();
    $date_range_end = date('Y-m-d H:i:s', strtotime($this->settings->getCurrentTime() . ' + 30 seconds'));
    $meta_sample = [
        "gather"=>"Raleigh, NC",
        "coordinates"=>[
            "location"=>"Raleigh, NC, USA",
            "latitude"=>35.7795897,
            "longitude"=>-78.638178,
        ]
    ];

    RecordEvent::generate(
        "dude",
        EventId::VOLUNTEER_SEARCH,
        gmdate("Y-m-d H:i:s"),
        $service_body_id,
        json_encode($meta_sample),
        RecordType::PHONE
    );

    $response = $this->call('GET', '/api/v1/reports/mapmetrics', [
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
        "format" => "csv",
        "event_id" => EventId::VOLUNTEER_SEARCH
    ]);
    $expectedContent = sprintf(
        "lat,lon,name,desc\n%s,%s,\"%s\",\"%s\"\n",
        $meta_sample['coordinates']['latitude'],
        $meta_sample['coordinates']['longitude'],
        $meta_sample['coordinates']['location'],
        EventId::VOLUNTEER_SEARCH
    );
    $response
        ->assertContent($expectedContent)
        ->assertHeader("Content-Type", "text/plain; charset=utf-8")
        ->assertHeader("Content-Disposition", "attachment; filename=\"volunteers-map-metrics.csv\"")
        ->assertHeader("Content-Length", strlen($expectedContent))
        ->assertStatus(200);
});

test('map metrics skip events without coordinates', function (?string $format) {
    // HelplineController (and 4.5.x before it) stores "coordinates": null when
    // it has none for the gathered address; those events have nothing to map
    // and must not turn the whole report into a 500 (#1684).
    Sanctum::actingAs(User::factory()->admin()->create());
    app()->instance(RootServerService::class, $this->rootServerMocks->getService());
    $service_body_id = "44";
    $date_range_start = $this->settings->getCurrentTime();
    $date_range_end = date('Y-m-d H:i:s', strtotime($this->settings->getCurrentTime() . ' + 30 seconds'));
    $located = [
        "gather" => "Raleigh, NC",
        "coordinates" => ["location" => "Raleigh, NC, USA", "latitude" => 35.7795897, "longitude" => -78.638178],
    ];
    foreach ([
        $located,
        ["gather" => "somewhere", "coordinates" => null],
        ["gather" => "somewhere else"],
        ["gather" => "nowhere", "coordinates" => ["location" => null]],
    ] as $i => $meta) {
        RecordEvent::generate(
            "map-$i",
            EventId::VOLUNTEER_SEARCH,
            gmdate("Y-m-d H:i:s"),
            $service_body_id,
            json_encode($meta),
            RecordType::PHONE
        );
    }

    $response = $this->call('GET', '/api/v1/reports/mapmetrics', array_filter([
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
        "format" => $format,
        "event_id" => EventId::VOLUNTEER_SEARCH,
    ]));

    $response->assertStatus(200);
    if ($format === 'csv') {
        $response->assertContent(sprintf(
            "lat,lon,name,desc\n%s,%s,\"%s\",\"%s\"\n",
            $located['coordinates']['latitude'],
            $located['coordinates']['longitude'],
            $located['coordinates']['location'],
            EventId::VOLUNTEER_SEARCH
        ));
    } else {
        expect($response->json())->toHaveCount(1)
            ->and(json_decode($response->json('0.meta'), true))->toBe($located);
    }
})->with(['json' => [null], 'csv' => ['csv']]);

test('validate sample metrics', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    ;
    $service_body_id = 1053;
    $date_range_start = "2023-01-03 00:00:00";
    $date_range_end = "2023-01-03 23:59:59";

    $summarySample = [
        ["event_id"=>EventId::VOLUNTEER_SEARCH, "counts"=>1],
        ["event_id"=>EventId::VOLUNTEER_IN_CONFERENCE, "counts"=>1],
        ["event_id"=>EventId::MEETING_SEARCH_SMS, "counts"=>1]];

    RecordEvent::generate(
        "abc123",
        EventId::VOLUNTEER_SEARCH,
        "2023-01-03",
        $service_body_id,
        "",
        RecordType::PHONE
    );

    RecordEvent::generate(
        "abc123",
        EventId::VOLUNTEER_IN_CONFERENCE,
        "2023-01-03",
        $service_body_id,
        "",
        RecordType::PHONE
    );

    RecordEvent::generate(
        "abc123",
        EventId::MEETING_SEARCH_SMS,
        "2023-01-03",
        $service_body_id,
        "",
        RecordType::SMS
    );

    RecordEvent::generate(
        "def456",
        EventId::VOLUNTEER_NOANSWER,
        "2023-01-03",
        $service_body_id,
        "{\"to_number\":\"+19103818003\"}",
        RecordType::PHONE
    );
    ConferenceParticipant::generate("abc123", "def456", "fake_conference", CallRole::CALLER);

    $callsSample = [[
        "service_body_id"=>$service_body_id,
        "conferencesid"=>"abc123",
        "answered_count"=>"0",
        "missed_count"=>"1"
    ]];

    $volunteersSample = [[
        "service_body_id"=>$service_body_id,
        "meta"=> "{\"to_number\":\"+19103818003\"}",
        "answered_count"=>"0",
        "missed_count"=>"1"
    ]];

    $response = $this->call('GET', '/api/v1/reports/metrics', [
        "service_body_id" => $service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end
    ]);

    $metricsCollection = [
        "metrics"=>[
            ["timestamp" => "2023-01-03", "counts" => 1, "service_body_id" => $service_body_id,
                "data" => "{\"searchType\":\"1\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"2\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"3\"}"],
            ["timestamp" => "2023-01-03", "counts" => 1, "service_body_id" => $service_body_id,
                "data" => "{\"searchType\":\"19\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"20\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"21\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"23\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"24\"}"],
        ],
        "volunteers"=>$volunteersSample,
        "summary"=>$summarySample,
        "calls"=>$callsSample
    ];

    $response
        ->assertExactJson($metricsCollection)
        ->assertHeader("Content-Type", "application/json")
        ->assertStatus(200);
});

test('validate sample metrics for with recurse', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $parent_service_body_id = 1052;
    $service_body_id = 1053;
    $date_range_start = "2023-01-03 00:00:00";
    $date_range_end = "2023-01-03 23:59:59";

    $summarySample = [
        ["event_id"=>EventId::VOLUNTEER_SEARCH, "counts"=>1],
        ["event_id"=>EventId::VOLUNTEER_IN_CONFERENCE, "counts"=>1],
        ["event_id"=>EventId::MEETING_SEARCH_SMS, "counts"=>1]];

    RecordEvent::generate(
        "abc123",
        EventId::VOLUNTEER_SEARCH,
        "2023-01-03",
        $service_body_id,
        "",
        RecordType::PHONE
    );

    RecordEvent::generate(
        "abc123",
        EventId::VOLUNTEER_IN_CONFERENCE,
        "2023-01-03",
        $service_body_id,
        "",
        RecordType::PHONE
    );

    RecordEvent::generate(
        "abc123",
        EventId::MEETING_SEARCH_SMS,
        "2023-01-03",
        $service_body_id,
        "",
        RecordType::SMS
    );

    RecordEvent::generate(
        "def456",
        EventId::VOLUNTEER_NOANSWER,
        "2023-01-03",
        $service_body_id,
        "{\"to_number\":\"+19103818003\"}",
        RecordType::PHONE
    );
    ConferenceParticipant::generate("abc123", "def456", "fake_conference", CallRole::CALLER);

    $callsSample = [[
        "service_body_id"=>$service_body_id,
        "conferencesid"=>"abc123",
        "answered_count"=>"0",
        "missed_count"=>"1"
    ]];

    $volunteersSample = [[
        "service_body_id"=>$service_body_id,
        "meta"=> "{\"to_number\":\"+19103818003\"}",
        "answered_count"=>"0",
        "missed_count"=>"1"
    ]];

    $response = $this->call('GET', '/api/v1/reports/metrics', [
        "service_body_id" => $parent_service_body_id,
        "date_range_start" => $date_range_start,
        "date_range_end" => $date_range_end,
        "recurse" => true
    ]);

    $metricsCollection = [
        "metrics"=>[
            ["timestamp" => "2023-01-03", "counts" => 1, "service_body_id" => $service_body_id,
                "data" => "{\"searchType\":\"1\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"2\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"3\"}"],
            ["timestamp" => "2023-01-03", "counts" => 1, "service_body_id" => $service_body_id,
                "data" => "{\"searchType\":\"19\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"20\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"21\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"23\"}"],
            ["timestamp" => "2023-01-03", "counts" => 0, "data" => "{\"searchType\":\"24\"}"],
        ],
        "volunteers"=>$volunteersSample,
        "summary"=>$summarySample,
        "calls"=>$callsSample
    ];

    $response
        ->assertExactJson($metricsCollection)
        ->assertHeader("Content-Type", "application/json")
        ->assertStatus(200);
});

test('metrics are grouped by day in the requested timezone', function (?string $timezone, array $expected) {
    Sanctum::actingAs(User::factory()->admin()->create());
    // UTC times around New York's midnight, before and after its clocks change
    // on 2023-03-12 (from UTC-5 to UTC-4).
    foreach ([
        "2023-03-11 04:59:59",
        "2023-03-11 05:00:00",
        "2023-03-12 04:59:59",
        "2023-03-13 03:59:59",
        "2023-03-13 04:00:00",
    ] as $i => $eventTime) {
        RecordEvent::generate("tz$i", EventId::VOLUNTEER_SEARCH, $eventTime, 1053, "", RecordType::PHONE);
    }

    $response = $this->call('GET', '/api/v1/reports/metrics', array_filter([
        "service_body_id" => 1053,
        "date_range_start" => "2023-03-10 00:00:00",
        "date_range_end" => "2023-03-14 23:59:59",
        "timezone" => $timezone,
    ]))->assertStatus(200);

    $days = collect($response->json('metrics'))
        ->where('data', '{"searchType":"1"}')
        ->pluck('counts', 'timestamp')
        ->all();
    expect($days)->toBe($expected);
})->with([
    'UTC by default' => [null, ["2023-03-11" => 2, "2023-03-12" => 1, "2023-03-13" => 2]],
    'behind UTC, across a clock change' => ["America/New_York", [
        "2023-03-10" => 1, "2023-03-11" => 2, "2023-03-12" => 1, "2023-03-13" => 1,
    ]],
]);

test('metrics split a UTC hour at a quarter-hour timezone\'s midnight', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    // Midnight in Nepal (UTC+5:45) is 18:15 UTC.
    RecordEvent::generate("np1", EventId::VOLUNTEER_SEARCH, "2023-01-03 18:14:59", 1053, "", RecordType::PHONE);
    RecordEvent::generate("np2", EventId::VOLUNTEER_SEARCH, "2023-01-03 18:15:00", 1053, "", RecordType::PHONE);

    $response = $this->call('GET', '/api/v1/reports/metrics', [
        "service_body_id" => 1053,
        "date_range_start" => "2023-01-03 00:00:00",
        "date_range_end" => "2023-01-03 23:59:59",
        "timezone" => "Asia/Katmandu",
    ])->assertStatus(200);

    expect(collect($response->json('metrics'))->where('data', '{"searchType":"1"}')->pluck('counts', 'timestamp')->all())
        ->toBe(["2023-01-03" => 1, "2023-01-04" => 1]);
});

test('metrics use the offset when the timezone name is unknown', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    // Midnight in India (UTC+5:30) is 18:30 UTC.
    RecordEvent::generate("in1", EventId::VOLUNTEER_SEARCH, "2023-01-03 18:29:59", 1053, "", RecordType::PHONE);
    RecordEvent::generate("in2", EventId::VOLUNTEER_SEARCH, "2023-01-03 18:30:00", 1053, "", RecordType::PHONE);

    $response = $this->call('GET', '/api/v1/reports/metrics', [
        "service_body_id" => 1053,
        "date_range_start" => "2023-01-03 00:00:00",
        "date_range_end" => "2023-01-03 23:59:59",
        "timezone" => "Mars/Olympus_Mons",
        "utc_offset" => "+05:30",
    ])->assertStatus(200);

    expect(collect($response->json('metrics'))->where('data', '{"searchType":"1"}')->pluck('counts', 'timestamp')->all())
        ->toBe(["2023-01-03" => 1, "2023-01-04" => 1]);
});

test('metrics prefer a known timezone over the offset', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    RecordEvent::generate("ny1", EventId::VOLUNTEER_SEARCH, "2023-01-03 04:59:59", 1053, "", RecordType::PHONE);

    $response = $this->call('GET', '/api/v1/reports/metrics', [
        "service_body_id" => 1053,
        "date_range_start" => "2023-01-03 00:00:00",
        "date_range_end" => "2023-01-03 23:59:59",
        "timezone" => "America/New_York",
        "utc_offset" => "+05:30",
    ])->assertStatus(200);

    expect($response->json('metrics.0.timestamp'))->toBe("2023-01-02");
});

test('metrics reject an unknown timezone without a usable offset', function (mixed $offset) {
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->call('GET', '/api/v1/reports/metrics', [
        "service_body_id" => 1053,
        "date_range_start" => "2023-01-03 00:00:00",
        "date_range_end" => "2023-01-03 23:59:59",
        "timezone" => "Mars/Olympus_Mons",
        "utc_offset" => $offset,
    ])->assertStatus(422)->assertJson(["error" => "Unknown timezone"]);
})->with(['none' => [null], 'not an offset' => ["five"], 'out of range' => ["+25:00"], 'a list' => [["+05:30"]]]);
