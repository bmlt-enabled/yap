<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuthorizationService;
use App\Services\ReportsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MetricController extends Controller
{
    private ReportsService $reportsService;
    private AuthorizationService $authz;

    public function __construct(ReportsService $reportsService, AuthorizationService $authz)
    {
        $this->authz = $authz;
        $this->reportsService = $reportsService;
    }

    public function index(Request $request): JsonResponse
    {
        if (!$this->authz->canReportOn($request->get('service_body_id'))) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $data = $this->reportsService->getMetrics(
            $request->get("service_body_id"),
            $request->get("date_range_start"),
            $request->get("date_range_end"),
            filter_var($request->get("recurse"), FILTER_VALIDATE_BOOLEAN)
        );

        return response()->json($data)
            ->header("Content-Type", "application/json");
    }
}
