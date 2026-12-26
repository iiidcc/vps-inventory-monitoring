<?php
use App\Monitor;
use App\Portal;
use App\DiscoverySchedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
require __DIR__.'/install.php';
Artisan::command('stock:tick {--calibrate : 强制逐项静默校准}',function(){
    $preview=config('app.preview',true);
    if(config($preview?'database.staging_database':'database.production_database')!==DB::connection()->getDatabaseName())throw new RuntimeException('Wrong DB for environment');
    $silent=(bool)$this->option('calibrate')||$preview||!config('app.alerts_enabled');
    if(!Portal::settings()['monitor_enabled'])return $this->info('Monitoring paused');
    if(!$this->option('calibrate')&&!(App\Alerts::enabled()&&App\Alerts::readySince()===null)){
        $queue=App\RunBacklog::snapshot(false);
        if(!$queue['due'] && empty($queue['patrol'])){
            $this->line('No inventory due');
            return 0;
        }
    }
    $stats=Monitor::sweep((bool)$this->option('calibrate'),record:true);
    $this->info(json_encode($stats+['forced_silent'=>$silent,'completed'=>date('c'),'delivery_rows'=>DB::table('delivery_jobs')->count()]));
})->purpose('Check due inventory. Manual calibration is always silent.');
Artisan::command('stock:discover',function(){
    if(!Portal::settings()['monitor_enabled'])return $this->info('Monitoring paused');
    $this->info(json_encode(App\Jobs::record('discovery',fn()=>DiscoverySchedule::tick()),JSON_UNESCAPED_UNICODE));
})->purpose('Preview due vendor catalogues; never add products or send notices.');
Artisan::command('stock:deliver',function(){
    $this->info(json_encode(App\Jobs::record('delivery',function(){
        $codes=App\GuestChallenges::tick(5);
        return App\Delivery::tick()+['guest_verification'=>$codes];
    })));
})->purpose('Deliver eligible queued events in production; hard disabled on staging.');
Artisan::command('stock:prune',function(){
    $this->info(json_encode(App\Jobs::record('retention',function(){
        $days=App\Records::retention();
        return ['expired_codes'=>DB::table('guest_challenges')->where('expires_at','<=',now())->delete(),
            'expired_checks'=>App\Records::expired('checks',$days)->delete(),
            'expired_devices'=>App\Records::expired('devices',$days)->delete()];
    })));
})->purpose('Expire obsolete checks and device metadata, never subscriptions or events.');
require __DIR__.'/release.php';
Artisan::command('stock:guest-install',function(){
    App\GuestSchema::install();
    $this->info('已核对游客订阅表。未修改用户注册、已有开关或通知配置。');
})->purpose('为 v3.0.0 增量安装游客订阅；请先备份，保持通知关闭。');
Artisan::command('stock:inbox-install',function(){
    $mode=config('app.preview')?'staging':'production';
    $db=DB::connection();
    if(config('app.env')!==$mode||config('app.alerts_enabled')!==false||$db->getDatabaseName()!==config('database.'.$mode.'_database')||
       $db->selectOne('SELECT DATABASE() AS db')->db!==$db->getDatabaseName()) throw new RuntimeException('Wrong database or notices enabled');
    $sql=file_get_contents(database_path('operations.sql'));
    if(!preg_match('/CREATE TABLE IF NOT EXISTS inbox_states \([^;]+\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',$sql,$m))throw new RuntimeException('Missing inbox schema');
    $db->statement($m[0]);
    if(!$db->getSchemaBuilder()->hasColumns('inbox_states',['user_id','item_key','state','updated_at']))throw new RuntimeException('Inbox schema incomplete');
    $this->info('收件箱表已核对。');
})->purpose('新增站内消息状态表，不修改现有订阅。');
