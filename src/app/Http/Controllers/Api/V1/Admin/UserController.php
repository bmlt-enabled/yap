<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Constants\AuthMechanism;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\AuthorizationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    protected AuthorizationService $authz;

    public function __construct(AuthorizationService $authz)
    {
        $this->authz = $authz;
    }

    public function show($username)
    {
        return User::getUser($username);
    }

    public function index(Request $request): array|Collection
    {
        return User::getUsers();
    }

    public function store(Request $request): JsonResponse
    {
        if ($this->authz->canManageUsers()) {
            if (!$this->authz->canGrant($request->input('permissions'), $request->input('service_bodies'))) {
                return $this->cannotGrant();
            }

            User::saveUser(
                $request->input('name'),
                $request->input('username'),
                $request->input('password'),
                $request->input('permissions'),
                $request->input('service_bodies')
            );
            return response()->json(
                User::getUser($request->input('username'))
            );
        }

        return response()->json(['message' => 'Not found'], 404);
    }

    public function update(Request $request, string $username): JsonResponse
    {
        // A BMLT login has no row here, even when a local user has the same name.
        $isSelf = ($_SESSION['auth_mechanism'] ?? null) == AuthMechanism::V2
            && ($_SESSION['username'] ?? null) === $username;
        $target = User::where('username', $username)->first();

        if ($target !== null && $isSelf) {
            $user = User::editUserForSelf(
                $request->input('name'),
                $username,
                $request->input('password', "") ?? ""
            );
            AuthenticationService::rememberPassword($user->password);
        } else if ($target !== null && $this->authz->canManageUser($target)) {
            if (!$this->authz->canGrant($request->input('permissions'), $request->input('service_bodies'), $target)) {
                return $this->cannotGrant();
            }
            if (strlen($request->input('password') ?? "") > 0 && !$this->authz->canSetPassword($target)) {
                return response()->json(
                    ['message' => 'You cannot set the password of a user with more access than you have'],
                    403
                );
            }

            $user = User::editUserForAdmin(
                $request->input('name'),
                $username,
                $request->input('password', "") ?? "",
                $request->input('permissions'),
                $request->input('service_bodies')
            );
        } else {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json(User::getUser($username));
    }

    public function destroy(Request $request, string $username): JsonResponse
    {
        $target = User::where('username', $username)->first();
        if ($target !== null && $this->authz->canManageUser($target)) {
            $response = User::deleteUser($username);
            if ($response === 1) {
                return response()->json(['message' => sprintf('User %s deleted successfully', $username)]);
            }
        }

        return response()->json(['message' => 'Not found'], 404);
    }

    private function cannotGrant(): JsonResponse
    {
        return response()->json(
            ['message' => 'You can only give permissions and service bodies that you have'],
            403
        );
    }
}
