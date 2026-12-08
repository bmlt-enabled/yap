<?php

namespace App\Repositories;

use App\Constants\EventId;
use App\Constants\EventStatusId;
use App\Models\EventStatus;
use App\Models\RecordEvent;
use App\Services\TwilioService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VoicemailRepository
{
    public function get($service_body_id): array
    {
        return DB::select(
            "SELECT re.`callsid`,s.`pin`,r.`from_number`,r.`to_number`,CONCAT(re.`event_time`, 'Z') as event_time,re.`meta` FROM records_events re
    LEFT OUTER JOIN records r ON re.callsid = r.callsid
    LEFT OUTER JOIN sessions s ON r.callsid = s.callsid
    LEFT OUTER JOIN event_status es ON re.callsid = es.callsid and es.event_id = ? where re.event_id = ? and service_body_id = ? and (es.id IS NULL OR es.status NOT IN (?, ?));",
            [
                EventId::VOICEMAIL,
                EventId::VOICEMAIL,
                $service_body_id,
                EventStatusId::VOICEMAIL_DELETED,
                EventStatusId::VOICEMAIL_RECORDING_DELETED,
            ]
        );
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
     * deleting them there removes their Twilio recordings. Only clears
     * VOICEMAIL_DELETED rows of voicemail events: voicemails whose recording
     * was deleted (VOICEMAIL_RECORDING_DELETED) stay hidden. Returns how many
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
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('event_status')
                    ->whereColumn('event_status.callsid', 'records_events.callsid')
                    ->where('event_status.event_id', EventId::VOICEMAIL)
                    ->where('event_status.status', EventStatusId::VOICEMAIL_DELETED);
            });
    }

    /**
     * Remove the Twilio recording, then hide the voicemail from the admin list
     * as VOICEMAIL_RECORDING_DELETED, so "Restore hidden voicemails" never
     * offers it again. A recording Twilio has already removed (HTTP 404) is
     * treated as success.
     */
    public function delete(string $callsid): ?EventStatus
    {
        $event = RecordEvent::query()
            ->where('event_id', EventId::VOICEMAIL)
            ->where('callsid', $callsid)
            ->first();

        if (!$event) {
            return null;
        }

        $this->deleteTwilioRecording($event->meta);

        return EventStatus::updateOrCreate(
            [
                'callsid' => $callsid,
                'event_id' => EventId::VOICEMAIL,
            ],
            [
                'status' => EventStatusId::VOICEMAIL_RECORDING_DELETED,
            ]
        );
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
