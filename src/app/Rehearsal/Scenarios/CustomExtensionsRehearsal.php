<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\SearchType;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;

/**
 * Live twin of yap:simulate custom-extensions: menu digit 7 maps to custom
 * extensions, the greeting plays (a tone from the robot), the caller keys
 * extension 5, and yap must ring the number configured for it (volunteer 2's
 * phone) from the helpline number.
 */
class CustomExtensionsRehearsal extends BaseRehearsalScenario
{
    private const MENU_DIGIT = '7';

    private const EXTENSION = '5';

    public function name(): string
    {
        return 'custom-extensions';
    }

    public function description(): string
    {
        return 'Call: custom extension menu → extension 5 rings its number from the helpline';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $rehearsal->pointRobot('volunteerFemale', 'listen');

        $mark = $rehearsal->mark();
        $caller = $this->callMenu($rehearsal, $outcome, [
            'override_digit_map_search_type' => [
                '1' => SearchType::VOLUNTEERS,
                '2' => SearchType::MEETINGS,
                self::MENU_DIGIT => SearchType::CUSTOM_EXTENSIONS,
            ],
            'override_custom_extensions' => [self::EXTENSION => $rehearsal->config->volunteerFemale],
            'override_en_US_custom_extensions_greeting' => $rehearsal->robot->toneUrl(),
        ]);
        $caller->press(self::MENU_DIGIT);

        // custom-ext plays the greeting (a one-second tone, nothing to
        // transcribe) inside its 15-second Gather. Twilio fetching it from the
        // robot is the sign that prompt is listening, however slow the tunnel
        // was to get there: only then key the extension.
        $rehearsal->waitFor('Twilio to fetch the custom extensions greeting', 30, function () use ($rehearsal, $mark) {
            $rehearsal->refresh();

            return $rehearsal->events('tone', $mark)[0] ?? null;
        });
        $outcome->check('the custom extensions greeting played (Twilio fetched it from the robot)');
        $caller->press(self::EXTENSION . '#');

        $ring = $rehearsal->waitForRobotCall('volunteerFemale', $mark);
        $this->expectCalledFromHelpline($rehearsal, $ring);
        $outcome->check(sprintf('menu %s, extension %s → yap rang %s from the helpline', self::MENU_DIGIT, self::EXTENSION, $ring->to));
        $outcome->evidence('extension leg', $ring->callSid);

        $caller->hangUp();
        $this->track($rehearsal, $outcome, $caller);
    }
}
