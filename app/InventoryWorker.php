<?php
declare(strict_types=1);

namespace App;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** A single inventory wake-up. Never invoke Laravel's full scheduler here. */
final class InventoryWorker
{
    private const TASK = 'inventory_worker';

    private static function database(): string
    {
        $preview = config('app.preview');
        $mode = $preview ? 'staging' : 'production';
        $name = config('database.'.$mode.'_database');
        $other = config($preview ? 'database.production_database' : 'database.staging_database');
        if (PHP_SAPI !== 'cli' || !is_bool($preview) || config('app.env') !== $mode
            || ($preview && config('app.alerts_enabled') !== false)
            || config('database.default') !== 'mysql'
            || !is_string($name) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $name)
            || strcasecmp($name, (string)$other) === 0
            || config('database.connections.mysql.database') !== $name
            || DB::connection()->getDatabaseName() !== $name
            || DB::connection()->selectOne('SELECT DATABASE() AS db')->db !== $name) {
            throw new RuntimeException('Inventory database profile mismatch');
        }
        return $name;
    }

    private static function previousStart(): ?string
    {
        return DB::table('monitor_heartbeat')->where('task', self::TASK)
            ->first(['started_at', 'finished_at', 'stats'])?->started_at;
    }

    /** Read-only: no lock, heartbeat, HTTP check or command invocation. */
    public static function verify(): array
    {
        self::database();
        self::previousStart();
        $queue = RunBacklog::snapshot(false);
        return [
            'environment'=>config('app.env'), 'monitor_enabled'=>(bool)Portal::settings()['monitor_enabled'],
            'enabled'=>$queue['enabled'], 'due'=>$queue['due'], 'delivery'=>false,
        ];
    }

    private static function heartbeat(string $start, string $source, string $state, int $due): void
    {
        DB::table('monitor_heartbeat')->upsert([[
            'task'=>self::TASK, 'started_at'=>$start,
            'finished_at'=>$state === 'running' ? null : date('Y-m-d H:i:s'),
            'stats'=>json_encode(compact('source', 'state', 'due'), JSON_THROW_ON_ERROR),
        ]], ['task'], ['started_at', 'finished_at', 'stats']);
    }

    private static function tick(Kernel $kernel, string $source): int
    {
        $began = hrtime(true);
        $start = date('Y-m-d H:i:s');
        // Even a fast failure, pause or empty queue consumes this calendar minute.
        if (substr((string)self::previousStart(), 0, 16) === substr($start, 0, 16)) {
            return 0;
        }
        $due = 0;
        $state = 'failed';
        try {
            if (!Portal::settings()['monitor_enabled']) {
                $state = 'paused';
                return 0;
            }
            $queue = RunBacklog::snapshot(false);
            $due = $queue['due'];
            // Mirror stock:tick's automatic initial baseline; never force a calibration.
            if (!$due && empty($queue['patrol']) && !(Alerts::enabled() && Alerts::readySince() === null)) {
                $state = 'idle';
                return 0;
            }
            self::heartbeat($start, $source, 'running', $due);
            $exit = $kernel->call('stock:tick', ['--no-interaction'=>true]);
            if ($exit === 0) {
                // A concurrent manual sweep can hold Monitor's independent lock.
                $output = trim($kernel->output());
                $result = json_decode($output, true);
                $state = match (true) {
                    $output === 'Monitoring paused' => 'paused',
                    $output === 'No inventory due', !empty($result['busy']) => 'idle',
                    default => 'checked',
                };
            }
            return $exit;
        } finally {
            self::heartbeat($start, $source, $state, $due);
            // Keep maintenance out of --verify, duplicate, failed, paused and slow passes.
            if (in_array($state, ['checked','idle'], true) && hrtime(true)-$began < 48000000000) {
                Cleanup::tick();
            }
        }
    }

    public static function run(Kernel $kernel, string $source): int
    {
        if (PHP_SAPI !== 'cli' || !in_array($source, ['once', 'daemon', 'existing'], true)) {
            return 2;
        }
        try {
            // Separate from Monitor's sweep/product locks. All launchers share this key.
            $key = 'inventory-worker-'.substr(hash('sha256', self::database()), 0, 40);
            $db = DB::connection();
            $held = $db->selectOne('SELECT GET_LOCK(?,0) AS held', [$key])->held;
            if ((string)$held === '0') return 0;
            if ((string)$held !== '1') throw new RuntimeException('Inventory lock unavailable');
            try {
                return self::tick($kernel, $source);
            } finally {
                $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$key]);
            }
        } catch (Throwable $error) {
            // Exception messages/command output can contain connection or vendor details.
            error_log('Inventory worker failed: '.get_class($error));
            return 1;
        }
    }
}
