<?php

namespace App\Rehearsal\Scenarios;

use App\Rehearsal\Outcome;
use App\Rehearsal\Rehearsal;
use App\Rehearsal\RehearsalFailed;

/**
 * The release zip installs the way an operator installs it, with no artisan:
 * unpacked on a shared-hosting-style server with config.php, the first HTTP
 * request creates (or, for the 4.5.3 copy, upgrades) the schema and is served.
 * The staging container records how that first request went; this reports it.
 *
 * When it fails, the container works around it so the other rows can still
 * run, and the workaround is named here, but this row stays failed.
 */
class InstallRehearsal extends BaseRehearsalScenario
{
    public function name(): string
    {
        return 'install';
    }

    public function description(): string
    {
        return 'Install: the release zip boots and creates or upgrades the schema on its first request, with no artisan';
    }

    /** Unchecked is not a pass: without the container's report the row is skipped, and the run is not a pass. */
    public function skipReason(Rehearsal $rehearsal): ?string
    {
        return $rehearsal->robot->install() === []
            ? 'the staging install did not report how its first request went (only the docker/rehearsal container does), so the install was not checked'
            : null;
    }

    public function run(Rehearsal $rehearsal, Outcome $outcome): void
    {
        $install = $rehearsal->robot->install();

        $mode = ($install['mode'] ?? 'fresh') === 'upgrade' ? 'upgrade of the 4.5.3 copy' : 'fresh install on an empty database';
        if (!($install['ok'] ?? false)) {
            throw new RehearsalFailed(sprintf(
                "The %s did not boot: %s.%s",
                $mode,
                $install['detail'] ?? 'no detail',
                empty($install['workaround']) ? '' : "\nTo rehearse the other rows anyway, {$install['workaround']}.",
            ));
        }
        $outcome->check("{$mode}: {$install['detail']}");

        $reset = array_values(array_filter((array) ($install['reset_settings'] ?? []), 'is_string'));
        if ($reset !== []) {
            $note = sprintf(
                'The copy\'s own call and SMS flow settings were reset to yap\'s defaults, which the rows follow, so the rows do not cover its own menu: %s.',
                implode(', ', $reset),
            );
            $outcome->note($note);
            $rehearsal->notes[] = $note;
        }
    }
}
