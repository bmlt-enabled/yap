<?php

namespace App\Services;

use App\Constants\AdminInterfaceRights;
use App\Models\ConfigData;
use App\Models\RecordEvent;
use App\Models\User;

class AuthorizationService
{
    private mixed $serviceBodyRights;

    public function __construct()
    {
        @session_start();
        $this->serviceBodyRights = $_SESSION["auth_service_bodies_rights"] ?? null;
    }

    public function getServiceBodyRights()
    {
        return $this->serviceBodyRights;
    }

    public function canAccessServiceBody($serviceBodyId): bool
    {
        return $this->isTopLevelAdmin() || $this->serviceBody($serviceBodyId);
    }

    /**
     * Whether the user may see reports for a service body. 0 means every one the
     * user has rights to.
     */
    public function canReportOn($serviceBodyId): bool
    {
        return intval($serviceBodyId) == 0 || $this->canAccessServiceBody($serviceBodyId);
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
        if ($recordEvent === null || $this->serviceBodyRights === null) {
            return false;
        }
        $serviceBodyId = $recordEvent->service_body_id;
        return in_array($serviceBodyId, $this->serviceBodyRights);
    }

    public function serviceBody($serviceBodyId): bool
    {
        if (!is_array($this->serviceBodyRights) || !is_numeric($serviceBodyId)) {
            return false;
        }
        return in_array(intval($serviceBodyId), array_map('intval', $this->serviceBodyRights), true);
    }

    public function canManageUsers(): bool
    {
        return (isset($_SESSION['auth_is_admin']) && $_SESSION['auth_is_admin']) ||
            (isset($_SESSION['auth_permissions']) && (intval($_SESSION['auth_permissions']) & AdminInterfaceRights::MANAGE_USERS));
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

        $allowed = intval($_SESSION['auth_permissions'] ?? 0) | intval($target?->permissions);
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
        return (isset($_SESSION['auth_is_admin']) && $_SESSION['auth_is_admin']);
    }
}
