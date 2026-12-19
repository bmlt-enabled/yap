#!/bin/sh
# Upgrade rehearsal (section 3 of #1685) only: remove everything in the copy
# of a real install's database that could reach a real person or let a real
# account in, before any rehearsal call is placed.
#
# usage: yap-rehearsal-sanitize [--credentials]
#
# --credentials: only lock the real accounts out. entrypoint.sh runs this
# right after restoring the dump, before Apache serves anything (ngrok starts
# with the install, so the copy is public from its first request):
#
#   users                   every real account keeps its row (the upgrade
#                           migrates real rows), but its password becomes the
#                           hash of a random value nobody knows. The rehearsal
#                           admin (REHEARSAL_ADMIN_USERNAME) is kept.
#   personal_access_tokens  API tokens of anyone but the rehearsal admin
#   sessions                dialback PINs, each leading to a real caller's
#                           call (not sign-ins: staging keeps its web sessions
#                           in files, in a folder of its own)
#
# With no option, after the release has upgraded the copy: the above again,
# then the rows of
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

# Sets $found to 1 when this release has table $1. Called as a plain
# statement, never in an if, so set -e still applies inside: a table that
# doesn't exist is skipped, but any other error (the database unreachable, a
# refused query) stops here, before install.json says the copy was cleared.
find_table() {
    found=$(mysql_cli -N -e "select count(*) from information_schema.tables where table_schema = database() and table_name = '$1'" "$MYSQL_DATABASE")
}

admin=$(printf '%s' "${REHEARSAL_ADMIN_USERNAME:-}" | sed "s/'/''/g")

find_table users
if [ "$found" = 1 ]; then
    mysql_cli "$MYSQL_DATABASE" -e "UPDATE users SET password = SHA2(UUID(), 256) WHERE username <> '$admin'"
    echo "rehearsal: locked out every real account (password replaced with an unknown one)"
fi
find_table personal_access_tokens
if [ "$found" = 1 ]; then
    mysql_cli "$MYSQL_DATABASE" -e "DELETE FROM personal_access_tokens WHERE tokenable_id NOT IN (SELECT id FROM users WHERE username = '$admin')"
    echo "rehearsal: removed every real API token"
fi
find_table sessions
if [ "$found" = 1 ]; then
    mysql_cli "$MYSQL_DATABASE" -e "DELETE FROM sessions"
    echo "rehearsal: cleared the dialback PINs (sessions)"
fi

[ "${1:-}" = "--credentials" ] && exit 0

for table in config records records_events conference_participants cache_records_conference_participants chat_sessions alerts; do
    find_table "$table"
    if [ "$found" = 1 ]; then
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
echo "rehearsal: the upgraded copy holds no real contacts, and no real account can sign in"
