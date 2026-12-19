<?php

namespace App\Rehearsal;

use Illuminate\Support\Str;

/**
 * Fuzzy matching of what speech recognition says a leg heard against the
 * prompts yap is expected to play. Speech recognition is noisy, so a phrase
 * matches when, after lower-casing, stripping punctuation and accents and
 * spelling out digits, either the phrase appears as is, or every word of it
 * longer than two letters appears somewhere in the text. "No" is the one
 * short word that always counts: it flips the meaning, and without it "no
 * results found" matched "meeting information found, listing the top five
 * results" (the first live rehearsal of 5.0.0-beta8).
 *
 * Recognition also joins and splits compound words ("dialback" or "dial
 * back", "helpline" or "help line"), so both forms are the same: a word of
 * the phrase also matches two neighbouring words heard, and two neighbouring
 * words of the phrase also match one word heard. Each holds for "heard" and
 * "not heard" checks alike, since both use contains().
 */
class Transcript
{
    private const DIGITS = ['0' => 'zero', '1' => 'one', '2' => 'two', '3' => 'three', '4' => 'four',
        '5' => 'five', '6' => 'six', '7' => 'seven', '8' => 'eight', '9' => 'nine'];

    /** Words of two letters or fewer that still have to be heard for a phrase to match. */
    private const SIGNIFICANT_SHORT_WORDS = ['no'];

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

        // Each word heard, and each pair of neighbouring words joined.
        $heardWords = explode(' ', $heard);
        $words = array_flip($heardWords);
        for ($i = 0; $i + 1 < count($heardWords); $i++) {
            $words[$heardWords[$i] . $heardWords[$i + 1]] = true;
        }

        $cue = explode(' ', $phrase);
        $checked = 0;
        for ($i = 0; $i < count($cue); $i++) {
            // Two words of the phrase heard as one ("help line", "helpline").
            if (isset($cue[$i + 1]) && strlen($cue[$i] . $cue[$i + 1]) > 2 && isset($words[$cue[$i] . $cue[$i + 1]])
                && !isset($words[$cue[$i]])) {
                $checked++;
                $i++;
                continue;
            }
            if (strlen($cue[$i]) <= 2 && !in_array($cue[$i], self::SIGNIFICANT_SHORT_WORDS, true)) {
                continue;
            }
            if (!isset($words[$cue[$i]])) {
                return false;
            }
            $checked++;
        }

        return $checked > 0;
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
