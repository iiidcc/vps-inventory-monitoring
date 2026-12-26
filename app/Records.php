<?php
declare(strict_types=1);
namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Records
{
    private const SOURCES=[
        'checks'=>['检测记录','created_at',['product_id'=>'套餐 ID','stock'=>'库存','duration_ms'=>'耗时 ms','reason'=>'原因']],
        'logins'=>['登录日志','created_at',['user_id'=>'用户 ID','entry'=>'操作']],
        'audit'=>['操作审计','created_at',['actor'=>'操作人','action'=>'操作','detail'=>'详情']],
        'devices'=>['设备记录','last_seen',['user_id'=>'用户 ID','client'=>'设备','revoked'=>'已撤销']],
    ];
    public static function retention():int {
        $v=(int)DB::table('settings')->where('k','retention_days')->value('val');
        return in_array($v,[30,60,90,180,365],true)?$v:180;
    }
    private static function days(string $source):int {
        return Cleanup::policy()['rules'][$source]['days']??self::retention();
    }
    public static function expired(string $source,int $days) {
        if(!in_array($source,['checks','devices'],true)||!in_array($days,Cleanup::DAYS,true))throw new \InvalidArgumentException('保留周期或来源不合法');
        $q=DB::table($source)->where(self::SOURCES[$source][1],'<',now()->subDays($days));
        return $source==='devices'?$q->where('revoked',1):$q;
    }
    public function screen(Request $r) {
        $u=Portal::account($r);
        if(!$u)return redirect('/login');
        abort_unless(Accounts::owner($u)&&Portal::admin($r,$u),403);
        $source=(string)$r->string('source','checks');
        abort_unless(isset(self::SOURCES[$source]),422);
        $days=self::days($source);
        if($r->isMethod('POST')){
            $op=$r->input('op');
            abort_unless(in_array($op,['policy','remove'],true),422);
            $info=DB::transaction(function()use($r,$op,$u,$source){
                DB::table('settings')->where('k','retention_days')->lockForUpdate()->first();
                if($op==='policy'){
                    abort_if(DB::table('settings')->where('k',Cleanup::POLICY)->exists(),409,'请到数据清理中修改保留时间');
                    $v=$r->validate(['days'=>'required|integer|in:30,60,90,180,365']);
                    DB::table('settings')->updateOrInsert(['k'=>'retention_days'],['val'=>(string)$v['days']]);
                    $msg='已设置保留 '.$v['days'].' 天，未立即清理。';
                } else {
                    abort_unless(in_array($source,['checks','devices'],true),422);
                    $v=$r->validate(['ids'=>'required|array|min:1|max:50','ids.*'=>'required|integer|min:1|distinct','confirm'=>'accepted']);
                    $n=self::expired($source,self::days($source))->whereIn('id',$v['ids'])->delete();
                    abort_if($n!==count($v['ids']),409,'记录已变化，未删除，请刷新');
                    $msg='已删除 '.$n.' 条过期'.self::SOURCES[$source][0].'。';
                }
                DB::table('audit')->insert(['actor'=>$u->name,'action'=>'records_'.$op,'detail'=>$msg,'created_at'=>now()]);
                return $msg;
            });
            return redirect('/manage/records?source='.$source)->with('info',$info);
        }
        [$title,$time,$columns]=self::SOURCES[$source];
        $q=DB::table($source);
        $search=trim((string)$r->string('q'));
        $from=(string)$r->string('from');$to=(string)$r->string('to');
        foreach([$from,$to] as $date)abort_if($date!==''&&(!preg_match('/^\d{4}-\d\d-\d\d$/D',$date)||date('Y-m-d',strtotime($date)?:0)!==$date),422);
        abort_if(($from&&$to&&$from>$to)||mb_strlen($search)>64,422);
        if($from)$q->where($time,'>=',$from.' 00:00:00');
        if($to)$q->where($time,'<=',$to.' 23:59:59');
        if($search!=='')$q->where(function($q)use($columns,$search){
            foreach($columns as $k=>$title)$q->orWhere($k,'like','%'.addcslashes($search,'\\%_').'%');
        });
        $mutable=in_array($source,['checks','devices'],true);
        $cut=now()->subDays($days)->format('Y-m-d H:i:s');
        $expired=$mutable&&$r->boolean('expired');
        if($expired){
            $q->where($time,'<',$cut);
            if($source==='devices')$q->where('revoked',1);
        }
        $total=$q->count();
        $pages=max(1,(int)ceil($total/50));$page=min($pages,max(1,$r->integer('page',1)));
        $rows=$q->orderByDesc('id')->forPage($page,50)->get(['id',$time,...array_keys($columns)]);
        $sources=self::SOURCES;
        return response()->view('records',compact('days','sources','source','title','time','columns','search','from','to','mutable','cut','expired','total','page','pages','rows'));
    }
}
