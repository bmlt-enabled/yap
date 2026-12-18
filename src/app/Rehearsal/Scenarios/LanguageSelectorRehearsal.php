<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Live twin of yap:simulate language-selector: with
 * language_selections=en-US,es-US the caller picks Spanish, and from then on
 * the caller's leg is transcribed as Spanish. The menu and the meeting
 * results must really be in Spanish (and not English).
 */
class LanguageSelectorRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'language-selector';
    }

    public function description(): string
    {
        return 'Call: language selector → press 2 for Spanish → Spanish menu and meeting results';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $caller = $this->callMenu($rehearsal, $outcome, ['override_language_selections' => 'en-US,es-US'], ['for english press one', 'english']);
        $outcome->check('lng-selector offered English');

        $spanish = $caller->mark();
        $caller->switchLanguageAndPress('es-US', '2');
        $caller->waitHeard(['buscar reuniones', 'reuniones'])
            ->expectNotHeard(['search for meetings'], $spanish);
        $outcome->check('after pressing 2 the menu was in Spanish ("buscar reuniones")');

        $caller->press('2')->waitHeard(['codigo postal', 'postal']); // reuniones
        $caller->press('2')->waitHeard(['postal', 'digitos']);      // código postal
        $caller->press($rehearsal->config->zip)->waitHeard(['empieza en', 'empieza'], 90);
        $outcome->check('meeting results were read in Spanish ("empieza en")');
        $outcome->heard('caller (es-US)', $caller, $spanish);

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller);
    }
}
