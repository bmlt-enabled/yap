<?php

namespace App\Rehearsal;

use App\Rehearsal\Scenarios\RehearsalRegistry;
use DOMDocument;

/**
 * The rehearsal's results, one entry per row of the checklist in
 * bmlt-enabled/yap#1685 section 2, as Markdown (the GitHub job summary) and
 * JUnit XML.
 *
 * The rehearsal's own phone numbers and the account SID never appear in
 * either: Redactor replaces them with their role, because a public
 * repository's job summaries are public.
 */
class Report
{
    /** Part of a row passed, but part was skipped or not run: not a pass. */
    public const INCOMPLETE = ScenarioResult::INCOMPLETE;

    /** None of the row's scenarios was run (a run of other rows only). */
    public const NOT_RUN = 'not run';

    private const ICONS = [
        ScenarioResult::PASS => '✅ pass',
        ScenarioResult::FLAKY => '⚠️ pass (flaky)',
        ScenarioResult::FAIL => '❌ fail',
        ScenarioResult::SKIP => '⏭️ skipped',
        self::INCOMPLETE => '⚠️ incomplete',
        self::NOT_RUN => '— not run',
    ];

    /** @param list<ScenarioResult> $results */
    public function __construct(
        private array $results,
        private Redactor $redactor,
        private string $title = 'yap release rehearsal',
        private array $context = [],
        private array $notes = [],
    ) {
    }

    /**
     * A checklist row's status from its scenarios' results (scenario name =>
     * result, for the scenarios that ran). A row passes only when every one
     * of its scenarios ran and passed; one that was skipped or not run
     * leaves the row incomplete, never a pass.
     *
     * @param list<string> $scenarios the row's scenarios
     * @param array<string, ScenarioResult> $byScenario
     */
    public static function rowStatus(array $scenarios, array $byScenario): string
    {
        $statuses = array_map(fn (string $s) => isset($byScenario[$s]) ? $byScenario[$s]->status : self::NOT_RUN, $scenarios);
        if (array_unique($statuses) === [self::NOT_RUN]) {
            return self::NOT_RUN;
        }
        if (in_array(ScenarioResult::FAIL, $statuses, true)) {
            return ScenarioResult::FAIL;
        }
        if (array_unique($statuses) === [ScenarioResult::SKIP]) {
            return ScenarioResult::SKIP;
        }
        if (array_intersect([ScenarioResult::SKIP, ScenarioResult::INCOMPLETE, self::NOT_RUN], $statuses) !== []) {
            return self::INCOMPLETE;
        }

        return in_array(ScenarioResult::FLAKY, $statuses, true) ? ScenarioResult::FLAKY : ScenarioResult::PASS;
    }

    /**
     * True when the table shows nothing but passes: no scenario (or setup,
     * or the restore) failed, and every row that ran passed in full. A
     * skipped row, or a row only partly run, is not a pass.
     */
    public function passed(): bool
    {
        $byScenario = [];
        foreach ($this->results as $result) {
            if ($result->status === ScenarioResult::FAIL) {
                return false;
            }
            $byScenario[$result->scenario] = $result;
        }
        if ($byScenario === []) {
            return false;
        }
        foreach (RehearsalRegistry::ROWS as [, $scenarios]) {
            if (!in_array(self::rowStatus($scenarios, $byScenario), [ScenarioResult::PASS, ScenarioResult::FLAKY, self::NOT_RUN], true)) {
                return false;
            }
        }

        return true;
    }

    public function markdown(): string
    {
        $byScenario = [];
        foreach ($this->results as $result) {
            $byScenario[$result->scenario] = $result;
        }

        $out = ["# {$this->title}", ''];
        foreach ($this->context as $label => $value) {
            $out[] = "- **{$label}:** {$value}";
        }
        $out[] = '- **Verdict:** ' . ($this->passed()
            ? '✅ pass: every row that ran passed in full'
            : '❌ not a pass: a row failed, was skipped or was only partly run, or setup or the restore failed');
        $out[] = '';
        $out[] = '| # | Checklist row (#1685 §2; 0 is the install) | Result | Scenarios |';
        $out[] = '|---|---|---|---|';
        $i = -1;
        foreach (RehearsalRegistry::ROWS as [$text, $scenarios]) {
            $i++;
            $names = implode(', ', array_map(
                fn (string $s) => isset($byScenario[$s]) ? sprintf('`%s` %s', $s, self::ICONS[$byScenario[$s]->status]) : "`{$s}` —",
                $scenarios,
            ));
            $out[] = sprintf('| %d | %s | %s | %s |', $i, self::cell($text), self::ICONS[self::rowStatus($scenarios, $byScenario)], $names);
        }

        foreach ($this->notes as $note) {
            $out[] = '';
            $out[] = "> {$note}";
        }

        $out[] = '';
        $out[] = '## Details';
        foreach ($this->results as $result) {
            $out[] = '';
            $out[] = sprintf('### `%s` — %s (%.0fs)', $result->scenario, self::ICONS[$result->status], $result->seconds);
            $out[] = '';
            $out[] = $result->description;
            if ($result->error !== null) {
                $out[] = '';
                $out[] = '```';
                $out[] = trim($result->error);
                $out[] = '```';
            }
            if ($result->firstError !== null) {
                $out[] = '';
                $out[] = $result->status === ScenarioResult::FAIL
                    ? 'Failed on both tries. First failure:'
                    : 'Failed on the first try, passed on the retry. First failure:';
                $out[] = '```';
                $out[] = trim($result->firstError);
                $out[] = '```';
            }
            foreach ($result->outcome->checks as $check) {
                $out[] = "- ✓ {$check}";
            }
            foreach ($result->outcome->unchecked as $what) {
                $out[] = "- ⚠️ not checked: {$what}";
            }
            foreach ($result->outcome->notes as $note) {
                $out[] = "- ℹ️ {$note}";
            }
            if ($result->outcome->evidence !== []) {
                $out[] = '';
                $out[] = '<details><summary>Evidence</summary>';
                $out[] = '';
                foreach ($result->outcome->evidence as $label => $value) {
                    $out[] = sprintf('- %s: `%s`', $label, str_replace('`', "'", $value));
                }
                $out[] = '';
                $out[] = '</details>';
            }
        }

        return $this->redactor->redact(implode("\n", $out) . "\n");
    }

    public function junit(): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $suite = $doc->createElement('testsuite');
        $suite->setAttribute('name', $this->title);
        $suite->setAttribute('tests', (string) count($this->results));
        $suite->setAttribute('failures', (string) count(array_filter($this->results, fn ($r) => in_array($r->status, [ScenarioResult::FAIL, ScenarioResult::INCOMPLETE], true))));
        $suite->setAttribute('skipped', (string) count(array_filter($this->results, fn ($r) => $r->status === ScenarioResult::SKIP)));
        $suite->setAttribute('time', sprintf('%.1f', array_sum(array_map(fn ($r) => $r->seconds, $this->results))));
        $doc->appendChild($suite);

        foreach ($this->results as $result) {
            $case = $doc->createElement('testcase');
            $case->setAttribute('classname', 'rehearsal.' . (RehearsalRegistry::rowOf($result->scenario) ?? 'extra'));
            $case->setAttribute('name', $result->scenario);
            $case->setAttribute('time', sprintf('%.1f', $result->seconds));
            if ($result->status === ScenarioResult::FAIL) {
                $failure = $doc->createElement('failure');
                $failure->setAttribute('message', $this->redactor->redact(strtok((string) $result->error, "\n") ?: 'failed'));
                $failure->appendChild($doc->createTextNode($this->redactor->redact((string) $result->error)));
                $case->appendChild($failure);
            } elseif ($result->status === ScenarioResult::SKIP) {
                $skipped = $doc->createElement('skipped');
                $skipped->setAttribute('message', $this->redactor->redact((string) $result->error));
                $case->appendChild($skipped);
            } elseif ($result->status === ScenarioResult::INCOMPLETE) {
                // Not a pass: a release gate must not count it as one.
                $failure = $doc->createElement('failure');
                $failure->setAttribute('message', $this->redactor->redact('not checked: ' . implode('; ', $result->outcome->unchecked)));
                $failure->setAttribute('type', 'incomplete');
                $case->appendChild($failure);
            }
            $out = array_merge(
                array_map(fn ($c) => "✓ {$c}", $result->outcome->checks),
                array_map(fn ($n) => "note: {$n}", $result->outcome->notes),
                array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($result->outcome->evidence), $result->outcome->evidence),
                $result->firstError !== null
                    ? [($result->status === ScenarioResult::FAIL ? 'failed on both tries; first failure: ' : 'flaky; first failure: ') . $result->firstError]
                    : [],
            );
            if ($out !== []) {
                $case->appendChild($doc->createElement('system-out'))
                    ->appendChild($doc->createTextNode($this->redactor->redact(implode("\n", $out))));
            }
            $suite->appendChild($case);
        }

        return $doc->saveXML();
    }

    private static function cell(string $text): string
    {
        return str_replace('|', '\|', $text);
    }
}
