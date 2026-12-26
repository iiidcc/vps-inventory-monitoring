<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
require __DIR__.'/../app/PriceWatch.php';
require __DIR__.'/../app/GuestRules.php';
use App\GuestRules as G;
$n=0;
function okGuest($test):void{global $n;if(!$test)throw new LogicException("Guest case $n");++$n;}
$fixtures=['email'=>'test-735@example.com','telegram'=>'99999912345','serverchan'=>'SCTtestasdf12345','bark'=>'abcdTEST12345','pushplus'=>str_repeat('a',32)];
$key=random_bytes(32);
$base=['product_id'=>3,'restock'=>true,'price_drop'=>true,'threshold'=>'27.80','period'=>'yearly'];
foreach($fixtures as $k=>$v){
    $p=G::options($base+['channel'=>$k,'target'=>$v],$key)+['status'=>'active','preview'=>1];
    okGuest(!str_contains(json_encode($p),$v)&&!isset($p['target']));
    okGuest($p['threshold']==='27.8000'&&strlen($p['target_ref'])===64);
    $e=(object)['product_id'=>3,'old_stock'=>0,'stock'=>1];
    okGuest(G::matches($p,'restock',$e));
    $p['preview']=0;okGuest(G::matches($p,'restock',$e));okGuest(!G::matches($p,'restock',(object)['product_id'=>4,'old_stock'=>0,'stock'=>1]));
    $e->stock=null;okGuest(!G::matches($p,'restock',$e));
    $c=(object)['product_id'=>3,'period'=>'yearly','old_amount'=>'28','amount'=>'27.8'];
    okGuest(G::matches($p,'price',$c));
    $c->amount='27.95';okGuest(!G::matches($p,'price',$c));
    $p['threshold']=null;okGuest(G::matches($p,'price',$c));
    $p['status']='paused';okGuest(!G::matches($p,'price',$c));
    $p['status']='cancelled';okGuest(!G::matches($p,'price',$c));
    $s=G::sample($p,'测试套餐','USD','/guest/unsubscribe#abc');
    okGuest(str_contains($s,'{origin}/go/3')&&str_contains($s,'{origin}/guest/unsubscribe#abc')&&!str_contains($s,$v));
}
foreach([['target'=>'bad'],['channel'=>'unknown'],['channel'=>'telegram','target'=>'@a'],['target'=>[]],['restock'=>false,'price_drop'=>false],['threshold'=>'0'],['threshold'=>-2],['period'=>'bogus'],['restock'=>'1'],['product_id'=>0]] as $change){
    try{G::options($change+$base+['target'=>$fixtures['email'],'channel'=>'email'],$key);okGuest(false);}catch(InvalidArgumentException){okGuest(true);}
}
echo "guest-rules OK / $n assertions / network=0 / writes=0 / notifications=0\n";
