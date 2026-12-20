<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Rehearsal\LiveCall;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Robot\RobotEvent;
use App\Rehearsal\Telephony\CallInfo;
use App\Rehearsal\Transcript;

/**
 * Two callers ring the helpline at the same moment, and both press 1 for
 * someone to talk to. In linear order yap dials volunteer 1 for each call.
 * Volunteer 1 is one phone (the robot's one-line behaviour): it answers one
 * call and is busy for the other, which has to roll over to volunteer 2 while
 * the first call is live. Then each caller and each volunteer says a word of
 * its own. Each pair must hear each other and nothing of the other pair, in
 * two separate conferences, and ending one call must leave the other
 * connected.
 *
 * This is the row where two calls' webhooks overlap. yap keeps a call's
 * routing state in its session (#1728), so a mix-up between two calls shows
 * up here as a wrong rollover, a crossed line or a shared conference.
 */
class ConcurrentCallersRehearsal extends BaseRehearsalScenario
{
    /** The word each party says, to tell who hears whom. */
    private const WORDS = [
        'caller' => 'pineapple',
        'secondCaller' => 'blueberry',
        'volunteerMale' => 'lighthouse',
        'volunteerFemale' => 'snowflake',
    ];

    private const CALLERS = ['caller' => 'first caller', 'secondCaller' => 'second caller'];

    private const VOLUNTEERS = ['volunteerMale' => 'volunteer 1', 'volunteerFemale' => 'volunteer 2'];

    /** Seconds for both volunteers to answer: volunteer 2 is only dialed after volunteer 1 was busy. */
    private const ANSWER_TIMEOUT = 120;

    /** Seconds for a word to be heard across a conference. */
    private const HEAR_TIMEOUT = 45;

    /** Seconds to keep listening once each side heard its partner, for the other pair's word. */
    private const CROSSTALK_SECONDS = 10;

    public function name(): string
    {
        return 'concurrent-callers';
    }

    public function description(): string
    {
        return 'Call: two callers at once; volunteer 1 takes one call and is busy for the other, which rolls over to volunteer 2; the two calls stay separate';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return $rehearsal->config->secondCaller === ''
            ? 'REHEARSAL_SECOND_CALLER_NUMBER is not set: this row needs a fifth number, for the second caller.'
            : null;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->seed($rehearsal, ['call_strategy' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL], $this->bothVolunteers($rehearsal));
        $rehearsal->pointRobot('volunteerMale', 'one-line');
        $rehearsal->pointRobot('volunteerFemale', 'one-line');
        $rehearsal->pointHelpline(['override_service_body_id' => $rehearsal->config->serviceBodyId] + $rehearsal->config->locationOverrides());

        $mark = $rehearsal->mark();
        $callers = [
            'caller' => $rehearsal->callHelpline(),
            'secondCaller' => $rehearsal->callHelpline(from: $rehearsal->config->secondCaller, party: 'secondCaller'),
        ];
        foreach ($callers as $role => $call) {
            $outcome->evidence(self::CALLERS[$role] . ' call', $call->sid);
        }
        foreach ($callers as $call) {
            $call->waitHeard(self::MENU);
        }
        foreach ($callers as $call) {
            $call->press('1'); // someone to talk to
        }
        $outcome->check('two callers rang the helpline at the same time, and both pressed 1 for someone to talk to');

        $answered = $this->waitForBothVolunteers($rehearsal, $mark);
        $busy = $this->expectRollover($rehearsal, $outcome, $mark, $answered);

        /** @var array<string, LiveCall> $legs */
        $legs = [];
        foreach ($answered as $role => $call) {
            $this->expectCalledFromHelpline($rehearsal, $call);
            $legs[$role] = $rehearsal->robotLeg($call);
            $outcome->evidence(self::VOLUNTEERS[$role] . ' leg', $call->callSid);
        }
        foreach ($legs as $leg) {
            $leg->waitHeard(self::VOLUNTEER_PROMPT);
        }
        foreach ($legs as $leg) {
            $leg->press('1');
        }
        $outcome->check(sprintf(
            'volunteer 1 answered one call and was busy for the other (%s); that call rolled over to volunteer 2, who answered %.0fs later. Both heard the prompt and pressed 1',
            $busy->callSid,
            self::secondsBetween($busy, $answered['volunteerFemale']),
        ));

        $pairs = $this->whoHearsWhom($rehearsal, $callers, $legs);
        $outcome->check(sprintf(
            'connected in two pairs that heard only each other: the first caller and %s, the second caller and %s',
            self::VOLUNTEERS[$pairs['caller']],
            self::VOLUNTEERS[$pairs['secondCaller']],
        ));

        $this->expectSeparateConferences($rehearsal, $outcome, $pairs);
        $this->endOneThenTheOther($rehearsal, $outcome, $callers, $legs, $pairs);

        foreach ($callers as $role => $call) {
            $this->track($rehearsal, $outcome, $call, 'helpline leg (' . self::CALLERS[$role] . ')');
        }
        $rehearsal->cleanUp();
    }

    /**
     * The call each volunteer answered (the robot said listen, not busy).
     *
     * @return array{volunteerMale: RobotEvent, volunteerFemale: RobotEvent}
     */
    private function waitForBothVolunteers(Rehearsal $rehearsal, int $mark): array
    {
        return $rehearsal->waitFor('both volunteers to answer a call', self::ANSWER_TIMEOUT, function () use ($rehearsal, $mark) {
            $rehearsal->refresh();
            $legs = [];
            foreach (array_keys(self::VOLUNTEERS) as $role) {
                foreach ($rehearsal->robotCalls($role, $mark) as $call) {
                    if ($call->behaviour === 'listen') {
                        $legs[$role] = $call;
                        break;
                    }
                }
            }

            return count($legs) === 2 ? $legs : null;
        }, fn () => $rehearsal->robotSummary($mark));
    }

    /**
     * yap has no idea a volunteer is already on a call: in linear order it
     * dials volunteer 1 for both calls, and only the busy signal moves the
     * second one on. Returns that busy call.
     *
     * @param array{volunteerMale: RobotEvent, volunteerFemale: RobotEvent} $answered
     */
    private function expectRollover(Rehearsal $rehearsal, Outcome $outcome, int $mark, array $answered): RobotEvent
    {
        $busy = array_values(array_filter(
            $rehearsal->robotCalls('volunteerMale', $mark),
            fn (RobotEvent $call) => $call->behaviour === 'reject',
        ));
        if ($busy === []) {
            throw new RehearsalFailed("Volunteer 2 answered, but volunteer 1 was never dialed while busy: in linear order the second call should have tried volunteer 1 first.\n" . $rehearsal->robotSummary($mark));
        }
        if ($busy[0]->at > $answered['volunteerFemale']->at) {
            throw new RehearsalFailed("Volunteer 2 was dialed before volunteer 1 was busy: that is no rollover.\n" . $rehearsal->robotSummary($mark));
        }
        if ($answered['volunteerMale']->at > $busy[0]->at) {
            throw new RehearsalFailed("Volunteer 1 was busy before it had answered a call.\n" . $rehearsal->robotSummary($mark));
        }
        $outcome->evidence('volunteer 1 busy for the second call', $busy[0]->callSid);

        return $busy[0];
    }

    /**
     * Each caller says its word, and each volunteer must hear exactly one of
     * them; then each volunteer says its word back, and each caller must hear
     * its own volunteer's and not the other's. Returns caller => volunteer.
     *
     * @param array<string, LiveCall> $callers
     * @param array<string, LiveCall> $legs
     * @return array{caller: string, secondCaller: string}
     */
    private function whoHearsWhom(Rehearsal $rehearsal, array $callers, array $legs): array
    {
        $after = [];
        foreach ($legs as $role => $leg) {
            $after[$role] = $leg->mark();
        }
        foreach ($callers as $role => $call) {
            $call->say(sprintf('This is the rehearsal %s. %s.', self::CALLERS[$role], ucfirst(self::WORDS[$role])), 3);
        }

        $heardBy = $rehearsal->waitFor('each volunteer to hear one of the callers', self::HEAR_TIMEOUT, function () use ($rehearsal, $legs, $after) {
            $rehearsal->refresh();
            $heardBy = [];
            foreach ($legs as $volunteer => $leg) {
                $heard = array_keys(array_filter(self::CALLERS, fn ($label, $caller) => Transcript::contains($leg->heard($after[$volunteer]), self::WORDS[$caller]), ARRAY_FILTER_USE_BOTH));
                if ($heard === []) {
                    return null;
                }
                $heardBy[$volunteer] = $heard;
            }

            return $heardBy;
        }, fn () => $this->transcripts($legs, $after));

        // Keep listening: the other pair's word may come a moment later.
        $rehearsal->linger(self::CROSSTALK_SECONDS);
        foreach ($legs as $volunteer => $leg) {
            $heard = array_keys(array_filter(self::CALLERS, fn ($label, $caller) => Transcript::contains($leg->heard($after[$volunteer]), self::WORDS[$caller]), ARRAY_FILTER_USE_BOTH));
            if (count($heard) > 1) {
                throw new RehearsalFailed(sprintf('%s heard both callers: the two calls are on one line. They heard: %s', ucfirst(self::VOLUNTEERS[$volunteer]), Transcript::tail($leg->heard($after[$volunteer]))));
            }
            $heardBy[$volunteer] = $heard;
        }
        if ($heardBy['volunteerMale'] === $heardBy['volunteerFemale']) {
            throw new RehearsalFailed(sprintf('Both volunteers heard the %s, and neither heard the %s.', self::CALLERS[$heardBy['volunteerMale'][0]], self::CALLERS[$heardBy['volunteerMale'][0] === 'caller' ? 'secondCaller' : 'caller']));
        }
        $pairs = [];
        foreach ($heardBy as $volunteer => [$caller]) {
            $pairs[$caller] = $volunteer;
        }

        // And back: each caller hears its own volunteer, and not the other.
        $after = [];
        foreach ($callers as $role => $call) {
            $after[$role] = $call->mark();
        }
        foreach ($legs as $role => $leg) {
            $leg->say(sprintf('This is the rehearsal %s. %s.', self::VOLUNTEERS[$role], ucfirst(self::WORDS[$role])), 3);
        }
        foreach ($callers as $role => $call) {
            $call->waitHeard(self::WORDS[$pairs[$role]], self::HEAR_TIMEOUT, $after[$role]);
        }
        $rehearsal->linger(self::CROSSTALK_SECONDS);
        foreach ($callers as $role => $call) {
            $call->expectNotHeard(self::WORDS[self::other($pairs[$role])], $after[$role]);
        }

        return $pairs;
    }

    /**
     * Two conferences, each with one caller's helpline leg and the volunteer
     * it was paired with, and no caller in the other's.
     *
     * @param array{caller: string, secondCaller: string} $pairs
     */
    private function expectSeparateConferences(Rehearsal $rehearsal, Outcome $outcome, array $pairs): void
    {
        $config = $rehearsal->config;
        $conferences = [];
        foreach ($rehearsal->telephony->liveConferences($rehearsal->startedAt, array_values($config->numbers())) as $sid => $name) {
            $conferences[$sid] = ['name' => $name, 'calls' => $rehearsal->telephony->conferenceCalls($sid)];
        }
        $has = fn (array $calls, string $field, string $number) => array_filter($calls, fn (CallInfo $c) => RehearsalConfig::sameNumber($c->$field, $number)) !== [];

        $found = [];
        foreach ($pairs as $caller => $volunteer) {
            $in = array_keys(array_filter($conferences, fn (array $c) => $has($c['calls'], 'from', $config->$caller)));
            if (count($in) !== 1) {
                throw new RehearsalFailed(sprintf('The %s\'s call is in %d live conferences, not one: %s', self::CALLERS[$caller], count($in), $this->describe($rehearsal, $conferences)));
            }
            if (!$has($conferences[$in[0]]['calls'], 'to', $config->$volunteer)) {
                throw new RehearsalFailed(sprintf('%s is not in the %s\'s conference: %s', ucfirst(self::VOLUNTEERS[$volunteer]), self::CALLERS[$caller], $this->describe($rehearsal, $conferences)));
            }
            $found[$caller] = $in[0];
        }
        if ($found['caller'] === $found['secondCaller']) {
            throw new RehearsalFailed('Both callers are in one conference: ' . $this->describe($rehearsal, $conferences));
        }
        $outcome->check(sprintf(
            'two conferences: %s (the first caller and %s) and %s (the second caller and %s)',
            $conferences[$found['caller']]['name'],
            self::VOLUNTEERS[$pairs['caller']],
            $conferences[$found['secondCaller']]['name'],
            self::VOLUNTEERS[$pairs['secondCaller']],
        ));
        $outcome->evidence('first caller\'s conference', $found['caller']);
        $outcome->evidence('second caller\'s conference', $found['secondCaller']);
    }

    /**
     * The first caller hangs up: yap ends their volunteer's leg and only
     * that one. The second pair can still hear each other; then the second
     * caller hangs up too.
     *
     * @param array<string, LiveCall> $callers
     * @param array<string, LiveCall> $legs
     * @param array{caller: string, secondCaller: string} $pairs
     */
    private function endOneThenTheOther(Rehearsal $rehearsal, Outcome $outcome, array $callers, array $legs, array $pairs): void
    {
        $callers['caller']->hangUp();
        $legs[$pairs['caller']]->waitOver(30, 'yap to hang up on ' . self::VOLUNTEERS[$pairs['caller']] . ' after the first caller left');
        foreach ([$callers['secondCaller'], $legs[$pairs['secondCaller']]] as $still) {
            if ($still->info()->isOver()) {
                throw new RehearsalFailed("The first caller hanging up also ended the {$still->party}'s call ({$still->sid}).");
            }
        }
        $after = $callers['secondCaller']->mark();
        $legs[$pairs['secondCaller']]->say('Still here. ' . ucfirst(self::WORDS[$pairs['secondCaller']]) . '.', 2);
        $callers['secondCaller']->waitHeard(self::WORDS[$pairs['secondCaller']], self::HEAR_TIMEOUT, $after);
        $outcome->check(sprintf(
            'the first caller hung up → yap ended %s\'s leg only; the second caller still heard %s',
            self::VOLUNTEERS[$pairs['caller']],
            self::VOLUNTEERS[$pairs['secondCaller']],
        ));

        $callers['secondCaller']->hangUp();
        $legs[$pairs['secondCaller']]->waitOver(30, 'yap to hang up on ' . self::VOLUNTEERS[$pairs['secondCaller']] . ' after the second caller left');
        $outcome->check('the second caller hung up → yap ended ' . self::VOLUNTEERS[$pairs['secondCaller']] . '\'s leg');
    }

    private static function other(string $volunteer): string
    {
        return $volunteer === 'volunteerMale' ? 'volunteerFemale' : 'volunteerMale';
    }

    /**
     * @param array<string, LiveCall> $legs
     * @param array<string, int> $after
     */
    private function transcripts(array $legs, array $after): string
    {
        return implode("\n", array_map(
            fn (string $role) => sprintf('%s heard: %s', ucfirst(self::VOLUNTEERS[$role]), Transcript::tail($legs[$role]->heard($after[$role]))),
            array_keys($legs),
        ));
    }

    /** @param array<string, array{name: string, calls: list<CallInfo>}> $conferences */
    private function describe(Rehearsal $rehearsal, array $conferences): string
    {
        if ($conferences === []) {
            return 'none is live.';
        }
        $role = fn (string $number) => $rehearsal->config->roleOf($number) ?? 'another number';

        return implode('; ', array_map(
            fn (array $c) => $c['name'] . ' (' . implode(', ', array_map(fn (CallInfo $call) => $role($call->from) . ' → ' . $role($call->to), $c['calls'])) . ')',
            $conferences,
        ));
    }
}
