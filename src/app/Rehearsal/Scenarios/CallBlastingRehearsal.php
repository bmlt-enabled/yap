<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;

/**
 * Live twin of yap:simulate call-blasting: the blasting strategy rings both
 * volunteers at once. Volunteer 1 rejects, volunteer 2 answers, presses 1 and
 * is connected; one volunteer rejecting must not send the caller to voicemail.
 */
class CallBlastingRehearsal extends BaseRehearsalScenario
{
    /** "At once": both legs must start within this many seconds of each other. */
    private const TOGETHER_SECONDS = 10;

    public function name(): string
    {
        return 'call-blasting';
    }

    public function description(): string
    {
        return 'Call: blasting rings both volunteers at once; volunteer 1 rejects, volunteer 2 answers and is connected';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, ['call_strategy' => CycleAlgorithm::BLASTING], $this->bothVolunteers($rehearsal));
        $rehearsal->pointRobot('volunteerMale', 'reject');
        $rehearsal->pointRobot('volunteerFemale', 'listen');

        $mark = $rehearsal->mark();
        $caller = $this->callForSomeone($rehearsal, $outcome);
        $answered = $rehearsal->waitForRobotCall('volunteerFemale', $mark);
        $rejected = $rehearsal->waitForRobotCall('volunteerMale', $mark, 30);
        $apart = self::secondsBetween($answered, $rejected);
        if ($apart > self::TOGETHER_SECONDS) {
            throw new RehearsalFailed(sprintf("Expected blasting to ring both volunteers at once; they were dialed %.0fs apart.\n%s", $apart, $rehearsal->robotSummary($mark)));
        }
        $outcome->check(sprintf('both volunteers rung at once (%.1fs apart)', $apart));
        $outcome->evidence('volunteer 1 leg (rejected)', $rejected->callSid);
        $outcome->evidence('volunteer 2 leg (answered)', $answered->callSid);

        $since = $caller->mark();
        $volunteer = $rehearsal->robotLeg($answered);
        $volunteer->waitHeard(self::VOLUNTEER_PROMPT)->press('1');
        HelplineVolunteerRehearsal::expectConnected($caller, $volunteer, $outcome);
        $caller->expectNotHeard(['leave a message'], $since);
        $outcome->check('volunteer 1 rejecting did not send the caller to voicemail');

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller);
    }
}
