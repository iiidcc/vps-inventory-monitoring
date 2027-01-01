<?php
declare(strict_types=1);
namespace App;

use Illuminate\Support\Facades\DB;

/** One snapshot per vendor, per sweep. A hint has no authority over a cart transition. */
final class InventoryPlan
{
    private static function fetch(object $v,?RunMeter $meter):array
    {
        $hosts=array_map('trim',explode(',',strtolower($v->domains)));
        // Anonymous stock hint only. Never visit affiliate URLs or arbitrary offer URLs.
        $host=array_values(array_intersect(['bwh81.net','bwh88.net','bandwagonhost.com','www.bandwagonhost.com'],$hosts))[0]??null;
        if (!$host) return [];
        try {
            $data=Monitor::catalogue($v,"https://$host/order/catalog.json",$meter);
            return isset($data['body'])?FeedScreen::parse($data['body']):[];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function prepare(array $cfg,bool $all,bool $baseline,array &$stats,?RunMeter $meter=null):array
    {
        $products=DB::table('products as p')->join('vendors as v','p.vendor_id','=','v.id')
            ->whereNull('p.deleted_at')->where('p.enabled',1)->where('p.monitor',1)
            ->where('v.enabled',1)->where('v.monitor',1)
            ->orderBy('p.next_at')->orderBy('p.id')->get(['p.*']);
        $vendors=[];
        foreach(DB::table('vendors')->get(['*']) as $v)$vendors[$v->id]=$v;
        $subscribed=$cfg['tier_enabled']?array_fill_keys(DB::table('subscriptions')->distinct()->pluck('product_id')->all(),true):[];
        if($cfg['tier_enabled'] && class_exists(GuestSubscriptions::class)){
            foreach(GuestSubscriptions::counts() as $id=>$count)if($count>0)$subscribed[$id]=true;
        }
        $now=time();
        $scheduled=PHP_SAPI==='cli' && !$all && !$baseline && $meter!==null;
        $jobs=$screen=$patrol=[];
        $stats+=['catalog_requests'=>0,'catalog_failed'=>0,'catalog_ms'=>0,'screened'=>0,'cart_products'=>0,
            'changed'=>0,'missing'=>0,'unconfirmed'=>0,'recheck'=>0,'direct'=>0];
        foreach($products as $p){
            $v=$vendors[$p->vendor_id]??null;
            if(!$v||!$v->enabled||!$v->monitor) continue;
            $sub=isset($subscribed[$p->id]);
            [$tier,$seconds,$at]=TierPolicy::timing($p,$cfg,(int)$v->interval_sec,$sub);
            // Promotional PIDs may disappear from the feed while still purchasable.
            // Never wait for a catalogue hit (or accept a negative hint) for these carts.
            $watch=$scheduled && $cfg['tier_enabled']
                && isset($p->stock) && (int)$p->stock===0;
            // Permit one early retry of the first transport timeout only when
            // a healthy alternate route has since been established. Preserve
            // normal backoff for HTTP errors, throttling and repeat failures.
            if($scheduled && (int)($p->failures??0)===1 && !empty($p->checked_at)
                && in_array($p->reason??'',['网络错误 28','请求超时'],true)
                && $meter->prefer81((int)$v->id) && $meter->dualCart($v,$p)){
                $at=min($at,strtotime($p->checked_at)+60);
            }
            if($watch){
                $meter->watch($v);
                // Retain error backoff; missing products, challenges and timeouts
                // must not be re-labelled as out of stock or as available.
                if(!empty($p->failures) && $at>$now)continue;
                $at=!empty($p->checked_at)?strtotime($p->checked_at)+60:0;
            }elseif(!$all && $at>$now)continue;
            $job=(object)['id'=>$p->id,'vendor_id'=>$p->vendor_id,'subscribed'=>$sub,'config'=>$cfg,
                'seconds'=>$seconds,'at'=>$at,'expected'=>$p,'supplier'=>$v,'same'=>false,'watch'=>$watch];
            $job->meter=$meter;
            $meter?->expect($v);
            if($watch){
                $patrol[]=$job;
                continue;
            }
            $jobs[$p->id]=$job;
            if(!$baseline && $cfg['tier_enabled'] && FeedScreen::eligible($p,$v)){
                $screen[$v->id][]=$p->id;
            }
        }
        $meter?->pulse(true);
        usort($patrol,static fn($a,$b)=>[$a->at,$a->id]<=>[$b->at,$b->id]);
        $stats['direct']=count($patrol);
        return [$patrol,$jobs,$screen];
    }

    // Never make the patrol wait for a directory. Only use the remaining
    // time for corroboration, then fall back to the original product URLs.
    public static function screen(array $jobs,array $screen,array &$stats,?RunMeter $meter,?callable $admit):array
    {
        $direct=$screened=$last=[];
        $began=$meter?->elapsed()??0;
        foreach($screen as $vid=>$ids){
            $first=$jobs[$ids[0]];
            $v=$first->supplier;
            if($admit){
                if($meter->elapsed()-$began>=10000 || !$admit([$first]))break;
                $v=clone $v;
                $v->timeout_sec=min(5,(int)($v->timeout_sec??5));
            }
            ++$stats['catalog_requests'];
            $start=microtime(true);
            $hints=self::fetch($v,$meter);
            $stats['catalog_ms']+=(int)round(1000*(microtime(true)-$start));
            $last[$vid]=microtime(true);
            if(!$hints)++$stats['catalog_failed'];
            // Repeated corroborations must never extend the 24-hour cart verification deadline.
            $proof=DB::table('checks')->whereIn('product_id',$ids)
                ->where('created_at','>',date('Y-m-d H:i:s',time()-86400))
                ->whereIn('reason',['产品配置表单及付款周期有效','固定周期购买页有效','商家明确显示缺货','二次确认有货'])
                ->whereNotNull('stock')->groupBy('product_id')
                ->selectRaw('product_id, MAX(created_at) AS stamp')->pluck('stamp','product_id');
            foreach($ids as $id){
                $j=$jobs[$id];
                $p=$j->expected;
                $why=TierPolicy::assess($p,$hints[$p->pid]??null,$proof[$id]??null,time());
                if($why==='same'){
                    $j->same=true;
                }else{
                    ++$stats[$why];
                }
            }
        }
        foreach($jobs as $j){
            if($j->same)$screened[]=$j;
            else $direct[]=$j;
        }
        $stats['direct']+=count($direct)-$stats['missing']-$stats['unconfirmed']-$stats['changed']-$stats['recheck'];
        if($admit){
            usort($direct,static fn($a,$b)=>[$a->at,$a->id]<=>[$b->at,$b->id]);
        }else{
            usort($direct,static fn($a,$b)=>[$a->seconds,$a->at,$a->id]<=>[$b->seconds,$b->at,$b->id]);
        }
        return [$screened,$direct,$last];
    }
}
