<?php
namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Arr;
final class Portal {
    public static function settings(): array {
        $cfg=(require resource_path('defaults.php'))+TierPolicy::DEFAULTS+[
          'go_seconds'=>3,'go_title'=>'即将前往商家','go_note'=>'请核对套餐和目标网站。','register_open'=>0,'captcha_enabled'=>0,'allow_submit'=>0,'allow_sub'=>1,'monitor_enabled'=>1,'channels'=>'','notification_template'=>'{商家名称} · {套餐名称} 有货啦！'."\n".'购买地址：{go}'
        ];
        foreach(DB::table('settings')->whereIn('k',array_keys($cfg))->pluck('val','k') as $k=>$v){
            if(array_key_exists($k,$cfg)) $cfg[$k]=json_decode($v,true,16,JSON_THROW_ON_ERROR);
        }
        return $cfg;
    }
    public static function account(Request $r): ?object {
        if(!$r->session()->has('uid'))return null;
        $u=DB::table('users')->where('enabled',1)->find((int)$r->session()->get('uid'));
        if(!$u||$u->auth_epoch!==$r->session()->get('epoch')||!Accounts::alive($r,$u)|| (config('app.preview')&&$u->legacy!==null)){
            $r->session()->invalidate();return null;
        }
        return $u;
    }
    public static function vendors(bool $all):array{
        $q=DB::table('vendors')->orderByDesc('sort')->orderBy('id');
        if(!$all)$q->where(['visible'=>1,'enabled'=>1])->select(['id','name','slug','visible','enabled','monitor','interval_sec','notify','website','coupon','description','sort']);
        return $q->get()->map(fn($v)=>(array)$v)->keyBy('id')->all();
    }
    public static function products(bool $all,array $vendors,array $settings):array{
        $q=DB::table('products')->orderByDesc('sort')->orderBy('id');
        if(!$all)$q->where(['enabled'=>1,'visible'=>1])->whereNull('deleted_at')->whereIn('vendor_id',array_keys($vendors));
        $sub=$clicks=[];
        if($all||$settings['tier_enabled']){
          $sub=DB::table('subscriptions')->groupBy('product_id')->pluck(DB::raw('count(*) as n'),'product_id');
          if(class_exists(GuestSubscriptions::class))foreach(GuestSubscriptions::counts() as $pid=>$n)$sub[$pid]=(int)($sub[$pid]??0)+$n;
        }
        if($all){
          $clicks=DB::table('clicks')->pluck('hits','product_id');
        }
        return $q->get()->map(function($p)use($vendors,$all,$settings,$sub,$clicks){
            $v=$vendors[$p->vendor_id];
            $p->companyid=$p->vendor_id;$p->companyname=$v['name'];$p->placename=$p->place;
            [$tier,$interval,$at]=TierPolicy::timing($p,$settings,(int)$v['interval_sec'],!empty($sub[$p->id]));
            $p->stale=(int)($p->last_success_at&&Monitor::stale($p,$interval));
            $p->state=(!$p->monitor||!$p->enabled||!$v['enabled']||!$v['monitor']||!$settings['monitor_enabled'])?'paused':
              ($p->stale?'stale':($p->failures?'unknown':($p->stock===null||!$p->last_success_at?'pending':'ok')));
            if($all){
                $paused=$p->state==='paused'||$p->deleted_at!==null;
                $p->tier_label=$paused?'已暂停':$tier;
                $p->interval_min=(int)ceil($interval/60);
                $p->next_at=$paused||!$at?null:date('Y-m-d H:i:s',$at);
                $p->sub_count=$sub[$p->id]??0;$p->clicks=$clicks[$p->id]??0;}
            else{
               $p->buy=$p->buy?'/go/'.$p->id:'';$p->ceping=$p->ceping?'/ceping/'.$p->id:'';
               $p->allow_sub=(int)($p->allow_sub&&$settings['allow_sub']);
               $p->guest_sub=(int)($p->allow_sub&&(GuestSubscriptions::lab()||($p->notify&&$v['notify'])));
               unset($p->rule_json,$p->vurl,$p->reason,$p->next_at,$p->deleted_at);
            }
            return $p;
        })->all();
    }
    public function home(Request $request,?string $slug=null){
        $settings=self::settings(); $vendors=self::vendors(false);
        $vendor=$slug?(int)(collect($vendors)->firstWhere('slug',$slug)['id'] ?? 0):0;
        if($slug&&!$vendor)abort(404);
        $role=self::account($request)?->role??'guest';
        $guest=GuestSubscriptions::effective();
        $guest['enabled']=$guest['enabled']&&GuestSubscriptions::workerReady();
        $guest['live']=!GuestSubscriptions::lab()&&$guest['enabled'];
        $guest['enabled']=$role==='guest'&&$guest['enabled']&&!empty($settings['allow_sub']);
        $guest['preview']=GuestSubscriptions::lab();$guest['csrf']=$guest['enabled']?csrf_token():'';
        return response()->view('home',compact('settings','vendors','vendor','role','guest'));
    }
    public function catalog(){
        $rows=self::products(false,self::vendors(false),self::settings());
        foreach($rows as $p){$p->buy=(bool)$p->buy;$p->ceping=(bool)$p->ceping;}
        return response()->json($rows);
    }
    public static function link($url):bool{
        return is_string($url)&&strlen($url)<=3200&&preg_match('~^https?://~i',$url)&&filter_var($url,FILTER_VALIDATE_URL)
            && !str_contains($url,chr(92))&&!isset(parse_url($url)['user']);
    }
    public function jump(string $kind,int $id){
        $p=DB::table('products as p')->join('vendors as v','p.vendor_id','=','v.id')->where(['p.id'=>$id,'p.enabled'=>1,'p.visible'=>1,'v.enabled'=>1,'v.visible'=>1])->whereNull('p.deleted_at')->select('p.buy','p.ceping')->first();
        abort_unless($p&&self::link($p->$kind),404);
        if($kind==='buy')return redirect('/go/'.$id);
        return redirect()->away($p->$kind);
    }
    public function loginView(Request $r){
        if($u=self::account($r))return redirect($u->role==='admin'?'/admin':'/user');
        return response()->view('login',['csrf'=>csrf_token(),'error'=>session('error'),'captcha'=>Accounts::challenge(),'register'=>self::settings()['register_open']]);
    }
    public function login(Request $r){
        if(!Accounts::valid($r))return redirect('/login')->with('error','验证码错误或过期');
        $name=trim((string)$r->string('name'));$pw=(string)$r->string('password');
        $key='auth:'.hash('sha256',mb_strtolower($name));
        if(RateLimiter::tooManyAttempts($key,6))return redirect("/login")->with('error','尝试过于频繁，请稍后再试');
        $u=DB::table('users')->where(['enabled'=>1,'name'=>$name])->first();
        $valid=false;
        if($u&&$pw!==''&&strlen($pw)<=512&&(!config('app.preview')||!$u->legacy)){
            $valid=password_verify($pw,$u->password);
            if(!$valid&&$u->legacy&&!config('app.preview')){
                $row=decrypt($u->legacy);
                // One-time compatibility check followed by a salted, native password hash.
                if(isset($row['pass'])&&is_string($row['pass'])&&hash_equals($row['pass'],md5('xiaoming'.$pw))){
                    $valid=DB::table('users')->where('id',$u->id)->where('auth_epoch',$u->auth_epoch)->whereNotNull('legacy')
                      ->update(['password'=>password_hash($pw,PASSWORD_DEFAULT),'legacy'=>null])===1;
                }
            }
        }
        if(!$valid){
            RateLimiter::hit($key,300);Accounts::auditLogin($u?->id,'登录失败');
            return redirect('/login')->with('error','账号或密码不正确，或账号暂不可用');
        }
        RateLimiter::clear($key);
        $dest=session()->pull('goto');$r->session()->regenerate();
        session(['uid'=>$u->id,'epoch'=>$u->auth_epoch]); Accounts::attach($r,$u);
        return redirect($dest&&preg_match('~^/user(?:\?product=[1-9]\d*)?$~D',$dest)?$dest:($u->role==='admin'?'/admin':'/user'));
    }
    public function logout(Request $r){
        if($u=self::account($r)){
            DB::table('devices')->where(['user_id'=>$u->id,'id'=>session('device_id')])->update(['revoked'=>1]);
            Accounts::auditLogin($u->id,'主动退出');
        }
        $r->session()->invalidate();$r->session()->regenerateToken();
        return redirect('/login');
    }
    public function desk(Request $r){
        $u=self::account($r);
        if(!$u){
            $id=$r->integer('product');
            session(['goto'=>$r->is('user')?'/user'.($id>0?'?product='.$id:''):'/admin']);
            return redirect('/login');
        }
        if($r->is('admin')&&$u->role!=='admin')abort(403);
        return response()->view('desk',['role'=>$u->role,'name'=>$u->name,'csrf'=>csrf_token()]);
    }
    public static function admin(Request $r,$u):bool{return $u->role==='admin'&&$r->query('mode')!=='user';}
    public function data(Request $r){
        $u=self::account($r);abort_unless($u,401);$admin=self::admin($r,$u);
        if(!$admin&&$r->query('section')==='sessions'){
            $current=(int)$r->session()->get('device_id');
            $devices=DB::table('devices')->where(['user_id'=>$u->id,'revoked'=>0])
                ->where('last_seen','>=',now()->subMinutes(120))->orderByDesc('last_seen')
                ->get(['id','client','last_seen','created_at'])->map(function($device)use($current){
                    $device->current=(int)$device->id===$current;
                    return $device;
                });
            $logins=DB::table('logins')->where('user_id',$u->id)->orderByDesc('id')->limit(100)->get(['entry','created_at']);
            return response()->json(compact('devices','logins'))->header('Cache-Control','private, no-store');
        }
        $vendors=self::vendors($admin);$s=self::settings();$ps=self::products($admin,$vendors,$s);
        $mine=fn($k)=>DB::table($k)->where('user_id',$u->id)->pluck('product_id')->map(fn($n)=>(int)$n)->all();
        $profile=($u->profile?decrypt($u->profile):[])+['email'=>'','telegram'=>'','bark'=>'','serverchan'=>'','pushplus'=>'','quiet'=>'','notices'=>0];
        foreach(['telegram','bark','serverchan','pushplus'] as $key)if($profile[$key]!=='')$profile[$key]='********';
        $owner=Accounts::owner($u)&&$admin;
        if($admin)Batches::protectVendors($vendors);
        $list=function($t,$n=150)use($admin,$ps,$u){
            $q=DB::table($t)->orderByDesc('id')->limit($n);
            if(!$admin){
                if($t==='submissions')$q->where('user_id',$u->id);
                elseif($t==='events'||$t==='price_history')$q->whereIn('product_id',array_column($ps,'id'))->whereIn('product_id',DB::table('subscriptions')->where('user_id',$u->id)->select('product_id'));
                else return [];
            }
            return $q->get();
        };
        $users=[];
        if($admin&&Accounts::allows($u,'users'))$users=DB::table('users')->select('id','name','enabled','role')->selectSub(DB::table('subscriptions')->selectRaw('COUNT(*)')->whereColumn('user_id','users.id'),'sub_count')->get();
        if($admin)Batches::protectUsers($users,$u);
        $subscriptions=$mine('subscriptions');
        $ids=$admin?array_column($ps,'id'):array_intersect(array_column($ps,'id'),$subscriptions);
        $preferences=null;
        if(!$admin){
            $rules=DB::table('subscription_rules')->where('user_id',$u->id)->whereIn('product_id',$ids)
                ->get(['product_id','restock','price_drop','period','threshold','channels'])->keyBy('product_id');
            $preferences=['rules'=>(object)$rules->all(),'periods'=>PriceWatch::PERIODS,'channels'=>Delivery::PERSONAL,
                'enabled'=>array_values(array_intersect(array_keys(Delivery::PERSONAL),array_map('trim',explode(',',(string)$s['channels']))))];
        }
        $trend=DB::table('events')->whereIn('product_id',$ids)->where('created_at','>=',now()->startOfDay()->subDays(89))
           ->selectRaw('DATE(created_at) AS day, product_id, CAST(SUM(stock=1) AS UNSIGNED) AS restocks, CAST(SUM(stock=0) AS UNSIGNED) AS soldouts')
           ->groupByRaw('DATE(created_at),product_id')->orderBy('day')->get();
        $health=['preview'=>config('app.preview'),'last'=>DB::table('checks')->max('created_at'),'php'=>$admin?PHP_VERSION:'',
            'db'=>$admin?DB::selectOne('SELECT VERSION() AS v')->v:'','checks'=>DB::table('checks')->count(),'events'=>DB::table('events')->count(),
            'notified'=>$admin?DB::table('delivery_jobs')->where('status','sent')->count():0,'delivery'=>(bool)config('app.alerts_enabled')];
        return response()->json([
          'owner'=>$owner,'caps'=>!$admin?[]:($owner?array_keys(Accounts::CAPS):(json_decode(Accounts::group($u)->capabilities,true)?:[])),
          'discovery'=>$admin&&Accounts::allows($u,'monitor')?DiscoverySchedule::all():[],'history'=>['days'=>$trend,'today'=>date('Y-m-d')],'role'=>$admin?'admin':'user','name'=>$u->name,'products'=>$ps,'vendors'=>array_values($vendors),
          'settings'=>$admin?$s:Arr::only($s,['allow_sub','allow_submit','monitor_enabled']),'checks'=>$list('checks',300),
          'events'=>$list('events',300),'prices'=>$list('price_history'),'alerts'=>$owner?$list('delivery_jobs'):[],'subscriptions'=>$subscriptions,'preferences'=>$preferences,
          'favorites'=>$mine('favorites'),'profile'=>$profile,'messages'=>$admin?[]:Inbox::items($u->id,$ps),'health'=>$health,'users'=>$users,'audit'=>$admin&&Accounts::allows($u,'reports')?$list('audit'):[],'submissions'=>(!$admin||Accounts::allows($u,'reviews'))?$list('submissions',5000):[]
        ]);
    }
}
