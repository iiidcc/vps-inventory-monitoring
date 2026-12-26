<?php
declare(strict_types=1);

use App\InventoryWorker;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$mode = $argc === 2 ? $argv[1] : '';
// --daemon-once is the single-pass child, not a second scheduler.
if (!in_array($mode, ['--verify', '--once', '--daemon', '--daemon-once'], true)) {
    fwrite($mode === '--help' ? STDOUT : STDERR,
        "php inventory-worker.php --verify | --once | --daemon\n");
    exit($mode === '--help' ? 0 : 2);
}

$daemonSupported = function_exists('proc_open') && function_exists('proc_close');
if ($mode === '--daemon' && !$daemonSupported) {
    fwrite(STDERR, "当前 PHP CLI 不支持进程守护，请改用每分钟计划任务 --once。\n");
    exit(2);
}
if (!is_file(__DIR__.'/vendor/autoload.php')) {
    fwrite(STDERR, "未找到项目的 Composer 依赖。\n");
    exit(1);
}

if ($mode === '--daemon') {
    // Stay in the foreground for the process manager. Keep Laravel, credentials,
    // database connections and loaded application code out of the long-lived process.
    $lock = @fopen(__DIR__.'/storage/framework/inventory-daemon.lock', 'ce');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB, $busy)) {
        if ($lock) fclose($lock);
        fwrite(STDERR, !empty($busy) ? "库存守护进程已在运行。\n" : "无法锁定库存守护进程。\n");
        exit(!empty($busy) ? 0 : 1);
    }
    try {
        while (true) {
            $start = hrtime(true);
            $child = @proc_open([PHP_BINARY, __FILE__, '--daemon-once'],
                [0=>STDIN, 1=>STDOUT, 2=>STDERR], $pipes, __DIR__);
            if (!is_resource($child)) {
                fwrite(STDERR, "无法启动库存检查进程，请改用每分钟计划任务 --once。\n");
                break;
            }
            $exit = proc_close($child);
            if ($exit !== 0) fwrite(STDERR, "库存检查退出码：".$exit."\n");
            // Do not overlap a slow pass, or add its duration to the normal minute.
            $left = 60_000_000_000 - (hrtime(true) - $start);
            if ($left > 0) usleep((int)ceil($left / 1000));
        }
    } finally {
        fclose($lock);
    }
    exit(1);
}

try {
    define('LARAVEL_START', microtime(true));
    require __DIR__.'/vendor/autoload.php';
    $app = require __DIR__.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    if ($mode === '--verify') {
        echo json_encode(InventoryWorker::verify() + ['daemon_supported'=>$daemonSupported],
            JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $code = InventoryWorker::run($kernel, $mode === '--once' ? 'once' : 'daemon');
    if ($code !== 0) fwrite(STDERR, "库存检查未完成，退出码：".$code."\n");
    exit($code);
} catch (Throwable $error) {
    fwrite(STDERR, "库存执行器启动或校验失败，请核对 PHP 环境、数据库配置和表结构。\n");
    exit(1);
}
