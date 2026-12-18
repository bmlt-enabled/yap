<?php

namespace App\Rehearsal\Telephony;

use DateTimeImmutable;

class MessageInfo
{
    public function __construct(
        public string $sid,
        public string $from,
        public string $to,
        public string $body,
        public string $status = '',
        public ?DateTimeImmutable $created = null,
    ) {
    }
}
