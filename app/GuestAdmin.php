<?php
declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GuestAdmin
{
    private static function owner(Request $r):object
    {
        abort_unless(GuestSubscriptions::supported(),404);
        $u=Portal::account($r);abort_unless($u,401);
        abort_unless(Portal::admin($r,$u)&&Accounts::owner($u),403);
        return $u;
    }

    /** The stored preference is independent of current delivery availability. */
    private static function availability(bool $preview):array
    {
        $site=(bool)Portal::settings()['allow_sub'];
        $alerts=config('app.alerts_enabled')===true;
        $available=$preview?GuestRules::CHANNELS:($alerts?GuestSubscriptions::available():[]);
        return ['preview'=>$preview,'site_enabled'=>$site,'alerts_enabled'=>$alerts,
            'worker_ready'=>$preview||($alerts&&GuestSubscriptions::workerReady()),
            'monitor_enabled'=>!empty(Portal::settings()['monitor_enabled']),
            'available'=>array_values(array_intersect(GuestRules::CHANNELS,$available))];
    }

    public function index(Request $r)
    {
        self::owner($r);
        $preview=GuestSubscriptions::lab();
        $s=GuestSubscriptions::state();
        $channel=trim((string)$r->string('channel'));
        $status=trim((string)$r->string('status'));
        $search=mb_substr(trim((string)$r->string('q')),0,100);
        $q=DB::table('guest_subscriptions as g')->join('products as p','p.id','=','g.product_id')->where('g.preview',(int)$preview);
        $by=(clone $q)->groupBy('g.status')->selectRaw('g.status AS state,count(*) AS n')->pluck('n','state')->all();
        $by+=['active'=>0,'paused'=>0,'cancelled'=>0];
        $by['all']=array_sum($by);
        if($channel!=='')$q->where('g.channel',$channel);
        if($status!=='')$q->where('g.status',$status);
        if($search!=='')$q->where(static function($q)use($search){
            $q->whereRaw('LOCATE(?,p.name)>0',[$search])->orWhere('p.pid',$search);
            if(ctype_digit($search))$q->orWhere('g.id',(int)$search)->orWhere('p.id',(int)$search);
        });
        $total=(clone $q)->count();
        $page=max(1,min((int)ceil($total/20),$r->integer('page',1)));
        $list=$q->orderByDesc('g.id')->forPage($page,20)->get([
            'g.id','g.product_id','p.name as product','p.pid','p.currency','g.channel','g.mask',
            'g.restock','g.price_drop','g.period','g.threshold','g.status','g.created_at','g.updated_at'
        ]);
        foreach($list as $i){
            $i->product=trim(strip_tags($i->product));
            $i->restock=(bool)$i->restock;$i->price_drop=(bool)$i->price_drop;
        }
        return response()->json(self::availability($preview)+['enabled'=>$s['enabled'],'channels'=>$s['channels'],
            'counts'=>$by,'total'=>$total,'page'=>$page,'per_page'=>20,'items'=>$list]);
    }

    public function save(Request $r)
    {
        $u=self::owner($r);
        abort_unless($r->isJson(),415);
        $action=$r->json('action');
        abort_unless(in_array($action,['settings','pause','resume','delete'],true),422,'操作无效。');
        return DB::transaction(static function()use($r,$action,$u){
            $preview=GuestSubscriptions::lab();
            $s=GuestSubscriptions::state(true);
            if($action==='settings'){
                $on=$r->json('enabled');$channels=$r->json('channels');
                abort_unless(is_bool($on)&&is_array($channels)&&array_is_list($channels)&&count($channels)<=5&&
                    !array_filter($channels,static fn($c)=>!in_array($c,GuestRules::CHANNELS,true)),422,'请核对渠道。');
                $channels=array_values(array_intersect(GuestRules::CHANNELS,$channels));
                abort_if($on&&!$channels,422,'至少选择一个可用渠道。');
                if($on){
                    $a=self::availability($preview);
                    abort_unless($a['site_enabled'],422,'请先在系统设置里开启「允许订阅」。');
                    abort_unless(array_intersect($channels,$a['available']),422,'未选择可用渠道，请检查全局投递开关和通知中心配置。');
                }
                if($on!==$s['enabled']||$channels!==$s['channels']){
                    DB::table('guest_controls')->where('id',1)->update(['enabled'=>(int)$on,'channels'=>implode(',',$channels),
                        'revision'=>$s['revision']+1,'updated_at'=>now()]);
                    DB::table('guest_challenges')->where('preview',(int)$preview)->where('revision','<=',$s['revision'])->delete();
                }
                $detail=($on?'启用':'关闭').'游客订阅 · 渠道 '.count($channels);
                $message='游客订阅设置已保存，注册和通知设置未变。';
            }else{
                $ids=$r->json('ids');
                abort_unless(is_array($ids)&&array_is_list($ids)&&$ids&&count($ids)<=100&&
                    !array_filter($ids,static fn($n)=>!is_int($n)||$n<1),422,'请选择 1–100 条记录。');
                $ids=array_unique($ids);
                $q=DB::table('guest_subscriptions')->where('preview',(int)$preview)->whereIn('id',$ids);
                $locked=(clone $q)->orderBy('id')->lockForUpdate()->get(['id','status']);
                abort_unless($locked->count()===count($ids),409,'列表已更新，请刷新后重试。');
                if($action==='delete'){
                    $n=$q->delete();$message="已删除 {$n} 条游客订阅。";
                }else{
                    $pause=$action==='pause';
                    $n=$q->where('status',$pause?'active':'paused')->update(['status'=>$pause?'paused':'active','updated_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u')]);
                    $message=($pause?'已暂停 ':'已恢复 ').$n.' 条记录，已退订的记录不会恢复。';
                }
                $detail=$action.' affected='.$n;
            }
            DB::table('audit')->insert(['actor'=>'uid:'.$u->id,'action'=>'guest_'.$action,'detail'=>$detail,'created_at'=>now()]);
            return response()->json(['message'=>$message]);
        },3);
    }
}
