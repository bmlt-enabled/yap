#!/usr/bin/env bash
# Entrypoint of the rehearsal's runner image. Starts as root only to become the
# host's user, so nothing it writes to the checkout is root's, then installs
# yap's dependencies if they are missing or stale, then execs the command:
# rehearse.sh has to be the process that gets the signals.
#
# From rehearse-in-docker.sh: RUNNER_UID, RUNNER_GID, RUNNER_SRC (yap's src/)
# and RUNNER_DEPS ("composer", "composer npm" or "").
set -euo pipefail

if [[ -z "${RUNNER_READY:-}" ]]; then
    export RUNNER_READY=1
    getent passwd "$RUNNER_UID" >/dev/null || echo "rehearsal:x:$RUNNER_UID:$RUNNER_GID::$HOME:/bin/bash" >> /etc/passwd
    mkdir -p "$HOME"
    # Top level only: Docker creates both as root's.
    chown "$RUNNER_UID:$RUNNER_GID" "$HOME" "$RUNNER_SRC/node_modules"
    # The socket's group as seen in here: it differs between Docker Desktop,
    # colima and Linux.
    exec setpriv --reuid "$RUNNER_UID" --regid "$RUNNER_GID" \
        --groups "$RUNNER_GID,$(stat -c %g /var/run/docker.sock)" "$0" "$@"
fi

# An install is current while the lock file and what the package manager
# recorded as installed are the ones this script last saw. A composer install
# or build on the host in between changes the latter.
fingerprint() { cat "$@" 2>/dev/null | cksum; }
is_current() { # stamp file, files
    local stamp="$1"; shift
    [[ -f "$stamp" && "$(cat "$stamp")" == "$(fingerprint "$@")" ]]
}

for dep in ${RUNNER_DEPS:-}; do
    case "$dep" in
        composer)
            stamp="$RUNNER_SRC/vendor/.yap-rehearsal-runner"
            files=("$RUNNER_SRC/composer.lock" "$RUNNER_SRC/vendor/composer/installed.json")
            is_current "$stamp" "${files[@]}" && continue
            echo "== installing yap's Composer packages (src/vendor)"
            (cd "$RUNNER_SRC" && composer install --no-interaction --prefer-dist --no-progress)
            ;;
        npm)
            stamp="$RUNNER_SRC/node_modules/.yap-rehearsal-runner"
            files=("$RUNNER_SRC/package-lock.json" "$RUNNER_SRC/node_modules/.package-lock.json")
            is_current "$stamp" "${files[@]}" && continue
            echo "== installing yap's npm packages (the runner's own volume)"
            (cd "$RUNNER_SRC" && npm ci --no-audit --no-fund --loglevel=error)
            ;;
    esac
    fingerprint "${files[@]}" > "$stamp"
done

exec "$@"
