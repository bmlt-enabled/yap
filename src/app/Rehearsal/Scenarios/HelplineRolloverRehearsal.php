<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Robot\RobotEvent;

/**
 * Volunteer 1 rejects the call (busy), and yap must move on and dial
 * volunteer 2, under the linear and the random call strategies. (The blasting
 * strategy is call-blasting.) yap:simulate covers the same rollover inside
 * helpline-volunteer --outcome=no-answer and gender-routing.
 */
class HelplineRolloverRehearsal extends BaseRehearsalScenario
{
    private const STRATEGIES = [
        'linear' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
        'random' => CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
    ];

    /** Random-order calls to make before giving up on seeing a rollover: all three miss it one time in eight. */
    private const RANDOM_TRIES = 3;

    public function name(): string
    {
        return 'helpline-rollover';
    }

    public function description(): string
    {
        return 'Call: volunteer 1 rejects → volunteer 2 is dialed (linear and random strategies)';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $rehearsal->pointRobot('volunteerMale', 'reject');
        $rehearsal->pointRobot('volunteerFemale', 'listen');

        foreach (self::STRATEGIES as $label => $strategy) {
            $this->seed($rehearsal, ['call_strategy' => $strategy], $this->bothVolunteers($rehearsal));

            // Random order picks volunteer 2 first about half the time, which
            // answers without any rollover; call again until it doesn't.
            $tries = $label === 'linear' ? 1 : self::RANDOM_TRIES;
            $exercised = false;
            for ($try = 1; $try <= $tries && !$exercised; $try++) {
                $exercised = $this->rolloverCall($rehearsal, $outcome, $label, $tries > 1 ? "{$label}, call {$try}" : $label);
            }
            if (!$exercised) {
                $outcome->unchecked(sprintf('%s: yap dialed volunteer 2 first on all %d calls, so the rollover in random order was never exercised', $label, $tries));
            }
        }
    }

    /** One call; true when volunteer 1 was dialed, rejected, and yap rolled over to volunteer 2. */
    private function rolloverCall(Rehearsal $rehearsal, Outcome $outcome, string $label, string $call): bool
    {
        $mark = $rehearsal->mark();
        $caller = $this->callForSomeone($rehearsal, $outcome);
        $second = $rehearsal->waitForRobotCall('volunteerFemale', $mark, 90);
        $this->expectCalledFromHelpline($rehearsal, $second);
        $rehearsal->robotLeg($second)->waitHeard(self::VOLUNTEER_PROMPT);

        $first = $rehearsal->robotCalls('volunteerMale', $mark)[0] ?? null;
        if ($first === null && $label === 'linear') {
            throw new RehearsalFailed("linear: volunteer 2 was dialed without volunteer 1 being dialed first.\n" . $rehearsal->robotSummary($mark));
        }
        if ($first !== null && $first->at > $second->at) {
            throw new RehearsalFailed("{$label}: volunteer 1 was dialed after volunteer 2 had answered.\n" . $rehearsal->robotSummary($mark));
        }

        if ($first === null) {
            $outcome->note("{$call}: yap picked volunteer 2 first, who answered; no rollover on this call");
        } else {
            $outcome->check(sprintf(
                '%s: volunteer 1 rejected (%s), then yap dialed volunteer 2 %.0fs later, who heard the prompt',
                $call,
                $this->statusOf($rehearsal, $first),
                self::secondsBetween($first, $second),
            ));
            $outcome->evidence("{$call}: volunteer 1 leg", $first->callSid);
        }
        $outcome->evidence("{$call}: volunteer 2 leg", $second->callSid);

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller, "helpline leg ({$call})");
        $rehearsal->cleanUp();

        return $first !== null;
    }

    /** How Twilio says the robot's leg ended. */
    private function statusOf(Rehearsal $rehearsal, RobotEvent $call): string
    {
        foreach ($rehearsal->telephony->calls($rehearsal->config->helpline, $call->to, $rehearsal->startedAt) as $leg) {
            if (RehearsalConfig::sameNumber($leg->to, $call->to) && $leg->direction !== 'inbound') {
                return "Twilio status {$leg->status}, {$leg->sid}";
            }
        }

        return 'robot answered with <Reject reason="busy"/>';
    }
}
