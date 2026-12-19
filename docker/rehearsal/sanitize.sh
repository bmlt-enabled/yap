#!/bin/sh
# Upgrade rehearsal (section 3 of #1685) only: once the release has upgraded
# the copy of a real install's database, remove everything in it that could
# reach a real person or account before any rehearsal call is placed:
#
#   config                  every service body's call handling, volunteers,
#                           groups and setting overrides (per-service-body
#                           Twilio credentials, fallback numbers, contacts)
#   records, records_events real callers' numbers; dialback looks a PIN up
#                           here and rings that caller back
#   conference_participants, cache_records_conference_participants,
#   chat_sessions, alerts   the same kind of contact data
#
# The tables stay, upgraded; only their rows go. The rehearsal then seeds the
# one service body it uses. Records that this ran in install.json, which
# yap:rehearse checks before it changes any number.
set -eu

mysql_cli() {
    mysql --skip-ssl --host="$MYSQL_HOSTNAME" --port="${MYSQL_PORT:-3306}" \
        --user="$MYSQL_USERNAME" --password="$MYSQL_PASSWORD" "$@"
}

# A table this release doesn't have is skipped; any other error (the
# database unreachable, a refused query) stops here, before install.json says
# the copy was cleared.
for table in config records records_events conference_participants cache_records_conference_participants chat_sessions alerts; do
    exists=$(mysql_cli -N -e "select count(*) from information_schema.tables where table_schema = database() and table_name = '$table'" "$MYSQL_DATABASE")
    if [ "$exists" = "1" ]; then
        mysql_cli "$MYSQL_DATABASE" -e "DELETE FROM \`$table\`"
        echo "rehearsal: cleared $table"
    else
        echo "rehearsal: no $table table"
    fi
done

install="${YAP_REHEARSAL_ROBOT_DIR:-/var/tmp/yap-rehearsal-robot}/install.json"
php -r '
    $file = $argv[1];
    $install = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $install["sanitized"] = true;
    file_put_contents($file, json_encode($install, JSON_UNESCAPED_SLASHES));
' "$install"
chown www-data:www-data "$install"
echo "rehearsal: the upgraded copy holds no real contacts or credentials"
