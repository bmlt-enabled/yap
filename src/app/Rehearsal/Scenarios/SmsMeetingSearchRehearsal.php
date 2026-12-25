<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\CycleAlgorithm;
use App\Constants\VolunteerRoutingType;
use App\Constants\VolunteerType;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Telephony\MessageInfo;
use App\Rehearsal\Transcript;

/**
 * Live twin of yap:simulate sms-meeting-search and sms-helpline. Without the
 * keyword, the caller's phone texts the helpline a zip code, then a place
 * name ("Geneva, NY"), and each must come back as meeting result SMS through
 * the A2P-registered number. With it ("talk 14456"), the texter is told the
 * request was received and the service body's SMS volunteer, and only that
 * one, is texted the texter's number.
 */
class SmsMeetingSearchRehearsal extends BaseRehearsalScenario
{
    public const KEYWORD = 'talk';

    /** Quiet time after the last result text before a search's results are complete. */
    public const SETTLE_SECONDS = 15;

    public function name(): string
    {
        return 'sms-meeting-search';
    }

    public function description(): string
    {
        return 'SMS: a zip code and a city name return meeting results; "talk <zip>" texts the SMS volunteer';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return $rehearsal->smsProblem;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $config = $rehearsal->config;
        $rehearsal->pointHelpline([], $config->locationOverrides());

        foreach (['zip code' => $config->zip, 'place name' => $config->smsCity] as $label => $body) {
            $since = Rehearsal::now();
            $sid = $rehearsal->telephony->sendSms($config->caller, $config->helpline, $body);
            $outcome->evidence("texted \"{$body}\"", $sid);
            // yap answers a search with one text per meeting; take them all
            // before the next search, so none of them counts toward it.
            $texts = $this->waitForTexts($rehearsal, $config->helpline, $config->caller, $since, "meeting results for \"{$body}\" texted back", timeout: 90, settle: self::SETTLE_SECONDS);
            MeetingSearchRehearsal::expectResultTexts($texts, $outcome, "SMS search by {$label}");
        }

        $this->keyword($rehearsal, $outcome);
    }

    /** "talk <zip>": SMS volunteer routing (volunteers_and_sms). */
    private function keyword(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $config = $rehearsal->config;
        $this->seed($rehearsal, [
            'volunteer_routing' => VolunteerRoutingType::VOLUNTEERS_AND_SMS,
            'sms_strategy' => CycleAlgorithm::BLASTING,
        ], [
            $this->volunteer($rehearsal, 'volunteerFemale', type: VolunteerType::SMS),
            $this->volunteer($rehearsal, 'volunteerMale', type: VolunteerType::PHONE),
        ]);

        // yap answers nothing when another service body covers the location.
        $hint = " yap texts the SMS volunteers of the service body that covers the location; check that REHEARSAL_SERVICE_BODY_ID ({$config->serviceBodyId}) is the one the root server says covers {$config->zip}.";
        $body = self::KEYWORD . ' ' . $config->zip;
        $since = Rehearsal::now();
        $outcome->evidence("texted \"{$body}\"", $rehearsal->telephony->sendSms($config->caller, $config->helpline, $body));

        try {
            $this->waitForTexts(
                $rehearsal,
                $config->helpline,
                $config->caller,
                $since,
                "\"your request has been received\" in reply to \"{$body}\"",
                timeout: 90,
                filter: fn (MessageInfo $m) => Transcript::contains($m->body, 'your request has been received'),
            );
        } catch (RehearsalFailed $e) {
            $got = array_map(fn (MessageInfo $m) => $m->body, $rehearsal->telephony->messages($config->helpline, $config->caller, $since));
            throw new RehearsalFailed($e->getMessage() . ' The texter got: ' . ($got === [] ? 'nothing' : implode(' / ', $got)) . '.' . $hint);
        }
        $outcome->check("\"{$body}\" → texter told the request was received");

        try {
            $notified = $this->waitForTexts($rehearsal, $config->helpline, $config->volunteerFemale, $since, 'the SMS volunteer notification');
        } catch (RehearsalFailed $e) {
            throw new RehearsalFailed($e->getMessage() . $hint);
        }
        $notice = $notified[0]->body;
        if (stripos($notice, 'requesting sms help from') === false || !str_contains(preg_replace('/\D/', '', $notice), preg_replace('/\D/', '', $config->caller))) {
            throw new RehearsalFailed("Expected the SMS volunteer to be texted \"someone is requesting SMS help from {$config->caller}\", they got: {$notice}");
        }
        $outcome->check('the SMS volunteer was texted the texter\'s number, from the helpline');

        $stray = $rehearsal->telephony->messages($config->helpline, $config->volunteerMale, $since);
        if ($stray !== []) {
            throw new RehearsalFailed("The phone-only volunteer was texted an SMS helpline request: {$stray[0]->body}");
        }
        $outcome->check('the phone-only volunteer was not texted');
    }
}
