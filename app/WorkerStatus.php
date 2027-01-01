<?php
declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WorkerStatus
{
    public static function show(Request $request)
    {
        $user = Portal::account($request);
        abort_unless($user, 401);
        abort_unless(Accounts::owner($user) && Portal::admin($request, $user), 403);

        $row = DB::table('monitor_heartbeat')->where('task', 'inventory_worker')->first();
        $last = DB::table('monitor_runs')->where('mode', 'scheduled')->orderByDesc('id')->value('started_at');
        $dir = base_path();
        $result = self::describe($row, $last, time()) + ['guard'=>self::guard()] + self::setup(
            $dir, PHP_MAJOR_VERSION . PHP_MINOR_VERSION, is_file(base_path('inventory-worker.php')),
            is_file(base_path('inventory-cron.sh'))
        );

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    // Only the cron wrapper writes this file (by atomic rename). Never take its
    // launch lock here: a dashboard refresh must not skip a scheduled check.
    public static function guard(): array
    {
        $path = base_path('storage/framework/inventory-cron.state');
        if (is_link($path)) return ['status'=>'unknown'];
        if (!file_exists($path)) return ['status'=>'none'];
        $line = is_file($path) ? @file_get_contents($path, false, null, 0, 128) : false;
        if ($line === false || strlen($line) >= 128) return ['status'=>'unknown'];
        return self::parseGuard($line, time());
    }

    public static function parseGuard(string $line, int $now): array
    {
        // Never expose arbitrary file contents, paths or command output.
        $unknown = ['status'=>'unknown'];
        if (!preg_match('/^([1-9][0-9]{0,10}) ([a-z0-9-]+)(?: ([1-4]) ([1-9][0-9]{0,10}))?\n?$/D', $line, $m)) {
            return $unknown;
        }
        $at = (int)$m[1];
        if ($at > $now) return $unknown;
        $state = $m[2];
        $stamp = ['recorded_at'=>date('Y-m-d H:i:s', $at)];
        $resources = ['memory', 'load', 'pressure-memory', 'pressure-io'];
        $retry = (intdiv($at, 60) + 1) * 60;
        if (isset($m[3])) {
            $reason = substr($state, 9);
            $strikes = (int)$m[3];
            // Only a valid previous-version deadline can be shortened.
            $legacyRetry = $at + [1=>300, 2=>600, 3=>1200, 4=>1800][$strikes];
            if (!str_starts_with($state, 'cooldown-') || !in_array($reason, $resources, true)
                || !in_array((int)$m[4], [$retry, $legacyRetry], true)) return $unknown;
        } elseif ($state === 'ok' || $state === 'eco') {
            return $stamp + ['status'=>$state];
        } elseif ($state === 'running') {
            // Ordinary jobs need not finish within the limited-mode timeout.
            return $stamp + ['status'=>$now - $at > 120 ? 'unconfirmed' : 'running'];
        } elseif (str_starts_with($state, 'blocked-')) {
            $reason = substr($state, 8);
            if ($reason === 'io') $reason = 'pressure-io';
            $blocked = $stamp + ['status'=>'blocked'];
            if (preg_match('/^exit-([1-9][0-9]{0,2})$/D', $reason, $exit) && (int)$exit[1] <= 255) {
                return $blocked + ['reason'=>'exit', 'exit_code'=>(int)$exit[1]];
            }
            if (!in_array($reason, $resources, true)) {
                return $blocked + ['reason'=>in_array($reason, ['metrics','pressure'], true) ? 'metrics' : 'other'];
            }
            $strikes = 1;
        } else {
            return $unknown;
        }
        return $stamp + [
            'status'=>$now < $retry ? 'cooldown' : 'due', 'reason'=>$reason,
            'strikes'=>$strikes, 'minutes'=>1, 'retry_at'=>date('Y-m-d H:i:s', $retry),
        ];
    }

    // Dates are stored in the app timezone. A recent inventory run does not prove a
    // persistent schedule is active, and a quiet queue is not a missed heartbeat.
    public static function describe(?object $row, ?string $last, int $now): array
    {
        $info = json_decode((string)($row->stats ?? ''), true);
        $started = $row->started_at ?? null;
        $finished = $row->finished_at ?? null;
        $state = $info['state'] ?? '';
        $source = $info['source'] ?? '';
        $age = $now - (int)strtotime((string)($finished ?: $started));
        $running = $state === 'running' && !$finished;
        $known = in_array($source, ['existing','once','daemon'], true)
            && in_array($state, ['running','failed','checked','paused','idle'], true);
        $status = match (true) {
            !$row => $last ? 'untracked' : 'waiting',
            !$known || $age < -60 => 'unknown',
            $age > ($running ? 1800 : 180) => 'late',
            $running => 'running',
            !$finished || $state === 'running' => 'unknown',
            default => $state,
        };
        return [
            'status'=>$status, 'source'=>$known ? $source : null,
            'seen'=>$finished ?: $started, 'last'=>$last,
            'due'=>$known && is_int($info['due'] ?? null) ? max(0, $info['due']) : null,
        ];
    }

    // Display-only suggestions for the panel. No shell invocation or caller-supplied code.
    public static function setup(string $dir, string $version, bool $installed, bool $cronInstalled): array
    {
        $ok = preg_match('~^/[a-zA-Z0-9_./ -]+$~D', $dir)
            && preg_match('/^[0-9]{2,3}$/D', $version);
        $php = $ok ? '/www/server/php/'.$version.'/bin/php' : null;
        $entry = $ok && $installed ? $php." '".$dir."/inventory-worker.php' " : null;
        return [
            'installed'=>$installed, 'dir'=>$ok ? $dir : null, 'php'=>$php,
            'cron_installed'=>$cronInstalled,
            'once'=>$entry && $cronInstalled ? "/bin/bash '".$dir."/inventory-cron.sh' ".$php : null,
            'daemon'=>$entry ? $entry.'--daemon' : null,
            'discover'=>$ok ? $php." '".$dir."/artisan' stock:discover --no-interaction" : null,
        ];
    }
}
