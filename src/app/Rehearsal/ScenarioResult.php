<?php

namespace App\Rehearsal;

class ScenarioResult
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    /** Failed once, passed on the retry. */
    public const FLAKY = 'flaky';

    public const SKIP = 'skip';

    /** Ran without failing, but part of what it covers was not checked (Outcome::unchecked()). */
    public const INCOMPLETE = 'incomplete';

    public function __construct(
        public string $scenario,
        public string $description,
        public string $status,
        public Outcome $outcome,
        public ?string $error = null,
        public ?string $firstError = null,
        public float $seconds = 0.0,
    ) {
    }
}
