#!/bin/bash
# One synchronous BaoTa invocation. Nothing here installs or edits a system cron.
set -euo pipefail
umask 077
export LC_ALL=C
cd -- "$(dirname -- "$0")"
php=${1:-}
if [[ $# -lt 1 || $# -gt 2 || ( $# == 2 && $2 != --limited ) || $php != /* || ! -x $php || ! -f $php ]]; then
    echo '请核对宝塔脚本中的 PHP 路径和参数。' >&2
    exit 64
fi
if [[ ! -f inventory-worker.php || ! -w storage/framework ]] || ! command -v flock >/dev/null; then
    echo '请检查安装文件、storage/framework 写入权限和 flock 命令。' >&2
    exit 1
fi

# Hold the same inode until the worker exits. Never queue a second process.
base=storage/framework/inventory-cron
exec 9>>"$base.lock"
flock -n 9 || { rc=$?; if (( rc == 1 )); then exit 0; fi; exit "$rc"; }
printf -v now '%(%s)T' -1
limited=0
if (( $# == 2 )); then limited=1; fi
strikes=0
delays=(0 300 600 1200 1800)

save() {
    local tmp
    tmp=$(mktemp "$base.XXXXXXXX")
    printf '%s\n' "$*" > "$tmp"
    mv -f -- "$tmp" "$base.state"
}
held() {
    echo '库存任务已暂停。请检查上次运行日志，排除故障后按监控教程恢复。' >&2
    exit 75
}
stop() {
    save "$now" "blocked-$1"
    echo "库存任务已暂停：$1。请检查服务器和任务日志。" >&2
    exit 75
}

# Only resource pressure is retryable. Unknown/corrupt records, interrupted
# workers and nonzero exits must never be silently converted into a retry.
if [[ -e $base.state || -L $base.state ]]; then
    [[ -f $base.state && ! -L $base.state ]] || held
    mapfile -t -n 2 rows < "$base.state" || held
    (( ${#rows[@]} == 1 )) || held
    [[ ${rows[0]} =~ ^([1-9][0-9]{0,10})\ (.+)$ ]] || held
    last=${BASH_REMATCH[1]}
    status=${BASH_REMATCH[2]}
    (( last <= now )) || held
    if [[ $status == ok ]]; then
        if (( last/60 == now/60 || now-last < 45 )); then exit 0; fi
    else
        limited=1
        if [[ $status =~ ^cooldown-(memory|load|pressure-memory|pressure-io)\ ([1-4])\ ([1-9][0-9]{0,10})$ ]]; then
            strikes=${BASH_REMATCH[2]}
            retry=${BASH_REMATCH[3]}
            (( retry == last + delays[strikes] )) || held
        elif [[ $status =~ ^blocked-(memory|load|io|pressure-memory|pressure-io)$ ]]; then
            # The old limited script used blocked-io for IO pressure.
            reason=${BASH_REMATCH[1]}
            if [[ $reason == io ]]; then reason=pressure-io; fi
            strikes=1
            retry=$((last + delays[1]))
            save "$last" "cooldown-$reason" "$strikes" "$retry"
        else
            held
        fi
        # Never sleep under flock or launch PHP just to wait.
        if (( now < retry )); then exit 0; fi
    fi
fi

cooldown() {
    local paused delay
    # A post-run failure starts its delay at detection, not at worker start.
    printf -v paused '%(%s)T' -1
    if (( strikes < 4 )); then strikes=$((strikes+1)); fi
    delay=${delays[strikes]}
    save "$paused" "cooldown-$1" "$strikes" "$((paused + delay))"
    echo "库存保护：$2，$((delay / 60)) 分钟后复查服务器资源（$1）。"
    exit 0
}

budget() {
    local key val rest free='' load kind pressure
    while read -r key val rest; do
        if [[ $key == MemAvailable: ]]; then free=$val; break; fi
    done < /proc/meminfo || stop metrics
    [[ $free =~ ^[0-9]{1,15}$ ]] || stop metrics
    (( 10#$free >= 393216 )) || cooldown memory '可用内存不足'
    read -r load rest < /proc/loadavg || stop metrics
    [[ $load =~ ^([0-9]{1,9})\.[0-9]+$ ]] || stop metrics
    (( 10#${BASH_REMATCH[1]} < 3 )) || cooldown load '系统负载偏高'
    for kind in memory io; do
        # Some older kernels do not export PSI. A malformed reading is different.
        [[ -e /proc/pressure/$kind ]] || continue
        read -r key val rest < "/proc/pressure/$kind" || stop metrics
        [[ $key == some && $val =~ ^avg10=([0-9]{1,3})\.[0-9]+$ ]] || stop metrics
        pressure=$((10#${BASH_REMATCH[1]}))
        (( pressure <= 100 )) || stop metrics
        if [[ $kind == memory ]]; then
            (( pressure < 10 )) || cooldown pressure-memory '等待内存的时间过长'
        else
            (( pressure < 25 )) || cooldown pressure-io '磁盘读写压力偏高'
        fi
    done
}

# Do not impose one machine's limits on initial full calibration or large hosts.
cmd=("$php")
if (( limited )); then
    command -v timeout >/dev/null || { echo '缺少 timeout 命令。' >&2; exit 1; }
    budget
    cmd=(timeout -k 5s 90s "$php" -d memory_limit=128M)
fi
# A killed or interrupted run must not restart every minute.
save "$now" running
rc=0
"${cmd[@]}" "$PWD/inventory-worker.php" --once || rc=$?
(( rc == 0 )) || stop "exit-$rc"
if (( limited )); then budget; fi
save "$now" ok
if (( strikes )); then echo '服务器资源已恢复，本轮库存检测已正常结束。'; fi
