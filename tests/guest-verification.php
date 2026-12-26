<?php
declare(strict_types=1);
// Standalone, in-memory request test. No bootstrap, .env, database server, credentials or transport.
namespace App {
    final class Alerts {public static function readySince(){return time()-5;} public static function enabled(){return false;}}
    final class GuestDelivery {public static function production(){return true;}}
    final class Delivery {
        public static string $testCode='';
        public static function guestChannels(){return ['email'];}
        public static function guestSend($name,$to,$code,$id){
            if($name!=='email'||$to!=='sample@example.invalid'||$id<=0)throw new \RuntimeException;
            self::$testCode=$code;return ['sent','simulated'];
        }
    }
    final class Portal {
        public static function settings(){return ['allow_sub'=>1,'monitor_enabled'=>1];}
        public static function account($r){return null;}
    }
}
namespace {
use Illuminate\Support\Facades\{Facade,DB};
use App\{GuestSubscriptions,GuestChallenges,Delivery};
if(PHP_SAPI!=='cli')exit(1);
if(!class_exists(\Illuminate\Foundation\Application::class)){
    $autoload=__DIR__.'/../vendor/autoload.php';
    if(!is_file($autoload)||!extension_loaded('pdo_sqlite')){
        echo "guest-verification SKIP: install vendor and pdo_sqlite\n";exit;
    }
    require $autoload;
}
foreach(['GuestRules','GuestSubscriptions','GuestChallenges'] as $cls)require_once __DIR__.'/../app/'.$cls.'.php';
$app=new \Illuminate\Foundation\Application(__DIR__);
Facade::setFacadeApplication($app);
$k=random_bytes(32);
$app->instance('config',new \Illuminate\Config\Repository([
 'app'=>['key'=>base64_encode($k),'env'=>'production','preview'=>false,'alerts_enabled'=>false],
 'database'=>['production_database'=>':memory:','connections'=>['mysql'=>['database'=>':memory:']]]
]));
$app->instance('encrypter',new \Illuminate\Encryption\Encrypter($k,'AES-256-CBC'));
$app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,new class extends \Illuminate\Routing\ResponseFactory{
    public function __construct(){}
});
$app->instance(\Illuminate\Cache\RateLimiter::class,new \Illuminate\Cache\RateLimiter(
    new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore())
));
$manager=new \Illuminate\Database\Capsule\Manager($app);
$manager->addConnection(['driver'=>'sqlite','database'=>':memory:']);
$app->instance('db',$manager->getDatabaseManager());
$app['config']->set('database.connections.mysql.database',':memory:');
DB::statement('CREATE TABLE guest_controls(id INTEGER PRIMARY KEY,enabled INT,revision INT,channels TEXT)');
DB::statement('CREATE TABLE monitor_heartbeat(task TEXT,stats TEXT,finished_at TEXT,started_at TEXT)');
DB::statement('CREATE TABLE guest_challenges(challenge TEXT PRIMARY KEY,binding TEXT UNIQUE,proof TEXT,attempts INT,options TEXT,preview INT,revision INT,code_cipher TEXT,expires_at TEXT,issued_at TEXT,target_ref TEXT,dispatch TEXT)');
DB::statement('CREATE TABLE guest_subscriptions(id INTEGER PRIMARY KEY,product_id INT,preview INT,restock INT,price_drop INT,channel TEXT,mask TEXT,status TEXT,threshold TEXT,period TEXT,target_ref TEXT,target_cipher TEXT,cancel_digest TEXT,cancel_cipher TEXT,created_at TEXT,updated_at TEXT)');
DB::statement('CREATE TABLE products(id INT,vendor_id INT,pid TEXT,name TEXT,currency TEXT,allow_sub INT,visible INT,enabled INT,monitor INT,notify INT,deleted_at TEXT)');
DB::statement('CREATE TABLE vendors(id INT,visible INT,enabled INT,monitor INT,notify INT)');
DB::statement("INSERT INTO products VALUES (3,1,'7','Demo','USD',1,1,1,1,1,NULL)");
DB::statement('INSERT INTO vendors VALUES(1,1,1,1,1)');
DB::statement("INSERT INTO guest_controls VALUES(1,1,1,'email')");
DB::table('monitor_heartbeat')->insert(['task'=>'delivery','stats'=>'{"sent":0,"disabled":false}','finished_at'=>now()]);
$session=new \Illuminate\Session\Store('verify',new \Illuminate\Session\ArraySessionHandler(1));
function req($data){
    global $session;
    $r=\Illuminate\Http\Request::create('/','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data));
    $r->setLaravelSession($session);return $r;
}
$n=0;
function checkGuest($test){global $n;++$n;if(!$test)throw new \RuntimeException('Guest verification assertion '.$n);}
$site=new GuestSubscriptions();
$input=['product_id'=>3,'channel'=>'email','target'=>'sample@example.invalid','restock'=>true,'price_drop'=>false];
checkGuest(GuestSubscriptions::supported()&&!GuestSubscriptions::lab());
$first=$site->start(req($input));$out=$first->getData(true);
checkGuest($first->status()===200&&!isset($out['preview_code'])&&$out['expires_in']===600);
checkGuest(!str_contains(json_encode(DB::table('guest_challenges')->first()),$input['target']));
$data=['challenge'=>$out['challenge'],'code'=>'000000'];
checkGuest($site->confirm(req($data))->status()===422);
$state=GuestChallenges::tick();
checkGuest($state['sent']===1&&strlen(Delivery::$testCode)===6);
checkGuest(GuestChallenges::tick()['sent']===0);
checkGuest($site->confirm(req($data))->status()===422);
$data['code']=Delivery::$testCode;
$r=$site->confirm(req($data));$ok=$r->getData(true);
checkGuest($r->status()===200&&!isset($ok['preview_text'])&&!$ok['preview']);
checkGuest($site->confirm(req($data))->status()===410);
$row=DB::table('guest_subscriptions')->first();
checkGuest($ok['unsubscribe']===GuestSubscriptions::unsubscribePath($row));
checkGuest(!str_contains(json_encode($row),$input['target']));
checkGuest(GuestSubscriptions::counts()[3]===1);
DB::table('guest_controls')->update(['enabled'=>0]);
checkGuest($site->start(req($input))->status()===403);
checkGuest($site->cancel(req(['token'=>explode('#',$ok['unsubscribe'])[1]]))->status()===200);
$row=DB::table('guest_subscriptions')->first();
checkGuest(!$row->target_cipher&&!$row->cancel_cipher&&!$row->cancel_digest&&!$row->target_ref&&$row->status==='cancelled');
echo "guest-verification OK / $n assertions / network=0 / sqlite=memory / notifications=0\n";
}
