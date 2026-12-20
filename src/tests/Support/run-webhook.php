<?php

/*
 * Serve one webhook in its own PHP process, as a web server does, for tests
 * that need two of them to overlap. See Tests\Support\WebhookProcess.
 *
 * The request stops once its session is loaded, right before its controller
 * runs, until the `release` file exists.
 *
 * usage: php run-webhook.php <uri> <dir for the marker files>
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Tests\FakeHttp;

require __DIR__ . '/../../vendor/autoload.php';

[, $uri, $dir] = $argv;

$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
FakeHttp::install();

Event::listen(RouteMatched::class, function () use ($dir) {
    touch("{$dir}/loaded");
    for ($i = 0; $i < 3000 && !file_exists("{$dir}/release"); $i++) {
        usleep(10_000);
        clearstatcache();
    }
});

touch("{$dir}/started");
$response = $kernel->handle(Request::create($uri));
echo $response->getContent();
exit($response->getStatusCode() === 200 ? 0 : 1);
