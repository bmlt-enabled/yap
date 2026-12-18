<?php

namespace App\Rehearsal\Telephony;

/**
 * An incoming phone number's webhook configuration: what the rehearsal records
 * before it repoints a number, and puts back afterwards.
 */
class NumberConfig
{
    /** Twilio's IncomingPhoneNumber update parameters, in the SDK's casing. */
    public const FIELDS = [
        'voiceUrl', 'voiceMethod', 'voiceFallbackUrl', 'voiceFallbackMethod',
        'voiceApplicationSid', 'statusCallback', 'statusCallbackMethod',
        'smsUrl', 'smsMethod', 'smsFallbackUrl', 'smsFallbackMethod', 'smsApplicationSid',
    ];

    /** @param array<string, string> $fields */
    public function __construct(
        public string $sid,
        public string $phoneNumber,
        public array $fields,
        public ?string $trunkSid = null,
        public string $friendlyName = '',
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'sid' => $this->sid,
            'phone_number' => $this->phoneNumber,
            'friendly_name' => $this->friendlyName,
            'trunk_sid' => $this->trunkSid,
            'fields' => $this->fields,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['sid'],
            (string) $data['phone_number'],
            array_map('strval', (array) $data['fields']),
            $data['trunk_sid'] ?? null,
            (string) ($data['friendly_name'] ?? ''),
        );
    }
}
