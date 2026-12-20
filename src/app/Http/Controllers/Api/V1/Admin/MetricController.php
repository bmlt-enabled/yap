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
     *         description="Unknown timezone"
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

        // Browsers still report some zones by their older names (Asia/Calcutta).
        $timezone = $request->get("timezone") ?? 'UTC';
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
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
}
