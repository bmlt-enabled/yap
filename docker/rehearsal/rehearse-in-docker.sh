#!/usr/bin/env bash
# rehearse.sh with nothing installed but Docker: the same script, run in a
# container that has the PHP, Composer, Node, Playwright and Docker CLI it
# needs (runner/Dockerfile). Staging and everything else under test runs in the
# same containers either way; only the driver moves.
#
# usage: docker/rehearsal/rehearse-in-docker.sh [rehearse.sh options]
#        docker/rehearsal/rehearse-in-docker.sh --exec <command> [arguments]
#                             run a command in the runner instead, in src/, for
#                             example --exec php artisan yap:rehearse --list
#
# The daemon is the one of the docker command's current context (DOCKER_CONTEXT
# picks another). It must share the checkout, and any file or folder given.
# See src/docs/docs/miscellaneous/rehearsal.md.
#
# Runs on macOS's bash 3.2: no associative arrays, no bare "${empty[@]}".
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd -P)"
REPO_ROOT="$(cd "$HERE/../.." && pwd -P)"
SRC="$REPO_ROOT/src"
CWD="$(pwd -P)"

die() { echo "rehearse-in-docker.sh: $*" >&2; exit 2; }

case "${1:-}" in
    -h|--help)
        sed -n '2,13p' "$0"
        echo
        exec "$HERE/rehearse.sh" --help
        ;;
esac
command -v docker >/dev/null || die "docker is not installed"
docker version >/dev/null || die "cannot reach Docker (context $(docker context show))"
# Its socket is elsewhere, and in its containers the host user's files belong to
# root, which the runner deliberately is not.
case "$(docker info --format '{{.SecurityOptions}}')" in
    *name=rootless*) die "rootless Docker (context $(docker context show)) is not supported: use a regular daemon, or rehearse.sh" ;;
esac

ENV_FILE="${REHEARSAL_ENV_FILE:-$HOME/.yap-rehearsal.env}"
# What rehearse.sh will see for a setting: the env file wins over the shell.
setting() {
    (
        set +eu
        # shellcheck disable=SC1090
        [[ -f "$ENV_FILE" ]] && source "$ENV_FILE" >/dev/null 2>&1
        printf '%s' "${!1-}"
    )
}

# --- mounts: everything at its own path, so a path means the same to this
# script, to rehearse.sh and to the daemon that starts staging -----------------
MOUNTS=(--mount "type=bind,src=$REPO_ROOT,dst=$REPO_ROOT")
MOUNTED=$'\n'
EXPECT=("$HERE/rehearse.sh") # files the container must see
PROBES=()
# Where a path really leads: no "..", no symlinks. Only that can tell whether it
# is in the checkout, and it means the same in the container, where the folders
# and links the path was written with may not exist. Its folder must exist.
resolve() {
    local path="$1" link
    while [[ -L "$path" ]]; do
        link="$(readlink "$path")"
        case "$link" in /*) path="$link" ;; *) path="$(dirname "$path")/$link" ;; esac
    done
    if [[ -d "$path" ]]; then
        REPLY="$(cd "$path" && pwd -P)"
    else
        REPLY="$(cd "$(dirname "$path")" && pwd -P)"
        REPLY="${REPLY%/}/$(basename "$path")"
    fi
}
mount_at_own_path() { # resolved path, "" or ",readonly"
    case "$1/" in "$REPO_ROOT"/*) return 0 ;; esac
    case "$MOUNTED" in *$'\n'"$1"$'\n'*) return 0 ;; esac
    MOUNTS+=(--mount "type=bind,src=$1,dst=$1$2")
    MOUNTED="$MOUNTED$1"$'\n'
}
use_file() {
    resolve "$1"
    mount_at_own_path "$REPLY" ,readonly
    EXPECT+=("$REPLY")
}
# A folder the rehearsal writes to: prove that the container's is this one, with
# a file only this one has. Otherwise the report, or worse the only copy of the
# numbers' configuration, would end up inside Docker's VM or the container.
use_dir() {
    mkdir -p "$1"
    resolve "$1"
    mount_at_own_path "$REPLY" ""
    local probe
    probe="$(mktemp "$REPLY/.yap-rehearsal-probe.XXXXXX")"
    PROBES+=("$probe")
    EXPECT+=("$probe")
}
remove_probes() { [[ ${#PROBES[@]} -eq 0 ]] || rm -f "${PROBES[@]}"; }
trap remove_probes EXIT

# --- the command --------------------------------------------------------------
DEPS="composer npm"
SNAPSHOT_ENV=()
WORKDIR="$CWD"
if [[ "${1:-}" == "--exec" ]]; then
    shift
    [[ $# -gt 0 ]] || die "--exec needs a command"
    WORKDIR="$SRC"
    COMMAND=("$@")
else
    MODE=run
    RELEASE=""
    REPORT_DIR=""
    COMMAND=("$HERE/rehearse.sh")
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --release)
                [[ $# -ge 2 ]] || die "--release needs a tag, a URL or a zip"
                RELEASE="$2"; shift 2 ;;
            --report-dir)
                [[ $# -ge 2 ]] || die "--report-dir needs a folder"
                REPORT_DIR="$2"; shift 2 ;;
            --upgrade)
                [[ $# -ge 3 ]] || die "--upgrade needs the code and the dump"
                [[ -f "$2" ]] || die "no such file: $2"
                [[ -f "$3" ]] || die "no such file: $3"
                use_file "$2"; COMMAND+=(--upgrade "$REPLY")
                use_file "$3"; COMMAND+=("$REPLY")
                shift 3 ;;
            --down) MODE=down; COMMAND+=("$1"); shift ;;
            --restore) MODE=restore; COMMAND+=("$1"); shift ;;
            --no-admin-ui) DEPS="composer"; COMMAND+=("$1"); shift ;;
            --) break ;;
            *) COMMAND+=("$1"); shift ;;
        esac
    done
    case "$MODE" in
        down) DEPS="" ;;
        restore) DEPS="composer" ;;
        run)
            [[ -n "$RELEASE" ]] || RELEASE="$(setting REHEARSAL_RELEASE)"
            [[ -n "$RELEASE" ]] || die "say what to rehearse: --release <tag|url|zip>"
            if [[ -f "$RELEASE" ]]; then use_file "$RELEASE"; RELEASE="$REPLY"; fi
            use_dir "${REPORT_DIR:-$CWD/rehearsal-$(date +%Y%m%d-%H%M%S)}"
            COMMAND+=(--release "$RELEASE" --report-dir "$REPLY")
            ;;
    esac
    COMMAND+=("$@") # -- and the yap:rehearse arguments
    SNAPSHOT="$(setting REHEARSAL_SNAPSHOT)"
    if [[ -n "$SNAPSHOT" && "$MODE" != "down" ]]; then
        use_dir "$(dirname "$SNAPSHOT")"
        # Wins over the env file, which rehearse.sh reads again.
        SNAPSHOT_ENV=(-e "REHEARSAL_SNAPSHOT_RESOLVED=$REPLY/$(basename "$SNAPSHOT")")
    fi
fi

# --- settings: the shell's by name, so no value is on a command line; the env
# file as a read-only mount ----------------------------------------------------
ENVS=(${SNAPSHOT_ENV[@]+"${SNAPSHOT_ENV[@]}"})
for name in $(compgen -e); do
    case "$name" in REHEARSAL_ENV_FILE | REHEARSAL_SNAPSHOT_RESOLVED) ;; REHEARSAL_*|NGROK_*) ENVS+=(-e "$name") ;; esac
done
if [[ -f "$ENV_FILE" ]]; then
    resolve "$ENV_FILE"
    MOUNTS+=(--mount "type=bind,src=$REPLY,dst=/run/yap-rehearsal.env,readonly")
    EXPECT+=(/run/yap-rehearsal.env)
fi
ENVS+=(-e REHEARSAL_ENV_FILE=/run/yap-rehearsal.env -e "REHEARSAL_COMMAND=$0")
# $HOME as on the host: the env file may use it in a path.
ENVS+=(-e "HOME=$HOME" -e "RUNNER_UID=$(id -u)" -e "RUNNER_GID=$(id -g)" -e "RUNNER_SRC=$SRC" -e "RUNNER_DEPS=$DEPS")
# The host's time zone: the browser of the admin-ui row follows it. UTC when
# /etc/localtime is missing or a plain copy, where readlink fails.
ZONE="${TZ:-$(readlink /etc/localtime 2>/dev/null | sed -n 's|.*/zoneinfo/||p' || true)}"
ENVS+=(-e "TZ=${ZONE:-UTC}")

# Staging's ports are published on the host's loopback. On Linux the container
# shares it; elsewhere the daemon is in a VM and host.docker.internal leads there.
if [[ "$(uname -s)" == "Linux" && "$(docker info --format '{{.OperatingSystem}}')" != "Docker Desktop" ]]; then
    NETWORK=(--network host -e "REHEARSAL_HOST=${REHEARSAL_HOST:-127.0.0.1}")
else
    NETWORK=(--add-host host.docker.internal:host-gateway -e "REHEARSAL_HOST=${REHEARSAL_HOST:-host.docker.internal}")
fi

# --- the image, tagged by what it is built from, so it is rebuilt when that
# changes and otherwise needs no registry (--restore must work without one) ----
PLAYWRIGHT_VERSION="$(awk -F'"' '/"node_modules\/@playwright\/test": \{/ { found = 1 } found && $2 == "version" { print $4; exit }' "$SRC/package-lock.json")"
[[ -n "$PLAYWRIGHT_VERSION" ]] || die "no @playwright/test in src/package-lock.json"
IMAGE="yap-rehearsal-runner:$( (cat "$HERE/runner/Dockerfile" "$HERE/runner/entrypoint.sh"; echo "$PLAYWRIGHT_VERSION") | cksum | cut -d' ' -f1)"
HAVE_IMAGE=0
if docker image inspect "$IMAGE" >/dev/null 2>&1; then HAVE_IMAGE=1; fi

# --- can this daemon see the files? Asked before the long build ---------------
PROBE_IMAGE="$IMAGE"
[[ "$HAVE_IMAGE" == "1" ]] || PROBE_IMAGE="busybox:1.37"
docker image inspect "$PROBE_IMAGE" >/dev/null 2>&1 || docker pull -q "$PROBE_IMAGE" >/dev/null
# shellcheck disable=SC2016 # expanded in the container
if ! missing="$(docker run --rm --entrypoint sh "${MOUNTS[@]}" "$PROBE_IMAGE" \
    -c 'for f; do [ -f "$f" ] || { echo "it does not see $f"; exit 1; }; done' sh "${EXPECT[@]}" 2>&1)"; then
    echo "$missing" >&2
    die "Docker (context $(docker context show)) does not share a folder this needs with its containers.
  Share it in Docker's settings, move the file under a shared folder (usually your home folder), or
  use another context: DOCKER_CONTEXT=<name> $0 ...   (docker context ls)"
fi
remove_probes
trap - EXIT

if [[ "$HAVE_IMAGE" == "0" ]]; then
    echo "== building the runner image ($IMAGE; the first time takes a few minutes)"
    docker build -t "$IMAGE" --build-arg "PLAYWRIGHT_VERSION=$PLAYWRIGHT_VERSION" "$HERE/runner"
fi

# Linux's node_modules in a volume over the host's, which may be a Mac's.
mkdir -p "$SRC/node_modules"
MODULES="yap-rehearsal-node-modules-$(printf '%s' "$REPO_ROOT" | cksum | cut -d' ' -f1)"

TTY=()
if [[ -t 0 && -t 1 ]]; then TTY=(-it); fi

# exec and --init: Ctrl-C and kill reach rehearse.sh, whose traps restore the
# numbers; docker stop waits for that too. One name: two rehearsals would fight
# over the same numbers.
exec docker run --rm --init --name yap-rehearsal-runner --stop-timeout 120 --shm-size 1g \
    ${TTY[@]+"${TTY[@]}"} \
    "${MOUNTS[@]}" \
    --mount "type=volume,src=$MODULES,dst=$SRC/node_modules" \
    --mount type=bind,src=/var/run/docker.sock,dst=/var/run/docker.sock \
    "${NETWORK[@]}" "${ENVS[@]}" \
    -w "$WORKDIR" \
    "$IMAGE" "${COMMAND[@]}"
