<?php
namespace App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;
use InvalidArgumentException as Bad;
final class Accounts {
    public const CAPS=['catalog'=>'商家与套餐','monitor'=>'检测与目录','purge'=>'永久删除套餐','content'=>'首页配置','reviews'=>'审核投稿','reports'=>'统计与审计','users'=>'查看用户'];
    public static function group(object $u):?object{
        return DB::table('memberships as m')->join('account_groups as g','m.group_id','=','g.id')->where('m.user_id',$u->id)->first(['g.id','g.name','g.capabilities']);
    }
    public static function owner($u):bool{return $u&&$u->role==='admin'&&!self::group($u);}
    public static function allows($u,string $scope):bool{
        if(!$u||$u->role!=='admin')return false;
        $g=self::group($u);
        return !$g||in_array($scope,json_decode($g->capabilities,true)?:[],true);
    }
    public static function enforce($u,string $action,array $data):void{
        $cap=match($action){
            'product','vendor','bulk','import','trash','restore','remove_many','restore_many'=>'catalog',
            'preview','check','discover','discovery_settings','catalog_refresh'=>'monitor',
            'catalog_add'=>'catalog',
            'approve','reject'=>'reviews','purge_many'=>'purge',
            'settings'=>array_intersect(array_keys($data),[...array_keys(TierPolicy::DEFAULTS),'allow_submit','allow_sub','monitor_enabled','channels','notification_template','register_open','captcha_enabled'])?'owner':'content',
            default=>'owner'
        };
        abort_unless(self::allows($u,$cap),403);
    }
    public static function auditLogin(?int $uid,string $event):void{
        DB::table('logins')->insert(['user_id'=>$uid,'entry'=>$event,'created_at'=>now()]);
    }
    public static function attach(Request $r,object $u):void{
        $browser=match(true){str_contains($r->userAgent()??'','Edg/')=>'Edge',str_contains($r->userAgent()??'','Chrome/')=>'Chrome',
            str_contains($r->userAgent()??'','Firefox/')=>'Firefox',str_contains($r->userAgent()??'','Safari/')=>'Safari',default=>'浏览器'};
        $device=DB::table('devices')->insertGetId(['user_id'=>$u->id,'client'=>$browser,'created_at'=>now(),'last_seen'=>now()]);
        session(['device_id'=>$device]); self::auditLogin($u->id,'登录成功');
    }
    public static function alive(Request $r,object $u):bool{
        $id=$r->session()->get('device_id');
        if(!$id)return false;
        $q=DB::table('devices')->where(['id'=>$id,'user_id'=>$u->id,'revoked'=>0]);$dev=$q->first();
        if(!$dev)return false;
        if(strtotime($dev->last_seen)<time()-120)$q->update(['last_seen'=>now()]);
        return true;
    }
    public static function challenge():?string{
        if(!Portal::settings()['captcha_enabled'])return null;
        $a=random_int(15,77);$b=random_int(3,18);
        session(['math.answer'=>(string)($a+$b),'math.expires'=>time()+180]);
        return "$a + $b = ?";
    }
    public static function valid(Request $r):bool{
        if(!Portal::settings()['captcha_enabled'])return true;
        $answer=$r->session()->pull('math.answer');$expires=$r->session()->pull('math.expires');
        return $answer&&$expires>=time()&&$r->input('answer')===$answer;
    }
    public function guest(Request $r,string $flow){
        if(Portal::account($r))return redirect('/user');
        $settings=Portal::settings();
        if($flow==='register'&&!$settings['register_open'])abort(404);
        if($r->isMethod('get'))return response()->view('account',['flow'=>$flow,'captcha'=>self::challenge(),'error'=>session('error'),'csrf'=>csrf_token()]);
        $name=trim((string)$r->string('name'));$pw=(string)$r->string('password');
        $fail=fn($msg)=>redirect('/'.$flow)->with('error',$msg);
        if(!self::valid($r))return $fail('请重新填写验证码');
        if(!preg_match('~^[\p{L}\p{N}_.@-]{2,80}$~uD',$name)||$pw!==$r->input('repeat'))
            return $fail('请核对用户名和两次输入的密码。');
        if(!PasswordPolicy::accepts($pw))
            return $fail('密码至少 '.PasswordPolicy::MIN_LENGTH.' 个字符，最多 '.PasswordPolicy::MAX_BYTES.' 字节，不能有首尾空格。');
        if($flow==='register'){
            $id=DB::table('users')->insertOrIgnore(['name'=>$name,'role'=>'user','password'=>password_hash($pw,PASSWORD_DEFAULT),'profile'=>encrypt([])]);
            if(!$id)return $fail('用户名不可用。');
            self::auditLogin(DB::table('users')->where('name',$name)->value('id'),'新用户注册');
        }else{
            $key='recover:'.hash('sha256',mb_strtolower($name));
            if(RateLimiter::tooManyAttempts($key,5))return $fail('请稍后再试');
            RateLimiter::hit($key,600);
            $success=DB::transaction(function()use($name,$pw,$r){
                $u=DB::table('users')->where(['name'=>$name,'enabled'=>1])->whereNull('legacy')->lockForUpdate()->first();
                if(!$u)return false;
                $row=DB::table('recovery_codes')->where('user_id',$u->id)->lockForUpdate()->first();
                if(!$row||!password_verify((string)$r->string('recovery'),$row->digest))return false;
                DB::table('recovery_codes')->where('user_id',$u->id)->delete();
                DB::table('users')->where('id',$u->id)->update(['password'=>password_hash($pw,PASSWORD_DEFAULT),'auth_epoch'=>DB::raw('auth_epoch+1')]);
                DB::table('devices')->where('user_id',$u->id)->update(['revoked'=>1]);
                self::auditLogin($u->id,'恢复码重设密码');return true;
            });
            if(!$success)return $fail('账号或一次性恢复码不匹配');
            RateLimiter::clear($key);
        }
        return redirect('/login')->with('notice','操作完成，请使用新密码登录。');
    }
    public static function resetCode(object $u,Request $r):string{
        if(!password_verify((string)$r->string('password'),$u->password))throw new Bad('当前密码不正确');
        $code=strtoupper(bin2hex(random_bytes(16)));
        DB::table('recovery_codes')->updateOrInsert(['user_id'=>$u->id],['digest'=>password_hash($code,PASSWORD_DEFAULT),'created_at'=>now()]);
        return $code;
    }
}
