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
    protected function callMenu(Rehearsal $rehearsal, Outcome $outcome, array $query = [], array $menu = self::MENU, ?int $timeLimit = null): LiveCall
    {
        $rehearsal->pointHelpline($query + $rehearsal->config->locationOverrides());
        $caller = $rehearsal->callHelpline(timeLimit: $timeLimit);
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
        bool $overlappingShift = false,
    ): array {
        $name = $role === 'volunteerFemale' ? 'Rehearsal Volunteer 2 (woman)' : 'Rehearsal Volunteer 1 (man)';
        $volunteer = ScenarioSeeder::volunteer($name, $rehearsal->config->$role, $gender, $responder, $type, $overlappingShift);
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

    /**
     * Remember the helpline leg yap answered, for the reports row. A leg
     * Twilio's log doesn't show is noted here and left unchecked there.
     *
     * $inReports false: a call yap records no call event for. The call detail
     * records list a call only through its events (ReportsRepository joins
     * records_events), so the reports never show it, by design, and the row
     * doesn't look for it.
     */
    protected function track(Rehearsal $rehearsal, Outcome $outcome, LiveCall $call, string $label = 'helpline leg', bool $inReports = true): ?string
    {
        $sid = $rehearsal->trackHelplineLeg($call, $inReports);
        if ($sid !== null) {
            $outcome->evidence($label, $sid);
            if (!$inReports) {
                $outcome->note("admin-reports does not look for the {$label}: yap records no call event for it, and the call detail records list only calls with events.");
            }

            return $sid;
        }
        if (!$inReports) {
            return null;
        }
        $rehearsal->untrackedCalls[] = "{$this->name()}: {$label} ({$call->sid})";
        $outcome->note("Twilio's call log did not show the {$label} of call {$call->sid}, so admin-reports cannot look for it.");

        return null;
    }

    /**
     * Wait until at least $atLeast texts from $from to $to, sent since
     * $since, have arrived and none is still on its way. A text Twilio could
     * not deliver fails at once, with Twilio's reason (an unregistered A2P
     * sender is error 30034).
     *
     * With $settle, it also waits until no new matching text has appeared
     * for $settle seconds: a search answered by several texts is then judged
     * on all of them, and none of them is left to be mistaken for the reply
     * to whatever is sent next.
     *
     * @return list<MessageInfo> the texts that arrived, oldest first
     */
    protected function waitForTexts(Rehearsal $rehearsal, string $from, string $to, \DateTimeImmutable $since, string $what, int $atLeast = 1, int $timeout = 60, ?callable $filter = null, int $settle = 0): array
    {
        $seen = -1;
        $quietSince = null;
        $last = [];
        $matching = function () use ($rehearsal, $from, $to, $since, $filter, &$last): array {
            return $last = array_values(array_filter(
                $rehearsal->telephony->messages($from, $to, $since),
                fn (MessageInfo $m) => $filter === null || $filter($m),
            ));
        };

        return $rehearsal->waitFor($what, $timeout + $settle, function () use ($matching, $atLeast, $from, $to, $rehearsal, $settle, &$seen, &$quietSince) {
            $texts = $matching();
            $failed = array_values(array_filter($texts, fn (MessageInfo $m) => $m->failed()));
            if ($failed !== []) {
                $roles = sprintf('the %s number to the %s number', $rehearsal->config->roleOf($from) ?? $from, $rehearsal->config->roleOf($to) ?? $to);
                throw new RehearsalFailed(sprintf(
                    "Twilio could not deliver %d text(s) from %s:\n  %s",
                    count($failed),
                    $roles,
                    implode("\n  ", array_map(fn (MessageInfo $m) => sprintf('%s (%s): %s', $m->sid, $m->failure(), mb_substr($m->body, 0, 80)), $failed)),
                ));
            }
            $arrived = array_values(array_filter($texts, fn (MessageInfo $m) => $m->arrived()));
            $pending = count($texts) - count($arrived);
            if (count($texts) !== $seen) {
                $seen = count($texts);
                $quietSince = \Illuminate\Support\Carbon::now();
            }
            $settled = $quietSince->diffInSeconds(\Illuminate\Support\Carbon::now(), true) >= $settle;

            return count($arrived) >= $atLeast && $pending === 0 && $settled ? array_reverse($arrived) : null;
        }, function () use (&$last) {
            $pending = array_filter($last, fn (MessageInfo $m) => !$m->arrived());
            if ($last === []) {
                return 'Twilio has no record of any such text.';
            }

            return sprintf(
                '%d arrived; %d sent but never confirmed as arrived: %s',
                count($last) - count($pending),
                count($pending),
                implode(', ', array_map(fn (MessageInfo $m) => $m->sid, $pending)),
            );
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
