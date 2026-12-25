<?php

use App\Constants\VolunteerType;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\Robot\Robot;
use App\Rehearsal\Telephony\MessageInfo;
use App\Rehearsal\Telephony\Telephony;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Fakes\Rehearsal\FakeRehearsalWorld;

// yap:rehearse end to end against FakeRehearsalWorld, a scripted stand-in for
// real Twilio and the rehearsal robot, and Http::fake() for the staging
// install's admin API and Mailpit. No call is placed.

const R_HELPLINE = '+15550000001';
const R_CALLER = '+15550000002';
const R_VOLUNTEER_MAN = '+15550000003';
const R_VOLUNTEER_WOMAN = '+15550000004';
const R_ADMIN_URL = 'http://staging-admin.test';
const R_MAILPIT_URL = 'http://mailpit.test';

const R_REHEARSAL_ENV = [
    'REHEARSAL_BASE_URL' => 'https://staging.ngrok.test',
    'REHEARSAL_ADMIN_URL' => R_ADMIN_URL,
    'REHEARSAL_ROBOT_TOKEN' => 'robot-token-xyz',
    'REHEARSAL_TWILIO_ACCOUNT_SID' => 'AC00000000000000000000000000000000',
    'REHEARSAL_TWILIO_AUTH_TOKEN' => 'twilio-auth-token',
    'REHEARSAL_HELPLINE_NUMBER' => R_HELPLINE,
    'REHEARSAL_CALLER_NUMBER' => R_CALLER,
    'REHEARSAL_VOLUNTEER_MALE_NUMBER' => R_VOLUNTEER_MAN,
    'REHEARSAL_VOLUNTEER_FEMALE_NUMBER' => R_VOLUNTEER_WOMAN,
    'REHEARSAL_ADMIN_USERNAME' => 'rehearsal-admin',
    'REHEARSAL_ADMIN_PASSWORD' => 'admin-password',
    'REHEARSAL_MAILPIT_URL' => R_MAILPIT_URL,
];

beforeEach(function () {
    foreach (R_REHEARSAL_ENV as $name => $value) {
        putenv("{$name}={$value}");
    }
    putenv('GITHUB_STEP_SUMMARY');
    // Waiting a second moves the frozen clock a second.
    Sleep::fake(true, true);

    $this->world = new FakeRehearsalWorld([R_HELPLINE, R_CALLER, R_VOLUNTEER_MAN, R_VOLUNTEER_WOMAN, '+15559999999']);
    app()->instance(Telephony::class, $this->world);
    app()->instance(Robot::class, $this->world);

    $this->reportDir = sys_get_temp_dir() . '/yap-rehearsal-test-' . uniqid();
    $this->snapshot = $this->reportDir . '-snapshot.json';
    $this->seeded = [];
});

afterEach(function () {
    foreach (array_keys(R_REHEARSAL_ENV) as $name) {
        putenv($name);
    }
    foreach (glob($this->reportDir . '/*') ?: [] as $file) {
        unlink($file);
    }
    @rmdir($this->reportDir);
    @unlink($this->snapshot);
});

/** The staging admin API: logins, seeding, and whatever else a test adds. */
function fakeStaging(array $more = []): void
{
    Http::fake($more + [
        R_ADMIN_URL . '/api/v1/login' => Http::response(['status' => 'success', 'token' => 'token-1', 'user' => ['username' => 'rehearsal-admin', 'is_admin' => 1]]),
        R_ADMIN_URL . '/api/v1/settings' => Http::response(['settings' => [['key' => 'geocoding_provider', 'value' => 'google']]]),
        R_ADMIN_URL . '/api/v1/callHandling*' => Http::response(['data' => []]),
        R_ADMIN_URL . '/api/v1/volunteers*' => Http::response(['data' => []]),
    ]);
}

function runRehearsal(array $arguments): int
{
    return test()->artisan('yap:rehearse', $arguments + [
        '--report-dir' => test()->reportDir,
        '--snapshot' => test()->snapshot,
    ])->run();
}

function rehearsalReport(): string
{
    return file_get_contents(test()->reportDir . '/rehearsal-report.md');
}

/** The helpline's voice webhook as it was when a call was placed. */
function helplineVoiceUrl(FakeRehearsalWorld $world): string
{
    return $world->numbers[R_HELPLINE]->fields['voiceUrl'];
}

test('--list shows every scenario and checklist row', function () {
    $this->artisan('yap:rehearse --list')
        ->expectsOutputToContain('helpline-volunteer')
        ->expectsOutputToContain('admin-voicemail-reports-health')
        ->assertSuccessful();
});

test('refuses to run, and touches nothing, unless every number is configured', function () {
    putenv('REHEARSAL_VOLUNTEER_FEMALE_NUMBER');

    $this->artisan('yap:rehearse')
        ->expectsOutputToContain('REHEARSAL_VOLUNTEER_FEMALE_NUMBER is not set')
        ->assertExitCode(2);

    expect($this->world->numberUpdates)->toBe([])
        ->and($this->world->resetCalled)->toBeFalse();
});

test('refuses a number listed as protected', function () {
    putenv('REHEARSAL_PROTECTED_NUMBERS=' . R_HELPLINE);
    try {
        $this->artisan('yap:rehearse')->expectsOutputToContain('REHEARSAL_PROTECTED_NUMBERS')->assertExitCode(2);
    } finally {
        putenv('REHEARSAL_PROTECTED_NUMBERS');
    }
    expect($this->world->numberUpdates)->toBe([]);
});

test('blocklist: a rejected caller and an allowed one; numbers restored; report written', function () {
    fakeStaging();
    $world = $this->world;
    $world->onPlace(function (string $sid) use ($world) {
        if (str_contains(urldecode(helplineVoiceUrl($world)), 'override_blocklist=' . R_CALLER)) {
            $world->setStatus($sid, 'busy');
        } else {
            $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings.');
        }
    });

    expect(runRehearsal(['scenarios' => ['blocklist']]))->toBe(0);

    // Only the four configured numbers were ever touched, and all are back.
    $touched = collect($world->numberUpdates)->pluck('sid')->unique()->sort()->values()->all();
    expect($touched)->toBe(collect([R_HELPLINE, R_CALLER, R_VOLUNTEER_MAN, R_VOLUNTEER_WOMAN])->map(fn ($n) => 'PN' . md5($n))->sort()->values()->all());
    foreach ([R_HELPLINE, R_CALLER, R_VOLUNTEER_MAN, R_VOLUNTEER_WOMAN] as $number) {
        expect($world->numbers[$number]->fields['voiceUrl'])->toBe("https://original.example/{$number}/voice");
    }
    expect($world->numbers['+15559999999']->fields['voiceUrl'])->toBe('https://original.example/+15559999999/voice')
        ->and(file_exists($this->snapshot))->toBeFalse();

    $report = rehearsalReport();
    expect($report)->toContain('| 12 | Blocklisted number rejected | ✅ pass |')
        ->toContain('[caller] on the blocklist → call rejected (busy, 0s)')
        ->not->toContain(R_CALLER)
        ->not->toContain(ltrim(R_HELPLINE, '+'));
    expect(simplexml_load_file($this->reportDir . '/rehearsal-junit.xml')->testcase[0]['name'])->toEqual('blocklist');
});

/** Staging's SMS gateway: meeting results, or "talk" → $notify volunteers. */
function fakeSmsGateway(FakeRehearsalWorld $world, array $notify): void
{
    $world->onSms(function (string $from, string $to, string $body) use ($world, $notify) {
        if ($to !== R_HELPLINE) {
            return;
        }
        if (str_starts_with($body, 'talk ')) {
            $world->text(R_HELPLINE, $from, 'Thank you and your request has been received.  A volunteer should be responding to you shortly.');
            foreach ($notify as $volunteer) {
                $world->text(R_HELPLINE, $volunteer, "Helpline: someone is requesting SMS help from {$from} please call or text them back.");
            }

            return;
        }
        $world->text(R_HELPLINE, $from, "Geneva Group Tuesday 7:00 PM 123 Main St, Geneva, NY");
        $world->text(R_HELPLINE, $from, "Lakeside Wednesday 8:00 PM 9 Lake Rd, Geneva, NY");
    });
}

test('sms-meeting-search: results by zip and city, and "talk <zip>" texts only the SMS volunteer', function () {
    fakeStaging();
    fakeSmsGateway($this->world, [R_VOLUNTEER_WOMAN]);

    expect(runRehearsal(['scenarios' => ['sms-meeting-search']]))->toBe(0);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/callHandling')
        && $request->data()['volunteer_routing'] === 'volunteers_and_sms');
    $shiftType = fn (array $volunteers, string $number) => json_decode(base64_decode(collect($volunteers)->firstWhere('volunteer_phone_number', $number)['volunteer_shift_schedule']), true)[0]['type'];
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/volunteers')
        && $shiftType($request->data(), R_VOLUNTEER_WOMAN) === VolunteerType::SMS
        && $shiftType($request->data(), R_VOLUNTEER_MAN) === VolunteerType::PHONE);
    expect(rehearsalReport())->toContain('| 2 | Meeting search by SMS, with and without a location keyword | ✅ pass |')
        ->toContain('2 meeting result SMS from the SMS search by zip code')
        ->toContain('"talk 14456" → texter told the request was received')
        ->toContain('the phone-only volunteer was not texted');
});

test('sms-meeting-search: no answer to "talk <zip>" points at the service body setting', function () {
    fakeStaging();
    // yap stays silent when another service body covers the zip.
    $this->world->onSms(function (string $from, string $to, string $body) {
        if ($to === R_HELPLINE && !str_starts_with($body, 'talk ')) {
            $this->world->text(R_HELPLINE, $from, 'Geneva Group Tuesday 7:00 PM 123 Main St, Geneva, NY');
        }
    });

    expect(runRehearsal(['scenarios' => ['sms-meeting-search'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain('The texter got: nothing.')
        ->toContain('check that REHEARSAL_SERVICE_BODY_ID (1053) is the one the root server says covers 14456');
});

test('sms-meeting-search: a phone-only volunteer texted a "talk" request fails the row', function () {
    fakeStaging();
    fakeSmsGateway($this->world, [R_VOLUNTEER_WOMAN, R_VOLUNTEER_MAN]);

    expect(runRehearsal(['scenarios' => ['sms-meeting-search'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain('The phone-only volunteer was texted an SMS helpline request');
});

test('sms-meeting-search: texts carriers refuse fail the row at once, with Twilio\'s reason', function () {
    fakeStaging();
    $world = $this->world;
    $world->onSms(function (string $from, string $to) use ($world) {
        $world->text(R_HELPLINE, $from, 'Geneva Group Tuesday 7:00 PM', MessageInfo::FAILED, 30034);
    });

    expect(runRehearsal(['scenarios' => ['sms-meeting-search'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain('Twilio could not deliver 1 text(s) from the helpline number to the caller number')
        ->toContain('error 30034: the sending number is not registered on an A2P 10DLC campaign')
        ->not->toContain('Timed out');
});

test('a text still on its way is waited for before the results are counted', function () {
    fakeStaging();
    $world = $this->world;
    $world->onSms(function (string $from) use ($world) {
        $world->text(R_HELPLINE, $from, 'Geneva Group Tuesday 7:00 PM');
        $world->text(R_HELPLINE, $from, 'Lakeside Wednesday 8:00 PM', MessageInfo::PENDING);
    });

    expect(runRehearsal(['scenarios' => ['sms-meeting-search'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain('1 arrived; 1 sent but never confirmed as arrived');
});

test('warns when a number that sends SMS has no verified A2P campaign', function () {
    fakeStaging();
    $this->world->campaigns[R_CALLER] = null;
    $this->world->campaigns[R_HELPLINE] = ['service' => 'Sole Proprietor (MG1)', 'campaign' => 'SOLE_PROPRIETOR', 'status' => 'PENDING'];

    expect(runRehearsal(['scenarios' => ['install']]))->toBe(0);

    expect(rehearsalReport())
        ->toContain('The helpline number sends SMS (yap texts callers, volunteers and the primary contact from it) but is in messaging service Sole Proprietor (MG1), whose A2P campaign (SOLE_PROPRIETOR) is PENDING, not VERIFIED.')
        ->toContain('The caller number sends SMS (it texts the helpline in the SMS rows) but is in no messaging service');
});

test('helpline-volunteer: the volunteer answers, presses 1, and both sides hear each other', function () {
    fakeStaging();
    $world = $this->world;
    $robot = null;
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings.'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$robot) {
        $caller = $world->calls[$sid]->from === R_CALLER;
        if ($caller && str_contains($twiml, 'digits="1"')) {
            $robot = $world->robotCall('volunteerMale', R_HELPLINE, R_VOLUNTEER_MAN);
            $world->heard($robot, 'You have a call from the helpline, press 1 to accept.');
        } elseif ($caller && str_contains($twiml, 'Pineapple')) {
            $world->heard($robot, 'this is the rehearsal caller pineapple');
        } elseif ($sid === $robot && str_contains($twiml, 'Watermelon')) {
            $world->heard(array_key_first($world->calls), 'this is the rehearsal volunteer watermelon');
        }
    });
    $world->onHangUp(function (string $sid) use ($world, &$robot) {
        if ($robot !== null && $sid !== $robot) {
            $world->setStatus($robot, 'completed');
        }
    });

    expect(runRehearsal(['scenarios' => ['helpline-volunteer']]))->toBe(0);

    expect(helplineVoiceUrl($world))->toBe('https://original.example/' . R_HELPLINE . '/voice');
    Http::assertSent(fn ($request) => str_starts_with($request->url(), R_ADMIN_URL . '/api/v1/volunteers?serviceBodyId=1053')
        && $request[0]['volunteer_phone_number'] === R_VOLUNTEER_MAN);
    expect(rehearsalReport())->toContain('connected: the volunteer heard the caller say "pineapple"')
        ->toContain('caller hung up → yap ended the volunteer leg');
});

test('a scenario that fails once and passes on the retry is reported as flaky', function () {
    fakeStaging();
    $world = $this->world;
    $calls = 0;
    $world->onPlace(function (string $sid) use ($world, &$calls) {
        // The first allowed call hears nothing; the retry reaches the menu.
        if (str_contains(urldecode(helplineVoiceUrl($world)), 'override_blocklist=' . R_CALLER)) {
            $world->setStatus($sid, 'busy');
        } elseif (++$calls > 1) {
            $world->heard($sid, 'press two to search for meetings');
        }
    });

    expect(runRehearsal(['scenarios' => ['blocklist']]))->toBe(0);
    expect(rehearsalReport())->toContain('⚠️ pass (flaky)')
        ->toContain('Failed on the first try, passed on the retry')
        ->toContain('Timed out after 45s waiting for the caller to hear "search for meetings"');
});

test('a failing scenario fails the run, and the numbers are still restored', function () {
    fakeStaging();
    $this->world->onPlace(fn () => throw new RuntimeException('Twilio is down'));

    expect(runRehearsal(['scenarios' => ['blocklist'], '--no-retry' => true]))->toBe(1);
    expect($this->world->numbers[R_HELPLINE]->fields['voiceUrl'])->toBe('https://original.example/' . R_HELPLINE . '/voice')
        ->and(rehearsalReport())->toContain('❌ fail')->toContain('RuntimeException: Twilio is down');
});

test('a number the account does not own stops the run before anything changes', function () {
    fakeStaging();
    unset($this->world->numbers[R_VOLUNTEER_WOMAN]);

    expect(runRehearsal(['scenarios' => ['blocklist']]))->toBe(1);
    expect($this->world->numberUpdates)->toBe([])
        ->and(rehearsalReport())->toContain('[volunteerFemale] (volunteerFemale) is not an incoming phone number');
});

/** Staging, Mailpit and Twilio for a voicemail that texts and emails a /media link. */
function fakeVoicemail(FakeRehearsalWorld $world, array $more = []): void
{
    $link = 'https://staging.ngrok.test/media?recording=https%3A%2F%2Fapi.twilio.com%2F2010-04-01%2FAccounts%2FAC0%2FRecordings%2FRE1&signature=abc123';
    $mp3 = 'ID3' . str_repeat("\x00", 400);
    fakeStaging($more + [
        R_MAILPIT_URL . '/api/v1/messages' => Http::response([]),
        R_MAILPIT_URL . '/api/v1/search*' => Http::response(['messages' => [['ID' => 'm1']]]),
        R_MAILPIT_URL . '/api/v1/message/m1/part/2' => Http::response($mp3),
        R_MAILPIT_URL . '/api/v1/message/m1' => Http::response([
            'Subject' => 'Helpline Voicemail from Brooklyn',
            'HTML' => '<a href="' . htmlspecialchars($link, ENT_QUOTES) . '">listen</a>',
            'Text' => '',
            'Attachments' => [['PartID' => '2', 'FileName' => 'RE1.mp3', 'ContentType' => 'audio/mpeg', 'Size' => 403]],
        ]),
        // The scenario tampers with the last character of the signature.
        'https://staging.ngrok.test/media?recording=*signature=abc120' => Http::response('Forbidden', 403),
        'https://staging.ngrok.test/media*' => Http::response($mp3, 200, ['Content-Type' => 'audio/mpeg']),
    ]);
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'press one to find someone to talk to'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, $link) {
        if (str_contains($twiml, 'digits="1"')) {
            $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN, 'reject');
            $world->heard($sid, 'Please leave a message after the tone.');
        } elseif (str_contains($twiml, '<Hangup/>')) {
            $world->setStatus($sid, 'completed', 12);
            foreach ([R_VOLUNTEER_MAN, R_VOLUNTEER_WOMAN] as $to) {
                $world->text(R_HELPLINE, $to, "You have a message from the Brooklyn helpline from caller +15550000002, {$link} PIN: 1234567");
            }
        }
    });
}

test('voicemail-notifications: texts, email with audio, and a /media link that plays', function () {
    fakeVoicemail($this->world);

    expect(runRehearsal(['scenarios' => ['voicemail-notifications'], '--no-retry' => true]))->toBe(0);
    expect(rehearsalReport())->toContain('primary contact and responder texted the same signed /media link with a PIN')
        ->toContain('playable mp3 attachment')
        ->toContain('a tampered signature is refused (403)');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/callHandling')
        && $request['primary_contact'] === R_VOLUNTEER_MAN && $request['primary_contact_email'] === 'voicemail@rehearsal.invalid');
});

test('a voicemail call whose helpline leg Twilio\'s log never showed is left unchecked by admin-reports', function () {
    fakeVoicemail($this->world, [R_ADMIN_URL . '/api/v1/reports/cdr*' => Http::response(['data' => []])]);
    $this->world->logsInboundLegs = false;

    expect(runRehearsal(['scenarios' => ['voicemail-notifications', 'admin-reports'], '--no-retry' => true]))->toBe(1);
    expect(rehearsalReport())->toContain("Twilio's call log did not show the helpline leg (voicemail) of call")
        ->toContain('- ⚠️ not checked: in the call detail records: voicemail-notifications: helpline leg (voicemail) (');
});

test('system-health fails on a warning check and lists webhook 5xx from the run', function () {
    fakeStaging([
        R_ADMIN_URL . '/api/v1/upgrade' => Http::response(['status' => true, 'message' => 'Ready To Yap!', 'warnings' => '', 'checks' => [
            ['id' => 'php', 'label' => 'PHP version', 'status' => 'pass'],
            ['id' => 'geo', 'label' => 'Voice geo permissions', 'status' => 'warn', 'message' => 'US is off'],
        ]]),
        R_ADMIN_URL . '/api/v1/databaseSchema' => Http::response(['supported' => true, 'pending' => false, 'tables' => []]),
        R_ADMIN_URL . '/api/v1/webhookFailures' => Http::response(['last_7_days' => 1, 'failures' => [[
            'created_at' => now()->addMinute()->toIso8601String(), 'method' => 'POST', 'route' => 'voicemail-complete',
            'status' => 500, 'exception_class' => 'TypeError', 'message' => 'boom', 'callsid' => 'CA9',
        ]]]),
    ]);

    expect(runRehearsal(['scenarios' => ['system-health'], '--no-retry' => true]))->toBe(1);
    expect(rehearsalReport())->toContain('WARN: Voice geo permissions — US is off')
        ->toContain('Webhook POST voicemail-complete → 500 TypeError: boom (CA9)');
});

test('admin-logins: the service-body admin is restricted, and deleted afterwards', function () {
    fakeStaging([
        R_ADMIN_URL . '/api/v1/users/yap-rehearsal-sb-admin' => Http::response(['message' => 'deleted']),
        R_ADMIN_URL . '/api/v1/users' => Http::response(['username' => 'yap-rehearsal-sb-admin']),
        R_ADMIN_URL . '/api/v1/rootServer/serviceBodies/user' => Http::response([['id' => '1053', 'name' => 'Finger Lakes']]),
        R_ADMIN_URL . '/api/v1/rootServer/serviceBodies' => Http::response([['id' => '1053'], ['id' => '1008'], ['id' => '1']]),
        R_ADMIN_URL . '/api/v1/volunteers?serviceBodyId=1053' => Http::response([]),
        R_ADMIN_URL . '/api/v1/volunteers?serviceBodyId=1008' => Http::response(['message' => 'Not authorized'], 403),
        R_ADMIN_URL . '/api/v1/webhookFailures' => Http::response(['error' => 'Unauthorized'], 403),
    ]);

    // Without BMLT credentials the BMLT login is unchecked: the row is
    // incomplete, not a pass, and so is the run.
    expect(runRehearsal(['scenarios' => ['admin-logins'], '--no-retry' => true]))->toBe(1);
    expect(rehearsalReport())->toContain('service-body admin sees 1 of 3 service bodies, including 1053')
        ->toContain('- ⚠️ not checked: BMLT login (set REHEARSAL_BMLT_USERNAME and REHEARSAL_BMLT_PASSWORD)')
        ->toContain("| Admin: BMLT login, local login, a service-body admin's restricted view | ⚠️ incomplete |");
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === R_ADMIN_URL . '/api/v1/users'
        && $request['service_bodies'] === ['1053']);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/v1/users/yap-rehearsal-sb-admin'));

    // yap allows 5 logins a minute: the admin's token from the start of the
    // run is reused, so this row logs in only as the admin and the
    // service-body admin, and leaves room for the browser spec after it.
    $logins = collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/api/v1/login'))->count();
    expect($logins)->toBe(3);
});

/** A custom-extensions call (yap records a call event for it), then admin-reports. */
function extensionThenReports(FakeRehearsalWorld $world): int
{
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world) {
        if (str_contains($twiml, 'digits="7"')) {
            $world->toneFetched();
        } elseif (str_contains($twiml, 'digits="5#"')) {
            $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN);
        }
    });

    return runRehearsal(['scenarios' => ['custom-extensions', 'admin-reports'], '--no-retry' => true]);
}

test('admin-reports does not look for calls yap records no call event for', function () {
    fakeStaging([R_ADMIN_URL . '/api/v1/reports/cdr*' => Http::response(['data' => []])]);
    $world = $this->world;
    $world->onPlace(function (string $sid) use ($world) {
        if (str_contains(urldecode(helplineVoiceUrl($world)), 'override_blocklist=' . R_CALLER)) {
            $world->setStatus($sid, 'busy');
        } else {
            $world->heard($sid, R_MENU);
        }
    });

    runRehearsal(['scenarios' => ['blocklist', 'admin-reports'], '--no-retry' => true]);

    // The allowed call only reached the menu: the reports never list it, so
    // admin-reports has nothing to look for, instead of failing on it.
    expect(rehearsalReport())->toContain('### `blocklist` — ✅ pass')
        ->toContain('admin-reports does not look for the helpline leg: yap records no call event for it')
        ->toContain('### `admin-reports` — ⏭️ skipped')->not->toContain('Missing from the reports');
});

test('admin-reports waits its full 90 s within yap\'s API limit, then names the missing call', function () {
    fakeStaging([R_ADMIN_URL . '/api/v1/reports/cdr*' => Http::response(['data' => []])]);

    expect(extensionThenReports($this->world))->toBe(1);

    // Two report reads per look, every 5 s for 90 s, and two more to name
    // what is missing: about 26 a minute, inside yap's 60 API calls a minute.
    $reads = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/api/v1/reports/cdr'))->count();
    expect($reads)->toBeLessThanOrEqual(2 * (90 / 5 + 1) + 2)
        ->and(rehearsalReport())->toContain('Timed out after 90s waiting for every rehearsal call in the reports')
        ->toContain('Missing from the reports:');
});

test('admin-reports leaves a call unchecked when Twilio\'s log never showed its helpline leg', function () {
    fakeStaging([R_ADMIN_URL . '/api/v1/reports/cdr*' => Http::response(['data' => []])]);
    $this->world->logsInboundLegs = false;

    expect(extensionThenReports($this->world))->toBe(1);

    expect(rehearsalReport())->toContain("Twilio's call log did not show the helpline leg of call")
        ->toContain("- ⚠️ not checked: in the call detail records: custom-extensions: helpline leg (")
        ->toContain("all 0 helpline calls this run found in Twilio's log are in the call detail records");
});

test('install: a release zip that cannot boot on an empty database fails its row, and says what was worked around', function () {
    fakeStaging();
    $this->world->install = [
        'ok' => false,
        'mode' => 'fresh',
        'detail' => "every request returned HTTP 500: production.ERROR: Table 'yap.migrations_v2' doesn't exist",
        'workaround' => 'the harness created the empty migrations_v2 table (artisan migrate:install) so the other rows could run',
    ];

    expect(runRehearsal(['scenarios' => ['install'], '--no-retry' => true]))->toBe(1);
    expect(rehearsalReport())->toContain('| 0 | Install: the release zip boots')
        ->toContain("The fresh install on an empty database did not boot: every request returned HTTP 500: production.ERROR: Table 'yap.migrations_v2' doesn't exist")
        ->toContain('To rehearse the other rows anyway, the harness created the empty migrations_v2 table');
});

test('--restore-numbers puts numbers back from a crashed run\'s snapshot', function () {
    $this->world->updateNumber('PN' . md5(R_HELPLINE), ['voiceUrl' => 'https://staging.ngrok.test/index.php']);
    file_put_contents($this->snapshot, json_encode(['helpline' => [
        'sid' => 'PN' . md5(R_HELPLINE), 'phone_number' => R_HELPLINE,
        'fields' => ['voiceUrl' => 'https://original.example/' . R_HELPLINE . '/voice'],
    ]]));

    $this->artisan('yap:rehearse', ['--restore-numbers' => $this->snapshot])->assertSuccessful();
    expect($this->world->numbers[R_HELPLINE]->fields['voiceUrl'])->toBe('https://original.example/' . R_HELPLINE . '/voice')
        // Restored, so the snapshot is gone and doesn't block the next run.
        ->and(file_exists($this->snapshot))->toBeFalse();
});

test('cleanup ends only conferences the rehearsal\'s numbers are in, never another helpline\'s', function () {
    fakeStaging();
    $world = $this->world;
    $world->conferences = [
        'CFproduction' => ['name' => '1006_1234567_1797634000', 'numbers' => ['+15559999999', '+15558888888']],
        'CFrehearsal' => ['name' => '1006_7654321_1797634001', 'numbers' => ['+15557777777', R_HELPLINE]],
    ];
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings.'));

    runRehearsal(['scenarios' => ['blocklist']]);

    expect(array_keys($world->conferences))->toBe(['CFproduction']);
});

test('a configured number that Twilio resolves to a different, protected number stops the run before any change', function () {
    fakeStaging();
    $this->world->partialNumberLookup = true;
    putenv('REHEARSAL_HELPLINE_NUMBER=+1555999999');
    putenv('REHEARSAL_PROTECTED_NUMBERS=+15559999999');

    expect(runRehearsal(['scenarios' => ['blocklist']]))->toBe(1);

    expect($this->world->numberUpdates)->toBe([])
        ->and(rehearsalReport())->toContain('a different number');
    putenv('REHEARSAL_PROTECTED_NUMBERS');
});

test('an upgraded copy whose contacts were not cleared is refused before any number changes', function () {
    fakeStaging();
    $this->world->install = ['ok' => true, 'mode' => 'upgrade', 'detail' => 'the first request returned HTTP 200', 'workaround' => ''];

    expect(runRehearsal(['scenarios' => ['install']]))->toBe(1);

    expect($this->world->numberUpdates)->toBe([])
        ->and(rehearsalReport())->toContain('whose contacts and credentials were not cleared');
});

test('an install that reports no outcome is skipped, and the run is not a pass', function () {
    fakeStaging();
    $this->world->install = [];

    expect(runRehearsal(['scenarios' => ['install']]))->toBe(1);

    expect(rehearsalReport())->toContain('| 0 | Install: the release zip boots and creates (or upgrades) its schema on the first request | ⏭️ skipped |');
});

test('each SMS search is judged on its own replies: late results of one never count for the next', function () {
    fakeStaging();
    $world = $this->world;
    $world->onSms(function (string $from, string $to, string $body) use ($world) {
        if ($body === '14456') {
            $world->text(R_HELPLINE, $from, 'Geneva Group Tuesday 7:00 PM');
            $world->later(5, fn () => $world->text(R_HELPLINE, $from, 'Lakeside Wednesday 8:00 PM'));
        }
        // No reply at all to the city search.
    });

    expect(runRehearsal(['scenarios' => ['sms-meeting-search'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain('2 meeting result SMS from the SMS search by zip code')
        ->toContain('Timed out after 105s waiting for meeting results for "Geneva, NY" texted back');
});

test('a prompt that arrives in the same transcript segment as the one before it is still heard', function () {
    fakeStaging();
    $world = $this->world;
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings. '
        . 'Press three to listen to the just for today. Press four to listen to the spiritual principle a day.'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world) {
        if (preg_match('/digits="[34]"/', $twiml)) {
            $world->heard($sid, 'Just for today. Copyright NA World Services. All rights reserved.');
            $world->setStatus($sid, 'completed', 60);
        }
    });

    expect(runRehearsal(['scenarios' => ['readings'], '--no-retry' => true]))->toBe(0);

    expect(rehearsalReport())->toContain('main menu 3 → Just for Today read through')
        ->toContain('main menu 4 → Spiritual Principle a Day read through');

    // A reading may outlast the default 240 s: each readings call is placed
    // with 420 s, and the TwiML after pressing 3 or 4 holds the line that long,
    // so neither cuts the reading off.
    $press = collect($world->callUpdates)->first(fn ($u) => str_contains($u['twiml'], 'digits="3"'));
    preg_match_all('/<Pause length="(\d+)"\/>/', $press['twiml'], $pauses);
    expect(array_sum($pauses[1]))->toBeGreaterThanOrEqual(420)
        ->and($world->timeLimits[$press['sid']])->toBe(420);
});

test('a snapshot an earlier run left behind is neither replaced nor deleted', function (bool $loginFails) {
    fakeStaging($loginFails ? [R_ADMIN_URL . '/api/v1/login' => Http::response(['message' => 'Unauthorized'], 401)] : []);
    file_put_contents($this->snapshot, '{"helpline":"the original configuration"}');

    expect(runRehearsal(['scenarios' => ['blocklist']]))->toBe(1);

    expect(file_get_contents($this->snapshot))->toBe('{"helpline":"the original configuration"}')
        ->and($this->world->numberUpdates)->toBe([]);
})->with([
    'stopped by the leftover snapshot' => false,
    'stopped earlier, at the admin login' => true,
]);

test('dialback still runs when a messaging service takes the helpline\'s inbound texts: it never texts the helpline', function () {
    fakeStaging();
    $this->world->smsHandledBy = 'Low Volume Mixed (MG1)';

    runRehearsal(['scenarios' => ['dialback', 'sms-meeting-search'], '--no-retry' => true]);

    // Nothing in this fake answers the dialback, so it fails: what matters
    // is that it ran, while the SMS search (which texts the helpline) didn't.
    expect(rehearsalReport())
        ->not->toContain('| Dialback with a PIN from a previous call | ⏭️ skipped |')
        ->toContain('### `dialback` — ❌ fail')
        ->toContain('| Meeting search by SMS, with and without a location keyword | ⏭️ skipped |');
});

test('System Health naming another number on the account never puts that number in the report', function () {
    fakeStaging([
        R_ADMIN_URL . '/api/v1/upgrade' => Http::response(['status' => false, 'message' => 'Twilio compliance', 'warnings' => '', 'checks' => [
            ['id' => 'twilio_compliance', 'label' => 'Twilio numbers', 'status' => 'warn', 'message' => '+15559999999 (Live helpline) has no voice URL; (919) 555-0123 too'],
        ]]),
        R_ADMIN_URL . '/api/v1/databaseSchema' => Http::response(['supported' => true, 'pending' => false, 'tables' => []]),
        R_ADMIN_URL . '/api/v1/webhookFailures' => Http::response(['last_7_days' => 0, 'failures' => []]),
    ]);
    putenv('REHEARSAL_PROTECTED_NUMBERS=+15559999999');

    runRehearsal(['scenarios' => ['system-health'], '--no-retry' => true]);

    expect(rehearsalReport())->toContain('[other number] (Live helpline) has no voice URL; [other number] too')
        ->not->toContain('5559999999')
        ->not->toContain('555-0123');
    putenv('REHEARSAL_PROTECTED_NUMBERS');
});

test('a run whose snapshot was lost leaves numbers on the robot, and the next run refuses to take those as the originals', function () {
    fakeStaging();
    $this->world->updateNumber('PN' . md5(R_CALLER), ['voiceUrl' => 'https://dead.ngrok.app/__rehearsal/index.php?action=voice&party=caller']);

    expect(runRehearsal(['scenarios' => ['blocklist']]))->toBe(1);

    expect(rehearsalReport())->toContain('still points at a rehearsal')
        ->and(collect($this->world->numberUpdates)->pluck('sid')->all())->toBe(['PN' . md5(R_CALLER)])
        ->and(file_exists($this->snapshot))->toBeFalse();
});

test('words heard just before yap hangs up count, even when their transcript lands after the call ended', function () {
    fakeStaging();
    $world = $this->world;
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings. '
        . 'Press three to listen to the just for today. Press four to listen to the spiritual principle a day.'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world) {
        if (preg_match('/digits="[34]"/', $twiml)) {
            $world->heard($sid, 'Just for today. A reading.');
            $world->setStatus($sid, 'completed', 60);
            // The last words' transcript arrives after the call is over.
            $world->later(8, fn () => $world->heard($sid, 'Copyright NA World Services. All rights reserved.'));
        }
    });

    expect(runRehearsal(['scenarios' => ['readings'], '--no-retry' => true]))->toBe(0);
});

test('random rollover that never dials volunteer 1 first is incomplete, not a pass', function () {
    fakeStaging();
    $world = $this->world;
    $calls = 0;
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings.'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$calls) {
        if ($world->calls[$sid]->from === R_CALLER && str_contains($twiml, 'digits="1"')) {
            if (++$calls === 1) {
                $world->robotCall('volunteerMale', R_HELPLINE, R_VOLUNTEER_MAN, 'reject');
            }
            $robot = $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN);
            $world->heard($robot, 'You have a call from the helpline, press 1 to accept.');
        }
    });

    expect(runRehearsal(['scenarios' => ['helpline-rollover'], '--no-retry' => true]))->toBe(1);

    expect($calls)->toBe(4)
        ->and(rehearsalReport())->toContain('### `helpline-rollover` — ⚠️ incomplete')
        ->toContain('- ⚠️ not checked: random: yap dialed volunteer 2 first on all 3 calls')
        ->toContain('linear: volunteer 1 rejected');
});

test('a search that finds no meetings says so, instead of timing out', function (string $said, string $expected) {
    fakeStaging();
    $world = $this->world;
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'Press one to find someone to talk to. Press two to search for meetings.'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, $said) {
        if (str_contains($twiml, 'digits="2"') && !str_contains($world->transcriptOf($sid), 'zip code')) {
            $world->heard($sid, 'Press one to search by city or county. Press two to search by zip code.');
        } elseif (str_contains($twiml, 'digits="2"')) {
            $world->heard($sid, 'Please enter your five digit zip code.');
        } elseif (str_contains($twiml, 'digits="14456"')) {
            $world->heard($sid, "Searching meeting information for 1 4 4 5 6. {$said}");
        }
    });

    expect(runRehearsal(['scenarios' => ['meeting-search'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain($expected)
        ->not->toContain('Timed out');
})->with([
    'none near the zip' => ['No results found.', 'The search for 14456 found no meetings. Pick a REHEARSAL_ZIP'],
    'none left today' => ['There are no other meetings for today.... Please try again.', 'The search for 14456 found meetings, but none left today.'],
]);

// --- every call scenario, scripted the way yap answers ------------------------

const R_MENU = 'Press one to find someone to talk to. Press two to search for meetings.';

/** The query the helpline was pointed at for the call being placed. */
function helplineQuery(FakeRehearsalWorld $world): array
{
    parse_str((string) parse_url(helplineVoiceUrl($world), PHP_URL_QUERY), $query);

    return $query;
}

/** Run $scenario alone; its row may need others, so judge the scenario, not the run. */
function rehearseScenario(string $scenario): string
{
    runRehearsal(['scenarios' => [$scenario], '--no-retry' => true]);

    return rehearsalReport();
}

function fromCaller(FakeRehearsalWorld $world, string $sid): bool
{
    return $world->calls[$sid]->from === R_CALLER;
}

test('voice-location-search: a spoken city, a spoken province, and a province list each find meetings', function () {
    fakeStaging();
    $world = $this->world;
    $heardCityPrompt = [];
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$heardCityPrompt) {
        $query = helplineQuery($world);
        if (str_contains($twiml, 'digits="2"') && !isset($heardCityPrompt[$sid])) {
            $heardCityPrompt[$sid] = true;
            $world->heard($sid, 'Press one to search by city or county. Press two to search by zip code.');
        } elseif (str_contains($twiml, 'digits="1"')) {
            $world->heard($sid, match (true) {
                isset($query['override_province_lookup_list']) => 'For Ontario press one. For New York press two.',
                isset($query['override_province_lookup']) => 'Please say the name of your state or province.',
                default => 'Please say the name of the city or county.',
            });
        } elseif (str_contains($twiml, 'digits="2"') || str_contains($twiml, '>New York<')) {
            $world->heard($sid, 'Please say the name of the city or county.');
        } elseif (str_contains($twiml, '>Geneva<')) {
            // A real transcript lands after the words are spoken.
            $world->later(1, fn () => $world->heard($sid, 'Searching meeting information. Geneva Group starts at 7 PM.'));
        }
    });

    expect(rehearseScenario('voice-location-search'))->toContain('### `voice-location-search` — ✅ pass')
        ->toContain('spoken city (toll_province_bias) → meeting results read back')
        ->toContain('spoken province, then city → meeting results read back')
        ->toContain('province list (press 2), then spoken city → meeting results read back');
});

test('language-selector: pressing 2 switches the menu and the results to Spanish', function () {
    fakeStaging();
    $world = $this->world;
    $presses = 0;
    $world->onPlace(fn (string $sid) => $world->heard($sid, 'For English press one. Para español oprima dos.'));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$presses) {
        if (str_contains($twiml, 'languageCode="es-US"') && str_contains($twiml, 'digits="2"')) {
            $world->heard($sid, 'Oprima uno para hablar con alguien. Oprima dos para buscar reuniones.');
        } elseif (str_contains($twiml, 'digits="2"')) {
            $world->heard($sid, ++$presses === 1 ? 'Oprima uno para ciudad. Oprima dos para codigo postal.' : 'Ingrese los cinco digitos de su codigo postal.');
        } elseif (str_contains($twiml, 'digits="14456"')) {
            $world->heard($sid, 'La reunion Geneva Group empieza en 7 PM.');
        }
    });

    expect(rehearseScenario('language-selector'))->toContain('### `language-selector` — ✅ pass')
        ->toContain('after pressing 2 the menu was in Spanish')
        ->toContain('meeting results were read in Spanish');
});

test('custom-extensions: the greeting plays and the extension rings its number', function (bool $greetingPlays) {
    fakeStaging();
    $world = $this->world;
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, $greetingPlays) {
        if (str_contains($twiml, 'digits="7"') && $greetingPlays) {
            $world->toneFetched();
        } elseif (str_contains($twiml, 'digits="5#"')) {
            $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN);
        }
    });

    $report = rehearseScenario('custom-extensions');

    if ($greetingPlays) {
        expect($report)->toContain('### `custom-extensions` — ✅ pass')
            ->toContain('the custom extensions greeting played')
            ->toContain('menu 7, extension 5 → yap rang [volunteerFemale] from the helpline');
    } else {
        expect($report)->toContain('### `custom-extensions` — ❌ fail')
            ->toContain('Timed out after 30s waiting for Twilio to fetch the custom extensions greeting');
    }
    // The extension is keyed only once the greeting shows the prompt is
    // listening, never blind after a fixed pause.
    $keyed = collect($world->callUpdates)->contains(fn ($u) => str_contains($u['twiml'], 'digits="5#"'));
    expect($keyed)->toBe($greetingPlays);
})->with(['greeting fetched' => true, 'greeting never fetched' => false]);

test('call-blasting: both volunteers ring at once, one rejects, the other connects, and each gets one call and one text', function (int $callsToFirst, int $textsToFirst) {
    fakeStaging();
    $world = $this->world;
    $answered = null;
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$answered, $callsToFirst, $textsToFirst) {
        if (fromCaller($world, $sid) && str_contains($twiml, 'digits="1"')) {
            foreach (range(1, $callsToFirst) as $ignored) {
                $world->robotCall('volunteerMale', R_HELPLINE, R_VOLUNTEER_MAN, 'reject');
            }
            foreach ([...array_fill(0, $textsToFirst, R_VOLUNTEER_MAN), R_VOLUNTEER_WOMAN] as $volunteer) {
                $world->text(R_HELPLINE, $volunteer, 'You have an incoming phoneline call from ' . R_CALLER . '. ');
            }
            $answered = $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN);
            $world->heard($answered, 'You have a call from the helpline, press 1 to accept.');
        } elseif (fromCaller($world, $sid) && str_contains($twiml, 'Pineapple')) {
            $world->heard($answered, 'this is the rehearsal caller pineapple');
        } elseif ($sid === $answered && str_contains($twiml, 'Watermelon')) {
            $world->heard(array_key_first($world->calls), 'this is the rehearsal volunteer watermelon');
        }
    });

    $report = rehearseScenario('call-blasting');

    expect($report)->toContain('both volunteers rung at once (0.0s apart)')
        ->toContain('volunteer 1 rejecting did not send the caller to voicemail');
    if ($callsToFirst === 1 && $textsToFirst === 1) {
        expect($report)->toContain('### `call-blasting` — ✅ pass')
            ->toContain('each volunteer got exactly one call and one text');
    } else {
        expect($report)->toContain('### `call-blasting` — ❌ fail')
            ->toContain("yap called them {$callsToFirst} time(s) and texted them {$textsToFirst} time(s)");
    }
})->with(['once each' => [1, 1], 'volunteer 1 texted twice' => [1, 2], 'volunteer 1 called twice' => [2, 1]]);

test('gender-routing: each choice rings only that volunteer', function (bool $wrongToo) {
    fakeStaging();
    $world = $this->world;
    $chose = [];
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$chose, $wrongToo) {
        if (!fromCaller($world, $sid) || !preg_match('/digits="([12])"/', $twiml, $m)) {
            return;
        }
        if (!isset($chose[$sid])) {
            $chose[$sid] = true; // 1: someone to talk to
            $world->heard($sid, 'Press one to talk to a man, press two to talk to a woman, press three to speak to either.');

            return;
        }
        [$party, $number, $otherParty, $otherNumber] = $m[1] === '1'
            ? ['volunteerMale', R_VOLUNTEER_MAN, 'volunteerFemale', R_VOLUNTEER_WOMAN]
            : ['volunteerFemale', R_VOLUNTEER_WOMAN, 'volunteerMale', R_VOLUNTEER_MAN];
        $world->heard($world->robotCall($party, R_HELPLINE, $number), 'You have a call from the helpline, press 1 to accept.');
        if ($wrongToo) {
            $world->later(5, fn () => $world->robotCall($otherParty, R_HELPLINE, $otherNumber));
        }
    });

    $report = rehearseScenario('gender-routing');

    if ($wrongToo) {
        expect($report)->toContain('### `gender-routing` — ❌ fail')->toContain('Pressing 2 for a woman also dialed the other volunteer.');
    } else {
        expect($report)->toContain('### `gender-routing` — ✅ pass')
            ->toContain('pressed 2 for a woman → only [volunteerFemale] was dialed')
            ->toContain('pressed 1 for a man → only [volunteerMale] was dialed');
    }
})->with(['only the chosen volunteer' => false, 'both volunteers' => true]);

test('caller-hangup-before-accept: a volunteer who answers after the caller hung up is told so and hung up on', function () {
    fakeStaging();
    $world = $this->world;
    $robot = null;
    $prompted = false;
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$robot, &$prompted) {
        if (fromCaller($world, $sid) && str_contains($twiml, 'digits="1"')) {
            $robot = $world->robotCall('volunteerMale', R_HELPLINE, R_VOLUNTEER_MAN);
            // With a ring delay the volunteer hasn't answered yet.
            parse_str((string) parse_url($world->numbers[R_VOLUNTEER_MAN]->fields['voiceUrl'], PHP_URL_QUERY), $robotQuery);
            $prompted = (int) ($robotQuery['delay'] ?? 0) === 0;
            if ($prompted) {
                $world->heard($robot, 'You have a call from the helpline, press 1 to accept.');
            }
        } elseif ($sid === $robot && str_contains($twiml, 'digits="1"')) {
            $world->heard($robot, 'Sorry, the caller hung up.');
            $world->setStatus($robot, 'completed');
        }
    });
    $world->onHangUp(function (string $sid) use ($world, &$robot, &$prompted) {
        if (fromCaller($world, $sid) && $robot !== null && !$prompted) {
            $world->heard($robot, 'Sorry, the caller hung up.');
            $world->setStatus($robot, 'completed');
        }
    });

    expect(rehearseScenario('caller-hangup-before-accept'))->toContain('### `caller-hangup-before-accept` — ✅ pass')
        ->toContain('volunteer answered, caller hung up, volunteer pressed 1 → heard "the caller hung up"')
        ->toContain('caller hung up while the volunteer was ringing → on answering they heard "the caller hung up"');
});

test('admin-voicemail: the voicemail is listed, plays through /media, and deletes', function () {
    $mp3 = 'ID3' . str_repeat("\x00", 400);
    $deleted = false;
    $listed = ['callsid' => 'CA0000000000000000000000000000vm1', 'from_number' => R_CALLER, 'event_time' => '2026-12-18 12:00:00',
        'recording_url' => 'https://staging.ngrok.test/media?recording=RE1&signature=abc'];
    fakeStaging([
        R_ADMIN_URL . '/api/v1/voicemail*' => function ($request) use ($listed, &$deleted) {
            if ($request->method() === 'DELETE') {
                $deleted = true;

                return Http::response(['message' => 'Voicemail deleted']);
            }

            return Http::response(['data' => $deleted ? [] : [$listed]]);
        },
        'https://staging.ngrok.test/media*' => Http::response($mp3, 200, ['Content-Type' => 'audio/mpeg']),
    ]);

    expect(rehearseScenario('admin-voicemail'))->toContain('### `admin-voicemail` — ✅ pass')
        ->toContain('voicemail CA0000000000000000000000000000vm1 from [caller] listed for service body 1053')
        ->toContain('Play: the recording streams through /media (mp3,')
        ->toContain('Delete: Voicemail deleted; no longer listed');
    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && str_starts_with($request->url(), R_ADMIN_URL . '/api/v1/voicemail/CA0000000000000000000000000000vm1'));
});

test('dialback: the volunteer calls back with the PIN and reaches the caller; a wrong PIN rings nobody', function () {
    fakeStaging();
    $world = $this->world;
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world) {
        $volunteer = $world->calls[$sid]->from === R_VOLUNTEER_MAN;
        if (!$volunteer && str_contains($twiml, 'digits="1"')) {
            $world->text(R_HELPLINE, R_VOLUNTEER_MAN, 'You have a call from the helpline. To call them back dial the helpline, press 9, then PIN: 1234567');
        } elseif ($volunteer && str_contains($twiml, 'digits="9"')) {
            $world->heard($sid, 'Please enter the dialback pin, followed by the pound sign.');
        } elseif ($volunteer && str_contains($twiml, 'digits="1234567#"')) {
            $world->heard($sid, 'Please wait while we connect your call.');
            $world->robotCall('caller', R_HELPLINE, R_CALLER);
        } elseif ($volunteer && str_contains($twiml, '#"')) {
            $world->heard($sid, 'Invalid pin entry.');
        }
    });

    expect(rehearseScenario('dialback'))->toContain('### `dialback` — ✅ pass')
        ->toContain('volunteer 1 texted dialback PIN 1234567 when yap dialed them')
        ->toContain('9 + PIN 1234567 → yap rang the original caller [caller] from the helpline')
        ->toContain('a wrong PIN → "invalid pin entry", nobody rung')
        ->toContain('admin-reports does not look for the helpline leg (wrong PIN): yap records no call event for it');
});

// --- admin-ui: the Playwright spec, as a row of the report --------------------

/**
 * Fake `npx playwright test`: write $junit where the spec's reporter would,
 * and an error-context.md into its output folder, then exit $exit.
 */
function fakePlaywright(string $junit, int $exit, ?array &$ran = null): void
{
    config(['rehearsal.playwright_package' => sys_get_temp_dir()]);
    \Illuminate\Support\Facades\Process::fake(function (\Illuminate\Process\PendingProcess $process) use ($junit, $exit, &$ran) {
        $ran = $process;
        file_put_contents($process->environment['PLAYWRIGHT_JUNIT_OUTPUT_FILE'], $junit);
        $output = substr((string) collect($process->command)->first(fn ($arg) => str_starts_with($arg, '--output=')), strlen('--output='));
        mkdir($output, 0700, true);
        file_put_contents("{$output}/error-context.md", 'password: admin-password');

        return \Illuminate\Support\Facades\Process::result(exitCode: $exit);
    });
}

const R_JUNIT_PASS = '<testsuites><testsuite name="admin.spec.js"><testcase name="the admin signs in"/><testcase name="reports list the calls"/></testsuite></testsuites>';

test('admin-ui: the browser spec is a row of the report, and its output folder is deleted', function () {
    fakeStaging();
    fakePlaywright(R_JUNIT_PASS, 0, $ran);

    expect(runRehearsal(['scenarios' => ['admin-ui'], '--no-retry' => true]))->toBe(0);

    expect(rehearsalReport())->toContain('### `admin-ui` — ✅ pass')
        ->toContain('browser: the admin signs in')
        ->toContain('| Admin UI in a browser: sign-in, reports and System Health render | ✅ pass |');
    expect($ran->environment)->toMatchArray(['BASE_URL' => R_ADMIN_URL, 'REHEARSAL_ADMIN_USERNAME' => 'rehearsal-admin'])
        ->and($ran->command)->toContain('--retries=0')
        ->and(file_get_contents($this->reportDir . '/admin-ui-junit.xml'))->toContain('the admin signs in');
    $output = substr((string) collect($ran->command)->first(fn ($arg) => str_starts_with($arg, '--output=')), strlen('--output='));
    expect(is_dir(dirname($output)))->toBeFalse();
});

test('admin-ui: under rehearse.sh, the output folder is inside its work folder, which its teardown deletes', function () {
    $work = sys_get_temp_dir() . '/yap-rehearsal-work-' . uniqid();
    mkdir($work);
    putenv("REHEARSAL_WORK_DIR={$work}");
    try {
        fakeStaging();
        fakePlaywright(R_JUNIT_PASS, 0, $ran);

        runRehearsal(['scenarios' => ['admin-ui'], '--no-retry' => true]);

        $output = substr((string) collect($ran->command)->first(fn ($arg) => str_starts_with($arg, '--output=')), strlen('--output='));
        expect($output)->toStartWith("{$work}/yap-rehearsal-admin-ui-")
            ->and(glob("{$work}/*"))->toBe([]);
    } finally {
        putenv('REHEARSAL_WORK_DIR');
        File::deleteDirectory($work);
    }
});

test('a secret too short to mask is named, on the console and in the report\'s notes', function () {
    putenv('REHEARSAL_BMLT_PASSWORD=abc12');
    try {
        fakeStaging();
        fakePlaywright(R_JUNIT_PASS, 0);

        $this->artisan('yap:rehearse', ['scenarios' => ['admin-ui'], '--no-retry' => true, '--report-dir' => $this->reportDir, '--snapshot' => $this->snapshot])
            ->expectsOutputToContain('REHEARSAL_BMLT_PASSWORD is shorter than 6 characters, so the report does not mask it.')
            ->run();

        expect(rehearsalReport())->toContain('REHEARSAL_BMLT_PASSWORD is shorter than 6 characters');
    } finally {
        putenv('REHEARSAL_BMLT_PASSWORD');
    }
});

test('the reserved ngrok host is masked in the report, its Staging line included', function () {
    putenv('NGROK_DOMAIN=https://staging.ngrok.test/');
    try {
        fakeStaging();
        fakePlaywright(R_JUNIT_PASS, 0);

        runRehearsal(['scenarios' => ['admin-ui'], '--no-retry' => true]);

        expect(rehearsalReport())->toContain('- **Staging:** [staging host]')
            ->not->toContain('staging.ngrok.test');
    } finally {
        putenv('NGROK_DOMAIN');
    }
});

test('the report is written as the run goes, so a run stopped partway leaves one that is not a pass', function () {
    $summary = tempnam(sys_get_temp_dir(), 'summary');
    putenv("GITHUB_STEP_SUMMARY={$summary}");
    $reportFile = $this->reportDir . '/rehearsal-report.md';
    $during = null;
    try {
        fakeStaging();
        config(['rehearsal.playwright_package' => sys_get_temp_dir()]);
        // While the row runs: what a run killed now would leave behind.
        \Illuminate\Support\Facades\Process::fake(function (\Illuminate\Process\PendingProcess $process) use ($reportFile, &$during) {
            $during = file_get_contents($reportFile);
            file_put_contents($process->environment['PLAYWRIGHT_JUNIT_OUTPUT_FILE'], R_JUNIT_PASS);

            return \Illuminate\Support\Facades\Process::result(exitCode: 0);
        });

        expect(runRehearsal(['scenarios' => ['admin-ui'], '--no-retry' => true]))->toBe(0);

        expect($during)->toContain('The run did not finish')
            ->toContain('❌ not a pass')
            ->not->toContain('**Finished:**')
            ->and(rehearsalReport())->not->toContain('The run did not finish')
            ->toContain('**Finished:**')
            ->toContain('✅ pass')
            // Only the final report goes to the job summary.
            ->and(substr_count(file_get_contents($summary), '# yap release rehearsal'))->toBe(1);
    } finally {
        putenv('GITHUB_STEP_SUMMARY');
        unlink($summary);
    }
});

test('admin-ui: a failed browser test fails the row, the verdict and the exit code together', function () {
    fakeStaging();
    fakePlaywright('<testsuites><testsuite><testcase name="the admin signs in"/><testcase name="System Health renders"><failure message="Timed out waiting for System Health heading, admin-password typed">stack</failure></testcase></testsuite></testsuites>', 1);

    expect(runRehearsal(['scenarios' => ['admin-ui'], '--no-retry' => true]))->toBe(1);

    expect(rehearsalReport())->toContain('### `admin-ui` — ❌ fail')
        ->toContain('System Health renders: Timed out waiting for System Health heading')
        ->not->toContain('✅ pass: every row that ran passed in full')
        ->not->toContain('admin-password');
    expect(file_get_contents($this->reportDir . '/admin-ui-junit.xml'))->not->toContain('admin-password');
});

test('admin-ui: without Playwright the row is skipped and the run is not a pass; --no-admin-ui leaves it out', function () {
    fakeStaging();
    config(['rehearsal.playwright_package' => sys_get_temp_dir() . '/no-such-playwright']);

    expect(runRehearsal(['scenarios' => ['admin-ui'], '--no-retry' => true]))->toBe(1)
        ->and(rehearsalReport())->toContain('Playwright is not installed in src/');

    expect(runRehearsal(['scenarios' => ['admin-ui', 'blocklist'], '--no-retry' => true, '--no-admin-ui' => true]))->not->toBeNull()
        ->and(rehearsalReport())->not->toContain('### `admin-ui`');
});

/** Choose BMLT Geo for this test, on a staging install that geocodes with $installed (null: no such setting). */
function rehearseBmltGeo(?string $installed, array $arguments, array $fakes = []): int
{
    putenv('REHEARSAL_GEOCODING_PROVIDER=bmlt_geo');
    putenv('REHEARSAL_BMLT_GEO_API_KEY=geo_rehearsal_key');
    try {
        fakeStaging($fakes + [
            R_ADMIN_URL . '/api/v1/settings' => Http::response(['settings' => $installed === null ? [] : [['key' => 'geocoding_provider', 'value' => $installed]]]),
        ]);

        return runRehearsal($arguments);
    } finally {
        putenv('REHEARSAL_GEOCODING_PROVIDER');
        putenv('REHEARSAL_BMLT_GEO_API_KEY');
    }
}

test('the report names the geocoding provider in its title, its Geocoding line and the JUnit suite', function () {
    expect(rehearseBmltGeo('bmlt_geo', ['scenarios' => ['install']]))->toBe(0);
    expect(rehearsalReport())->toStartWith("# yap release rehearsal, geocoding with BMLT Geo\n")
        ->toContain("- **Geocoding:** BMLT Geo\n")
        ->not->toContain('Google')
        ->and(file_get_contents($this->reportDir . '/rehearsal-junit.xml'))->toContain('<testsuite name="yap release rehearsal, geocoding with BMLT Geo"');
});

test('a rehearsal is on Google Maps by default, also on a release without the setting', function (array $settings) {
    fakeStaging([R_ADMIN_URL . '/api/v1/settings' => Http::response(['settings' => $settings])]);

    expect(runRehearsal(['scenarios' => ['install']]))->toBe(0);
    expect(rehearsalReport())->toStartWith("# yap release rehearsal, geocoding with Google Maps\n")
        ->toContain("- **Geocoding:** Google Maps\n");
})->with([
    'with the setting' => [[['key' => 'geocoding_provider', 'value' => 'google']]],
    'beta7' => [[['key' => 'title', 'value' => 'yap']]],
]);

test('stops before touching a number when staging does not geocode with the chosen provider', function (?string $installed, string $why) {
    expect(rehearseBmltGeo($installed, ['scenarios' => ['install']]))->toBe(1);

    expect(rehearsalReport())->toContain('The staging install geocodes with Google Maps, not BMLT Geo')
        ->toContain($why)
        ->and($this->world->numberUpdates)->toBe([])
        ->and(file_exists($this->snapshot))->toBeFalse();
})->with([
    'a release without the setting' => [null, 'This release has no geocoding_provider setting'],
    'staging set to Google' => ['google', 'REHEARSAL_GEOCODING_PROVIDER'],
]);

test('the BMLT Geo key is masked wherever staging repeats it', function () {
    $failed = rehearseBmltGeo('bmlt_geo', ['scenarios' => ['system-health'], '--no-retry' => true], [
        R_ADMIN_URL . '/api/v1/upgrade' => Http::response(['status' => false, 'message' => 'BMLT Geo rejected geo_rehearsal_key', 'checks' => []]),
        R_ADMIN_URL . '/api/v1/databaseSchema' => Http::response(['pending' => false]),
        R_ADMIN_URL . '/api/v1/webhookFailures' => Http::response(['failures' => [], 'last_7_days' => 0]),
    ]);

    expect($failed)->toBe(1)
        ->and(rehearsalReport())->toContain('BMLT Geo rejected [secret]')->not->toContain('geo_rehearsal_key')
        ->and(file_get_contents($this->reportDir . '/rehearsal-junit.xml'))->toContain('BMLT Geo rejected [secret]')->not->toContain('geo_rehearsal_key');
});

test('--geocoding-rows runs the rows that geocode, along with any scenario given, and no others', function () {
    // Nobody answers and nothing is faked past seeding: the rows fail, but which ran is what counts.
    rehearseBmltGeo('bmlt_geo', ['scenarios' => ['install'], '--geocoding-rows' => true, '--no-retry' => true], [
        R_ADMIN_URL . '/api/v1/voicemail*' => Http::response([], 500),
        R_ADMIN_URL . '/api/v1/reports*' => Http::response([], 500),
        R_ADMIN_URL . '/api/v1/upgrade*' => Http::response([], 500),
        R_ADMIN_URL . '/api/v1/databaseSchema*' => Http::response([], 500),
        R_ADMIN_URL . '/api/v1/webhookFailures*' => Http::response([], 500),
    ]);

    preg_match_all('/^### `([a-z-]+)`/m', rehearsalReport(), $ran);
    expect($ran[1])->toBe(['install', 'meeting-search', 'voice-location-search', 'sms-meeting-search',
        'voicemail-notifications', 'admin-voicemail', 'admin-reports', 'system-health']);
});

test('the run waits after each change to the helpline\'s webhook, and skips a change that changes nothing', function () {
    fakeStaging();
    $placed = 0;
    $this->world->onPlace(function (string $sid) use (&$placed) {
        if ($placed++ === 0) {
            $this->world->setStatus($sid, 'busy'); // the blocklisted call is rejected
        } else {
            $this->world->heard($sid, R_MENU);
        }
    });
    runRehearsal(['scenarios' => ['blocklist'], '--no-retry' => true]);

    expect(rehearsalReport())->toContain('### `blocklist` — ✅ pass');
    // blocklist points the helpline twice, with a different blocklist each time.
    $helplineUpdates = array_filter($this->world->numberUpdates, fn ($u) => str_contains($u['fields']['voiceUrl'] ?? '', 'override_blocklist'));
    expect($helplineUpdates)->toHaveCount(2);
    // One wait per change to the helpline, and none for the other numbers.
    $allHelplineUpdates = array_filter($this->world->numberUpdates, fn ($u) => $u['sid'] === $this->world->numbers[R_HELPLINE]->sid && !str_starts_with($u['fields']['voiceUrl'] ?? '', 'https://original.example/'));
    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 10, count($allHelplineUpdates));
});

test('the wait after a helpline change can be set, or turned off with 0', function () {
    putenv('REHEARSAL_NUMBER_SETTLE_SECONDS=0');
    try {
        expect(RehearsalConfig::fromEnvironment()->numberSettleSeconds)->toBe(0);
        putenv('REHEARSAL_NUMBER_SETTLE_SECONDS=-3');
        expect(RehearsalConfig::fromEnvironment()->numberSettleSeconds)->toBe(0);
    } finally {
        putenv('REHEARSAL_NUMBER_SETTLE_SECONDS');
    }
    expect(RehearsalConfig::fromEnvironment()->numberSettleSeconds)->toBe(10);
});

// --- concurrent-callers ---------------------------------------------------------

const R_SECOND_CALLER = '+15550000005';

/**
 * A world with the fifth number. The first caller presses 1 and volunteer 1
 * answers; then the second presses 1 and yap, seeing volunteer 1 on a call,
 * dials volunteer 2 straight away (#1738). $dialsBusy is yap before #1738: it
 * dials volunteer 1 for the second caller too, finds it busy and rolls over.
 * $crossed puts the second caller on the first call's line as well. As on
 * Twilio, the menu hangs up on a caller who waits there without pressing a
 * key (modelled as: while a volunteer accepts another call).
 */
function concurrentCallersWorld(bool $crossed = false, bool $dialsBusy = false): FakeRehearsalWorld
{
    putenv('REHEARSAL_SECOND_CALLER_NUMBER=' . R_SECOND_CALLER);
    $world = new FakeRehearsalWorld([R_HELPLINE, R_CALLER, R_VOLUNTEER_MAN, R_VOLUNTEER_WOMAN, R_SECOND_CALLER, '+15559999999']);
    app()->instance(Telephony::class, $world);
    app()->instance(Robot::class, $world);

    $sids = [];
    $legs = [];
    $atMenu = [];
    $world->onPlace(function (string $sid, string $from) use ($world, &$sids, &$atMenu) {
        $sids[$from] = $sid;
        $atMenu[$sid] = true;
        $world->heard($sid, R_MENU);
    });
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$sids, &$legs, &$atMenu, $crossed, $dialsBusy) {
        if ($world->calls[$sid]->isOver()) {
            return;
        }
        $from = $world->calls[$sid]->from;
        $isCaller = in_array($from, [R_CALLER, R_SECOND_CALLER], true) && ($sids[$from] ?? null) === $sid;
        if ($isCaller && str_contains($twiml, 'digits="1"')) {
            unset($atMenu[$sid]);
        }
        if (!$isCaller && in_array($sid, $legs, true) && str_contains($twiml, 'digits="1"')) {
            // A volunteer accepting takes long enough for the menu to time out on anyone still at it.
            foreach (array_keys($atMenu) as $waiting) {
                $world->setStatus($waiting, 'completed');
            }
            $atMenu = [];
        } elseif ($isCaller && str_contains($twiml, 'digits="1"') && $from === R_CALLER) {
            $legs['man'] = $world->robotCall('volunteerMale', R_HELPLINE, R_VOLUNTEER_MAN);
            $world->heard($legs['man'], 'You have a call from the helpline, press 1 to accept.');
        } elseif ($isCaller && str_contains($twiml, 'digits="1"')) {
            if ($dialsBusy) {
                $world->robotCall('volunteerMale', R_HELPLINE, R_VOLUNTEER_MAN, 'reject');
            }
            $legs['woman'] = $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN);
            $world->heard($legs['woman'], 'You have a call from the helpline, press 1 to accept.');
            $inbound = fn (string $caller) => array_values(array_filter($world->calls, fn ($c) => $c->from === $caller && $c->direction === 'inbound'))[0];
            $world->conferences = [
                'CF1' => ['name' => '1006_1_1', 'numbers' => [R_CALLER, R_VOLUNTEER_MAN]],
                'CF2' => ['name' => '1006_2_2', 'numbers' => [R_SECOND_CALLER, R_VOLUNTEER_WOMAN]],
            ];
            $world->conferenceCalls = [
                'CF1' => [$inbound(R_CALLER), $world->calls[$legs['man']]],
                'CF2' => [$inbound(R_SECOND_CALLER), $world->calls[$legs['woman']]],
            ];
        } elseif ($isCaller && str_contains($twiml, 'Pineapple')) {
            $world->heard($legs['man'], 'this is the rehearsal first caller pineapple');
        } elseif ($isCaller && str_contains($twiml, 'Blueberry')) {
            $world->heard($legs['woman'], 'this is the rehearsal second caller blueberry');
            if ($crossed) {
                $world->heard($legs['man'], 'this is the rehearsal second caller blueberry');
            }
        } elseif ($sid === ($legs['man'] ?? null) && str_contains($twiml, 'Lighthouse')) {
            $world->heard($sids[R_CALLER], 'this is the rehearsal volunteer 1 lighthouse');
        } elseif ($sid === ($legs['woman'] ?? null) && str_contains($twiml, 'Snowflake')) {
            $world->heard($sids[R_SECOND_CALLER], 'this is the rehearsal volunteer 2 snowflake');
        }
    });
    $world->onHangUp(function (string $sid) use ($world, &$sids, &$legs) {
        if ($sid === ($sids[R_CALLER] ?? null)) {
            $world->setStatus($legs['man'], 'completed');
            unset($world->conferences['CF1']);
        } elseif ($sid === ($sids[R_SECOND_CALLER] ?? null)) {
            $world->setStatus($legs['woman'], 'completed');
            unset($world->conferences['CF2']);
        }
    });
    test()->world = $world;

    return $world;
}

test('concurrent-callers: the first call reaches volunteer 1, the second skips it and goes straight to volunteer 2, and the two stay apart', function () {
    fakeStaging();
    try {
        $world = concurrentCallersWorld();
        $report = rehearseScenario('concurrent-callers');
    } finally {
        putenv('REHEARSAL_SECOND_CALLER_NUMBER');
    }

    expect($report)->toContain('### `concurrent-callers` — ✅ pass')
        ->toContain('the first caller pressed 1; in linear order yap dialed volunteer 1')
        ->toContain('while the first call was live, a second caller rang the helpline and pressed 1: yap skipped volunteer 1, already on the first call, without dialing it, and went straight to volunteer 2')
        ->toContain('connected in two pairs that heard only each other: the first caller and volunteer 1, the second caller and volunteer 2')
        ->toContain('two conferences: 1006_1_1 (the first caller and volunteer 1) and 1006_2_2 (the second caller and volunteer 2)')
        ->toContain('the first caller hung up → yap ended volunteer 1\'s leg only; the second caller still heard volunteer 2')
        ->and(helplineVoiceUrl($world))->toBe('https://original.example/' . R_HELPLINE . '/voice');
    // Both volunteers were one-line phones that tell the robot when their calls end.
    $oneLine = array_filter($world->numberUpdates, fn ($u) => str_contains($u['fields']['voiceUrl'] ?? '', 'behaviour=one-line'));
    expect($oneLine)->toHaveCount(2);
    foreach ($oneLine as $update) {
        expect($update['fields']['statusCallback'])->toContain('action=status')
            ->and($update['fields']['statusCallbackMethod'])->toBe('POST');
    }
    // The second caller is snapshotted and restored like the other numbers.
    expect($world->numbers[R_SECOND_CALLER]->fields['voiceUrl'])->toBe('https://original.example/' . R_SECOND_CALLER . '/voice');
});

test('concurrent-callers: a volunteer who hears both callers fails the row: the calls share a line', function () {
    fakeStaging();
    try {
        concurrentCallersWorld(crossed: true);
        $report = rehearseScenario('concurrent-callers');
    } finally {
        putenv('REHEARSAL_SECOND_CALLER_NUMBER');
    }

    expect($report)->toContain('### `concurrent-callers` — ❌ fail')
        ->toContain('Volunteer 1 heard both callers: the two calls are on one line');
});

test('concurrent-callers: yap dialing volunteer 1 while it is on the first call fails the row, though the call rolls over', function () {
    fakeStaging();
    try {
        concurrentCallersWorld(dialsBusy: true);
        $report = rehearseScenario('concurrent-callers');
    } finally {
        putenv('REHEARSAL_SECOND_CALLER_NUMBER');
    }

    expect($report)->toContain('### `concurrent-callers` — ❌ fail')
        ->toContain('Volunteer 1 was already on the first call, but yap dialed it for the second caller as well');
});

test('concurrent-callers: without a fifth number the row is skipped, and the run is not a pass', function () {
    fakeStaging();

    expect(runRehearsal(['scenarios' => ['concurrent-callers']]))->not->toBe(0)
        ->and(rehearsalReport())->toContain('⏭️ skipped')
        ->toContain('REHEARSAL_SECOND_CALLER_NUMBER is not set');
});

// --- simultaneous-callers (#540) ----------------------------------------------------

test('simultaneous-callers: two callers press 1 at once and yap dials each volunteer once', function () {
    fakeStaging();
    try {
        concurrentCallersWorld();
        $report = rehearseScenario('simultaneous-callers');
    } finally {
        putenv('REHEARSAL_SECOND_CALLER_NUMBER');
    }

    expect($report)->toContain('### `simultaneous-callers` — ✅ pass')
        ->toContain('two callers rang the helpline and pressed 1 at the same moment')
        ->toContain('yap dialed each volunteer once: volunteer 1 for one caller and volunteer 2 for the other, with no busy rollover')
        ->toContain('connected in two pairs that heard only each other: the first caller and volunteer 1, the second caller and volunteer 2')
        ->toContain('two conferences: 1006_1_1 (the first caller and volunteer 1) and 1006_2_2 (the second caller and volunteer 2)');
});

test('simultaneous-callers: yap dialing volunteer 1 for both callers fails the row, though the call rolls over (#540)', function () {
    fakeStaging();
    try {
        concurrentCallersWorld(dialsBusy: true);
        $report = rehearseScenario('simultaneous-callers');
    } finally {
        putenv('REHEARSAL_SECOND_CALLER_NUMBER');
    }

    expect($report)->toContain('### `simultaneous-callers` — ❌ fail')
        ->toContain('yap dialed volunteer 1 for both callers at once (2 calls;')
        ->toContain('(#540)');
});

test('simultaneous-callers: without a fifth number the row is skipped', function () {
    fakeStaging();

    expect(runRehearsal(['scenarios' => ['simultaneous-callers']]))->not->toBe(0)
        ->and(rehearsalReport())->toContain('⏭️ skipped')
        ->toContain('REHEARSAL_SECOND_CALLER_NUMBER is not set');
});

// --- refused-volunteer (#1276) ------------------------------------------------------

const R_BLOCKED = '+15550001276';

/** Volunteer 1 can't be called; yap dials volunteer 2, who joins the caller. */
function refusedVolunteerWorld(array $checks): void
{
    putenv('REHEARSAL_BLOCKED_NUMBER=' . R_BLOCKED);
    fakeStaging([
        R_ADMIN_URL . '/api/v1/upgrade' => Http::response(['status' => true, 'message' => 'Ready To Yap!', 'warnings' => implode(' ', array_column($checks, 'message')), 'checks' => $checks]),
        R_ADMIN_URL . '/api/v1/databaseSchema' => Http::response(['supported' => true, 'pending' => false, 'tables' => []]),
        R_ADMIN_URL . '/api/v1/webhookFailures' => Http::response(['last_7_days' => 0, 'failures' => []]),
    ]);
    $world = test()->world;
    $robot = null;
    $world->onPlace(fn (string $sid) => $world->heard($sid, R_MENU));
    $world->onUpdate(function (string $sid, string $twiml) use ($world, &$robot) {
        if (fromCaller($world, $sid) && str_contains($twiml, 'digits="1"')) {
            $robot = $world->robotCall('volunteerFemale', R_HELPLINE, R_VOLUNTEER_WOMAN);
            $world->heard($robot, 'You have a call from the helpline, press 1 to accept.');
        } elseif (fromCaller($world, $sid) && str_contains($twiml, 'Pineapple')) {
            $world->heard($robot, 'this is the rehearsal caller pineapple');
        } elseif ($sid === $robot && str_contains($twiml, 'Watermelon')) {
            $world->heard(array_key_first($world->calls), 'this is the rehearsal volunteer watermelon');
        }
    });
}

function refusedCallsCheck(string $message): array
{
    return ['id' => 'twilio_refused_calls', 'label' => 'Twilio calls to volunteers', 'status' => 'warn', 'message' => $message];
}

const R_REFUSED_ALERT = 'Twilio refused calls to volunteer number ending in 1276: 21215 Account not authorized to call [number] (once, last 2024-02-19 20:00 UTC).';

test('refused-volunteer: the caller reaches volunteer 2, the alert shows, and system-health expects it', function () {
    try {
        refusedVolunteerWorld([refusedCallsCheck(R_REFUSED_ALERT)]);
        runRehearsal(['scenarios' => ['refused-volunteer', 'system-health'], '--no-retry' => true]);
    } finally {
        putenv('REHEARSAL_BLOCKED_NUMBER');
    }

    expect(rehearsalReport())->toContain('### `refused-volunteer` — ✅ pass')
        ->toContain('System Health: "Twilio refused calls to volunteer number ending in 1276')
        ->toContain('### `system-health` — ✅ pass')
        ->not->toContain('5550001276');
    // The blocked number isn't ours: it is seeded as a volunteer, never repointed.
    Http::assertSent(fn ($request) => str_starts_with($request->url(), R_ADMIN_URL . '/api/v1/volunteers?')
        && $request[0]['volunteer_phone_number'] === R_BLOCKED);
});

test('refused-volunteer fails without the alert, and system-health fails on any other refused number', function () {
    try {
        refusedVolunteerWorld([refusedCallsCheck(R_REFUSED_ALERT . ' ' . str_replace('1276', '0003', R_REFUSED_ALERT))]);
        runRehearsal(['scenarios' => ['refused-volunteer', 'system-health'], '--no-retry' => true]);
    } finally {
        putenv('REHEARSAL_BLOCKED_NUMBER');
    }

    expect(rehearsalReport())->toContain('### `refused-volunteer` — ❌ fail')
        ->toContain('### `system-health` — ❌ fail');
});

test('refused-volunteer: without REHEARSAL_BLOCKED_NUMBER the row is skipped', function () {
    fakeStaging();

    expect(runRehearsal(['scenarios' => ['refused-volunteer']]))->not->toBe(0)
        ->and(rehearsalReport())->toContain('⏭️ skipped')
        ->toContain('REHEARSAL_BLOCKED_NUMBER is not set');
});

test('a staging install in a subfolder is named in the report, and the helpline points at it there', function () {
    fakeStaging();
    putenv('REHEARSAL_BASE_URL=https://staging.ngrok.test/yap');
    try {
        $this->world->onPlace(fn (string $sid) => $this->world->heard($sid, R_MENU));
        $voiceUrls = [];
        $this->world->onPlace(function () use (&$voiceUrls) {
            $voiceUrls[] = helplineVoiceUrl($this->world);
        });
        runRehearsal(['scenarios' => ['blocklist'], '--no-retry' => true]);
    } finally {
        putenv('REHEARSAL_BASE_URL=' . R_REHEARSAL_ENV['REHEARSAL_BASE_URL']);
    }

    expect(rehearsalReport())->toContain('- **Installed under:** /yap/ (a subfolder of the web root)')
        ->and($voiceUrls)->not->toBeEmpty();
    foreach ($voiceUrls as $url) {
        expect($url)->toStartWith('https://staging.ngrok.test/yap/index.php');
    }
});

test('a staging install at the web root has no subfolder line', function () {
    fakeStaging();
    runRehearsal(['scenarios' => ['blocklist'], '--no-retry' => true]);

    expect(rehearsalReport())->not->toContain('Installed under');
});
