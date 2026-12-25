#!/usr/bin/env bash
# Serve a yap folder with Apache and its own .htaccess, and check which requests
# are refused and that pages and assets still work.
#
# PHP isn't loaded and index.php is replaced by a marker, so this tests only
# what Apache decides. Runs on a copy, at the top of the site and in a subfolder.
#
# usage: check-web-root.sh <yap-folder>
set -euo pipefail

SOURCE="$(cd "${1:?usage: check-web-root.sh <yap-folder>}" && pwd)"
HTTPD="$(command -v apache2 || command -v httpd || true)"
if [[ -z "$HTTPD" ]]; then
    echo "check-web-root.sh: Apache is not installed" >&2
    exit 2
fi
for MODULES in /usr/lib/apache2/modules /usr/libexec/apache2 /usr/lib64/httpd/modules; do
    [[ -d "$MODULES" ]] && break
done

WORK="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/yap-web-root.XXXXXX")"
PORT="${WEB_ROOT_PORT:-18097}"
cleanup() {
    local pid
    pid="$(cat "$WORK/httpd.pid" 2>/dev/null || true)"
    if [[ -n "$pid" ]]; then
        kill "$pid" 2>/dev/null || true
        for _ in $(seq 50); do
            kill -0 "$pid" 2>/dev/null || break
            sleep 0.1
        done
    fi
    rm -rf "$WORK"
}
trap cleanup EXIT

SITE="$WORK/site"
mkdir -p "$SITE"
for dir in "$SITE" "$SITE/yap"; do
    mkdir -p "$dir"/{app,config,vendor,storage/logs,storage/framework/sessions,public/js,.well-known,.git}
    cp "$SOURCE/.htaccess" "$dir/.htaccess"
    cp "$SOURCE/storage/.htaccess" "$dir/storage/.htaccess"
    echo FRONT-CONTROLLER > "$dir/index.php"
    for file in storage/logs/laravel.log storage/framework/sessions/abc .env .env.example .git/config \
        config.php config.php.bak config.php~ config/app.php app/x.php vendor/autoload.php \
        composer.json backup.sql backup.sql.gz error.log error_log public/error_log; do
        echo PRIVATE > "$dir/$file"
    done
    for file in public/js/index.js public/favicon.ico greeting.mp3 .well-known/check; do
        echo PUBLIC > "$dir/$file"
    done
done
# An operator who kept their old .htaccess still gets storage/.htaccess.
mkdir -p "$SITE/old/storage/logs"
echo PRIVATE > "$SITE/old/storage/logs/laravel.log"
cp "$SOURCE/storage/.htaccess" "$SITE/old/storage/.htaccess"

{
    echo "ServerRoot \"$WORK\""
    echo "ServerName localhost"
    echo "Listen 127.0.0.1:$PORT"
    echo "PidFile \"$WORK/httpd.pid\""
    echo "ErrorLog \"$WORK/error.log\""
    echo "Mutex \"file:$WORK\""
    for module in mpm_prefork unixd authz_core rewrite negotiation dir; do
        # Some builds compile a few of these in.
        if [[ -f "$MODULES/mod_$module.so" ]]; then
            echo "LoadModule ${module}_module \"$MODULES/mod_$module.so\""
        fi
    done
    if [[ "$(id -u)" == 0 ]]; then
        echo "User nobody"
    fi
    echo "DocumentRoot \"$SITE\""
    echo "DirectoryIndex index.php"
    echo "<Directory \"$SITE\">"
    echo "    Options +FollowSymLinks"
    echo "    AllowOverride All"
    echo "    Require all granted"
    echo "</Directory>"
} > "$WORK/httpd.conf"
chmod -R a+rX "$WORK"

# As a daemon, not -DFOREGROUND: Apache stops by signalling its process group,
# which in the foreground is this script's too.
STARTED=""
if "$HTTPD" -f "$WORK/httpd.conf"; then
    for _ in $(seq 50); do
        if curl -s -o /dev/null --noproxy '*' "http://127.0.0.1:$PORT/"; then
            STARTED=1
            break
        fi
        sleep 0.1
    done
fi
if [[ -z "$STARTED" ]]; then
    cat "$WORK/error.log" >&2 || true
    echo "check-web-root.sh: Apache did not start" >&2
    exit 2
fi

FAILED=0
CHECKS=0
# expect <status> <text the body must contain, or ""> <path>
expect() {
    local status body
    status="$(curl -s --noproxy '*' --path-as-is -o "$WORK/body" -w '%{http_code}' "http://127.0.0.1:$PORT$3")"
    body="$(cat "$WORK/body")"
    CHECKS=$((CHECKS + 1))
    if [[ "$status" != "$1" || "$body" != *"$2"* || ( "$1" == 403 && "$body" == *PRIVATE* ) ]]; then
        echo "GET $3: expected HTTP $1 ${2:+with $2}, got HTTP $status: ${body:0:80}" >&2
        FAILED=1
    fi
}

for base in "" /yap; do
    for path in storage/logs/laravel.log STORAGE/logs/laravel.log storage//logs/laravel.log \
        %73torage/logs/laravel.log public/../storage/logs/laravel.log storage/framework/sessions/abc \
        storage/logs/ .env .env.example .git/config config.php config.php.bak config.php~ \
        config/app.php app/x.php vendor/autoload.php composer.json backup.sql backup.sql.gz error.log error_log public/error_log; do
        expect 403 "" "$base/$path"
    done
    for path in "" index.php input-method.php "status.php?ysk=abc" admin admin/settings \
        api/v1/settings api/v1/upgrade msr/35.5/-78.6 "media?recording=x.log" upgrade-advisor.php ping; do
        expect 200 FRONT-CONTROLLER "$base/$path"
    done
    for path in public/js/index.js public/favicon.ico greeting.mp3 .well-known/check; do
        expect 200 PUBLIC "$base/$path"
    done
done
expect 403 "" /old/storage/logs/laravel.log

if [[ "$FAILED" != 0 ]]; then
    exit 1
fi
echo "web root: $CHECKS requests OK"
