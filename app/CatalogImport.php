<?php
declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException as Bad;

/** Only server-side catalogue snapshots can supply bulk drafts. No search result is an inventory signal. */
final class CatalogImport
{
    private const BWH = ['bwh88.net','bwh81.net','bandwagonhost.com','www.bandwagonhost.com'];
    private const KEYS = ['cpu','ram','disk','frame','ip4','ip6','flow','bandwidth','route','place','monthly','yearly','currency','price_extra','remark'];

    public static function sourceLinks(object $v,mixed $row,string $pid):array
    {
        if($v->adapter==='bwh')return [];
        $row=(array)$row;
        $out=[];
        foreach(['vurl'=>['monitor_url','check_url','vurl','cart_url'],'buy'=>['buy_url','purchase_url','order_url','cart_url']] as $key=>$aliases){
            foreach($aliases as $alias){
                $url=$row[$alias]??null;
                if(is_string($url)&&self::validUrl($v,$pid,$url,$key==='vurl')){
                    $out[$key]=$url;break;
                }
            }
        }
        return $out;
    }
    private static function validUrl(object $v,string $pid,string $url,bool $check):bool
    {
        if(!Portal::link($url)||!Monitor::target($url,explode(',',$v->domains),$check?$v->adapter:'html',$pid,true))return false;
        parse_str((string)parse_url($url,PHP_URL_QUERY),$args);
        if(isset($args['pid'])&&$args['pid']!==$pid)return false;
        if($check&&array_intersect(['aff','affiliate','ref'],array_keys($args)))return false;
        return !preg_match('~/(?:login|logout|delete|cancel|pay|checkout|admin)(?:[./?]|$)~i',$url);
    }
    private static function aff(object $v):?array
    {
        $raw=ltrim(trim((string)($v->aff??'')),'?');
        if($raw==='')return [];
        if($v->adapter==='bwh'&&ctype_digit($raw))$raw='aff='.$raw;
        $out=[];$seen=['pid'=>1,'a'=>1];
        foreach(explode('&',$raw) as $part){
            if(!preg_match('~^([a-zA-Z0-9_.-]+)=([^#\s]+)$~D',$part,$m))return null;
            $key=strtolower($m[1]);
            if(isset($seen[$key]))return null;
            $seen[$key]=1;$out[$m[1]]=urldecode($m[2]);
        }
        return $out;
    }
    public static function draft(object $v,array $item):array
    {
        $pid=(string)$item['pid'];$src=$item['draft']??[];
        $d=['vendor_id'=>(int)$v->id,'pid'=>$pid,'name'=>$src['name']??$item['name'],'enabled'=>0,'visible'=>0,'monitor'=>0,'notify'=>0,'allow_sub'=>1];
        foreach(self::KEYS as $k)if(isset($src[$k])&&is_scalar($src[$k]))$d[$k]=(string)$src[$k];
        $domains=explode(',',$v->domains);
        $aff=self::aff($v);
        $url=$src['vurl']??''; $buy=$src['buy']??'';
        if($v->adapter==='bwh'){
            $domain=array_values(array_intersect(self::BWH,$domains))[0]??null;
            $url='';$buy='';
            if($domain&&preg_match('/^[1-9]\d*$/D',$pid)){
                $url="https://$domain/cart.php?a=add&pid=$pid";
                if(isset($aff['aff'])&&ctype_digit($aff['aff'])){
                    $buy="https://$domain/aff.php?".http_build_query(['aff'=>$aff['aff'],'pid'=>$pid]+$aff,'','&',PHP_QUERY_RFC3986);
                }
            }
        }else{
            if(!$url&&$v->adapter==='whmcs'&&count($domains)===1&&preg_match('/^[1-9]\d*$/D',$pid)){
                $url='https://'.$domains[0].'/cart.php?a=add&pid='.$pid;
            }
            if(!$buy&&$v->adapter==='whmcs')$buy=$url;
            if($buy&&$aff){
                parse_str((string)parse_url($buy,PHP_URL_QUERY),$current);
                if(array_intersect_key($current,$aff))$buy='';
                else $buy.=(str_contains($buy,'?')?'&':'?').http_build_query($aff,'','&',PHP_QUERY_RFC3986);
            }
            if($aff===null)$buy='';
        }
        if(self::validUrl($v,$pid,$url,true))$d['vurl']=$url;
        if(self::validUrl($v,$pid,$buy,false))$d['buy']=$buy;
        return $d;
    }
    public static function version(object $v,object $s):string
    {
        return hash('sha256',json_encode([$v->id,$v->domains,$v->adapter,$v->aff,$s->revision,$s->checked_at,hash('sha256',$s->items)],JSON_THROW_ON_ERROR));
    }
    public static function present(object $v,array $items):array
    {
        $existing=DB::table('products')->where('vendor_id',$v->id)->whereIn('pid',array_column($items,'pid'))->get(['pid','deleted_at']);
        $known=[];
        foreach($existing as $p)$known[$p->pid]=($known[$p->pid]??true)&&$p->deleted_at!==null;
        $out=[];
        foreach($items as $item){
            $d=self::draft($v,$item);
            $pid=$d['pid'];
            $out[]=['pid'=>$pid,'name'=>$d['name'],'draft'=>$d,'known'=>isset($known[$pid]),
                    'archived'=>$known[$pid]??false,'ready'=>isset($d['vurl'],$d['buy'])&&!empty($item['draft'])];
        }
        return $out;
    }
    public static function add(int $vendorId,mixed $pids,string $version,object $actor):array
    {
        if(!is_array($pids)||!array_is_list($pids)||!$pids||count($pids)>500)throw new Bad('请勾选 1 至 500 个候选套餐');
        $wanted=[];
        foreach($pids as $pid){
            if(!is_string($pid)||$pid===''||mb_strlen($pid)>190||isset($wanted[$pid]))throw new Bad('套餐编号无效或重复');
            $wanted[$pid]=true;
        }
        return DB::transaction(function()use($vendorId,$wanted,$version,$actor){
            $v=DB::table('vendors')->lockForUpdate()->find($vendorId);
            $s=DB::table('discovery_sources')->where('vendor_id',$vendorId)->lockForUpdate()->first();
            if(!$v||!$s||!hash_equals(self::version($v,$s),$version))throw new Bad('商家、推广参数或目录已变化，请刷新后重新选择');
            $items=json_decode($s->items,true,12,JSON_THROW_ON_ERROR);
            $byPid=array_column($items,null,'pid');
            $added=[];$skipped=0;
            foreach(array_keys($wanted) as $key){
                $pid=(string)$key;
                if(!isset($byPid[$pid])||empty($byPid[$pid]['draft']))throw new Bad('所选套餐不在当前目录，请重新读取');
                if(DB::table('products')->where(['vendor_id'=>$vendorId,'pid'=>$pid])->lockForUpdate()->first(['id'])){
                    ++$skipped;continue;
                }
                $d=self::draft($v,$byPid[$pid]);
                if(empty($d['vurl'])||empty($d['buy']))throw new Bad("PID $pid 缺少有效地址，请先单独补齐");
                $added[]=Actions::product($d);
            }
            $n=count($added);
            foreach(array_chunk($added,20) as $chunk){
                DB::table('audit')->insert(['actor'=>$actor->name,'action'=>'catalog_add','detail'=>'vendor #'.$vendorId.' · products #'.implode(',',$chunk),'created_at'=>now()]);
            }
            return ['ok'=>true,'ids'=>$added,'count'=>$n,'skipped'=>$skipped,
                'message'=>"已添加 $n 个套餐草稿".($skipped?"，跳过 $skipped 个已收录套餐":'')];
        },3);
    }
}
