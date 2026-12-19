<?php

// Front controller for the rehearsal robot. See lib.php.

require __DIR__ . '/lib.php';

use function YapRehearsalRobot\append;
use function YapRehearsalRobot\authorized;
use function YapRehearsalRobot\eventFor;
use function YapRehearsalRobot\read;
use function YapRehearsalRobot\tone;
use function YapRehearsalRobot\voiceTwiml;

use const YapRehearsalRobot\MAX_DELAY_SECONDS;

$token = getenv('YAP_REHEARSAL_ROBOT_TOKEN') ?: null;
$dir = getenv('YAP_REHEARSAL_ROBOT_DIR') ?: '/var/tmp/yap-rehearsal-robot';
$log = $dir . '/events.jsonl';

if (!authorized($token, $_GET['token'] ?? null)) {
    http_response_code(403);
    exit;
}
if (!is_dir($dir)) {
    mkdir($dir, 0770, true);
}

$action = (string) ($_GET['action'] ?? '');
$params = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

// The URL Twilio reached us on, for the transcription callbacks. Behind ngrok
// the scheme comes from X-Forwarded-Proto.
$scheme = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') ?: ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
$self = sprintf('%s://%s%s', $scheme, $_SERVER['HTTP_HOST'] ?? 'localhost', strtok($_SERVER['REQUEST_URI'] ?? '/', '?'));

switch ($action) {
    case 'voice':
        append($log, eventFor('voice', $_GET, $params, microtime(true)));
        $delay = min(MAX_DELAY_SECONDS, max(0, (int) ($_GET['delay'] ?? 0)));
        if ($delay > 0) {
            sleep($delay); // the call keeps ringing until we answer
        }
        $party = (string) ($_GET['party'] ?? 'robot');
        $transcriptUrl = $self . '?' . http_build_query(['action' => 'transcript', 'party' => $party, 'tag' => $_GET['tag'] ?? '', 'token' => $token]);
        header('Content-Type: text/xml; charset=utf-8');
        try {
            echo voiceTwiml((string) ($_GET['behaviour'] ?? 'listen'), $party, $transcriptUrl, (string) ($_GET['language'] ?? 'en-US'));
        } catch (InvalidArgumentException $e) {
            http_response_code(400);
            echo $e->getMessage();
        }
        break;

    case 'sms':
    case 'transcript':
    case 'status':
        $event = eventFor($action, $_GET, $params, microtime(true));
        if ($event !== null) {
            append($log, $event);
        }
        header('Content-Type: text/xml; charset=utf-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n<Response/>\n";
        break;

    case 'events':
        header('Content-Type: application/json');
        echo json_encode(['events' => read($log, (int) ($_GET['after'] ?? 0))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        break;

    case 'reset':
        @unlink($log);
        header('Content-Type: application/json');
        echo '{"reset":true}';
        break;

    case 'install':
        // How the staging install's first request went (entrypoint.sh).
        header('Content-Type: application/json');
        echo is_file($dir . '/install.json') ? file_get_contents($dir . '/install.json') : '{}';
        break;

    case 'tone':
        append($log, eventFor('tone', $_GET, $params, microtime(true)));
        // Fetched for every call, so each play is logged.
        header('Cache-Control: no-store');
        header('Content-Type: audio/wav');
        echo tone();
        break;

    default:
        http_response_code(404);
}
