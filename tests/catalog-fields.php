<?php
declare(strict_types=1);
require_once __DIR__.'/../app/CatalogFields.php';

use App\CatalogFields;
$count=0;
$check=static function (bool $pass,string $why)use(&$count):void{
    ++$count;
    if(!$pass)throw new RuntimeException("catalog-fields: $why");
};
$bwh=(object)['adapter'=>'bwh'];
$json=(object)['adapter'=>'json'];
$title='SPECIAL 40G KVM PROMO V5 - OSAKA CN2 GIA';
$entry=[
    'product_id'=>134,'name'=>$title,'tier_ids'=>['ultra'],'available'=>true,
    'location'=>['country'=>'Japan','city'=>'Osaka','country_code'=>'JP','datacenter_id'=>'JPOS_6','datacenter_name'=>'Equinix OS1'],
    'specifications'=>['storage_gb'=>40,'ram_mb'=>2048,'vcpu_count'=>2,'transfer_gb_per_month'=>500,'port_speed_mbps'=>1500],
    'cart_url'=>'https://example.invalid/cart.php?a=add&pid=134',
];
$list=[];
foreach(['monthly'=>4999,'quarterly'=>13999,'semiannually'=>26999,'annually'=>49999] as $period=>$amount){
    $list[]=$entry+['price'=>['amount_cents'=>$amount,'currency'=>'USD','billing_period'=>$period]];
}
$objects=json_decode(json_encode($list,JSON_THROW_ON_ERROR),false,16,JSON_THROW_ON_ERROR);
$row=CatalogFields::extract($objects,$bwh,'134',$title);
foreach([
    'pid'=>'134','name'=>$title,'cpu'=>'2核','ram'=>'2GB','disk'=>'40GB','bandwidth'=>'1.5Gbps','flow'=>'500GB',
    'place'=>'日本大阪','route'=>'日本大阪 CN2 GIA','remark'=>'数据中心：JPOS_6 Equinix OS1','frame'=>'KVM',
    'monthly'=>'$49.99/月','yearly'=>'$499.99/年','price_extra'=>'季付 $139.99 · 半年付 $269.99','currency'=>'USD',
] as $k=>$v)$check(($row[$k]??null)===$v,"134 $k");
foreach(['ip4','ip6','cart_url','buy','vurl','enabled','visible','monitor','notify','stock','available','vendor_id','rule_json'] as $key){
    $check(!array_key_exists($key,$row),"no invented or unsafe key $key");
}
$check(CatalogFields::extract($list,$bwh,'134',$title)===$row,'objects and arrays');
$check(CatalogFields::extract(array_reverse($list),$bwh,'134',$title)===$row,'order independent cycle names');
$check(CatalogFields::extract([...$list,...$list],$bwh,'134',$title)===$row,'de-duplicate identical rows');
$singular=CatalogFields::extract($objects[1],$bwh,'134',$title);
$check(!isset($singular['monthly'])&&!isset($singular['yearly'])&&$singular['price_extra']==='季付 $139.99','no annualization');
$alt=$list[0];
$alt['available']=false;
$check(CatalogFields::extract($alt,$bwh,'134',$title)===CatalogFields::extract($list[0],$bwh,'134',$title),'no stock inference');
$alt['location']=['country'=>'Japan','city'=>'Tokyo','datacenter_id'=>'JPTY_1'];
$alt['price']['amount_cents']=5000;
$alt['specifications']['ram_mb']=3072;
$combined=CatalogFields::extract([...$list,$alt],$bwh,'134',$title);
$check(!isset($combined['ram'])&&!isset($combined['monthly']),'conflicts not silently selected');
$check($combined['yearly']==='$499.99/年' && $combined['cpu']==='2核','uncontested data kept');
$check(str_contains($combined['place'],'大阪')&&str_contains($combined['place'],'东京'),'all cities');
$check(!str_contains($combined['route'],'CN2'),'no route inference for many locations');
$alt['price']['currency']='CNY';
$mixed=CatalogFields::extract([...$list,$alt],$bwh,'134',$title);
$check(!isset($mixed['currency'])&&!isset($mixed['yearly'])&&!isset($mixed['price_extra']),'no mixed currencies');
$alt['product_id']=999;
$check(CatalogFields::extract([...$list,$alt],$bwh,'134',$title)===$row,'ignore foreign PID');
$check(CatalogFields::extract([],$bwh,'123','')===['pid'=>'123','name'=>'PID 123'],'empty input');
$check(CatalogFields::extract(null,$json,'bad<id>','invalid')===[],'reject invalid ID');
$check(CatalogFields::extract(null,$json,'SKU-1','A')===['pid'=>'SKU-1','name'=>'A'],'null source');
$fields=CatalogFields::extract([
    'specs'=>['processor'=>'1 vCore','memory'=>'4 GiB','storage'=>'30GB SSD','transfer'=>'1TB','port_speed'=>'1Gbps'],
    'region'=>'Osaka','virtualization'=>'KVM','ipv4_count'=>1,'ipv6'=>'/64','network_route'=>'AS123',
    'prices'=>['monthly'=>'22','annual'=>'200.9'],'currency_code'=>'EUR',
    'description'=>'&lt;script&gt;x()&lt;/script&gt;<b>公网</b> https://example.invalid/out <i>测试</i>',
    'notify'=>1,'vendor_id'=>3,'rule_json'=>'unexpected','buy'=>'https://example.invalid/',
],$json,'Pro-2','<img src=x onerror=bad()> <b>Pro 2</b>');
foreach(['cpu'=>'1 vCore','ram'=>'4 GiB','disk'=>'30GB SSD','flow'=>'1TB','bandwidth'=>'1Gbps',
         'place'=>'Osaka','frame'=>'KVM','ip4'=>'1','ip6'=>'/64','route'=>'AS123',
         'monthly'=>'€22.00/月','yearly'=>'€200.90/年','currency'=>'EUR','remark'=>'公网 测试','name'=>'Pro 2'] as $k=>$v){
    $check(($fields[$k]??null)===$v,"generic field $k");
}
$check(!isset($fields['notify'])&&!isset($fields['vendor_id'])&&!isset($fields['rule_json'])&&!isset($fields['buy']),'no privileged keys from vendor');
$odd=CatalogFields::extract(['ram_mb'=>2092,'transfer_gb_per_month'=>2000,'port_speed_mbps'=>2500,'storage_gb'=>0,'yearly'=>'free','currency'=>'USD'],$json,'test',str_repeat('测',700));
$check($odd['ram']==='2092MB','nonstandard RAM not rounded');
$check($odd['flow']==='2TB'&&$odd['bandwidth']==='2.5Gbps','network units');
$check(!isset($odd['disk'])&&!isset($odd['yearly']),'reject ambiguous amounts');
$check(mb_strlen($odd['name'])===240,'title limit');
echo "catalog-fields OK / $count assertions / network=0 / writes=0 / notifications=0",PHP_EOL;
