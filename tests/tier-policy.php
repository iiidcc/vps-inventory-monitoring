<?php
declare(strict_types=1);
use App\TierPolicy as T;
require_once __DIR__.'/../app/TierPolicy.php';
$n=0;
$ok=function(bool $test)use(&$n){if(!$test)throw new RuntimeException("tier check $n failed");++$n;};
$c=T::DEFAULTS;
foreach ($c as $key=>$val){
    $ok(T::value($key,(string)$val)===$val);
    $max=match($key){'tier_enabled'=>1,'tier_discovery_min','tier_sync_min'=>10080,default=>1440};
    foreach([-1,$max+1,null,[],1.5,'01','abc','1.2','1e2',true] as $bad){
        try {T::value($key,$bad);$ok(false);}catch(InvalidArgumentException){$ok(true);}
    }
    $ok(T::value($key,$max)===$max);
}
$ok(T::plan($c,375,0,true,true)===['热门缺货',120]);
$ok(T::plan($c,375,0,false,true)===['订阅缺货',300]);
$ok(T::plan($c,375,0,false,false)===['普通缺货',600]);
$ok(T::plan($c,375,1,true,true)===['有货',1800]);
$ok(T::plan($c,375,null,true,true)===['待核实',600]);
$ok(T::plan($c,375,null,true,true,1)[1]===1200);
$now=time();
$p=(object)['stock'=>0,'hot'=>0,'last_success_at'=>date('Y-m-d H:i:s',$now-200),'checked_at'=>date('Y-m-d H:i:s',$now-200),'next_at'=>date('Y-m-d H:i:s',$now+400)];
$ok(T::timing($p,$c,375,false)[2]===$now+400);
$ok(T::timing($p,$c,375,true)[2]===$now+100);
$p->hot=1;$ok(T::timing($p,$c,375,true)[2]===$now-80);
$c['tier_hot_min']=1;$ok(T::timing($p,$c,375,true)[2]===$now-140);
$c['tier_enabled']=0;$ok(T::timing($p,$c,375,true)[2]===$now+175);
$cart=$p->last_success_at;
$ok(T::assess($p,null,$cart,$now)==='missing');
$ok(T::assess($p,0,$cart,$now)==='same');
$ok(T::assess($p,1,$cart,$now)==='changed');
$ok(T::assess($p,0,null,$now)==='recheck');
$ok(T::assess($p,0,date('Y-m-d H:i:s',$now-86400),$now)==='recheck');
$p->failures=1;$ok(T::assess($p,0,$cart,$now)==='unconfirmed');
$p->failures=0;$p->stock=null;$ok(T::assess($p,0,$cart,$now)==='unconfirmed');
echo "tier-policy OK / $n assertions / network=0 / writes=0 / notifications=0\n";

