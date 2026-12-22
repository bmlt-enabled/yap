#!/usr/bin/env bash
# One-command release rehearsal on real Twilio (#1685). Locally and in
# .github/workflows/rehearsal.yml alike:
#
#   1. fetch the release zip (a tag, a URL or a file),
#   2. start the staging environment (docker-compose.yml: the zip on PHP 8.3 +
#      Apache, MariaDB 10.6, Mailpit, ngrok),
#   3. upgrade mode only: run System Health's one-time database upgrade, then
#      clear the copy's real contacts and credentials (sanitize.php),
#   4. run php artisan yap:rehearse against it from this checkout: the
#      calls and texts, the admin API, and last the admin UI in a browser
#      (Playwright), unless --no-admin-ui,
#   5. restore the numbers if the run was cut short (also on Ctrl-C or a
#      cancelled CI job), keeping the snapshot until a restore succeeds,
#   6. keep the report, JUnit and the staging logs (numbers, secrets redacted),
#   7. tear it all down, unless --keep.
#
# usage: docker/rehearsal/rehearse.sh [options] [-- yap:rehearse arguments]
#   --release <tag|url|zip>   what to rehearse (default: $REHEARSAL_RELEASE)
#   --upgrade <code.tar.gz> <dump.sql[.gz]>
#                             section 3: upgrade a copy of a real 4.5.3 install
#                             (local only; never give CI production data)
#   --report-dir <dir>        where results go (default: ./rehearsal-<timestamp>)
#   --no-admin-ui             leave out the admin-ui row (the Playwright spec)
#   --subfolder <path>        install yap under /<path>/ instead of the web
#                             root, as many shared hosts do (default:
#                             $REHEARSAL_SUBFOLDER, or none)
#   --keep                    leave the environment running afterwards
#   --down                    tear down what --keep left (containers, volumes
#                             and work folders), then exit
#   --restore                 put the numbers back from the snapshot an
#                             interrupted run left, then exit
#
# Secrets and numbers come from the environment, or from the file named by
# REHEARSAL_ENV_FILE (default ~/.yap-rehearsal.env). See rehearsal.env.example
# and src/docs/docs/miscellaneous/rehearsal.md.
#
# Needs PHP 8.3+, Composer packages and, for the admin-ui row, Playwright in
# src/. rehearse-in-docker.sh runs it with only Docker installed.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO_ROOT="$(cd "$HERE/../.." && pwd)"
SRC="$REPO_ROOT/src"
COMPOSE=(docker compose -f "$HERE/docker-compose.yml")
# What to tell the operator to run: rehearse-in-docker.sh when that started us.
SELF="${REHEARSAL_COMMAND:-$0}"

ENV_FILE="${REHEARSAL_ENV_FILE:-$HOME/.yap-rehearsal.env}"
if [[ -f "$ENV_FILE" ]]; then
    set -a
    # shellcheck disable=SC1090
    source "$ENV_FILE"
    set +a
fi

RELEASE="${REHEARSAL_RELEASE:-}"
UPGRADE_CODE=""
UPGRADE_DUMP=""
REPORT_DIR=""
ADMIN_UI=1
KEEP=0
DOWN=0
RESTORE=0
REHEARSE_ARGS=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --release) RELEASE="$2"; shift 2 ;;
        --upgrade) UPGRADE_CODE="$2"; UPGRADE_DUMP="$3"; shift 3 ;;
        --report-dir) REPORT_DIR="$2"; shift 2 ;;
        --no-admin-ui) ADMIN_UI=0; shift ;;
        --subfolder) REHEARSAL_SUBFOLDER="$2"; shift 2 ;;
        --keep) KEEP=1; shift ;;
        --) shift; REHEARSE_ARGS=("$@"); break ;;
        --down) DOWN=1; shift ;;
        --restore) RESTORE=1; shift ;;
        -h|--help) sed -n '2,36p' "$0"; exit 0 ;;
        *) echo "rehearse.sh: unknown option $1" >&2; exit 2 ;;
    esac
done

# The numbers' original configuration, kept outside $WORK so nothing deletes
# it until a restore has succeeded. CI sets REHEARSAL_SNAPSHOT under
# runner.temp, where the workflow's always() step can restore from it.
# rehearse-in-docker.sh passes the path it mounted, which wins over the env file.
export REHEARSAL_SNAPSHOT="${REHEARSAL_SNAPSHOT_RESOLVED:-${REHEARSAL_SNAPSHOT:-$HERE/.work/number-snapshot.json}}"
# Absolute: yap:rehearse writes it from src/, while this script checks for it
# and restores from it here. A relative path would name two different files,
# and an interrupted run would silently skip the restore.
case "$REHEARSAL_SNAPSHOT" in
    /*) ;;
    *) REHEARSAL_SNAPSHOT="$PWD/$REHEARSAL_SNAPSHOT" ;;
esac

WORK_ROOT="${RUNNER_TEMP:-$HERE/.work}"
WORK=""
# Remove what an earlier run left with --keep: the containers and volumes
# (after --upgrade, a real install's database) and the work folders (the
# release zip and, after --upgrade, the real install's dump and code). Never
# the numbers' snapshot. Compose resolves every variable docker-compose.yml
# requires even to stop it, and down needs none of their values, so they are
# stubbed: the command works in a fresh shell.
tear_down_kept() {
    REHEARSAL_RELEASE_ZIP=/dev/null REHEARSAL_ROBOT_TOKEN=- REHEARSAL_ADMIN_USERNAME=- REHEARSAL_ADMIN_PASSWORD=- \
        REHEARSAL_TWILIO_ACCOUNT_SID=- REHEARSAL_TWILIO_AUTH_TOKEN=- NGROK_AUTHTOKEN=- \
        "${COMPOSE[@]}" down -v --remove-orphans
    local kept
    for kept in "$WORK_ROOT"/yap-rehearsal.*; do
        if [[ -d "$kept" && "$kept" != "$WORK" ]]; then
            rm -rf "$kept"
            echo "rehearse.sh: removed $kept"
        fi
    done
}
if [[ "$DOWN" == "1" ]]; then
    tear_down_kept
    echo "rehearse.sh: torn down"
    exit 0
fi
# Put the numbers back from a snapshot an interrupted run left. It needs the
# Twilio credentials, which this script has read from the env file above, so
# this works from a fresh shell where `php artisan` alone would not.
if [[ "$RESTORE" == "1" ]]; then
    [[ -f "$REHEARSAL_SNAPSHOT" ]] || { echo "rehearse.sh: no snapshot at $REHEARSAL_SNAPSHOT: nothing to restore"; exit 0; }
    # shellcheck disable=SC2209 # an environment prefix, not an assignment
    (cd "$SRC" && ENVIRONMENT=test php artisan yap:rehearse --restore-numbers="$REHEARSAL_SNAPSHOT")
    exit $?
fi

[[ -n "$RELEASE" ]] || { echo "rehearse.sh: say what to rehearse: --release <tag|url|zip>" >&2; exit 2; }
# As yap reads the setting: any case, spaces around it ignored, Google by default.
REHEARSAL_GEOCODING_PROVIDER="$(printf '%s' "${REHEARSAL_GEOCODING_PROVIDER:-}" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')"
export REHEARSAL_GEOCODING_PROVIDER="${REHEARSAL_GEOCODING_PROVIDER:-google}"
# What staging cannot start or geocode without: say so before the download.
# yap:rehearse checks the rest of the settings.
required=(REHEARSAL_TWILIO_ACCOUNT_SID REHEARSAL_TWILIO_AUTH_TOKEN NGROK_AUTHTOKEN)
case "$REHEARSAL_GEOCODING_PROVIDER" in
    google) ;;
    bmlt_geo) required+=(REHEARSAL_BMLT_GEO_API_KEY) ;;
    *) echo "rehearse.sh: REHEARSAL_GEOCODING_PROVIDER must be google or bmlt_geo" >&2; exit 2 ;;
esac
missing=()
for name in "${required[@]}"; do
    [[ -n "${!name:-}" ]] || missing+=("$name")
done
if [[ ${#missing[@]} -gt 0 ]]; then
    echo "rehearse.sh: not configured, so it started nothing. Set ${missing[*]} (see rehearsal.env.example)." >&2
    exit 2
fi

# Docker on macOS (Docker Desktop, colima) only shares folders under $HOME, so
# the zip and the upgrade files are staged next to this script, not in $TMPDIR.
mkdir -p "$WORK_ROOT"
WORK="$(mktemp -d "$WORK_ROOT/yap-rehearsal.XXXXXX")"
# The admin-ui row's Playwright output goes here, so teardown deletes it even
# when a signal stops yap:rehearse before the row's own cleanup runs.
export REHEARSAL_WORK_DIR="$WORK"
# Until teardown takes over: an early exit (a mistyped --upgrade path) still
# removes what was staged, which after --upgrade includes the old config.php.
trap 'rm -rf "$WORK"' EXIT
REPORT_DIR="${REPORT_DIR:-$PWD/rehearsal-$(date +%Y%m%d-%H%M%S)}"
mkdir -p "$REPORT_DIR"
REPORT_DIR="$(cd "$REPORT_DIR" && pwd)"
if [[ -e "$REHEARSAL_SNAPSHOT" ]]; then
    echo "rehearse.sh: an earlier run left the numbers' original configuration in $REHEARSAL_SNAPSHOT." >&2
    echo "  Restore it first: $SELF --restore   (REHEARSAL_SNAPSHOT=$REHEARSAL_SNAPSHOT)" >&2
    rm -rf "$WORK"
    exit 1
fi

# --- where yap is installed -----------------------------------------------------
# A subfolder (REHEARSAL_SUBFOLDER or --subfolder, e.g. yap) puts yap under
# /yap/ of the web root, as on a shared host's existing site: every URL yap
# builds for Twilio, the mails and the texts must then carry it. The robot
# stays at /__rehearsal/, outside yap.
SUBFOLDER="${REHEARSAL_SUBFOLDER:-}"
SUBFOLDER="${SUBFOLDER#/}"
SUBFOLDER="${SUBFOLDER%/}"
# Each part starts with a letter or digit: no "..", and nothing that could be
# the robot's /__rehearsal/.
if [[ -n "$SUBFOLDER" && ! "$SUBFOLDER" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)*$ ]]; then
    echo "rehearse.sh: --subfolder takes a path like yap or helpline/yap (each part a letter or digit, then letters, digits, '.', '_' or '-'), not $SUBFOLDER" >&2
    exit 2
fi
SUB_PATH="${SUBFOLDER:+/$SUBFOLDER}"
export YAP_SUBFOLDER="$SUBFOLDER"
export YAP_REHEARSAL_CONFIG="/var/www/html$SUB_PATH/config.php"

# --- the release zip ----------------------------------------------------------
if [[ -f "$RELEASE" ]]; then
    # Not REHEARSAL_ZIP: that is the postal code the rehearsal searches.
    REHEARSAL_RELEASE_ZIP="$(cd "$(dirname "$RELEASE")" && pwd)/$(basename "$RELEASE")"
    export REHEARSAL_RELEASE_ZIP
    LABEL="$(basename "$RELEASE" .zip)"
else
    if [[ "$RELEASE" =~ ^https?:// ]]; then
        URL="$RELEASE"
        LABEL="$(basename "$RELEASE" .zip)"
    else
        URL="https://github.com/bmlt-enabled/yap/releases/download/${RELEASE}/yap-${RELEASE}.zip"
        LABEL="$RELEASE"
    fi
    echo "== downloading $URL"
    curl -fsSL "$URL" -o "$WORK/yap.zip"
    export REHEARSAL_RELEASE_ZIP="$WORK/yap.zip"
fi

# --- secrets the harness can make up ------------------------------------------
export REHEARSAL_ROBOT_TOKEN="${REHEARSAL_ROBOT_TOKEN:-$(openssl rand -hex 16)}"
export REHEARSAL_ADMIN_USERNAME="${REHEARSAL_ADMIN_USERNAME:-rehearsal-admin}"
export REHEARSAL_ADMIN_PASSWORD="${REHEARSAL_ADMIN_PASSWORD:-$(openssl rand -hex 16)}"
if [[ -n "${GITHUB_ACTIONS:-}" ]]; then
    echo "::add-mask::$REHEARSAL_ROBOT_TOKEN"
    echo "::add-mask::$REHEARSAL_ADMIN_PASSWORD"
fi

# --- section 3: a copy of a real 4.5.3 install --------------------------------
if [[ -n "$UPGRADE_CODE" ]]; then
    if [[ -n "${GITHUB_ACTIONS:-}" ]]; then
        echo "rehearse.sh: --upgrade takes production data and is for local runs only" >&2
        exit 2
    fi
    mkdir -p "$WORK/upgrade"
    cp "$UPGRADE_CODE" "$WORK/upgrade/code.tar.gz"
    case "$UPGRADE_DUMP" in
        *.gz) cp "$UPGRADE_DUMP" "$WORK/upgrade/database.sql.gz" ;;
        *) cp "$UPGRADE_DUMP" "$WORK/upgrade/database.sql" ;;
    esac
    export REHEARSAL_UPGRADE=1 REHEARSAL_UPGRADE_DIR="$WORK/upgrade"
    LABEL="$LABEL (upgrade from a 4.5.3 copy)"
fi

[[ -n "$SUBFOLDER" ]] && LABEL="$LABEL (installed under $SUB_PATH/)"

YAP_PORT="${REHEARSAL_YAP_PORT:-8080}"
# Where this script reaches the ports docker-compose.yml publishes on the
# host's loopback. rehearse-in-docker.sh sets it to host.docker.internal.
LOCAL_HOST="${REHEARSAL_HOST:-127.0.0.1}"
LOCAL_URL="http://${LOCAL_HOST}:${YAP_PORT}"
NGROK_API="http://${LOCAL_HOST}:${REHEARSAL_NGROK_API_PORT:-4040}"
MAILPIT_URL="http://${LOCAL_HOST}:${REHEARSAL_MAILPIT_PORT:-8025}"

# Keep phone numbers and every secret out of anything saved: the report
# directory is uploaded as an artifact of a public repository. The
# rehearsal's own numbers and secrets by literal replacement, longest first;
# then any other phone number.
redact() {
    perl -e '
        my @pairs;
        for my $var (qw(REHEARSAL_HELPLINE_NUMBER REHEARSAL_CALLER_NUMBER REHEARSAL_VOLUNTEER_MALE_NUMBER REHEARSAL_VOLUNTEER_FEMALE_NUMBER REHEARSAL_SECOND_CALLER_NUMBER REHEARSAL_BLOCKED_NUMBER)) {
            my $n = $ENV{$var} // ""; $n =~ s/^\+//; next if $n eq "";
            (my $label = $var) =~ s/^REHEARSAL_//;
            push @pairs, ["+$n", "[$label]"], ["%2B$n", "[$label]"], [$n, "[$label]"];
            push @pairs, [substr($n, 1), "[$label]"] if length($n) == 11 && $n =~ /^1/;
        }
        for my $var (qw(REHEARSAL_TWILIO_ACCOUNT_SID REHEARSAL_TWILIO_AUTH_TOKEN REHEARSAL_ROBOT_TOKEN REHEARSAL_ADMIN_PASSWORD
                        REHEARSAL_GOOGLE_MAPS_API_KEY REHEARSAL_BMLT_GEO_API_KEY NGROK_AUTHTOKEN REHEARSAL_BMLT_USERNAME REHEARSAL_BMLT_PASSWORD)) {
            my $s = $ENV{$var} // ""; push @pairs, [$s, "[secret]"] if length($s) >= 6;
        }
        # The reserved ngrok host (a secret in CI), with or without its scheme.
        (my $host = $ENV{NGROK_DOMAIN} // "") =~ s{^https?://|/+$}{}gi;
        push @pairs, [$host, "[staging host]"] if $host ne "";
        @pairs = sort { length($b->[0]) <=> length($a->[0]) } @pairs;
        while (my $line = <STDIN>) {
            $line =~ s/\Q$_->[0]\E/$_->[1]/g for @pairs;
            # Any other phone number (as in src/app/Rehearsal/Redactor.php).
            $line =~ s/%2B\d{8,15}(?!\w)/[other number]/gi;
            $line =~ s/(?<![\w+])\+\d{8,15}(?!\w)/[other number]/g;
            $line =~ s/(?<![\w.+])1?[2-9]\d{2}[2-9]\d{6}(?!\w)/[other number]/g;
            $line =~ s/(?<![\w+])(?:\+?1[\s.-]?)?\(?[2-9]\d{2}\)?[\s.-]\d{3}[\s.-]\d{4}(?!\w)/[other number]/g;
            print $line;
        }
    '
}

restore_numbers() {
    [[ -f "$REHEARSAL_SNAPSHOT" ]] || return 0
    echo "== restoring the numbers from $REHEARSAL_SNAPSHOT"
    # shellcheck disable=SC2209 # an environment prefix, not an assignment
    if (cd "$SRC" && ENVIRONMENT=test php artisan yap:rehearse --restore-numbers="$REHEARSAL_SNAPSHOT"); then
        rm -f "$REHEARSAL_SNAPSHOT"
    else
        echo "rehearse.sh: the numbers were NOT restored. Their original configuration is kept in $REHEARSAL_SNAPSHOT:" >&2
        echo "  $SELF --restore   (REHEARSAL_SNAPSHOT=$REHEARSAL_SNAPSHOT)" >&2
        return 1
    fi
}

teardown() {
    local status=$?
    set +e
    trap - INT TERM
    # Numbers first: a cancelled CI job gets about ten seconds after its signal.
    restore_numbers || status=1
    # Playwright's page snapshots, if the admin-ui row was cut off: even with --keep.
    rm -rf "$WORK"/yap-rehearsal-admin-ui-*
    echo "== collecting staging logs"
    "${COMPOSE[@]}" logs --no-color yap 2>&1 | redact > "$REPORT_DIR/staging-apache.log"
    "${COMPOSE[@]}" exec -T yap sh -c 'cat "/var/www/html${YAP_SUBFOLDER:+/$YAP_SUBFOLDER}"/storage/logs/*.log 2>/dev/null' | redact > "$REPORT_DIR/staging-laravel.log"
    if [[ "$KEEP" == "1" ]]; then
        echo "== left running (--keep): http://127.0.0.1:${YAP_PORT}${SUB_PATH}${PUBLIC_URL:+, and publicly at $PUBLIC_URL$SUB_PATH}"
        local kept="the release zip"
        [[ -n "$UPGRADE_CODE" ]] && kept="$kept, and the real install's database dump and code"
        echo "   $WORK keeps $kept."
        echo "   Tear it all down with: $SELF --down"
    else
        "${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1
        rm -rf "$WORK"
    fi
    exit "$status"
}
trap teardown EXIT

# Bash runs a trap only once its foreground command returns, so the long
# steps run in the background and are waited for: a signal (a cancelled or
# timed-out CI job) interrupts the wait, is passed on, and teardown restores
# the numbers before the runner kills the job.
CHILD=""
on_signal() {
    echo "rehearse.sh: interrupted; restoring the numbers" >&2
    [[ -n "$CHILD" ]] && kill -TERM "$CHILD" 2>/dev/null
    exit 130
}
trap on_signal INT TERM
in_background() {
    "$@" &
    CHILD=$!
    local rc=0
    wait "$CHILD" || rc=$?
    CHILD=""
    return "$rc"
}

# --- start the staging environment --------------------------------------------
echo "== starting the staging environment ($LABEL)"
tear_down_kept 2>/dev/null || true
# With Docker in a VM (macOS), another program on a port does not always stop
# Docker from publishing it there too, and this script would talk to the other.
for port_of in "REHEARSAL_YAP_PORT $LOCAL_URL" "REHEARSAL_MAILPIT_PORT $MAILPIT_URL" "REHEARSAL_NGROK_API_PORT $NGROK_API"; do
    if curl -s -o /dev/null --max-time 5 "${port_of#* }"; then
        echo "rehearse.sh: something else already answers on port ${port_of##*:}. Stop it, or set ${port_of%% *} to a free port." >&2
        KEEP=0 # nothing is running to keep
        exit 1
    fi
done
"${COMPOSE[@]}" up -d --build

# Upgrade mode restores and migrates a real install's database first, which
# takes longer the bigger it is. REHEARSAL_STARTUP_TIMEOUT (seconds) overrides.
STARTUP_TIMEOUT="${REHEARSAL_STARTUP_TIMEOUT:-$([[ -n "$UPGRADE_CODE" ]] && echo 1200 || echo 240)}"
echo "== waiting for the install (up to ${STARTUP_TIMEOUT}s)"
tries=$(( (STARTUP_TIMEOUT + 1) / 2 ))
for i in $(seq 1 "$tries"); do
    # grep -c reads to the end: -q would stop early and, under pipefail, the
    # cut-off log command would turn a match into a failure.
    "${COMPOSE[@]}" logs yap 2>/dev/null | grep -c "rehearsal: staging install up" >/dev/null && break
    [[ "$i" -eq "$tries" ]] && { echo "rehearse.sh: the staging install did not come up in ${STARTUP_TIMEOUT}s (REHEARSAL_STARTUP_TIMEOUT)" >&2; "${COMPOSE[@]}" logs yap | redact | tail -50; exit 1; }
    sleep 2
done

echo "== waiting for the ngrok tunnel"
PUBLIC_URL=""
for i in $(seq 1 60); do
    PUBLIC_URL="$(curl -fsS "$NGROK_API/api/tunnels" 2>/dev/null | php -r '
        $t = json_decode(stream_get_contents(STDIN), true)["tunnels"] ?? [];
        foreach ($t as $tunnel) { if (str_starts_with($tunnel["public_url"] ?? "", "https://")) { echo $tunnel["public_url"]; break; } }
    ' || true)"
    [[ -n "$PUBLIC_URL" ]] && break
    sleep 2
done
[[ -n "$PUBLIC_URL" ]] || { echo "rehearse.sh: ngrok never reported a public https URL" >&2; "${COMPOSE[@]}" logs ngrok | tail -20; exit 1; }
echo "   public URL: $PUBLIC_URL"

# The Google Maps key the install really uses: the rehearsal's, or in upgrade
# mode the old install's when none is given. Both redactors mask it. With BMLT
# Geo the install has none.
INSTALL_GOOGLE_KEY="$("${COMPOSE[@]}" exec -T yap sh -c 'php -r "include \$argv[1]; echo \$google_maps_api_key ?? \"\";" "/var/www/html${YAP_SUBFOLDER:+/$YAP_SUBFOLDER}/config.php"' 2>/dev/null || true)"
if [[ -n "$INSTALL_GOOGLE_KEY" ]]; then
    [[ -n "${GITHUB_ACTIONS:-}" ]] && echo "::add-mask::$INSTALL_GOOGLE_KEY"
    export REHEARSAL_GOOGLE_MAPS_API_KEY="$INSTALL_GOOGLE_KEY"
fi

export REHEARSAL_BASE_URL="$PUBLIC_URL$SUB_PATH"
export REHEARSAL_ADMIN_URL="$LOCAL_URL$SUB_PATH"
export REHEARSAL_ROBOT_URL="$PUBLIC_URL/__rehearsal/index.php"
export REHEARSAL_ROBOT_POLL_URL="$LOCAL_URL/__rehearsal/index.php"
export REHEARSAL_MAILPIT_URL="$MAILPIT_URL"

# --- section 3: System Health's one-time database upgrade (#1709) -------------
if [[ "${REHEARSAL_UPGRADE:-0}" == "1" ]]; then
    echo "== one-time database upgrade (System Health → Upgrade database)"
    TOKEN="$(curl -fsS -H 'Accept: application/json' -H 'Content-Type: application/json' \
        -d "$(php -r 'echo json_encode(["username" => getenv("REHEARSAL_ADMIN_USERNAME"), "password" => getenv("REHEARSAL_ADMIN_PASSWORD")]);')" \
        "$LOCAL_URL$SUB_PATH/api/v1/login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"] ?? "";')"
    [[ -n "$TOKEN" ]] || { echo "rehearse.sh: could not log in to the upgraded install" >&2; exit 1; }
    curl -fsS -X POST -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN" "$LOCAL_URL$SUB_PATH/api/v1/databaseSchema/upgrade" \
        | redact | tee "$REPORT_DIR/database-upgrade.json"
    echo
    # The copy is upgraded: now remove every real contact and credential in
    # it, before any number points here. yap:rehearse refuses to run on an
    # upgraded copy that wasn't.
    echo "== clearing the copy's contacts and credentials"
    "${COMPOSE[@]}" exec -T yap yap-rehearsal-sanitize
fi

# --- the rehearsal ------------------------------------------------------------
# The admin UI (the Playwright spec) is the admin-ui row of yap:rehearse, so
# its result is in the report and its verdict like any other row.
ADMIN_UI_ARGS=()
[[ "$ADMIN_UI" == "1" ]] || ADMIN_UI_ARGS=(--no-admin-ui)
status=0
rehearse() {
    cd "$SRC"
    # shellcheck disable=SC2209 # an environment prefix, not an assignment
    ENVIRONMENT=test exec php artisan yap:rehearse -v \
        --report-dir="$REPORT_DIR" \
        --snapshot="$REHEARSAL_SNAPSHOT" \
        --release="$LABEL" \
        "${ADMIN_UI_ARGS[@]+"${ADMIN_UI_ARGS[@]}"}" \
        "${REHEARSE_ARGS[@]+"${REHEARSE_ARGS[@]}"}"
}
in_background rehearse || status=$?

echo "== report: $REPORT_DIR/rehearsal-report.md"
exit "$status"
