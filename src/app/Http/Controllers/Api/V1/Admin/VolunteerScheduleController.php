<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\NoVolunteersException;
use App\Http\Controllers\Controller;
use App\Services\AuthorizationService;
use App\Services\VolunteerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VolunteerScheduleController extends Controller
{
    protected VolunteerService $volunteerService;
    private AuthorizationService $authz;

    public function __construct(VolunteerService $volunteerService, AuthorizationService $authz)
    {
        $this->authz = $authz;
        $this->volunteerService = $volunteerService;
    }

    public function index(Request $request) : JsonResponse
    {
        if (!$this->authz->canAccessServiceBody($request->get('service_body_id'))) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        try {
            $data = $this->volunteerService->getHelplineSchedule($request->get("service_body_id"), true);
        } catch (NoVolunteersException) {
            $data = [];
        }

        return response()->json($data)->header("Content-Type", "application/json");
    }
}
