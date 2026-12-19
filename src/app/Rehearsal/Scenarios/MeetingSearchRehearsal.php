<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Telephony\MessageInfo;
use App\Rehearsal\Transcript;

/**
 * Live twin of yap:simulate meeting-search: the caller presses 2 (meetings),
 * 2 (zip code), keys in the zip, and must hear meeting results read back. The
 * results must reach the caller's phone by SMS, at most result_count_max (5)
 * of them, each with a start time.
 */
class MeetingSearchRehearsal extends BaseRehearsalScenario
{
    public const MAX_RESULTS = 5;

    public function name(): string
    {
        return 'meeting-search';
    }

    public function description(): string
    {
        return 'Call: meeting search by zip code → results read back and texted';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $zip = $rehearsal->config->zip;
        $since = Rehearsal::now();

        $caller = $this->callMenu($rehearsal, $outcome);
        $caller->press('2')->waitHeard('zip code');            // digit_map_search_type: meetings
        $caller->press('2')->waitHeard(['five digit', 'zip code']); // by zip code
        $results = $caller->mark();
        $caller->press($zip)->waitHeard('searching meeting information');
        // A result, or yap saying it found none, that none are left today
        // (CallFlowController's "there are no other meetings for today"), or
        // that the lookup failed, which sends the caller to the fallback:
        // wait for any of them, so an empty search says why instead of
        // timing out on "starts at".
        $caller->waitHeard(['starts at', 'no results found', 'no other meetings for today', 'there seems to be a problem'], 60);
        $heard = $caller->heard($results);
        if (Transcript::contains($heard, 'no other meetings for today')) {
            throw new RehearsalFailed("The search for {$zip} found meetings, but none left today. Run the rehearsal earlier in the day, or pick a REHEARSAL_ZIP with meetings later today. Heard: " . Transcript::tail($heard));
        }
        if (!Transcript::contains($heard, 'starts at')) {
            throw new RehearsalFailed("The search for {$zip} found no meetings. Pick a REHEARSAL_ZIP the BMLT root server has meetings near. Heard: " . Transcript::tail($heard));
        }
        $read = substr_count(Transcript::normalize($heard), 'starts at');
        $outcome->check("caller keyed in {$zip} and heard meeting results ({$read} \"starts at\")");
        $outcome->heard('caller', $caller, $results);

        $texts = $this->waitForTexts($rehearsal, $rehearsal->config->helpline, $rehearsal->config->caller, $since, "meeting results texted to {$rehearsal->config->caller}", settle: SmsMeetingSearchRehearsal::SETTLE_SECONDS);
        self::expectResultTexts($texts, $outcome, 'call');

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller);
    }

    /**
     * Meeting result SMS: at most MAX_RESULTS, at least one with a start time.
     *
     * @param list<MessageInfo> $texts
     */
    public static function expectResultTexts(array $texts, Outcome $outcome, string $via): void
    {
        if (count($texts) > self::MAX_RESULTS) {
            throw new RehearsalFailed(sprintf('Expected at most %d meeting result SMS, got %d.', self::MAX_RESULTS, count($texts)));
        }
        $timed = array_filter($texts, fn (MessageInfo $m) => preg_match('/\b\d{1,2}:\d{2}\s*(AM|PM)\b/i', $m->body));
        if ($timed === []) {
            throw new RehearsalFailed("Expected the meeting result SMS to give a start time (e.g. 7:00 PM):\n  " . implode("\n  ", array_map(fn (MessageInfo $m) => $m->body, $texts)));
        }
        $outcome->check(sprintf('%d meeting result SMS from the %s, with start times', count($texts), $via));
        $outcome->evidence("first SMS ({$via})", str_replace("\n", ' / ', mb_substr($texts[0]->body, 0, 200)) . " [{$texts[0]->sid}]");
    }
}
