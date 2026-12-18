<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\VolunteerGender;
use App\Rehearsal\LiveCall;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Live twin of yap:simulate helpline-volunteer (--outcome=answer): the caller
 * presses 1, yap dials volunteer 1 from the helpline number, the volunteer
 * hears the prompt and presses 1, and the two are connected. Connected is
 * proven both ways: each side speaks a passphrase the other must hear. When
 * the caller hangs up, yap must hang up on the volunteer too.
 */
class HelplineVolunteerRehearsal extends BaseRehearsalScenario
{
    public const CALLER_PASSPHRASE = 'pineapple';

    public const VOLUNTEER_PASSPHRASE = 'watermelon';

    public function name(): string
    {
        return 'helpline-volunteer';
    }

    public function description(): string
    {
        return 'Call: caller presses 1 → volunteer 1 answers, presses 1 → caller and volunteer hear each other';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, [], [$this->volunteer($rehearsal, 'volunteerMale', VolunteerGender::MALE)]);
        $rehearsal->pointRobot('volunteerMale', 'listen');

        $mark = $rehearsal->mark();
        $caller = $this->callForSomeone($rehearsal, $outcome);
        $call = $rehearsal->waitForRobotCall('volunteerMale', $mark);
        $this->expectCalledFromHelpline($rehearsal, $call);
        $volunteer = $rehearsal->robotLeg($call);
        $outcome->evidence('volunteer 1 leg', $volunteer->sid);
        $outcome->check("yap dialed volunteer 1 ({$call->to}) from the helpline");

        $volunteer->waitHeard(self::VOLUNTEER_PROMPT)->press('1');
        $outcome->check('volunteer 1 heard "you have a call from the helpline" and pressed 1');

        self::expectConnected($caller, $volunteer, $outcome);

        $caller->hangUp();
        $volunteer->waitOver(30, 'yap to hang up on the volunteer after the caller left');
        $outcome->check('caller hung up → yap ended the volunteer leg');
        $this->track($rehearsal, $outcome, $caller);
    }

    /**
     * Each side speaks a passphrase the other must hear. Said three times,
     * because the volunteer joins the conference a moment after pressing 1.
     */
    public static function expectConnected(LiveCall $caller, LiveCall $volunteer, Outcome $outcome): void
    {
        $volunteer->mark();
        $caller->say('This is the rehearsal caller. ' . ucfirst(self::CALLER_PASSPHRASE) . '.', 3);
        $volunteer->waitHeard(self::CALLER_PASSPHRASE, 40);

        $caller->mark();
        $volunteer->say('This is the rehearsal volunteer. ' . ucfirst(self::VOLUNTEER_PASSPHRASE) . '.', 3);
        $caller->waitHeard(self::VOLUNTEER_PASSPHRASE, 40);

        $outcome->check(sprintf('connected: the volunteer heard the caller say "%s" and the caller heard the volunteer say "%s"', self::CALLER_PASSPHRASE, self::VOLUNTEER_PASSPHRASE));
    }
}
