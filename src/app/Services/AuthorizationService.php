<?php

namespace App\Services;

use App\Constants\AdminInterfaceRights;
use App\Models\RecordEvent;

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

    public function isTopLevelAdmin(): bool
    {
        return (isset($_SESSION['auth_is_admin']) && $_SESSION['auth_is_admin']);
    }
}
