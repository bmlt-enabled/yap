<?php

use Illuminate\Support\Facades\DB;

// docker/rehearsal/sanitize.php against yap's current schema (the test
// database, migrated): what an upgraded copy of a real install keeps, and
// what it must lose before any rehearsal call is placed.

require_once __DIR__ . '/../../../../docker/rehearsal/sanitize.php';

const SANITIZE_ADMIN = 'rehearsal-admin';

/** @return list<string> */
function schemaTables(): array
{
    return DB::connection()->getPdo()
        ->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
        ->fetchAll(PDO::FETCH_COLUMN);
}

/** A real install's rows in every table sanitize.php touches. */
function seedRealInstall(): array
{
    $admin = DB::table('users')->insertGetId(['name' => 'Rehearsal', 'username' => SANITIZE_ADMIN, 'password' => hash('sha256', 'rehearsal-pass'), 'permissions' => 0, 'is_admin' => 1]);
    $real = DB::table('users')->insertGetId(['name' => 'Real admin', 'username' => 'real-admin', 'password' => hash('sha256', 'real-pass'), 'permissions' => 0, 'is_admin' => 1]);
    foreach ([$admin, $real] as $id) {
        DB::table('personal_access_tokens')->insert(['tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $id, 'name' => 'API Token', 'token' => hash('sha256', "token-{$id}"), 'abilities' => '["*"]']);
    }
    DB::table('sessions')->insert(['callsid' => 'CA1', 'pin' => 1234567]);
    DB::table('config')->insert(['service_body_id' => 1006, 'data' => '[{"volunteer_phone_number":"+15550001111"}]', 'data_type' => '_YAP_VOLUNTEERS_V2_']);
    DB::table('records')->insert(['callsid' => 'CA1', 'from_number' => '+15550002222', 'to_number' => '+15550003333', 'start_time' => now(), 'end_time' => now(), 'payload' => '{}', 'duration' => 10]);
    DB::table('records_events')->insert(['callsid' => 'CA1', 'event_id' => 1, 'event_time' => now(), 'service_body_id' => 1006]);

    return ['admin' => $admin, 'real' => $real];
}

test('every table in yap\'s schema is classified as cleared, locked or kept', function () {
    $classified = [...array_keys(YAP_REHEARSAL_CONTACT_TABLES), ...array_keys(YAP_REHEARSAL_CREDENTIAL_TABLES), ...YAP_REHEARSAL_KEPT_TABLES];

    // A new table must be added to one of the lists in sanitize.php: does it
    // hold anything that could reach a real person or let a real account in?
    expect(array_values(array_diff(schemaTables(), $classified)))->toBe([]);
});

test('the contact tables sanitize.php empties all exist in yap\'s schema', function () {
    // A renamed table would otherwise be skipped as "no such table".
    expect(array_values(array_diff(array_keys(YAP_REHEARSAL_CONTACT_TABLES), schemaTables())))->toBe([]);
});

test('an upgraded copy keeps no contacts, and only the rehearsal admin can sign in', function () {
    $ids = seedRealInstall();
    $realHash = DB::table('users')->where('id', $ids['real'])->value('password');

    $done = yapRehearsalSanitize(DB::connection()->getPdo(), SANITIZE_ADMIN, false);

    foreach (array_keys(YAP_REHEARSAL_CONTACT_TABLES) as $table) {
        expect(DB::table($table)->count())->toBe(0, "{$table} still has rows");
    }
    expect(DB::table('sessions')->count())->toBe(0)
        ->and(DB::table('users')->count())->toBe(2)
        ->and(DB::table('users')->where('id', $ids['real'])->value('password'))->not->toBe($realHash)->toHaveLength(64)
        ->and(DB::table('users')->where('id', $ids['admin'])->value('password'))->toBe(hash('sha256', 'rehearsal-pass'))
        ->and(DB::table('personal_access_tokens')->pluck('tokenable_id')->all())->toBe([$ids['admin']])
        ->and($done)->toContain('cleared records');
});

test('--credentials locks the accounts out and leaves the rest for after the upgrade', function () {
    $ids = seedRealInstall();
    $realHash = DB::table('users')->where('id', $ids['real'])->value('password');

    yapRehearsalSanitize(DB::connection()->getPdo(), SANITIZE_ADMIN, true);

    expect(DB::table('users')->where('id', $ids['real'])->value('password'))->not->toBe($realHash)
        ->and(DB::table('sessions')->count())->toBe(0)
        ->and(DB::table('config')->count())->toBe(1)
        ->and(DB::table('records')->count())->toBe(1);
});

test('an upgraded copy has BMLT sign-in off until it is cleared, then on', function () {
    $dir = sys_get_temp_dir() . '/rehearsal-bmlt-' . uniqid();
    mkdir($dir);
    file_put_contents("{$dir}/old.php", "<?php\nstatic \$title = 'Old helpline';\nstatic \$bmlt_auth = true;\n");
    $read = fn () => (static function (string $file) {
        include $file;

        return get_defined_vars();
    })("{$dir}/config.php");
    try {
        // The real write-config.php, as the entrypoint runs it before Apache starts.
        $process = proc_open([PHP_BINARY, __DIR__ . '/../../../../docker/rehearsal/write-config.php', "{$dir}/config.php", "{$dir}/old.php"], [2 => ['pipe', 'w']], $pipes, null, ['PATH' => getenv('PATH')]);
        $log = stream_get_contents($pipes[2]);
        expect(proc_close($process))->toBe(0, $log)
            ->and($read())->toMatchArray(['title' => 'Old helpline', 'bmlt_auth' => false]);

        expect(yapRehearsalUnlockBmltLogin("{$dir}/config.php"))->toBeTrue()
            ->and($read())->toHaveKey('title')->not->toHaveKey('bmlt_auth')
            // Once is enough; a fresh install's config.php has no lock to lift.
            ->and(yapRehearsalUnlockBmltLogin("{$dir}/config.php"))->toBeFalse();
    } finally {
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
});

test('install.json records that the copy was cleared, keeping what it held', function () {
    $file = tempnam(sys_get_temp_dir(), 'install');
    file_put_contents($file, '{"ok":true,"mode":"upgrade"}');

    yapRehearsalMarkSanitized($file);

    expect(json_decode(file_get_contents($file), true))->toBe(['ok' => true, 'mode' => 'upgrade', 'sanitized' => true]);
    unlink($file);
});
