<?php

namespace App\Rehearsal;

use App\Rehearsal\Telephony\NumberConfig;
use App\Rehearsal\Telephony\Telephony;
use Throwable;

/**
 * The only way the rehearsal changes Twilio numbers.
 *
 * snapshot() looks up each configured number, refuses unless the account owns
 * exactly that number (the number Twilio returns must equal the one asked
 * for, and must not be a protected number) and it is not on a SIP trunk,
 * refuses to replace a snapshot an earlier run left, and writes every number's
 * webhook configuration to a JSON file before anything changes. point() only
 * accepts a role from that snapshot, so no other number on the account, such
 * as a live production helpline, can be touched. restore() puts every number
 * back from the snapshot; yap:rehearse calls it in a finally block, and
 * `yap:rehearse --restore-numbers=<file>` does the same after a crash.
 */
class NumberGuard
{
    /** @var array<string, NumberConfig> role => configuration before the rehearsal */
    private array $before = [];

    /**
     * Every robot webhook carries this path (docker/rehearsal/apache.conf).
     * The robot numbers are pointed at it before the helpline is changed,
     * and restored after it, so while any number of a run is changed, at
     * least one of them points here.
     */
    public const ROBOT_PATH = '/__rehearsal/';

    /** The snapshot file this guard wrote, if any. */
    private ?string $file = null;

    /** @var array<string, true> roles changed since the snapshot */
    private array $changed = [];

    public function __construct(private Telephony $telephony)
    {
    }

    /**
     * @param array<string, string> $numbers role => E.164 number
     * @param list<string> $protected numbers that must never be changed
     */
    public function snapshot(array $numbers, string $file, array $protected = []): void
    {
        if (file_exists($file)) {
            throw new RehearsalFailed(
                "An earlier run left the numbers' original configuration in {$file}, so they may still point at that run's staging install. "
                . "Restore it first (php artisan yap:rehearse --restore-numbers={$file}); refusing to replace it with the current, possibly wrong, configuration."
            );
        }

        $before = [];
        foreach ($numbers as $role => $number) {
            $config = $this->telephony->findNumber($number);
            if ($config === null) {
                throw new RehearsalFailed("{$number} ({$role}) is not an incoming phone number on this Twilio account.");
            }
            if (!RehearsalConfig::sameNumber($config->phoneNumber, $number)) {
                throw new RehearsalFailed("Looking up {$number} ({$role}) found {$config->phoneNumber}, a different number; the rehearsal only changes exactly the numbers it is given.");
            }
            foreach (NumberConfig::FIELDS as $field) {
                if (str_contains($config->fields[$field] ?? '', self::ROBOT_PATH)) {
                    throw new RehearsalFailed(sprintf(
                        "%s (%s) still points at a rehearsal (%s: %s): an earlier run changed it and its snapshot is gone, so its original configuration is unknown. "
                        . "Set the number's webhooks back by hand in the Twilio console; the rehearsal will not record a rehearsal's URLs as the original.",
                        $config->phoneNumber,
                        $role,
                        $field,
                        $config->fields[$field],
                    ));
                }
            }
            foreach ($protected as $guarded) {
                if (RehearsalConfig::sameNumber($config->phoneNumber, $guarded)) {
                    throw new RehearsalFailed("{$config->phoneNumber} ({$role}) is in REHEARSAL_PROTECTED_NUMBERS; the rehearsal will not change it.");
                }
            }
            if ($config->trunkSid !== null) {
                throw new RehearsalFailed("{$number} ({$role}) is attached to SIP trunk {$config->trunkSid}; the rehearsal will not repoint it.");
            }
            $before[$role] = $config;
        }

        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RehearsalFailed("Cannot create {$dir} for the number snapshot.");
        }
        $json = json_encode(array_map(fn (NumberConfig $c) => $c->toArray(), $before), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($file, $json) === false) {
            throw new RehearsalFailed("Cannot write the number snapshot to {$file}; refusing to change any number without it.");
        }
        chmod($file, 0600);

        $this->before = $before;
        $this->file = $file;
    }

    /**
     * The snapshot file this guard wrote, or null when it wrote none (it
     * stopped before, or found one an earlier run left, which is not its to
     * delete).
     */
    public function snapshotFile(): ?string
    {
        return $this->file;
    }

    /**
     * Repoint the number playing $role. Fields not given keep their value,
     * except two that would send the rehearsal's calls and texts elsewhere,
     * which are cleared with the URL they belong to: an application SID
     * (Twilio uses it instead of the URL) and a fallback URL (Twilio calls it
     * when staging errors or times out, and it may be a live install).
     * restore() puts both back from the snapshot.
     *
     * @param array<string, string> $fields NumberConfig::FIELDS keys
     */
    public function point(string $role, array $fields): void
    {
        if (!isset($this->before[$role])) {
            throw new RehearsalFailed("Refusing to change the {$role} number: it is not in the rehearsal's snapshot.");
        }
        $unknown = array_diff(array_keys($fields), NumberConfig::FIELDS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown number fields: ' . implode(', ', $unknown));
        }
        if (isset($fields['voiceUrl'])) {
            $fields += ['voiceMethod' => 'POST', 'voiceApplicationSid' => '', 'voiceFallbackUrl' => ''];
        }
        if (isset($fields['smsUrl'])) {
            $fields += ['smsMethod' => 'POST', 'smsApplicationSid' => '', 'smsFallbackUrl' => ''];
        }

        $this->changed[$role] = true;
        $this->telephony->updateNumber($this->before[$role]->sid, $fields);
    }

    /** Snapshot SID of the number playing $role. */
    public function sid(string $role): string
    {
        return $this->before[$role]->sid ?? throw new RehearsalFailed("No {$role} number in the snapshot.");
    }

    /**
     * Put every changed number back. Keeps going past a failure and reports
     * all of them at the end.
     *
     * @return list<string> what was restored
     */
    public function restore(): array
    {
        return $this->restoreConfigs(array_intersect_key($this->before, $this->changed));
    }

    /**
     * Restore every number in a snapshot file written by snapshot().
     *
     * @return list<string>
     */
    public function restoreFromFile(string $file): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || $data === []) {
            throw new RehearsalFailed("{$file} is not a rehearsal number snapshot.");
        }

        return $this->restoreConfigs(array_map(fn (array $config) => NumberConfig::fromArray($config), $data));
    }

    /**
     * @param array<string, NumberConfig> $configs
     * @return list<string>
     */
    private function restoreConfigs(array $configs): array
    {
        // The helpline first, the robot numbers last: a restore cut short
        // leaves a robot number pointing at the robot, which snapshot()
        // recognizes, rather than a helpline nobody can tell was changed.
        uksort($configs, fn (string $a, string $b) => ($b === 'helpline') <=> ($a === 'helpline'));
        $restored = [];
        $errors = [];
        foreach ($configs as $role => $config) {
            try {
                $this->telephony->updateNumber($config->sid, $config->fields);
                $restored[] = "{$config->phoneNumber} ({$role})";
                unset($this->changed[$role]);
            } catch (Throwable $e) {
                $errors[] = "{$config->phoneNumber} ({$role}): {$e->getMessage()}";
            }
        }
        if ($errors !== []) {
            throw new RehearsalFailed("Could not restore every number's configuration; restore these by hand or rerun with --restore-numbers:\n  " . implode("\n  ", $errors));
        }

        return $restored;
    }
}
