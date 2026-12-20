<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\VolunteerGender;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Telephony\MessageInfo;

/**
 * Live twin of yap:simulate dialback: yap dials volunteer 1, who misses the
 * call but is texted a dialback PIN (sms_dialback_options=1). Volunteer 1's
 * phone then calls the helpline, presses 9 and enters the PIN, and yap must
 * ring the original caller's phone from the helpline number. A wrong PIN must
 * ring nobody.
 */
class DialbackRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'dialback';
    }

    public function description(): string
    {
        return 'Call: volunteer dials back a missed caller with the PIN from their SMS';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $config = $rehearsal->config;
        $query = ['override_sms_dialback_options' => 1, 'override_service_body_id' => $config->serviceBodyId];
        $this->seed($rehearsal, ['volunteer_sms_notification' => 'send_sms'], [$this->volunteer($rehearsal, 'volunteerMale', VolunteerGender::MALE)]);
        $rehearsal->pointRobot('volunteerMale', 'reject');
        $rehearsal->pointRobot('caller', 'listen');

        $since = Rehearsal::now();
        $caller = $this->callForSomeone($rehearsal, $outcome, $query);
        $text = $this->waitForTexts(
            $rehearsal,
            $config->helpline,
            $config->volunteerMale,
            $since,
            'the volunteer notification with a dialback PIN',
            timeout: 90,
            filter: fn (MessageInfo $m) => (bool) preg_match('/PIN:\s*\d+/', $m->body)
        )[0];
        preg_match('/PIN:\s*(\d+)/', $text->body, $m);
        $pin = $m[1];
        $outcome->check("volunteer 1 texted dialback PIN {$pin} when yap dialed them");
        $outcome->evidence('PIN SMS', $text->sid);
        $caller->hangUp();
        $caller->waitOver();
        $this->track($rehearsal, $outcome, $caller);

        // Volunteer 1 calls back with the PIN.
        $mark = $rehearsal->mark();
        $dialback = $rehearsal->placeCall('dialback', $config->volunteerMale, $config->helpline);
        $outcome->evidence('dialback call', $dialback->sid);
        $dialback->waitHeard(self::MENU)->press('9')->waitHeard('dialback pin');
        $dialback->press($pin . '#')->waitHeard('please wait while we connect');
        $ring = $rehearsal->waitForRobotCall('caller', $mark);
        if (!RehearsalConfig::sameNumber($ring->from, $config->helpline)) {
            throw new RehearsalFailed("Expected the dialback to ring the caller from the helpline {$config->helpline}, it came from {$ring->from}.");
        }
        $outcome->check("9 + PIN {$pin} → yap rang the original caller {$config->caller} from the helpline");
        $outcome->evidence('caller rung back', $ring->callSid);
        $dialback->hangUp();
        $this->track($rehearsal, $outcome, $dialback, 'helpline leg (dialback)');
        $rehearsal->cleanUp();

        // A wrong PIN.
        $mark = $rehearsal->mark();
        $wrong = $rehearsal->placeCall('dialback', $config->volunteerMale, $config->helpline);
        $wrong->waitHeard(self::MENU)->press('9')->waitHeard('dialback pin');
        $wrong->press(str_pad((string) (((int) $pin + 1) % 10 ** strlen($pin)), strlen($pin), '0', STR_PAD_LEFT) . '#')
            // yap says "invalid pin entry"; speech recognition has heard
            // "pin" as "pain" (the first live rehearsal of 5.0.0-beta8).
            ->waitHeard(['invalid pin', 'invalid entry']);
        $rehearsal->linger(10);
        if ($rehearsal->robotCalls('caller', $mark) !== []) {
            throw new RehearsalFailed('A wrong dialback PIN rang the caller.');
        }
        $outcome->check('a wrong PIN → "invalid pin entry", nobody rung');
        $wrong->hangUp();
        // yap records the dialback event only for a valid PIN.
        $this->track($rehearsal, $outcome, $wrong, 'helpline leg (wrong PIN)', inReports: false);
    }
}
