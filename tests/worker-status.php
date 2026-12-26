<?php
declare(strict_types=1);

use App\WorkerStatus;

require __DIR__.'/../app/WorkerStatus.php';

date_default_timezone_set('Asia/Shanghai');
$now = time();
$last = date('Y-m-d H:i:s', $now - 25);
$n = 0;
function check(bool $value): void
{
    global $n;
    ++$n;
    if (!$value) throw new RuntimeException('Status check failed: '.$n);
}
function sample(int $age, string $state, string $source='once'): array
{
    global $now, $last;
    $stamp = date('Y-m-d H:i:s', $now - $age);
    return WorkerStatus::describe((object)[
        'started_at'=>$stamp, 'finished_at'=>$state==='running' ? null : $stamp,
        'stats'=>json_encode(['source'=>$source,'state'=>$state,'due'=>2,'extra'=>'omit me']),
    ], $last, $now);
}
check(WorkerStatus::describe(null, null, $now)['status']==='waiting');
check(WorkerStatus::describe(null, $last, $now)['status']==='untracked');
foreach (['once','daemon','existing'] as $from) {
    foreach (['paused','checked','idle','running','failed'] as $state) {
        $out=sample(65,$state,$from);
        check($out['source']===$from && $out['status']===$state && $out['due']===2 && $out['last']===$last);
        check(!str_contains(json_encode($out),'omit me'));
    }
}
check(sample(181,'idle')['status']==='late');
check(sample(900,'running')['status']==='running');
check(sample(1801,'running')['status']==='late');
check(sample(-100,'paused')['status']==='unknown');
check(sample(60,'unexpected')['status']==='unknown');
check(sample(60,'idle','other')['source']===null);
$paths=WorkerStatus::setup('/srv/stock tracker','86',true,true);
check($paths['once']==="/bin/bash '/srv/stock tracker/inventory-cron.sh' /www/server/php/86/bin/php");
check(str_ends_with($paths['daemon'],' --daemon'));
check(str_ends_with($paths['discover'],' stock:discover --no-interaction'));
check(WorkerStatus::setup('/srv/site','84',false,true)['once']===null);
$partial=WorkerStatus::setup('/srv/site','84',true,false);
check($partial['once']===null && !$partial['cron_installed'] && $partial['daemon']!==null);
foreach (["/bad\n",'/aaa;foo',"/srv/'",'relative','/srv/$(x)'] as $bad) {
    $unsafe=WorkerStatus::setup($bad,'86',true,true);
    check($unsafe['daemon']===null && $unsafe['once']===null);
}
check(WorkerStatus::setup('/srv/site','86; echo',true,true)['once']===null);
echo "Worker status: {$n} checks passed\n";
