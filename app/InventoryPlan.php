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
        $jobs=$screen=$direct=$screened=$last=[];
        $stats+=['catalog_requests'=>0,'catalog_failed'=>0,'catalog_ms'=>0,'screened'=>0,'cart_products'=>0,
            'changed'=>0,'missing'=>0,'unconfirmed'=>0,'recheck'=>0,'direct'=>0];
        foreach($products as $p){
            $v=$vendors[$p->vendor_id]??null;
            if(!$v||!$v->enabled||!$v->monitor) continue;
            $sub=isset($subscribed[$p->id]);
            [$tier,$seconds,$at]=TierPolicy::timing($p,$cfg,(int)$v->interval_sec,$sub);
            if(!$all&&$at>$now)continue;
            $job=(object)['id'=>$p->id,'vendor_id'=>$p->vendor_id,'subscribed'=>$sub,'config'=>$cfg,
                'seconds'=>$seconds,'at'=>$at,'expected'=>$p,'supplier'=>$v,'same'=>false];
            $job->meter=$meter;
            $meter?->expect($v);
            $jobs[$p->id]=$job;
            if(!$baseline&&$cfg['tier_enabled']&&FeedScreen::eligible($p,$v))$screen[$v->id][]=$p->id;
        }
        $meter?->pulse(true);
        foreach($screen as $vid=>$ids){
            $v=$vendors[$vid];
            // A lone sold-out plan has no batch saving. Get fresh purchase-page evidence directly.
            if(!$all && $meter && count($ids)===1 && (int)($jobs[$ids[0]]->expected->stock??-1)===0)continue;
            ++$stats['catalog_requests'];
            $start=microtime(true);
            $hints=self::fetch($v,$meter);
            $stats['catalog_ms']+=(int)round(1000*(microtime(true)-$start));
            $last[$vid]=microtime(true);
            if(!$hints)++$stats['catalog_failed'];
            // Repeated corroborations must never extend the 24-hour cart verification deadline.
            $proof=DB::table('checks')->whereIn('product_id',$ids)
                ->where('created_at','>',date('Y-m-d H:i:s',time()-86400))
                ->whereIn('reason',['产品配置表单及付款周期有效','商家明确显示缺货','二次确认有货'])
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
        $stats['direct']=count($direct)-$stats['missing']-$stats['unconfirmed']-$stats['changed']-$stats['recheck'];
        usort($direct,static fn($a,$b)=>[$a->seconds,$a->at,$a->id]<=>[$b->seconds,$b->at,$b->id]);
        return [$screened,$direct,$last];
    }
}
