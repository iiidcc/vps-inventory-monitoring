<?php
declare(strict_types=1);

namespace App;

// Isolated doubles: no Laravel bootstrap, real database, subprocess or external I/O.
if (PHP_SAPI !== 'cli' || class_exists(InventoryWorker::class, false)) exit(2);
require dirname(__DIR__).'/app/InventoryWorker.php';

function check(bool $ok, string $label): void
{
    if (!$ok) throw new \LogicException($label);
    ++$GLOBALS['assertions'];
}
function config(string $key): mixed { return $GLOBALS['profile'][$key] ?? null; }
function date(string $format): string { return gmdate($format, $GLOBALS['clock']); }
function error_log(string $message): void { $GLOBALS['errors'][] = $message; }

final class Portal
{
    public static bool $enabled = true;
    public static function settings(): array { return ['monitor_enabled'=>self::$enabled]; }
}
final class RunBacklog
{
    public static int $due = 0;
    public static bool $patrol = false;
    public static function snapshot(bool $details): array
    {
        if ($details || self::$due < 0) throw new \RuntimeException('private snapshot');
        return ['due'=>self::$due, 'enabled'=>5, 'patrol'=>self::$patrol];
    }
}
final class Alerts
{
    public static ?int $ready = null;
    public static function enabled(): bool { return config('app.alerts_enabled'); }
    public static function readySince(): ?int { return self::$ready; }
}
final class Cleanup
{
    public static int $calls = 0;
    public static function tick(): array { ++self::$calls; return ['status'=>'idle']; }
}
final class WorkerDB
{
    public static string $database = 'inventory_lab';
    public static string $actual = 'inventory_lab';
    public static ?string $held = null;
    public static int $attempts = 0;
    public static array $writes = [];

    public static function connection(): self { return new self(); }
    public function getDatabaseName(): string { return self::$database; }
    public function selectOne(string $sql, array $params = []): object
    {
        if ($sql === 'SELECT DATABASE() AS db') return (object)['db'=>self::$actual];
        $key = 'inventory-worker-'.substr(hash('sha256', self::$database), 0, 40);
        if ($params !== [$key]) throw new \LogicException('wrong lock');
        if ($sql === 'SELECT GET_LOCK(?,0) AS held') {
            ++self::$attempts;
            if (self::$held !== null) return (object)['held'=>0];
            self::$held = $key;
            return (object)['held'=>'1'];
        }
        if ($sql === 'SELECT RELEASE_LOCK(?) AS released' && self::$held === $key) {
            self::$held = null;
            return (object)['released'=>1];
        }
        throw new \LogicException('unexpected SQL');
    }
    public static function table(string $name): self
    {
        if ($name !== 'monitor_heartbeat') throw new \LogicException('wrong table');
        return new self();
    }
    public function where(string $field, string $value): self
    {
        if ($field !== 'task' || $value !== 'inventory_worker') throw new \LogicException('wrong task');
        return $this;
    }
    public function first(array $columns): ?object { return end(self::$writes) ?: null; }
    public function upsert(array $rows, array $keys, array $fields): void
    {
        if (!self::$held || count($rows) !== 1 || $rows[0]['task'] !== 'inventory_worker'
            || $keys !== ['task'] || $fields !== ['started_at', 'finished_at', 'stats']) {
            throw new \LogicException('unexpected write');
        }
        self::$writes[] = (object)$rows[0];
    }
    public static function beat(string $source, string $state, int $due): bool
    {
        $row = end(self::$writes);
        return $row && $row->started_at === date('Y-m-d H:i:s')
            && $row->finished_at === ($state === 'running' ? null : date('Y-m-d H:i:s'))
            && json_decode($row->stats, true) === compact('source', 'state', 'due');
    }
}
final class WorkerKernel
{
    public array $calls = [];
    public int $status = 0;
    public string $message = '{"checked":2}';
    public function call(string $command, array $args): int
    {
        $this->calls[] = [$command, $args, WorkerDB::$held !== null, end(WorkerDB::$writes)];
        if ($this->status < 0) throw new \RuntimeException('private command error');
        return $this->status;
    }
    public function output(): string { return $this->message; }
}
class_alias(WorkerDB::class, 'Illuminate\Support\Facades\DB');
class_alias(WorkerKernel::class, 'Illuminate\Contracts\Console\Kernel');

$assertions = 0;
$errors = [];
$clock = 1_800_000_000;
$profile = ['app.env'=>'staging', 'app.preview'=>true, 'app.alerts_enabled'=>false,
    'database.default'=>'mysql', 'database.production_database'=>'inventory_live',
    'database.staging_database'=>'inventory_lab', 'database.connections.mysql.database'=>'inventory_lab'];
$kernel = new WorkerKernel();
$run = static fn(string $source): int => InventoryWorker::run($kernel, $source);

RunBacklog::$due = 2;
check(InventoryWorker::verify() === ['environment'=>'staging', 'monitor_enabled'=>true,
    'enabled'=>5, 'due'=>2, 'delivery'=>false], 'read-only preview');
check($run('other') === 2, 'unknown launcher');
foreach (['app.env'=>'production', 'app.preview'=>false, 'app.alerts_enabled'=>true,
    'database.default'=>'sqlite', 'database.production_database'=>'INVENTORY_LAB',
    'database.connections.mysql.database'=>'unexpected'] as $key=>$wrong) {
    $original = $profile[$key];
    $profile[$key] = $wrong;
    check($run('once') === 1, 'profile mismatch: '.$key);
    $profile[$key] = $original;
}
WorkerDB::$actual = 'unexpected';
check($run('once') === 1, 'wrong connected database');
WorkerDB::$actual = 'inventory_lab';
WorkerDB::$database = 'unexpected';
check($run('once') === 1, 'wrong configured connection');
WorkerDB::$database = 'inventory_lab';
check(!WorkerDB::$attempts && !WorkerDB::$writes && !$kernel->calls, 'no work or locks before validation');
WorkerDB::$held = 'another worker';
check($run('daemon') === 0 && WorkerDB::$held === 'another worker'
    && !WorkerDB::$writes && !$kernel->calls, 'nonblocking conflict does not release foreign lock');
WorkerDB::$held = null;

Portal::$enabled = false;
check($run('existing') === 0 && WorkerDB::beat('existing', 'paused', 0), 'paused heartbeat');
check(Cleanup::$calls === 0, 'cleanup calls after paused heartbeat');
$clock += 60;
Portal::$enabled = true;
RunBacklog::$due = 0;
check($run('once') === 0 && WorkerDB::beat('once', 'idle', 0) && !$kernel->calls, 'idle heartbeat');
check(Cleanup::$calls === 1, 'cleanup calls after idle heartbeat');
$clock += 60;
RunBacklog::$due = 2;
check($run('daemon') === 0 && WorkerDB::beat('daemon', 'checked', 2) && !WorkerDB::$held, 'normal tick');
check(Cleanup::$calls === 2, 'cleanup calls after normal tick');
check(WorkerDB::$writes[2]->finished_at === null &&
    json_decode(WorkerDB::$writes[2]->stats, true) === ['source'=>'daemon', 'state'=>'running', 'due'=>2],
    'recorded running before completion');
$clock += 59;
check($run('once') === 0 && $run('existing') === 0 && count($kernel->calls) === 1
    && count(WorkerDB::$writes) === 4, 'same calendar minute is not rerun');
++$clock;
$kernel->status = 7;
check($run('existing') === 7 && WorkerDB::beat('existing', 'failed', 2) && !WorkerDB::$held, 'preserve exit code');
check($run('daemon') === 0 && count($kernel->calls) === 2, 'failed minute is consumed');
check(Cleanup::$calls === 2, 'cleanup calls after failed minute is consumed');
$clock += 60;
$kernel->status = -1;
check($run('once') === 1 && WorkerDB::beat('once', 'failed', 2) && !WorkerDB::$held, 'exception closes heartbeat');
check($run('existing') === 0 && count($kernel->calls) === 3, 'no retry after exception');
$clock += 60;
RunBacklog::$due = -1;
check($run('daemon') === 1 && WorkerDB::beat('daemon', 'failed', 0) && !WorkerDB::$held, 'snapshot failure');
check(!str_contains(implode(' ', $errors), 'private'), 'no exception details in logs');

$clock += 60;
$kernel->status = 0;
$kernel->message = '{"busy":true}';
RunBacklog::$due = 2;
check($run('once') === 0 && WorkerDB::beat('once', 'idle', 2), 'manual sweep busy');
$profile['app.env'] = 'production';
$profile['app.preview'] = false;
$profile['app.alerts_enabled'] = true;
$profile['database.connections.mysql.database'] = WorkerDB::$actual = WorkerDB::$database = 'inventory_live';
RunBacklog::$due = 0;
$kernel->message = '{"checked":5}';
$clock += 60;
check($run('daemon') === 0 && WorkerDB::beat('daemon', 'checked', 0), 'respect automatic first baseline');
Alerts::$ready = $clock;
$clock += 60;
check($run('once') === 0 && WorkerDB::beat('once', 'idle', 0) && count($kernel->calls) === 5, 'baseline already ready');
RunBacklog::$patrol = true;
$clock += 60;
check($run('once') === 0 && WorkerDB::beat('once', 'checked', 0) && count($kernel->calls) === 6, 'watch even without due carts');
check($run('daemon') === 0 && count($kernel->calls) === 6, 'no duplicate patrol on another launcher');
foreach ($kernel->calls as [$name, $args, $locked, $row]) {
    check($name === 'stock:tick' && $args === ['--no-interaction'=>true] && $locked
        && json_decode($row->stats, true)['state'] === 'running', 'only inventory, under lock');
}
echo "worker-offline OK / $assertions assertions / network=0 / database=mock / notifications=0\n";
