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
        $messages = [];
        foreach ($this->client->messages->read(array_filter(['from' => $from, 'to' => $to]), self::PAGE) as $message) {
            $created = $message->dateCreated instanceof \DateTime ? DateTimeImmutable::createFromMutable($message->dateCreated) : null;
            if ($created !== null && $created->getTimestamp() < $since->getTimestamp()) {
                continue;
            }
            $messages[] = new MessageInfo(
                (string) $message->sid,
                (string) $message->from,
                (string) $message->to,
                (string) $message->body,
                (string) $message->status,
                $created,
            );
        }

        return $messages;
    }

    public function findNumber(string $phoneNumber): ?NumberConfig
    {
        $found = $this->client->incomingPhoneNumbers->read(['phoneNumber' => $phoneNumber], 2);
        if (count($found) !== 1) {
            return null;
        }
        $number = $found[0];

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
        foreach ($this->client->messaging->v1->services->read([], self::PAGE) as $service) {
            if ($service->useInboundWebhookOnNumber) {
                continue;
            }
            foreach ($this->client->messaging->v1->services($service->sid)->phoneNumbers->read([], 400) as $number) {
                if ($number->sid === $numberSid) {
                    return sprintf('%s (%s)', $service->friendlyName, $service->sid);
                }
            }
        }

        return null;
    }

    public function liveConferences(DateTimeInterface $since): array
    {
        $conferences = [];
        foreach ($this->client->conferences->read([
            'status' => 'in-progress',
            'dateCreatedAfter' => (new DateTimeImmutable('@' . $since->getTimestamp()))->format('Y-m-d'),
        ], self::PAGE) as $conference) {
            $created = $conference->dateCreated instanceof \DateTime ? $conference->dateCreated->getTimestamp() : PHP_INT_MAX;
            if ($created >= $since->getTimestamp()) {
                $conferences[(string) $conference->sid] = (string) $conference->friendlyName;
            }
        }

        return $conferences;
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
