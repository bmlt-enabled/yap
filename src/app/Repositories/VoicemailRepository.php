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
     * How many callsids go into one whereIn() against event_status.
     */
    private const CALLSID_CHUNK_SIZE = 500;

    /**
     * Voicemails of this service body that were only hidden from the admin
     * list, so their recordings may still be in Twilio.
     */
    public function hiddenCount(int $service_body_id): int
    {
        $count = 0;
        foreach (array_chunk($this->voicemailCallsids($service_body_id), self::CALLSID_CHUNK_SIZE) as $chunk) {
            $count += $this->hiddenStatuses($chunk)->count();
        }

        return $count;
    }

    /**
     * Put this service body's hidden voicemails back on the admin list, so
     * deleting them there removes their Twilio recordings. Only clears
     * VOICEMAIL_DELETED rows of voicemail events: voicemails whose recording
     * was deleted (VOICEMAIL_RECORDING_DELETED) stay hidden. Returns how many
     * voicemails came back.
     *
     * Never compares callsid across records_events and event_status in SQL:
     * on installs whose records_events is still latin1 (the pre-Laravel
     * schema) and event_status is utf8mb4, MySQL converts every
     * records_events.callsid and can't use its index, which on a large table
     * runs past the admin page's request timeout (#1708). The callsids are
     * read through the service_body_id index instead, and matched against
     * the small event_status table as literal values, in chunks.
     */
    public function restoreHidden(int $service_body_id): int
    {
        $callsids = $this->voicemailCallsids($service_body_id);
        if (count($callsids) === 0) {
            return 0;
        }

        return DB::transaction(function () use ($callsids) {
            $restored = 0;
            foreach (array_chunk($callsids, self::CALLSID_CHUNK_SIZE) as $chunk) {
                $restored += $this->hiddenStatuses($chunk)->delete();
            }

            return $restored;
        });
    }

    /**
     * The distinct callsids of this service body's voicemail events.
     *
     * @return string[]
     */
    private function voicemailCallsids(int $service_body_id): array
    {
        return RecordEvent::query()
            ->where('service_body_id', $service_body_id)
            ->where('event_id', EventId::VOICEMAIL)
            ->whereNotNull('callsid')
            ->distinct()
            ->pluck('callsid')
            ->map(fn ($callsid) => (string) $callsid)
            ->filter(fn ($callsid) => $callsid !== '')
            ->values()
            ->all();
    }

    /**
     * The VOICEMAIL_DELETED status rows of voicemail events for these callsids.
     *
     * @param string[] $callsids
     */
    private function hiddenStatuses(array $callsids)
    {
        return EventStatus::query()
            ->where('event_id', EventId::VOICEMAIL)
            ->where('status', EventStatusId::VOICEMAIL_DELETED)
            ->whereIn('callsid', $callsids);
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
