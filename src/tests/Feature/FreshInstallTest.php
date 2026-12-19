<?php

use App\Http\Middleware\DatabaseMigrations;
use App\Services\DatabaseMigrationService;
use App\Services\LegacySchemaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A zip install has no artisan: the first web request has to create the whole
 * schema, the migrations table included (bmlt-enabled/yap#1724).
 *
 * These tests drop tables. RefreshDatabase sees that the DDL committed its
 * transaction and re-runs migrate:fresh before the next test (tests/Pest.php).
 * migrate:fresh only wipes a database that has a migrations table, so one left
 * without it is emptied here.
 */
afterEach(function () {
    if (!Schema::hasTable('migrations_v2')) {
        Schema::dropAllTables();
    }
});

/**
 * @return list<string>
 */
function allMigrationNames(): array
{
    return collect(glob(database_path('migrations/*.php')))
        ->map(fn ($file) => basename($file, '.php'))
        ->sort()
        ->values()
        ->all();
}

/**
 * @return list<string>
 */
function recordedMigrationNames(): array
{
    return DB::table('migrations_v2')->orderBy('migration')->pluck('migration')->all();
}

/**
 * @return list<string>
 */
function sortedTableNames(): array
{
    return collect(Schema::getTables(DB::connection()->getDatabaseName()))
        ->pluck('name')
        ->sort()
        ->values()
        ->all();
}

/**
 * Leave only the tables Yap had before Laravel, as on an install that old.
 */
function dropLaravelTables(): void
{
    foreach ([...LegacySchemaService::LARAVEL_TABLES, 'migrations_v2'] as $table) {
        Schema::dropIfExists($table);
    }
}

/**
 * The service as it would be with $migration listed as destructive; the real
 * list is empty.
 */
function serviceWithDestructiveMigration(): DatabaseMigrationService
{
    return new class (app('migrator'), app(LegacySchemaService::class)) extends DatabaseMigrationService {
        public const DESTRUCTIVE_MIGRATIONS = ['2026_11_03_000000_add_auth_source_to_users_table'];
    };
}

test('the first request on an empty database creates the schema', function () {
    $migrated = sortedTableNames();
    Schema::dropAllTables();
    expect(sortedTableNames())->toBe([]);

    $this->get('/ping')->assertStatus(200)->assertSee('PONG');

    expect(sortedTableNames())->toBe($migrated);
    expect(recordedMigrationNames())->toBe(allMigrationNames());
    expect(app(DatabaseMigrations::class)->migrationsShouldRun())->toBeFalse();

    $this->get('/api/v1/version')->assertStatus(200);
});

test('an install whose tables predate the migrations table keeps its data', function () {
    DB::table('users')->insert(['name' => 'Old Admin', 'username' => 'old', 'password' => '', 'is_admin' => 1]);
    dropLaravelTables();

    $this->get('/ping')->assertStatus(200);

    expect(DB::table('users')->where('username', 'old')->exists())->toBeTrue();
    expect(recordedMigrationNames())->toBe(allMigrationNames());
});

test('a destructive migration runs by itself on an empty database', function () {
    Schema::dropAllTables();
    $service = serviceWithDestructiveMigration();
    app()->instance(DatabaseMigrationService::class, $service);

    expect($service->pendingDestructiveMigrationNames())->toBe([]);

    $this->get('/ping')->assertStatus(200);

    expect(recordedMigrationNames())->toBe(allMigrationNames());
    expect($service->pendingDestructiveMigrationNames())->toBe([]);
});

test('a destructive migration still waits for the operator when tables exist without a migrations table', function () {
    dropLaravelTables();
    $service = serviceWithDestructiveMigration();
    app()->instance(DatabaseMigrationService::class, $service);

    $this->get('/ping')->assertStatus(503);

    expect($service->pendingDestructiveMigrationNames())->toBe($service::DESTRUCTIVE_MIGRATIONS);
    expect(Schema::hasTable('migrations_v2'))->toBeFalse();
});
