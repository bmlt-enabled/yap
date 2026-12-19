<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Admin UI in a real browser: the Playwright spec in e2e/rehearsal/ against
 * the staging install, after the call scenarios (its Reports test needs a
 * call to show). Run here rather than after yap:rehearse, so its result is a
 * row of the report and part of the verdict, like every other check.
 *
 * Playwright's own output (an error-context.md page snapshot per failed
 * test, with whatever was typed into the sign-in form) goes to a temporary
 * folder that is always deleted. Only its JUnit file is kept, redacted, as
 * admin-ui-junit.xml next to the report. The harness's one retry replaces
 * Playwright's own.
 */
class AdminUiRehearsal extends BaseRehearsalScenario
{
    public const NAME = 'admin-ui';

    public const JUNIT = 'admin-ui-junit.xml';

    private const TIMEOUT_SECONDS = 900;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Admin: sign-in, reports and System Health render in a browser (Playwright, e2e/rehearsal/)';
    }

    public function skipReason(Rehearsal $rehearsal): ?string
    {
        // rehearsal.playwright_package: where to look for it, for the tests.
        return is_dir((string) (config('rehearsal.playwright_package') ?? base_path('node_modules/@playwright/test')))
            ? null
            : 'Playwright is not installed in src/ (npm ci, then npx playwright install chromium); pass --no-admin-ui to leave this row out on purpose';
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $config = $rehearsal->config;
        // Under rehearse.sh's work folder when it runs us, which its teardown
        // deletes even when a signal stops this command before the finally.
        $parent = rtrim((string) (getenv('REHEARSAL_WORK_DIR') ?: sys_get_temp_dir()), '/');
        $work = $parent . '/yap-rehearsal-admin-ui-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($work, 0700);
        $junit = "{$work}/junit.xml";
        try {
            $result = Process::path(base_path())
                ->timeout(self::TIMEOUT_SECONDS)
                ->env([
                    'BASE_URL' => $config->adminUrl,
                    'PLAYWRIGHT_JUNIT_OUTPUT_FILE' => $junit,
                    'REHEARSAL_ADMIN_USERNAME' => $config->adminUsername,
                    'REHEARSAL_ADMIN_PASSWORD' => $config->adminPassword,
                    'REHEARSAL_BMLT_USERNAME' => $config->bmltUsername,
                    'REHEARSAL_BMLT_PASSWORD' => $config->bmltPassword,
                ])
                ->run(['npx', 'playwright', 'test', '-c', 'playwright.rehearsal.config.js', '--retries=0', "--output={$work}/output"]);

            $xml = is_file($junit) ? (string) file_get_contents($junit) : '';
            if ($xml !== '') {
                $rehearsal->attachments[self::JUNIT] = $xml;
            }
            $tests = self::testsIn($xml);
            if ($tests === []) {
                throw new RehearsalFailed(sprintf(
                    "The Playwright admin spec ran no tests (exit %d).\n%s",
                    $result->exitCode(),
                    mb_substr(trim($result->errorOutput() ?: $result->output()), -1500),
                ));
            }
            $failed = array_filter($tests, fn (array $t) => $t['failure'] !== null);
            foreach ($tests as $test) {
                if ($test['failure'] === null && !$test['skipped']) {
                    $outcome->check("browser: {$test['name']}");
                } elseif ($test['skipped']) {
                    $outcome->unchecked("browser: {$test['name']}");
                }
            }
            if ($failed !== []) {
                throw new RehearsalFailed("The admin UI failed in a browser:\n" . implode("\n", array_map(
                    fn (array $t) => "  {$t['name']}: {$t['failure']}",
                    $failed,
                )));
            }
            if (!$result->successful()) {
                throw new RehearsalFailed("Playwright exited {$result->exitCode()} although every test passed.");
            }
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * Each test case in a JUnit file: its name, its first failure line or
     * null, and whether it was skipped.
     *
     * @return list<array{name: string, failure: ?string, skipped: bool}>
     */
    public static function testsIn(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            return [];
        }
        $tests = [];
        foreach ($doc->xpath('//testcase') ?: [] as $case) {
            $node = isset($case->failure) ? $case->failure : (isset($case->error) ? $case->error : null);
            $message = null;
            if ($node !== null) {
                $message = trim((string) $node['message']);
                if ($message === '') {
                    $message = trim((string) strtok(trim((string) $node), "\n"));
                }
                $message = $message === '' ? 'failed' : mb_substr($message, 0, 300);
            }
            $tests[] = ['name' => (string) $case['name'], 'failure' => $message, 'skipped' => isset($case->skipped)];
        }

        return $tests;
    }
}
