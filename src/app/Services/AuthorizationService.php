<?php

namespace App\Services;

use App\Constants\AdminInterfaceRights;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Models\User;

/**
 * Admin API permission checks.
 *
 * Every answer comes from the authenticated (Sanctum token) user's row:
 * is_admin, permissions and service_bodies. The session is deliberately never
 * consulted, so a leftover or planted session cannot grant anything, and a
 * token means the same thing with or without a session cookie
 * (bmlt-enabled/yap#1674).
 */
class AuthorizationService
{
    private ?array $serviceBodyRights = null;
    private RootServerService $rootServerService;

    public function __construct(RootServerService $rootServerService)
    {
        $this->rootServerService = $rootServerService;
    }

    /**
     * Ids of the service bodies the user may administer.
     *
     * @return int[]|string[]
     */
    public function getServiceBodyRights(): array
    {
        if ($this->serviceBodyRights === null) {
            $this->serviceBodyRights = $this->rootServerService->getServiceBodiesRightsIds();
        }

        return $this->serviceBodyRights;
    }

    public function canAccessServiceBody($serviceBodyId): bool
    {
        return $this->isTopLevelAdmin() || in_array($serviceBodyId, $this->getServiceBodyRights());
    }

    /**
     * Whether the user may see reports for a service body. 0 also covers the
     * records that belong to no service body.
     */
    public function canReportOn($serviceBodyId): bool
    {
        return intval($serviceBodyId) == 0
            ? $this->isRootServiceBodyAdmin()
            : $this->canAccessServiceBody($serviceBodyId);
    }

    /**
     * Whether the user may change a volunteer group: only through the service
     * body that owns it.
     */
    public function canManageGroup(ConfigData $group): bool
    {
        return $this->canAccessServiceBody($group->service_body_id);
    }

    /**
     * Whether the user may see a volunteer group's members. A service body the
     * group is shared with uses it too.
     */
    public function canViewGroup(ConfigData $group): bool
    {
        $sharedWith = json_decode($group->data)[0]->group_shared_service_bodies ?? [];

        foreach ([$group->service_body_id, ...(array) $sharedWith] as $serviceBodyId) {
            if ($this->canAccessServiceBody($serviceBodyId)) {
                return true;
            }
        }

        return false;
    }

    public function callsid($callsid, $event_id): bool
    {
        $recordEvent = RecordEvent::where('callsid', $callsid)->where('event_id', $event_id)->first();
        $serviceBodyId = $recordEvent->service_body_id;
        return in_array($serviceBodyId, $this->getServiceBodyRights());
    }

    public function canManageUsers(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        return (bool) $user->is_admin
            || (intval($user->permissions) & AdminInterfaceRights::MANAGE_USERS) !== 0;
    }

    /**
     * Whether the user may edit or delete another user. Only a top level admin
     * may do that to a top level admin.
     */
    public function canManageUser(User $target): bool
    {
        return $this->isTopLevelAdmin() || ($this->canManageUsers() && !$target->is_admin);
    }

    /**
     * Whether the user may give these permissions and service bodies to a
     * user: only ones they have, or that $target already has.
     */
    public function canGrant(array $permissions, array $serviceBodyIds, ?User $target = null): bool
    {
        if ($this->isTopLevelAdmin()) {
            return true;
        }

        $allowed = intval(auth()->user()?->permissions) | intval($target?->permissions);
        $requested = array_sum($permissions);
        if (!is_int($requested) || ($requested & ~$allowed) !== 0) {
            return false;
        }

        $current = $target?->serviceBodyIds() ?? [];
        foreach ($serviceBodyIds as $serviceBodyId) {
            // Anything else, such as true, could loosely equal an id they have.
            if (!is_int($serviceBodyId) && !(is_string($serviceBodyId) && ctype_digit($serviceBodyId))) {
                return false;
            }
            if (!in_array($serviceBodyId, $current) && !$this->canAccessServiceBody($serviceBodyId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the user may set another user's password. That lets them log in
     * as that user, so they need everything that user has.
     */
    public function canSetPassword(User $target): bool
    {
        return $this->canManageUser($target)
            && $this->canGrant([intval($target->permissions)], $target->serviceBodyIds());
    }

    public function isTopLevelAdmin(): bool
    {
        $user = auth()->user();
        return $user && $user->is_admin;
    }

    public function isRootServiceBodyAdmin(): bool
    {
        if ($this->isTopLevelAdmin()) {
            return true;
        }

        // Check if any of user's service bodies is a root (no parent)
        foreach ($this->getServiceBodyRights() as $serviceBodyId) {
            $serviceBody = $this->rootServerService->getServiceBody($serviceBodyId);
            if ($serviceBody && ($serviceBody->parent_id === null || $serviceBody->parent_id === 0 || $serviceBody->parent_id === "0")) {
                return true;
            }
        }
        return false;
    }
}
