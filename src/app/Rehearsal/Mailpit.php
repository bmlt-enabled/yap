<?php

namespace App\Rehearsal;

use Illuminate\Support\Facades\Http;

/**
 * The SMTP sink the staging install sends voicemail email to
 * (https://mailpit.axllent.org/docs/api-v1/).
 */
class Mailpit
{
    public function __construct(private string $url)
    {
    }

    public function clear(): void
    {
        Http::timeout(15)->delete($this->url . '/api/v1/messages');
    }

    /**
     * Messages to $address, newest first, each with its attachments.
     *
     * @return list<array{id: string, subject: string, html: string, text: string, attachments: list<array{part: string, name: string, type: string, size: int}>}>
     */
    public function messagesTo(string $address): array
    {
        $search = Http::timeout(15)->get($this->url . '/api/v1/search', ['query' => sprintf('to:"%s"', $address)]);
        if (!$search->successful()) {
            throw new RehearsalFailed("Mailpit at {$this->url} answered HTTP {$search->status()} to a search.");
        }

        $messages = [];
        foreach ((array) $search->json('messages', []) as $summary) {
            $message = Http::timeout(15)->get($this->url . '/api/v1/message/' . $summary['ID'])->json();
            $messages[] = [
                'id' => (string) $summary['ID'],
                'subject' => (string) ($message['Subject'] ?? ''),
                'html' => (string) ($message['HTML'] ?? ''),
                'text' => (string) ($message['Text'] ?? ''),
                'attachments' => array_map(fn (array $a) => [
                    'part' => (string) ($a['PartID'] ?? ''),
                    'name' => (string) ($a['FileName'] ?? ''),
                    'type' => (string) ($a['ContentType'] ?? ''),
                    'size' => (int) ($a['Size'] ?? 0),
                ], (array) ($message['Attachments'] ?? [])),
            ];
        }

        return $messages;
    }

    public function attachment(string $messageId, string $part): string
    {
        return Http::timeout(30)->get("{$this->url}/api/v1/message/{$messageId}/part/{$part}")->body();
    }
}
