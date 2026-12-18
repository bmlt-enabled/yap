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
    private const ICONS = [
        ScenarioResult::PASS => '✅ pass',
        ScenarioResult::FLAKY => '⚠️ pass (flaky)',
        ScenarioResult::FAIL => '❌ fail',
        ScenarioResult::SKIP => '⏭️ skipped',
        'not run' => '— not run',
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

    /** Overall status of a checklist row from its scenarios' results. */
    public static function rowStatus(array $results): string
    {
        $statuses = array_map(fn (ScenarioResult $r) => $r->status, $results);
        if ($statuses === []) {
            return 'not run';
        }
        if (in_array(ScenarioResult::FAIL, $statuses, true)) {
            return ScenarioResult::FAIL;
        }
        if (array_unique($statuses) === [ScenarioResult::SKIP]) {
            return ScenarioResult::SKIP;
        }
        if (in_array(ScenarioResult::SKIP, $statuses, true)) {
            return ScenarioResult::FAIL; // part of the row was never checked
        }

        return in_array(ScenarioResult::FLAKY, $statuses, true) ? ScenarioResult::FLAKY : ScenarioResult::PASS;
    }

    public function passed(): bool
    {
        foreach ($this->results as $result) {
            if ($result->status === ScenarioResult::FAIL) {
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
        $out[] = '';
        $out[] = '| # | Checklist row (#1685 §2; 0 is the install) | Result | Scenarios |';
        $out[] = '|---|---|---|---|';
        $i = -1;
        foreach (RehearsalRegistry::ROWS as [$text, $scenarios]) {
            $i++;
            $rowResults = array_values(array_filter(array_map(fn (string $s) => $byScenario[$s] ?? null, $scenarios)));
            $names = implode(', ', array_map(
                fn (string $s) => isset($byScenario[$s]) ? sprintf('`%s` %s', $s, self::ICONS[$byScenario[$s]->status]) : "`{$s}` —",
                $scenarios,
            ));
            $out[] = sprintf('| %d | %s | %s | %s |', $i, self::cell($text), self::ICONS[self::rowStatus($rowResults)], $names);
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
                $out[] = 'Failed on the first try, passed on the retry. First failure:';
                $out[] = '```';
                $out[] = trim($result->firstError);
                $out[] = '```';
            }
            foreach ($result->outcome->checks as $check) {
                $out[] = "- ✓ {$check}";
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
        $suite->setAttribute('failures', (string) count(array_filter($this->results, fn ($r) => $r->status === ScenarioResult::FAIL)));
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
            }
            $out = array_merge(
                array_map(fn ($c) => "✓ {$c}", $result->outcome->checks),
                array_map(fn ($n) => "note: {$n}", $result->outcome->notes),
                array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($result->outcome->evidence), $result->outcome->evidence),
                $result->firstError !== null ? ["flaky; first failure: {$result->firstError}"] : [],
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
