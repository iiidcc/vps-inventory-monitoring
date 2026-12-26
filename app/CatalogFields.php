<?php
declare(strict_types=1);

namespace App;

/** Plain-text draft only. Neither stock, availability, actions nor URLs are imported. */
final class CatalogFields
{
    private const CITIES = [
        'Vancouver'=>'加拿大温哥华','Hong Kong'=>'中国香港','Osaka'=>'日本大阪','Tokyo'=>'日本东京',
        'Amsterdam'=>'荷兰阿姆斯特丹','Singapore'=>'新加坡','Dubai'=>'阿联酋迪拜',
        'Fremont'=>'美国弗里蒙特','Los Angeles'=>'美国洛杉矶','New York'=>'美国纽约','San Jose'=>'美国圣何塞',
    ];
    private const CYCLES = [
        'monthly'=>['月','month','monthly','price_monthly'],
        'yearly'=>['年','year','yearly','annually','annual','price_yearly'],
        'quarterly'=>['季','quarterly','quarter'],
        'semiannually'=>['半年','semiannually','semiannual'],
        'biennially'=>['两年','biennially','biennial'],
        'triennially'=>['三年','triennially','triennial'],
    ];
    private const UNITS = [
        'cpu'=>['vcpu_count vcpus cores cpu_cores vcpu','核'],
        'ram'=>['ram_mb memory_mb','MB','ram_gb memory_gb','GB'],
        'disk'=>['storage_gb disk_gb ssd_gb','GB'],
        'flow'=>['transfer_gb_per_month traffic_gb transfer_gb monthly_traffic_gb','GB'],
        'bandwidth'=>['port_speed_mbps bandwidth_mbps speed_mbps','Mbps'],
    ];
    private const LABELS = [
        'cpu'=>'cpu processor','ram'=>'ram memory','disk'=>'disk storage','flow'=>'flow traffic transfer',
        'bandwidth'=>'bandwidth port_speed','frame'=>'frame virtualization architecture hypervisor',
        'ip4'=>'ip4 ipv4 ipv4_count','ip6'=>'ip6 ipv6 ipv6_count','route'=>'route network_route',
        'remark'=>'remark description summary',
    ];

    private static function clean(mixed $v, int $limit=180):string
    {
        if(!is_scalar($v) || is_bool($v))return '';
        $s=mb_substr((string)$v,0,3000);
        for($i=0;$i<2;++$i)$s=html_entity_decode($s,ENT_QUOTES|ENT_HTML5,'UTF-8');
        $s=preg_replace('~<(script|style|iframe)\b[^>]*>.*?</\1\s*>~isu',' ',$s);
        $s=strip_tags((string)$s);
        $s=preg_replace('~(?:https?://|www\.|javascript:|data:|//)\S*~iu',' ',$s);
        $s=trim((string)preg_replace('/[\p{C}\s<>]+/u',' ',(string)$s));
        return mb_substr(ltrim($s,'=+@'),0,$limit);
    }

    private static function first(array $values,string $keys,int $limit=180):string
    {
        foreach(explode(' ',$keys) as $key){
            $v=self::clean($values[$key]??null,$limit);
            if($v!=='')return $v;
        }
        return '';
    }

    private static function number(string $value):bool
    {
        return (bool)preg_match('/^\d{1,10}(?:\.\d{1,4})?$/D',$value);
    }

    private static function specification(array $fields,string $key):string
    {
        foreach(array_chunk(self::UNITS[$key]??[],2) as [$keys,$unit]){
            $n=self::first($fields,$keys);
            if(!self::number($n) || (float)$n<=0)continue;
            if($key==='ram' && $unit==='MB' && ctype_digit($n) && (int)$n%1024===0)return ((int)$n/1024).'GB';
            if($key==='bandwidth' && (float)$n>=1000)return ((float)$n/1000).'Gbps';
            if($key==='flow' && (float)$n>=1000)return ((float)$n/1000).'TB';
            return $n.$unit;
        }
        return self::first($fields,self::LABELS[$key],$key==='remark'?400:180);
    }

    private static function price(array $offer, array &$prices, array &$currencies):void
    {
        $p=(array)($offer['price']??[]);
        $period=strtolower(self::first($p+$offer,'billing_period period billingcycle cycle'));
        $currency=strtoupper(self::first($p+$offer,'currency currency_code'));
        if($currency!==''&&!preg_match('/^[A-Z]{3}$/D',$currency))return;
        if($currency!=='')$currencies[$currency]=true;
        $fields=(array)($offer['prices']??[])+$p+$offer;
        foreach(self::CYCLES as $cycle=>$aliases){
            [$label]=$aliases;
            $keys=array_slice($aliases,1);
            $amount=self::first($fields,implode(' ',$keys));
            if(in_array($period,$keys,true)){
                $cents=(string)self::first($fields,'amount_cents');
                if(preg_match('/^\d{1,12}$/D',$cents)){
                    $amount=sprintf('%d.%02d',intdiv((int)$cents,100),(int)$cents%100);
                }else{
                    $amount=self::first($fields,'amount price')?:$amount;
                }
            }
            $symbol=['USD'=>'$','EUR'=>'€','CNY'=>'¥','JPY'=>'¥','GBP'=>'£'][$currency]??'';
            $amount=trim((string)preg_replace('~/(?:'.$label.'|'.implode('|',$keys).')$~iu','',$amount));
            if($symbol!==''&&str_starts_with($amount,$symbol))$amount=trim(substr($amount,strlen($symbol)));
            if($currency!==''&&str_starts_with($amount,$currency))$amount=trim(substr($amount,3));
            if(!self::number($amount))continue;
            [$integer,$fraction]=array_pad(explode('.',$amount,2),2,'');
            $amount=((int)$integer).'.'.str_pad(rtrim($fraction,'0'),2,'0');
            $prices[$cycle][$amount]=true;
        }
    }

    /** Accepts a single vendor row or all location/period rows of one PID. */
    public static function extract(mixed $row,object $vendor,string $pid,string $name):array
    {
        if(!preg_match('~^[\p{L}\p{N}_][\p{L}\p{N}_./:-]{0,189}$~uD',$pid))return [];
        $name=self::clean($name,240);
        $draft=['pid'=>$pid,'name'=>$name!==''?$name:'PID '.$pid];
        $bwh=($vendor->adapter??'')==='bwh';
        $variants=is_array($row)&&array_is_list($row)?$row:[$row];
        $values=$places=$centers=$prices=$currencies=[];
        foreach($variants as $entry){
            if(!is_array($entry)&&!is_object($entry))continue;
            $offer=(array)$entry;
            if($bwh&&isset($offer['product_id'])&&self::clean($offer['product_id'])!==$pid)continue;
            $spec=(array)($offer['specifications']??$offer['specs']??$offer['spec']??[])+$offer;
            foreach(self::LABELS as $key=>$aliases){
                $v=self::specification($spec,$key);
                if($v!=='')$values[$key][$v]=true;
            }
            $location=(array)($offer['location']??[]);
            $city=self::first($location+$offer,'city');
            $country=self::first($location+$offer,'country');
            $place=self::first($offer,'place region location');
            if($place==='')$place=($bwh?self::CITIES[$city]??'':'')?:implode(' ',array_unique(array_filter([$country,$city])));
            if($place!=='')$places[$place]=true;
            $center=trim(self::first($location+$offer,'datacenter_id').' '.self::first($location+$offer,'datacenter_name datacenter'));
            if($center!=='')$centers[$center]=true;
            self::price($offer,$prices,$currencies);
        }
        $notes=[];
        foreach($values as $key=>$options){
            if(count($options)===1)$draft[$key]=(string)array_key_first($options);
            else $notes[]='不同选项的 '.$key.' 不一致，需核对';
        }
        if($places)$draft['place']=mb_substr(implode('、',array_keys($places)),0,400);
        if($bwh && $places && !isset($values['route'])){
            $list=array_keys($places);
            $route=count($list)<=3?implode(' / ',$list):implode(' / ',array_slice($list,0,3)).' 等 '.count($list).' 个城市';
            if(count($list)===1&&preg_match('/\bCN2\s+GIA\b/i',$name))$route.=' CN2 GIA';
            $draft['route']=mb_substr($route,0,400);
        }
        if(!isset($values['frame'])&&preg_match('/\b(KVM|OpenVZ|Xen)\b/i',$name,$m))$draft['frame']=$m[1];
        if($centers)$notes[]='数据中心：'.implode('；',array_keys($centers));
        if(count($currencies)>1){
            $notes[]='存在多种币种，价格需核对';
        }else{
            $currency=(string)array_key_first($currencies);
            if($currency!=='')$draft['currency']=$currency;
            $prefix=['USD'=>'$','EUR'=>'€','CNY'=>'¥','JPY'=>'¥','GBP'=>'£'][$currency]??($currency===''?'':$currency.' ');
            $extra=[];
            foreach(self::CYCLES as $key=>[$unit]){
                if(!isset($prices[$key]))continue;
                if(count($prices[$key])!==1){$notes[]=$unit.'付报价不同，需核对';continue;}
                $price=$prefix.array_key_first($prices[$key]);
                if(in_array($key,['monthly','yearly'],true))$draft[$key]=$price.'/'.$unit;
                else $extra[]=$unit.'付 '.$price;
            }
            if($extra)$draft['price_extra']=implode(' · ',$extra);
        }
        if($notes)$draft['remark']=mb_substr(implode('；',array_filter([$draft['remark']??'',...$notes])),0,1600);
        return $draft;
    }
}
