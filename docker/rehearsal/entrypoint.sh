#!/bin/sh
# Boots the yap:rehearse staging install (#1685).
#
# Fresh mode (default): unpack /release/yap.zip into the document root, write
# config.php from the environment, let the first request run the migrations
# (as on shared hosting, where there is no artisan), then add the rehearsal's
# admin user the way the docs say to bootstrap one.
#
# Upgrade mode (REHEARSAL_UPGRADE=1, section 3 of #1685): /upgrade/code.tar.gz
# is a 4.5.3 install and /upgrade/database.sql(.gz) its database dump. Following
# the upgrade guide, the dump is restored, the new release goes into a fresh
# folder, and the 4.5.3 config.php is copied over (with everything that leaves
# the box pointed at the rehearsal's own systems, see write-config.php). The
# first request then upgrades the schema.
set -eu

DOCROOT=/var/www/html
# yap's own folder: the web root, or a subfolder of it (YAP_SUBFOLDER, e.g.
# yap), the way many shared hosts install it next to an existing site.
YAP_DIR="$DOCROOT${YAP_SUBFOLDER:+/$YAP_SUBFOLDER}"
YAP_PATH="${YAP_SUBFOLDER:+/$YAP_SUBFOLDER}"
# sanitize.php finds config.php here (docker-compose.yml sets the same path,
# for rehearse.sh's own exec of it).
export YAP_REHEARSAL_CONFIG="$YAP_DIR/config.php"
export YAP_REHEARSAL_ROBOT_DIR="${YAP_REHEARSAL_ROBOT_DIR:-/var/tmp/yap-rehearsal-robot}"
mkdir -p "$YAP_REHEARSAL_ROBOT_DIR" && chown www-data:www-data "$YAP_REHEARSAL_ROBOT_DIR"

# The install gets only the selected geocoding provider's key, so a rehearsal of
# BMLT Geo also proves yap needs no Google key. yap reads both from its
# environment too, where they win over config.php.
case "${YAP_SETTING_GEOCODING_PROVIDER:-google}" in
    bmlt_geo) unset GOOGLE_MAPS_API_KEY ;;
    *) unset BMLT_GEO_API_KEY ;;
esac

# The container's MariaDB has no TLS; the Debian client insists on it unless told.
mysql_cli() {
    mysql --skip-ssl --host="$MYSQL_HOSTNAME" --port="${MYSQL_PORT:-3306}" --user="$MYSQL_USERNAME" --password="$MYSQL_PASSWORD" "$@"
}

echo "rehearsal: waiting for the database"
for i in $(seq 1 60); do
    mysql_cli -e 'select 1' "$MYSQL_DATABASE" >/dev/null 2>&1 && break
    [ "$i" -eq 60 ] && { echo "rehearsal: database never came up" >&2; exit 1; }
    sleep 2
done

if [ ! -f "$YAP_DIR/index.php" ]; then
    [ -f /release/yap.zip ] || { echo "rehearsal: mount the release zip at /release/yap.zip" >&2; exit 1; }
    work=$(mktemp -d)
    unzip -q /release/yap.zip -d "$work"
    package=$(find "$work" -mindepth 1 -maxdepth 1 -type d | head -n 1)
    mkdir -p "$YAP_DIR"
    cp -a "$package"/. "$YAP_DIR"/
    rm -rf "$work"
    echo "rehearsal: installed $(basename "$package") from the release zip in ${YAP_PATH:-the web root}"

    if [ "${REHEARSAL_UPGRADE:-0}" = "1" ]; then
        old=$(mktemp -d)
        tar -xzf /upgrade/code.tar.gz -C "$old"
        old_config=$(find "$old" -maxdepth 3 -name config.php | head -n 1)
        [ -n "$old_config" ] || { echo "rehearsal: no config.php in /upgrade/code.tar.gz" >&2; exit 1; }
        dump=$(ls /upgrade/database.sql.gz /upgrade/database.sql 2>/dev/null | head -n 1)
        [ -n "$dump" ] || { echo "rehearsal: mount the 4.5.3 dump at /upgrade/database.sql(.gz)" >&2; exit 1; }
        echo "rehearsal: restoring the 4.5.3 database from $(basename "$dump")"
        # MySQL 8 writes utf8mb4_0900_ai_ci, which MariaDB before 11.4 doesn't
        # know: rewrite it to utf8mb4_unicode_ci, as tests/Upgrade/restore-fixture.sh
        # does (and what yap's config/database.php uses anyway).
        case "$dump" in
            *.gz) gunzip -c "$dump" ;;
            *) cat "$dump" ;;
        esac | sed -e 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' | mysql_cli --default-character-set=utf8mb4 "$MYSQL_DATABASE"
        # Before Apache serves anything (ngrok makes it public): no real
        # account can sign in. The rest is cleared once the copy is upgraded.
        yap-rehearsal-sanitize --credentials
        YAP_REHEARSAL_CONFIG_RESET_FILE="$YAP_REHEARSAL_ROBOT_DIR/config-reset.json" \
            php /usr/local/bin/yap-rehearsal-write-config.php "$YAP_DIR/config.php" "$old_config"
        rm -rf "$old"
    else
        php /usr/local/bin/yap-rehearsal-write-config.php "$YAP_DIR/config.php"
    fi
    chown -R www-data:www-data "$DOCROOT"
fi

apache2-foreground &
apache=$!
trap 'kill -TERM "$apache" 2>/dev/null' TERM INT

# The first request runs the pending migrations (DatabaseMigrations
# middleware). How that went is part of the rehearsal: install.json is served
# by the robot (action=install) and reported as the "install" row.
# The row is about the FIRST request yap served: a 500 that a later request
# gets past is still a failed install. 000 (Apache not listening yet) is not
# a request and is waited out.
first_status=""
last_status=""
for i in $(seq 1 30); do
    last_status=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$YAP_PATH/ping" || true)
    [ -z "$first_status" ] && [ "$last_status" != "000" ] && first_status="$last_status"
    [ "$last_status" = "200" ] && break
    sleep 1
done
first_status="${first_status:-000}"
install_ok=true
detail="the first request returned HTTP ${first_status} and the schema was created${YAP_PATH:+ (installed under $YAP_PATH/)}"
workaround=""
if [ "$first_status" != "200" ]; then
    install_ok=false
    error=$(grep -o 'production\.[A-Z]*: [^{]*' "$YAP_DIR/storage/logs/laravel.log" 2>/dev/null | head -n 1 || true)
    if [ "$last_status" = "200" ]; then
        detail="the first request returned HTTP ${first_status} (a later one returned 200): ${error:-see storage/logs/laravel.log}"
    elif [ "$first_status" = "000" ]; then
        detail="Apache never answered"
    else
        detail="every request returned HTTP ${last_status}: ${error:-see storage/logs/laravel.log}"
    fi
    # A fresh install on an empty database has no migrations table yet, and
    # nothing creates it without artisan. Create it the way `artisan
    # migrate:install` would, so the rest of the rehearsal can still run; the
    # install row stays failed.
    if ! mysql_cli -N -e "select 1 from migrations_v2 limit 1" "$MYSQL_DATABASE" >/dev/null 2>&1; then
        mysql_cli "$MYSQL_DATABASE" -e "CREATE TABLE migrations_v2 (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, migration varchar(255) NOT NULL, batch int NOT NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        workaround="the harness created the empty migrations_v2 table (artisan migrate:install) so the other rows could run"
        for i in $(seq 1 30); do
            [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$YAP_PATH/ping" || true)" = "200" ] && break
            sleep 1
        done
    fi
fi
echo "rehearsal: first request: $detail${workaround:+; $workaround}"
# reset_settings: the old config.php's call-flow settings write-config.php
# put back to yap's defaults (upgrade mode), for the report.
php -r '
    $reset = is_file($argv[5]) ? (json_decode((string) file_get_contents($argv[5]), true) ?: []) : [];
    echo json_encode(["ok" => $argv[1] === "true", "mode" => $argv[2], "detail" => $argv[3], "workaround" => $argv[4], "reset_settings" => $reset], JSON_UNESCAPED_SLASHES);
' "$install_ok" "$( [ "${REHEARSAL_UPGRADE:-0}" = "1" ] && echo upgrade || echo fresh )" "$detail" "$workaround" "$YAP_REHEARSAL_ROBOT_DIR/config-reset.json" \
    > "$YAP_REHEARSAL_ROBOT_DIR/install.json"
chown www-data:www-data "$YAP_REHEARSAL_ROBOT_DIR/install.json"

for i in $(seq 1 60); do
    mysql_cli -N -e "select 1 from users limit 1" "$MYSQL_DATABASE" >/dev/null 2>&1 && break
    sleep 1
done

# The rehearsal admin, bootstrapped as docs/docs/general/users.md says. The
# SHA2 hash is re-hashed with bcrypt at the first login.
if [ -n "${REHEARSAL_ADMIN_USERNAME:-}" ] && [ -n "${REHEARSAL_ADMIN_PASSWORD:-}" ]; then
    mysql_cli "$MYSQL_DATABASE" <<SQL
SET @username = '$(printf '%s' "$REHEARSAL_ADMIN_USERNAME" | sed "s/'/''/g")';
SET @password = '$(printf '%s' "$REHEARSAL_ADMIN_PASSWORD" | sed "s/'/''/g")';
DELETE FROM users WHERE username = @username;
INSERT INTO users (name, username, password, permissions, is_admin) VALUES ('Rehearsal admin', @username, SHA2(@password, 256), 0, 1);
SQL
    echo "rehearsal: admin user ready"
fi
echo "rehearsal: staging install up"

wait "$apache"
