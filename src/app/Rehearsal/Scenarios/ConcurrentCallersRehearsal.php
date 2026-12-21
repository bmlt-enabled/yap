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
 * Two callers on the helpline at once, with linear order. The first presses
 * 1 and volunteer 1 answers; while that call is live a second caller rings
 * and presses 1. (The second caller can't wait at the menu meanwhile: it
 * hangs up on a caller who presses nothing within 10 seconds.) yap lists the
 * account's in-progress calls before it dials, sees volunteer 1 is already on
 * a call, and skips it (#1738): volunteer 1 must not be dialed at all, and
 * the second call goes straight to volunteer 2. Then
 * each caller and each volunteer says a word of its own. Each pair must hear
 * each other and nothing of the other pair, in two separate conferences, and
 * ending one call must leave the other connected.
 *
 * Both volunteers are still one phone each (the robot's one-line behaviour):
 * if yap did dial volunteer 1 again, it would find it busy and roll over, so
 * the second caller still reaches someone, but the row fails.
 *
 * This is the row where two calls' webhooks overlap. yap keeps a call's
 * routing state in its session (#1728), so a mix-up between two calls shows
 * up here as a wrong volunteer, a crossed line or a shared conference.
 */
class ConcurrentCallersRehearsal extends BaseRehearsalScenario
{
    /** The word each party says, to tell who hears whom. */
    protected const WORDS = [
        'caller' => 'pineapple',
        'secondCaller' => 'blueberry',
        'volunteerMale' => 'lighthouse',
        'volunteerFemale' => 'snowflake',
    ];

    protected const CALLERS = ['caller' => 'first caller', 'secondCaller' => 'second caller'];

    protected const VOLUNTEERS = ['volunteerMale' => 'volunteer 1', 'volunteerFemale' => 'volunteer 2'];

    /** Seconds for a volunteer to answer once a caller pressed 1. */
    protected const ANSWER_TIMEOUT = 90;

    /** Seconds for a word to be heard across a conference. */
    protected const HEAR_TIMEOUT = 45;

    /** Seconds to keep listening once each side heard its partner, for the other pair's word. */
    protected const CROSSTALK_SECONDS = 10;

    public function name(): string
    {
        return 'concurrent-callers';
    }

    public function description(): string
    {
        return 'Call: two callers at once; volunteer 1 takes the first call, and yap skips it for a second caller without dialing it, going straight to volunteer 2; the two calls stay separate';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return $rehearsal->config->secondCaller === ''
            ? 'REHEARSAL_SECOND_CALLER_NUMBER is not set: this row needs a fifth number, for the second caller.'
            : null;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $this->setUpLines($rehearsal);

        /** @var array<string, LiveCall> $callers */
        $callers = [];
        /** @var array<string, LiveCall> $legs */
        $legs = [];

        $mark = $rehearsal->mark();
        $callers['caller'] = $this->reachMenu($rehearsal, $outcome, $rehearsal->callHelpline());
        $callers['caller']->press('1'); // someone to talk to
        $first = $this->waitForAnswer($rehearsal, 'volunteerMale', $mark);
        $legs['volunteerMale'] = $this->accept($rehearsal, $outcome, $first);
        $outcome->check('the first caller pressed 1; in linear order yap dialed volunteer 1, who answered, heard the prompt and pressed 1');

        // Volunteer 1 is now on a call: the second caller must not reach it.
        // The second caller dials in only now, because the menu hangs up on a
        // caller who presses nothing within 10 seconds.
        $second = $rehearsal->mark();
        $callers['secondCaller'] = $this->reachMenu($rehearsal, $outcome, $rehearsal->callHelpline(from: $rehearsal->config->secondCaller, party: 'secondCaller'));
        $callers['secondCaller']->press('1');
        $answered = $this->waitForAnswer($rehearsal, 'volunteerFemale', $second);
        $this->expectSkipped($rehearsal, $second);
        $legs['volunteerFemale'] = $this->accept($rehearsal, $outcome, $answered);
        $outcome->check('while the first call was live, a second caller rang the helpline and pressed 1: yap skipped volunteer 1, already on the first call, without dialing it, and went straight to volunteer 2, who answered, heard the prompt and pressed 1');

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
     * Track both callers' helpline legs and clean up.
     *
     * @param array<string, LiveCall> $callers
     */
    protected function finish(Rehearsal $rehearsal, Outcome $outcome, array $callers): void
    {
        foreach ($callers as $role => $call) {
            $this->track($rehearsal, $outcome, $call, 'helpline leg (' . static::CALLERS[$role] . ')');
        }
        $rehearsal->cleanUp();
    }

    /** Linear order, both volunteers on shift, each a one-line phone. */
    protected function setUpLines(Rehearsal $rehearsal): void
    {
        $this->seed($rehearsal, ['call_strategy' => CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL], $this->bothVolunteers($rehearsal));
        $rehearsal->pointRobot('volunteerMale', 'one-line');
        $rehearsal->pointRobot('volunteerFemale', 'one-line');
        $rehearsal->pointHelpline(['override_service_body_id' => $rehearsal->config->serviceBodyId] + $rehearsal->config->locationOverrides());
    }

    /** A caller rang the helpline and heard the menu. */
    protected function reachMenu(Rehearsal $rehearsal, Outcome $outcome, LiveCall $call): LiveCall
    {
        $outcome->evidence(static::CALLERS[$call->party] . ' call', $call->sid);
        $call->waitHeard(static::MENU);

        return $call;
    }

    /** The call $volunteer answered after $after (the robot said listen, not busy). */
    protected function waitForAnswer(Rehearsal $rehearsal, string $volunteer, int $after): RobotEvent
    {
        return $rehearsal->waitFor(static::VOLUNTEERS[$volunteer] . ' to answer a call', static::ANSWER_TIMEOUT, function () use ($rehearsal, $volunteer, $after) {
            $rehearsal->refresh();
            foreach ($rehearsal->robotCalls($volunteer, $after) as $call) {
                if ($call->behaviour === 'listen') {
                    return $call;
                }
            }

            return null;
        }, fn () => $rehearsal->robotSummary($after));
    }

    /** The volunteer leg came from the helpline: hear the prompt and press 1 to join. */
    protected function accept(Rehearsal $rehearsal, Outcome $outcome, RobotEvent $call): LiveCall
    {
        $this->expectCalledFromHelpline($rehearsal, $call);
        $leg = $rehearsal->robotLeg($call);
        $outcome->evidence(static::VOLUNTEERS[$call->party] . ' leg', $call->callSid);
        $leg->waitHeard(static::VOLUNTEER_PROMPT);
        $leg->press('1');

        return $leg;
    }

    /**
     * yap knew volunteer 1 was already on a call: it never dialed it for the
     * second caller. Without that check yap dials it, the one-line robot
     * answers busy, and the call rolls over: the caller is still served, but
     * volunteer 1's phone rang mid-call.
     */
    private function expectSkipped(Rehearsal $rehearsal, int $after): void
    {
        $rehearsal->refresh();
        $dialed = $rehearsal->robotCalls('volunteerMale', $after);
        if ($dialed !== []) {
            throw new RehearsalFailed(sprintf(
                "Volunteer 1 was already on the first call, but yap dialed it for the second caller as well (%s): it should have been skipped.\n%s",
                $dialed[0]->callSid,
                $rehearsal->robotSummary($after),
            ));
        }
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
    protected function whoHearsWhom(Rehearsal $rehearsal, array $callers, array $legs): array
    {
        $after = [];
        foreach ($legs as $role => $leg) {
            $after[$role] = $leg->mark();
        }
        foreach ($callers as $role => $call) {
            $call->say(sprintf('This is the rehearsal %s. %s.', static::CALLERS[$role], ucfirst(static::WORDS[$role])), 3);
        }

        $heardBy = $rehearsal->waitFor('each volunteer to hear one of the callers', static::HEAR_TIMEOUT, function () use ($rehearsal, $legs, $after) {
            $rehearsal->refresh();
            $heardBy = [];
            foreach ($legs as $volunteer => $leg) {
                $heard = array_keys(array_filter(static::CALLERS, fn ($label, $caller) => Transcript::contains($leg->heard($after[$volunteer]), static::WORDS[$caller]), ARRAY_FILTER_USE_BOTH));
                if ($heard === []) {
                    return null;
                }
                $heardBy[$volunteer] = $heard;
            }

            return $heardBy;
        }, fn () => $this->transcripts($legs, $after));

        // Keep listening: the other pair's word may come a moment later.
        $rehearsal->linger(static::CROSSTALK_SECONDS);
        foreach ($legs as $volunteer => $leg) {
            $heard = array_keys(array_filter(static::CALLERS, fn ($label, $caller) => Transcript::contains($leg->heard($after[$volunteer]), static::WORDS[$caller]), ARRAY_FILTER_USE_BOTH));
            if (count($heard) > 1) {
                throw new RehearsalFailed(sprintf('%s heard both callers: the two calls are on one line. They heard: %s', ucfirst(static::VOLUNTEERS[$volunteer]), Transcript::tail($leg->heard($after[$volunteer]))));
            }
            $heardBy[$volunteer] = $heard;
        }
        if ($heardBy['volunteerMale'] === $heardBy['volunteerFemale']) {
            throw new RehearsalFailed(sprintf('Both volunteers heard the %s, and neither heard the %s.', static::CALLERS[$heardBy['volunteerMale'][0]], static::CALLERS[$heardBy['volunteerMale'][0] === 'caller' ? 'secondCaller' : 'caller']));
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
            $leg->say(sprintf('This is the rehearsal %s. %s.', static::VOLUNTEERS[$role], ucfirst(static::WORDS[$role])), 3);
        }
        foreach ($callers as $role => $call) {
            $call->waitHeard(static::WORDS[$pairs[$role]], static::HEAR_TIMEOUT, $after[$role]);
        }
        $rehearsal->linger(static::CROSSTALK_SECONDS);
        foreach ($callers as $role => $call) {
            $call->expectNotHeard(static::WORDS[static::other($pairs[$role])], $after[$role]);
        }

        return $pairs;
    }

    /**
     * Two conferences, each with one caller's helpline leg and the volunteer
     * it was paired with, and no caller in the other's.
     *
     * @param array{caller: string, secondCaller: string} $pairs
     */
    protected function expectSeparateConferences(Rehearsal $rehearsal, Outcome $outcome, array $pairs): void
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
                throw new RehearsalFailed(sprintf('The %s\'s call is in %d live conferences, not one: %s', static::CALLERS[$caller], count($in), $this->describe($rehearsal, $conferences)));
            }
            if (!$has($conferences[$in[0]]['calls'], 'to', $config->$volunteer)) {
                throw new RehearsalFailed(sprintf('%s is not in the %s\'s conference: %s', ucfirst(static::VOLUNTEERS[$volunteer]), static::CALLERS[$caller], $this->describe($rehearsal, $conferences)));
            }
            $found[$caller] = $in[0];
        }
        if ($found['caller'] === $found['secondCaller']) {
            throw new RehearsalFailed('Both callers are in one conference: ' . $this->describe($rehearsal, $conferences));
        }
        $outcome->check(sprintf(
            'two conferences: %s (the first caller and %s) and %s (the second caller and %s)',
            $conferences[$found['caller']]['name'],
            static::VOLUNTEERS[$pairs['caller']],
            $conferences[$found['secondCaller']]['name'],
            static::VOLUNTEERS[$pairs['secondCaller']],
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
    protected function endOneThenTheOther(Rehearsal $rehearsal, Outcome $outcome, array $callers, array $legs, array $pairs): void
    {
        $callers['caller']->hangUp();
        $legs[$pairs['caller']]->waitOver(30, 'yap to hang up on ' . static::VOLUNTEERS[$pairs['caller']] . ' after the first caller left');
        foreach ([$callers['secondCaller'], $legs[$pairs['secondCaller']]] as $still) {
            if ($still->info()->isOver()) {
                throw new RehearsalFailed("The first caller hanging up also ended the {$still->party}'s call ({$still->sid}).");
            }
        }
        $after = $callers['secondCaller']->mark();
        $legs[$pairs['secondCaller']]->say('Still here. ' . ucfirst(static::WORDS[$pairs['secondCaller']]) . '.', 2);
        $callers['secondCaller']->waitHeard(static::WORDS[$pairs['secondCaller']], static::HEAR_TIMEOUT, $after);
        $outcome->check(sprintf(
            'the first caller hung up → yap ended %s\'s leg only; the second caller still heard %s',
            static::VOLUNTEERS[$pairs['caller']],
            static::VOLUNTEERS[$pairs['secondCaller']],
        ));

        $callers['secondCaller']->hangUp();
        $legs[$pairs['secondCaller']]->waitOver(30, 'yap to hang up on ' . static::VOLUNTEERS[$pairs['secondCaller']] . ' after the second caller left');
        $outcome->check('the second caller hung up → yap ended ' . static::VOLUNTEERS[$pairs['secondCaller']] . '\'s leg');
    }

    protected static function other(string $volunteer): string
    {
        return $volunteer === 'volunteerMale' ? 'volunteerFemale' : 'volunteerMale';
    }

    /**
     * @param array<string, LiveCall> $legs
     * @param array<string, int> $after
     */
    protected function transcripts(array $legs, array $after): string
    {
        return implode("\n", array_map(
            fn (string $role) => sprintf('%s heard: %s', ucfirst(static::VOLUNTEERS[$role]), Transcript::tail($legs[$role]->heard($after[$role]))),
            array_keys($legs),
        ));
    }

    /** @param array<string, array{name: string, calls: list<CallInfo>}> $conferences */
    protected function describe(Rehearsal $rehearsal, array $conferences): string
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
