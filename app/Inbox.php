<?php
declare(strict_types=1);
namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Inbox
{
    // Only notifications attributable to this account. A change of delivery status
    // creates a new key, so reading "waiting" doesn't hide a later failure.
    public static function items(int $uid, array $products): array
    {
        $names=array_column($products,'name','id');
        $ids=DB::table('subscriptions')->where('user_id',$uid)->whereIn('product_id',array_keys($names))->pluck('product_id');
        $rows=[];
        foreach (['events'=>'stock','price_observations'=>'price','delivery_jobs'=>'delivery','submissions'=>'review'] as $table=>$kind) {
            $q=DB::table($table);
            if ($kind==='review') $q->where('user_id',$uid)->whereIn('status',['approved','rejected']);
            else {
                $q->whereIn('product_id',$ids);
                if ($kind==='price') $q->whereNotNull('old_amount')->whereColumn('amount','<','old_amount');
                if ($kind==='delivery') $q->where('user_id',$uid);
            }
            $time=$kind==='delivery'?'updated_at':'created_at';
            foreach ($q->orderByDesc($time)->orderByDesc('id')->limit(150)->get() as $r) {
                $id=(int)($r->product_id??0);
                $key=$kind.':'.$r->id.':'.($r->status??'');
                $summary=match($kind) {
                    'stock'=>(int)$r->stock===1?'已补货':'已售罄',
                    'price'=>($r->period==='yearly'?'年付':($r->period==='monthly'?'月付':$r->period)).'降价 · '.$r->currency.' '.$r->old_amount.' → '.$r->amount,
                    'delivery'=>$r->kind==='price'?'降价通知':'补货通知',
                    'review'=>$r->status==='approved'?'提交已通过审核':'提交未通过审核'
                };
                $rows[$key]=['key'=>$key,'kind'=>$kind,'title'=>$id?($names[$id]??''):$r->name,
                   'summary'=>$summary,'product_id'=>$id,'at'=>$r->$time,'channel'=>$r->channel??'','status'=>$r->status??'','state'=>'unread'];
            }
        }
        foreach(DB::table('inbox_states')->where('user_id',$uid)->whereIn('item_key',array_keys($rows))->pluck('state','item_key') as $k=>$v)
            if(isset($rows[$k]))$rows[$k]['state']=$v;
        usort($rows,fn($a,$b)=>strcmp($b['at'],$a['at'])?:strcmp($b['key'],$a['key']));
        return $rows;
    }
    public function mark(Request $r)
    {
        $u=Portal::account($r);abort_unless($u,401);
        abort_if(Portal::admin($r,$u),403);
        $in=$r->validate(['keys'=>'required|array|min:1|max:600','keys.*'=>'required|string|max:72|distinct','state'=>'required|in:read,unread,archived']);
        return DB::transaction(function()use($in,$u){
            $products=Portal::products(false,Portal::vendors(false),Portal::settings());
            $owned=array_column(self::items($u->id,$products),'key');
            abort_if(array_diff($in['keys'],$owned),409,'消息已变化，请刷新');
            $now=now();
            $rows=array_map(fn($k)=>['user_id'=>$u->id,'item_key'=>$k,'state'=>$in['state'],'updated_at'=>$now],$in['keys']);
            DB::table('inbox_states')->upsert($rows,['user_id','item_key'],['state','updated_at']);
            return response()->json(['ok'=>true,'changed'=>count($rows)]);
        });
    }
}
