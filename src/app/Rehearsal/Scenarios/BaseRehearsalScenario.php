<?php

namespace App\Rehearsal\Scenarios;

use App\Constants\VolunteerGender;
use App\Constants\VolunteerType;
use App\Rehearsal\LiveCall;
use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Robot\RobotEvent;
use App\Rehearsal\Telephony\MessageInfo;
use App\Simulator\Scenarios\ScenarioSeeder;

/**
 * Helpers the rehearsal scenarios share.
 *
 * Prompts are matched against the English (or Spanish) wording in
 * App\Structures\Localizations, loosely, because they come back through
 * speech recognition.
 */
abstract class BaseRehearsalScenario implements RehearsalScenario
{
    protected const MENU = ['search for meetings', 'someone to talk to'];

    protected const VOLUNTEER_PROMPT = 'you have a call from the helpline';

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return null;
    }

    /**
     * Call the helpline with $query on its voice webhook and wait for the
     * main menu.
     *
     * @param array<string, mixed> $query override_* settings for this call
     */
    protected function callMenu(Rehearsal $rehearsal, Outcome $outcome, array $query = [], array $menu = self::MENU): LiveCall
    {
        $rehearsal->pointHelpline($query + $rehearsal->config->locationOverrides());
        $caller = $rehearsal->callHelpline();
        $outcome->evidence('caller call', $caller->sid);

        return $caller->waitHeard($menu);
    }

    /**
     * Call the helpline routed to the rehearsal's service body and press 1
     * for someone to talk to. Returns once the caller is waiting.
     *
     * @param array<string, mixed> $query
     */
    protected function callForSomeone(Rehearsal $rehearsal, Outcome $outcome, array $query = []): LiveCall
    {
        $caller = $this->callMenu($rehearsal, $outcome, $query + ['override_service_body_id' => $rehearsal->config->serviceBodyId]);
        $caller->press('1'); // digit_map_search_type: someone to talk to

        return $caller;
    }

    /**
     * Seed the service body's call handling and volunteers through the admin API.
     *
     * @param array<string, mixed> $callHandling
     * @param list<array<string, mixed>> $volunteers
     */
    protected function seed(Rehearsal $rehearsal, array $callHandling, array $volunteers): void
    {
        $rehearsal->admin->seedHelpline($rehearsal->config->serviceBodyId, $callHandling, $volunteers);
    }

    /** The robot volunteer number playing $role as a volunteer record. */
    protected function volunteer(
        Rehearsal $rehearsal,
        string $role,
        int $gender = VolunteerGender::UNSPECIFIED,
        bool $responder = false,
        string $type = VolunteerType::PHONE,
    ): array {
        $name = $role === 'volunteerFemale' ? 'Rehearsal Volunteer 2 (woman)' : 'Rehearsal Volunteer 1 (man)';
        $volunteer = ScenarioSeeder::volunteer($name, $rehearsal->config->$role, $gender, $responder, $type);
        $volunteer['volunteer_notes'] = 'Seeded by php artisan yap:rehearse';

        return $volunteer;
    }

    /** Both robot volunteers, man first. */
    protected function bothVolunteers(Rehearsal $rehearsal): array
    {
        return [
            $this->volunteer($rehearsal, 'volunteerMale', VolunteerGender::MALE),
            $this->volunteer($rehearsal, 'volunteerFemale', VolunteerGender::FEMALE),
        ];
    }

    /** Remember the helpline leg yap answered, for the reports row. */
    protected function track(Rehearsal $rehearsal, Outcome $outcome, LiveCall $call, string $label = 'helpline leg'): void
    {
        $sid = $rehearsal->trackHelplineLeg($call);
        if ($sid !== null) {
            $outcome->evidence($label, $sid);
        }
    }

    /**
     * Wait for texts from $from to $to sent after the scenario started.
     *
     * @return list<MessageInfo>
     */
    protected function waitForTexts(Rehearsal $rehearsal, string $from, string $to, \DateTimeImmutable $since, string $what, int $atLeast = 1, int $timeout = 60, ?callable $filter = null): array
    {
        return $rehearsal->waitFor($what, $timeout, function () use ($rehearsal, $from, $to, $since, $atLeast, $filter) {
            $texts = array_values(array_filter(
                $rehearsal->telephony->messages($from, $to, $since),
                fn (MessageInfo $m) => $filter === null || $filter($m),
            ));

            return count($texts) >= $atLeast ? array_reverse($texts) : null;
        });
    }

    /** Fail unless the robot call is to the number playing $role. */
    protected function expectCalledFromHelpline(Rehearsal $rehearsal, RobotEvent $call): void
    {
        if (!\App\Rehearsal\RehearsalConfig::sameNumber($call->from, $rehearsal->config->helpline)) {
            throw new RehearsalFailed("Expected yap to call the {$call->party} number from the helpline {$rehearsal->config->helpline}, but the call came from {$call->from}.");
        }
    }

    /** Seconds between two robot events. */
    protected static function secondsBetween(RobotEvent $a, RobotEvent $b): float
    {
        return abs($b->at - $a->at);
    }
}
