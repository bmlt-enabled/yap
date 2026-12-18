<?php

/**
 * Writes the rehearsal staging install's config.php.
 *
 * usage: php write-config.php <target> [<existing config.php>]
 *
 * Fresh install: the settings come from the environment, like
 * docker/render/generate-config.php (explicit names below, plus any
 * YAP_SETTING_<NAME>, JSON-decoded when it parses).
 *
 * Upgrade rehearsal (section 3 of #1685): pass the 4.5.3 install's config.php
 * as the second argument. Its settings are kept, but everything that would
 * reach the outside world is replaced so a copy of a live helpline can never
 * email, text or write anywhere real: the database is the container's, email
 * goes to Mailpit, and Twilio is the rehearsal account. A config.php declares
 * its settings as `static $name = ...;`, which can't be redeclared, so the file
 * is read and rewritten rather than appended to.
 */

$target = $argv[1] ?? '/var/www/html/config.php';
$existing = $argv[2] ?? null;

/** @return array<string, mixed> the settings a config.php declares */
function readConfig(string $file): array
{
    return (static function () use ($file) {
        include $file;
        $vars = get_defined_vars();
        unset($vars['file']);

        return $vars;
    })();
}

$settings = $existing !== null ? readConfig($existing) : [];

// Always the rehearsal's own: these must never point at production.
$forced = [
    'TWILIO_ACCOUNT_SID' => 'twilio_account_sid',
    'TWILIO_AUTH_TOKEN' => 'twilio_auth_token',
    'MYSQL_HOSTNAME' => 'mysql_hostname',
    'MYSQL_PORT' => 'mysql_port',
    'MYSQL_USERNAME' => 'mysql_username',
    'MYSQL_PASSWORD' => 'mysql_password',
    'MYSQL_DATABASE' => 'mysql_database',
    'SMTP_HOST' => 'smtp_host',
    'SMTP_ALT_PORT' => 'smtp_alt_port',
    'SMTP_USERNAME' => 'smtp_username',
    'SMTP_PASSWORD' => 'smtp_password',
    'SMTP_SECURE' => 'smtp_secure',
    'SMTP_FROM_ADDRESS' => 'smtp_from_address',
    'SMTP_FROM_NAME' => 'smtp_from_name',
];
// Kept from an existing config.php when it has them.
$defaults = [
    'TITLE' => 'title',
    'BMLT_ROOT_SERVER' => 'bmlt_root_server',
    'GOOGLE_MAPS_API_KEY' => 'google_maps_api_key',
    'BMLT_USERNAME' => 'bmlt_username',
    'BMLT_PASSWORD' => 'bmlt_password',
];

foreach ($forced as $env => $name) {
    $value = getenv($env);
    if ($value === false) {
        continue;
    }
    // smtp_secure may be deliberately empty: Mailpit takes plain SMTP.
    if ($value === '' && $name !== 'smtp_secure') {
        continue;
    }
    $settings[$name] = in_array($name, ['mysql_port', 'smtp_alt_port'], true) ? (int) $value : $value;
}
foreach ($defaults as $env => $name) {
    $value = getenv($env);
    if ($value !== false && $value !== '' && ($existing === null || !isset($settings[$name]))) {
        $settings[$name] = $value;
    }
}
foreach (getenv() as $env => $value) {
    if (!str_starts_with($env, 'YAP_SETTING_') || $value === '') {
        continue;
    }
    $name = strtolower(substr($env, strlen('YAP_SETTING_')));
    if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
        fwrite(STDERR, "rehearsal: skipping {$env}, not a valid setting name\n");
        continue;
    }
    $decoded = json_decode($value, true);
    $settings[$name] = json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
}

$lines = ['<?php', '// Written by docker/rehearsal/write-config.php for a yap:rehearse staging install.'];
foreach ($settings as $name => $value) {
    $lines[] = sprintf('static $%s = %s;', $name, var_export($value, true));
}
if (file_put_contents($target, implode("\n", $lines) . "\n") === false) {
    fwrite(STDERR, "rehearsal: could not write {$target}\n");
    exit(1);
}
chmod($target, 0640);
fwrite(STDERR, sprintf("rehearsal: wrote %d settings to %s%s\n", count($settings), $target, $existing ? " (from {$existing})" : ''));
