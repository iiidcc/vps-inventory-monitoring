<?php
declare(strict_types=1);

namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/** Guests never create accounts. Only the CLI worker may send messages. */
final class GuestSubscriptions
{
    public static function lab():bool
    {
        return config('app.preview')===true && config('app.env')==='staging' &&
            config('app.alerts_enabled')===false && !Alerts::enabled() &&
            self::bound('staging');
    }

    private static function bound(string $mode):bool
    {
        $name=config('database.'.$mode.'_database',config('database.connections.mysql.database'));
        return is_string($name)&&$name!==''&&$name===config('database.connections.mysql.database')
            && DB::connection()->getDatabaseName()===$name;
    }

    public static function supported():bool
    {
        return self::lab() || (config('app.preview')===false && config('app.env')==='production'
            && self::bound('production'));
    }

    public static function available():array
    {
        return self::lab()?GuestRules::CHANNELS:Delivery::guestChannels();
    }

    public static function effective(bool $lock=false):array
    {
        $s=self::state($lock);
        $prefs=Portal::settings();
        $s['channels']=$s['enabled']&&$prefs['allow_sub']&&(self::lab()||!empty($prefs['monitor_enabled']))
            ?array_values(array_intersect($s['channels'],self::available())):[];
        $s['enabled']=count($s['channels'])>0;
        return $s;
    }

    public static function unsubscribePath(object $row):string
    {
        if((int)$row->preview!==0||!$row->cancel_cipher||!$row->cancel_digest)
            throw new \LogicException('Missing cancellation reference');
        $token=Crypt::decryptString($row->cancel_cipher);
        if(!preg_match('/^[0-9a-f]{64}$/D',$token)||!hash_equals($row->cancel_digest,hash('sha256',$token)))
            throw new \LogicException('Invalid cancellation reference');
        return '/guest/unsubscribe#'.$token;
    }

    public static function state(bool $lock=false):array
    {
        if(!self::supported())return ['enabled'=>false,'channels'=>[],'revision'=>0];
        $q=DB::table('guest_controls')->where('id',1);
        $r=($lock?$q->lockForUpdate():$q)->first();
        $channels=array_values(array_intersect(GuestRules::CHANNELS,explode(',',(string)($r->channels??''))));
        return ['enabled'=>!empty($r->enabled)&&count($channels)>0,'channels'=>$channels,'revision'=>(int)($r->revision??0)];
    }

    /** A disabled or unscheduled delivery worker must not silently accept new signups. */
    public static function workerReady():bool
    {
        if(self::lab())return true;
        $task=DB::table('monitor_heartbeat')->where('task','delivery')->first();
        $stats=json_decode((string)($task->stats??''),true);
        return is_array($stats)&&array_key_exists('sent',$stats)&&empty($stats['disabled'])&&!isset($stats['error'])
            && strtotime((string)($task->finished_at?:$task->started_at))>=time()-300;
    }

    public static function counts():array
    {
        $s=self::effective();
        if(!$s['enabled']||!Portal::settings()['allow_sub'])return [];
        return DB::table('guest_subscriptions as g')->join('products as p','p.id','=','g.product_id')
            ->join('vendors as v','v.id','=','p.vendor_id')
            ->where(['g.preview'=>(int)self::lab(),'g.status'=>'active','p.enabled'=>1,'p.visible'=>1,'p.monitor'=>1,'p.allow_sub'=>1,
                 'v.enabled'=>1,'v.visible'=>1,'v.monitor'=>1])
            ->when(!self::lab(),static fn($q)=>$q->where(['p.notify'=>1,'v.notify'=>1]))
            ->whereIn('g.channel',$s['channels'])->whereNull('p.deleted_at')->groupBy('g.product_id')
            ->selectRaw('g.product_id AS product_id, COUNT(*) AS n')->pluck('n','product_id')->all();
    }

    public static function protected(array $productIds):bool
    {
        return self::supported() && DB::table('guest_subscriptions')->where('preview',(int)self::lab())->whereIn('product_id',$productIds)
            ->whereIn('status',['active','paused'])->exists();
    }

    private static function gate(Request $r):void
    {
        abort_unless(self::supported(),404);
        abort_unless($r->isJson(),415,'请用页面表单提交。');
        abort_if(Portal::account($r),403,'已登录用户请前往用户中心订阅。');
    }

    private static function binding(Request $r):string
    {
        return hash_hmac('sha256','guest-flow:'.$r->session()->getId(),config('app.key'));
    }

    private static function offer(int $id):?object
    {
        if(!Portal::settings()['allow_sub'])return null;
        return DB::table('products as p')->join('vendors as v','p.vendor_id','=','v.id')
            ->where(['p.id'=>$id,'p.visible'=>1,'p.enabled'=>1,'p.allow_sub'=>1,'p.monitor'=>1,
                'v.enabled'=>1,'v.visible'=>1,'v.monitor'=>1])
            ->when(!self::lab(),static fn($q)=>$q->where(['p.notify'=>1,'v.notify'=>1]))
            ->whereNull('p.deleted_at')->select(['p.id','p.name','p.currency','p.pid','p.vendor_id'])->lockForUpdate()->first();
    }

    public static function currentOffer(array $o):bool
    {
        $p=self::offer((int)($o['product_id']??0));
        return $p&&($o['_offer']??null)===[(int)$p->vendor_id,(string)$p->pid,(string)$p->currency];
    }

    private static function fail(string $why,int $status=422)
    {
        return response()->json(['message'=>$why],$status);
    }

    public function start(Request $r)
    {
        self::gate($r);
        $preview=self::lab();
        try{
            $o=GuestRules::options($r->json()->all(),config('app.key'));
            if(!$preview)$o['target_cipher']=Crypt::encryptString(GuestRules::canonical($o['channel'],$r->json('target')));
        }catch(InvalidArgumentException $e){return self::fail($e->getMessage());}
        $binding=self::binding($r);
        $limits=[['session:'.$binding,12,300],['contact:'.$o['target_ref'],$preview?8:4,600]];
        if(!$preview)$limits[]=['ip:'.hash_hmac('sha256',(string)$r->ip(),config('app.key')),12,600];
        foreach($limits as [$k,$limit,$window]){
            if(RateLimiter::tooManyAttempts('guest:'.$k,$limit))return self::fail('操作过于频繁，请稍后再试。',429);
            RateLimiter::hit('guest:'.$k,$window);
        }
        return DB::transaction(static function()use($o,$binding,$preview){
            $s=self::effective(true);
            if(!$s['enabled']||!in_array($o['channel'],$s['channels'],true))return self::fail('游客订阅或所选渠道已关闭。',403);
            $p=self::offer($o['product_id']);
            if(!$p)return self::fail('套餐不存在或未开放订阅。',404);
            if(!self::workerReady())return self::fail('验证码服务暂停，请稍后再试。',503);
            $o['_offer']=[(int)$p->vendor_id,(string)$p->pid,(string)$p->currency];
            $pending=DB::table('guest_challenges');
            // Ignore expired challenges here; only the inventory worker purges old rows.
            if(!$preview&&((clone $pending)->where('target_ref',$o['target_ref'])->where('issued_at','>',now()->subSeconds(120))->exists()
                ||(clone $pending)->where('preview',0)->where('dispatch','waiting')->where('expires_at','>',now())->offset(29)->limit(1)->first(['challenge'])!==null))
                return self::fail('验证码申请较多，请稍后再试。',429);
            $id=bin2hex(random_bytes(16));$code=(string)random_int(100000,999999);
            $ttl=$preview?300:600;
            $pending->updateOrInsert(['binding'=>$binding],[
                'challenge'=>$id,'proof'=>hash_hmac('sha256',$id.':'.$code,config('app.key')),'revision'=>$s['revision'],
                'preview'=>(int)$preview,'target_ref'=>$o['target_ref'],'issued_at'=>now(),
                'dispatch'=>$preview?'preview':'waiting','code_cipher'=>$preview?null:Crypt::encryptString($code),
                'options'=>json_encode($o,JSON_THROW_ON_ERROR),'attempts'=>0,'expires_at'=>now()->addSeconds($ttl)
            ]);
            $response=['challenge'=>$id,'expires_in'=>$ttl];
            if($preview)$response+=['preview_code'=>$code,'message'=>'示例码仅用于预览，不会发送消息或验证接收人身份。'];
            else $response['message']='申请已提交。请在 10 分钟内填写收到的验证码。';
            return response()->json($response)->header('Cache-Control','no-store');
        },3);
    }

    public function confirm(Request $r)
    {
        self::gate($r);
        $id=$r->json('challenge');$code=$r->json('code');
        if(!is_string($id)||!preg_match('/^[0-9a-f]{32}$/D',$id)||!is_string($code)||!preg_match('/^\d{6}$/D',$code))
            return self::fail('请填写 6 位验证码。');
        $binding=self::binding($r);
        return DB::transaction(static function()use($id,$code,$binding){
            $s=self::effective(true);
            $q=DB::table('guest_challenges')->where(['challenge'=>$id,'binding'=>$binding,'preview'=>(int)self::lab()]);
            $c=(clone $q)->lockForUpdate()->first();
            if(!$c)return self::fail('验证码已失效，请重新获取。',410);
            if(!$s['enabled']||(int)$c->revision!==$s['revision']||strtotime($c->expires_at)<=time()){
                $q->delete();return self::fail('验证码过期或配置已变更，请重新获取。',410);
            }
            if(!self::lab() && !in_array($c->dispatch,['sent','uncertain'],true))
                return self::fail($c->dispatch==='failed'?'验证码发送失败，请稍后重新申请。':'验证码还在处理中，请稍候。');
            if(!hash_equals($c->proof,hash_hmac('sha256',$id.':'.$code,config('app.key')))){
                if($c->attempts>=4){$q->delete();return self::fail('错误次数过多，请重新获取。',410);}
                $q->increment('attempts');return self::fail('验证码不正确，请核对。');
            }
            $q->delete();
            $o=json_decode($c->options,true,10,JSON_THROW_ON_ERROR);
            $p=self::offer($o['product_id']);
            if(!$p||!in_array($o['channel'],$s['channels'],true)||$o['_offer']!==[(int)$p->vendor_id,(string)$p->pid,(string)$p->currency])
                return self::fail('套餐或渠道发生变化，请重新选择。',409);
            unset($o['_offer']);
            $key=array_intersect_key($o,array_flip(['product_id','channel','target_ref']))+['preview'=>(int)self::lab()];
            if(DB::table('guest_subscriptions')->where($key)->exists())
                return self::fail('此套餐和接收渠道已经订阅，请勿重复添加。',409);
            $token=bin2hex(random_bytes(32));$path='/guest/unsubscribe#'.$token;
            $preview=self::lab();
            $o+=['status'=>'active','preview'=>(int)$preview,'cancel_digest'=>hash('sha256',$token),
                'cancel_cipher'=>$preview?null:Crypt::encryptString($token),'created_at'=>now(),'updated_at'=>now()];
            DB::table('guest_subscriptions')->insert($o);
            $result=['preview'=>$preview,'mask'=>$o['mask'],'unsubscribe'=>$path,
                'message'=>$preview?'已保存此订阅，不会发送通知。':'订阅成功，请保存专属退订链接。'];
            if($preview)$result['preview_text']=GuestRules::sample($o,trim(strip_tags($p->name)),(string)$p->currency,$path);
            return response()->json($result)->header('Cache-Control','no-store');
        },3);
    }

    public function cancelPage()
    {
        abort_unless(self::supported(),404);
        return response()->view('guest-cancel',['csrf'=>csrf_token(),'preview'=>self::lab()]);
    }

    public function cancel(Request $r)
    {
        abort_unless(self::supported(),404);
        abort_unless($r->isJson(),415);
        $token=$r->json('token');
        if(!is_string($token)||!preg_match('/^[0-9a-f]{64}$/D',$token))return self::fail('请使用完整的退订链接。');
        $n=DB::table('guest_subscriptions')->where('preview',(int)self::lab())->where('cancel_digest',hash('sha256',$token))
            ->whereIn('status',['active','paused'])->update(['status'=>'cancelled','target_ref'=>null,'mask'=>'已清除',
                'target_cipher'=>null,'cancel_cipher'=>null,'cancel_digest'=>null,'updated_at'=>now()]);
        return response()->json(['message'=>$n?'退订成功，接收信息已清除。':'此链接已失效或已退订。']);
    }
}
