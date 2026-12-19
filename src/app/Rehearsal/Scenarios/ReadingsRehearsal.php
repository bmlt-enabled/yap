<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Live twin of yap:simulate readings: with jft_option and spad_option, menu
 * option 3 reads the Just for Today and option 4 the Spiritual Principle a
 * Day, fetched live from na.org, through to the copyright line, and then the
 * call ends. yap has no SMS path for the readings (any text without the
 * helpline keyword is a meeting search), which the report notes.
 */
class ReadingsRehearsal extends BaseRehearsalScenario
{
    /** Seconds a readings call may last: the menu plus the longest reading, with room. */
    public const CALL_TIME_LIMIT = 420;

    private const READINGS = [
        '3' => ['Just for Today', 'just for today'],
        '4' => ['Spiritual Principle a Day', 'spiritual principle a day'],
    ];

    public function name(): string
    {
        return 'readings';
    }

    public function description(): string
    {
        return 'Call: JFT and SPAD readings (menu 3 and 4) read through to the copyright line';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        // A whole reading can outlast REHEARSAL_CALL_TIME_LIMIT (240 s by
        // default), which would cut it off before the copyright line.
        $timeLimit = max($rehearsal->config->callTimeLimit, self::CALL_TIME_LIMIT);
        foreach (self::READINGS as $digit => [$reading, $cue]) {
            $caller = $this->callMenu($rehearsal, $outcome, ['override_jft_option' => 'true', 'override_spad_option' => 'true'], timeLimit: $timeLimit);
            $caller->waitHeard("listen to the {$cue}");
            $after = $caller->mark();
            $caller->press((string) $digit)->waitHeard('all rights reserved', $timeLimit);
            $ended = $caller->waitOver(60, "yap to end the call after the {$reading}");
            $words = str_word_count($caller->heard($after));
            $outcome->check("main menu {$digit} → {$reading} read through to \"All Rights Reserved\" ({$words} words), then the call ended ({$ended->status})");
            $outcome->heard($reading, $caller, $after);
            $this->track($rehearsal, $outcome, $caller, "helpline leg ({$reading})");
        }

        $outcome->note('By SMS: not applicable. yap has no SMS path for the JFT or SPAD; a text without the helpline keyword is a meeting search (see the simulator docs).');
    }
}
