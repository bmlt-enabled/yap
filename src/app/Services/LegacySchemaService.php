<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings tables that predate Laravel up to the schema a fresh install gets
 * (bmlt-enabled/yap#1709).
 *
 * Every create_* migration is guarded by Schema::hasTable(), so on an old
 * database it does nothing and the table keeps whatever engine, character set,
 * collation and indexes it was created with. A latin1 or utf8mb4_general_ci
 * callsid column joined to a utf8mb4_unicode_ci one can't use its index, and
 * two utf8mb4 collations can't be compared at all (error 1267).
 *
 * plan() reads information_schema and lists, per table, what differs from a
 * fresh install. upgrade() applies it with one ALTER TABLE per table, so each
 * table is rewritten at most once. A table that already matches is skipped,
 * so a fresh install or a second run changes nothing.
 *
 * Converting the character set copies the whole table and blocks writes to it
 * while it runs, so this never runs from the automatic migrations an incoming
 * webhook triggers. An admin runs it from System Health
 * (DatabaseSchemaController); see DatabaseMigrationService::ADMIN_MIGRATIONS.
 */
class LegacySchemaService
{
    public const ENGINE = 'InnoDB';

    private const LOCK_NAME = 'yap-db-schema-upgrade';

    /**
     * Secondary indexes a fresh install creates on each table that an old
     * install may already have. Keep in step with the create_* migrations
     * (LegacySchemaUpgradeTest compares the two).
     *
     * @var array<string, array<string, array{columns: list<string>, unique: bool}>>
     */
    public const INDEXES = [
        'alerts' => [],
        'cache' => [],
        'cache_records_conference_participants' => [
            'idx_rcp_parent_parent_callsid' => ['columns' => ['parent_callsid'], 'unique' => false],
            'idx_rcp_parent_callsid' => ['columns' => ['callsid'], 'unique' => false],
            'idx_rcp_guid' => ['columns' => ['guid'], 'unique' => false],
        ],
        'conference_participants' => [
            'idx_conference_participants_conferencesid' => ['columns' => ['conferencesid'], 'unique' => false],
            'idx_conference_participants_callsid' => ['columns' => ['callsid'], 'unique' => false],
        ],
        'config' => [
            'service_body_id_data_type_parent_id_unique' => [
                'columns' => ['service_body_id', 'data_type', 'parent_id'],
                'unique' => true,
            ],
        ],
        'event_status' => [
            'id_unique' => ['columns' => ['id'], 'unique' => true],
            'idx_event_status_callsid_event_id' => ['columns' => ['callsid', 'event_id'], 'unique' => false],
        ],
        'flags' => [
            'flag_name_unique' => ['columns' => ['flag_name'], 'unique' => true],
        ],
        'metrics' => [
            'id_metrics_unique' => ['columns' => ['id'], 'unique' => true],
        ],
        'migrations' => [],
        'records' => [
            'idx_records_callsid' => ['columns' => ['callsid'], 'unique' => false],
            'idx_records_start_time' => ['columns' => ['start_time'], 'unique' => false],
        ],
        'records_events' => [
            'idx_records_events_callsid' => ['columns' => ['callsid'], 'unique' => false],
            'idx_records_events_service_body_id' => ['columns' => ['service_body_id'], 'unique' => false],
            'idx_records_events_event_time' => ['columns' => ['event_time'], 'unique' => false],
        ],
        'sessions' => [
            'idx_sessions_callsid' => ['columns' => ['callsid'], 'unique' => false],
            'idx_sessions_pin' => ['columns' => ['pin'], 'unique' => false],
        ],
        'users' => [
            'username_unique' => ['columns' => ['username'], 'unique' => true],
        ],
    ];

    /**
     * Tables Laravel migrations create with Schema::create(). They always get
     * the right indexes, but their engine and collation are still checked.
     */
    public const LARAVEL_TABLES = [
        'chat_sessions',
        'fake_twilio_calls',
        'fake_twilio_conference_participants',
        'fake_twilio_requests',
        'laravel_sessions',
        'personal_access_tokens',
        'webhook_failures',
    ];

    public function supported(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function charset(): string
    {
        return DB::connection()->getConfig('charset') ?: 'utf8mb4';
    }

    public function collation(): string
    {
        return DB::connection()->getConfig('collation') ?: 'utf8mb4_unicode_ci';
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [
            ...array_keys(self::INDEXES),
            config('database.migrations'),
            ...self::LARAVEL_TABLES,
        ];
    }

    /**
     * What each existing Yap table needs to match a fresh install. Tables that
     * already match are left out, so an empty array means nothing to do.
     *
     * @return list<array{
     *     table: string,
     *     rows: int,
     *     engine: bool,
     *     convert: bool,
     *     drop_indexes: list<string>,
     *     add_indexes: array<string, array{columns: list<string>, unique: bool}>,
     *     changes: list<string>
     * }>
     */
    public function plan(?string $only = null): array
    {
        if (!$this->supported()) {
            return [];
        }

        $tables = $this->tables();
        if ($only !== null) {
            $tables = array_values(array_intersect($tables, [$only]));
        }
        if ($tables === []) {
            return [];
        }

        $database = DB::connection()->getDatabaseName();
        $placeholders = implode(',', array_fill(0, count($tables), '?'));

        // MySQL 8 caches TABLE_ROWS for up to a day; the row counts System
        // Health shows should be current. MariaDB has no such variable.
        try {
            DB::statement('SET SESSION information_schema_stats_expiry = 0');
        } catch (Throwable) {
        }

        $tableInfo = collect(DB::select(
            "SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_COLLATION AS collation, TABLE_ROWS AS row_estimate
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME IN ($placeholders)",
            [$database, ...$tables]
        ))->keyBy(fn ($row) => strtolower($row->name));

        // A column in the binary collation of the right character set is
        // deliberate (MariaDB can store JSON as LONGTEXT COLLATE utf8mb4_bin),
        // not a leftover, so it doesn't call for a conversion.
        $wrongColumns = collect(DB::select(
            "SELECT TABLE_NAME AS name, COUNT(*) AS columns_count
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ($placeholders)
               AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME NOT IN (?, ?)
             GROUP BY TABLE_NAME",
            [$database, ...$tables, $this->collation(), $this->charset() . '_bin']
        ))->keyBy(fn ($row) => strtolower($row->name));

        $indexes = $this->indexesByTable($database, $tables);

        $plan = [];
        foreach ($tables as $table) {
            $info = $tableInfo->get(strtolower($table));
            if ($info === null) {
                continue;
            }

            $engine = strcasecmp((string) $info->engine, self::ENGINE) !== 0;
            $convert = strcasecmp((string) $info->collation, $this->collation()) !== 0
                || $wrongColumns->has(strtolower($table));

            [$drop, $add] = $this->indexChanges(
                self::INDEXES[$table] ?? null,
                $indexes[strtolower($table)] ?? []
            );

            if (!$engine && !$convert && $drop === [] && $add === []) {
                continue;
            }

            $changes = [];
            if ($engine) {
                $changes[] = sprintf('Change engine from %s to %s', $info->engine ?? 'unknown', self::ENGINE);
            }
            if ($convert) {
                $changes[] = sprintf('Convert from %s to %s', $info->collation ?? 'unknown', $this->collation());
            }
            foreach ($drop as $name) {
                $changes[] = sprintf('Drop duplicate index %s', $name);
            }
            foreach ($add as $name => $index) {
                $changes[] = sprintf(
                    'Add %sindex %s (%s)',
                    $index['unique'] ? 'unique ' : '',
                    $name,
                    implode(', ', $index['columns'])
                );
            }

            $plan[] = [
                'table' => $table,
                'rows' => (int) $info->row_estimate,
                'engine' => $engine,
                'convert' => $convert,
                'drop_indexes' => $drop,
                'add_indexes' => $add,
                'changes' => $changes,
            ];
        }

        return $plan;
    }

    public function isUpToDate(): bool
    {
        return $this->plan() === [];
    }

    /**
     * Apply the plan, one ALTER TABLE per table. A table that fails (for
     * example a unique index that existing rows violate) is reported and the
     * rest still run.
     *
     * @return array{
     *     upgraded: list<array{table: string, seconds: float, changes: list<string>}>,
     *     failed: list<array{table: string, error: string}>,
     *     locked: bool
     * }
     */
    public function upgrade(?string $only = null): array
    {
        $result = ['upgraded' => [], 'failed' => [], 'locked' => false];

        if (!$this->supported()) {
            return $result;
        }

        $lock = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK_NAME]);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            $result['locked'] = true;
            return $result;
        }

        try {
            foreach ($this->plan($only) as $table) {
                $started = microtime(true);
                try {
                    DB::statement($this->alterStatement($table));
                    $seconds = round(microtime(true) - $started, 2);
                    Log::warning(sprintf(
                        'Upgraded table %s in %.2fs: %s',
                        $table['table'],
                        $seconds,
                        implode('; ', $table['changes'])
                    ));
                    $result['upgraded'][] = [
                        'table' => $table['table'],
                        'seconds' => $seconds,
                        'changes' => $table['changes'],
                    ];
                } catch (Throwable $e) {
                    Log::error(sprintf('Upgrading table %s failed: %s', $table['table'], $e->getMessage()));
                    $result['failed'][] = ['table' => $table['table'], 'error' => $e->getMessage()];
                }
            }
        } finally {
            DB::statement('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        }

        return $result;
    }

    /**
     * @param array{table: string, engine: bool, convert: bool, drop_indexes: list<string>, add_indexes: array<string, array{columns: list<string>, unique: bool}>} $table
     */
    public function alterStatement(array $table): string
    {
        $clauses = [];
        if ($table['engine']) {
            $clauses[] = 'ENGINE = ' . self::ENGINE;
        }
        if ($table['convert']) {
            $clauses[] = sprintf(
                'CONVERT TO CHARACTER SET %s COLLATE %s',
                $this->charset(),
                $this->collation()
            );
        }
        foreach ($table['drop_indexes'] as $name) {
            $clauses[] = 'DROP INDEX ' . $this->quote($name);
        }
        foreach ($table['add_indexes'] as $name => $index) {
            $clauses[] = sprintf(
                'ADD %sINDEX %s (%s)',
                $index['unique'] ? 'UNIQUE ' : '',
                $this->quote($name),
                implode(', ', array_map(fn ($column) => $this->quote($column), $index['columns']))
            );
        }

        return sprintf('ALTER TABLE %s %s', $this->quote($table['table']), implode(', ', $clauses));
    }

    /**
     * @param list<string> $tables
     * @return array<string, array<string, array{columns: list<string>, unique: bool}>>
     */
    private function indexesByTable(string $database, array $tables): array
    {
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $rows = DB::select(
            "SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique,
                    SEQ_IN_INDEX AS seq, COLUMN_NAME AS column_name, SUB_PART AS sub_part
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ($placeholders)
             ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
            [$database, ...$tables]
        );

        $indexes = [];
        foreach ($rows as $row) {
            $table = strtolower($row->table_name);
            $name = $row->index_name;
            $indexes[$table][$name] ??= ['columns' => [], 'unique' => (int) $row->non_unique === 0];
            // A prefix index (callsid(100)) is not the index a fresh install
            // has; the marker keeps it from matching one.
            $indexes[$table][$name]['columns'][] = $row->sub_part === null
                ? strtolower($row->column_name)
                : strtolower($row->column_name) . '(' . $row->sub_part . ')';
        }

        return $indexes;
    }

    /**
     * Compare a table's indexes to the ones a fresh install creates.
     *
     * An expected index is present when an index of the same name (MySQL
     * index names are case-insensitive, so 4.x's id_UNIQUE is id_unique) has
     * the same columns and uniqueness. One with the right name but the wrong
     * definition is dropped and re-added.
     *
     * Any other index is left alone, unless it only duplicates the primary
     * key or an expected index (4.x's conference_participants.id_UNIQUE, an
     * index named callsid next to idx_records_events_callsid). Those are
     * dropped, so the table ends up with the same indexes as a fresh install.
     * An index an operator added on other columns stays.
     *
     * @param array<string, array{columns: list<string>, unique: bool}>|null $expected null for Laravel-created tables: indexes are not compared
     * @param array<string, array{columns: list<string>, unique: bool}> $actual
     * @return array{0: list<string>, 1: array<string, array{columns: list<string>, unique: bool}>}
     */
    private function indexChanges(?array $expected, array $actual): array
    {
        if ($expected === null) {
            return [[], []];
        }

        $actualByName = [];
        foreach ($actual as $name => $index) {
            $actualByName[strtolower($name)] = ['name' => $name] + $index;
        }

        $drop = [];
        $add = [];
        $expectedNames = [];
        foreach ($expected as $name => $index) {
            $expectedNames[] = strtolower($name);
            $columns = array_map('strtolower', $index['columns']);
            $existing = $actualByName[strtolower($name)] ?? null;

            if ($existing !== null && $existing['columns'] === $columns && $existing['unique'] === $index['unique']) {
                continue;
            }
            if ($existing !== null) {
                $drop[] = $existing['name'];
            }
            $add[$name] = $index;
        }

        $primary = $actualByName['primary']['columns'] ?? null;
        foreach ($actualByName as $key => $index) {
            if ($key === 'primary' || in_array($key, $expectedNames, true)) {
                continue;
            }

            if ($index['unique'] && $index['columns'] === $primary) {
                $drop[] = $index['name'];
                continue;
            }

            foreach ($expected as $wanted) {
                $sameColumns = array_map('strtolower', $wanted['columns']) === $index['columns'];
                // A plain index duplicates any index on the same columns; a
                // unique one only duplicates another unique one.
                if ($sameColumns && ($wanted['unique'] || !$index['unique'])) {
                    $drop[] = $index['name'];
                    break;
                }
            }
        }

        return [$drop, $add];
    }

    private function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
