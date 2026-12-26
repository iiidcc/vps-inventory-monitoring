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
if [[ -e $base.state ]]; then
    read -r last status < "$base.state" || exit 1
    if [[ ! $last =~ ^[1-9][0-9]{0,10}$ || $status != ok ]]; then
        echo '库存任务已暂停。请查看上次任务日志，排除故障后按监控教程恢复。' >&2
        exit 75
    fi
    if (( last/60 >= now/60 || now-last < 45 )); then exit 0; fi
fi

save() {
    local tmp
    tmp=$(mktemp "$base.XXXXXXXX")
    printf '%s %s\n' "$now" "$1" > "$tmp"
    mv -f -- "$tmp" "$base.state"
}
stop() {
    save "blocked-$1"
    echo "库存任务已暂停：$1。请检查服务器和任务日志。" >&2
    exit 75
}
budget() {
    local key val rest free=0 load kind pressure
    while read -r key val rest; do
        if [[ $key == MemAvailable: ]]; then free=$val; break; fi
    done < /proc/meminfo
    [[ $free =~ ^[0-9]+$ ]] && (( free >= 393216 )) || stop memory
    read -r load rest < /proc/loadavg || stop load
    [[ $load =~ ^[0-2]\. ]] || stop load
    for kind in memory io; do
        [[ -r /proc/pressure/$kind ]] || continue
        read -r key val rest < "/proc/pressure/$kind" || stop pressure
        [[ $key == some && $val =~ ^avg10=([0-9]+)\. ]] || stop pressure
        pressure=$((10#${BASH_REMATCH[1]}))
        if [[ $kind == memory ]]; then (( pressure < 10 )) || stop memory
        else (( pressure < 25 )) || stop io; fi
    done
}

# Do not impose one machine's limits on initial full calibration or large hosts.
cmd=("$php")
if (( $# == 2 )); then
    command -v timeout >/dev/null || { echo '缺少 timeout 命令。' >&2; exit 1; }
    budget
    cmd=(timeout -k 5s 90s "$php" -d memory_limit=128M)
fi
# A killed or interrupted run must not restart every minute.
save running
rc=0
"${cmd[@]}" "$PWD/inventory-worker.php" --once || rc=$?
(( rc == 0 )) || stop "exit-$rc"
if (( $# == 2 )); then budget; fi
save ok
