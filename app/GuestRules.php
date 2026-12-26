<?php
declare(strict_types=1);

namespace App;
use InvalidArgumentException as Bad;

final class GuestRules
{
    public const CHANNELS=['email','telegram','bark','serverchan','pushplus'];
    public static function canonical(string $channel,mixed $raw):string
    {
        if(!is_string($raw)||strlen($raw)>254)throw new Bad('请核对接收信息。');
        $value=trim($raw);
        $ok=match($channel){
            'email'=>filter_var($value,FILTER_VALIDATE_EMAIL)!==false,
            'telegram'=>preg_match('/^[1-9][0-9]{4,15}$/D',$value),
            'bark'=>preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$value),
            'serverchan'=>preg_match('/^SCT[A-Za-z0-9_-]{10,120}$/D',$value),
            'pushplus'=>preg_match('/^[A-Za-z0-9]{32}$/D',$value),
            default=>false
        };
        if(!$ok)throw new Bad('该渠道的接收信息格式不正确，请按示例填写。');
        return $channel==='email'?strtolower($value):$value;
    }

    public static function mask(string $channel,string $value):string
    {
        if($channel==='email'){
            [$local,$host]=explode('@',$value,2);
            return substr($local,0,1).'***@'.substr($host,0,1).'***';
        }
        if($channel==='telegram')return '***'.substr($value,-2);
        return '••••'.substr($value,-3);
    }

    public static function options(array $d,string $key):array
    {
        $id=$d['product_id']??null;
        if(!is_int($id)||$id<1)throw new Bad('请选择有效套餐。');
        $channel=$d['channel']??'';
        if(!is_string($channel))throw new Bad('请选择渠道。');
        $target=self::canonical($channel,$d['target']??null);
        $restock=$d['restock']??false;$drop=$d['price_drop']??false;
        if(!is_bool($restock)||!is_bool($drop)||(!$restock&&!$drop))throw new Bad('请至少选择一种提醒。');
        $period=$d['period']??'yearly';
        if(!in_array($period,['monthly','yearly'],true))throw new Bad('请选择月付或年付。');
        $amount=$d['threshold']??null;
        if(!$drop||$amount==='')$amount=null;
        if($amount!==null&&($amount=PriceWatch::decimal($amount))===null)throw new Bad('价格应大于 0，最多四位小数。');
        return [
            'product_id'=>$id,'channel'=>$channel,
            'target_ref'=>hash_hmac('sha256',"guest-channel\0".$channel."\0".$target,$key),
            'mask'=>self::mask($channel,$target),'restock'=>(int)$restock,'price_drop'=>(int)$drop,
            'period'=>$period,'threshold'=>$amount
        ];
    }

    /** Pure matching: preview cannot enqueue a job, send a message or resolve a recipient. */
    public static function matches(array $prefs,string $event,object $change):bool
    {
        if(($prefs['status']??'')!=='active'||!in_array($prefs['preview']??null,[0,1,'0','1'],true)||
            (int)($change->product_id??0)!==(int)$prefs['product_id'])return false;
        if($event==='restock')return !empty($prefs['restock'])&&($change->old_stock??null)===0&&($change->stock??null)===1;
        if($event!=='price'||empty($prefs['price_drop']))return false;
        $p=(object)['period'=>$prefs['period'],'price_drop'=>$prefs['threshold']===null,'threshold'=>$prefs['threshold']];
        return PriceWatch::qualifies($p,$change);
    }

    public static function sample(array $o,string $name,string $currency,string $cancel):string
    {
        $lines=[];$id=$o['product_id'];
        if($o['restock']&&self::matches($o,'restock',(object)['product_id'=>$id,'old_stock'=>0,'stock'=>1]))$lines[]='补货提醒示例：'.$name.' 已补货。';
        if($o['price_drop'])$lines[]='降价提醒示例：'.$name.'（'.PriceWatch::PERIODS[$o['period']].'）'.
            ($o['threshold']===null?'价格已下降。':'已降至 '.rtrim(rtrim((string)$o['threshold'],'0'),'.').' '.$currency.' 或更低。');
        return implode("\n",$lines)."\n购买：{origin}/go/".$id."\n取消订阅：{origin}".$cancel;
    }
}
