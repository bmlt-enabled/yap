<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Constants\VolunteerGender;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\RehearsalFailed;
use App\Services\RefusedCallService;
use App\Services\UpgradeService;
use App\Simulator\Scenarios\ScenarioSeeder;

/**
 * Volunteer 1's number is one the Twilio account may not call
 * (REHEARSAL_BLOCKED_NUMBER), first in linear order (#1276). Twilio answers
 * the dial with an error and creates no call, so nothing will ever call yap
 * back about it. The caller must still reach volunteer 2, and System Health
 * must say Twilio refused the call. Live twin of yap:simulate refused-volunteer.
 */
class RefusedVolunteerRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'refused-volunteer';
    }

    public function description(): string
    {
        return 'Call: Twilio refuses to call volunteer 1 (#1276) → the caller reaches volunteer 2, and System Health shows the alert';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return $rehearsal->config->blockedNumber === ''
            ? 'REHEARSAL_BLOCKED_NUMBER is not set: this row needs a number the Twilio account may not call.'
            : null;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, ['call_strategy' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL], [
            ScenarioSeeder::volunteer('Rehearsal Volunteer Twilio may not call', $rehearsal->config->blockedNumber),
            $this->volunteer($rehearsal, 'volunteerFemale', VolunteerGender::FEMALE),
        ]);
        $rehearsal->pointRobot('volunteerFemale', 'listen');

        $mark = $rehearsal->mark();
        $caller = $this->callForSomeone($rehearsal, $outcome);
        $call = $rehearsal->waitForRobotCall('volunteerFemale', $mark, 90);
        $this->expectCalledFromHelpline($rehearsal, $call);
        $this->expectNeverCalled($rehearsal);
        $volunteer = $rehearsal->robotLeg($call);
        $outcome->evidence('volunteer 2 leg', $volunteer->sid);
        $outcome->check('Twilio placed no call to volunteer 1, and yap dialed volunteer 2');

        $volunteer->waitHeard(self::VOLUNTEER_PROMPT)->press('1');
        HelplineVolunteerRehearsal::expectConnected($caller, $volunteer, $outcome);

        $advisor = $rehearsal->admin->expectOk($rehearsal->admin->get('/api/v1/upgrade'), 'reading the upgrade advisor')->json();
        $alert = self::expectedAlert($rehearsal, (array) $advisor);
        if ($alert === null) {
            throw new RehearsalFailed('System Health does not show that Twilio refused the call to volunteer 1: ' . json_encode($advisor));
        }
        $outcome->check("System Health: \"{$alert}\"");

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller);
        $rehearsal->cleanUp();
    }

    /**
     * System Health's refused-calls alert when it names REHEARSAL_BLOCKED_NUMBER
     * and no other number, else null.
     *
     * @param array<string, mixed> $advisor /api/v1/upgrade
     */
    public static function expectedAlert(Rehearsal $rehearsal, array $advisor): ?string
    {
        if ($rehearsal->config->blockedNumber === '') {
            return null;
        }
        foreach ((array) ($advisor['checks'] ?? []) as $check) {
            $message = (string) ($check['message'] ?? '');
            if (($check['id'] ?? '') === UpgradeService::REFUSED_CALLS_CHECK
                && str_contains($message, RefusedCallService::masked($rehearsal->config->blockedNumber) . ':')
                && substr_count($message, 'Twilio refused calls to volunteer') === 1) {
                return $message;
            }
        }

        return null;
    }

    /** The number really is one Twilio refuses; otherwise the row proves nothing. */
    private function expectNeverCalled(Rehearsal $rehearsal): void
    {
        $blocked = $rehearsal->config->blockedNumber;
        foreach ($rehearsal->telephony->calls($rehearsal->config->helpline, $blocked, $rehearsal->startedAt) as $leg) {
            if (RehearsalConfig::sameNumber($leg->to, $blocked)) {
                throw new RehearsalFailed("Twilio did call REHEARSAL_BLOCKED_NUMBER ({$leg->sid}, {$leg->status}): set it to a number the account may not call.");
            }
        }
    }
}
