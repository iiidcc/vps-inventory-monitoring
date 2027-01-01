<?php
declare(strict_types=1);
namespace App;

// Standalone: no Laravel bootstrap, database, HTTP client or delivery jobs.
if(PHP_SAPI!=='cli'||class_exists(InventoryPlan::class,false))exit(2);
require_once __DIR__.'/../app/TierPolicy.php';
require_once __DIR__.'/../app/FeedScreen.php';
require_once __DIR__.'/../app/RunMeter.php';
require_once __DIR__.'/../app/InventoryPlan.php';

function time():int{return PlanDB::$now;}
function stamp(int $delta):string{return date('Y-m-d H:i:s',time()+$delta);}
function check(bool $ok,string $label):void{
    if(!$ok)throw new \LogicException($label);
}

final class PlanDB
{
    public static int $now=1800000000;
    public static array $rows=[], $proof=[], $queried=[];
    private array $ids=[];
    public function __construct(private string $table){}
    public static function table(string $table):self{return new self($table);}
    public function __call(string $name,array $args):self{
        check(in_array($name,['join','whereNull','where','orderBy','distinct','whereNotNull','groupBy','selectRaw'],true),'read-only query');
        return $this;
    }
    public function get(array $fields):array{
        if($this->table==='products as p')return self::$rows;
        check($this->table==='vendors','vendors');
        return array_map(static fn($id)=>(object)['id'=>$id,'name'=>'vendor','enabled'=>1,'monitor'=>1,
            'interval_sec'=>600,'adapter'=>'bwh','domains'=>'bwh81.net'],[1,2]);
    }
    public function whereIn(string $field,array $values):self{
        if($field==='product_id')$this->ids=$values;
        return $this;
    }
    public function pluck(string $field,?string $key=null):array|self{
        if($this->table==='subscriptions')return $this;
        check($this->table==='checks'&&$field==='stamp'&&$key==='product_id','cart evidence');
        self::$queried[]=$this->ids;
        return array_intersect_key(self::$proof,array_flip($this->ids));
    }
    public function all():array{return [];}
}
class_alias(PlanDB::class,'Illuminate\Support\Facades\DB');

final class Monitor
{
    public static array $calls=[];
    public static string $body='';
    public static function catalogue(object $v,string $url,?RunMeter $meter):array{
        self::$calls[]=$v->id;
        return ['body'=>self::$body];
    }
}

function product(int $id,int $age,int $hot=0,int $vendor=1):object{
    return (object)['id'=>$id,'vendor_id'=>$vendor,'stock'=>0,'hot'=>$hot,'failures'=>0,'pid'=>(string)$id,
        'vurl'=>"https://bwh81.net/cart.php?a=add&pid=$id",'last_success_at'=>stamp(-$age),
        'checked_at'=>stamp(-$age),'next_at'=>stamp(7200)];
}
function batch(bool $all=false,bool $baseline=false,bool $manual=false):array{
    Monitor::$calls=PlanDB::$queried=[];
    $stats=[];
    $meter=$manual?null:new RunMeter();
    [$patrol,$jobs,$screen]=InventoryPlan::prepare(TierPolicy::DEFAULTS,$all,$baseline,$stats,$meter);
    [$same,$cart]=InventoryPlan::screen($jobs,$screen,$stats,$meter,$manual||$baseline?null:static fn()=>true);
    $cart=array_merge($patrol,$cart);
    $ids=array_column(array_merge($same,$cart),'id');
    $metrics=$meter?->snapshot();
    if($meter)check($metrics['expected']===count($ids),'patrol and product checks have separate counts');
    return [$ids,count($same),$metrics];
}

$allIds=range(1,62);
foreach($allIds as $id){
    PlanDB::$rows[$id]=product($id,10);
    PlanDB::$proof[$id]=stamp(-900);
}
[$ids,,$m]=batch();
check($ids===$allIds&&$m['watch_total']===62,'every sold-out PID reaches the cart queue before normal due time');
check(Monitor::$calls===[]&&PlanDB::$queried===[],'promotions are not gated by catalogue evidence');
check(batch(false,false,true)[0]===[],'manual checks retain their own schedule');
check(count(batch(true,true)[0])===62&&Monitor::$calls===[],'silent baseline is a full pass');
PlanDB::$rows[62]->failures=1;
check(batch()[0]===range(1,61),'respect transport error backoff');
PlanDB::$rows[62]->failures=0;
PlanDB::$now+=60;
foreach(range(1,51) as $i)PlanDB::$rows[$i]->checked_at=stamp(0);
check(array_slice(batch()[0],0,11)===range(52,62),'oldest unchecked tail goes first');
foreach(range(1,51) as $i)PlanDB::$rows[$i]->stock=1;
[$ids,,$m]=batch();
check($ids===range(52,62)&&$m['watch_total']===11&&Monitor::$calls===[],'11 promotional plans, no catalogue, 51 available not due');
PlanDB::$rows=[product(5,130,1),product(3,900),product(2,900),product(8,1000),product(7,10)];
check(batch()[0]===[8,2,3,5,7],'all sold items, oldest first');
check(batch(false,false,true)[0]===[5,8,2,3],'manual ordering unchanged');
echo "patrol-offline OK / 62 plans / network=0 / writes=in-memory / notifications=0\n";
