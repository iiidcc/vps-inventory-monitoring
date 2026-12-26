<?php
declare(strict_types=1);
namespace App;
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/../app/RunMeter.php';
require_once __DIR__.'/../app/RunHistory.php';

final class RunBacklog
{
    public static int $waiting=4;
    public static function snapshot(bool $details=true):array {return ['due'=>self::$waiting];}
}
final class MemoryRuns
{
    public static array $rows=[];
    private array $conditions=[];
    public static function table(string $name):self
    {
        if($name!=='monitor_runs')throw new \RuntimeException('only history');
        return new self();
    }
    public function where($key,$value):self{$this->conditions[$key]=$value;return $this;}
    public function orderByDesc(string $column):self{return $this;}
    public function limit(int $count):self{return $this;}
    public function get(array $columns):self{return $this;}
    public function all():array{return [];}
    public static function raw($value):string{return $value;}
    public function update($data):void
    {
        foreach(self::$rows as &$row){
            if(array_diff_assoc($this->conditions,$row))continue;
            if(($data['finished_at']??null)==='heartbeat_at')$data['finished_at']=$row['heartbeat_at'];
            $row=array_replace($row,$data);
        }
    }
    public function insertGetId(array $data):int
    {
        $id=count(self::$rows)+1;
        self::$rows[$id]=$data+['id'=>$id,'finished_at'=>null,'elapsed_ms'=>0,'backlog_after'=>null];
        return $id;
    }
}
class_alias(MemoryRuns::class,'Illuminate\Support\Facades\DB');
$n=0;
function ok5(bool $ok,string $what):void{global $n;if(!$ok)throw new \LogicException($what);++$n;}
function row5(int $id):array{return RunHistory::row((object)MemoryRuns::$rows[$id],time());}
$v=(object)['id'=>7,'name'=>'<i>甲</i>','aff'=>'not-for-storage','domains'=>'no-host.invalid'];
$w=(object)['id'=>8,'name'=>'乙'];
$out=RunHistory::track('all',static function(RunMeter $m) use($v,$w){
    ok5(row5(1)['status']==='running'&&row5(1)['avg_ms']===null,'initial empty run');
    $m->expect($v);$m->expect($v);$m->expect($w);
    $m->http(7,true,12000,200,0,0,0,false);
    $m->pulse(true);
    $s=row5(1);
    ok5($s['backlog_before']===4&&$s['backlog_after']===null&&$s['expected']===3,'progress');
    ok5($s['saved']===-1&&$s['requests']===1,'catalogue overhead never clipped');
    $m->product(7,true,['stock'=>1]);
    $m->product(7,true,['stock'=>0]);
    $m->http(8,false,23000,302,0,0,0,false);
    $m->http(8,false,55000,503,0,1,0,false);
    $m->product(8,false,['stock'=>null]);
    RunBacklog::$waiting=1;
    return ['checked'=>3];
});
$s=row5(1);
ok5($s['status']==='partial'&&$s['backlog_after']===1,'partial completed with unknown');
ok5($out['run_id']===1&&$out['http_requests']===3&&$out['estimated_saved']===1,'CLI counters');
ok5($s['requests']===$s['cart_requests']+$s['catalog_requests']&&$s['errors']===1,'request split');
ok5($s['avg_ms']==30&&$s['p95_ms']==55&&$s['max_ms']==55,'global timing');
ok5($s['vendors'][0]['name']==='甲'&&$s['vendors'][1]['avg_ms']==39,'vendor timing');
ok5(!str_contains(json_encode($s),'no-host')&&!str_contains(json_encode($s),'not-for-storage'),'no secrets or URLs');
try{
    RunHistory::track('scheduled',static function(RunMeter $m)use($v){
        $m->expect($v);
        throw new \RuntimeException('private diagnostic string');
    });
    ok5(false,'must propagate');
}catch(\RuntimeException $e){
    ok5($e->getMessage()==='private diagnostic string'&&row5(2)['status']==='failed','failed run closed');
}
ok5(!str_contains(json_encode(row5(2)),'diagnostic'),'error body not public');
MemoryRuns::$rows[2]['status']='running';
MemoryRuns::$rows[2]['heartbeat_at']=date('Y-m-d H:i:s',time()-360);
ok5(row5(2)['status']==='interrupted','stale heartbeat');
RunHistory::track('calibrate',static fn(RunMeter $m)=>[]);
ok5(MemoryRuns::$rows[2]['status']==='interrupted'&&row5(3)['status']==='success','stale predecessor closed under mutex');
ok5(row5(3)['requests']===0&&row5(3)['p95_ms']===null,'no cross-run leakage');
$m=new RunMeter();
$m->expect($v);$m->expect($w);
for($i=1;$i<=20;++$i)$m->http($i===20?8:7,false,$i*1000,200,0,0,0,false);
$m->product(8,false,['skipped'=>true]);
$s=$m->snapshot();
ok5($s['p95_ms']==19&&$s['avg_ms']==10.5&&$s['max_ms']==20,'weighted average and nearest rank P95');
ok5($s['checked']===0&&$s['skipped']===1&&$s['screened']===0,'skipped job not saved');
$m->trace(7,'hidden.example',false,0,0,800,400,0,0,0,0);
$m->trace(7,'bwh88.net',false,0,0,4000100,0,28,0,0,0);
$m->trace(7,'bwh88.net',false,0,0,4010000,0,28,211,0,0);
$m->trace(7,'bwh88.net',false,0,0,14000000,0,28,211,850,0);
$m->trace(7,'bwh81.net',false,0,1,710000,200,0,111,290,600);
$log=$m->snapshot()['vendors'][0]['transport'];
ok5(count($log)===4&&$log['bwh88.net main E28:connect']['ms']===4000,'connect timeout, masked unrelated hosts');
ok5($log['bwh88.net main E28:tls']['n']===1&&$log['bwh88.net main E28:wait_first_byte']['n']===1,'TLS / TTFB timeout distinction');
ok5($log['bwh81.net retry HTTP200']['ms']===710&&$m->snapshot()['requests']===20,'no diagnostic double count');
echo "run-history OK / $n assertions / network=0 / writes=in-memory / notifications=0\n";
