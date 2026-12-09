<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuthorizationService;
use App\Services\DatabaseMigrationService;
use App\Services\LegacySchemaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The one-time database upgrade on System Health (bmlt-enabled/yap#1709).
 *
 * Old installs keep tables from before Laravel with latin1 or other
 * collations, MyISAM, or missing indexes. Converting them rewrites each table
 * and blocks writes to it meanwhile, so an admin starts it here instead of the
 * first webhook after an upgrade doing it. The page upgrades one table per
 * request, so each request stays short and the admin sees progress.
 *
 * The schema is shared by every service body, so only top-level admins can
 * see or run this.
 */
class DatabaseSchemaController extends Controller
{
    public function __construct(
        private LegacySchemaService $schema,
        private DatabaseMigrationService $migrations,
        private AuthorizationService $authorization,
    ) {
    }

    /**
     * @OA\Get(
     *     path="/api/v1/databaseSchema",
     *     tags={"System Health"},
     *     summary="Tables that still need the one-time database upgrade",
     *     description="Lists each table whose engine, character set, collation or indexes differ from a fresh install, with its approximate row count and the changes the upgrade makes. Top-level admins only.",
     *     @OA\Response(
     *         response=200,
     *         description="Database schema status",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="supported", type="boolean", description="False when the database is not MySQL or MariaDB"),
     *             @OA\Property(property="pending", type="boolean"),
     *             @OA\Property(
     *                 property="tables",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="table", type="string", example="records_events"),
     *                     @OA\Property(property="rows", type="integer", description="Estimate from information_schema"),
     *                     @OA\Property(property="changes", type="array", @OA\Items(type="string"))
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=403, description="Not a top-level admin")
     * )
     */
    public function index(): JsonResponse
    {
        if (!$this->authorization->isTopLevelAdmin()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        return response()->json($this->status());
    }

    /**
     * @OA\Post(
     *     path="/api/v1/databaseSchema/upgrade",
     *     tags={"System Health"},
     *     summary="Run the one-time database upgrade",
     *     description="Converts the named table, or every table that needs it, to InnoDB and the app's character set and collation, and adds missing indexes. Writes to a table wait while it is converted. Top-level admins only.",
     *     @OA\RequestBody(
     *         required=false,
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="table", type="string", example="records_events", description="Upgrade only this table")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="What was upgraded, what failed, and what is left",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(
     *                 property="upgraded",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="table", type="string"),
     *                     @OA\Property(property="seconds", type="number"),
     *                     @OA\Property(property="changes", type="array", @OA\Items(type="string"))
     *                 )
     *             ),
     *             @OA\Property(
     *                 property="failed",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="table", type="string"),
     *                     @OA\Property(property="error", type="string")
     *                 )
     *             ),
     *             @OA\Property(property="pending", type="boolean"),
     *             @OA\Property(property="tables", type="array", @OA\Items(type="object"))
     *         )
     *     ),
     *     @OA\Response(response=403, description="Not a top-level admin"),
     *     @OA\Response(response=409, description="Another upgrade is already running"),
     *     @OA\Response(response=422, description="Unknown table")
     * )
     */
    public function upgrade(Request $request): JsonResponse
    {
        if (!$this->authorization->isTopLevelAdmin()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $table = $request->input('table');
        if ($table !== null && !in_array($table, $this->schema->tables(), true)) {
            return response()->json(['error' => 'Unknown table'], 422);
        }

        // A large table can take minutes. Let it finish even if the browser
        // gives up or PHP's time limit is short: if PHP stops mid-way, MySQL
        // rolls the ALTER TABLE back and the copy so far is wasted.
        ignore_user_abort(true);
        set_time_limit(0);

        $result = $this->schema->upgrade($table);
        if ($result['locked']) {
            return response()->json(['error' => 'Another database upgrade is already running.'], 409);
        }

        $this->migrations->recordAdminMigrationsIfUpToDate();

        return response()->json([
            'upgraded' => $result['upgraded'],
            'failed' => $result['failed'],
            ...$this->status(),
        ]);
    }

    /**
     * @return array{supported: bool, pending: bool, tables: list<array{table: string, rows: int, changes: list<string>}>}
     */
    private function status(): array
    {
        $plan = $this->schema->plan();

        return [
            'supported' => $this->schema->supported(),
            'pending' => $plan !== [],
            'tables' => array_map(fn (array $table) => [
                'table' => $table['table'],
                'rows' => $table['rows'],
                'changes' => $table['changes'],
            ], $plan),
        ];
    }
}
