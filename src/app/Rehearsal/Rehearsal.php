<?php

namespace App\Rehearsal;

use App\Rehearsal\Robot\Robot;
use App\Rehearsal\Robot\RobotEvent;
use App\Rehearsal\Telephony\Telephony;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * One rehearsal run: the real Twilio account, the robot, the staging install's
 * admin API and mail sink, the numbers it may repoint, and what the scenarios
 * have done so far (calls to find in reports, the voicemail left).
 */
class Rehearsal
{
    /** @var list<RobotEvent> every robot event seen so far, in order */
    private array $events = [];

    private int $cursor = 0;

    /** @var array<string, string>|null The helpline webhooks last set, to skip an update (and its wait) that changes nothing. */
    private ?array $helplinePointedAt = null;

    /** Robot calls up to this sequence number have been cleaned up. */
    private int $cleanedThrough = 0;

    /** @var array<string, string> sid => party, every call the harness placed */
    private array $placed = [];

    /**
     * Inbound helpline legs (yap's CallSids) the scenarios made, to look for in
     * the reports.
     *
     * @var array<string, string> sid => scenario
     */
    public array $helplineCalls = [];

    /**
     * Calls whose helpline leg Twilio's log did not show, so admin-reports
     * cannot look for them.
     *
     * @var list<string> "<scenario>: <label> (<caller-side sid>)"
     */
    public array $untrackedCalls = [];

    /** The helpline-side CallSid of the voicemail voicemail-notifications left. */
    public ?string $voicemailCallSid = null;

    /**
     * Why SMS can't reach yap through the helpline number's own webhook (its
     * messaging service handles inbound SMS itself), or null.
     */
    public ?string $smsProblem = null;

    /** @var array<string, string> file name => contents, written next to the report, redacted */
    public array $attachments = [];

    /** @var list<string> notes for the run summary that aren't any one row's */
    public array $notes = [];

    public string $scenario = '';

    public DateTimeImmutable $startedAt;

    /** @var Closure(string): void */
    private Closure $logger;

    public function __construct(
        public RehearsalConfig $config,
        public Telephony $telephony,
        public Robot $robot,
        public NumberGuard $numbers,
        public YapAdmin $admin,
        public ?Mailpit $mailpit = null,
        ?Closure $logger = null,
    ) {
        $this->logger = $logger ?? fn (string $line) => null;
        $this->startedAt = self::now();
    }

    public static function now(): DateTimeImmutable
    {
        return Carbon::now('UTC')->toDateTimeImmutable();
    }

    public function log(string $line): void
    {
        ($this->logger)($line);
    }

    // --- waiting -------------------------------------------------------------

    /**
     * Poll $probe every $every seconds until it returns something other than
     * null or false, and return that. Throws after $timeout seconds.
     *
     * @template T
     * @param callable(): (T|null|false) $probe
     * @param ?callable(): string $explain detail for the timeout message
     * @return T
     */
    public function waitFor(string $what, int $timeout, callable $probe, ?callable $explain = null, int $every = 1): mixed
    {
        $deadline = Carbon::now()->addSeconds($timeout);
        while (true) {
            $result = $probe();
            if ($result !== null && $result !== false) {
                return $result;
            }
            if (Carbon::now()->greaterThanOrEqualTo($deadline)) {
                throw new RehearsalFailed("Timed out after {$timeout}s waiting for {$what}." . ($explain !== null ? "\n" . $explain() : ''));
            }
            Sleep::for($every)->seconds();
        }
    }

    /** Wait $seconds, keeping the robot log current: to see that something does NOT happen. */
    public function linger(int $seconds): void
    {
        for ($i = 0; $i < $seconds; $i++) {
            Sleep::for(1)->second();
        }
        $this->refresh();
    }

    // --- robot log -----------------------------------------------------------

    /** Fetch new robot events. Returns the newest sequence number. */
    public function refresh(): int
    {
        foreach ($this->robot->events($this->cursor) as $event) {
            if ($event->seq > $this->cursor) {
                $this->events[] = $event;
                $this->cursor = $event->seq;
            }
            if (in_array($event->type, ['transcription-error'], true)) {
                $this->log("  ! transcription error on {$event->party} {$event->callSid}: {$event->detail}");
            }
        }

        return $this->cursor;
    }

    /** Sequence number to look for new events after. */
    public function mark(): int
    {
        return $this->refresh();
    }

    /** @return list<RobotEvent> */
    public function events(string $type, int $after = 0, ?callable $filter = null): array
    {
        return array_values(array_filter(
            $this->events,
            fn (RobotEvent $e) => $e->type === $type && $e->seq > $after && ($filter === null || $filter($e)),
        ));
    }

    /** Everything transcribed on $callSid after $after, as one string. */
    public function transcript(string $callSid, int $after = 0): string
    {
        return implode(' ', array_map(
            fn (RobotEvent $e) => $e->text,
            $this->events('transcript', $after, fn (RobotEvent $e) => $e->callSid === $callSid),
        ));
    }

    /** Calls the robot answered (or rejected) for $party after $after, oldest first. */
    public function robotCalls(string $party, int $after = 0): array
    {
        return $this->events('call', $after, fn (RobotEvent $e) => $e->party === $party);
    }

    /** Wait for yap to call the robot number playing $party. */
    public function waitForRobotCall(string $party, int $after, int $timeout = 60): RobotEvent
    {
        return $this->waitFor("a call to the {$party} number", $timeout, function () use ($party, $after) {
            $this->refresh();

            return $this->robotCalls($party, $after)[0] ?? null;
        }, fn () => $this->robotSummary($after));
    }

    /** A robot leg that answered, for the harness to drive. */
    public function robotLeg(RobotEvent $call, string $language = 'en-US'): LiveCall
    {
        return new LiveCall($this, $call->party, $call->callSid, "robot-{$call->party}", $language, $call->seq - 1);
    }

    /** One line per robot call after $after, for failure messages. */
    public function robotSummary(int $after = 0): string
    {
        $calls = $this->events('call', $after);
        if ($calls === []) {
            return 'No robot number was called.';
        }

        return "Robot numbers called:\n" . implode("\n", array_map(
            fn (RobotEvent $e) => sprintf('  %s %s → %s (%s, %s)', date('H:i:s', (int) $e->at), $e->from, $e->to, $e->party, $e->behaviour),
            $calls,
        ));
    }

    // --- numbers -------------------------------------------------------------

    /**
     * Point the helpline number at the staging install, with $query
     * (override_* settings) on the voice webhook, the same way an operator
     * configures a helpline number.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $smsQuery
     */
    public function pointHelpline(array $query = [], array $smsQuery = []): void
    {
        $base = $this->config->baseUrl;
        $fields = [
            'voiceUrl' => $base . '/index.php' . ($query === [] ? '' : '?' . http_build_query($query)),
            'statusCallback' => $base . '/status.php',
            'statusCallbackMethod' => 'POST',
            'smsUrl' => $base . '/sms-gateway.php' . ($smsQuery === [] ? '' : '?' . http_build_query($smsQuery)),
        ];
        if ($fields === $this->helplinePointedAt) {
            return;
        }
        $this->numbers->point('helpline', $fields);
        $this->helplinePointedAt = $fields;
        // Twilio can route the next call with the number's old webhook for a
        // few seconds after an update: a row's first call then gets the
        // previous row's menu, language selector or blocklist.
        if ($this->config->numberSettleSeconds > 0) {
            Sleep::for($this->config->numberSettleSeconds)->seconds();
        }
    }

    /**
     * Point a volunteer (or the caller) number at the robot. A one-line number
     * also sends its call statuses to the robot, which frees its line when
     * its call ends.
     */
    public function pointRobot(string $role, string $behaviour, int $delay = 0): void
    {
        $this->numbers->point($role, [
            'voiceUrl' => $this->robot->voiceUrl($role, $behaviour, $delay),
            'smsUrl' => $this->robot->smsUrl($role),
            'statusCallback' => $behaviour === 'one-line' ? $this->robot->statusUrl($role) : '',
        ] + ($behaviour === 'one-line' ? ['statusCallbackMethod' => 'POST'] : []));
    }

    // --- calls ---------------------------------------------------------------

    /**
     * Call $to from $from with a leg that transcribes what it hears. Twilio
     * ends it after $timeLimit seconds (REHEARSAL_CALL_TIME_LIMIT by default).
     */
    public function placeCall(string $party, string $from, string $to, string $language = 'en-US', ?int $timeLimit = null): LiveCall
    {
        $after = $this->mark();
        $name = "{$party}-" . strtolower($language);
        $timeLimit ??= $this->config->callTimeLimit;
        // Each of the leg's TwiML documents holds the line at least as long as
        // the call may last, so the time limit, not the hold, ends the call.
        $hold = max(LegTwiml::HOLD_SECONDS, $timeLimit);
        $sid = $this->telephony->placeCall(
            $from,
            $to,
            LegTwiml::start($this->robot->transcriptUrl($party), $name, $language, $hold),
            $timeLimit,
        );
        $this->placed[$sid] = $party;
        $this->log("  ☎ {$party} {$from} → {$to} ({$sid})");

        return new LiveCall($this, $party, $sid, $name, $language, $after, $hold);
    }

    /** The caller (or another party, from its own number) calls the helpline. */
    public function callHelpline(string $language = 'en-US', ?string $from = null, ?int $timeLimit = null, string $party = 'caller'): LiveCall
    {
        return $this->placeCall($party, $from ?? $this->config->caller, $this->config->helpline, $language, $timeLimit);
    }

    /**
     * Find the inbound leg yap answered for a call the harness placed to the
     * helpline and, unless $inReports is false, remember it for the reports
     * check.
     */
    public function trackHelplineLeg(LiveCall $call, bool $inReports = true): ?string
    {
        $info = $this->telephony->call($call->sid);
        $since = $info->startTime ?? $this->startedAt;
        foreach ($this->telephony->calls($info->from, $this->config->helpline, $since->modify('-30 seconds')) as $leg) {
            if ($leg->sid !== $call->sid && $leg->direction === 'inbound') {
                if ($inReports) {
                    $this->helplineCalls[$leg->sid] = $this->scenario;
                }

                return $leg->sid;
            }
        }

        return null;
    }

    /**
     * Hang up every call the harness placed that is still up, and end the
     * conferences its numbers are in. Nothing else on the account is touched.
     */
    public function cleanUp(): void
    {
        foreach (array_keys($this->placed) as $sid) {
            try {
                if (!$this->telephony->call($sid)->isOver()) {
                    $this->telephony->hangUp($sid);
                }
            } catch (Throwable $e) {
                $this->log("  ! could not hang up {$sid}: {$e->getMessage()}");
            }
        }
        $this->placed = [];

        try {
            foreach ($this->telephony->liveConferences($this->startedAt, array_values($this->config->numbers())) as $sid => $name) {
                $this->telephony->endConference($sid);
                $this->log("  ended leftover conference {$name} ({$sid})");
            }
        } catch (Throwable $e) {
            $this->log("  ! could not end conferences: {$e->getMessage()}");
        }

        // Robot legs (volunteers who answered) end with their conference or
        // when yap hangs up on them; anything left over is hung up here.
        foreach ($this->events('call', $this->cleanedThrough) as $call) {
            try {
                if ($call->callSid !== '' && !$this->telephony->call($call->callSid)->isOver()) {
                    $this->telephony->hangUp($call->callSid);
                }
            } catch (Throwable) {
                // Already gone.
            }
        }
        $this->cleanedThrough = $this->cursor;
    }
}
