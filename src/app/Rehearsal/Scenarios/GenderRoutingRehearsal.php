<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;

/**
 * Live twin of yap:simulate gender-routing, under the linear strategy: with
 * gender routing on, the caller is asked who they want to talk to. Pressing 2
 * must dial only the woman volunteer, pressing 1 only the man.
 */
class GenderRoutingRehearsal extends BaseRehearsalScenario
{
    private const CHOICES = [
        '2' => ['volunteerFemale', 'volunteerMale', 'woman'],
        '1' => ['volunteerMale', 'volunteerFemale', 'man'],
    ];

    /** How long to keep watching for the wrong volunteer to be dialed. */
    private const GRACE_SECONDS = 10;

    public function name(): string
    {
        return 'gender-routing';
    }

    public function description(): string
    {
        return 'Call: gender routing (press 2 → woman volunteer only, press 1 → man only)';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, ['gender_routing' => 1], $this->bothVolunteers($rehearsal));
        $rehearsal->pointRobot('volunteerMale', 'listen');
        $rehearsal->pointRobot('volunteerFemale', 'listen');

        foreach (self::CHOICES as $digit => [$expected, $other, $who]) {
            $mark = $rehearsal->mark();
            $caller = $this->callForSomeone($rehearsal, $outcome);
            $caller->waitHeard('to talk to a woman')->press((string) $digit);

            $call = $rehearsal->waitForRobotCall($expected, $mark);
            $this->expectCalledFromHelpline($rehearsal, $call);
            $rehearsal->robotLeg($call)->waitHeard(self::VOLUNTEER_PROMPT);
            // Give yap a moment to (wrongly) dial the other volunteer too.
            $rehearsal->linger(self::GRACE_SECONDS);
            if ($rehearsal->robotCalls($other, $mark) !== []) {
                throw new RehearsalFailed("Pressing {$digit} for a {$who} also dialed the other volunteer.\n" . $rehearsal->robotSummary($mark));
            }
            $outcome->check("pressed {$digit} for a {$who} → only {$call->to} was dialed, and heard the prompt");
            $outcome->evidence("{$who} leg", $call->callSid);

            $caller->hangUp();
            $this->track($rehearsal, $outcome, $caller, "helpline leg (pressed {$digit})");
            $rehearsal->cleanUp();
        }
    }
}
