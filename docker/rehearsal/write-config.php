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
 * SMS flow, the texts or the sign-in are reset to yap's defaults, which the
 * rows follow, and listed in YAP_REHEARSAL_CONFIG_RESET_FILE; only the title
 * and the settings in YAP_REHEARSAL_CONFIG_KEPT keep the old install's value
 * (plus any setting yap itself doesn't read). The copy's database holds contacts
 * too: sanitize.php clears them once the release has upgraded it, and
 * yap:rehearse refuses to run on an upgraded copy until it has. A config.php declares
 * its settings as `static $name = ...;`, which can't be redeclared, so the file
 * is read and rewritten rather than appended to.
 */

// Every yap setting (SettingsService's allowlist) is in exactly one of the
// lists below, so a setting copied from a real install can't fail a row by
// itself; RehearsalTwilioAndRobotTest fails when a new setting is in none.

// Always the rehearsal's own: these must never point at production.
const YAP_REHEARSAL_CONFIG_FORCED = [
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
    // With BMLT Geo selected the install has neither.
    'GOOGLE_MAPS_API_KEY' => 'google_maps_api_key',
    // The rehearsal's BMLT root server, in both modes: the service body and
    // zip it seeds and searches belong to it.
    'BMLT_ROOT_SERVER' => 'bmlt_root_server',
];

// Kept from an existing config.php when it has them.
const YAP_REHEARSAL_CONFIG_DEFAULTS = [
    'TITLE' => 'title',
    'BMLT_USERNAME' => 'bmlt_username',
    'BMLT_PASSWORD' => 'bmlt_password',
];

// Never kept from an existing config.php: each dials, texts or logs in
// somewhere real. The BMLT root server is the rehearsal's (forced), so the
// old install's BMLT login, and its separate routing root server, go too.
const YAP_REHEARSAL_CONFIG_DROPPED = [
    'custom_extensions', 'fallback_number', 'helpline_fallback', 'helpline_bmlt_root_server', 'sms_blackhole',
    'twilio_api_key', 'twilio_api_secret', 'twilio_twiml_app_sid', 'bmlt_username', 'bmlt_password',
];

// The rehearsal's own or yap's default (Google), never the old install's: its
// BMLT Geo key belongs to a real account. From YAP_SETTING_GEOCODING_PROVIDER
// and BMLT_GEO_API_KEY, the names yap's own config generator takes.
const YAP_REHEARSAL_CONFIG_GEOCODING = ['geocoding_provider', 'bmlt_geo_api_key'];

// Reset to yap's default in upgrade mode. The rows follow yap's default call
// and SMS flow: the default menu, digits, language, voice, prompts, search,
// result texts and logins. A real install's own choices (a language menu, a
// recorded greeting, a different digit map, a fixed service body, 24-hour
// times, BMLT logins turned off...) would make them wait for prompts that
// never come, or reject what yap sends, on a release that is fine. So they
// are reset, and the run says which. Language-prefixed settings
// (en_US_greeting, es_US_voicemail_greeting, word overrides) are prompts, so
// they go too.
const YAP_REHEARSAL_CONFIG_RESET = [
    // What the caller hears and presses.
    'language', 'word_language', 'gather_language', 'language_selections', 'language_selections_greeting',
    'language_selections_tagging', 'voice', 'digit_map_search_type', 'digit_map_location_search_method',
    'disable_postal_code_gather', 'postal_code_length', 'speech_gathering', 'gather_hints', 'initial_pause',
    'jft_option', 'spad_option', 'extension_dial', 'infinite_searching', 'suppress_voice_results', 'say_links',
    'pronunciations', 'announce_servicebody_volunteer_routing', 'volunteer_auto_answer', 'gender_no_preference',
    'voicemail_playback_grace_hours',
    // Where and how meetings and volunteers are found.
    'province_lookup', 'province_lookup_list', 'toll_province_bias', 'toll_free_province_bias', 'location_lookup_bias',
    'timezone_default', 'result_count_max', 'meeting_search_radius', 'helpline_search_radius', 'meeting_result_sort',
    'call_routing_filter', 'custom_query', 'custom_geocoding', 'ignore_formats', 'include_unpublished', 'grace_minutes',
    'service_body_id', 'service_body_config_id', 'tomato_helpline_routing', 'tomato_meeting_search', 'tomato_url',
    'bmlt_geo_url',
    // What is texted, and who may call or text.
    'time_format', 'include_format_details', 'include_distance_details', 'include_location_text', 'include_map_link',
    'sms_ask', 'sms_disable', 'sms_combine', 'sms_summary_page', 'sms_helpline_keyword', 'sms_bias_bypass',
    'sms_dialback_options', 'mobile_check', 'blocklist', 'phone_number_validation',
    // Signing in: admin-logins signs in with BMLT credentials.
    'bmlt_auth',
    // Not a config.php setting (a request's service body config), but reset if one is.
    'config',
];

// Kept from an existing config.php as they are: none changes what the rows
// place, hear, text or sign in to.
const YAP_REHEARSAL_CONFIG_KEPT = [
    'docs_base',
    // The web call and chat widgets, which no row uses.
    'webrtc_enabled', 'webrtc_allowed_origins', 'webrtc_token_rate_limit', 'webrtc_call_rate_limit',
    'webchat_enabled', 'webchat_timeout_minutes', 'webchat_meeting_search_enabled', 'webchat_no_coverage_message',
    'webchat_no_volunteers_message', 'webchat_volunteer_sms_prefix', 'webchat_rate_limit',
];

// An upgraded copy holds the real install's volunteers, call records and
// contacts until sanitize.php clears them, and BMLT sign-in would let any
// account on the rehearsal's root server in (its service body IDs can match
// the real ones). So BMLT sign-in is off until then: sanitize.php deletes
// this exact line once the copy holds nothing real.
const YAP_REHEARSAL_BMLT_LOGIN_LOCK = 'static $bmlt_auth = false; // yap-rehearsal: off until sanitize.php has cleared the copy';

// Included for its lists (by the tests): stop here.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__FILE__)) {
    return;
}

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

$forced = YAP_REHEARSAL_CONFIG_FORCED;
$defaults = YAP_REHEARSAL_CONFIG_DEFAULTS;

foreach ([...YAP_REHEARSAL_CONFIG_DROPPED, ...YAP_REHEARSAL_CONFIG_GEOCODING] as $name) {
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
$reset = [];
if ($existing !== null) {
    foreach (array_keys($settings) as $name) {
        if (in_array($name, YAP_REHEARSAL_CONFIG_RESET, true) || preg_match('/^[a-z]{2}_[A-Z]{2}_/', $name) === 1) {
            unset($settings[$name]);
            $reset[] = $name;
            fwrite(STDERR, "rehearsal: reset {$name} to yap's default (it changes what a caller or texter hears or presses)\n");
        }
    }
    if (($resetFile = getenv('YAP_REHEARSAL_CONFIG_RESET_FILE')) !== false && $resetFile !== '') {
        file_put_contents($resetFile, json_encode($reset));
    }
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
// Google is yap's default, so it is left unset, as on an install that never
// chose a provider.
if (getenv('YAP_SETTING_GEOCODING_PROVIDER') === 'bmlt_geo') {
    unset($settings['google_maps_api_key']);
    $settings['geocoding_provider'] = 'bmlt_geo';
    $settings['bmlt_geo_api_key'] = (string) getenv('BMLT_GEO_API_KEY');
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
if ($existing !== null) {
    // bmlt_auth is in the reset list, so the old install's line is gone.
    $lines[] = YAP_REHEARSAL_BMLT_LOGIN_LOCK;
    fwrite(STDERR, "rehearsal: BMLT sign-in is off until the copy is cleared\n");
}
if (file_put_contents($target, implode("\n", $lines) . "\n") === false) {
    fwrite(STDERR, "rehearsal: could not write {$target}\n");
    exit(1);
}
chmod($target, 0640);
fwrite(STDERR, sprintf("rehearsal: wrote %d settings to %s%s\n", count($settings), $target, $existing ? " (from {$existing})" : ''));
