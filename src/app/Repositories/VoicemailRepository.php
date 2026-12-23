<?php

namespace App\Repositories;

use App\Constants\EventId;
use App\Constants\EventStatusId;
use App\Models\RecordEvent;
use App\Models\EventStatus;
use App\Services\RecordingCredentialsService;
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

    /**
     * Whose Twilio token may play or delete each voicemail's recording, keyed
     * by meta. Voicemails stored before #1744 have no source in their meta.
     *
     * @param array<?string> $metas
     * @return array<string, int>
     */
    public function sources(int $service_body_id, array $metas): array
    {
        $sources = [];
        $old = [];
        foreach (array_filter($metas, 'is_string') as $meta) {
            $decoded = json_decode($meta);
            $recording = RecordingCredentialsService::parseUrl($decoded->url ?? null);
            $sources[$meta] = $recording === null
                ? RecordingCredentialsService::NOBODY
                : $decoded->source ?? null;
            if ($sources[$meta] === null) {
                $old[$meta] = strtolower($recording['recording']);
            }
        }
        if ($old === []) {
            return $sources;
        }

        $oldSource = app(RecordingCredentialsService::class)->sourceOfOldVoicemail($service_body_id);
        $elsewhere = $oldSource === RecordingCredentialsService::CONFIG
            ? $this->storedFirstElsewhere($service_body_id, array_keys($old))
            : [];
        foreach ($old as $meta => $recordingSid) {
            $sources[$meta] = isset($elsewhere[$recordingSid]) ? RecordingCredentialsService::NOBODY : $oldSource;
        }

        return $sources;
    }

    /**
     * sources() for the voicemails of these callsids, so that deleting many
     * looks them up once.
     *
     * @param string[] $call_sids
     * @return array<string, int>
     */
    public function sourcesForCalls(int $service_body_id, array $call_sids): array
    {
        return $this->sources($service_body_id, RecordEvent::query()
            ->where('event_id', EventId::VOICEMAIL)
            ->where('service_body_id', $service_body_id)
            ->whereIn('callsid', $call_sids)
            ->pluck('meta')
            ->all());
    }

    /**
     * Which of these voicemails' recordings another service body stored first,
     * so they are theirs: nobody can file a recording before Twilio reports it
     * to the service body it was left for. Keyed by lowercase recording SID.
     *
     * One pass over the voicemail events with no join, because event_id and
     * meta have no index and joins here have timed out on large tables (#1708).
     *
     * @param string[] $metas of recording URLs, without a source
     * @return array<string, true>
     */
    private function storedFirstElsewhere(int $service_body_id, array $metas): array
    {
        $first = [];
        foreach (array_chunk($metas, self::CALLSID_CHUNK_SIZE) as $chunk) {
            // The original may have been stored with http.
            $http = str_replace('"https:', '"http:', $chunk);
            $events = RecordEvent::query()
                ->where('event_id', EventId::VOICEMAIL)
                ->whereIn('meta', array_merge($chunk, $http))
                ->orderBy('id')
                ->get(['id', 'service_body_id', 'meta']);
            foreach ($events as $event) {
                $recordingSid = strtolower(basename(json_decode($event->meta)->url));
                $first[$recordingSid] ??= intval($event->service_body_id) !== $service_body_id;
            }
        }

        return array_filter($first);
    }

    /**
     * @param array<string, int>|null $sources from sourcesForCalls(), when deleting many
     */
    public function delete($service_body_id, $call_sid, ?array $sources = null): bool
    {
        $event = RecordEvent::query()
            ->where('event_id', EventId::VOICEMAIL)
            ->where('service_body_id', $service_body_id)
            ->where('callsid', $call_sid)
            ->first();

        if (!$event) {
            return false;
        }

        $sources ??= $this->sources(intval($service_body_id), [$event->meta]);
        $this->deleteTwilioRecording($event->meta, $sources[$event->meta] ?? RecordingCredentialsService::NOBODY);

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
     * deleting them there removes their Twilio recordings. Only removes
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
     * the small event_status table as literal values, in chunks. This holds
     * whether or not the System Health schema upgrade has been run.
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
     * @return array{account: string, recording: string}|null null when the voicemail has no recording
     */
    public static function recordingFromMeta(?string $meta): ?array
    {
        if ($meta === null || $meta === '') {
            return null;
        }

        $decoded = json_decode($meta);
        if (is_object($decoded) && in_array($decoded->url ?? null, [null, ''], true)) {
            return null;
        }

        return RecordingCredentialsService::parseUrl($decoded->url ?? null)
            ?? throw new RuntimeException('Voicemail recording URL is not a Twilio recording');
    }

    private function deleteTwilioRecording(?string $meta, int $source): void
    {
        $recording = self::recordingFromMeta($meta);
        if ($recording === null) {
            return;
        }

        // A source has one set of credentials at most.
        $credentials = app(RecordingCredentialsService::class)->candidates($recording['account'], $source)[0] ?? null;
        if ($credentials === null) {
            throw new RuntimeException('No Twilio credentials for the account that has this recording');
        }

        app(TwilioService::class)->deleteRecording($recording['recording'], $recording['account'], $credentials);
    }
}
