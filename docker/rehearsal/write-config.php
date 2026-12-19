<?php

/**
 * Writes the rehearsal staging install's config.php.
 *
 * usage: php write-config.php <target> [<existing config.php>]
 *
 * Fresh install: the settings come from the environment (the explicit names
 * below, which docker-compose.yml passes). Nothing else is set: the rows
 * follow yap's default call and SMS flow.
 *
 * Upgrade rehearsal (section 3 of #1685): pass the 4.5.3 install's config.php
 * as the second argument. Its settings are kept, except what would reach a
 * real person or account: the database is the container's, email goes to
 * Mailpit, Twilio is the rehearsal account, the BMLT root server is the
 * rehearsal's, and the settings that dial or text a number of their own
 * (fallbacks, custom extensions, Twilio API keys, and any other setting whose
 * value holds a phone number) are dropped. Settings that change the call or
 * SMS flow are reset to yap's defaults, which the rows follow, and listed in
 * YAP_REHEARSAL_CONFIG_RESET_FILE. The copy's database holds contacts
 * too: sanitize.php clears them once the release has upgraded it, and
 * yap:rehearse refuses to run on an upgraded copy until it has. A config.php declares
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
    // The rehearsal's key when it has one; the old install's is kept only
    // when it hasn't (rehearse.sh reads back whichever is used, to mask it).
    'GOOGLE_MAPS_API_KEY' => 'google_maps_api_key',
];
// Kept from an existing config.php when it has them.
$defaults = [
    'TITLE' => 'title',
    'BMLT_USERNAME' => 'bmlt_username',
    'BMLT_PASSWORD' => 'bmlt_password',
];

// Never kept from an existing config.php: each dials, texts or logs in
// somewhere real. The BMLT root server is the rehearsal's (forced below), so
// the old install's BMLT login goes with it.
$dropped = [
    'custom_extensions', 'fallback_number', 'helpline_fallback', 'helpline_bmlt_root_server', 'sms_blackhole',
    'twilio_api_key', 'twilio_api_secret', 'twilio_twiml_app_sid', 'bmlt_username', 'bmlt_password',
];
foreach ($dropped as $name) {
    if (array_key_exists($name, $settings)) {
        unset($settings[$name]);
        fwrite(STDERR, "rehearsal: dropped {$name} from the old config.php\n");
    }
}
// Nor any other setting with a phone number in it.
$holdsNumber = function (mixed $value) use (&$holdsNumber): bool {
    if (is_array($value)) {
        foreach ($value as $item) {
            if ($holdsNumber($item)) {
                return true;
            }
        }

        return false;
    }

    // A number can be written as an int (static $x = 15550003333;) too.
    return (is_string($value) || is_int($value) || is_float($value))
        && preg_match('/\+?\d[\d\s().-]{8,}\d/', (string) $value) === 1;
};
foreach ($settings as $name => $value) {
    if (!str_starts_with($name, 'mysql_') && $holdsNumber($value)) {
        unset($settings[$name]);
        fwrite(STDERR, "rehearsal: dropped {$name} from the old config.php (it holds a phone number)\n");
    }
}
// The rows follow yap's default call and SMS flow: the default menu, digits,
// language, prompts and search. A real install's own choices (a language
// menu, a recorded greeting, a different digit map, a fixed service body...)
// would make them wait for prompts that never come, on a release that is
// fine. So those are reset to yap's defaults, and the run says which.
// Language-prefixed settings (en_US_greeting, es_US_voicemail_greeting, word
// overrides) are prompts, so they go too.
$callFlow = [
    'language', 'word_language', 'gather_language', 'language_selections', 'language_selections_greeting',
    'language_selections_tagging', 'digit_map_search_type', 'digit_map_location_search_method',
    'disable_postal_code_gather', 'postal_code_length', 'speech_gathering', 'gather_hints', 'initial_pause',
    'province_lookup', 'province_lookup_list', 'toll_province_bias', 'toll_free_province_bias', 'location_lookup_bias',
    'jft_option', 'spad_option', 'extension_dial', 'infinite_searching', 'suppress_voice_results', 'result_count_max',
    'meeting_search_radius', 'helpline_search_radius', 'meeting_result_sort', 'call_routing_filter', 'custom_query',
    'custom_geocoding', 'ignore_formats', 'include_unpublished', 'grace_minutes', 'pronunciations',
    'sms_ask', 'sms_disable', 'sms_combine', 'sms_summary_page', 'sms_helpline_keyword', 'sms_bias_bypass',
    'sms_dialback_options', 'mobile_check', 'volunteer_auto_answer', 'gender_no_preference',
    'service_body_id', 'service_body_config_id', 'tomato_helpline_routing', 'tomato_meeting_search', 'tomato_url',
];
$reset = [];
if ($existing !== null) {
    foreach (array_keys($settings) as $name) {
        if (in_array($name, $callFlow, true) || preg_match('/^[a-z]{2}_[A-Z]{2}_/', $name) === 1) {
            unset($settings[$name]);
            $reset[] = $name;
            fwrite(STDERR, "rehearsal: reset {$name} to yap's default (it changes what a caller or texter hears or presses)\n");
        }
    }
    if (($resetFile = getenv('YAP_REHEARSAL_CONFIG_RESET_FILE')) !== false && $resetFile !== '') {
        file_put_contents($resetFile, json_encode($reset));
    }
}

// The rehearsal's BMLT root server, in both modes: the service body and zip
// it seeds and searches belong to it.
if (($root = getenv('BMLT_ROOT_SERVER')) !== false && $root !== '') {
    $settings['bmlt_root_server'] = $root;
}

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
