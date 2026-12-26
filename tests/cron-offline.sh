#!/bin/bash
# Test a private copy, with a worker stub instead of PHP or a Laravel install.
set -euo pipefail
cd -- "$(dirname -- "$0")"
work=$(mktemp -d "$PWD/cron-test.XXXXXXXX")
cleanup() {
    [[ $work == "$PWD"/cron-test.???????? && -d $work && ! -L $work ]] || return 1
    rm -f -- "$work"/{worker,inventory-cron.sh,inventory-worker.php,calls,meminfo,loadavg} \
        "$work/storage/framework"/inventory-cron.{state,lock}
    rmdir -- "$work/storage/framework" "$work/storage" "$work"
}
trap cleanup EXIT
mkdir -p "$work/storage/framework"
cp ../inventory-cron.sh "$work/"
touch "$work/inventory-worker.php"
cat > "$work/worker" <<'STUB'
#!/bin/bash
set -eu
[[ $# == 2 || $# == 4 && $1 == -d && $2 == memory_limit=128M ]] || exit 10
[[ ${@: -2:1} == "$PWD/inventory-worker.php" && ${@: -1} == --once ]] || exit 11
echo called >> calls
exit "${RESULT:-0}"
STUB
chmod +x "$work/worker"
state="$work/storage/framework/inventory-cron.state"
lock="$work/storage/framework/inventory-cron.lock"
run() { bash "$work/inventory-cron.sh" "$work/worker" "$@"; }
expect() {
    local result=0 want=$1
    shift
    run "$@" 2>/dev/null || result=$?
    [[ $result == "$want" ]] || { echo "expected $want, got $result" >&2; exit 1; }
}
if command -v flock >/dev/null; then
    backend=flock
    ( exec 8>>"$lock"; flock -n 8; expect 0 )
else
    # Git Bash on Windows: verify the boundary; this is NOT a kernel lock test.
    backend=stub
    flock() { [[ $* == '-n 9' ]] || return 64; return "${BUSY:-0}"; }
    export -f flock
    BUSY=1 expect 0
fi
[[ ! -e $work/calls ]]
expect 64 --invalid
run
run
[[ $(wc -l < "$work/calls") == 1 ]]
printf '%s ok\n' "$(( $(date +%s) - 120 ))" > "$state"
RESULT=7 expect 75
grep -q ' blocked-exit-7$' "$state"
expect 75
echo '1 running' > "$state"
expect 75
[[ $(wc -l < "$work/calls") == 2 ]]
# Provide synthetic Linux metrics only in this temporary copy.
sed 's|/proc/|./|g' ../inventory-cron.sh > "$work/inventory-cron.sh"
echo '1 ok' > "$state"
echo 'MemAvailable: 120000 kB' > "$work/meminfo"
echo '0.50 0.4 0.3' > "$work/loadavg"
expect 75 --limited
grep -q ' blocked-memory$' "$state"
echo '1 ok' > "$state"
echo 'MemAvailable: 600000 kB' > "$work/meminfo"
echo '3.00 0.4 0.3' > "$work/loadavg"
expect 75 --limited
grep -q ' blocked-load$' "$state"
echo '1 ok' > "$state"
echo '0.50 0.4 0.3' > "$work/loadavg"
run --limited
grep -q ' ok$' "$state"
[[ $(wc -l < "$work/calls") == 3 ]]
echo "cron-offline OK / lock=$backend / worker=stub / network=0 / notifications=0"
