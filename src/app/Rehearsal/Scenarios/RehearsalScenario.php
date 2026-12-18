<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;

/**
 * A row of the release rehearsal, played on real Twilio. Most are the live
 * twin of a yap:simulate scenario of the same name.
 */
interface RehearsalScenario
{
    public function name(): string;

    public function description(): string;

    /** Why it cannot run with this configuration, or null. */
    public function skipReason(Rehearsal $rehearsal): ?string;

    /** @throws RehearsalFailed */
    public function run(Rehearsal $rehearsal, Outcome $outcome): void;
}
