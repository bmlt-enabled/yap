<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\LiveCall;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Robot\RobotEvent;

/**
 * Two callers press 1 at the same moment, with linear order (#540). Both
 * calls reach the dialer within a second or two of each other, before either
 * volunteer has answered, so volunteer 1 isn't on a call yet: its phone is
 * only ringing. yap must still dial each volunteer once: one call to
 * volunteer 1, the other straight to volunteer 2.
 *
 * Both volunteers are one-line phones (the robot's one-line behaviour), so
 * if yap dials volunteer 1 for both calls, volunteer 1 answers one and turns
 * the other away as busy, and that call rolls over to volunteer 2. The
 * second caller is still served, but the row fails: on a real phone with call
 * waiting there is no busy signal, so that caller waits out the whole ring
 * timeout while volunteer 1 hears call-waiting beeps.
 *
 * Then, as in concurrent-callers, each pair must hear only each other, in two
 * conferences, and ending one call must leave the other connected.
 */
class SimultaneousCallersRehearsal extends ConcurrentCallersRehearsal
{
    public function name(): string
    {
        return 'simultaneous-callers';
    }

    public function description(): string
    {
        return 'Call: two callers press 1 at the same moment (#540); yap dials each volunteer once, not volunteer 1 for both, and the two calls stay separate';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->setUpLines($rehearsal);

        /** @var array<string, LiveCall> $callers */
        $callers = [];

        $callers['caller'] = $rehearsal->callHelpline();
        $callers['secondCaller'] = $rehearsal->callHelpline(from: $rehearsal->config->secondCaller, party: 'secondCaller');
        foreach ($callers as $call) {
            $this->reachMenu($rehearsal, $outcome, $call);
        }
        $pressed = $rehearsal->mark();
        foreach ($callers as $call) {
            $call->press('1'); // someone to talk to, both at once
        }
        $outcome->check('two callers rang the helpline and pressed 1 at the same moment');

        $answered = $this->waitForBothAnswers($rehearsal, $pressed);
        $this->expectEachDialedOnce($rehearsal, $outcome, $pressed);

        /** @var array<string, LiveCall> $legs */
        $legs = [];
        foreach ($answered as $volunteer => $event) {
            $legs[$volunteer] = $this->accept($rehearsal, $outcome, $event);
        }
        $outcome->check('both volunteers heard the prompt and pressed 1');

        $pairs = $this->whoHearsWhom($rehearsal, $callers, $legs);
        $outcome->check(sprintf(
            'connected in two pairs that heard only each other: the first caller and %s, the second caller and %s',
            static::VOLUNTEERS[$pairs['caller']],
            static::VOLUNTEERS[$pairs['secondCaller']],
        ));

        $this->expectSeparateConferences($rehearsal, $outcome, $pairs);
        $this->endOneThenTheOther($rehearsal, $outcome, $callers, $legs, $pairs);
        $this->finish($rehearsal, $outcome, $callers);
    }

    /**
     * Each volunteer answered one call (the robot said listen).
     *
     * @return array<string, RobotEvent> volunteer => the call it answered
     */
    private function waitForBothAnswers(Rehearsal $rehearsal, int $after): array
    {
        return $rehearsal->waitFor('both volunteers to answer a call', static::ANSWER_TIMEOUT, function () use ($rehearsal, $after) {
            $rehearsal->refresh();
            $answered = [];
            foreach (array_keys(static::VOLUNTEERS) as $volunteer) {
                foreach ($rehearsal->robotCalls($volunteer, $after) as $call) {
                    if ($call->behaviour === 'listen') {
                        $answered[$volunteer] = $call;
                        break;
                    }
                }
            }

            return count($answered) === 2 ? $answered : null;
        }, fn () => $rehearsal->robotSummary($after));
    }

    /**
     * yap dialed each volunteer once. Two calls to volunteer 1 means both
     * dialers chose it while its phone was still ringing for the other: the
     * one-line robot turned the second away as busy and the call rolled over.
     */
    private function expectEachDialedOnce(Rehearsal $rehearsal, Outcome $outcome, int $after): void
    {
        $rehearsal->refresh();
        foreach (static::VOLUNTEERS as $volunteer => $label) {
            $dialed = $rehearsal->robotCalls($volunteer, $after);
            if (count($dialed) > 1) {
                $busy = array_values(array_filter($dialed, fn (RobotEvent $call) => $call->behaviour !== 'listen'));
                throw new RehearsalFailed(sprintf(
                    "yap dialed %s for both callers at once (%d calls; %s turned away as busy, so that caller rolled over). "
                    . "Its phone was still ringing for the other caller, so it wasn't counted as busy (#540).\n%s",
                    $label,
                    count($dialed),
                    $busy === [] ? 'none' : implode(', ', array_map(fn (RobotEvent $call) => $call->callSid, $busy)),
                    $rehearsal->robotSummary($after),
                ));
            }
        }
        $outcome->check('yap dialed each volunteer once: volunteer 1 for one caller and volunteer 2 for the other, with no busy rollover');
    }
}
