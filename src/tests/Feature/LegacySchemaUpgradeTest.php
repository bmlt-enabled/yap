<?php

use App\Http\Middleware\DatabaseMigrations;
use App\Models\User;
use App\Services\DatabaseMigrationService;
use App\Services\LegacySchemaService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * The one-time upgrade of tables from before Laravel (bmlt-enabled/yap#1709).
 *
 * The suite runs on MySQL and MariaDB (the CI database matrix), so these
 * tests build a real legacy schema: the 4.x SQL migrations' tables, in latin1,
 * with event_status in utf8mb4_general_ci as WSZF has it, one MyISAM table,
 * and the index names old installs ended up with. Every test here runs DDL,
 * which commits RefreshDatabase's transaction, so the next test gets a fresh
 * schema again.
 */

const LEGACY_UPGRADE_MIGRATION = '2026_12_08_000000_upgrade_legacy_schema';

/**
 * The tables as yap 4.x's migrations/1.sql to 38.sql left them, plus the
 * columns Laravel migrations since then add to existing tables.
 */
function createLegacyTables(): void
{
    $tables = array_keys(LegacySchemaService::INDEXES);
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        DB::statement("DROP TABLE IF EXISTS `{$table}`");
    }
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');

    $statements = [
        "CREATE TABLE `metrics` (`id` int(11) NOT NULL AUTO_INCREMENT, `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `data` TEXT NOT NULL, `service_body_id` int(10) unsigned, PRIMARY KEY (`id`), UNIQUE INDEX `id_UNIQUE` (`id` ASC))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `conference_participants` (`id` int(11) NOT NULL AUTO_INCREMENT, `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `conferencesid` VARCHAR(100) NOT NULL, `callsid` VARCHAR(100) NOT NULL, `friendlyname` VARCHAR(100) NOT NULL, `role` int(11) NOT NULL,
            PRIMARY KEY (`id`), UNIQUE INDEX `id_UNIQUE` (`id` ASC),
            INDEX `idx_conference_participants_callsid` (`callsid`), INDEX `idx_conference_participants_conferencesid` (`conferencesid`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `config` (`id` int(11) NOT NULL AUTO_INCREMENT, `service_body_id` int(10) unsigned NOT NULL, `data` MEDIUMTEXT NOT NULL,
            `data_type` varchar(45) NOT NULL, `parent_id` int(10) unsigned, `status` int(11) DEFAULT NULL, PRIMARY KEY (`id`),
            UNIQUE KEY `service_body_id_data_type_parent_id_UNIQUE` (`service_body_id`, `data_type`, `parent_id`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `flags` (`id` int(11) NOT NULL AUTO_INCREMENT, `flag_name` varchar(50) NOT NULL, `flag_setting` int(11) NOT NULL,
            `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`), UNIQUE KEY `flag_name_UNIQUE` (`flag_name`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `users` (`id` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(255) CHARACTER SET utf8 NOT NULL,
            `username` varchar(45) NOT NULL, `password` varchar(255) NOT NULL, `permissions` int(11) NOT NULL DEFAULT '0',
            `is_admin` int(11), `created_on` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, `service_bodies` TEXT DEFAULT NULL,
            `auth_source` varchar(16) NOT NULL DEFAULT 'local', PRIMARY KEY (`id`), UNIQUE KEY `username_UNIQUE` (`username`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `records` (`id` int(11) NOT NULL AUTO_INCREMENT, `callsid` varchar(255) NOT NULL, `start_time` timestamp NULL,
            `end_time` timestamp NULL, `from_number` varchar(255) NOT NULL, `to_number` varchar(255) NOT NULL, `payload` longtext,
            `duration` int(11) NOT NULL, `type` int(11) DEFAULT NULL, PRIMARY KEY (`id`), INDEX `idx_records_callsid` (`callsid`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        // WSZF's records_events: indexes named after their columns.
        "CREATE TABLE `records_events` (`id` int(11) NOT NULL AUTO_INCREMENT, `callsid` varchar(255) NOT NULL, `event_time` timestamp NULL,
            `event_id` int(11) NOT NULL, `service_body_id` int(11) DEFAULT NULL, `meta` TEXT DEFAULT NULL, `type` int(11) DEFAULT NULL,
            PRIMARY KEY (`id`), INDEX `service_body_id` (`service_body_id`), INDEX `callsid` (`callsid`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `alerts` (`id` int(11) NOT NULL AUTO_INCREMENT, `timestamp` timestamp NULL, `alert_id` int(11) NOT NULL,
            `payload` longtext, `status` INT(11) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=latin1",
        // Hosts that defaulted to MyISAM.
        "CREATE TABLE `cache` (`id` bigint(11) NOT NULL AUTO_INCREMENT, `key` longtext, `value` longtext, `expiry` int(11),
            PRIMARY KEY (`id`)) ENGINE=MyISAM DEFAULT CHARSET=latin1",
        "CREATE TABLE `cache_records_conference_participants` (`parent_callsid` varchar(100), `callsid` varchar(100), `guid` varchar(36),
            `service_body_id` int(11) default null, INDEX `idx_rcp_parent_callsid` (`callsid`), INDEX `idx_rcp_parent_parent_callsid` (`parent_callsid`))
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        // Created without a charset, so it took the server default: WSZF's utf8mb4_general_ci.
        "CREATE TABLE `event_status` (`id` bigint(11) NOT NULL AUTO_INCREMENT, `callsid` varchar(255) DEFAULT NULL, `status` int(11) DEFAULT NULL,
            `event_id` int(11) DEFAULT NULL, `created_at` timestamp NULL, `updated_at` timestamp NULL, PRIMARY KEY (`id`))
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `sessions` (`callsid` varchar(255) NOT NULL, `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, `pin` int(11) NOT NULL)
            ENGINE=InnoDB DEFAULT CHARSET=latin1",
        "CREATE TABLE `migrations` (`id` int(11) NOT NULL AUTO_INCREMENT, `version` varchar(45) DEFAULT NULL,
            `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=latin1",
    ];

    foreach ($statements as $statement) {
        DB::statement($statement);
    }

    // A table Laravel created, under a different collation.
    DB::statement('ALTER TABLE `webhook_failures` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');

    DB::table('migrations_v2')->where('migration', LEGACY_UPGRADE_MIGRATION)->delete();
}

function seedLegacyRows(): void
{
    DB::table('records')->insert([
        'callsid' => 'CA-legacy-voicemail', 'start_time' => '2026-01-01 10:00:00', 'end_time' => '2026-01-01 10:05:00',
        'from_number' => '+15555550100', 'to_number' => '+15555550199', 'payload' => '{}', 'duration' => 300, 'type' => 1,
    ]);
    DB::table('records_events')->insert([
        'callsid' => 'CA-legacy-voicemail', 'event_time' => '2026-01-01 10:04:00', 'event_id' => 4,
        'service_body_id' => 44, 'meta' => '{"caller":"José Peña"}', 'type' => 1,
    ]);
    // Hidden by a 4.x delete (EventStatusId::VOICEMAIL_DELETED).
    DB::table('event_status')->insert(['callsid' => 'CA-legacy-voicemail', 'status' => 1, 'event_id' => 4]);
    DB::table('sessions')->insert(['callsid' => 'CA-legacy-voicemail', 'pin' => 1234567]);
    DB::table('users')->insert(['name' => 'Zoë Admin', 'username' => 'zoe', 'password' => '', 'is_admin' => 1]);
}

/**
 * Engine, collation and indexes of every Yap table that exists. Index names
 * are compared case-insensitively, as MySQL compares them: 4.x's id_UNIQUE
 * is the same index as a fresh install's id_unique.
 *
 * @return array<string, array{engine: string, collation: string, columns: list<string>, indexes: array<string, string>}>
 */
function schemaSnapshot(): array
{
    $database = DB::connection()->getDatabaseName();
    $snapshot = [];

    foreach (app(LegacySchemaService::class)->tables() as $table) {
        $info = DB::selectOne(
            'SELECT ENGINE AS engine, TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, $table]
        );
        if ($info === null) {
            continue;
        }

        $columns = collect(DB::select(
            'SELECT DISTINCT COLLATION_NAME AS collation FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLLATION_NAME IS NOT NULL',
            [$database, $table]
        ))->pluck('collation')->sort()->values()->all();

        $indexes = collect(DB::select(
            'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS col FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$database, $table]
        ))->groupBy(fn ($row) => strtolower($row->name))
            ->map(fn ($rows) => ((int) $rows->first()->non_unique === 0 ? 'unique ' : '') . $rows->pluck('col')->implode(','))
            ->sortKeys()
            ->all();

        $snapshot[$table] = [
            'engine' => $info->engine,
            'collation' => $info->collation,
            'columns' => $columns,
            'indexes' => $indexes,
        ];
    }

    return $snapshot;
}

function signInTopLevelAdmin(): void
{
    Sanctum::actingAs(User::factory()->admin()->make());
}

test('a fresh install needs no upgrade and records the admin migration', function () {
    expect(app(LegacySchemaService::class)->plan())->toBe([]);
    expect(DB::table('migrations_v2')->where('migration', LEGACY_UPGRADE_MIGRATION)->exists())->toBeTrue();

    foreach (schemaSnapshot() as $table => $schema) {
        expect($schema['engine'])->toBe('InnoDB', $table)
            ->and($schema['collation'])->toBe('utf8mb4_unicode_ci', $table)
            // MariaDB may store JSON as LONGTEXT COLLATE utf8mb4_bin.
            ->and(array_values(array_diff($schema['columns'], ['utf8mb4_bin'])))->toBeIn([[], ['utf8mb4_unicode_ci']], $table);
    }
});

test('the index list matches what the create migrations build', function () {
    $snapshot = schemaSnapshot();

    foreach (LegacySchemaService::INDEXES as $table => $indexes) {
        $expected = collect($indexes)
            ->mapWithKeys(fn ($index, $name) => [
                strtolower($name) => ($index['unique'] ? 'unique ' : '') . implode(',', $index['columns']),
            ])
            ->sortKeys()
            ->all();
        $actual = collect($snapshot[$table]['indexes'])->except('primary')->all();

        expect($actual)->toBe($expected, "{$table}: LegacySchemaService::INDEXES and the create migration disagree");
    }
});

test('an old install upgraded from System Health matches a fresh install', function () {
    $fresh = schemaSnapshot();

    createLegacyTables();
    seedLegacyRows();

    $service = app(LegacySchemaService::class);
    $plan = collect($service->plan())->keyBy('table');
    expect($plan->keys()->all())->toContain('records_events', 'event_status', 'cache', 'metrics', 'webhook_failures')
        ->and($plan['cache']['engine'])->toBeTrue()
        ->and($plan['event_status']['convert'])->toBeTrue()
        ->and($plan['event_status']['add_indexes'])->toHaveKey('idx_event_status_callsid_event_id')
        ->and($plan['records_events']['drop_indexes'])->toEqualCanonicalizing(['callsid', 'service_body_id'])
        ->and($plan['conference_participants']['drop_indexes'])->toBe(['id_UNIQUE'])
        ->and($plan['webhook_failures']['add_indexes'])->toBe([]);

    signInTopLevelAdmin();
    $this->getJson('/api/v1/databaseSchema')
        ->assertOk()
        ->assertJsonPath('supported', true)
        ->assertJsonPath('pending', true);

    // System Health upgrades one table per request.
    foreach ($plan->keys() as $table) {
        $this->postJson('/api/v1/databaseSchema/upgrade', ['table' => $table])
            ->assertOk()
            ->assertJsonPath('failed', [])
            ->assertJsonPath('upgraded.0.table', $table);
    }

    expect(schemaSnapshot())->toBe($fresh);
    expect(DB::table('records_events')->value('meta'))->toBe('{"caller":"José Peña"}');
    expect(DB::table('users')->where('username', 'zoe')->value('name'))->toBe('Zoë Admin');
    expect(DB::table('migrations_v2')->where('migration', LEGACY_UPGRADE_MIGRATION)->exists())->toBeTrue();

    // A second run changes nothing.
    $this->postJson('/api/v1/databaseSchema/upgrade')
        ->assertOk()
        ->assertJsonPath('upgraded', [])
        ->assertJsonPath('pending', false)
        ->assertJsonPath('tables', []);
    expect(schemaSnapshot())->toBe($fresh);
});

test('the voicemail list and restore join the upgraded tables on callsid', function () {
    createLegacyTables();
    seedLegacyRows();

    app(LegacySchemaService::class)->upgrade();

    signInTopLevelAdmin();
    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('hidden_count', 1);

    $this->postJson('/api/v1/voicemail/restore?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('restored', 1);

    $this->getJson('/api/v1/voicemail?serviceBodyId=44')
        ->assertOk()
        ->assertJsonPath('data.0.callsid', 'CA-legacy-voicemail')
        ->assertJsonPath('data.0.pin', 1234567)
        ->assertJsonPath('hidden_count', 0);
});

test('artisan migrate runs the upgrade too', function () {
    createLegacyTables();

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();

    expect(app(LegacySchemaService::class)->plan())->toBe([]);
    expect(DB::table('migrations_v2')->where('migration', LEGACY_UPGRADE_MIGRATION)->exists())->toBeTrue();
});

test('the request middleware never converts an old install', function () {
    createLegacyTables();

    app(DatabaseMigrationService::class)->runSafePendingMigrations();

    expect(app(LegacySchemaService::class)->plan())->not->toBe([]);
    expect(app(DatabaseMigrationService::class)->pendingAdminMigrationNames())->toBe([LEGACY_UPGRADE_MIGRATION]);
});

test('LATEST_MIGRATION is the newest migration the middleware runs itself', function () {
    $automatic = collect(glob(database_path('migrations/*.php')))
        ->map(fn ($file) => basename($file, '.php'))
        ->reject(fn ($name) => in_array($name, DatabaseMigrationService::ADMIN_MIGRATIONS, true))
        ->sort()
        ->last();

    expect(DatabaseMigrations::LATEST_MIGRATION)->toBe($automatic);
});

test('an index an operator added on other columns is kept', function () {
    createLegacyTables();
    DB::statement('ALTER TABLE `records` ADD INDEX `operator_from_number` (`from_number`)');

    app(LegacySchemaService::class)->upgrade();

    expect(schemaSnapshot()['records']['indexes'])->toHaveKey('operator_from_number');
    expect(app(LegacySchemaService::class)->plan())->toBe([]);
});

test('a table that fails to upgrade is reported and the rest still run', function () {
    createLegacyTables();
    // Duplicate flag names: the unique index a fresh install has can't be added.
    DB::statement('ALTER TABLE `flags` DROP INDEX `flag_name_UNIQUE`');
    DB::table('flags')->insert([
        ['flag_name' => 'dup', 'flag_setting' => 1],
        ['flag_name' => 'dup', 'flag_setting' => 2],
    ]);

    $result = app(LegacySchemaService::class)->upgrade();

    expect(collect($result['failed'])->pluck('table')->all())->toBe(['flags']);
    expect(collect(app(LegacySchemaService::class)->plan())->pluck('table')->all())->toBe(['flags']);
    expect(app(DatabaseMigrationService::class)->pendingAdminMigrationNames())->toBe([LEGACY_UPGRADE_MIGRATION]);
});

test('only top-level admins can see or run the upgrade', function () {
    Sanctum::actingAs(User::factory()->make());

    $this->getJson('/api/v1/databaseSchema')->assertStatus(403);
    $this->postJson('/api/v1/databaseSchema/upgrade')->assertStatus(403);
});

test('an unknown table is rejected', function () {
    signInTopLevelAdmin();

    $this->postJson('/api/v1/databaseSchema/upgrade', ['table' => 'users; DROP TABLE records'])->assertStatus(422);
});

test('System Health warns until the upgrade has run', function () {
    createLegacyTables();

    $check = collect(app(\App\Services\Preflight\PreflightService::class)->run()['checks'])->firstWhere('id', 'database_schema');

    expect($check['passed'])->toBeFalse()
        ->and($check['blocking'])->toBeFalse()
        ->and($check['message'])->toContain('records_events');
});
