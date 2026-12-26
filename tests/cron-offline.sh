#!/bin/bash
# Test a private copy, with a worker stub instead of PHP or a Laravel install.
set -euo pipefail
cd -- "$(dirname -- "$0")"
work=$(mktemp -d "$PWD/cron-test.XXXXXXXX")
cleanup() {
    [[ $work == "$PWD"/cron-test.???????? && -d $work && ! -L $work ]] || return 1
    rm -f -- "$work"/{worker,inventory-cron.sh,inventory-worker.php,calls,meminfo,loadavg,clock,output} \
        "$work/pressure"/{memory,io} "$work/storage/framework"/inventory-cron.{state,lock}
    rmdir -- "$work/pressure" "$work/storage/framework" "$work/storage" "$work"
}
trap cleanup EXIT
mkdir -p "$work/storage/framework" "$work/pressure"
sed 's|/proc/|./|g' ../inventory-cron.sh > "$work/inventory-cron.sh"
touch "$work/inventory-worker.php"
state="$work/storage/framework/inventory-cron.state"
lock="$work/storage/framework/inventory-cron.lock"

# Advance simulated wall time between ticks or inside the worker, never sleep.
clock=1700000040 # exact minute
printf() {
    if [[ ${1:-} == -v && ${3:-} == '%(%s)T' && ${4:-} == -1 ]]; then
        builtin printf -v "$2" '%s' "$(<clock)"
    else
        builtin printf "$@"
    fi
}
timeout() {
    [[ $1 == -k && $2 == 5s && $3 == 90s ]] || return 12
    shift 3
    TIMED=1 "$@"
}
export -f printf timeout
cat > "$work/worker" <<'STUB'
#!/bin/bash
set -eu
if [[ $# == 4 ]]; then
    echo limited >> calls
    [[ ${TIMED:-0} == 1 && $1 == -d && $2 == memory_limit=128M ]] || exit 10
else
    echo normal >> calls
    [[ $# == 2 && ${TIMED:-0} == 0 ]] || exit 10
fi
[[ ${@: -2:1} == "$PWD/inventory-worker.php" && ${@: -1} == --once ]] || exit 11
[[ $(< storage/framework/inventory-cron.state) == "$(<clock) running" ]] || exit 13
if [[ ${POST:-} == memory ]]; then
    read -r start < clock
    echo "$((start + 70))" > clock
    echo 'MemAvailable: 120000 kB' > meminfo
fi
exit "${RESULT:-0}"
STUB
chmod +x "$work/worker"
unset POST RESULT TIMED BUSY

fail() {
    echo "cron-offline: $* (lines: ${BASH_LINENO[*]})" >&2
    cat "$work/output" >&2
    exit 1
}
# tick <exit code> <exactly one normal/limited call, or skip> [cron option]
tick() {
    local rc=0 want=$1 mode=$2 calls
    shift 2
    echo "$clock" > "$work/clock"
    : > "$work/calls"
    bash "$work/inventory-cron.sh" "$work/worker" "$@" >"$work/output" 2>&1 || rc=$?
    calls=$(<"$work/calls")
    [[ $rc == "$want" && ${calls:-skip} == "$mode" ]] || fail "expected $want/$mode, got $rc/${calls:-skip}"
}
state_is() {
    [[ -f $state ]] || fail 'state missing'
    [[ $(<"$state") == "$1" ]] || fail "expected state '$1', got '$(<"$state")'"
}
if command -v flock >/dev/null; then
    backend=flock
    busy_tick() ( exec 8>>"$lock"; flock -n 8; tick 0 skip --limited )
else
    # Git Bash on Windows: verify the boundary; this is NOT a kernel lock test.
    backend=stub
    flock() { [[ $* == '-n 9' ]] || return 64; return "${BUSY:-0}"; }
    export -f flock
    busy_tick() { BUSY=1 tick 0 skip --limited; }
fi

busy_tick
[[ ! -e $state ]] || fail 'busy tick wrote state'
tick 64 skip --invalid
tick 0 normal # no opt-in, no synthetic metrics yet
state_is "$clock ok"
tick 0 skip
clock=$((clock + 50))
tick 0 skip # same minute
echo "$clock ok" > "$state"
clock=$((clock + 10))
tick 0 skip # different minute but less than 45s
clock=$((clock + 60))
RESULT=7 tick 75 normal
state_is "$clock blocked-exit-7"
tick 75 skip
state_is "$clock blocked-exit-7"

# Healthy values just below the pressure/load limits and at the memory floor.
healthy() {
    echo 'MemAvailable: 393216 kB' > "$work/meminfo"
    echo '2.99 0.40 0.30 1/20 1000' > "$work/loadavg"
}
psi() {
    echo "some avg10=$2 avg60=0.00 avg300=0.00 total=0" > "$work/pressure/$1"
}
healthy
echo '1 ok' > "$state"
tick 0 limited --limited # older kernel with no PSI files
state_is "$clock ok"
psi memory 9.99
psi io 24.99

# A busy or premature tick must neither start PHP nor change the next deadline.
clock=$((clock + 60))
echo 'MemAvailable: 393215 kB' > "$work/meminfo"
tick 0 skip --limited
first="$clock cooldown-memory 1 $((clock + 300))"
state_is "$first"
healthy
clock=$((clock + 299))
tick 0 skip --limited
[[ ! -s $work/output ]] || fail 'premature tick repeated the cooldown notice'
tick 0 skip
state_is "$first"
clock=$((clock + 1))
busy_tick
state_is "$first"

# At the deadline even a missing --limited cannot bypass the recheck.
echo '3.00 0.40 0.30 1/20 1000' > "$work/loadavg"
tick 0 skip
state_is "$clock cooldown-load 2 $((clock + 600))"
clock=$((clock + 600))
healthy
psi memory 10.00
tick 0 skip --limited
state_is "$clock cooldown-pressure-memory 3 $((clock + 1200))"
clock=$((clock + 1200))
psi memory 9.99
psi io 25.00
for attempt in 4 5; do
    tick 0 skip --limited
    state_is "$clock cooldown-pressure-io 4 $((clock + 1800))"
    clock=$((clock + 1800))
done

# A successful worker alone is not a recovery. Count from the post-check.
psi io 24.99
POST=memory tick 0 limited --limited
clock=$((clock + 70))
state_is "$clock cooldown-memory 4 $((clock + 1800))"
healthy
clock=$((clock + 1800))
tick 0 limited
state_is "$clock ok"
tick 0 skip --limited
clock=$((clock + 60))
POST=memory tick 0 limited --limited
clock=$((clock + 70))
state_is "$clock cooldown-memory 1 $((clock + 300))"
healthy
clock=$((clock + 300))
RESULT=124 tick 75 limited --limited
state_is "$clock blocked-exit-124"
clock=$((clock + 3600))
tick 75 skip
state_is "$((clock - 3600)) blocked-exit-124"

# Legacy resource blocks keep the original start time, not the upgrade time.
for reason in memory load io pressure-memory pressure-io; do
    echo "$((clock - 290)) blocked-$reason" > "$state"
    tick 0 skip
    mapped=$reason
    if [[ $reason == io ]]; then mapped=pressure-io; fi
    state_is "$((clock - 290)) cooldown-$mapped 1 $((clock + 10))"
    clock=$((clock + 10))
    tick 0 limited --limited
    state_is "$clock ok"
done
echo '1 blocked-memory' > "$state"
tick 0 limited
state_is "$clock ok"

# Bad metrics are hard stops, even if the next tick sees healthy readings.
bad_metric() {
    echo '1 ok' > "$state"
    tick 75 skip --limited
    state_is "$clock blocked-metrics"
    healthy
    psi memory 9.99
    psi io 24.99
    tick 75 skip --limited
    state_is "$clock blocked-metrics"
}
echo 'MemTotal: 900000 kB' > "$work/meminfo"
bad_metric
echo '1.NaN 0.00 0.00' > "$work/loadavg"
bad_metric
psi memory 0.NaN
bad_metric
psi io 101.00
bad_metric

# Manual pauses and malformed records must never authorize a new worker.
for record in '1 running' '1 blocked-pressure' '1 blocked-manual' '1 blocked-exit-137' \
    '' 'bad ok' "$((clock + 1)) ok" '1 ok extra' $'1 ok\n2 running' '1 cooldown-other 1 301' \
    '1 cooldown-memory' '1 cooldown-memory 0 301' '1 cooldown-load 5 1801' \
    '1 cooldown-load x 301' '1 cooldown-load 1 invalid' '1 cooldown-load 2 301' \
    '1 cooldown-load 1 301 extra'; do
    echo "$record" > "$state"
    tick 75 skip --limited
    state_is "$record"
done
echo "cron-offline OK / lock=$backend / worker=stub / network=0 / notifications=0"
