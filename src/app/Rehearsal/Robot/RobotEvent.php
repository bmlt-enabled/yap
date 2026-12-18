<?php

namespace App\Rehearsal\Robot;

/**
 * One line of the robot's log: a call to a robot number ("call"), an SMS to
 * one ("sms"), a transcribed utterance ("transcript"), a transcription
 * lifecycle event, or a call status callback ("status").
 */
class RobotEvent
{
    public function __construct(
        public int $seq,
        public string $type,
        public string $party = '',
        public string $callSid = '',
        public string $from = '',
        public string $to = '',
        public string $text = '',
        public float $at = 0.0,
        public string $behaviour = '',
        public string $detail = '',
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['seq'] ?? 0),
            (string) ($data['type'] ?? ''),
            (string) ($data['party'] ?? ''),
            (string) ($data['call_sid'] ?? ''),
            (string) ($data['from'] ?? ''),
            (string) ($data['to'] ?? ''),
            (string) ($data['text'] ?? $data['body'] ?? ''),
            (float) ($data['at'] ?? 0),
            (string) ($data['behaviour'] ?? ''),
            (string) ($data['detail'] ?? $data['status'] ?? ''),
        );
    }
}
