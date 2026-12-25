#!/usr/bin/env bash
# Boot the app from a release package, the way it ships.
#
# The release zip excludes composer.json, artisan, etc. (see src/.gitattributes).
# Anything that only works with those dev files present breaks every install;
# on 4.5.3-beta1 console command discovery read composer.json and every page
# returned HTTP 500 (#1641). This checks the packaged app, not the checkout:
#
#   1. vendor/ holds no require-dev packages (#1702).
#   2. The console kernel boots, every class in app/Console/Commands is
#      registered, and no command directory is discovered via load().
#   3. Requests through the HTTP kernel do not return a 500: once as a fresh
#      install (no config.php, the installer page) and once with a minimal
#      config.php so the request reaches the router and a controller.
#   4. With SMOKE_DB_HOST set: the first request on an empty database creates
#      the whole schema, without artisan (#1724).
#
# Runs against a scratch copy, so the package itself is never modified.
#
# usage: smoke-package.sh <package.zip | extracted-package-dir>
#
# Environment (check 4; skipped when SMOKE_DB_HOST is empty):
#   SMOKE_DB_HOST      use 127.0.0.1, not localhost, for a TCP connection
#   SMOKE_DB_PORT      default 3306
#   SMOKE_DB_USER      default root
#   SMOKE_DB_PASSWORD  default empty
#   SMOKE_DB_NAME      default yap_smoke; must be empty, created when missing
set -euo pipefail

TARGET="${1:?usage: smoke-package.sh <package.zip | extracted-package-dir>}"

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
WORK_DIR="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/yap-smoke.XXXXXX")"
trap 'rm -rf "$WORK_DIR"' EXIT

if [[ -f "$TARGET" ]]; then
    unzip -q "$TARGET" -d "$WORK_DIR"
    PACKAGE_DIR="$(find "$WORK_DIR" -mindepth 1 -maxdepth 1 -type d | head -n 1)"
elif [[ -d "$TARGET" ]]; then
    PACKAGE_DIR="$WORK_DIR/package"
    cp -R "$TARGET" "$PACKAGE_DIR"
else
    echo "smoke-package.sh: $TARGET is not a zip or a directory" >&2
    exit 2
fi

cd "$PACKAGE_DIR"

for dev_file in composer.json artisan; do
    if [[ -e "$dev_file" ]]; then
        echo "::warning::$dev_file is in the package; this smoke test no longer proves the app boots without it"
    fi
done
if [[ -e config.php ]]; then
    echo "smoke-package.sh: the package ships a config.php" >&2
    exit 1
fi

echo "== vendor has no dev packages"
# The zip ships only composer.json's "require" packages (#1702); phpcs's test
# fixtures in vendor/squizlabs tripped a malware scanner.
php -d display_errors=stderr -r '
$installed = json_decode(file_get_contents("vendor/composer/installed.json"), true);
$dev = $installed["dev-package-names"] ?? [];
if (($installed["dev"] ?? true) !== false || $dev !== []) {
    fwrite(STDERR, "vendor/ was installed with dev packages: " . implode(", ", $dev)
        . "\nbuild-package.sh must run composer install --no-dev on the package (#1702)\n");
    exit(1);
}
foreach (["squizlabs", "phpunit", "pestphp", "mockery", "fakerphp"] as $vendor) {
    if (is_dir("vendor/{$vendor}")) {
        fwrite(STDERR, "vendor/{$vendor} is in the package (#1702)\n");
        exit(1);
    }
}
echo "vendor/ is production-only (" . count($installed["packages"]) . " packages)\n";
'

echo "== console kernel"
php -d display_errors=stderr -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$registered = $kernel->all();

$failed = false;

// Every command class shipped in app/Console/Commands must be registered.
foreach (glob("app/Console/Commands/*.php") as $file) {
    $class = "App\\Console\\Commands\\" . basename($file, ".php");
    $found = false;
    foreach ($registered as $command) {
        if ($command instanceof $class) {
            $found = true;
            echo "registered: {$command->getName()} ({$class})\n";
            break;
        }
    }
    if (!$found) {
        fwrite(STDERR, "{$class} is not registered; add it to App\\Console\\Kernel::\$commands\n");
        $failed = true;
    }
}

foreach (["yap:preflight", "yap:rehearse", "yap:simulate", "yap:voicemail-undelete"] as $name) {
    if (!array_key_exists($name, $registered)) {
        fwrite(STDERR, "{$name} is not registered\n");
        $failed = true;
    }
}

// Discovery resolves the app namespace from composer.json, which the zip
// does not ship. List commands in Kernel::$commands instead (#1641). When
// bootstrap/app.php presets the namespace, discovery works without
// composer.json, so the boot above cannot catch it; check for it directly.
// (Laravel 10 has no $loadedPaths; there discovery throws during the boot.)
$loadedPaths = property_exists($kernel, "loadedPaths")
    ? (new ReflectionProperty($kernel, "loadedPaths"))->getValue($kernel)
    : [];
if (!empty($loadedPaths)) {
    fwrite(STDERR, "Console kernel discovers commands with load(): " . implode(", ", $loadedPaths)
        . "\nList them in App\\Console\\Kernel::\$commands instead; discovery needs composer.json (#1641)\n");
    $failed = true;
}

if ($failed) {
    exit(1);
}
echo "Package console kernel boots OK\n";
'

# Send one request through the HTTP kernel in a fresh PHP process; fail on 5xx.
# $2, when given, must appear in the response body.
http_probe() {
    local label="$1" expect="${2:-}"
    echo "== HTTP kernel: $label"
    EXPECT="$expect" php -d display_errors=stderr -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::create("/ping", "GET");
// A web SAPI fills $_SERVER; some middleware reads it directly.
$_SERVER = array_merge($_SERVER, $request->server->all());
$response = $kernel->handle($request);
$status = $response->getStatusCode();
$body = (string) $response->getContent();
$kernel->terminate($request, $response);
$expect = getenv("EXPECT");
if ($status >= 500 || ($expect !== "" && !str_contains($body, $expect))) {
    fwrite(STDERR, "GET /ping returned HTTP {$status} from the packaged app"
        . ($expect !== "" ? " (expected body to contain \"{$expect}\")" : "") . "\n");
    // The 500 page never says why, and the scratch copy is deleted on exit.
    foreach (glob("storage/logs/*.log") as $log) {
        fwrite(STDERR, implode(preg_grep("/\\.(ERROR|CRITICAL|EMERGENCY): /", file($log))));
    }
    fwrite(STDERR, substr($body, 0, 4000) . "\n");
    exit(1);
}
echo "GET /ping -> HTTP {$status}\n";
'
}

# Fresh install: no config.php, so ConfigCheck serves the installer page.
http_probe "fresh install (no config.php)"

# Configured install without a database: ConfigCheck and DatabaseMigrations
# pass through, so the request is routed to PingController.
cat > config.php <<'PHP'
<?php
static $title = "Yap package smoke test";
static $bmlt_root_server = "https://example.invalid/main_server";
static $google_maps_api_key = "smoke-test";
static $twilio_account_sid = "AC00000000000000000000000000000000";
static $twilio_auth_token = "smoke-test";
static $bmlt_username = "smoke-test";
static $bmlt_password = "smoke-test";
PHP
http_probe "configured, routed to /ping" "PONG"

# Configured install with an empty database, as the setup docs describe it:
# nobody runs artisan, so the first request has to create the migrations table
# and every other one (#1724).
if [[ -n "${SMOKE_DB_HOST:-}" ]]; then
    export SMOKE_DB_HOST
    export SMOKE_DB_PORT="${SMOKE_DB_PORT:-3306}" SMOKE_DB_USER="${SMOKE_DB_USER:-root}"
    export SMOKE_DB_PASSWORD="${SMOKE_DB_PASSWORD:-}" SMOKE_DB_NAME="${SMOKE_DB_NAME:-yap_smoke}"

    cat >> config.php <<'PHP'
static $mysql_hostname = getenv("SMOKE_DB_HOST");
static $mysql_port = getenv("SMOKE_DB_PORT");
static $mysql_username = getenv("SMOKE_DB_USER");
static $mysql_password = getenv("SMOKE_DB_PASSWORD");
static $mysql_database = getenv("SMOKE_DB_NAME");
PHP

    DB_CONNECT='
$name = getenv("SMOKE_DB_NAME");
$pdo = new PDO(
    sprintf("mysql:host=%s;port=%s", getenv("SMOKE_DB_HOST"), getenv("SMOKE_DB_PORT")),
    getenv("SMOKE_DB_USER"),
    getenv("SMOKE_DB_PASSWORD"),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}`");
$pdo->exec("USE `{$name}`");
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
'
    php -d display_errors=stderr -r "$DB_CONNECT"'
if ($tables !== []) {
    fwrite(STDERR, "smoke-package.sh: database {$name} is not empty; refusing to use it\n");
    exit(1);
}
'

    http_probe "fresh install, first request on an empty database" "PONG"

    php -d display_errors=stderr -r "$DB_CONNECT"'
$expected = array_map(fn ($file) => basename($file, ".php"), glob("database/migrations/*.php"));
$ran = in_array("migrations_v2", $tables, true)
    ? $pdo->query("SELECT migration FROM migrations_v2")->fetchAll(PDO::FETCH_COLUMN)
    : [];
$missing = array_diff($expected, $ran);
if ($expected === [] || $missing !== []) {
    fwrite(STDERR, "The first request did not run every migration. Missing: " . implode(", ", $missing) . "\n");
    exit(1);
}
echo "schema created: " . count($tables) . " tables, " . count($ran) . " migrations\n";
'

    http_probe "fresh install, second request" "PONG"
else
    echo "== skipped: first request on an empty database (SMOKE_DB_HOST is not set)"
fi

echo "== web server rules"
"$SCRIPT_DIR/check-web-root.sh" "$PACKAGE_DIR"

echo "Package smoke test passed"
