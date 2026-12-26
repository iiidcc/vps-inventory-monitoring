<?php
namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Database\QueryException;
use InvalidArgumentException as Invalid;

final class Actions
{
    private const FLAGS='enabled visible monitor notify allow_sub hot featured notices';
    private const PRODUCT='name vendor_id pid sort place route remark vurl buy ceping rule_json cpu ram disk frame ip4 ip6 flow bandwidth monthly yearly currency price_extra enabled visible monitor allow_sub notify hot featured';
    private const VENDOR='name slug website description coupon aff sort adapter interval_sec timeout_sec retries domains rule_json enabled visible monitor notify';
    private const BULK='vendor_id sort rule_json enabled visible monitor notify allow_sub hot featured';
    private const RESET=['last_success_at'=>null,'checked_at'=>null,'next_at'=>null,'stock'=>null,'reason'=>'待静默校准','failures'=>0];
    private static function must($ok,$msg='数据不完整，请核对后再试'):void{
        if(!$ok) throw new Invalid($msg);
    }
    private static function string($s,int $limit=2000):string{
        self::must(is_scalar($s)||$s===null,'字段类型不正确');
        $s=(string)$s;
        self::must(mb_strlen($s)<=$limit&&!str_contains($s,"\0"),'文字过长或含无效字符');
        return $s;
    }
    private static function flag($v):int{
        self::must(in_array($v,[0,1,'0','1',false,true],true),'开关值不正确');return (int)$v;
    }
    private static function pick(array $d,string $fields):array{
        $safe=Arr::only($d,explode(' ',$fields));
        foreach($safe as $k=>$v){
            if(in_array($k,explode(' ',self::FLAGS),true)) $safe[$k]=self::flag($v);
            elseif(in_array($k,['vendor_id','sort','interval_sec','timeout_sec','retries'],true)){
                self::must(filter_var($v,FILTER_VALIDATE_INT)!==false&&abs((int)$v)<2147483647,'请使用有效整数');$safe[$k]=(int)$v;
            }else $safe[$k]=self::string($v,($k==='rule_json'?4000:2400));
        }
        if(isset($safe['rule_json'])&&$safe['rule_json']!==''){
            self::must(is_object(json_decode($safe['rule_json'],false,12)),'检测规则必须是合法的 JSON 对象');
        }
        return $safe;
    }
    private static function url($url,$allowBlank=false):void{
        self::must(($allowBlank&&($url===''||$url==='#'))||Portal::link($url),'请填写完整的 http(s) 链接');
    }
    private static function password($raw):string{
        $s=self::string($raw,72);
        self::must(mb_strlen($s)>=12&&strlen($s)<=72&&trim($s)===$s,'密码至少 12 位、最长 72 字节，不含首尾空格');
        return password_hash($s,PASSWORD_DEFAULT);
    }
    public static function product(array $data,int $id=0):int{
        $q=DB::table('products');
        $old=$id?$q->whereNull('deleted_at')->lockForUpdate()->find($id):null;
        self::must(!$id||$old,'套餐不存在或已归档');
        $d=self::pick($data,self::PRODUCT);
        $p=$d+(array)$old+['name'=>'','vurl'=>'','buy'=>'','pid'=>'','vendor_id'=>0];
        self::must(trim(strip_tags($p['name']))!=='','请填写套餐名称');
        self::url($p['buy']);self::url($p['vurl']);
        if(!empty($d['ceping'])&&$d['ceping']!==($old->ceping??null))self::url($d['ceping'],true);
        $v=DB::table('vendors')->lockForUpdate()->find($p['vendor_id']);
        self::must($v,'请选择商家');
        if(!$p['pid']){
            parse_str((string)parse_url($p['vurl'],PHP_URL_QUERY),$params);
            $p['pid']=$d['pid']=self::string($params['pid']??'',190);
        }
        self::must(mb_strlen($p['pid'])<=190,'产品编号过长');
        self::must(Monitor::target($p['vurl'],explode(',',$v->domains),$v->adapter,$p['pid'],true)!==null,'请核对 HTTPS 检测域名、产品编号及商家适配器');
        if($v->adapter==='bwh'){
            parse_str((string)parse_url($p['buy'],PHP_URL_QUERY),$args);
            self::must(!isset($args['pid'])||$args['pid']===$p['pid'],'购买链接的产品编号不一致');
        }
        $same=DB::table('products')->where('vendor_id',$p['vendor_id'])->where('pid',$p['pid'])->where('id','!=',$id)
            ->whereNull('deleted_at')->where('vurl',$p['vurl'])->where('name',$p['name'])->exists();
        self::must(!$same,'该商家已有相同名称、检测地址和编号的套餐');
        if(!$old)return $q->insertGetId($d);
        foreach(['vendor_id','pid','vurl','rule_json','monitor','enabled'] as $k){
            if((string)($p[$k]??'')!==(string)$old->$k){$d+=self::RESET;break;}
        }
        if($old->monthly!==($p['monthly']??null)||$old->yearly!==($p['yearly']??null)){
            DB::table('price_history')->insert(['product_id'=>$id,'monthly'=>$p['monthly'],'yearly'=>$p['yearly'],'created_at'=>now()]);
        }
        DB::table('products')->where('id',$id)->update($d);
        return $id;
    }
    private static function vendor(array $data,int $id):int{
        $old=$id?DB::table('vendors')->lockForUpdate()->find($id):null;
        self::must(!$id||$old,'商家不存在');
        $d=self::pick($data,self::VENDOR);
        $d+=Arr::only((array)$old,explode(' ',self::VENDOR))+['name'=>'','adapter'=>'','slug'=>'','domains'=>'','timeout_sec'=>14,'retries'=>1,'interval_sec'=>600];
        self::must(trim($d['name'])!==''&&preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$d['slug']),'商家标识请用小写英文、数字和短横线');
        self::must(in_array($d['adapter'],['bwh','whmcs','json','html'],true),'不支持的适配器');
        self::must($d['interval_sec']>=60&&$d['interval_sec']<=86400&&$d['timeout_sec']>=2&&$d['timeout_sec']<=20&&$d['retries']>=0&&$d['retries']<=2,'检测间隔 60–86400 秒，超时 2–20 秒，重试 0–2 次');
        if(!empty($d['website'])&&$d['website']!==($old->website??null))self::url($d['website']);
        $hosts=preg_split('/[\s,，]+/',strtolower($d['domains']),-1,PREG_SPLIT_NO_EMPTY);
        self::must($hosts&&count($hosts)<=25,'至少填写一个检测域名');
        foreach($hosts as $host)self::must(Monitor::target('https://'.$host.'/',[$host],'html','',true)!==null,'检测域名仅填公开域名，不带协议和路径');
        $d['domains']=implode(',',array_unique($hosts));
        if(!$old)return DB::table('vendors')->insertGetId($d);
        DB::table('vendors')->where('id',$id)->update($d);
        foreach(['adapter','domains','rule_json','enabled','monitor'] as $k)if((string)$d[$k]!== (string)$old->$k){
            DB::table('products')->where('vendor_id',$id)->whereNull('deleted_at')->update(self::RESET);break;
        }
        return $id;
    }
    private static function account(array $data,int $id,object $actor):int{
        $old=$id?DB::table('users')->lockForUpdate()->find($id):null;
        self::must(!$id||$old,'用户不存在');
        self::must(!($old&&$old->legacy&&config('app.preview')),'原账号在独立测试站只读。请另建测试账号。');
        $d=self::pick($data,'name role enabled');
        self::must(trim($d['name']??'')!==''&&mb_strlen($d['name'])<=100&&in_array($d['role']??'',['admin','user'],true),'请核对用户名和角色');
        self::must($id!==$actor->id||(($d['enabled']??0)===1&&$d['role']==='admin'),'不能停用或降级自己的账号');
        if(!$id||!empty($data['password'])){
            self::must($id!==$actor->id,'请去用户中心修改自己的密码');
            $d['password']=self::password($data['password']??'');$d['legacy']=null;
        }
        if(!$id)return DB::table('users')->insertGetId($d);
        if(isset($d['password']))DB::table('recovery_codes')->where('user_id',$id)->delete();
        if($old->role!==$d['role']||$old->enabled!==($d['enabled']??1)||isset($d['password']))$d['auth_epoch']=DB::raw('auth_epoch+1');
        DB::table('users')->where('id',$id)->update($d);return $id;
    }
    private static function settings(array $data):void{
        $cur=Portal::settings();$update=array_intersect_key($data,$cur);
        self::must(count($update)>0);
        foreach($update as $k=>$v){
            if(isset(TierPolicy::DEFAULTS[$k])){
                $v=TierPolicy::value($k,$v);
            }elseif($k==='go_seconds'){
                self::must(filter_var($v,FILTER_VALIDATE_INT)!==false&&$v>=1&&$v<=10,'跳转延时为 1 至 10 秒');$v=(int)$v;
            }else $v=is_int($cur[$k])?self::flag($v):self::string($v,3000);
            if(in_array($k,['logo_path','favicon_path'],true)&&$v!=='')self::must(preg_match('~^/static/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(png|jpe?g|webp|gif|ico)$~iD',$v),'请用 static 目录下的图片');
            if(in_array($k,['campaign_start','campaign_end'],true)&&$v!==''){
                $v=str_replace('T',' ',$v);$date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',$v);
                self::must($date&&$date->format('Y-m-d H:i')===$v,'日期格式不正确');
            }
            if($k==='notification_template')self::must(!preg_match('~https?://|www\.|\{ceping\}|\{测评链接\}~iu',$v),'通知只支持站内 GO 购买链接');
            if(str_ends_with($k,'_url')||str_starts_with($k,'footer_link_'))self::url($v,true);
            if($k==='channels')self::must(!array_diff(explode(',',$v),['','tg','ft','tg_channel','email','bark','pushplus','wecom','dingtalk','feishu','webhook']),'不支持的通知渠道');
            if($k==='title')self::must(trim($v)!=='','首页标题不能为空');
            DB::table('settings')->updateOrInsert(['k'=>$k],['val'=>json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        }
    }
    private static function profile($u,array $d):void{
        $profile=$u->profile?decrypt($u->profile):[];
        foreach(self::pick($d,'email telegram bark serverchan pushplus quiet notices') as $k=>$x){
            if($x==='********')continue;
            if($k==='email'&&$x!=='')self::must(filter_var($x,FILTER_VALIDATE_EMAIL),'邮箱格式不对');
            if($k==='quiet'&&$x!=='')self::must(preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/D',$x),'请按 22:00-08:00 填写时段');
            $profile[$k]=$x;
        }
        DB::table('users')->where('id',$u->id)->update(['profile'=>encrypt($profile)]);
    }
    public function handle(Request $r){
        $u=Portal::account($r);abort_unless($u,401);
        $a=(string)$r->string('action');
        $public=['subscribe','favorite','submit','profile','password'];
        abort_unless(in_array($a,$public,true)||Portal::admin($r,$u),403);
        $d=$r->input('data',[]);abort_unless(is_array($d),422);
        $id=$r->integer('id');
        if(!in_array($a,$public,true))Accounts::enforce($u,$a,$d);
        try{
            if($a==='catalog_add'){
                abort_unless(Accounts::allows($u,'monitor'),403);
                return response()->json(CatalogImport::add($id,$r->input('pids'),self::string($r->input('version'),64),$u));
            }
            if($a==='catalog_refresh'){
                $key='discovery:'.$u->id;
                self::must(!RateLimiter::tooManyAttempts($key,5),'预览过于频繁，请一分钟后再试');
                RateLimiter::hit($key,60);
                $result=DiscoverySchedule::refresh($id);
                self::log($u,$a,$id);
                return response()->json($result);
            }
            if($a==='discovery_settings'){
                DiscoverySchedule::save($id,$r->only(['url','path','idField','nameField','enabled']));
                self::log($u,$a,$id);
                return response()->json(['ok'=>true,'message'=>'已保存目录规则，不会自动上架']);
            }
            if($a==='discover'){
                $v=DB::table('vendors')->find($id);
                self::must($v,'商家不存在');
                $key='discovery:'.$u->id;
                self::must(!RateLimiter::tooManyAttempts($key,5),'预览过于频繁，请一分钟后再试');
                RateLimiter::hit($key,60);
                $result=Discovery::scan($v,self::string($r->input('url')),self::string($r->input('path'),160),self::string($r->input('idField','id'),80),self::string($r->input('nameField','name'),80));
                self::log($u,$a,$id);
                return response()->json($result);
            }
            if(in_array($a,['preview','check'],true)){
                $key='check:'.$u->id;
                self::must(!RateLimiter::tooManyAttempts($key,20),'检测过于频繁');
                RateLimiter::hit($key,60);
                $result=Monitor::run($id,$a==='preview');
                $message=match($result['stock']){1=>'有货',0=>'缺货',default=>'待核实'}.'：'.$result['reason'];
                self::log($u,$a,$id);
                return response()->json($result+compact('message'));
            }
            return DB::transaction(function()use($a,$d,$id,$u,$r){
                $message='已保存';
                $n=(int)($d['id']??0);
                if(in_array($a,Batches::ACTIONS,true))return response()->json(Batches::perform($a,$r->input('ids'),$r->input('confirm'),$u));
                switch($a){
                case 'vendor':$id=self::vendor($d,$n);break;
                case 'product':$id=self::product($d,$n);break;
                case 'user':$id=self::account($d,$n,$u);break;
                case 'settings':self::settings($d);break;
                case 'profile':self::profile($u,$d);break;
                case 'import':
                    self::must(array_is_list($d)&&$d&&count($d)<=500,'单次可导入 1 至 500 条记录');
                    foreach($d as $item){self::must(is_array($item));self::product($item);}
                    $message='已导入 '.count($d).' 个套餐';break;
                case 'bulk':
                    $ids=$r->input('ids');self::must(is_array($ids)&&$ids&&count($ids)<=5000);
                    $fields=Arr::only($d,explode(' ',self::BULK));self::must($fields);
                    foreach(array_unique($ids) as $item){self::must(is_numeric($item)&&(int)$item>0);self::product($fields,(int)$item);}
                    $message='已更新 '.count($ids).' 个套餐';break;
                case 'restore':case 'trash':
                    return response()->json(Batches::perform($a==='restore'?'restore_many':'remove_many',[$id],null,$u));
                case 'approve':case 'reject':
                    self::must(DB::table('submissions')->where(['id'=>$id,'status'=>'pending'])->update(['status'=>$a==='approve'?'approved':'rejected']),'该申请已处理');break;
                case 'submit':
                    self::must(Portal::settings()['allow_submit'],'当前未开放提交');
                    $x=self::pick($r->all(),'name url note');
                    self::must(trim($x['name']??'')!==''&&mb_strlen($x['name'])<=250);
                    self::url($x['url']??'');
                    $id=DB::table('submissions')->insertGetId($x+['user_id'=>$u->id,'created_at'=>now()]);break;
                case 'subscribe':case 'favorite':
                    $t=$a==='favorite'?'favorites':'subscriptions';
                    $k=['user_id'=>$u->id,'product_id'=>$id];
                    DB::table('users')->lockForUpdate()->find($u->id);
                    if(DB::table($t)->where($k)->exists()){
                        DB::table($t)->where($k)->delete();$message=$a==='favorite'?'已取消收藏':'已取消订阅';break;
                    }
                    $p=DB::table('products')->where(['visible'=>1,'enabled'=>1])->whereNull('deleted_at')->lockForUpdate()->find($id);
                    self::must($p&&DB::table('vendors')->where(['id'=>$p->vendor_id,'visible'=>1,'enabled'=>1])->exists(),'套餐未开放');
                    self::must($a==='favorite'||($p->allow_sub&&Portal::settings()['allow_sub']),'此套餐未开放订阅');
                    DB::table($t)->insert($k);$message=$a==='favorite'?'已收藏':'已订阅';break;
                case 'password':
                    self::must(password_verify((string)$r->string('current'),$u->password),'当前密码不正确');
                    DB::table('users')->where('id',$u->id)->update(['password'=>self::password($r->input('password')),'legacy'=>null,'auth_epoch'=>$u->auth_epoch+1]);
                    DB::table('devices')->where('user_id',$u->id)->where('id','!=',session('device_id'))->update(['revoked'=>1]);
                    DB::table('recovery_codes')->where('user_id',$u->id)->delete();
                    $r->session()->regenerate();session(['epoch'=>$u->auth_epoch+1]);break;
                default:throw new Invalid('未知操作');
                }
                self::log($u,$a,$id);
                return response()->json(['ok'=>true,'message'=>$message,'id'=>$id]);
            });
        }catch(Invalid $e){return response()->json(['message'=>$e->getMessage()],422);}
        catch(QueryException $e){return response()->json(['message'=>($e->errorInfo[1]??0)===1062?'标识或名称已存在':'操作未提交，请检查字段长度和关联记录'],422);}
    }
    private static function log(object $u,string $action,int $id):void{
        DB::table('audit')->insert(['actor'=>$u->name,'action'=>$action,'detail'=>$id?'#'.$id:'','created_at'=>now()]);
    }
}
