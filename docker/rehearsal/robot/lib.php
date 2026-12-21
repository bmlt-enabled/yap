<?php

/**
 * The rehearsal robot: the TwiML and event log behind the volunteer, caller and
 * extension numbers during `php artisan yap:rehearse` (#1685).
 *
 * It is not part of yap. The staging container serves it at /__rehearsal/,
 * next to the yap install, so Twilio reaches it through the same ngrok tunnel.
 *
 * - action=voice: an inbound call to a robot number. Logs a "call" event and
 *   answers with the TwiML for ?behaviour=: listen (answer, transcribe what it
 *   hears, hold the line), reject (busy) or hangup. ?delay=N answers N seconds
 *   late, so the caller can hang up while it still rings. one-line behaves like
 *   one phone: it answers (listen) when its line is free and is busy (reject)
 *   while it is on a call; the "call" event says which. ?line= names the line,
 *   so a number pointed anew never inherits a line held under an old pointing.
 * - action=sms: an inbound SMS to a robot number. Logged, never answered.
 * - action=transcript: a Real-Time Transcription callback (<Start><Transcription>).
 * - action=status: a call status callback. One that says a one-line number's
 *   call ended frees its line.
 * - action=events: the log as JSON, after ?after=<seq>, for the harness.
 * - action=reset: empty the log.
 * - action=install: how the staging install's first request went, written by
 *   entrypoint.sh.
 * - action=tone: a one-second tone (WAV), a playable custom-extensions greeting;
 *   each fetch is logged, so the rehearsal sees the greeting was played.
 *
 * Every action needs ?token= equal to YAP_REHEARSAL_ROBOT_TOKEN.
 */

namespace YapRehearsalRobot;

const MAX_DELAY_SECONDS = 12; // Twilio gives up on a webhook after 15s

function authorized(?string $expected, ?string $given): bool
{
    return is_string($expected) && $expected !== '' && is_string($given) && hash_equals($expected, $given);
}

function xml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/**
 * <Start><Transcription> for what this leg hears. For an inbound call to a
 * robot number and for a call the harness placed, the inbound track is the
 * audio coming from the far end, i.e. what this party hears.
 */
function startTranscription(string $callbackUrl, string $name, string $language): string
{
    return sprintf(
        '<Start><Transcription name="%s" statusCallbackUrl="%s" track="inbound_track" languageCode="%s" partialResults="false"/></Start>',
        xml($name),
        xml($callbackUrl),
        xml($language),
    );
}

/** <Pause>s adding up to $seconds, so a leg holds the line without a single huge pause. */
function hold(int $seconds): string
{
    $out = '';
    for ($left = max(1, $seconds); $left > 0; $left -= 60) {
        $out .= sprintf('<Pause length="%d"/>', min(60, $left));
    }

    return $out;
}

/**
 * TwiML for an inbound call to a robot number.
 *
 * @param string $transcriptUrl where the transcription callbacks go
 */
function voiceTwiml(string $behaviour, string $party, string $transcriptUrl, string $language = 'en-US', int $holdSeconds = 300): string
{
    $body = match ($behaviour) {
        'reject' => '<Reject reason="busy"/>',
        'hangup' => '<Hangup/>',
        'listen' => startTranscription($transcriptUrl, "robot-{$party}", $language) . hold($holdSeconds),
        default => null,
    };
    if ($body === null) {
        throw new \InvalidArgumentException("Unknown robot behaviour: {$behaviour}");
    }

    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<Response>{$body}</Response>\n";
}

/** The call statuses that end a call, and free a one-line robot's line. */
const LINE_FREEING_STATUSES = ['completed', 'busy', 'failed', 'no-answer', 'canceled'];

/** A line held longer than this is free again: its status callback was lost. */
const LINE_STALE_SECONDS = 900;

function lineFile(string $dir, string $party): string
{
    return $dir . '/line-' . preg_replace('/[^A-Za-z0-9_-]/', '', $party) . '.json';
}

/**
 * Run $then holding the lock on $party's line, so two calls that reach a
 * one-line number at the same moment can't both find it free.
 *
 * @template T
 * @param callable(string): T $then given the line's file
 * @return T
 */
function withLine(string $dir, string $party, callable $then): mixed
{
    $file = lineFile($dir, $party);
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) {
        throw new \RuntimeException("Cannot lock {$file}");
    }
    flock($lock, LOCK_EX);
    try {
        return $then($file);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * A call to a one-line robot number: take its line for $callSid and answer,
 * or find it held by another call and be busy. True when the call gets the
 * line (it was free, held under another ?line=, stale, or already this call's).
 */
function claimLine(string $dir, string $party, string $line, string $callSid, float $now): bool
{
    return withLine($dir, $party, function (string $file) use ($line, $callSid, $now): bool {
        $held = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($held)
            && ($held['line'] ?? '') === $line
            && ($held['call_sid'] ?? '') !== $callSid
            && $now - (float) ($held['at'] ?? 0) < LINE_STALE_SECONDS) {
            return false;
        }
        file_put_contents($file, json_encode(['line' => $line, 'call_sid' => $callSid, 'at' => $now]));

        return true;
    });
}

/** A status callback: free $party's line if it says the call holding it ended. True when it did. */
function releaseLine(string $dir, string $party, string $callSid, string $status): bool
{
    if (!in_array($status, LINE_FREEING_STATUSES, true) || $callSid === '') {
        return false;
    }

    return withLine($dir, $party, function (string $file) use ($callSid): bool {
        $held = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($held) && ($held['call_sid'] ?? '') === $callSid) {
            unlink($file);

            return true;
        }

        return false;
    });
}

/** The text in a transcription callback's TranscriptionData, if any. */
function transcriptText(array $params): ?string
{
    $data = json_decode((string) ($params['TranscriptionData'] ?? ''), true);
    $text = is_array($data) ? ($data['transcript'] ?? null) : null;

    return is_string($text) && trim($text) !== '' ? trim($text) : null;
}

/**
 * The event to log for a request, or null when there is nothing to keep.
 *
 * @param array<string, mixed> $query
 * @param array<string, mixed> $params the POST (or GET) body Twilio sent
 * @return ?array<string, mixed>
 */
function eventFor(string $action, array $query, array $params, float $now): ?array
{
    $base = [
        'at' => $now,
        'party' => (string) ($query['party'] ?? ''),
        'tag' => (string) ($query['tag'] ?? ''),
        'call_sid' => (string) ($params['CallSid'] ?? ''),
    ];

    return match ($action) {
        'voice' => $base + [
            'type' => 'call',
            'from' => (string) ($params['From'] ?? ''),
            'to' => (string) ($params['To'] ?? ''),
            'behaviour' => (string) ($query['behaviour'] ?? ''),
        ],
        'sms' => $base + [
            'type' => 'sms',
            'call_sid' => '',
            'message_sid' => (string) ($params['MessageSid'] ?? $params['SmsSid'] ?? ''),
            'from' => (string) ($params['From'] ?? ''),
            'to' => (string) ($params['To'] ?? ''),
            'body' => (string) ($params['Body'] ?? ''),
        ],
        'transcript' => ($params['TranscriptionEvent'] ?? '') === 'transcription-content' && transcriptText($params) !== null
            ? $base + [
                'type' => 'transcript',
                'text' => transcriptText($params),
                'final' => filter_var($params['Final'] ?? 'true', FILTER_VALIDATE_BOOLEAN),
                'language' => (string) ($params['LanguageCode'] ?? ''),
                'track' => (string) ($params['Track'] ?? ''),
            ]
            : (in_array($params['TranscriptionEvent'] ?? '', ['transcription-started', 'transcription-stopped', 'transcription-error'], true)
                ? $base + ['type' => (string) $params['TranscriptionEvent'], 'detail' => (string) ($params['TranscriptionError'] ?? '')]
                : null),
        'status' => $base + [
            'type' => 'status',
            'status' => (string) ($params['CallStatus'] ?? ''),
            'from' => (string) ($params['From'] ?? ''),
            'to' => (string) ($params['To'] ?? ''),
        ],
        // Twilio fetched the custom-extensions greeting.
        'tone' => $base + ['type' => 'tone'],
        default => null,
    };
}

/** Append $event to the JSON-lines log and return its sequence number (1-based). */
function append(string $file, array $event): int
{
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        throw new \RuntimeException("Cannot open {$file}");
    }
    try {
        flock($handle, LOCK_EX);
        $seq = 0;
        while (fgets($handle) !== false) {
            $seq++;
        }
        $event = ['seq' => ++$seq] + $event;
        fwrite($handle, json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        fflush($handle);

        return $seq;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** @return list<array<string, mixed>> events with seq > $after */
function read(string $file, int $after = 0): array
{
    if (!is_file($file)) {
        return [];
    }
    $events = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $event = json_decode($line, true);
        if (is_array($event) && ($event['seq'] ?? 0) > $after) {
            $events[] = $event;
        }
    }

    return $events;
}

/** A one-second 440 Hz tone as an 8 kHz 16-bit mono WAV. */
function tone(int $seconds = 1): string
{
    $rate = 8000;
    $samples = '';
    for ($i = 0; $i < $rate * $seconds; $i++) {
        $samples .= pack('v', (int) (8000 * sin(2 * M_PI * 440 * $i / $rate)) & 0xFFFF);
    }

    return 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVE'
        . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
        . 'data' . pack('V', strlen($samples)) . $samples;
}
