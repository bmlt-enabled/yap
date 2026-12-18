<?php

namespace App\Rehearsal\Telephony;

use DateTimeImmutable;

/**
 * One text that was sent, and whether it reached the number it was sent to.
 * Every rehearsal number is a Twilio number, so Twilio logs a text between
 * two of them twice: as sent (outbound) and as received (inbound). Telephony
 * reports it once, as ARRIVED when either record says it got there.
 */
class MessageInfo
{
    /** Delivered, or received by the Twilio number it was sent to. */
    public const ARRIVED = 'arrived';

    /** Accepted, queued or sent, with no word yet that it arrived. */
    public const PENDING = 'pending';

    /** Undelivered or failed; $errorCode says why. */
    public const FAILED = 'failed';

    /** What the usual delivery errors mean for a rehearsal. */
    private const ERRORS = [
        30034 => 'the sending number is not registered on an A2P 10DLC campaign',
        30007 => 'a carrier filtered it as spam',
        30032 => 'the sending toll-free number is not verified',
        30003 => 'the recipient was unreachable',
        30005 => 'the recipient number is unknown or no longer exists',
        30006 => 'the recipient cannot receive texts (a landline, or blocked by the carrier)',
        21610 => 'the recipient has opted out (replied STOP)',
        21608 => 'a trial account can only text verified numbers',
    ];

    public function __construct(
        public string $sid,
        public string $from,
        public string $to,
        public string $body,
        public string $status = self::ARRIVED,
        public ?DateTimeImmutable $created = null,
        public ?int $errorCode = null,
    ) {
    }

    public function arrived(): bool
    {
        return $this->status === self::ARRIVED;
    }

    public function failed(): bool
    {
        return $this->status === self::FAILED;
    }

    /** Why it failed, for the report. */
    public function failure(): string
    {
        if ($this->errorCode === null) {
            return 'Twilio gave no error code';
        }

        return "error {$this->errorCode}" . (isset(self::ERRORS[$this->errorCode]) ? ': ' . self::ERRORS[$this->errorCode] : '');
    }
}
