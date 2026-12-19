<?php

namespace App\Services;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DatabaseMigrationService
{
    /**
     * Migration basenames that alter or drop primary keys or otherwise require
     * operator opt-in. These must be applied manually via php artisan migrate,
     * except on a fresh install, which has no data to lose.
     *
     * @var list<string>
     */
    public const DESTRUCTIVE_MIGRATIONS = [];

    /**
     * Migration basenames an admin runs from System Health because they can
     * hold table locks for minutes on a large database. Unlike destructive
     * migrations they don't block requests: the app works on the old schema
     * until they run. The middleware runs one itself only when it has nothing
     * to do (a fresh install), so it gets recorded.
     *
     * @var list<string>
     */
    public const ADMIN_MIGRATIONS = [
        '2026_12_08_000000_upgrade_legacy_schema',
    ];

    private Migrator $migrator;

    public function __construct(Migrator $migrator, private LegacySchemaService $legacySchema)
    {
        $this->migrator = $migrator;
    }

    public function pendingMigrationNames(): array
    {
        $files = $this->migrator->getMigrationFiles($this->migrationPath());
        // Until the first request has migrated an empty database, there is no
        // migrations table to read (bmlt-enabled/yap#1724).
        $ran = $this->migrator->repositoryExists() ? $this->migrator->getRepository()->getRan() : [];

        return array_values(array_diff(array_keys($files), $ran));
    }

    /**
     * Destructive migrations the operator has to run. None on a fresh install:
     * runSafePendingMigrations() runs them there.
     */
    public function pendingDestructiveMigrationNames(): array
    {
        $pending = array_values(array_intersect(
            $this->pendingMigrationNames(),
            static::DESTRUCTIVE_MIGRATIONS
        ));

        return $pending !== [] && $this->isFreshInstall() ? [] : $pending;
    }

    public function pendingSafeMigrationNames(): array
    {
        return array_values(array_diff(
            $this->pendingMigrationNames(),
            static::DESTRUCTIVE_MIGRATIONS,
            self::ADMIN_MIGRATIONS
        ));
    }

    public function pendingAdminMigrationNames(): array
    {
        return array_values(array_intersect(
            $this->pendingMigrationNames(),
            self::ADMIN_MIGRATIONS
        ));
    }

    /**
     * Record pending admin migrations once the schema needs nothing from them,
     * so a fresh install, or an install an admin just upgraded, isn't left with
     * one pending forever. Running one then changes nothing.
     */
    public function recordAdminMigrationsIfUpToDate(): void
    {
        $pending = $this->pendingAdminMigrationNames();
        if (empty($pending) || !$this->legacySchema->isUpToDate()) {
            return;
        }

        foreach ($pending as $migration) {
            $this->migrator->run([$this->migrationFile($migration)], ['force' => true]);
        }
    }

    /**
     * Run pending safe migrations, and on a fresh install the destructive ones
     * too. Creates the migrations table when there is none, as artisan migrate
     * does: a zip install has no artisan. Caller must hold the
     * yap-db-migrations advisory lock.
     */
    public function runSafePendingMigrations(): void
    {
        $migrations = $this->isFreshInstall()
            ? array_values(array_diff($this->pendingMigrationNames(), self::ADMIN_MIGRATIONS))
            : $this->pendingSafeMigrationNames();

        if (!$this->migrator->repositoryExists()) {
            $this->migrator->getRepository()->createRepository();
        }

        foreach ($migrations as $migration) {
            Log::warning("Auto-running database migration: {$migration}");
            $this->migrator->run([$this->migrationFile($migration)], ['force' => true]);
        }

        $this->recordAdminMigrationsIfUpToDate();
    }

    /**
     * No migrations table and none of Yap's tables. A missing migrations table
     * alone isn't enough: an install from before Laravel has data but no
     * migrations_v2. Tables of other apps sharing the database don't count.
     */
    private function isFreshInstall(): bool
    {
        if ($this->migrator->repositoryExists()) {
            return false;
        }

        foreach ($this->legacySchema->tables() as $table) {
            if (Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    private function migrationFile(string $migration): string
    {
        return $this->migrationPath() . DIRECTORY_SEPARATOR . $migration . '.php';
    }

    private function migrationPath(): string
    {
        return database_path('migrations');
    }
}
