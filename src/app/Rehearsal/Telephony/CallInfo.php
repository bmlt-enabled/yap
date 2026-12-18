<?php

namespace App\Rehearsal\Telephony;

use DateTimeImmutable;

class CallInfo
{
    public const FINAL_STATUSES = ['completed', 'busy', 'failed', 'no-answer', 'canceled'];

    public function __construct(
        public string $sid,
        public string $from,
        public string $to,
        public string $status,
        public string $direction = '',
        public ?DateTimeImmutable $startTime = null,
        public int $duration = 0,
        public ?string $parentSid = null,
    ) {
    }

    public function isOver(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }
}
