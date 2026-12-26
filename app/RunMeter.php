<?php
declare(strict_types=1);

namespace App;

/**
 * One meter belongs to exactly one sweep. Fibre callbacks always carry their own
 * vendor ID. Only aggregate numbers and the vendor display name leave memory.
 */
final class RunMeter
{
    private const ZERO = [
        'expected'=>0,'checked'=>0,'skipped'=>0,'available'=>0,'sold'=>0,'unknown'=>0,
        'screened'=>0,'cart_products'=>0,'requests'=>0,'catalog_requests'=>0,'cart_requests'=>0,
        'redirects'=>0,'retries'=>0,'confirmations'=>0,'errors'=>0,
        'watch_total'=>0,'watch_done'=>0,'deferred'=>0,
    ];
    private array $vendors=[];
    private array $times=[];
    private array $routes=[];
    private int $start;
    private int $lastFlush=0;

    public function __construct(private readonly ?\Closure $sink=null)
    {
        $this->start=hrtime(true);
    }

    public function elapsed():int
    {
        return (int)round((hrtime(true)-$this->start)/1e6);
    }

    private function register(object $vendor):void
    {
        $id=(int)$vendor->id;
        if(!isset($this->vendors[$id])){
            $name=trim(strip_tags((string)($vendor->name??'')));
            $this->vendors[$id]=['id'=>$id,'name'=>mb_substr($name!==''?$name:'商家 #'.$id,0,250)]+self::ZERO;
            $this->times[$id]=[];
        }
    }

    public function expect(object $vendor):void
    {
        $this->register($vendor);
        ++$this->vendors[(int)$vendor->id]['expected'];
    }

    public function watch(object $vendor):void
    {
        $this->register($vendor);
        ++$this->vendors[(int)$vendor->id]['watch_total'];
    }

    public function defer(int $vendor):void
    {
        --$this->vendors[$vendor]['expected'];
        ++$this->vendors[$vendor]['deferred'];
    }

    public function watched(int $vendor):void
    {
        ++$this->vendors[$vendor]['watch_done'];
    }

    // Only scheduled runs may learn host preference. No inherited inventory or URLs.
    private array $prefer81=[];
    private array $switched=[];
    public function learn(array $recent,int $now):void
    {
        $this->prefer81=[];
        foreach($recent as $row){
            $end=strtotime((string)($row->finished_at??''));
            if(!$end||$end>$now||$now-$end>=900)continue;
            $metrics=json_decode((string)$row->metrics,true,12);
            foreach($metrics['vendors']??[] as $v){
                $id=(int)$v['id'];
                if(isset($this->prefer81[$id]))continue;
                $t=$v['transport']??[];
                $fails=$tries=$err81=0;
                foreach($t as $key=>$stat){
                    if(str_starts_with($key,'bwh88.net main '))$tries+=(int)$stat['n'];
                    if(preg_match('~^bwh88\.net main E(?:28:(?:connect|tls|wait_first_byte)|7)$~D',$key))$fails+=(int)$stat['n'];
                    if(preg_match('~^bwh81\.net (?:main|retry)(?:-redirect)? (?:E|HTTP[45])~',$key))$err81+=(int)$stat['n'];
                }
                if($err81||($v['unknown']??0)||($v['skipped']??0)){
                    $this->prefer81[$id]=false;continue;
                }
                // A healthy main-only follow-up on 81 doesn't extend the original TTL.
                if(!$tries)continue;
                $recovered=$t['bwh81.net retry HTTP200']['n']??0;
                $this->prefer81[$id]=($row->status==='success'&&$fails>=2&&$fails*4>=$tries&&$recovered>=$fails);
            }
        }
    }

    public function prefer81(int $vendor):bool
    {
        return $this->prefer81[$vendor]??false;
    }

    public function switch81(int $vendor):void
    {
        $this->switched[$vendor]=($this->switched[$vendor]??0)+1;
    }

    /** Bounded labels only: no URLs, body, IPs, cookies, private hosts or product data. */
    public function trace(int $vendor,string $host,bool $catalogue,int $hop,int $retry,
                          int $us,int $code,int $errno,int $tcp,int $tls,int $first):void
    {
        if(!isset($this->vendors[$vendor]) || !in_array($host,['bwh81.net','bwh88.net','bandwagonhost.com','www.bandwagonhost.com'],true))return;
        if(!$catalogue&&$host==='bwh81.net'&&($errno!==0||$code>=400))$this->prefer81[$vendor]=false;
        $leg=$catalogue?'feed':($retry?'retry':'main');
        if($hop)$leg.='-redirect';
        $type=match(true){
            $errno===28=>'E28:'.match(true){
                $first>0=>'body',$tls>0=>'wait_first_byte',$tcp>0=>'tls',default=>'connect'
            },
            $errno!==0=>'E'.$errno,default=>'HTTP'.$code
        };
        $key=$host.' '.$leg.' '.$type;
        $this->routes[$vendor][$key]??=['n'=>0,'ms'=>0,'max_ms'=>0];
        $v=&$this->routes[$vendor][$key];
        $ms=(int)round($us/1000);
        ++$v['n'];
        $v['ms']+=$ms;
        $v['max_ms']=max($v['max_ms'],$ms);
    }

    /** Attempts are counted at the transfer boundary, not when a URL gets rejected. */
    public function http(int $vendor,bool $catalogue,int $micros,int $code,int $error,
                         int $hop,int $retry,bool $confirm):void
    {
        if(!isset($this->vendors[$vendor]))return;
        $x=&$this->vendors[$vendor];
        ++$x['requests'];
        ++$x[$catalogue?'catalog_requests':'cart_requests'];
        if($hop>0)++$x['redirects'];
        elseif($retry>0)++$x['retries'];
        elseif($confirm)++$x['confirmations'];
        if($error!==0 || $code===0 || $code>=400)++$x['errors'];
        $this->times[$vendor][]=max(0,$micros);
        $this->pulse();
    }

    /** Only once, after transaction retries, associated with the original job. */
    public function product(int $vendor,bool $same,array $result):void
    {
        if(!isset($this->vendors[$vendor]))return;
        $x=&$this->vendors[$vendor];
        if(!empty($result['skipped']))++$x['skipped'];
        else{
            ++$x['checked'];
            ++$x[$same?'screened':'cart_products'];
            ++$x[match($result['stock']??null){1=>'available',0=>'sold',default=>'unknown'}];
        }
        $this->pulse();
    }

    public function pulse(bool $force=false):void
    {
        if(!$this->sink)return;
        $now=$this->elapsed();
        if(!$force && $now-$this->lastFlush<2000)return;
        $this->lastFlush=$now;
        ($this->sink)($this);
    }

    private static function describe(array $row,array $times):array
    {
        $n=count($times);
        sort($times,SORT_NUMERIC);
        // Minimum avoided purchase-page calls minus the real cost of the directory.
        $row['saved']=$row['screened']-$row['catalog_requests'];
        $row['avg_ms']=$n?round(array_sum($times)/$n/1000,1):null;
        $row['p95_ms']=$n?round($times[(int)ceil($n*.95)-1]/1000,1):null;
        $row['max_ms']=$n?round($times[$n-1]/1000,1):null;
        return $row;
    }

    public function snapshot():array
    {
        $total=self::ZERO;
        $list=[];
        $all=[];
        foreach($this->vendors as $id=>$vendor){
            foreach($total as $key=>$v)$total[$key]+=$vendor[$key];
            $item=self::describe($vendor,$this->times[$id]);
            if(isset($this->routes[$id]))$item['transport']=$this->routes[$id];
            if(isset($this->switched[$id]))$item['preferred_81']=$this->switched[$id];
            $list[]=$item;
            foreach($this->times[$id] as $micros)$all[]=$micros;
        }
        return self::describe($total,$all)+['vendors'=>$list];
    }
}
