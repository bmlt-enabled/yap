<?php

namespace App\Repositories;

use App\Constants\EventId;
use App\Constants\EventStatusId;
use App\Models\RecordEvent;
use App\Models\EventStatus;
use App\Services\TwilioService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VoicemailRepository
{
    public function get($service_body_id): array
    {
        return RecordEvent::query()
            ->with(['record', 'session', 'eventStatus'])
            ->where('event_id', EventId::VOICEMAIL)
            ->where('service_body_id', $service_body_id)
            ->where(function ($query) {
                $query->whereHas('eventStatus', function ($q) {
                    $q->whereNotIn('status', EventStatusId::VOICEMAIL_HIDDEN);
                })->orWhereDoesntHave('eventStatus');
            })
            ->get()
            ->map(function ($event) {
                return [
                    'callsid' => $event->callsid,
                    'pin' => $event->session?->pin,
                    'from_number' => $event->record?->from_number,
                    'to_number' => $event->record?->to_number,
                    'event_time' => $event->event_time . 'Z',
                    'meta' => $event->meta
                ];
            })
            ->toArray();
    }

    public function delete($service_body_id, $call_sid): bool
    {
        $event = RecordEvent::query()
            ->where('event_id', EventId::VOICEMAIL)
            ->where('service_body_id', $service_body_id)
            ->where('callsid', $call_sid)
            ->first();

        if (!$event) {
            return false;
        }

        $this->deleteTwilioRecording($event->meta);

        EventStatus::updateOrCreate(
            [
                'callsid' => $call_sid,
                'event_id' => EventId::VOICEMAIL
            ],
            [
                'status' => EventStatusId::VOICEMAIL_RECORDING_DELETED
            ]
        );

        return true;
    }

    /**
     * Voicemails of this service body that were only hidden from the admin
     * list, so their recordings may still be in Twilio.
     */
    public function hiddenCount(int $service_body_id): int
    {
        return $this->hiddenEvents($service_body_id)->count();
    }

    /**
     * Put this service body's hidden voicemails back on the admin list, so
     * deleting them there removes their Twilio recordings. Returns how many
     * voicemails came back.
     */
    public function restoreHidden(int $service_body_id): int
    {
        return DB::transaction(function () use ($service_body_id) {
            $count = $this->hiddenEvents($service_body_id)->count();
            if ($count === 0) {
                return 0;
            }

            EventStatus::query()
                ->where('event_id', EventId::VOICEMAIL)
                ->where('status', EventStatusId::VOICEMAIL_DELETED)
                ->whereIn(
                    'callsid',
                    RecordEvent::query()
                        ->select('callsid')
                        ->where('event_id', EventId::VOICEMAIL)
                        ->where('service_body_id', $service_body_id)
                )
                ->delete();

            return $count;
        });
    }

    private function hiddenEvents(int $service_body_id)
    {
        return RecordEvent::query()
            ->where('event_id', EventId::VOICEMAIL)
            ->where('service_body_id', $service_body_id)
            ->whereHas('eventStatus', function ($q) {
                $q->where('status', EventStatusId::VOICEMAIL_DELETED);
            });
    }

    public static function recordingSidFromMeta(?string $meta): ?string
    {
        if ($meta === null || $meta === '') {
            return null;
        }

        $decoded = json_decode($meta);
        if (!is_object($decoded)) {
            throw new RuntimeException('Voicemail recording URL is missing a recording SID');
        }

        $url = $decoded->url ?? null;
        if (!is_string($url) || $url === '') {
            return null;
        }

        if (preg_match('#/Recordings/(RE[0-9a-fA-F]+)#', $url, $matches)) {
            return $matches[1];
        }

        throw new RuntimeException('Voicemail recording URL is missing a recording SID');
    }

    private function deleteTwilioRecording(?string $meta): void
    {
        $recordingSid = self::recordingSidFromMeta($meta);
        if ($recordingSid === null) {
            return;
        }

        app(TwilioService::class)->deleteRecording($recordingSid);
    }
}
