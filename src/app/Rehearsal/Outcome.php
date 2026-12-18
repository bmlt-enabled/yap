<?php

namespace App\Rehearsal;

/**
 * What a scenario verified, and the evidence: call SIDs, message SIDs and
 * transcript snippets the operator can look up in the Twilio console.
 */
class Outcome
{
    /** @var list<string> */
    public array $checks = [];

    /** @var list<string> */
    public array $notes = [];

    /** @var array<string, string> */
    public array $evidence = [];

    public function check(string $line): self
    {
        $this->checks[] = $line;

        return $this;
    }

    public function note(string $line): self
    {
        $this->notes[] = $line;

        return $this;
    }

    public function evidence(string $label, string $value): self
    {
        $this->evidence[$label] = $value;

        return $this;
    }

    public function heard(string $label, LiveCall $call, int $after = 0): self
    {
        return $this->evidence("{$label} heard", Transcript::tail($call->heard($after), 240));
    }
}
