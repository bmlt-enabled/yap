<?php

namespace App\Rehearsal\Telephony;

use DateTimeInterface;

/**
 * The Twilio account, as far as the rehearsal uses it. TwilioTelephony talks
 * to the real REST API; the test suite swaps in a scripted fake.
 */
interface Telephony
{
    /** Place a call that runs $twiml when answered. Returns the call SID. */
    public function placeCall(string $from, string $to, string $twiml, int $timeLimit): string;

    /** Replace what a live call is doing with $twiml. */
    public function updateCall(string $sid, string $twiml): void;

    public function hangUp(string $sid): void;

    public function call(string $sid): CallInfo;

    /** @return list<CallInfo> calls started at or after $since, newest first */
    public function calls(?string $from, ?string $to, DateTimeInterface $since): array;

    public function sendSms(string $from, string $to, string $body): string;

    /**
     * Texts sent at or after $since, newest first, one entry per text (not
     * one per log record), each ARRIVED, PENDING or FAILED.
     *
     * @return list<MessageInfo>
     */
    public function messages(?string $from, ?string $to, DateTimeInterface $since): array;

    /** The account's incoming number, or null when the account doesn't own it. */
    public function findNumber(string $phoneNumber): ?NumberConfig;

    /** @param array<string, string> $fields NumberConfig::FIELDS keys */
    public function updateNumber(string $sid, array $fields): void;

    /**
     * The messaging service that takes $number's inbound SMS itself (so the
     * number's own SmsUrl is ignored), or null when the number's SmsUrl is used.
     */
    public function inboundSmsHandledBy(string $numberSid): ?string;

    /**
     * How $number sends SMS: the messaging service it is in and that
     * service's A2P 10DLC campaign, or null when it is in no messaging service.
     *
     * @return array{service: string, campaign: ?string, status: ?string}|null
     */
    public function smsCampaign(string $numberSid): ?array;

    /**
     * In-progress conferences created at or after $since that one of
     * $numbers is in (a participant's call is to or from it): sid => friendly
     * name. Other conferences on the account, such as a live helpline's,
     * are never returned.
     *
     * @param list<string> $numbers
     */
    public function liveConferences(DateTimeInterface $since, array $numbers): array;

    /**
     * The calls in conference $sid now, each with the numbers it is from and to.
     *
     * @return list<CallInfo>
     */
    public function conferenceCalls(string $sid): array;

    public function endConference(string $sid): void;
}
