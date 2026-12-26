<?php
declare(strict_types=1);

// Exercise the installer and the environment guards without Laravel, PDO or a network connection.
if(PHP_SAPI!=='cli'||class_exists('Illuminate\Support\Facades\DB',false))exit(2);
final class InstallMemory {
    public static ?Closure $command=null;
    public static array $tables=[],$admin=[],$guests=[];
    private string $current='';
    public static bool $lock=false;
    public static function command(string $name,Closure $fn):self {
        if($name!=='stock:install')throw new LogicException('unexpected command');
        self::$command=$fn;
        return new self;
    }
    public function purpose(string $description):void {
        if($description==='')throw new LogicException('empty purpose');
    }
    public static function connection():self{return new self;}
    public function getDatabaseName():string{return 'install_demo';}
    public function selectOne(string $sql,array $bindings=[]):?object {
        if(str_contains($sql,'information_schema.tables'))return self::$tables?(object)['present'=>1]:null;
        if(str_contains($sql,'GET_LOCK')){self::$lock=true;return (object)['held'=>1];}
        if(str_contains($sql,'RELEASE_LOCK')){self::$lock=false;return (object)['released'=>1];}
        if($sql==='SELECT DATABASE() AS db')return (object)['db'=>$this->getDatabaseName()];
        throw new LogicException('unexpected query');
    }
    public function statement(string $sql):void{
        if(!self::$lock||!preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?([a-z_]+)/D',$sql,$m)||isset(self::$tables[$m[1]])){
            throw new LogicException('invalid statement or duplicate table');
        }
        self::$tables[$m[1]]=true;
    }
    public function table(string $name):self{
        if(!in_array($name,['users','guest_controls'],true)||!isset(self::$tables[$name]))throw new LogicException('wrong table');
        $this->current=$name;
        return $this;
    }
    public function insert(array $row):void{
        if(!self::$lock)throw new LogicException('missing install lock');
        if($this->current==='users')self::$admin=$row;
        elseif($this->current==='guest_controls')self::$guests=$row;
        else throw new LogicException('no table selected');
    }
}
class_alias(InstallMemory::class,'Illuminate\Support\Facades\DB');
class_alias(InstallMemory::class,'Illuminate\Support\Facades\Artisan');
final class LocalPrompt {
    public self $input;
    public bool $yes=false,$interactive=true;
    public string $password;
    public function __construct(){ $this->input=$this;$this->password=bin2hex(random_bytes(16));}
    public function isInteractive():bool{return $this->interactive;}
    public function ask(string $question):string{return 'installer';}
    public function secret(string $question,bool $fallback):string{
        if($fallback)throw new LogicException('visible password');
        return $this->password;
    }
    public function confirm(string $question,bool $default):bool{return !$default&&$this->yes;}
    public function __call(string $name,array $args):void{
        if(!in_array($name,['info','line','error'],true)||str_contains(implode(' ',$args),$this->password))throw new LogicException('invalid output');
    }
}
function env(string $name,mixed $default=null):mixed{return $GLOBALS['fixture'][$name]??$default;}
function database_path(string $name):string{return __DIR__.'/../database/'.$name;}
function config(string $name):mixed{return match($name){'app.key'=>'dummy','app.alerts_enabled'=>false};}
function encrypt(array $value):string{return 'fixture';}
function expectInstall(bool $ok,string $what):void{
    if(!$ok)throw new LogicException($what);
    ++$GLOBALS['assertions'];
}
$assertions=0;
$fixture=['APP_ENV'=>'production','APP_PREVIEW'=>false,'DB_DATABASE'=>'install_demo','DB_USERNAME'=>'installer',
          'DB_PRODUCTION_DATABASE'=>'install_demo','DB_STAGING_DATABASE'=>'preview_demo'];
$app=require __DIR__.'/../config/app.php';
$dbconf=require __DIR__.'/../config/database.php';
expectInstall(!$app['preview']&&!$app['alerts_enabled'],'default notification status');
expectInstall($dbconf['production_database']==='install_demo','independent username and db');
$fixture['DB_DATABASE']='preview_demo';
try{
    require __DIR__.'/../config/database.php';
    throw new LogicException('database mismatch accepted');
}catch(RuntimeException $e){
    expectInstall(str_contains($e->getMessage(),'mismatch'),'refuse mismatched profile');
}
$fixture['APP_PREVIEW']=true;$fixture['APP_ENV']='staging';$fixture['ALERTS_ENABLED']=true;
$app=require __DIR__.'/../config/app.php';
expectInstall($app['preview']&&!$app['alerts_enabled'],'preview cannot enable delivery');
require __DIR__.'/../app/GuestRules.php';
require __DIR__.'/../app/PasswordPolicy.php';
require __DIR__.'/../routes/install.php';
$prompt=new LocalPrompt();
$run=static fn()=>InstallMemory::$command->call($prompt);
$prompt->interactive=false;
expectInstall($run()===2&&!InstallMemory::$tables,'no non-interactive admin provisioning');
$prompt->interactive=true;
expectInstall($run()===2&&!InstallMemory::$tables,'cancel leaves database untouched');
$prompt->yes=true;
$prompt->password=substr(bin2hex(random_bytes(4)),0,7);
expectInstall($run()===2&&!InstallMemory::$tables&&!InstallMemory::$lock,'reject seven characters before writing');
$prompt->password=bin2hex(random_bytes(4));
expectInstall($run()===0&&!InstallMemory::$lock,'accept eight characters on initial install and release lock');
foreach(['users','subscriptions','vendor_meta','discovery_sources','delivery_jobs','monitor_runs','guest_controls','guest_challenges','guest_subscriptions','guest_delivery_jobs'] as $table){
    expectInstall(isset(InstallMemory::$tables[$table]),$table);
}
expectInstall(InstallMemory::$guests['enabled']===0&&InstallMemory::$guests['id']===1,'guest subscriptions disabled by default');
expectInstall(explode(',',InstallMemory::$guests['channels'])===App\GuestRules::CHANNELS,'known guest channels only');
expectInstall(InstallMemory::$admin['role']==='admin'&&password_verify($prompt->password,InstallMemory::$admin['password']),'owner chosen password');
expectInstall($run()===2,'refuse reinstallation');
echo "installation OK / $assertions assertions / ".count(InstallMemory::$tables)." schema statements / in-memory only\n";
