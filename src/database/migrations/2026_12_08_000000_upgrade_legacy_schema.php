<?php

use App\Services\LegacySchemaService;
use Illuminate\Database\Migrations\Migration;

/**
 * Bring tables from before Laravel up to a fresh install's engine, character
 * set, collation and indexes (bmlt-enabled/yap#1709).
 *
 * This is an admin migration (DatabaseMigrationService::ADMIN_MIGRATIONS).
 * Converting a large table blocks writes to it for as long as the copy takes,
 * so the request middleware never runs it while there is work to do: an admin
 * runs it from System Health. When every table already matches (a fresh
 * install), the middleware records it, since running it changes nothing.
 * php artisan migrate runs it like any other migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $result = app(LegacySchemaService::class)->upgrade();

        if ($result['locked']) {
            throw new RuntimeException('Another database upgrade is already running.');
        }

        if ($result['failed'] !== []) {
            throw new RuntimeException(implode('; ', array_map(
                fn (array $failure) => $failure['table'] . ': ' . $failure['error'],
                $result['failed']
            )));
        }
    }

    public function down(): void
    {
        // Nothing to undo: the old character sets and engines were never wanted.
    }
};
