<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Services\UpgradeService;

/**
 * Admin: System Health is all green after the run: the upgrade advisor
 * (/api/v1/upgrade) is ready with no failing or warning checks, no database
 * upgrade is pending (#1709), and no Twilio webhook returned a 5xx since the
 * rehearsal started (#1686). The alert refused-volunteer raises on purpose
 * (#1276) is expected.
 */
class SystemHealthRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'system-health';
    }

    public function description(): string
    {
        return 'Admin: System Health all green (upgrade advisor, database schema, no webhook 5xx this run)';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $admin = $rehearsal->admin;
        $problems = [];

        $advisor = $admin->expectOk($admin->get('/api/v1/upgrade'), 'reading the upgrade advisor')->json();
        $expected = RefusedVolunteerRehearsal::expectedAlert($rehearsal, (array) $advisor);
        if ($expected !== null) {
            $outcome->note('System Health shows the alert refused-volunteer causes on purpose; it does not count against this row.');
            $advisor['checks'] = array_filter((array) $advisor['checks'], fn (array $check) => ($check['id'] ?? '') !== UpgradeService::REFUSED_CALLS_CHECK);
            $advisor['warnings'] = trim(str_replace($expected, '', (string) ($advisor['warnings'] ?? '')));
        }
        foreach ((array) ($advisor['checks'] ?? []) as $check) {
            if (in_array($check['status'] ?? '', ['fail', 'warn'], true)) {
                $problems[] = sprintf('%s: %s — %s', strtoupper($check['status']), $check['label'] ?? $check['id'] ?? '?', $check['message'] ?? '');
            }
        }
        if (($advisor['status'] ?? false) !== true) {
            $problems[] = 'Upgrade advisor: ' . ($advisor['message'] ?? 'not ready');
        } else {
            $outcome->check('upgrade advisor: "' . ($advisor['message'] ?? 'ready') . '"');
        }
        if (!empty($advisor['warnings'])) {
            $problems[] = 'Upgrade advisor warnings: ' . $advisor['warnings'];
        }

        $schema = $admin->expectOk($admin->get('/api/v1/databaseSchema'), 'reading the database schema status')->json();
        if (!empty($schema['pending'])) {
            $problems[] = 'Database upgrade pending for: ' . implode(', ', array_column((array) ($schema['tables'] ?? []), 'table'));
        } else {
            $outcome->check('no one-time database upgrade pending');
        }

        $failures = $admin->expectOk($admin->get('/api/v1/webhookFailures'), 'reading webhook failures')->json();
        $ours = array_filter((array) ($failures['failures'] ?? []), fn (array $f) => strtotime((string) $f['created_at']) >= $rehearsal->startedAt->getTimestamp() - 5);
        foreach ($ours as $failure) {
            $problems[] = sprintf('Webhook %s %s → %s %s: %s (%s)', $failure['method'], $failure['route'], $failure['status'], $failure['exception_class'] ?? '', $failure['message'] ?? '', $failure['callsid'] ?? '');
        }
        if ($ours === []) {
            $outcome->check(sprintf('no webhook 5xx during the run (%d in the last 7 days)', (int) ($failures['last_7_days'] ?? 0)));
        }

        if ($problems !== []) {
            throw new RehearsalFailed("System Health is not all green:\n  " . implode("\n  ", $problems));
        }
    }
}
