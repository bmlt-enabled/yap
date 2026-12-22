<?php

namespace App\Simulator\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Services\FakeTwilio\FakeTwilioHttpClient;
use App\Simulator\SimulatedCall;
use App\Simulator\SimulationFailed;
use App\Simulator\TwilioSimulator;

/**
 * Twilio refuses to call a volunteer (#1276): it answers the dial with an
 * error, so there is no leg and no status callback to move the caller on. yap
 * must go on by itself: to the next volunteer in linear order, without the
 * refused number when blasting, and to voicemail when every number is refused.
 */
class RefusedVolunteerScenario extends BaseScenario
{
    use DrivesHelplineCalls;

    private const REACHABLE = ['+15555551501', '+15555551502'];

    protected bool $needsSeed = true;

    protected bool $needsServiceBody = true;

    public function name(): string
    {
        return 'refused-volunteer';
    }

    public function description(): string
    {
        return 'Call: Twilio refuses to call a volunteer; the caller gets the next one, or voicemail if all are refused (#1276)';
    }

    public function run(TwilioSimulator $simulator, ScenarioOptions $options): array
    {
        $this->requireOptions($options);
        $refused = array_keys(FakeTwilioHttpClient::REFUSED_NUMBERS);
        [$one, $two] = self::REACHABLE;

        // Linear order: past the refused volunteer in the same webhook.
        [$caller, $mark] = $this->callWithVolunteers($simulator, $options, CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL, [$refused[0], $one]);
        $this->expectRefused($simulator, $mark, [$refused[0]]);
        $leg = $this->expectRung($simulator, $mark, [$one])[0];
        $leg->answer()->press('1')->joinConference();
        $leg->hangUp();
        $caller->hangUp();

        // Blasting: only the phones that ring count towards "nobody answered".
        [$caller, $mark] = $this->callWithVolunteers($simulator, $options, CycleAlgorithm::BLASTING, [$one, $refused[1], $two]);
        $this->expectRefused($simulator, $mark, [$refused[1]]);
        foreach ($this->expectRung($simulator, $mark, [$one, $two]) as $leg) {
            if ($this->voicemailRedirect($simulator, $mark) !== null) {
                throw new SimulationFailed('The caller went to voicemail while a blasted volunteer was still ringing.');
            }
            $leg->noAnswer();
        }
        $this->expectVoicemail($simulator, $caller, $mark);

        // Every number refused: voicemail straight away, under each strategy.
        foreach ([
            CycleAlgorithm::LINEAR_LOOP_FOREVER,
            CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL,
            CycleAlgorithm::RANDOM_LOOP_FOREVER,
            CycleAlgorithm::BLASTING,
            CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL,
        ] as $strategy) {
            [$caller, $mark] = $this->callWithVolunteers($simulator, $options, $strategy, $refused);
            $this->expectRefused($simulator, $mark, $refused);
            $this->expectRung($simulator, $mark, []);
            $this->expectVoicemail($simulator, $caller, $mark);
        }

        return [
            "linear: Twilio refused {$refused[0]} → volunteer {$one} dialed and joined",
            "blasting: Twilio refused {$refused[1]} → the other two rang; both rang out → voicemail",
            'every number refused → voicemail under all five strategies, each number tried once',
        ];
    }

    /**
     * @param list<string> $volunteers
     * @return array{0: SimulatedCall, 1: int} the caller, and the request id before the call
     */
    private function callWithVolunteers(TwilioSimulator $simulator, ScenarioOptions $options, int $strategy, array $volunteers): array
    {
        ScenarioSeeder::helpline($this->serviceBodyId($options), ['call_strategy' => $strategy], array_map(
            fn (string $number) => ScenarioSeeder::volunteer("Refused Volunteer Scenario {$number}", $number),
            $volunteers,
        ));
        $mark = $simulator->lastOutboundId();

        return [$this->callHelpline($simulator, $options), $mark];
    }

    /** @param list<string> $numbers */
    private function expectRefused(TwilioSimulator $simulator, int $mark, array $numbers): void
    {
        $refused = $simulator->refusedCalls($mark);
        sort($refused);
        sort($numbers);
        if ($refused !== $numbers) {
            throw new SimulationFailed('Expected yap to try ' . implode(', ', $numbers) . ' once each and be refused; it was refused: ' . implode(', ', $refused));
        }
    }

    /**
     * @param list<string> $numbers
     * @return list<SimulatedCall>
     */
    private function expectRung(TwilioSimulator $simulator, int $mark, array $numbers): array
    {
        $legs = $simulator->outboundCalls($mark);
        $rung = array_map(fn (SimulatedCall $leg) => $leg->to, $legs);
        if ($rung !== $numbers) {
            throw new SimulationFailed('Expected yap to ring ' . (implode(', ', $numbers) ?: 'nobody') . '; it rang ' . (implode(', ', $rung) ?: 'nobody'));
        }

        return $legs;
    }

    private function expectVoicemail(TwilioSimulator $simulator, SimulatedCall $caller, int $mark): void
    {
        $voicemail = $this->voicemailRedirect($simulator, $mark);
        if ($voicemail === null) {
            throw new SimulationFailed('Expected yap to send the caller to voicemail, but it left them waiting.');
        }
        $this->followRedirect($caller, $voicemail);
        $caller->pending('Record');
        $caller->hangUp();
    }
}
