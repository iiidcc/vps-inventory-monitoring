<?php
namespace App;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException as Bad;
final class Batches{
    public const ACTIONS=['remove_many','restore_many','purge_many','delete_users','delete_vendors','delete_submissions'];
    public static function ids(mixed $raw):array{
        if(!is_array($raw)||!array_is_list($raw)||!$raw||count($raw)>5000)throw new Bad('请选中 1 到 5000 条记录');
        foreach($raw as $id)if(!(is_int($id)||is_string($id))||!preg_match('/^[1-9]\d{0,17}$/D',(string)$id)) throw new Bad('无效编号');
        $ids=array_map('intval',$raw);
        if(count($ids)!==count(array_unique($ids)))throw new Bad('列表有重复编号');
        sort($ids,SORT_NUMERIC);return $ids;
    }
    public static function protectUsers($users,object $actor):void{
        $ids=DB::table('users')->whereNotNull('legacy')->pluck('id')->all();
        foreach(['subscriptions','favorites','submissions','memberships','delivery_jobs'] as $t)
            $ids=array_merge($ids,DB::table($t)->distinct()->pluck('user_id')->all());
        $blocked=array_fill_keys($ids,true);
        foreach($users as $row){
            $row->blocked_reason=($actor->id===$row->id||$row->role==='admin')?'当前账号或管理员':(isset($blocked[$row->id])?'迁移账号或有关联记录':'');
            $row->can_delete=$row->blocked_reason==='';
        }
    }
    public static function protectVendors(array &$vendors):void{
        $used=array_fill_keys(DB::table('products')->distinct()->pluck('vendor_id')->all(),true);
        foreach($vendors as &$v){$v['can_delete']=!isset($used[$v['id']]);$v['blocked_reason']=$v['can_delete']?'':'仍有关联套餐（含回收站）';}
    }
    public static function perform(string $a,mixed $raw,mixed $confirm,object $actor):array{
        $ids=self::ids($raw);$n=count($ids);
        $t=match($a){'delete_users'=>'users','delete_submissions'=>'submissions','delete_vendors'=>'vendors',
            'remove_many','restore_many','purge_many'=>'products',default=>throw new Bad('不支持的操作')};
        $permanent=!in_array($a,['remove_many','restore_many'],true);
        if($permanent&&$confirm!=="永久删除 $n 条")throw new Bad('永久删除需要逐字确认数量');
        $q=DB::table($t)->whereIn('id',$ids);
        $rows=(clone $q)->orderBy('id')->lockForUpdate()->get();
        if($rows->count()!==$n)throw new Bad('记录已变更，整批未提交');
        if($t==='products'){
            foreach($rows as $row)if(($a==='remove_many')!==($row->deleted_at===null))throw new Bad('回收站状态已变化，请刷新后重试');
            if(DB::table('delivery_jobs')->whereIn('product_id',$ids)->where('status','sending')->exists())throw new Bad('有投递尚未结束，请稍后再试');
            if($a==='remove_many'){
                DB::table('delivery_jobs')->whereIn('product_id',$ids)->whereIn('status',['retry','pending'])->update(['status'=>'cancelled','reason'=>'已移至回收站','updated_at'=>now()]);
                $q->update(['deleted_at'=>now()]);
            }elseif($a==='restore_many'){
                $q->update(['deleted_at'=>null,'checked_at'=>null,'next_at'=>null,'last_success_at'=>null,'reason'=>'恢复后待静默校准','failures'=>0]);
            }else{
                if(DB::table('subscriptions')->whereIn('product_id',$ids)->exists()||DB::table('favorites')->whereIn('product_id',$ids)->exists())
                    throw new Bad('所选套餐仍有用户订阅或收藏，请保留在回收站。整批未删除');
                if(class_exists(GuestSubscriptions::class)&&GuestSubscriptions::protected($ids))
                    throw new Bad('所选套餐仍有有效或已暂停的游客订阅，请先在游客订阅中处理。整批未删除');
                DB::table('alert_log')->whereIn('event_id',DB::table('events')->whereIn('product_id',$ids)->select('id'))->delete();
                foreach(['delivery_jobs','checks','events','price_observations','price_history','click_days','clicks'] as $table)
                    DB::table($table)->whereIn('product_id',$ids)->delete();
            }
        }elseif($t==='users'){
            self::protectUsers($rows,$actor);
            foreach($rows as $row)if(!$row->can_delete)throw new Bad($row->blocked_reason.'，整批未删除');
        }elseif($t==='vendors'){
            if(DB::table('products')->whereIn('vendor_id',$ids)->exists())throw new Bad('仍有关联套餐，整批未删除');
            DB::table('discovery_sources')->whereIn('vendor_id',$ids)->delete();
        }
        if($permanent&&$q->delete()!==$n)throw new Bad('条数变化，整批回滚');
        $verb=match($a){'remove_many'=>'移入回收站','restore_many'=>'恢复',default=>'永久删除'};
        foreach(array_chunk($ids,20) as $group)DB::table('audit')->insert(['actor'=>$actor->name,'action'=>$a,'detail'=>$t.' #'.implode(',',$group),'created_at'=>now()]);
        return ['ok'=>true,'count'=>$n,'message'=>"已$verb $n 条"];
    }
}
