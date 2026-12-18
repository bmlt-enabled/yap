<?php

namespace App\Rehearsal;

/**
 * TwiML for the legs the harness drives: the caller it places, and the robot
 * volunteer legs it takes over once they answer.
 *
 * A leg starts with start(): a live transcription of what it hears, then a
 * long hold. Every later step replaces the leg's TwiML through the calls API
 * with one action (press digits, speak) followed by another hold.
 *
 * Unverified assumption, to confirm on the first live run (see "Assumptions
 * to verify" in docs/miscellaneous/rehearsal.md): a <Start><Transcription>
 * fork lives as long as the call, so the transcript keeps flowing across
 * those updates. If it stops at the first update, every update must start
 * the transcription again.
 */
class LegTwiml
{
    public const HOLD_SECONDS = 300;

    public static function start(string $transcriptUrl, string $name, string $language = 'en-US', int $hold = self::HOLD_SECONDS): string
    {
        return self::response(self::startTranscription($transcriptUrl, $name, $language) . self::hold($hold));
    }

    /** Press $digits (each "w" waits half a second), then hold the line. */
    public static function press(string $digits, int $hold = self::HOLD_SECONDS): string
    {
        if (!preg_match('/^[0-9*#w]+$/', $digits)) {
            throw new \InvalidArgumentException("Not DTMF: {$digits}");
        }

        return self::response(sprintf('<Play digits="%s"/>', $digits) . self::hold($hold));
    }

    /** Speak $text into the call (a spoken answer, or a passphrase for the other side to hear), then hold. */
    public static function say(string $text, int $hold = self::HOLD_SECONDS, string $language = 'en-US', int $times = 1): string
    {
        $said = '';
        for ($i = 0; $i < max(1, $times); $i++) {
            $said .= ($i > 0 ? '<Pause length="2"/>' : '') . sprintf('<Say language="%s">%s</Say>', self::xml($language), self::xml($text));
        }

        return self::response($said . self::hold($hold));
    }

    /** Speak $text, then hang up (ends a voicemail recording). */
    public static function sayThenHangUp(string $text): string
    {
        return self::response(sprintf('<Pause length="1"/><Say>%s</Say><Pause length="2"/><Hangup/>', self::xml($text)));
    }

    /**
     * Stop transcribing in one language and start in another, then press
     * $digits: after picking Spanish at the language selector, the rest of the
     * call has to be transcribed as Spanish.
     */
    public static function switchLanguageAndPress(
        string $transcriptUrl,
        string $stopName,
        string $startName,
        string $language,
        string $digits,
        int $hold = self::HOLD_SECONDS,
    ): string {
        return self::response(
            sprintf('<Stop><Transcription name="%s"/></Stop>', self::xml($stopName))
            . self::startTranscription($transcriptUrl, $startName, $language)
            . sprintf('<Play digits="%s"/>', self::xml($digits))
            . self::hold($hold)
        );
    }

    public static function startTranscription(string $callbackUrl, string $name, string $language): string
    {
        return sprintf(
            '<Start><Transcription name="%s" statusCallbackUrl="%s" track="inbound_track" languageCode="%s" partialResults="false"/></Start>',
            self::xml($name),
            self::xml($callbackUrl),
            self::xml($language),
        );
    }

    public static function hold(int $seconds): string
    {
        $out = '';
        for ($left = max(1, $seconds); $left > 0; $left -= 60) {
            $out .= sprintf('<Pause length="%d"/>', min(60, $left));
        }

        return $out;
    }

    private static function response(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Response>' . $body . '</Response>';
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
