<?php

namespace App\Rehearsal;

/**
 * Is a blob of bytes actually audio? Enough to tell a recording from an HTML
 * or JSON error page served with an .mp3 name.
 */
class Audio
{
    /** 'mp3', 'wav', or null when $bytes doesn't look like audio. */
    public static function format(string $bytes): ?string
    {
        if (strlen($bytes) < 128) {
            return null;
        }
        if (str_starts_with($bytes, 'ID3')) {
            return 'mp3';
        }
        // An MPEG audio frame header: 11 sync bits set.
        if (ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xE0) === 0xE0) {
            return 'mp3';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE') {
            return 'wav';
        }

        return null;
    }
}
