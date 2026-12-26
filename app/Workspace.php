<?php
namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Database\QueryException;
use InvalidArgumentException as Bad;
final class Workspace{
    public const SECRET_LABELS=['telegram_token'=>'Telegram Bot Token','telegram_channel'=>'Telegram 频道 ID','wecom'=>'企业微信机器人地址','dingtalk'=>'钉钉机器人地址','dingtalk_secret'=>'钉钉签名密钥','feishu'=>'飞书机器人地址','feishu_secret'=>'飞书签名密钥','webhook'=>'自定义 HTTPS Webhook','webhook_hosts'=>'允许的 Webhook 域名（逗号分隔）'];
    public const DICT=['category'=>'产品分类','region'=>'国家 / 地区','place'=>'机房','route'=>'线路','tag'=>'标签','architecture'=>'架构'];
    private const PERSONAL=['preferences'=>'订阅规则','sessions'=>'登录与设备','recover'=>'密码恢复'];
    private const MANAGEMENT=['reports'=>'运营统计','groups'=>'角色和用户组','catalog'=>'分类与机房','pricing'=>'多周期价格','affiliate'=>'批量推广链接','import'=>'Excel 表格','channels'=>'渠道配置','sessions'=>'登录日志','system'=>'运行与版本'];
    private const ROUTE=['subscription'=>'preferences','recovery'=>'recover','revoke'=>'sessions','group'=>'groups','assign'=>'groups','dropgroup'=>'groups','dictionary'=>'catalog','dropdict'=>'catalog','metadata'=>'pricing','aff_preview'=>'affiliate','aff_apply'=>'affiliate','xlsx'=>'import','xlsx_apply'=>'import','secrets'=>'channels','preview_notice'=>'channels','prune'=>'system','queue_update'=>'system','cancel_update'=>'system'];
    private static function check($flag,string $msg='请核对填写的内容'):void{if(!$flag)throw new Bad($msg);}
    private static function secrets():array{
        $raw=DB::table('settings')->where('k','delivery_secrets')->value('val');
        return $raw?decrypt($raw):[];
    }
    private static function text(Request $r,string $k,int $max=120):string{
        $v=$r->input($k)??'';self::check(is_string($v)&&mb_strlen($v)<=$max&&!preg_match('/[\x00-\x1f\x7f]/u',$v),'字段过长或格式错误');return trim($v);
    }
    // A host-maintained catalogue outside the web root. A request is data, never a command.
    public static function release():array{
        $none=['offer'=>null,'queued'=>false];
        if(!config('app.preview')||config('app.env')!=='staging'||DB::connection()->getDatabaseName()!==config('database.staging_database'))return $none;
        if(!is_file(base_path('approved-update.json'))||!is_file(base_path('release.json')))return $none;
        $offer=json_decode(file_get_contents(base_path('approved-update.json')),true);
        $installed=json_decode(file_get_contents(base_path('release.json')),true);
        if(!is_array($offer)||!isset($offer['from'],$offer['version'],$offer['sha256'])||
           ($installed['version']??null)!==$offer['from']||!is_string($offer['version'])||
           !preg_match('/^\d+\.\d+\.\d+(?:-rc\.\d+)?$/D',$offer['version'])||
           !version_compare($offer['version'],$offer['from'],'>')||
           !is_string($offer['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$offer['sha256']))return $none;
        $state=json_decode((string)DB::table('settings')->where('k','staging_release')->value('val'),true);
        return ['offer'=>$offer,'queued'=>($state['expires']??0)>time()&&($state['digest']??'')===$offer['sha256']];
    }
    public function screen(Request $r,string $area){
        $u=Portal::account($r);if(!$u)return redirect('/login');
        $admin=$area==='manage';
        if($admin)abort_unless(Accounts::owner($u),403);
        $tabs=$admin?self::MANAGEMENT:self::PERSONAL;
        $tab=(string)$r->string('tab',array_key_first($tabs));abort_unless(isset($tabs[$tab]),404);
        $products=DB::table('products')->whereNull('deleted_at')->orderByDesc('sort')->orderBy('id');
        if(!$admin)$products->whereIn('id',DB::table('subscriptions')->where('user_id',$u->id)->select('product_id'));
        $items=$products->get(['id','vendor_id','pid','name','currency','place','route','yearly','monthly'])->keyBy('id');
        $view=compact('u','area','admin','tabs','tab','items');
        if($tab==='preferences')$view['rules']=DB::table('subscription_rules')->where('user_id',$u->id)->get()->keyBy('product_id');
        if($tab==='sessions'){
            $q=DB::table('logins as l')->leftJoin('users as u','l.user_id','=','u.id')->orderByDesc('l.id');
            if(!$admin)$q->where('l.user_id',$u->id);
            $view['logins']=$q->limit(100)->get(['l.entry','l.created_at','u.name']);
            $view['devices']=DB::table('devices')->where(['user_id'=>$u->id,'revoked'=>0])->where('last_seen','>=',now()->subMinutes(120))->orderByDesc('last_seen')->get();
        }
        if($tab==='reports'){
            $subs=DB::table('subscriptions')->selectRaw('product_id,COUNT(*) n')->groupBy('product_id')->pluck('n','product_id');
            if(class_exists(GuestSubscriptions::class)){
                foreach(GuestSubscriptions::counts() as $id=>$count){
                    if($count>0)$subs[$id]=(int)($subs[$id]??0)+$count;
                }
            }
            $hits=DB::table('clicks')->pluck('hits','product_id');
            $change=DB::table('events')->where('created_at','>=',now()->subDays(30))->where('stock',1)->groupBy('product_id')->pluck(DB::raw('count(*) as n'),'product_id');
            $view+=compact('subs','hits','change');
            $view['stats']=['启用用户'=>DB::table('users')->where('enabled',1)->count(),'近 30 天注册'=>DB::table('logins')->where('entry','新用户注册')->where('created_at','>=',now()->subDays(30))->count(),
                '有效订阅'=>$subs->sum(),'历史点击'=>$hits->sum(),'今日点击'=>DB::table('click_days')->where('day',date('Y-m-d'))->sum('hits'),
                '近 30 天补货'=>$change->sum(),'待投递'=>DB::table('delivery_jobs')->whereIn('status',['pending','retry'])->count(),'失败 / 待确认'=>DB::table('delivery_jobs')->whereIn('status',['failed','uncertain'])->count()];
            $view['counts']=DB::table('delivery_jobs')->selectRaw('channel,status,count(*) n')->groupBy('channel','status')->get();
            $view['uptime']=DB::table('checks as c')->join('products as p','p.id','=','c.product_id')->join('vendors as v','v.id','=','p.vendor_id')
                ->selectRaw('v.id,v.name,COUNT(*) total, COUNT(c.stock) success, ROUND(AVG(c.duration_ms)) ms')->where('c.created_at','>=',now()->subDays(7))->groupBy('v.id','v.name')->get();
        }
        if($tab==='groups'){
            $view['groups']=DB::table('account_groups')->get()->keyBy('id');
            $view['people']=DB::table('users')->where('id','!=',$u->id)->whereNull('legacy')->get(['id','name','role']);
            $view['membership']=DB::table('memberships')->pluck('group_id','user_id');
        }
        if($tab==='pricing'||$tab==='catalog'){
            $view['terms']=DB::table('dictionaries')->orderBy('label')->get()->groupBy('kind');
            $view['selected']=$items->get($r->integer('id'))??$items->first();
            if($p=$view['selected']){
                $view['meta']=DB::table('product_meta')->where('product_id',$p->id)->first();
                $view['samples']=DB::table('price_observations')->where('product_id',$p->id)->orderByDesc('id')->limit(25)->get();
            }
        }
        if($tab==='affiliate')$view['vendors']=DB::table('vendors')->get(['id','name','adapter']);
        if($tab==='channels'){
            $view['saved']=array_keys(self::secrets());
            $view['channelCheck']=DeliveryTransport::inspect(self::secrets(),$u->profile?decrypt($u->profile):[]);
        }
        if($tab==='system'){
            $view+=self::release();
            $view['tasks']=DB::table('monitor_heartbeat')->get();
            $view['checks']=DB::table('checks')->max('created_at');
            $view['releases']=is_file(base_path('release.json'))?json_decode(file_get_contents(base_path('release.json')),true):[];
            $view['pending']=DB::table('delivery_jobs')->whereIn('status',['pending','retry','sending'])->count();
        }
        return response()->view('workspace',$view);
    }
    public function workbook(Request $r){
        $u=Portal::account($r);abort_unless(Accounts::owner($u),403);
        $rows=DB::table('products')->whereNull('deleted_at')->orderByDesc('sort')->orderBy('id')->limit(501)->get();
        abort_if(count($rows)>500,422,'最多导出 500 条，请使用筛选 CSV');
        $bytes=Workbook::export($rows->map(fn($p)=>(array)$p)->all());
        return response($bytes,200,['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition'=>'attachment; filename="stock-products.xlsx"']);
    }
    private static function proposal(Request $r):array{
        $v=DB::table('vendors')->find($r->integer('vendor_id'));
        $id=self::text($r,'aff',32);
        self::check($v&&$v->adapter==='bwh'&&preg_match('/^\d{1,20}$/D',$id),'请选择搬瓦工商家并填写纯数字 AFF');
        $updates=[];
        foreach(DB::table('products')->where('vendor_id',$v->id)->whereNull('deleted_at')->orderBy('id')->get() as $p){
            $url=parse_url($p->buy);
            if(!is_array($url)||($url['path']??null)!=='/aff.php'||!in_array(strtolower($url['host']??''),explode(',',$v->domains),true))continue;
            parse_str($url['query']??'',$q);
            if(($q['pid']??'')!==$p->pid||(string)($q['aff']??'')===$id||preg_match_all('~(?:\?|&)aff=\d+(?=&|#|$)~D',$p->buy)!==1)continue;
            $updates[]=['id'=>$p->id,'name'=>$p->name,'old'=>$p->buy,'buy'=>preg_replace_callback('~([?&]aff=)\d+(?=&|#|$)~D',fn($a)=>$a[1].$id,$p->buy)];
        }
        self::check(count($updates)>0,'没有需要替换的标准推广链接。非标准链接不会修改。');
        return $updates;
    }
    private static function prepare(Request $r,$u,$action,$rows):array{
        $token=bin2hex(random_bytes(16));$r->session()->put('worksheet',['token'=>$token,'action'=>$action,'uid'=>$u->id,'expires'=>time()+600,'rows'=>$rows]);
        return ['review'=>['token'=>$token,'rows'=>$rows,'action'=>$action]];
    }
    private static function apply(Request $r,$u,$action):void{
        $p=$r->session()->pull('worksheet');
        self::check($p&&$p['uid']===$u->id&&$p['action']===$action&&$p['expires']>time()&&hash_equals($p['token'],self::text($r,'ticket')),'草稿已过期，请重新预览');
        self::check($r->integer('count')===count($p['rows']),'请核对变更数量');
        foreach($p['rows'] as $item){
            if($action==='aff_apply'){
                $row=DB::table('products')->whereNull('deleted_at')->lockForUpdate()->find($item['id']);
                self::check($row&&$row->buy===$item['old'],'预览后记录有变化，已整批回滚');
                DB::table('products')->where('id',$row->id)->update(['buy'=>$item['buy']]);
            }else{
                $item['visible']=$item['monitor']=$item['notify']=$item['enabled']=0;
                Actions::product($item);
            }
        }
    }
    private static function process($r,$u,$a):array{
        $id=$r->integer('id');
        switch($a){
            case 'subscription':
                PriceWatch::save($u->id,$id,$r->only(['period','price_drop','restock','threshold','channels'])+['channels'=>[]]);break;
            case 'recovery':return ['code'=>Accounts::resetCode($u,$r)];
            case 'revoke':
                self::check($id!==session('device_id'),'当前设备请使用退出按钮');
                self::check(DB::table('devices')->where(['user_id'=>$u->id,'id'=>$id,'revoked'=>0])->update(['revoked'=>1]),'该设备已退出');break;
            case 'group':
                $name=self::text($r,'name',90);$caps=$r->input('caps',[]);
                self::check($name&&is_array($caps)&&!array_diff($caps,array_keys(Accounts::CAPS)),'请检查用户组功能范围');
                DB::table('account_groups')->updateOrInsert(['name'=>$name],['capabilities'=>json_encode(array_values($caps))]);break;
            case 'assign':
                $user=DB::table('users')->whereNull('legacy')->lockForUpdate()->find($id);
                self::check($user&&$id!==$u->id,'不能变更当前账号或原始迁移账号');
                $gid=$r->integer('group_id');
                if($gid===0){
                    self::check($user->role!=='admin','管理员须先降为普通用户，才能解除限制组');
                    DB::table('memberships')->where('user_id',$id)->delete();
                }else{
                    self::check(DB::table('account_groups')->find($gid));
                    DB::table('memberships')->updateOrInsert(['user_id'=>$id],['group_id'=>$gid]);
                }
                DB::table('users')->where('id',$id)->increment('auth_epoch');break;
            case 'dropgroup':
                self::check(!DB::table('memberships')->where('group_id',$id)->exists(),'该组仍有用户');
                self::check(DB::table('account_groups')->where('id',$id)->delete());break;
            case 'dictionary':
                $kind=self::text($r,'kind');$label=self::text($r,'label');
                self::check(isset(self::DICT[$kind])&&$label!=='');
                DB::table('dictionaries')->insert(compact('kind','label'));break;
            case 'dropdict':
                self::check(DB::table('dictionaries')->where('id',$id)->delete());break;
            case 'metadata':
                $p=DB::table('products')->whereNull('deleted_at')->lockForUpdate()->find($id);self::check($p,'套餐不存在');
                $cycles=[];
                foreach(PriceWatch::PERIODS as $key=>$label){
                    $value=self::text($r,$key,40);if($value==='')continue;
                    self::check(($cycles[$key]=PriceWatch::decimal($value))!==null,'请输入大于零的金额，最多四位小数');
                }
                $meta=['region'=>self::text($r,'region'),'architecture'=>self::text($r,'architecture'),'tags'=>self::text($r,'tags',480),'category'=>self::text($r,'category'),'cycle_prices'=>json_encode($cycles)];
                DB::table('product_meta')->updateOrInsert(['product_id'=>$id],$meta);
                DB::table('products')->where('id',$id)->update(['place'=>self::text($r,'place',400),'route'=>self::text($r,'route',400)]);
                break;
            case 'aff_preview':return self::prepare($r,$u,'aff_apply',self::proposal($r));
            case 'xlsx':
                $file=$r->file('xlsx');self::check($file&&$file->isValid()&&$file->getSize()<=4194304,'请选择不超过 4 MiB 的工作簿');
                $rows=Workbook::read($file->getRealPath());self::check($rows,'工作簿没有数据');
                return self::prepare($r,$u,'xlsx_apply',$rows);
            case 'aff_apply':case 'xlsx_apply':self::apply($r,$u,$a);break;
            case 'secrets':
                $s=self::secrets();$clear=$r->input('forget',[]);
                self::check(is_array($clear));
                foreach(self::SECRET_LABELS as $k=>$label){
                    $value=self::text($r,$k,1600);
                    if(in_array($k,$clear,true)){unset($s[$k]);continue;}
                    if($value==='')continue;
                    if(in_array($k,['wecom','dingtalk','feishu','webhook'],true))self::check(Portal::link($value)&&str_starts_with($value,'https://'),'机器人仅接受 HTTPS 地址');
                    $s[$k]=$value;
                }
                DB::table('settings')->updateOrInsert(['k'=>'delivery_secrets'],['val'=>encrypt($s)]);break;
            case 'preview_notice':
                $p=DB::table('products')->whereNull('deleted_at')->find($id);self::check($p);
                $v=DB::table('vendors')->find($p->vendor_id);
                return ['sample'=>Alerts::render(Portal::settings()['notification_template'],$p,$v,config('app.url'))];
            case 'queue_update':case 'cancel_update':
                $catalog=self::release();$offer=$catalog['offer'];
                self::check($offer&&hash_equals($offer['sha256'],self::text($r,'sha256',64)),'可用版本已变更，请刷新');
                if($a==='cancel_update'){
                    DB::table('settings')->where('k','staging_release')->delete();
                    return ['info'=>'已撤回升级申请。已开始的维护操作不受影响。'];
                }
                self::check($offer['version']===self::text($r,'version',60),'请逐字输入目标版本号');
                DB::table('settings')->updateOrInsert(['k'=>'staging_release'],['val'=>json_encode(['digest'=>$offer['sha256'],'expires'=>time()+1800])]);
                return ['info'=>'已申请测试站升级，30 分钟内需由维护端复核。尚未替换文件。'];
            case 'prune':
                $days=$r->integer('days');
                self::check(in_array($days,[30,60,90,180,365],true),'保留天数无效');
                $limit=now()->subDays($days);
                $n=DB::table('checks')->where('created_at','<',$limit)->delete();
                $n+=DB::table('devices')->where('last_seen','<',$limit)->delete();
                return ['info'=>"已清理 $n 条过期检测与设备记录，未触及账号、订阅和库存事件。"];
            default: throw new Bad('未知操作');
        }
        return ['info'=>'已保存'];
    }
    public function save(Request $r){
        $u=Portal::account($r);abort_unless($u,401);
        $a=(string)$r->string('op');$tab=self::ROUTE[$a]??'';abort_unless($tab,422);
        $admin=!in_array($a,['subscription','recovery','revoke'],true);
        if($admin)abort_unless(Accounts::owner($u),403);
        $url=($admin?'/manage':'/preferences').'?tab='.$tab.($a==='metadata'?'&id='.$r->integer('id'):'');
        try{
            if($a==='recovery') {
                $key='recovery:'.$u->id;self::check(!RateLimiter::tooManyAttempts($key,4),'请稍后再试');RateLimiter::hit($key,300);
            }
            $result=DB::transaction(function()use($r,$u,$a){
                $result=self::process($r,$u,$a);
                DB::table('audit')->insert(['actor'=>$u->name,'action'=>$a,'detail'=>'#'.$r->integer('id'),'created_at'=>now()]);
                return $result;
            });
            return redirect($url)->with($result);
        }catch(Bad $e){return redirect($url)->with('oops',$e->getMessage());}
        catch(QueryException $e){return redirect($url)->with('oops','记录冲突或有关联数据，未提交变更');}
    }
}
