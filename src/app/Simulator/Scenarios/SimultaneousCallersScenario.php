<?php

namespace App\Simulator\Scenarios;

use App\Simulator\SimulatedCall;
use App\Simulator\SimulationFailed;
use App\Simulator\TwilioSimulator;

/**
 * Two callers press 1 at the same moment (#540). Volunteer 1 is still ringing
 * for the first caller, so Twilio doesn't list that call as in-progress yet.
 * yap claimed volunteer 1 when it dialed them, so the second caller must go
 * to volunteer 2. When volunteer 1 rings out, the first caller carries on past
 * volunteer 2 (still claimed, ringing for the second caller) to volunteer 3.
 */
class SimultaneousCallersScenario extends BaseScenario
{
    use DrivesHelplineCalls;

    private const VOLUNTEERS = ['+15555551401', '+15555551402', '+15555551403'];

    private const FIRST_CALLER = '+15555551411';

    private const SECOND_CALLER = '+15555551412';

    protected bool $needsSeed = true;

    protected bool $needsServiceBody = true;

    public function name(): string
    {
        return 'simultaneous-callers';
    }

    public function description(): string
    {
        return 'Call: two callers press 1 together; the volunteer still ringing for the first is not dialed for the second (#540)';
    }

    public function run(TwilioSimulator $simulator, ScenarioOptions $options): array
    {
        $this->requireOptions($options);
        ScenarioSeeder::helpline($this->serviceBodyId($options), [], array_map(
            fn (string $number) => ScenarioSeeder::volunteer("Simultaneous Volunteer {$number}", $number),
            self::VOLUNTEERS,
        ));
        [$one, $two, $three] = self::VOLUNTEERS;

        // The first caller: yap dials volunteer 1, whose phone is still ringing.
        $mark = $simulator->lastOutboundId();
        $first = $this->callHelpline($simulator, $options, from: self::FIRST_CALLER);
        $ringing = $this->onlyLeg($simulator, $mark, $one, 'the first caller');

        // The second caller, before volunteer 1 answers: Twilio lists no
        // in-progress call, so only yap's claim keeps volunteer 1 from being dialed.
        $mark = $simulator->lastOutboundId();
        $second = $this->callHelpline($simulator, $options, from: self::SECOND_CALLER);
        $secondLeg = $this->onlyLeg($simulator, $mark, $two, 'the second caller, with volunteer 1 ringing for the first');

        // Volunteer 1 rings out. The first caller moves on, past volunteer 2
        // (ringing for the second caller), to volunteer 3.
        $mark = $simulator->lastOutboundId();
        $ringing->noAnswer();
        $firstNext = $this->onlyLeg($simulator, $mark, $three, 'the first caller once volunteer 1 rang out, with volunteer 2 ringing for the second');

        // Volunteer 2 takes the second caller.
        $secondLeg->answer()->press('1');
        if ($secondLeg->dialedConference() !== $second->dialedConference()) {
            throw new SimulationFailed("Expected volunteer 2 to be dialed into the second caller's conference:\n" . $secondLeg->twiml()->raw);
        }
        $secondLeg->joinConference();

        // Volunteer 3 rings out too: the first caller ends in voicemail.
        $this->followRedirect($first, $this->exhaustVolunteers($simulator, $firstNext, $mark));
        $first->pending('Record');
        $first->hangUp();
        $second->hangUp();
        $secondLeg->hangUp();

        return [
            "first caller → volunteer 1 ({$one}) dialed and left ringing",
            "second caller → volunteer 1 claimed, not dialed; volunteer 2 ({$two}) dialed",
            "volunteer 1 rang out → first caller skipped volunteer 2 (claimed) → volunteer 3 ({$three})",
            'volunteer 2 took the second caller; volunteer 3 rang out → first caller to voicemail',
        ];
    }

    /** The one volunteer leg yap placed since $mark, which must ring $volunteer. */
    private function onlyLeg(TwilioSimulator $simulator, int $mark, string $volunteer, string $for): SimulatedCall
    {
        $legs = $this->volunteerLegs($simulator, $mark);
        if (count($legs) !== 1 || !TwilioSimulator::sameNumber($legs[0]->to, $volunteer)) {
            throw new SimulationFailed(sprintf(
                'Expected yap to dial only %s for %s, but it dialed: %s',
                $volunteer,
                $for,
                implode(', ', array_map(fn (SimulatedCall $leg) => $leg->to, $legs)),
            ));
        }

        return $legs[0];
    }
}
