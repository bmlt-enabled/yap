#!/usr/bin/env bash
# Checks what rehearse-in-docker.sh would run, with a docker that only records
# its arguments: every path outside the checkout must be mounted, however it is
# written. One that isn't exists only in a container that is deleted at the end,
# and with it the report or the only copy of the numbers' configuration.
#
# Works on a copy of the scripts in a temporary folder, which it deletes.
set -euo pipefail

REAL="$(cd "$(dirname "$0")/../../.." && pwd -P)"
# On its own line, so that set -e stops here if it fails: the trap deletes it.
SCRATCH="$(mktemp -d "${TMPDIR:-/tmp}/yap-wrapper-test.XXXXXX")"
[[ -d "$SCRATCH" && "$SCRATCH" == */yap-wrapper-test.* ]] || exit 1
trap 'rm -rf "$SCRATCH"' EXIT
T="$(cd "$SCRATCH" && pwd -P)"
REPO="$T/repo"
mkdir -p "$REPO/docker" "$REPO/src" "$T/bin" "$T/home" "$T/elsewhere"
cp -R "$REAL/docker/rehearsal" "$REPO/docker/rehearsal"
cp "$REAL/src/package-lock.json" "$REPO/src/"
touch "$T/yap.zip" "$T/code.tar.gz" "$T/dump.sql"
ln -s "$T/elsewhere" "$REPO/link-out"
ln -s "$REPO/docker" "$T/link-in"

cat > "$T/bin/docker" <<'STUB'
#!/usr/bin/env bash
case "$1 $*" in
    "info "*SecurityOptions*) echo "[${STUB_SECURITY:-}]" ;;
    "run "*) printf '%s\n' "$@" > "$STUB_LOG" ;; # the probe, then the runner
esac
STUB
# A host whose /etc/localtime is not a symlink, when STUB_NO_LOCALTIME is set.
cat > "$T/bin/readlink" <<'STUB'
#!/usr/bin/env bash
[[ -n "${STUB_NO_LOCALTIME:-}" && "$1" == /etc/localtime ]] && exit 1
exec /usr/bin/readlink "$@"
STUB
chmod +x "$T/bin/docker" "$T/bin/readlink"

failed=0
run() { # in the copy's root: environment assignments, --, arguments
    local envs=()
    while [[ "$1" != "--" ]]; do envs+=("$1"); shift; done
    shift
    rm -f "$T/log"
    CASE="${envs[*]+"${envs[*]} "}$*"
    STATUS=0
    (
        cd "$REPO"
        env -u TZ -u REHEARSAL_SNAPSHOT -u REHEARSAL_RELEASE PATH="$T/bin:$PATH" HOME="$T/home" STUB_LOG="$T/log" \
            REHEARSAL_ENV_FILE="$T/rehearsal.env" ${envs[@]+"${envs[@]}"} \
            docker/rehearsal/rehearse-in-docker.sh "$@"
    ) > "$T/out" 2>&1 || STATUS=$?
}
check() { # description, 0 if it held
    if [[ "$2" == "0" ]]; then
        echo "ok   $CASE: $1"
    else
        echo "FAIL $CASE: $1"
        sed 's/^/       /' "$T/out"
        failed=1
    fi
}
passes() { local rc=0; grep -qxF -- "$1" "$T/log" 2>/dev/null || rc=1; check "passes ${1//"$T"/<tmp>}" "$rc"; }
mounts() { passes "type=bind,src=$1,dst=$1${2:-}"; }
mounts_only_checkout() { # and the Docker socket
    local rc=0
    [[ "$(grep -c '^type=bind' "$T/log" 2>/dev/null)" == "2" ]] || rc=1
    check "mounts only the checkout" "$rc"
}

run -- --release tag --report-dir ../reports
mounts "$T/reports"; passes "$T/reports"
run -- --release tag --report-dir "$T/reports"
mounts "$T/reports"
run -- --release tag --report-dir link-out/reports
mounts "$T/elsewhere/reports"; passes "$T/elsewhere/reports"
run -- --release tag --report-dir docker/../reports
mounts_only_checkout; passes "$REPO/reports"
run -- --release tag --report-dir ../link-in/reports
mounts_only_checkout; passes "$REPO/docker/reports"

run REHEARSAL_SNAPSHOT=../snap/s.json -- --restore
mounts "$T/snap"; passes "REHEARSAL_SNAPSHOT_RESOLVED=$T/snap/s.json"
# shellcheck disable=SC2016 # the wrapper expands it
echo 'REHEARSAL_SNAPSHOT=$HOME/../snap-file/s.json' > "$T/rehearsal.env"
run REHEARSAL_SNAPSHOT=ignored.json -- --restore
mounts "$T/snap-file"; passes "REHEARSAL_SNAPSHOT_RESOLVED=$T/snap-file/s.json"
rm "$T/rehearsal.env"

run -- --release ../yap.zip --upgrade ../code.tar.gz docker/../../dump.sql
mounts "$T/yap.zip" ,readonly; mounts "$T/code.tar.gz" ,readonly; mounts "$T/dump.sql" ,readonly
passes "$T/yap.zip"; passes "$T/code.tar.gz"; passes "$T/dump.sql"

run STUB_NO_LOCALTIME=1 -- --down
check "runs" "$STATUS"; passes "TZ=UTC"
run STUB_SECURITY=name=rootless -- --down
rc=0; { [[ "$STATUS" == "2" ]] && grep -q 'rootless Docker' "$T/out"; } || rc=1
check "is refused" "$rc"

CASE="all"
rc=0; [[ -z "$(find "$T" -name '.yap-rehearsal-probe.*')" ]] || rc=1
check "no probe files left" "$rc"
exit "$failed"
