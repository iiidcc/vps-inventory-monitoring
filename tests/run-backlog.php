<?php
declare(strict_types=1);
namespace App;

// Run as a standalone CLI fixture. No application bootstrap, connections or external processes.
if (PHP_SAPI !== 'cli' || class_exists(RunBacklog::class, false)) {
    exit(2);
}
require_once __DIR__.'/../app/TierPolicy.php';
require_once __DIR__.'/../app/RunBacklog.php';

function time(): int { return 1800000000; }
function at(int $delta): string { return date('Y-m-d H:i:s', time()+$delta); }
function check(bool $test): void {
    static $n=0;
    ++$n;
    if (!$test) throw new \LogicException("run-backlog assertion $n");
    Portal::$n=$n;
}
final class Portal
{
    public static int $n=0;
    public static array $cfg=[];
    public static function settings(): array { return self::$cfg+['monitor_enabled'=>1]+TierPolicy::DEFAULTS; }
}

final class QueueQuery
{
    public static array $rows=[], $sub=[], $projection=[];
    public static int $queries=0;
    private array $predicates=[];
    public static function table(string $table):self {
        if (!in_array($table,['products as p','subscriptions'],true)) throw new \LogicException('table');
        ++self::$queries;
        return new self();
    }
    public function join(string ...$args):self {
        if ($args!==['vendors as v','p.vendor_id','=','v.id']) throw new \LogicException('vendor join');
        return $this;
    }
    public function distinct():self { return $this; }
    public function pluck(string $col):self {
        if ($col!=='product_id') throw new \LogicException('subscription projection');
        return $this;
    }
    public function all():array { return self::$sub; }
    public function where(string $col,int $value):self { $this->predicates[$col]=$value;return $this; }
    public function whereNull(string $col):self { $this->predicates[$col]=null;return $this; }
    public function select(array $cols):self { self::$projection=$cols;return $this; }
    public function addSelect(array $cols):self { self::$projection=array_merge(self::$projection,$cols);return $this; }
    public function selectRaw(string $expr):self { self::$projection[]=$expr;return $this; }
    public function cursor():\Generator {
        foreach (self::$rows as $r) {
            foreach ($this->predicates as $key=>$value) if ($r[$key]!==$value) continue 2;
            yield (object)$r;
        }
    }
}
class_alias(QueueQuery::class,'Illuminate\Support\Facades\DB');

function product(int $id,int $age,array $other=[]):array {
    return $other+['id'=>$id,'pid'=>(string)($id+100),'name'=>"<b>套餐$id</b>",'vendor'=>'测试',
        'p.enabled'=>1,'p.monitor'=>1,'p.deleted_at'=>null,'v.enabled'=>1,'v.monitor'=>1,
        'stock'=>0,'hot'=>0,'failures'=>0,'interval_sec'=>600,'checked_at'=>at(-$age),'next_at'=>at(7200),
        'vurl'=>'sensitive','buy'=>'sensitive'];
}
QueueQuery::$rows=[
    product(1,181,['hot'=>1]), product(2,360), product(3,599), product(4,1800,['stock'=>1]),
    product(5,0,['checked_at'=>null,'next_at'=>null,'stock'=>null]),
    product(6,1100,['failures'=>1]), product(7,900,['stock'=>1]), product(8,990),
    product(9,990,['p.monitor'=>0]), product(10,990,['v.monitor'=>0]), product(11,990,['p.deleted_at'=>at(-5)]),
    product(12,990,['v.enabled'=>0]), product(13,990,['p.enabled'=>0]),
];
QueueQuery::$sub=[1,2,2];
$q=RunBacklog::snapshot();
check($q['enabled']===8);
check($q['due']===5);
check($q['overdue']===2);
check($q['oldest_sec']===390);
check(array_column($q['items'],'id')===[8,1,2,4,5]);
check(array_column($q['items'],'tier')===['普通缺货','热门缺货','订阅缺货','有货','待核实']);
check($q['items'][0]['name']==='套餐8'&&$q['items'][0]['due_at']===at(-390));
check($q['items'][2]['overdue_sec']===60);
check($q['items'][4]['due_at']===null&&$q['items'][4]['overdue_sec']===0);
check(!str_contains(json_encode($q),'sensitive'));
check(QueueQuery::$queries===2);
$short=RunBacklog::snapshot(false);
check($short===array_replace($q,['items'=>[]]));
check(!preg_match('/name|buy|pid|vurl|[.*]\*/',implode(',',QueueQuery::$projection)));
Portal::$cfg['tier_hot_min']=10;
check(RunBacklog::snapshot()['due']===4);
Portal::$cfg['tier_enabled']=0;
QueueQuery::$queries=0;
check(RunBacklog::snapshot()['due']===4);
check(QueueQuery::$queries===1);
Portal::$cfg['monitor_enabled']=0;
check(RunBacklog::snapshot()===['enabled'=>0,'due'=>0,'overdue'=>0,'oldest_sec'=>0,'items'=>[]]);
check(QueueQuery::$queries===1);
Portal::$cfg=[];
QueueQuery::$rows=[];
QueueQuery::$sub=[];
for($i=1;$i<=100;++$i)QueueQuery::$rows[]=product($i,660+$i);
QueueQuery::$queries=0;
$q=RunBacklog::snapshot();
check($q['due']===100&&$q['overdue']===100&&$q['oldest_sec']===160);
check(array_column($q['items'],'id')===range(100,81));
check(QueueQuery::$queries===2);
QueueQuery::$rows=[product(1,5,['adapter'=>'bwh','stock'=>1]),product(2,1,['adapter'=>'bwh','p.monitor'=>0])];
check(empty(RunBacklog::snapshot(false)['patrol']));
QueueQuery::$rows[]=product(3,5,['adapter'=>'whmcs']);
$q=RunBacklog::snapshot(false);
check($q['due']===0 && !empty($q['patrol']));
Portal::$cfg['tier_enabled']=0;
check(empty(RunBacklog::snapshot(false)['patrol']));
echo 'run-backlog OK / '.Portal::$n.' assertions / network=0 / writes=0 / notifications=0',PHP_EOL;

