<?php
declare(strict_types=1);

use App\ReleaseManager;
use Illuminate\Support\Facades\Artisan;

Artisan::command('stock:release {--apply= : 维护端复核的完整包摘要} {--rollback= : 最近一次更新的完整包摘要}', function () {
    try {
        $manager = new ReleaseManager();
        $this->line($manager->run($this->option('apply'), $this->option('rollback')));
        return 0;
    } catch (Throwable $error) {
        $this->error(get_class($error) === RuntimeException::class
            ? $error->getMessage() : '更新检查中止，请核对隔离环境、文件权限、维护记录与包内容。');
        return 2;
    }
})->purpose('仅限本机维护端。不带参数只读检查；使用完整摘要复核更新或恢复。');
