<?php

namespace App\Console\Commands;

use App\Constants\GeocodingProvider;
use App\Rehearsal\Mailpit;
use App\Rehearsal\NumberGuard;
use App\Rehearsal\Outcome;
use App\Rehearsal\Redactor;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalConfig;
use App\Rehearsal\RehearsalFailed;
use App\Rehearsal\Report;
use App\Rehearsal\Robot\HttpRobot;
use App\Rehearsal\Robot\Robot;
use App\Rehearsal\ScenarioResult;
use App\Rehearsal\Scenarios\AdminUiRehearsal;
use App\Rehearsal\Scenarios\RehearsalRegistry;
use App\Rehearsal\Telephony\Telephony;
use App\Rehearsal\Telephony\TwilioTelephony;
use App\Rehearsal\YapAdmin;
use Illuminate\Console\Command;
use Throwable;
use Twilio\Rest\Client;

/**
 * The release rehearsal (#1685) on real Twilio: robot phones call and text a
 * staging install of a release zip, and every row of the rehearsal checklist
 * is checked against what real Twilio, the staging admin API, its mail sink
 * and live transcripts of each call report.
 *
 * Opt-in and never part of a helpline: it does nothing unless every
 * REHEARSAL_* setting is given, and only ever repoints the four numbers it is
 * given, restoring them at the end. See docs/docs/miscellaneous/rehearsal.md.
 */
class RehearseCommand extends Command
{
    protected $signature = 'yap:rehearse
        {scenarios?* : Scenarios or checklist rows to run (default: all of them)}
        {--list : List the scenarios and checklist rows and exit}
        {--report-dir= : Where to write rehearsal-report.md and rehearsal-junit.xml (default: REHEARSAL_REPORT_DIR, then a temp dir)}
        {--snapshot= : Where to keep the numbers\' original configuration (default: a file in the system temp dir)}
        {--release= : The release being rehearsed, for the report}
        {--no-retry : Do not retry a failed scenario}
        {--geocoding-rows : Run only the rows that geocode, to rehearse another geocoding provider (with any scenarios given)}
        {--no-admin-ui : Leave out the admin-ui row (the Playwright spec in a browser)}
        {--restore-numbers= : Restore the numbers from a snapshot file left by a crashed run, and exit}';

    protected $description = 'Rehearse a release on real Twilio against a staging install (opt-in; see the rehearsal docs)';

    /** Why a report written before the run ended is not a pass. */
    private const UNFINISHED = 'This report was written while the run was in progress, and the run stopped before it could write the final one (Ctrl-C, a cancelled job or a timeout). Rows after the last one shown never ran.';

    public function handle(): int
    {
        if ($this->option('list')) {
            return $this->list();
        }

        $config = RehearsalConfig::fromEnvironment();
        $redactor = new Redactor($config);
        $say = fn (string $line) => $this->line($redactor->redact($line));

        try {
            $names = RehearsalRegistry::resolve([
                ...(array) $this->argument('scenarios'),
                ...($this->option('geocoding-rows') ? RehearsalRegistry::geocodingScenarios() : []),
            ]);
            if ($this->option('no-admin-ui')) {
                $names = array_values(array_diff($names, [AdminUiRehearsal::NAME]));
            }
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage() . '. Use --list to see them.');

            return self::INVALID;
        }

        $telephony = app()->bound(Telephony::class)
            ? app(Telephony::class)
            : ($config->accountSid !== '' && $config->authToken !== '' ? new TwilioTelephony(new Client($config->accountSid, $config->authToken)) : null);

        if ($file = $this->option('restore-numbers')) {
            return $this->restore($telephony, (string) $file, $say, $redactor);
        }

        $problems = $config->problems();
        if ($problems !== [] || $telephony === null) {
            $this->error('yap:rehearse is not configured, so it changed nothing:');
            foreach ($problems as $problem) {
                $this->line("  - {$problem}");
            }

            return self::INVALID;
        }

        $robot = app()->bound(Robot::class) ? app(Robot::class) : new HttpRobot($config->robotUrl, $config->robotToken, $config->robotPollUrl ?: null);
        $guard = new NumberGuard($telephony);
        $rehearsal = new Rehearsal(
            $config,
            $telephony,
            $robot,
            $guard,
            new YapAdmin($config->adminUrl, $config->adminUsername, $config->adminPassword),
            $config->mailpitUrl !== '' ? new Mailpit($config->mailpitUrl) : null,
            fn (string $line) => $this->output->isVerbose() ? $say($line) : null,
        );

        $reportDir = (string) ($this->option('report-dir') ?: (getenv('REHEARSAL_REPORT_DIR') ?: sys_get_temp_dir() . '/yap-rehearsal-' . date('Ymd-His')));
        $snapshot = (string) ($this->option('snapshot') ?: sys_get_temp_dir() . '/yap-rehearsal-number-snapshot.json');
        // In the title too, so the heading and the JUnit suite name it: a
        // rehearsal on Google and one on BMLT Geo must not be confused.
        $title = 'yap release rehearsal, geocoding with ' . GeocodingProvider::label($config->geocodingProvider);
        $say("Rehearsing on real Twilio against {$config->baseUrl}, geocoding with {$config->geocodingSummary()}");
        foreach (RehearsalConfig::unmaskedSecrets() as $name) {
            $note = sprintf('%s is shorter than %d characters, so the report does not mask it.', $name, RehearsalConfig::SHORTEST_MASKED);
            $this->warn($note);
            $rehearsal->notes[] = $note;
        }

        $context = fn (bool $finished) => array_filter([
            'Release' => $this->option('release') ?: null,
            'Geocoding' => $config->geocodingSummary(),
            'Staging' => parse_url($config->baseUrl, PHP_URL_HOST),
            // rehearse.sh --subfolder: yap under /yap/ of the web root, not the root itself.
            'Installed under' => ($folder = trim((string) parse_url($config->baseUrl, PHP_URL_PATH), '/')) !== '' ? "/{$folder}/ (a subfolder of the web root)" : null,
            'Started' => $rehearsal->startedAt->format('Y-m-d H:i:s') . ' UTC',
            'Finished' => $finished ? Rehearsal::now()->format('Y-m-d H:i:s') . ' UTC' : null,
        ]);
        // A report as the run goes, replaced by the final one: a run stopped
        // by Ctrl-C or a job timeout still leaves one, which says the run
        // didn't finish and is not a pass.
        $interim = function (array $results) use ($rehearsal, $redactor, $reportDir, $context, $title): void {
            $results[] = new ScenarioResult('unfinished', 'The run did not finish', ScenarioResult::FAIL, new Outcome(), self::UNFINISHED);
            $this->writeReport(new Report($results, $redactor, $title, $context(false), $rehearsal->notes), $reportDir, $rehearsal->attachments, $redactor, final: false);
        };

        $results = [];
        try {
            $this->prepare($rehearsal, $snapshot, $say);
            $interim($results);
            foreach ($names as $name) {
                $results[] = $this->runScenario($rehearsal, $name, !$this->option('no-retry'), $say);
                $interim($results);
            }
        } catch (Throwable $e) {
            $this->error($redactor->redact('Rehearsal stopped: ' . $e->getMessage()));
            $rehearsal->notes[] = 'The run stopped early: ' . $e->getMessage();
            $results[] = new ScenarioResult('setup', 'Preflight and setup', ScenarioResult::FAIL, new Outcome(), $e->getMessage());
        } finally {
            $rehearsal->cleanUp();
            try {
                foreach ($guard->restore() as $restored) {
                    $say("Restored {$restored}");
                }
                // Only the snapshot this run wrote: one an earlier run left
                // (the run stopped before taking its own) is kept.
                if ($guard->snapshotFile() !== null) {
                    @unlink($guard->snapshotFile());
                }
            } catch (Throwable $e) {
                $this->error($redactor->redact($e->getMessage()));
                $this->error("The original configuration is in {$snapshot}: php artisan yap:rehearse --restore-numbers={$snapshot}");
                $results[] = new ScenarioResult('restore-numbers', 'Restore the numbers', ScenarioResult::FAIL, new Outcome(), $e->getMessage());
            }
        }

        $report = new Report($results, $redactor, $title, $context(true), $rehearsal->notes);
        $this->writeReport($report, $reportDir, $rehearsal->attachments, $redactor);

        return $report->passed() ? self::SUCCESS : self::FAILURE;
    }

    private function list(): int
    {
        $all = RehearsalRegistry::all();
        $this->line('Scenarios:');
        foreach ($all as $name => $scenario) {
            $this->line(sprintf('  %-30s %s', $name, $scenario->description()));
        }
        $this->line('');
        $this->line('Checklist rows (#1685 section 2), each runs its scenarios:');
        foreach (RehearsalRegistry::ROWS as $row => [$text, $scenarios]) {
            $this->line(sprintf('  %-30s %s [%s]', $row, $text, implode(', ', $scenarios)));
        }

        return self::SUCCESS;
    }

    private function restore(?Telephony $telephony, string $file, callable $say, Redactor $redactor): int
    {
        if ($telephony === null) {
            $this->error('Set REHEARSAL_TWILIO_ACCOUNT_SID and REHEARSAL_TWILIO_AUTH_TOKEN to restore the numbers, or run docker/rehearsal/rehearse.sh --restore, which reads them from the env file.');

            return self::INVALID;
        }
        try {
            foreach ((new NumberGuard($telephony))->restoreFromFile($file) as $restored) {
                $say("Restored {$restored}");
            }
            // Restored: the snapshot has done its job, and a leftover one
            // would stop the next run.
            unlink($file);
            $say("Removed {$file}");
        } catch (RehearsalFailed $e) {
            // Names the number; the redactor masks it even when only the
            // snapshot, not the environment, knows it.
            $this->error($redactor->redact($e->getMessage()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Reach every system, record the numbers, and point the robot numbers at the robot. */
    private function prepare(Rehearsal $rehearsal, string $snapshot, callable $say): void
    {
        $rehearsal->robot->reset();
        $say('✓ robot reachable at ' . parse_url($rehearsal->config->robotUrl, PHP_URL_PATH));
        $rehearsal->admin->login();
        $say("✓ logged in to the staging admin API as {$rehearsal->config->adminUsername}");

        // An upgraded copy of a real install holds real volunteers, contacts
        // and per-service-body Twilio credentials until sanitize.php clears
        // them; no number may point at it before then.
        $install = $rehearsal->robot->install();
        if (($install['mode'] ?? '') === 'upgrade' && empty($install['sanitized'])) {
            throw new RehearsalFailed('The staging install is an upgraded copy of a real install whose contacts and credentials were not cleared (docker/rehearsal/sanitize.php). Refusing to point any number at it.');
        }

        // Ask the install, not the setting: a release without BMLT Geo would
        // ignore it, use Google, and pass as a rehearsal of BMLT Geo.
        $provider = $rehearsal->admin->geocodingProvider();
        if (($provider ?? GeocodingProvider::DEFAULT) !== $rehearsal->config->geocodingProvider) {
            throw new RehearsalFailed(sprintf(
                'The staging install geocodes with %s, not %s (REHEARSAL_GEOCODING_PROVIDER).%s',
                GeocodingProvider::label($provider ?? GeocodingProvider::DEFAULT),
                GeocodingProvider::label($rehearsal->config->geocodingProvider),
                $provider === null ? ' This release has no geocoding_provider setting; 5.0.0-beta8 is the first that does.' : '',
            ));
        }
        $say('✓ the staging install geocodes with ' . GeocodingProvider::label($rehearsal->config->geocodingProvider));

        $rehearsal->numbers->snapshot($rehearsal->config->numbers(), $snapshot, $rehearsal->config->protectedNumbers);
        $say($rehearsal->config->secondCaller === ''
            ? '✓ recorded the configuration of the helpline, caller and both volunteer numbers'
            : '✓ recorded the configuration of the helpline, both callers and both volunteer numbers');

        $handledBy = $rehearsal->telephony->inboundSmsHandledBy($rehearsal->numbers->sid('helpline'));
        if ($handledBy !== null) {
            $rehearsal->smsProblem = "the helpline number's inbound SMS go to messaging service {$handledBy}, not to the number's own webhook. "
                . 'Set that service\'s incoming messages to "Defer to sender\'s webhook" to rehearse texting the helpline.';
            $rehearsal->notes[] = 'The SMS meeting search row is skipped (yap texting out, as in dialback and voicemail, is unaffected): ' . $rehearsal->smsProblem;
        }
        $this->checkSmsSenders($rehearsal, $say);

        // Robots first: from here on, while any number is changed, one of
        // them points at the robot, which a later run recognizes even if
        // this run's snapshot is lost (NumberGuard::ROBOT_PATH).
        $rehearsal->pointRobot('caller', 'listen');
        if ($rehearsal->config->secondCaller !== '') {
            $rehearsal->pointRobot('secondCaller', 'listen');
        }
        $rehearsal->pointRobot('volunteerMale', 'reject');
        $rehearsal->pointRobot('volunteerFemale', 'reject');
        $rehearsal->pointHelpline();
    }

    /**
     * Only the helpline (texting callers, volunteers and the primary contact)
     * and the caller (texting the helpline) send SMS; the volunteers only
     * receive. US carriers block texts from a number on no verified A2P 10DLC
     * campaign (error 30034). Say how each sender is set up, and warn, but
     * don't skip: a text that can't be delivered fails its row with
     * Twilio's error code.
     */
    private function checkSmsSenders(Rehearsal $rehearsal, callable $say): void
    {
        $senders = [
            'helpline' => 'yap texts callers, volunteers and the primary contact from it',
            'caller' => 'it texts the helpline in the SMS rows',
        ];
        foreach ($senders as $role => $why) {
            try {
                $setup = $rehearsal->telephony->smsCampaign($rehearsal->numbers->sid($role));
            } catch (\Throwable $e) {
                $rehearsal->notes[] = "Could not read how the {$role} number sends SMS: " . $e->getMessage();
                $say("⚠ could not read how the {$role} number sends SMS");
                continue;
            }

            $problem = match (true) {
                $setup === null => 'is in no messaging service, so it has no A2P 10DLC campaign',
                $setup['campaign'] === null => "is in messaging service {$setup['service']}, which has no A2P 10DLC campaign",
                strtoupper((string) $setup['status']) !== 'VERIFIED' => "is in messaging service {$setup['service']}, whose A2P campaign ({$setup['campaign']}) is {$setup['status']}, not VERIFIED",
                default => null,
            };
            if ($problem !== null) {
                $warning = "The {$role} number sends SMS ({$why}) but {$problem}. Carriers may block its texts (error 30034), failing the SMS rows.";
                $rehearsal->notes[] = $warning;
                $say("⚠ {$warning}");
            } else {
                $rehearsal->notes[] = "The {$role} number sends SMS through messaging service {$setup['service']}, A2P campaign {$setup['campaign']} ({$setup['status']}).";
                $say("✓ the {$role} number sends SMS through {$setup['service']}, A2P campaign {$setup['campaign']} ({$setup['status']})");
            }
        }
    }

    private function runScenario(Rehearsal $rehearsal, string $name, bool $retry, callable $say): ScenarioResult
    {
        $scenario = RehearsalRegistry::all()[$name];
        $rehearsal->scenario = $name;

        $skip = $scenario->skipReason($rehearsal);
        if ($skip !== null) {
            $say("SKIP {$name}: {$skip}");

            return new ScenarioResult($name, $scenario->description(), ScenarioResult::SKIP, new Outcome(), $skip);
        }

        $firstError = null;
        $started = microtime(true);
        for ($attempt = 1; $attempt <= ($retry ? 2 : 1); $attempt++) {
            $say(($attempt === 1 ? 'RUN  ' : 'RETRY ') . "{$name}: {$scenario->description()}");
            $outcome = new Outcome();
            try {
                $scenario->run($rehearsal, $outcome);
                $rehearsal->cleanUp();
                foreach ($outcome->checks as $check) {
                    $say("     ✓ {$check}");
                }
                foreach ($outcome->unchecked as $what) {
                    $say("     ⚠ not checked: {$what}");
                }
                $status = match (true) {
                    $outcome->unchecked !== [] => ScenarioResult::INCOMPLETE,
                    $firstError !== null => ScenarioResult::FLAKY,
                    default => ScenarioResult::PASS,
                };
                $say(['incomplete' => 'INCOMPLETE ', 'flaky' => 'PASS (flaky) ', 'pass' => 'PASS '][$status] . $name);

                return new ScenarioResult(
                    $name,
                    $scenario->description(),
                    $status,
                    $outcome,
                    null,
                    $firstError,
                    microtime(true) - $started,
                );
            } catch (Throwable $e) {
                $rehearsal->cleanUp();
                $message = $e instanceof RehearsalFailed ? $e->getMessage() : sprintf('%s: %s', $e::class, $e->getMessage());
                $say('     ✗ ' . str_replace("\n", "\n       ", $message));
                if ($firstError !== null || !$retry) {
                    $say("FAIL {$name}");

                    return new ScenarioResult($name, $scenario->description(), ScenarioResult::FAIL, $outcome, $message, $firstError, microtime(true) - $started);
                }
                $firstError = $message;
            }
        }

        throw new \LogicException('unreachable');
    }

    /** @param array<string, string> $attachments file name => contents */
    /** @param bool $final false for the report written as the run goes, which the final one replaces */
    private function writeReport(Report $report, string $dir, array $attachments, Redactor $redactor, bool $final = true): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            if (!$final) {
                return;
            }
            $this->error("Cannot create {$dir}; printing the report instead.");
            $this->line($report->markdown());

            return;
        }
        file_put_contents("{$dir}/rehearsal-report.md", $report->markdown());
        file_put_contents("{$dir}/rehearsal-junit.xml", $report->junit());
        foreach ($attachments as $name => $contents) {
            file_put_contents("{$dir}/" . basename($name), $redactor->redact($contents));
        }
        if (!$final) {
            return;
        }
        $this->info("Report: {$dir}/rehearsal-report.md");

        $summary = getenv('GITHUB_STEP_SUMMARY');
        if ($summary) {
            file_put_contents($summary, $report->markdown(), FILE_APPEND);
        }
    }
}
