#!/usr/bin/env php
<?php

/**
 * Upgrade rehearsal (section 3 of #1685) only: remove everything in the copy
 * of a real install's database that could reach a real person or let a real
 * account in, before any rehearsal call is placed. Installed in the staging
 * image as yap-rehearsal-sanitize.
 *
 * usage: yap-rehearsal-sanitize [--credentials]
 *
 * --credentials: only lock the real accounts out (CREDENTIAL_TABLES).
 * entrypoint.sh runs this right after restoring the dump, before Apache
 * serves anything: ngrok starts with the install, so the copy is public from
 * its first request.
 *
 * With no option, after the release has upgraded the copy: the above again,
 * then every row of CONTACT_TABLES, and install.json records that the copy
 * was cleared, which yap:rehearse checks before it changes any number.
 *
 * Every table of the schema must be in one of the three lists below:
 * tests/Feature/Rehearsal/SanitizeTest.php fails on a table that isn't, so a
 * migration that adds one has to say whether it holds contacts. A table this
 * release doesn't have is skipped; any other database error stops the script
 * (non-zero exit) before install.json says the copy was cleared.
 */

/**
 * Kept, with every real account locked out: users keep their rows (the
 * upgrade migrates real rows), with a password nobody knows; only the
 * rehearsal admin's API tokens stay.
 */
const YAP_REHEARSAL_CREDENTIAL_TABLES = [
    'users' => 'every real account: password replaced with the hash of a random value',
    'personal_access_tokens' => 'API tokens of anyone but the rehearsal admin',
    'sessions' => 'dialback PINs, each leading to a real caller\'s call',
    'laravel_sessions' => 'signed-in web sessions',
];

/** Emptied: each row can reach a real person or account. */
const YAP_REHEARSAL_CONTACT_TABLES = [
    'config' => 'call handling, volunteers, groups and setting overrides (per-service-body Twilio credentials, fallback numbers, contacts)',
    'records' => 'callers\' numbers; dialback looks a PIN up here and rings that caller back',
    'records_events' => 'callers\' numbers, by call',
    'conference_participants' => 'callers\' and volunteers\' calls',
    'cache_records_conference_participants' => 'callers\' and volunteers\' calls',
    'chat_sessions' => 'web chat visitors and volunteers',
    'alerts' => 'alert payloads, which can name numbers',
    'webhook_failures' => 'failed webhook requests, with the caller\'s number',
    'fake_twilio_calls' => 'simulated calls (yap:simulate), with their numbers',
    'fake_twilio_requests' => 'simulated Twilio requests, with their numbers',
    'fake_twilio_conference_participants' => 'simulated conference participants',
];

/** Kept as they are: nothing in them reaches anyone. */
const YAP_REHEARSAL_KEPT_TABLES = [
    'migrations', 'migrations_v2', 'cache', 'cache_locks', 'event_status', 'flags', 'metrics', 'jobs', 'job_batches',
    'failed_jobs', 'password_reset_tokens',
];

/**
 * @return list<string> what was done, one line each
 */
function yapRehearsalSanitize(PDO $pdo, string $admin, bool $credentialsOnly): array
{
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
        ->fetchAll(PDO::FETCH_COLUMN);
    $has = fn (string $table): bool => in_array($table, $tables, true);
    $done = [];

    if ($has('users')) {
        $pdo->prepare('UPDATE users SET password = SHA2(UUID(), 256) WHERE username <> ?')->execute([$admin]);
        $done[] = 'locked out every real account (password replaced with an unknown one)';
    }
    if ($has('personal_access_tokens')) {
        $pdo->prepare('DELETE FROM personal_access_tokens WHERE tokenable_id NOT IN (SELECT id FROM users WHERE username = ?)')->execute([$admin]);
        $done[] = 'removed every real API token';
    }
    if ($has('sessions')) {
        $pdo->exec('DELETE FROM sessions');
        $done[] = 'cleared the dialback PINs (sessions)';
    }
    if ($has('laravel_sessions')) {
        $pdo->exec('DELETE FROM laravel_sessions');
        $done[] = 'cleared the signed-in web sessions';
    }
    if ($credentialsOnly) {
        return $done;
    }

    foreach (array_keys(YAP_REHEARSAL_CONTACT_TABLES) as $table) {
        if ($has($table)) {
            $pdo->exec("DELETE FROM `{$table}`");
            $done[] = "cleared {$table}";
        } else {
            $done[] = "no {$table} table";
        }
    }

    return $done;
}

/** Record in install.json that the copy was cleared. */
function yapRehearsalMarkSanitized(string $installFile): void
{
    $install = is_file($installFile) ? (json_decode((string) file_get_contents($installFile), true) ?: []) : [];
    $install['sanitized'] = true;
    if (file_put_contents($installFile, json_encode($install, JSON_UNESCAPED_SLASHES)) === false) {
        throw new RuntimeException("Could not write {$installFile}");
    }
}

/**
 * Turn BMLT sign-in back on in an upgraded copy, once it holds nothing real:
 * write-config.php turned it off with this exact line (and the test pins
 * that the two match). A config.php without the line is left as it is.
 */
function yapRehearsalUnlockBmltLogin(string $configFile): bool
{
    $lock = 'static $bmlt_auth = false; // yap-rehearsal: off until sanitize.php has cleared the copy';
    $config = is_file($configFile) ? (string) file_get_contents($configFile) : '';
    if (!str_contains($config, $lock . "\n")) {
        return false;
    }
    if (file_put_contents($configFile, str_replace($lock . "\n", '', $config)) === false) {
        throw new RuntimeException("Could not write {$configFile}");
    }

    return true;
}

// Run as the command, not when a test includes the file.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $env = fn (string $name, string $default = ''): string => (string) (getenv($name) ?: $default);
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env('MYSQL_HOSTNAME'), $env('MYSQL_PORT', '3306'), $env('MYSQL_DATABASE')),
        $env('MYSQL_USERNAME'),
        $env('MYSQL_PASSWORD'),
    );
    $credentialsOnly = in_array('--credentials', array_slice($argv, 1), true);
    foreach (yapRehearsalSanitize($pdo, $env('REHEARSAL_ADMIN_USERNAME'), $credentialsOnly) as $line) {
        echo "rehearsal: {$line}\n";
    }
    if (!$credentialsOnly) {
        $installFile = $env('YAP_REHEARSAL_ROBOT_DIR', '/var/tmp/yap-rehearsal-robot') . '/install.json';
        yapRehearsalMarkSanitized($installFile);
        @chown($installFile, 'www-data');
        @chgrp($installFile, 'www-data');
        echo "rehearsal: the upgraded copy holds no real contacts, and no real account can sign in\n";
        // Only now: until here a BMLT account could have read what was cleared.
        if (yapRehearsalUnlockBmltLogin($env('YAP_REHEARSAL_CONFIG', '/var/www/html/config.php'))) {
            echo "rehearsal: BMLT sign-in is back on\n";
        }
    }
}
