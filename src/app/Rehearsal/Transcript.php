<?php

namespace App\Rehearsal;

use Illuminate\Support\Str;

/**
 * Fuzzy matching of what speech recognition says a leg heard against the
 * prompts yap is expected to play. Speech recognition is noisy, so a phrase
 * matches when, after lower-casing, stripping punctuation and accents and
 * spelling out digits, either the phrase appears as is, or every word of it
 * longer than two letters appears somewhere in the text.
 */
class Transcript
{
    private const DIGITS = ['0' => 'zero', '1' => 'one', '2' => 'two', '3' => 'three', '4' => 'four',
        '5' => 'five', '6' => 'six', '7' => 'seven', '8' => 'eight', '9' => 'nine'];

    public static function normalize(string $text): string
    {
        // Str::ascii, not iconv: iconv's transliteration depends on the
        // platform (macOS turns "ó" into "'o", splitting the word).
        $text = Str::ascii(mb_strtolower($text));
        // "press 2" and "press two" are the same prompt.
        $text = preg_replace_callback('/\d/', fn ($m) => ' ' . self::DIGITS[$m[0]] . ' ', $text);
        $text = preg_replace('/[^a-z ]+/', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    public static function contains(string $heard, string $phrase): bool
    {
        $heard = self::normalize($heard);
        $phrase = self::normalize($phrase);
        if ($phrase === '') {
            return true;
        }
        if (str_contains(" {$heard} ", " {$phrase} ")) {
            return true;
        }

        $words = array_flip(explode(' ', $heard));
        $significant = array_filter(explode(' ', $phrase), fn (string $word) => strlen($word) > 2);
        if ($significant === []) {
            return false;
        }
        foreach ($significant as $word) {
            if (!isset($words[$word])) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $phrases */
    public static function containsAny(string $heard, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            if (self::contains($heard, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /** The last $chars characters of $text, for a failure message or the report. */
    public static function tail(string $text, int $chars = 400): string
    {
        $text = trim($text);

        return mb_strlen($text) > $chars ? '…' . mb_substr($text, -$chars) : ($text === '' ? '(nothing transcribed)' : $text);
    }
}
