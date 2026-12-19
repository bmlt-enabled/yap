<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Admin: every helpline call the earlier scenarios made shows up in the call
 * detail records, either under the rehearsal's service body or, for calls
 * that never reached one (meeting searches), unattached (service body 0).
 * Runs last; on its own it has nothing to look for and is skipped.
 */
class AdminReportsRehearsal extends BaseRehearsalScenario
{
    public const POLL_SECONDS = 5;

    public function name(): string
    {
        return 'admin-reports';
    }

    public function description(): string
    {
        return 'Admin: reports list every call this run made';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return $rehearsal->helplineCalls === [] && $rehearsal->untrackedCalls === [] ? 'no calls to look for: run it together with the call scenarios' : null;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        // Call records are written as each call ends (status callback), so
        // give the last ones a little time. Each look is two API calls, and
        // yap allows 60 a minute from one address: every 5 s keeps the whole
        // wait well inside that, so a missing call is named, not a 429.
        $rehearsal->waitFor(
            'every rehearsal call in the reports',
            90,
            fn () => $this->missing($rehearsal) === [],
            fn () => "Missing from the reports:\n" . implode("\n", array_map(
                fn (string $sid) => "  {$sid} ({$rehearsal->helplineCalls[$sid]})",
                array_keys($this->missing($rehearsal)),
            )),
            every: self::POLL_SECONDS,
        );

        $outcome->check(sprintf('all %d helpline calls this run found in Twilio\'s log are in the call detail records', count($rehearsal->helplineCalls)));
        foreach ($rehearsal->untrackedCalls as $call) {
            $outcome->unchecked("in the call detail records: {$call}, whose helpline leg Twilio's log did not show");
        }
    }

    /** @return array<string, string> rehearsal calls not in the reports: sid => scenario */
    private function missing(Rehearsal $rehearsal): array
    {
        $recorded = [];
        foreach ([$rehearsal->config->serviceBodyId, 0] as $serviceBody) {
            foreach ($rehearsal->admin->callRecords($serviceBody) as $record) {
                $recorded[(string) ($record['callsid'] ?? '')] = true;
            }
        }

        return array_diff_key($rehearsal->helplineCalls, $recorded);
    }
}
