<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;

/**
 * Live twin of yap:simulate blocklist: with the caller's number on the
 * blocklist, yap rejects the call, so the caller's call never connects and
 * they hear nothing. With another number on the blocklist they reach the menu.
 */
class BlocklistRehearsal extends BaseRehearsalScenario
{
    private const OTHER = '+15555551000';

    public function name(): string
    {
        return 'blocklist';
    }

    public function description(): string
    {
        return 'Call: a blocklisted caller is rejected; other callers reach the menu';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $caller = $rehearsal->config->caller;

        $rehearsal->pointHelpline(['override_blocklist' => $caller . ',' . self::OTHER]);
        $blocked = $rehearsal->callHelpline();
        $ended = $blocked->waitOver(60, 'the blocklisted call to be rejected');
        if (!in_array($ended->status, ['busy', 'failed', 'no-answer', 'canceled'], true) || $ended->duration > 0) {
            throw new RehearsalFailed(sprintf(
                'Expected the blocklisted call to be rejected without connecting, but it ended %s after %ds. The caller heard: %s',
                $ended->status,
                $ended->duration,
                $blocked->heard(),
            ));
        }
        $outcome->check("{$caller} on the blocklist → call rejected ({$ended->status}, 0s), nothing heard");
        $outcome->evidence('blocked call', $blocked->sid);
        $outcome->note('admin-reports does not look for the rejected call: the blocklist answers before yap handles it.');

        $allowed = $this->callMenu($rehearsal, $outcome, ['override_blocklist' => self::OTHER]);
        $outcome->check("{$caller} not on the blocklist → reached the menu");
        $allowed->hangUp();
        // It only reaches the menu, which records no call event.
        $this->track($rehearsal, $outcome, $allowed, inReports: false);
    }
}
