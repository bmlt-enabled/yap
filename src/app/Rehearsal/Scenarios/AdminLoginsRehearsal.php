<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use Illuminate\Support\Str;

/**
 * Admin: the three ways in, over the API the admin UI uses.
 *
 * - Local login: the rehearsal admin is a top-level admin.
 * - BMLT login (when REHEARSAL_BMLT_USERNAME is set): yap checks the password
 *   with the root server and keeps a BMLT-sourced, non-admin user.
 * - A service-body admin: a local user created for the rehearsal's service
 *   body only sees that service body, can read its volunteers, and is refused
 *   admin-only pages. The user is deleted afterwards.
 *
 * The Playwright spec in e2e/rehearsal/ checks the same in a browser.
 */
class AdminLoginsRehearsal extends BaseRehearsalScenario
{
    public const SERVICE_BODY_ADMIN = 'yap-rehearsal-sb-admin';

    public function name(): string
    {
        return 'admin-logins';
    }

    public function description(): string
    {
        return 'Admin: local login, BMLT login, and a service-body admin\'s restricted view';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $admin = $rehearsal->admin;
        $config = $rehearsal->config;

        $local = $admin->login();
        if (!($local['user']['is_admin'] ?? false)) {
            throw new RehearsalFailed("{$config->adminUsername} logged in but is not a yap admin.");
        }
        $outcome->check("local login as {$config->adminUsername} (admin)");

        if ($config->bmltUsername === '') {
            $outcome->note('BMLT login not checked: set REHEARSAL_BMLT_USERNAME and REHEARSAL_BMLT_PASSWORD.');
        } else {
            $bmlt = $admin->login($config->bmltUsername, $config->bmltPassword);
            if (($bmlt['user']['auth_source'] ?? null) !== 'bmlt' || ($bmlt['user']['is_admin'] ?? false)) {
                throw new RehearsalFailed('Expected a BMLT-sourced non-admin user for ' . $config->bmltUsername . ', got ' . json_encode($bmlt['user']));
            }
            $visible = $admin->expectOk($admin->get('/api/v1/rootServer/serviceBodies/user', [], $bmlt['token']), 'listing the BMLT user\'s service bodies')->json();
            $outcome->check(sprintf('BMLT login as %s (auth_source bmlt, not an admin, %d service bodies)', $config->bmltUsername, count((array) $visible)));
        }

        $this->checkServiceBodyAdmin($rehearsal, $outcome);
    }

    private function checkServiceBodyAdmin(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $admin = $rehearsal->admin;
        $serviceBody = $rehearsal->config->serviceBodyId;
        $password = Str::random(24);

        $admin->delete('/api/v1/users/' . self::SERVICE_BODY_ADMIN); // left over from an aborted run
        $admin->expectOk($admin->postJson('/api/v1/users', [
            'name' => 'Rehearsal service body admin',
            'username' => self::SERVICE_BODY_ADMIN,
            'password' => $password,
            'permissions' => [],
            'service_bodies' => [(string) $serviceBody],
        ]), 'creating the service-body admin');

        try {
            $login = $admin->login(self::SERVICE_BODY_ADMIN, $password);
            $token = $login['token'];

            $all = (array) $admin->expectOk($admin->get('/api/v1/rootServer/serviceBodies'), 'listing every service body')->json();
            $visible = (array) $admin->expectOk($admin->get('/api/v1/rootServer/serviceBodies/user', [], $token), 'listing the service-body admin\'s service bodies')->json();
            $ids = array_map(fn ($sb) => (int) ($sb['id'] ?? 0), $visible);
            if (!in_array($serviceBody, $ids, true) || count($visible) >= count($all)) {
                throw new RehearsalFailed(sprintf(
                    'Expected the service-body admin to see service body %d and fewer than all %d service bodies, saw: %s',
                    $serviceBody,
                    count($all),
                    implode(', ', $ids),
                ));
            }
            $outcome->check(sprintf('service-body admin sees %d of %d service bodies, including %d', count($visible), count($all), $serviceBody));

            $admin->expectOk($admin->get('/api/v1/volunteers', ['serviceBodyId' => $serviceBody], $token), 'reading volunteers as the service-body admin');
            $outcome->check("service-body admin can read service body {$serviceBody}'s volunteers");

            $other = array_values(array_diff(array_map(fn ($sb) => (int) ($sb['id'] ?? 0), $all), $ids))[0] ?? null;
            if ($other !== null) {
                $refused = $admin->get('/api/v1/volunteers', ['serviceBodyId' => $other], $token)->status();
                if ($refused !== 403) {
                    throw new RehearsalFailed("Expected the service-body admin to be refused service body {$other}'s volunteers (403), got HTTP {$refused}.");
                }
            }
            $health = $admin->get('/api/v1/webhookFailures', [], $token)->status();
            if ($health !== 403) {
                throw new RehearsalFailed("Expected the service-body admin to be refused System Health's webhook failures (403), got HTTP {$health}.");
            }
            $outcome->check('service-body admin refused another service body (403) and System Health data (403)');
        } finally {
            $admin->delete('/api/v1/users/' . self::SERVICE_BODY_ADMIN);
        }
    }
}
