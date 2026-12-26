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
        $result = self::describe($row, $last, time()) + self::setup(
            $dir, PHP_MAJOR_VERSION . PHP_MINOR_VERSION, is_file(base_path('inventory-worker.php')),
            is_file(base_path('inventory-cron.sh'))
        );

        return response()->json($result)->header('Cache-Control', 'private, no-store');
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
