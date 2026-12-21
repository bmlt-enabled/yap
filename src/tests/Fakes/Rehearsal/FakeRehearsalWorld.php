<?php

namespace Tests\Fakes\Rehearsal;

use App\Rehearsal\Robot\Robot;
use App\Rehearsal\Robot\RobotEvent;
use App\Rehearsal\Telephony\CallInfo;
use App\Rehearsal\Telephony\MessageInfo;
use App\Rehearsal\Telephony\NumberConfig;
use App\Rehearsal\Telephony\Telephony;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * A scripted stand-in for real Twilio and the rehearsal robot together, so
 * yap:rehearse's scenarios run in the test suite without a live call.
 *
 * Tests script how "yap and Twilio" react to the harness through hooks:
 * onPlace(fn ($sid, $from, $to)), onUpdate(fn ($sid, $twiml)), onHangUp(fn
 * ($sid)), onSms(fn ($from, $to, $body)). A hook makes things happen by
 * calling heard(), robotCall(), text() or setStatus().
 */
class FakeRehearsalWorld implements Telephony, Robot
{
    /** @var array<string, NumberConfig> phone number => config */
    public array $numbers = [];

    /** @var list<array{sid: string, fields: array<string, string>}> every number update, in order */
    public array $numberUpdates = [];

    /** @var array<string, CallInfo> */
    public array $calls = [];

    /** @var list<array{sid: string, twiml: string}> */
    public array $callUpdates = [];

    /** @var array<string, int> sid => the time limit the call was placed with */
    public array $timeLimits = [];

    /** @var list<MessageInfo> */
    public array $messages = [];

    /** @var list<RobotEvent> */
    public array $events = [];

    /** @var array<string, array{name: string, numbers: list<string>}> conference sid => name and the numbers of its participants' calls */
    public array $conferences = [];

    /** @var list<array{at: int, then: Closure}> things that happen later, run when the clock gets there */
    private array $scheduled = [];

    /** Look numbers up the way Twilio's PhoneNumber filter does, partial matches included. */
    public bool $partialNumberLookup = false;

    /** Whether Twilio's call log shows the helpline's inbound leg of each call. */
    public bool $logsInboundLegs = true;

    public bool $resetCalled = false;

    /** @var array<string, mixed> what the staging install says about its first request */
    public array $install = ['ok' => true, 'mode' => 'fresh', 'detail' => 'the first request returned HTTP 200 and the schema was created', 'workaround' => ''];

    public ?string $smsHandledBy = null;

    /** @var array<string, array{service: string, campaign: ?string, status: ?string}|null> number => smsCampaign(); unset means verified */
    public array $campaigns = [];

    private int $nextSid = 1;

    /** @var array<string, list<Closure>> */
    private array $hooks = [];

    public function __construct(array $phoneNumbers)
    {
        foreach ($phoneNumbers as $number) {
            $fields = array_fill_keys(NumberConfig::FIELDS, '');
            $fields['voiceUrl'] = "https://original.example/{$number}/voice";
            $fields['voiceMethod'] = 'POST';
            $fields['smsUrl'] = "https://original.example/{$number}/sms";
            $fields['smsMethod'] = 'POST';
            $this->numbers[$number] = new NumberConfig('PN' . md5($number), $number, $fields);
        }
    }

    // --- scripting -----------------------------------------------------------

    public function onPlace(Closure $hook): self
    {
        $this->hooks['place'][] = $hook;

        return $this;
    }

    public function onUpdate(Closure $hook): self
    {
        $this->hooks['update'][] = $hook;

        return $this;
    }

    public function onHangUp(Closure $hook): self
    {
        $this->hooks['hangup'][] = $hook;

        return $this;
    }

    public function onSms(Closure $hook): self
    {
        $this->hooks['sms'][] = $hook;

        return $this;
    }

    /** Do $then $seconds from now (the faked clock), e.g. a text that arrives late. */
    public function later(int $seconds, Closure $then): self
    {
        $this->scheduled[] = ['at' => Carbon::now()->getTimestamp() + $seconds, 'then' => $then];

        return $this;
    }

    private function runDue(): void
    {
        $now = Carbon::now()->getTimestamp();
        foreach ($this->scheduled as $i => $item) {
            if ($item['at'] <= $now) {
                unset($this->scheduled[$i]);
                ($item['then'])();
            }
        }
    }

    /** Everything $sid has heard so far. */
    public function transcriptOf(string $sid): string
    {
        return implode(' ', array_map(
            fn (RobotEvent $e) => $e->text,
            array_filter($this->events, fn (RobotEvent $e) => $e->type === 'transcript' && $e->callSid === $sid),
        ));
    }

    /** $sid hears $text (a transcription callback reaches the robot). */
    public function heard(string $sid, string $text): void
    {
        $this->event(['type' => 'transcript', 'call_sid' => $sid, 'text' => $text, 'party' => '']);
    }

    /** Twilio fetches the custom-extensions greeting from the robot. */
    public function toneFetched(): void
    {
        $this->event(['type' => 'tone']);
    }

    /** Someone calls the robot number playing $party. Returns the new leg's SID. */
    public function robotCall(string $party, string $from, string $to, string $behaviour = 'listen'): string
    {
        $sid = $this->sid();
        $this->calls[$sid] = new CallInfo($sid, $from, $to, $behaviour === 'reject' ? 'busy' : 'in-progress', 'outbound-api', $this->now());
        $this->event(['type' => 'call', 'party' => $party, 'call_sid' => $sid, 'from' => $from, 'to' => $to, 'behaviour' => $behaviour]);

        return $sid;
    }

    /** A text arrives at $to (or, with a status, is still on its way or failed). */
    public function text(string $from, string $to, string $body, string $status = MessageInfo::ARRIVED, ?int $errorCode = null): void
    {
        $this->messages[] = new MessageInfo($this->sid('SM'), $from, $to, $body, $status, $this->now(), $errorCode);
    }

    public function setStatus(string $sid, string $status, int $duration = 0): void
    {
        $this->calls[$sid]->status = $status;
        $this->calls[$sid]->duration = $duration;
    }

    /** The robot behaviour the number playing $role was last pointed at. */
    public function behaviourOf(string $number): ?string
    {
        parse_str((string) parse_url($this->numbers[$number]->fields['voiceUrl'], PHP_URL_QUERY), $query);

        return $query['behaviour'] ?? null;
    }

    // --- Telephony -----------------------------------------------------------

    public function placeCall(string $from, string $to, string $twiml, int $timeLimit): string
    {
        $sid = $this->sid();
        $this->timeLimits[$sid] = $timeLimit;
        $this->calls[$sid] = new CallInfo($sid, $from, $to, 'in-progress', 'outbound-api', $this->now());
        // Twilio delivers the call to the helpline as a second, inbound leg.
        if ($this->logsInboundLegs) {
            $inbound = $this->sid();
            $this->calls[$inbound] = new CallInfo($inbound, $from, $to, 'in-progress', 'inbound', $this->now());
        }
        $this->run('place', $sid, $from, $to);

        return $sid;
    }

    public function updateCall(string $sid, string $twiml): void
    {
        $this->callUpdates[] = ['sid' => $sid, 'twiml' => $twiml];
        $this->run('update', $sid, $twiml);
    }

    public function hangUp(string $sid): void
    {
        if (isset($this->calls[$sid]) && !$this->calls[$sid]->isOver()) {
            $this->calls[$sid]->status = 'completed';
            $this->run('hangup', $sid);
        }
    }

    public function call(string $sid): CallInfo
    {
        return $this->calls[$sid] ?? throw new \RuntimeException("Unknown call {$sid}");
    }

    public function calls(?string $from, ?string $to, DateTimeInterface $since): array
    {
        return array_values(array_reverse(array_filter(
            $this->calls,
            fn (CallInfo $c) => ($from === null || $c->from === $from) && ($to === null || $c->to === $to),
        )));
    }

    public function sendSms(string $from, string $to, string $body): string
    {
        $sid = $this->sid('SM');
        $this->run('sms', $from, $to, $body);

        return $sid;
    }

    public function messages(?string $from, ?string $to, DateTimeInterface $since): array
    {
        $this->runDue();
        return array_values(array_reverse(array_filter(
            $this->messages,
            fn (MessageInfo $m) => ($from === null || $m->from === $from) && ($to === null || $m->to === $to)
                && $m->created->getTimestamp() >= $since->getTimestamp(),
        )));
    }

    public function findNumber(string $phoneNumber): ?NumberConfig
    {
        if ($this->partialNumberLookup) {
            foreach ($this->numbers as $number => $config) {
                if (str_starts_with($number, $phoneNumber)) {
                    return clone $config;
                }
            }
        }

        return isset($this->numbers[$phoneNumber]) ? clone $this->numbers[$phoneNumber] : null;
    }

    public function updateNumber(string $sid, array $fields): void
    {
        $this->numberUpdates[] = ['sid' => $sid, 'fields' => $fields];
        foreach ($this->numbers as $config) {
            if ($config->sid === $sid) {
                $config->fields = array_merge($config->fields, $fields);

                return;
            }
        }
        throw new \RuntimeException("Unknown number {$sid}");
    }

    public function inboundSmsHandledBy(string $numberSid): ?string
    {
        return $this->smsHandledBy;
    }

    public function smsCampaign(string $numberSid): ?array
    {
        foreach ($this->numbers as $number => $config) {
            if ($config->sid === $numberSid && array_key_exists($number, $this->campaigns)) {
                return $this->campaigns[$number];
            }
        }

        return ['service' => 'Rehearsal (MG00000000000000000000000000000000)', 'campaign' => 'LOW_VOLUME', 'status' => 'VERIFIED'];
    }

    public function liveConferences(DateTimeInterface $since, array $numbers): array
    {
        $live = [];
        foreach ($this->conferences as $sid => $conference) {
            if (array_intersect($conference['numbers'], $numbers) !== []) {
                $live[$sid] = $conference['name'];
            }
        }

        return $live;
    }

    /** @var array<string, list<CallInfo>> conference sid => its calls, for conferenceCalls() */
    public array $conferenceCalls = [];

    public function conferenceCalls(string $sid): array
    {
        return $this->conferenceCalls[$sid] ?? [];
    }

    public function endConference(string $sid): void
    {
        unset($this->conferences[$sid]);
    }

    // --- Robot ---------------------------------------------------------------

    public function voiceUrl(string $party, string $behaviour, int $delay = 0, string $language = 'en-US'): string
    {
        return 'https://staging.test/__rehearsal/index.php?' . http_build_query(['action' => 'voice', 'party' => $party, 'behaviour' => $behaviour, 'delay' => $delay]);
    }

    public function smsUrl(string $party): string
    {
        return 'https://staging.test/__rehearsal/index.php?action=sms&party=' . $party;
    }

    public function statusUrl(string $party): string
    {
        return 'https://staging.test/__rehearsal/index.php?action=status&party=' . $party;
    }

    public function transcriptUrl(string $party): string
    {
        return 'https://staging.test/__rehearsal/index.php?action=transcript&party=' . $party;
    }

    public function toneUrl(): string
    {
        return 'https://staging.test/__rehearsal/index.php?action=tone';
    }

    public function events(int $after = 0): array
    {
        $this->runDue();
        return array_values(array_filter($this->events, fn (RobotEvent $e) => $e->seq > $after));
    }

    public function reset(): void
    {
        $this->resetCalled = true;
    }

    public function install(): array
    {
        return $this->install;
    }

    // --- internals -----------------------------------------------------------

    private function event(array $data): void
    {
        $this->events[] = RobotEvent::fromArray($data + ['seq' => count($this->events) + 1, 'at' => (float) Carbon::now()->getTimestamp()]);
    }

    private function run(string $hook, mixed ...$args): void
    {
        foreach ($this->hooks[$hook] ?? [] as $callback) {
            $callback(...$args);
        }
    }

    private function sid(string $prefix = 'CA'): string
    {
        return $prefix . str_pad((string) $this->nextSid++, 32, '0', STR_PAD_LEFT);
    }

    private function now(): DateTimeImmutable
    {
        return Carbon::now('UTC')->toDateTimeImmutable();
    }
}
