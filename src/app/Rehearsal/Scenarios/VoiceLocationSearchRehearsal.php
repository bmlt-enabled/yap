<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\LiveCall;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Live twin of yap:simulate voice-location-search. The caller speaks (a <Say>
 * into yap's speech <Gather>), so this is the one row that exercises Twilio's
 * speech recognition on yap's side:
 *
 * 1. say the city; the province comes from toll_province_bias;
 * 2. with province_lookup, say the province, then the city;
 * 3. with a province_lookup_list, press the province's number, then say the city.
 */
class VoiceLocationSearchRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'voice-location-search';
    }

    public function description(): string
    {
        return 'Call: meeting search by spoken city, spoken province, and province list';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $config = $rehearsal->config;

        $caller = $this->byVoice($rehearsal, $outcome, ['override_toll_province_bias' => $config->provinceAbbreviation]);
        $caller->waitHeard('please say the name')->say($config->city);
        $this->expectResults($rehearsal, $outcome, $caller, 'spoken city (toll_province_bias)');

        $caller = $this->byVoice($rehearsal, $outcome, ['override_province_lookup' => 'true']);
        $caller->waitHeard('state or province')->say($config->province);
        $caller->waitHeard('please say the name')->say($config->city);
        $this->expectResults($rehearsal, $outcome, $caller, 'spoken province, then city');

        $caller = $this->byVoice($rehearsal, $outcome, [
            'override_province_lookup' => 'true',
            'override_province_lookup_list' => ['Ontario', $config->province],
        ]);
        $caller->waitHeard("for {$config->province} press two")->press('2');
        $caller->waitHeard('please say the name')->say($config->city);
        $this->expectResults($rehearsal, $outcome, $caller, 'province list (press 2), then spoken city');
    }

    /** Call, press 2 for meetings and 1 for "city or county", up to the first speech prompt. */
    private function byVoice(Rehearsal $rehearsal, Outcome $outcome, array $query): LiveCall
    {
        $caller = $this->callMenu($rehearsal, $outcome, $query);
        $caller->press('2')->waitHeard('city or county'); // meetings
        $caller->press('1');                               // by city or county, by voice

        return $caller;
    }

    private function expectResults(Rehearsal $rehearsal, Outcome $outcome, LiveCall $caller, string $how): void
    {
        $after = $caller->mark();
        $caller->waitHeard('searching meeting information', 60);
        $caller->waitHeard('starts at', 60);
        $outcome->check("{$how} → meeting results read back");
        $outcome->heard($how, $caller, $after);
        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller, "helpline leg ({$how})");
    }
}
