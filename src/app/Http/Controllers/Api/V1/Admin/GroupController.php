<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ConfigData;
use App\Services\AuthorizationService;
use App\Services\VolunteerService;
use App\Structures\Group;
use Illuminate\Http\Request;
use stdClass;

class GroupController extends Controller
{
    protected VolunteerService $volunteerService;
    private AuthorizationService $authz;

    public function __construct(VolunteerService $volunteerService, AuthorizationService $authz)
    {
        $this->authz = $authz;
        $this->volunteerService = $volunteerService;
    }

    private function getGroupsData(int $serviceBodyId, bool $manage = false)
    {
        $data = $this->volunteerService->getGroupsForServiceBody(
            $serviceBodyId,
            $manage
        );

        $results = [];

        foreach ($data as $item) {
            $results[] = [
                'service_body_id' => (int)$item->service_body_id,
                'id' => (int)$item->id,
                'parent_id' => null,
                'data' => json_decode($item->data)
            ];
        }

        return $results;
    }

    public function index(Request $request)
    {
        if (!$this->authz->canAccessServiceBody($request->get('serviceBodyId'))) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $groupsData = $this
            ->getGroupsData(intval($request->get("serviceBodyId")), boolval($request->get("manage") ?? false));
        return response()->json($groupsData)->header("Content-Type", "application/json");
    }

    public function update(Request $request, $id)
    {
        $group = ConfigData::findGroup($id);
        if ($group === null) {
            return response()->json(['message' => 'Not found'], 404);
        }
        if (!$this->authz->canManageGroup($group)) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $decodedData = json_decode($request->getContent());
        $groupData = new Group($decodedData);

        ConfigData::updateGroup(
            $id,
            $groupData
        );

        $groupsData = $this->getGroupsData(intval($group->service_body_id));
        return response()->json($groupsData)->header("Content-Type", "application/json");
    }

    public function store(Request $request)
    {
        if (!$this->authz->canAccessServiceBody($request->get('serviceBodyId'))) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $decodedData = json_decode($request->getContent());
        $groupData = new Group($decodedData);

        ConfigData::createGroup(
            $request->get('serviceBodyId'),
            $groupData
        );

        return self::index($request);
    }

    public function destroy($id)
    {
        $group = ConfigData::findGroup($id);
        if ($group === null) {
            return response()->json(['message' => 'Not found'], 404);
        }
        if (!$this->authz->canManageGroup($group)) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $response = ConfigData::deleteGroup($id);
        if ($response === 1) {
            return response()->json(['message' => sprintf('Group %s deleted successfully', $id)]);
        }

        return response()->json(['message' => 'Not found'], 404);
    }
}
