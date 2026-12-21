<?php

namespace App\Rehearsal\Telephony;

use DateTimeImmutable;
use DateTimeInterface;
use Twilio\Exceptions\RestException;
use Twilio\Rest\Client;

/**
 * Telephony on a real Twilio account, through the twilio/sdk REST client.
 */
class TwilioTelephony implements Telephony
{
    private const PAGE = 50;

    public function __construct(private Client $client)
    {
    }

    public function placeCall(string $from, string $to, string $twiml, int $timeLimit): string
    {
        return $this->client->calls->create($to, $from, [
            'twiml' => $twiml,
            'timeLimit' => $timeLimit,
        ])->sid;
    }

    public function updateCall(string $sid, string $twiml): void
    {
        $this->client->calls($sid)->update(['twiml' => $twiml]);
    }

    public function hangUp(string $sid): void
    {
        try {
            $this->client->calls($sid)->update(['status' => 'completed']);
        } catch (RestException $e) {
            // 21220: the call is not in progress any more. Nothing to hang up.
            if ($e->getCode() !== 21220) {
                throw $e;
            }
        }
    }

    public function call(string $sid): CallInfo
    {
        return $this->callInfo($this->client->calls($sid)->fetch());
    }

    public function calls(?string $from, ?string $to, DateTimeInterface $since): array
    {
        $filter = array_filter(['from' => $from, 'to' => $to]);
        $filter['startTimeAfter'] = (new DateTimeImmutable('@' . ($since->getTimestamp() - 120)))->format(DateTimeInterface::ATOM);

        $calls = [];
        foreach ($this->client->calls->read($filter, self::PAGE) as $call) {
            $info = $this->callInfo($call);
            $started = $info->startTime ?? ($call->dateCreated instanceof \DateTime ? DateTimeImmutable::createFromMutable($call->dateCreated) : null);
            if ($started === null || $started->getTimestamp() >= $since->getTimestamp()) {
                $calls[] = $info;
            }
        }

        return $calls;
    }

    public function sendSms(string $from, string $to, string $body): string
    {
        return $this->client->messages->create($to, ['from' => $from, 'body' => $body])->sid;
    }

    public function messages(?string $from, ?string $to, DateTimeInterface $since): array
    {
        $sent = [];
        $received = [];
        foreach ($this->client->messages->read(array_filter(['from' => $from, 'to' => $to]), self::PAGE) as $message) {
            $created = $message->dateCreated instanceof \DateTime ? DateTimeImmutable::createFromMutable($message->dateCreated) : null;
            if ($created !== null && $created->getTimestamp() < $since->getTimestamp()) {
                continue;
            }
            $info = new MessageInfo(
                (string) $message->sid,
                (string) $message->from,
                (string) $message->to,
                (string) $message->body,
                self::messageStatus((string) $message->status),
                $created,
                $message->errorCode !== null ? (int) $message->errorCode : null,
            );
            if (str_starts_with((string) $message->direction, 'outbound')) {
                $sent[] = $info;
            } else {
                $received[] = $info;
            }
        }

        // Pair each text sent with the record of the rehearsal number
        // receiving it (oldest first, each used once): either one arriving
        // means it got there. A received record with no sent one (the sender
        // isn't on this account) stands on its own.
        $sent = array_reverse($sent);
        $paired = [];
        foreach (array_reverse($received) as $in) {
            foreach ($sent as $i => $out) {
                if (!isset($paired[$i]) && !$out->failed() && $out->from === $in->from && $out->to === $in->to && $out->body === $in->body) {
                    $out->status = MessageInfo::ARRIVED;
                    $paired[$i] = true;
                    continue 2;
                }
            }
            $sent[] = $in;
        }
        usort($sent, fn (MessageInfo $a, MessageInfo $b) => ($b->created?->getTimestamp() ?? 0) <=> ($a->created?->getTimestamp() ?? 0));

        return array_values($sent);
    }

    /** Twilio's message status, as arrived, pending or failed. */
    private static function messageStatus(string $status): string
    {
        return match ($status) {
            'delivered', 'received', 'read' => MessageInfo::ARRIVED,
            'undelivered', 'failed', 'canceled' => MessageInfo::FAILED,
            default => MessageInfo::PENDING,
        };
    }

    public function findNumber(string $phoneNumber): ?NumberConfig
    {
        // Twilio's PhoneNumber filter also matches partial numbers, so only an
        // exact match counts: a truncated setting must never resolve to some
        // other number on the account.
        $exact = array_values(array_filter(
            $this->client->incomingPhoneNumbers->read(['phoneNumber' => $phoneNumber], 20),
            fn ($number) => (string) $number->phoneNumber === $phoneNumber,
        ));
        if (count($exact) !== 1) {
            return null;
        }
        $number = $exact[0];

        $fields = [];
        foreach (NumberConfig::FIELDS as $field) {
            $fields[$field] = (string) ($number->$field ?? '');
        }

        return new NumberConfig(
            (string) $number->sid,
            (string) $number->phoneNumber,
            $fields,
            $number->trunkSid ?: null,
            (string) $number->friendlyName,
        );
    }

    public function updateNumber(string $sid, array $fields): void
    {
        $this->client->incomingPhoneNumbers($sid)->update($fields);
    }

    public function inboundSmsHandledBy(string $numberSid): ?string
    {
        foreach ($this->client->messaging->v1->services->read(self::PAGE) as $service) {
            if ($service->useInboundWebhookOnNumber) {
                continue;
            }
            foreach ($this->client->messaging->v1->services($service->sid)->phoneNumbers->read(400) as $number) {
                if ($number->sid === $numberSid) {
                    return sprintf('%s (%s)', $service->friendlyName, $service->sid);
                }
            }
        }

        return null;
    }

    public function smsCampaign(string $numberSid): ?array
    {
        foreach ($this->client->messaging->v1->services->read(self::PAGE) as $service) {
            foreach ($this->client->messaging->v1->services($service->sid)->phoneNumbers->read(400) as $number) {
                if ($number->sid !== $numberSid) {
                    continue;
                }
                $campaign = $this->client->messaging->v1->services($service->sid)->usAppToPerson->read(1)[0] ?? null;

                return [
                    'service' => sprintf('%s (%s)', $service->friendlyName, $service->sid),
                    'campaign' => $campaign?->usAppToPersonUsecase,
                    'status' => $campaign?->campaignStatus,
                ];
            }
        }

        return null;
    }

    public function liveConferences(DateTimeInterface $since, array $numbers): array
    {
        $ours = fn (string $number) => in_array(ltrim($number, '+'), array_map(fn ($n) => ltrim($n, '+'), $numbers), true);
        $conferences = [];
        // No date filter on the query: the SDK sends dateCreatedAfter as
        // DateCreated> (strictly after that day), which leaves out every
        // conference started today. Few conferences are live at once, so
        // read them all and drop the older ones below.
        foreach ($this->client->conferences->read([
            'status' => 'in-progress',
        ], self::PAGE) as $conference) {
            $created = $conference->dateCreated instanceof \DateTime ? $conference->dateCreated->getTimestamp() : PHP_INT_MAX;
            if ($created < $since->getTimestamp()) {
                continue;
            }
            // Only a conference one of the rehearsal's numbers is in: yap's
            // conference names carry no owner, and a live helpline on the
            // same account has conferences of its own.
            foreach ($this->client->conferences((string) $conference->sid)->participants->read([], 50) as $participant) {
                $call = $this->client->calls((string) $participant->callSid)->fetch();
                if ($ours((string) $call->from) || $ours((string) $call->to)) {
                    $conferences[(string) $conference->sid] = (string) $conference->friendlyName;
                    break;
                }
            }
        }

        return $conferences;
    }

    public function conferenceCalls(string $sid): array
    {
        $calls = [];
        foreach ($this->client->conferences($sid)->participants->read([], 50) as $participant) {
            $calls[] = $this->callInfo($this->client->calls((string) $participant->callSid)->fetch());
        }

        return $calls;
    }

    public function endConference(string $sid): void
    {
        $this->client->conferences($sid)->update(['status' => 'completed']);
    }

    private function callInfo(object $call): CallInfo
    {
        return new CallInfo(
            (string) $call->sid,
            (string) $call->from,
            (string) $call->to,
            (string) $call->status,
            (string) $call->direction,
            $call->startTime instanceof \DateTime ? DateTimeImmutable::createFromMutable($call->startTime) : null,
            (int) $call->duration,
            $call->parentCallSid ?: null,
        );
    }
}
