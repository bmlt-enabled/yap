#!/usr/bin/env bash
# One-command release rehearsal on real Twilio (#1685). Locally and in
# .github/workflows/rehearsal.yml alike:
#
#   1. fetch the release zip (a tag, a URL or a file),
#   2. start the staging environment (docker-compose.yml: the zip on PHP 8.3 +
#      Apache, MariaDB 10.6, Mailpit, ngrok),
#   3. upgrade mode only: run System Health's one-time database upgrade,
#   4. run php artisan yap:rehearse against it from this checkout,
#   5. run the admin UI spec (Playwright) against it, unless --no-admin-ui,
#   6. keep the report, JUnit and the staging logs (phone numbers redacted),
#   7. tear it all down, unless --keep.
#
# usage: docker/rehearsal/rehearse.sh [options] [-- yap:rehearse arguments]
#   --release <tag|url|zip>   what to rehearse (default: $REHEARSAL_RELEASE)
#   --upgrade <code.tar.gz> <dump.sql[.gz]>
#                             section 3: upgrade a copy of a real 4.5.3 install
#                             (local only; never give CI production data)
#   --report-dir <dir>        where results go (default: ./rehearsal-<timestamp>)
#   --no-admin-ui             skip the Playwright admin spec
#   --keep                    leave the environment running afterwards
#
# Secrets and numbers come from the environment, or from the file named by
# REHEARSAL_ENV_FILE (default ~/.yap-rehearsal.env). See rehearsal.env.example
# and src/docs/docs/miscellaneous/rehearsal.md.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO_ROOT="$(cd "$HERE/../.." && pwd)"
SRC="$REPO_ROOT/src"
COMPOSE=(docker compose -f "$HERE/docker-compose.yml")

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
REHEARSE_ARGS=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --release) RELEASE="$2"; shift 2 ;;
        --upgrade) UPGRADE_CODE="$2"; UPGRADE_DUMP="$3"; shift 3 ;;
        --report-dir) REPORT_DIR="$2"; shift 2 ;;
        --no-admin-ui) ADMIN_UI=0; shift ;;
        --keep) KEEP=1; shift ;;
        --) shift; REHEARSE_ARGS=("$@"); break ;;
        -h|--help) sed -n '2,25p' "$0"; exit 0 ;;
        *) echo "rehearse.sh: unknown option $1" >&2; exit 2 ;;
    esac
done
[[ -n "$RELEASE" ]] || { echo "rehearse.sh: say what to rehearse: --release <tag|url|zip>" >&2; exit 2; }

# Docker on macOS (Docker Desktop, colima) only shares folders under $HOME, so
# the zip and the upgrade files are staged next to this script, not in $TMPDIR.
mkdir -p "${RUNNER_TEMP:-$HERE/.work}"
WORK="$(mktemp -d "${RUNNER_TEMP:-$HERE/.work}/yap-rehearsal.XXXXXX")"
REPORT_DIR="${REPORT_DIR:-$PWD/rehearsal-$(date +%Y%m%d-%H%M%S)}"
mkdir -p "$REPORT_DIR"
REPORT_DIR="$(cd "$REPORT_DIR" && pwd)"
export REHEARSAL_SNAPSHOT="$WORK/number-snapshot.json"

# --- the release zip ----------------------------------------------------------
if [[ -f "$RELEASE" ]]; then
    REHEARSAL_ZIP="$(cd "$(dirname "$RELEASE")" && pwd)/$(basename "$RELEASE")"
    export REHEARSAL_ZIP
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
    export REHEARSAL_ZIP="$WORK/yap.zip"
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

YAP_PORT="${REHEARSAL_YAP_PORT:-8080}"
LOCAL_URL="http://127.0.0.1:${YAP_PORT}"
NGROK_API="http://127.0.0.1:${REHEARSAL_NGROK_API_PORT:-4040}"

# Keep the rehearsal's own numbers out of anything saved.
redact() {
    local sed_args=() var number
    for var in REHEARSAL_HELPLINE_NUMBER REHEARSAL_CALLER_NUMBER REHEARSAL_VOLUNTEER_MALE_NUMBER REHEARSAL_VOLUNTEER_FEMALE_NUMBER; do
        number="${!var:-}"
        [[ -n "$number" ]] || continue
        number="${number#+}"
        sed_args+=(-e "s/+\{0,1\}${number}/[${var#REHEARSAL_}]/g")
        [[ ${#number} -eq 11 && "$number" == 1* ]] && sed_args+=(-e "s/${number:1}/[${var#REHEARSAL_}]/g")
    done
    for var in REHEARSAL_TWILIO_ACCOUNT_SID REHEARSAL_TWILIO_AUTH_TOKEN REHEARSAL_ROBOT_TOKEN REHEARSAL_ADMIN_PASSWORD; do
        [[ -n "${!var:-}" ]] && sed_args+=(-e "s/${!var}/[secret]/g")
    done
    if [[ ${#sed_args[@]} -gt 0 ]]; then sed "${sed_args[@]}"; else cat; fi
}

teardown() {
    local status=$?
    set +e
    echo "== collecting staging logs"
    "${COMPOSE[@]}" logs --no-color yap 2>&1 | redact > "$REPORT_DIR/staging-apache.log"
    "${COMPOSE[@]}" exec -T yap sh -c 'cat storage/logs/*.log 2>/dev/null' | redact > "$REPORT_DIR/staging-laravel.log"
    # A run killed before yap:rehearse restored the numbers leaves its snapshot.
    if [[ -f "$REHEARSAL_SNAPSHOT" ]]; then
        echo "== restoring the numbers from the snapshot"
        (cd "$SRC" && ENVIRONMENT=test php artisan yap:rehearse --restore-numbers="$REHEARSAL_SNAPSHOT") || \
            echo "rehearse.sh: restore the numbers by hand from $REHEARSAL_SNAPSHOT" >&2
    fi
    if [[ "$KEEP" == "1" ]]; then
        echo "== left running (--keep): $LOCAL_URL, tear down with: ${COMPOSE[*]} down -v"
    else
        "${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1
        rm -rf "$WORK"
    fi
    exit "$status"
}
trap teardown EXIT

# --- start the staging environment --------------------------------------------
echo "== starting the staging environment ($LABEL)"
"${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
"${COMPOSE[@]}" up -d --build

echo "== waiting for the install"
for i in $(seq 1 120); do
    "${COMPOSE[@]}" logs yap 2>/dev/null | grep -q "rehearsal: staging install up" && break
    [[ "$i" -eq 120 ]] && { echo "rehearse.sh: the staging install did not come up" >&2; "${COMPOSE[@]}" logs yap | redact | tail -50; exit 1; }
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

export REHEARSAL_BASE_URL="$PUBLIC_URL"
export REHEARSAL_ADMIN_URL="$LOCAL_URL"
export REHEARSAL_ROBOT_URL="$PUBLIC_URL/__rehearsal/index.php"
export REHEARSAL_ROBOT_POLL_URL="$LOCAL_URL/__rehearsal/index.php"
export REHEARSAL_MAILPIT_URL="http://127.0.0.1:${REHEARSAL_MAILPIT_PORT:-8025}"

# --- section 3: System Health's one-time database upgrade (#1709) -------------
if [[ "${REHEARSAL_UPGRADE:-0}" == "1" ]]; then
    echo "== one-time database upgrade (System Health → Upgrade database)"
    TOKEN="$(curl -fsS -H 'Accept: application/json' -H 'Content-Type: application/json' \
        -d "$(php -r 'echo json_encode(["username" => getenv("REHEARSAL_ADMIN_USERNAME"), "password" => getenv("REHEARSAL_ADMIN_PASSWORD")]);')" \
        "$LOCAL_URL/api/v1/login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"] ?? "";')"
    [[ -n "$TOKEN" ]] || { echo "rehearse.sh: could not log in to the upgraded install" >&2; exit 1; }
    curl -fsS -X POST -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN" "$LOCAL_URL/api/v1/databaseSchema/upgrade" \
        | tee "$REPORT_DIR/database-upgrade.json"
    echo
fi

# --- the rehearsal ------------------------------------------------------------
status=0
(
    cd "$SRC"
    ENVIRONMENT=test php artisan yap:rehearse -v \
        --report-dir="$REPORT_DIR" \
        --snapshot="$REHEARSAL_SNAPSHOT" \
        --release="$LABEL" \
        "${REHEARSE_ARGS[@]+"${REHEARSE_ARGS[@]}"}"
) || status=$?

# --- the admin UI, in a browser -----------------------------------------------
if [[ "$ADMIN_UI" == "1" ]]; then
    if [[ -d "$SRC/node_modules/@playwright/test" ]]; then
        echo "== admin UI (Playwright)"
        (
            cd "$SRC"
            BASE_URL="$LOCAL_URL" PLAYWRIGHT_JUNIT_OUTPUT_FILE="$REPORT_DIR/admin-ui-junit.xml" \
                npx playwright test -c playwright.rehearsal.config.js --output="$REPORT_DIR/admin-ui"
        ) || status=1
    else
        echo "== admin UI skipped: run npm ci in src/ (and npx playwright install chromium) to include it"
    fi
fi

echo "== report: $REPORT_DIR/rehearsal-report.md"
exit "$status"
