<?php

namespace App\Simulator\Scenarios;

use App\Simulator\SimulatedCall;
use App\Simulator\SimulationFailed;
use App\Simulator\TwilioSimulator;

/**
 * Two callers at once (#1738). Volunteer 1 takes the first caller. When the
 * second caller asks for a volunteer, yap must see that volunteer 1 is already
 * on a call and go straight to volunteer 2, without dialing or texting
 * volunteer 1. The tracker in the status callback moves past volunteer 1, so
 * when volunteer 2 rings out yap carries on with volunteer 3 (not back to
 * volunteer 1), and then voicemail.
 */
class ConcurrentCallersScenario extends BaseScenario
{
    use DrivesHelplineCalls;

    private const VOLUNTEERS = ['+15555551301', '+15555551302', '+15555551303'];

    private const FIRST_CALLER = '+15555551311';

    private const SECOND_CALLER = '+15555551312';

    protected bool $needsSeed = true;

    protected bool $needsServiceBody = true;

    public function name(): string
    {
        return 'concurrent-callers';
    }

    public function description(): string
    {
        return 'Call: two callers at once; the volunteer on the first call is skipped for the second, not dialed (#1738)';
    }

    public function run(TwilioSimulator $simulator, ScenarioOptions $options): array
    {
        $this->requireOptions($options);
        ScenarioSeeder::helpline($this->serviceBodyId($options), ['volunteer_sms_notification' => 'send_sms'], array_map(
            fn (string $number) => ScenarioSeeder::volunteer("Concurrent Volunteer {$number}", $number),
            self::VOLUNTEERS,
        ));
        [$one, $two, $three] = self::VOLUNTEERS;

        // The first caller gets volunteer 1, who accepts and joins.
        $mark = $simulator->lastOutboundId();
        $first = $this->callHelpline($simulator, $options, from: self::FIRST_CALLER);
        $busy = $this->volunteerLegs($simulator, $mark)[0];
        $this->expectDialed($busy, $one, 'the first caller');
        $busy->answer()->press('1');
        if ($busy->dialedConference() !== $first->dialedConference()) {
            throw new SimulationFailed("Expected volunteer 1 to be dialed into the first caller's conference:\n" . $busy->twiml()->raw);
        }
        $busy->joinConference();

        // The second caller: volunteer 1 is on a call, so yap goes to volunteer 2.
        $mark = $simulator->lastOutboundId();
        $second = $this->callHelpline($simulator, $options, from: self::SECOND_CALLER);
        if ($simulator->outbound('calls.read', $mark) === []) {
            throw new SimulationFailed('Expected yap to list the in-progress calls before dialing for the second caller.');
        }
        $legs = $this->volunteerLegs($simulator, $mark);
        if (count($legs) !== 1) {
            throw new SimulationFailed(sprintf('Expected one volunteer leg for the second caller, yap placed %d: %s', count($legs), $this->numbers($legs)));
        }
        $leg = $legs[0];
        $this->expectDialed($leg, $two, 'the second caller, with volunteer 1 on a call');
        $statusCallback = (string) ($simulator->outbound('calls.create', $mark)[0]['data']['StatusCallback'] ?? '');
        if (!str_contains($statusCallback, 'tracker=2')) {
            throw new SimulationFailed("Expected the tracker in volunteer 2's status callback to move past volunteer 1 (tracker=2): {$statusCallback}");
        }
        $this->onlyText($simulator, $mark, $two, 'the incoming call notice for the second caller');

        // The first caller hangs up, so volunteer 1 is free again; the second
        // call still carries on down the list, not back to the top.
        $first->hangUp();
        $busy->hangUp();
        $this->followRedirect($second, $this->exhaustVolunteers($simulator, $leg, $mark));
        $second->pending('Record');
        $rang = array_map(fn (SimulatedCall $leg) => $leg->to, $simulator->outboundCalls($mark));
        if (count($rang) !== 2 || !TwilioSimulator::sameNumber($rang[1], $three)) {
            throw new SimulationFailed("Expected the second caller's volunteers to be volunteer 2 then volunteer 3, then voicemail; yap rang " . implode(', ', $rang));
        }
        if ($simulator->texts($mark, $one) !== []) {
            throw new SimulationFailed('Volunteer 1, on the first call, was texted about the second caller.');
        }
        $second->hangUp();

        return [
            "volunteer 1 ({$one}) took the first caller",
            "second caller → volunteer 1 skipped as busy: not dialed, not texted; volunteer 2 ({$two}) dialed and texted",
            'tracker moved past volunteer 1 (tracker=2 in the status callback)',
            "volunteer 2 rang out → volunteer 3 ({$three}), not volunteer 1 → voicemail",
        ];
    }

    private function expectDialed(SimulatedCall $leg, string $volunteer, string $for): void
    {
        if (!TwilioSimulator::sameNumber($leg->to, $volunteer)) {
            throw new SimulationFailed("Expected yap to dial {$volunteer} for {$for}, but it dialed {$leg->to}.");
        }
    }

    /** @param list<SimulatedCall> $legs */
    private function numbers(array $legs): string
    {
        return implode(', ', array_map(fn (SimulatedCall $leg) => $leg->to, $legs));
    }
}
