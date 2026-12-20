<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuthorizationService;
use App\Services\ReportsService;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @OA\Tag(
 *     name="Reports",
 *     description="Metrics and reporting endpoints"
 * )
 */
class MetricController extends Controller
{
    private ReportsService $reportsService;
    private AuthorizationService $authorizationService;

    public function __construct(ReportsService $reportsService, AuthorizationService $authorizationService)
    {
        $this->reportsService = $reportsService;
        $this->authorizationService = $authorizationService;
    }

    /**
     * @OA\Get(
     *     path="/api/v1/reports/metrics",
     *     tags={"Reports"},
     *     summary="Get metrics report",
     *     @OA\Parameter(
     *         name="service_body_id",
     *         in="query",
     *         required=true,
     *         description="ID of the service body",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="date_range_start",
     *         in="query",
     *         required=true,
     *         description="Start of the report range, in UTC",
     *         @OA\Schema(type="string", example="2026-12-19 05:00:00")
     *     ),
     *     @OA\Parameter(
     *         name="date_range_end",
     *         in="query",
     *         required=true,
     *         description="End of the report range, in UTC, inclusive",
     *         @OA\Schema(type="string", example="2026-12-20 04:59:59")
     *     ),
     *     @OA\Parameter(
     *         name="recurse",
     *         in="query",
     *         required=false,
     *         description="Whether to include metrics from child service bodies",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="timezone",
     *         in="query",
     *         required=false,
     *         description="IANA timezone whose days the metrics are grouped by",
     *         @OA\Schema(type="string", default="UTC", example="America/New_York")
     *     ),
     *     @OA\Parameter(
     *         name="utc_offset",
     *         in="query",
     *         required=false,
     *         description="UTC offset to group by when the server does not know the timezone",
     *         @OA\Schema(type="string", example="-05:00")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Metrics report retrieved successfully",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="total_calls", type="integer"),
     *             @OA\Property(property="total_duration", type="integer"),
     *             @OA\Property(property="average_duration", type="number", format="float"),
     *             @OA\Property(property="calls_by_hour", type="object"),
     *             @OA\Property(property="calls_by_day", type="object"),
     *             @OA\Property(property="calls_by_volunteer", type="object")
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Unknown timezone, and no valid utc_offset to use instead"
     *     )
     * )
     */
    public function index(Request $request): JsonResponse
    {
        $serviceBodyId = $request->get("service_body_id");

        // Validate access to service_body_id=0 (unattached records)
        if (intval($serviceBodyId) == 0 && !$this->authorizationService->isRootServiceBodyAdmin()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $timezone = $this->timezone($request->get("timezone") ?? 'UTC', $request->get("utc_offset"));
        if ($timezone === null) {
            return response()->json(['error' => 'Unknown timezone'], 422);
        }

        $data = $this->reportsService->getMetrics(
            $serviceBodyId,
            $request->get("date_range_start"),
            $request->get("date_range_end"),
            filter_var($request->get("recurse"), FILTER_VALIDATE_BOOLEAN),
            $timezone
        );

        return response()->json($data)
            ->header("Content-Type", "application/json");
    }

    /**
     * The named timezone, or the fixed offset when this server doesn't know
     * the name. Browsers report some zones by older names (Asia/Calcutta),
     * which PHP may lack: Debian and Ubuntu builds read the system's tzdata,
     * and Ubuntu 24.04 ships those names in the optional tzdata-legacy. A
     * browser can also be newer than the server's timezone data. The offset
     * misses clock changes within the range, the name doesn't.
     */
    private function timezone(mixed $name, mixed $offset): ?DateTimeZone
    {
        if (in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return new DateTimeZone($name);
        }
        if (is_string($offset) && preg_match('/^[+-](0\d|1[0-4]):[0-5]\d$/D', $offset)) {
            return new DateTimeZone($offset);
        }

        return null;
    }
}
