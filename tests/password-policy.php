<?php
declare(strict_types=1);
// Standalone tests: synthetic users only, no Laravel startup, SQL or network.
namespace Illuminate\Http {
    final class Request{
        public function __construct(public array $data,public ?object $actor=null){}
        public function input($k,$default=null){return $this->data[$k]??$default;}
        public function string($k){return (string)$this->input($k);}
        public function integer($k){return (int)$this->input($k);}
        public function isMethod($m){return strtolower($m)==='post';}
        public function session(){return $this;}
        public function regenerate(){}
    }
}
namespace Illuminate\Support {
    final class Arr{public static function only($d,$keys){return array_intersect_key($d,array_flip($keys));}}
}
namespace Illuminate\Support\Facades {
    final class RateLimiter{
        public static function tooManyAttempts(...$args):bool{return false;}
        public static function hit(...$args){}
        public static function clear(...$args){}
    }
    final class DB{
        public static ?object $user=null,$recovery=null;
        public static int $writes=0;
        public function __construct(private string $table){}
        public static function table($name){return new self($name);}
        public static function transaction($fn){return $fn();}
        public static function raw($v){return 2;}
        public function where(...$args){return $this;}
        public function whereNull($key){return $this;}
        public function lockForUpdate(){return $this;}
        public function join(...$args){return $this;}
        public function first(...$args){return match($this->table){'users'=>self::$user,'recovery_codes'=>self::$recovery,'memberships as m'=>null};}
        public function insertOrIgnore($row){$this->insertGetId($row);return 1;}
        public function value($key){return 8;}
        public function insertGetId($row){self::$user=(object)$row;self::$writes++;return 8;}
        public function update($row){if($this->table==='users'){self::$user=(object)array_replace((array)self::$user,$row);self::$writes++;}return 1;}
        public function delete(){if($this->table==='recovery_codes')self::$recovery=null;}
        public function insert($row){}
    }
}
namespace App {
    use Illuminate\Support\Facades\DB;
    use Illuminate\Http\Request;
    if(PHP_SAPI!=='cli')exit(1);
    final class Portal{
        public static function account($r){return $r->actor;}
        public static function admin($r,$u){return $u->role==='admin';}
        public static function settings(){return ['captcha_enabled'=>0,'register_open'=>1];}
    }
    final class Batches{public const ACTIONS=[];}
    final class Reply{
        public function __construct(public string $target=''){}
        public function json($data,$status=200){return $status;}
        public function with($k,$v){return $this->target;}
    }
    function encrypt($value){return 'fixture';}
    function response(){return new Reply;}
    function redirect($target){return new Reply($target);}
    function abort_unless($allowed,$status){if(!$allowed)throw new \LogicException('denied');}
    function now(){return 1;}
    function session($v){return null;}
    require __DIR__.'/../app/PasswordPolicy.php';
    require __DIR__.'/../app/Accounts.php';
    require __DIR__.'/../app/Actions.php';
    function checkMin($ok){global $n;++$n;if(!$ok)throw new \LogicException('Case '.$n);}
    $n=0;
    foreach([[7,false],[8,true],[9,true],[12,true]] as [$length,$expected])
        checkMin(PasswordPolicy::accepts(str_repeat('5',$length))===$expected);
    foreach([['空空空空空空空空',true],[' 空空空空空空空',false],["abcde\0fg",false],[str_repeat('字',24),true],[str_repeat('a',73),false]] as [$value,$expected])
        checkMin(PasswordPolicy::accepts($value)===$expected);
    $change=new Actions();
    $auth=new Accounts();
    $secret=bin2hex(random_bytes(12));$receipt=bin2hex(random_bytes(16));
    $fixture=static fn($role)=>(object)['id'=>3,'name'=>'local','role'=>$role,'enabled'=>1,'auth_epoch'=>1,'password'=>password_hash($secret,PASSWORD_DEFAULT)];
    $owner=$fixture('admin');
    foreach([['admin',7,false],['admin',8,true],['user',7,false],['user',8,true]] as [$role,$len,$expect]){
        $pw=substr(bin2hex(random_bytes(7)),0,$len);
        $u=DB::$user=$fixture($role);
        $before=DB::$writes;
        $result=$change->handle(new Request(['action'=>'password','current'=>$secret,'password'=>$pw,'role'=>'admin'],$u));
        checkMin($result===($expect?200:422));
        checkMin(DB::$writes===$before+(int)$expect);
        checkMin(password_verify($expect?$pw:$secret,DB::$user->password));
        $result=$change->handle(new Request(['action'=>'user','data'=>['role'=>$role,'name'=>'new','password'=>$pw]],$owner));
        checkMin($result===($expect?200:422));
        DB::$user=$fixture($role);
        DB::$recovery=(object)['digest'=>password_hash($receipt,PASSWORD_DEFAULT)];
        $result=$auth->guest(new Request(['name'=>'local','password'=>$pw,'repeat'=>$pw,'recovery'=>$receipt]),'recover');
        checkMin($result===($expect?'/login':'/recover'));
        checkMin((DB::$recovery===null)===$expect);
        checkMin(password_verify($expect?$pw:$secret,DB::$user->password));
    }
    $eight=bin2hex(random_bytes(4));
    foreach([substr($eight,0,7),$eight] as $pw){
        $result=$auth->guest(new Request(['name'=>'new','role'=>'admin','password'=>$pw,'repeat'=>$pw]),'register');
        checkMin($result===(strlen($pw)===8?'/login':'/register'));
    }
    checkMin(DB::$user->role==='user'&&password_verify($eight,DB::$user->password));
    echo "password-policy OK / $n checks / writes=in-memory / network=0 / sent=0\n";
}
