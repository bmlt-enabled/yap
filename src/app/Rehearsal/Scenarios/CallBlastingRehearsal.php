<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Constants\VolunteerGender;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Telephony\MessageInfo;

/**
 * Live twin of yap:simulate call-blasting: the blasting strategy rings both
 * volunteers at once. Volunteer 1 rejects, volunteer 2 answers, presses 1 and
 * is connected; one volunteer rejecting must not send the caller to voicemail.
 * Volunteer 1 is on two overlapping shifts, and each volunteer must still get
 * exactly one call and one "incoming helpline call" text (#1331).
 */
class CallBlastingRehearsal extends BaseRehearsalScenario
{
    /** "At once": both legs must start within this many seconds of each other. */
    private const TOGETHER_SECONDS = 10;

    /** How long without another text before counting them: a duplicate is sent right after the first. */
    private const TEXTS_SETTLE_SECONDS = 15;

    public function name(): string
    {
        return 'call-blasting';
    }

    public function description(): string
    {
        return 'Call: blasting rings both volunteers at once; volunteer 1 rejects, volunteer 2 answers and is connected; one call and one text each';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, ['call_strategy' => CycleAlgorithm::BLASTING, 'volunteer_sms_notification' => 'send_sms'], [
            $this->volunteer($rehearsal, 'volunteerMale', VolunteerGender::MALE, overlappingShift: true),
            $this->volunteer($rehearsal, 'volunteerFemale', VolunteerGender::FEMALE),
        ]);
        $rehearsal->pointRobot('volunteerMale', 'reject');
        $rehearsal->pointRobot('volunteerFemale', 'listen');

        $mark = $rehearsal->mark();
        $since = Rehearsal::now();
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

        $heardSoFar = $caller->mark();
        $volunteer = $rehearsal->robotLeg($answered);
        $volunteer->waitHeard(self::VOLUNTEER_PROMPT)->press('1');
        HelplineVolunteerRehearsal::expectConnected($caller, $volunteer, $outcome);
        $caller->expectNotHeard(['leave a message'], $heardSoFar);
        $outcome->check('volunteer 1 rejecting did not send the caller to voicemail');

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller);
        $this->expectOneCallAndTextEach($rehearsal, $outcome, $mark, $since);
    }

    private function expectOneCallAndTextEach(Rehearsal $rehearsal, Outcome $outcome, int $mark, \DateTimeImmutable $since): void
    {
        foreach (['volunteerMale' => 'volunteer 1', 'volunteerFemale' => 'volunteer 2'] as $role => $who) {
            $texts = $this->waitForTexts(
                $rehearsal,
                $rehearsal->config->helpline,
                $rehearsal->config->$role,
                $since,
                "the incoming call text to {$who}",
                timeout: 90,
                filter: fn (MessageInfo $m) => str_contains($m->body, 'incoming phoneline call'),
                settle: self::TEXTS_SETTLE_SECONDS,
            );
            $rehearsal->refresh();
            $calls = $rehearsal->robotCalls($role, $mark);
            if (count($texts) !== 1 || count($calls) !== 1) {
                throw new RehearsalFailed(sprintf(
                    "Expected the blast to call and text %s exactly once; yap called them %d time(s) and texted them %d time(s).\n%s",
                    $who,
                    count($calls),
                    count($texts),
                    $rehearsal->robotSummary($mark),
                ));
            }
            $outcome->evidence("incoming call text to {$who}", $texts[0]->sid);
        }
        $outcome->check('each volunteer got exactly one call and one text, though volunteer 1 is on two overlapping shifts');
    }
}
