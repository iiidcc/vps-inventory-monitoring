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

// Current and legacy records share a single next-minute deadline, even if
// pressure was detected one second before the next scheduled tick.
$retry=(intdiv($now,60)+1)*60;
foreach (['memory','load','pressure-memory','pressure-io'] as $reason) {
    foreach ([$retry-60,$retry-17,$retry-1] as $at) {
        foreach ([1=>300,2=>600,3=>1200,4=>1800] as $strike=>$delay) {
            foreach ([$retry,$at+$delay] as $recorded) {
                $line="$at cooldown-$reason $strike $recorded\n";
                $guard=WorkerStatus::parseGuard($line,$retry-1);
                check($guard===['recorded_at'=>date('Y-m-d H:i:s',$at),'status'=>'cooldown',
                    'reason'=>$reason,'strikes'=>$strike,'minutes'=>1,'retry_at'=>date('Y-m-d H:i:s',$retry)]);
                check(WorkerStatus::parseGuard($line,$retry)['status']==='due');
            }
        }
    }
    $guard=WorkerStatus::parseGuard("$now blocked-$reason\n",$now);
    check($guard===WorkerStatus::parseGuard("$now cooldown-$reason 1 $retry",$now));
    check(WorkerStatus::parseGuard("$now blocked-$reason\n",$retry)['status']==='due');
}
check(WorkerStatus::parseGuard("$now blocked-io",$now)['reason']==='pressure-io');
check(WorkerStatus::parseGuard("$now ok\n",$now)['status']==='ok');
check(WorkerStatus::parseGuard("$now eco\n",$now)===['recorded_at'=>date('Y-m-d H:i:s',$now),'status'=>'eco']);
check(WorkerStatus::parseGuard("$now running\n",$now+120)['status']==='running');
check(WorkerStatus::parseGuard("$now running\n",$now+121)['status']==='unconfirmed');
check(WorkerStatus::parseGuard("$now blocked-exit-124\n",$now)['exit_code']===124);
check(WorkerStatus::parseGuard("$now blocked-metrics",$now)['reason']==='metrics');
foreach (['exit-137','exit-999','metrics','private-diagnostic'] as $why) {
    $guard=WorkerStatus::parseGuard("$now blocked-$why\n",$now);
    check($guard['status']==='blocked' && !isset($guard['retry_at']) && !str_contains(json_encode($guard),'private'));
}
foreach (['',"$now ok\n$now running\n","$now ok 1 ".($now+300),($now+1).' ok',
    "$now cooldown-memory 1 ".($now+301),"$now cooldown-load 5 ".($now+1800),
    "$now cooldown-memory 1 ".($retry+1),"$now cooldown-pressure-io 1 ".($retry-1),
    "$now cooldown-memory 2 ".($now+300),"$now cooldown-io 1 $retry","$now eco 1 $retry",
    "$now blocked-exit-124 1 $retry","$now cooldown-pressure 1 $retry","$now eco extra",
    "$now cooldown-memory","$now cooldown-exit-1 1 ".($now+300),"$now /private/path"] as $bad) {
    check(WorkerStatus::parseGuard($bad,$now)===['status'=>'unknown']);
}

// Use only this private temporary file. No actual cron state or lock access.
function base_path(string $path): string
{
    global $tempPath;
    if ($path!=='storage/framework/inventory-cron.state') throw new RuntimeException('Unexpected guard path');
    return $tempPath;
}
$temp=tmpfile();
if (!$temp) throw new RuntimeException('Cannot create status fixture');
try {
    $tempPath=stream_get_meta_data($temp)['uri'];
    fwrite($temp,"$now running\n");
    fflush($temp);
    check(WorkerStatus::guard()['status']==='running');
    check(file_get_contents($tempPath)==="$now running\n");
    fwrite($temp,str_repeat('z',140));
    fflush($temp);
    check(WorkerStatus::guard()===['status'=>'unknown']);
} finally {
    fclose($temp);
}
clearstatcache();
check(WorkerStatus::guard()===['status'=>'none']);
echo "Worker status: {$n} checks passed\n";
