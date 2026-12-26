<?php
declare(strict_types=1);

use App\Cleanup;
use App\InventoryWorker;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Disposable clone only: project and private MariaDB data directory are siblings.
// An explicit opt-in, synthetic empty schema, closed transports and rollback are mandatory.
if (PHP_SAPI !== 'cli') exit(2);
if (getenv('CLEANUP_LAB') !== '1') {
    echo "cleanup-isolated SKIP: isolated local database required\n";
    exit;
}
$stage = 'guard';
$count = 0;
$check = static function (bool $ok, string $label) use (&$stage, &$count): void {
    $stage = $label;
    if (!$ok) throw new RuntimeException('Assertion failed');
    ++$count;
};

try {
    $root = dirname(__DIR__);
    $data = realpath((string)getenv('LAB_DATADIR'));
    $port = (int)getenv('DB_PORT');
    $name = (string)getenv('DB_DATABASE');
    $check(getenv('LAB_DATADIR') && $data && $data !== $root && dirname($data) === dirname($root)
        && !file_exists($root.'/.env') && !file_exists($root.'/bootstrap/cache/config.php')
        && getenv('DB_HOST') === '127.0.0.1' && $port > 1024 && $port !== 3306 && $port <= 65535
        && preg_match('/^qa[a-f0-9]{10,24}$/D', $name) && getenv('DB_STAGING_DATABASE') === $name
        && getenv('APP_ENV') === 'staging' && getenv('APP_PREVIEW') === 'true' && getenv('ALERTS_ENABLED') === 'false'
        && !ini_get('allow_url_fopen') && !function_exists('curl_exec') && !function_exists('curl_multi_exec')
        && !function_exists('stream_socket_client') && !function_exists('mail'), 'isolated environment required');

    $stage = 'bootstrap';
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $cfg = config('database.connections.mysql');
    $check(config('app.env') === 'staging' && config('app.preview') === true && config('app.alerts_enabled') === false
        && config('database.default') === 'mysql' && config('database.production_database') !== $name
        && $cfg['host'] === '127.0.0.1' && $cfg['port'] === $port && $cfg['database'] === $name
        && empty($cfg['unix_socket']), 'disposable preview configuration');
    config(['session.driver'=>'array','cache.default'=>'array','cache.stores.array'=>['driver'=>'array']]);
    $db = DB::connection();
    $info = $db->selectOne('SELECT @@datadir AS path, @@port AS port, @@bind_address AS host, DATABASE() AS db');
    $check(realpath($info->path) === $data && (int)$info->port === $port && $info->host === '127.0.0.1'
        && $info->db === $name, 'private database identity');
    $tracked = ['users','settings','products','vendors','subscriptions','subscription_rules','guest_subscriptions',
        'events','checks','devices','logins','audit','monitor_runs','delivery_jobs','guest_delivery_jobs',
        'alert_log','guest_challenges','price_history','price_observations','monitor_heartbeat'];
    $counts = static fn () => array_map(static fn ($table) => DB::table($table)->count(), $tracked);
    $initial = $counts();
    $check(array_sum($initial) === 0, 'blank schema only');
    $db->beginTransaction();
    try {
        $stage = 'temporary fixtures';
        Carbon::setTestNow(now()->startOfDay()->addHours(10));
        $old = now()->subDays(500)->toDateTimeString();
        $new = now()->toDateTimeString();
        $future = now()->addDays(10)->toDateTimeString();
        $uid = DB::table('users')->insertGetId(['name'=>'qa','role'=>'user','password'=>'!']);
        $vendor = DB::table('vendors')->insertGetId(['name'=>'qa','slug'=>'qa','adapter'=>'test','domains'=>'',
            'monitor'=>0,'notify'=>0]);
        $product = DB::table('products')->insertGetId(['vendor_id'=>$vendor,'name'=>'qa','pid'=>'qa',
            'vurl'=>'','buy'=>'','monitor'=>0,'notify'=>0]);
        $pair = ['user_id'=>$uid,'product_id'=>$product];
        DB::table('subscriptions')->insert($pair);
        DB::table('subscription_rules')->insert($pair + ['restock'=>1,'price_drop'=>1]);
        $guest = DB::table('guest_subscriptions')->insertGetId(['product_id'=>$product,'channel'=>'email','mask'=>'qa',
            'restock'=>1,'price_drop'=>1,'period'=>'yearly','status'=>'active','preview'=>1,'created_at'=>$old,'updated_at'=>$old]);
        $event = DB::table('events')->insertGetId(['product_id'=>$product,'created_at'=>$old,'old_stock'=>0,'stock'=>1]);
        $sample = static fn ($stamp) => ['product_id'=>$product,'created_at'=>$stamp];
        foreach ([400,400,207] as $size) DB::table('checks')->insert(array_fill(0,$size,$sample($old)));
        DB::table('checks')->insert([$sample($new),$sample(null)]);
        foreach ([$old,$new] as $when) {
            DB::table('logins')->insert(['user_id'=>$uid,'entry'=>'qa','created_at'=>$when]);
            DB::table('audit')->insert(['actor'=>'qa','created_at'=>$when]);
            DB::table('devices')->insert(['user_id'=>$uid,'created_at'=>$old,'last_seen'=>$when,'revoked'=>1]);
        }
        DB::table('devices')->insert(['user_id'=>$uid,'created_at'=>$old,'last_seen'=>$old,'revoked'=>0]);
        foreach ([['running',null],['success',$old],['partial',$old],['failed',$new]] as [$status,$finish]) {
            DB::table('monitor_runs')->insert(['mode'=>'qa','status'=>$status,'started_at'=>$old,
                'heartbeat_at'=>$old,'finished_at'=>$finish,'metrics'=>'{}']);
        }
        foreach ([['sending',$old],['sent',$old],['sent',$future]] as $i => [$dispatch,$expires]) {
            DB::table('guest_challenges')->insert(['challenge'=>md5((string)$i),'binding'=>hash('sha256',(string)$i),
                'proof'=>'qa','preview'=>1,'target_ref'=>'qa','issued_at'=>$old,'dispatch'=>$dispatch,
                'options'=>'{}','expires_at'=>$expires,'revision'=>1]);
        }
        $history = [];
        foreach (range(1,4) as $i) $history[$i] = DB::table('price_history')->insertGetId($sample($old));
        $observed = [];
        foreach (['monthly','yearly','yearly','yearly','yearly'] as $i=>$period) {
            $observed[$i] = DB::table('price_observations')->insertGetId($sample($old)+[
                'period'=>$period,'currency'=>'USD','amount'=>10+$i,'series_key'=>'qa',
                'history_id'=>$i===0?$history[2]:null]);
        }
        foreach (['pending','retry','sending','uncertain','sent','failed','cancelled','expired','sent'] as $i=>$status) {
            $row = ['status'=>$status,'created_at'=>$old,'updated_at'=>$i===8?$new:$old,
                'event_id'=>$event+$i,'channel'=>'email'];
            DB::table('alert_log')->insert($row+['user_id'=>$uid]);
            $row += ['product_id'=>$product,'kind'=>$i===0?'price':'restock'];
            if ($i===0) $row['event_id']=$observed[1];
            DB::table('delivery_jobs')->insert($row+['user_id'=>$uid]);
            if ($i===0) $row['event_id']=$observed[2];
            DB::table('guest_delivery_jobs')->insert($row+[
                'subscription_id'=>$guest,'subscription_updated_at'=>$old,'revision'=>1]);
        }
        $expected = ['checks'=>1007,'monitor_runs'=>2,'delivery_jobs'=>4,'guest_delivery_jobs'=>4,'alert_log'=>4,
            'devices'=>1,'logins'=>1,'guest_challenges'=>1,'price_history'=>2,'price_observations'=>1];

        $policy = Cleanup::policy();
        $revision = Cleanup::revision($policy);
        $check(!$policy['enabled'] && !isset($policy['rules']['events']) && Cleanup::tick()['status']==='idle', 'safe defaults');
        $policy['rules']['audit']['enabled'] = false;
        Cleanup::save($policy, $revision);
        $newRevision = Cleanup::revision(Cleanup::policy());
        $check($newRevision !== $revision, 'revision changed');
        $refused = static function (callable $run) {
            try { $run(); } catch (DomainException|InvalidArgumentException) { return true; }
            return false;
        };
        $check($refused(fn()=>Cleanup::request($revision)), 'stale revision blocked');
        $bad = $policy;
        $bad['rules']['checks']['days'] = 0;
        $check($refused(fn()=>Cleanup::save($bad,$newRevision)), 'invalid retention blocked');
        $before = $counts();
        $rows = Cleanup::rows($policy, true);
        $check(!$rows['events']['mutable'] && $rows['audit']['expired']===null
            && $rows['checks']['count']===1009 && $counts()===$before, 'preview is read only');
        foreach ($expected as $table=>$n) {
            $check($rows[$table]['expired']===$n, 'preview '.$table);
        }
        Cleanup::request($newRevision);
        $check($refused(fn()=>Cleanup::request($newRevision)) && $refused(fn()=>Cleanup::save($policy,$newRevision)), 'busy guard');
        Cleanup::cancel($newRevision);
        $check(Cleanup::state()['status']==='cancelled' && $counts()===$before, 'cancel before processing');
        Cleanup::request($newRevision);
        config(['database.connections.peer'=>$cfg]);
        $peer = DB::connection('peer');
        $lock = 'cleanup-'.substr(hash('sha256',$name),0,40);
        try {
            $check((int)$peer->selectOne('SELECT GET_LOCK(?,0) AS held',[$lock])->held===1
                && Cleanup::tick()['status']==='busy' && Cleanup::state()['status']==='queued',
                'concurrent cleanup skipped without waiting');
        } finally {
            $peer->selectOne('SELECT RELEASE_LOCK(?)',[$lock]);
            DB::disconnect('peer');
        }
        $timeouts = static fn () => (array)DB::selectOne('SELECT @@innodb_lock_wait_timeout AS r, @@lock_wait_timeout AS m');
        $original = $timeouts();
        $advance = static fn () => Carbon::setTestNow(now()->addMinute());
        $removed = 0;
        for ($i=1; $i<=12; $i++) {
            $step = Cleanup::tick();
            $check(in_array($step['status'],['running','done'],true), 'batch '.$i);
            $delta = $step['removed'] - $removed;
            $check($delta>=0 && $delta<=500 && $step['removed']===array_sum($step['counts']), 'shared budget');
            $removed = $step['removed'];
            $check(Cleanup::tick()['status']==='skipped' && Cleanup::state()['removed']===$removed, 'once per minute');
            $advance();
            if ($step['status']==='done') break;
        }
        $check($i>=3 && $i<=12 && $removed===array_sum($expected) && $timeouts()===$original, 'bounded completion and restored session');
        foreach ($expected as $table=>$n) $check($step['counts'][$table]===$n, 'deleted '.$table);
        $check(DB::table('devices')->where('revoked',0)->exists() && DB::table('devices')->where('last_seen',$new)->exists()
            && DB::table('monitor_runs')->where('status','running')->exists() && DB::table('audit')->where('actor','qa')->count()===2
            && DB::table('guest_challenges')->where('dispatch','sending')->exists(), 'active sessions, pending OTP, unfinished runs, disabled categories');
        $check(DB::table('checks')->count()===2 && DB::table('checks')->whereNull('created_at')->exists(), 'recent and undated checks');
        foreach (['delivery_jobs','guest_delivery_jobs','alert_log'] as $table) {
            $check(DB::table($table)->orderBy('id')->pluck('status')->all()===['pending','retry','sending','uncertain','sent'], 'live '.$table);
        }
        $check(DB::table('price_observations')->orderBy('id')->pluck('id')->all()===[$observed[0],$observed[1],$observed[2],$observed[4]]
            && DB::table('price_history')->orderBy('id')->pluck('id')->all()===[$history[2],$history[4]], 'latest prices and both queue references');
        $check(DB::table('subscriptions')->where($pair)->exists() && DB::table('subscription_rules')->where($pair)->where('restock',1)
            ->where('price_drop',1)->exists() && DB::table('guest_subscriptions')->where('id',$guest)->exists()
            && DB::table('events')->where('id',$event)->exists() && DB::table('products')->where('id',$product)->exists()
            && DB::table('users')->where('id',$uid)->exists(), 'accounts, subscriptions and inventory events retained');
        $policy['enabled'] = true;
        $policy['time'] = '03:38';
        foreach ($policy['rules'] as $key=>$rule) $policy['rules'][$key]['enabled'] = $key==='checks';
        Cleanup::save($policy,$newRevision);
        DB::table('checks')->insert($sample($old));
        $check(Cleanup::tick()['status']==='idle', 'no retroactive run on save');
        Carbon::setTestNow(now()->addDay()->setTime(3,37));
        $check(Cleanup::tick()['status']==='idle', 'before schedule');
        $advance();
        $step = Cleanup::tick();
        $check($step['status']==='done' && $step['removed']===1, 'scheduled automatic run');
        $advance();
        DB::table('checks')->insert($sample($old));
        $check(Cleanup::tick()['status']==='idle' && DB::table('checks')->count()===3, 'same day guard');

        $stage = 'preview and confirmation';
        $session = app('session')->driver();
        $session->start();
        $login = ['name'=>'admin_qa','password'=>bin2hex(random_bytes(20))];
        DB::table('users')->insert(['name'=>$login['name'],'role'=>'admin',
            'password'=>password_hash($login['password'],PASSWORD_DEFAULT),'profile'=>encrypt([])]);
        if (($question = App\Accounts::challenge()) !== null) {
            [$a,$b] = explode(' + ', explode(' = ', $question)[0]);
            $login['answer'] = (string)((int)$a+(int)$b);
        }
        $form = Illuminate\Http\Request::create('/login','POST',$login);
        $form->setLaravelSession($session);
        (new App\Portal())->login($form);
        unset($login, $form);
        $page = static function ($method, $body=[]) use ($session) {
            $r = Illuminate\Http\Request::create('/manage/cleanup',$method,$body);
            $r->setLaravelSession($session);
            return (new App\CleanupPage())->screen($r);
        };
        $body = ['op'=>'run','confirm'=>'1','revision'=>Cleanup::revision(Cleanup::policy())];
        $check($page('POST',$body)->status()===302 && Cleanup::state()['status']==='done', 'confirmation without preview refused');
        $check(str_contains($page('GET')->getContent(),'name="rules[checks][days]"'), 'settings page rendered');
        $check(str_contains($page('GET',['preview'=>'1'])->getContent(),'name="confirm"'), 'preview page rendered');
        $check($page('POST',$body)->status()===302 && Cleanup::state()['status']==='queued', 'confirmed preview queued');
        $stage = 'stock worker integration';
        $check(InventoryWorker::verify()['delivery']===false && Cleanup::state()['status']==='queued', 'verify never cleans');
        DB::table('settings')->insert(['k'=>'monitor_enabled','val'=>'0']);
        $check(InventoryWorker::run($kernel,'once')===0 && Cleanup::state()['status']==='queued', 'paused worker never cleans');
        DB::table('settings')->where('k','monitor_enabled')->update(['val'=>'1']);
        DB::table('monitor_heartbeat')->where('task','inventory_worker')->update(['started_at'=>$old]);
        $check(InventoryWorker::run($kernel,'once')===0 && Cleanup::state()['status']==='done'
            && Cleanup::state()['removed']===1 && DB::table('checks')->count()===2, 'worker advances queued cleanup');
        $check($page('POST',$body)->status()===302 && Cleanup::state()['status']==='done', 'preview not reusable');
    } finally {
        Carbon::setTestNow();
        $db->rollBack(0);
    }
    $check($initial===$counts(), 'all fixtures rolled back');
    echo "cleanup-isolated OK / $count assertions / $removed removals / $i batches / rollback=verified / notifications=0\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'cleanup-isolated FAILED: '.$stage.' / '.get_class($e).' / '.basename($e->getFile()).':'.$e->getLine()."\n");
    exit(1);
}
