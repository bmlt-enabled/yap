<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\VolunteerGender;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Live twin of yap:simulate caller-hangup-before-accept (#1644): the caller
 * gives up while yap is still getting a volunteer on the line. Whether the
 * volunteer had answered and was about to press 1, or was still ringing, they
 * must hear that the caller hung up, and be hung up on.
 */
class CallerHangupRehearsal extends BaseRehearsalScenario
{
    public const HUNG_UP = 'the caller hung up';

    /** How long the robot lets the volunteer's phone ring before answering. */
    private const RING_SECONDS = 8;

    public function name(): string
    {
        return 'caller-hangup-before-accept';
    }

    public function description(): string
    {
        return 'Call: caller hangs up before the volunteer presses 1, or before they answer (#1644)';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, [], [$this->volunteer($rehearsal, 'volunteerMale', VolunteerGender::MALE)]);

        // 1. The volunteer answers and hears the prompt; the caller hangs up; the volunteer presses 1.
        $rehearsal->pointRobot('volunteerMale', 'listen');
        $mark = $rehearsal->mark();
        $caller = $this->callForSomeone($rehearsal, $outcome);
        $volunteer = $rehearsal->robotLeg($rehearsal->waitForRobotCall('volunteerMale', $mark));
        $volunteer->waitHeard(self::VOLUNTEER_PROMPT);
        $caller->hangUp();
        $caller->waitOver();
        $this->track($rehearsal, $outcome, $caller, 'helpline leg (hung up before 1)');
        $after = $volunteer->mark();
        $volunteer->press('1')->waitHeard(self::HUNG_UP, 40);
        $volunteer->waitOver(30, 'yap to hang up on the volunteer');
        $outcome->check('volunteer answered, caller hung up, volunteer pressed 1 → heard "the caller hung up" and was hung up on');
        $outcome->heard('volunteer (pressed 1)', $volunteer, $after);
        $rehearsal->cleanUp();

        // 2. The caller hangs up while the volunteer's phone is still ringing.
        $rehearsal->pointRobot('volunteerMale', 'listen', self::RING_SECONDS);
        $mark = $rehearsal->mark();
        $caller = $this->callForSomeone($rehearsal, $outcome);
        $ringing = $rehearsal->waitForRobotCall('volunteerMale', $mark);
        $caller->hangUp();
        $caller->waitOver();
        $this->track($rehearsal, $outcome, $caller, 'helpline leg (hung up while ringing)');
        $volunteer = $rehearsal->robotLeg($ringing);
        $volunteer->waitHeard(self::HUNG_UP, 40 + self::RING_SECONDS)
            ->expectNotHeard([self::VOLUNTEER_PROMPT], $ringing->seq - 1);
        $volunteer->waitOver(30, 'yap to hang up on the volunteer');
        $outcome->check('caller hung up while the volunteer was ringing → on answering they heard "the caller hung up" and were hung up on');
        $outcome->heard('volunteer (answered late)', $volunteer, $ringing->seq - 1);
    }
}
