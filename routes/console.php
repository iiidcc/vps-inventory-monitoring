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
    if(!$this->option('calibrate')&&!(App\Alerts::enabled()&&App\Alerts::readySince()===null)
        && App\RunBacklog::snapshot(false)['due']===0){
        $this->line('No inventory due');
        return 0;
    }
    $stats=Monitor::sweep((bool)$this->option('calibrate'),record:true);
    $this->info(json_encode($stats+['forced_silent'=>$silent,'completed'=>date('c'),'delivery_rows'=>DB::table('delivery_jobs')->count()]));
})->purpose('Check due inventory. Manual calibration is always silent.');
Artisan::command('stock:discover',function(){
    if(!Portal::settings()['monitor_enabled'])return $this->info('Monitoring paused');
    $this->info(json_encode(App\Jobs::record('discovery',fn()=>DiscoverySchedule::tick()),JSON_UNESCAPED_UNICODE));
})->purpose('Preview due vendor catalogues; never add products or send notices.');
Artisan::command('stock:deliver',function(){
    $this->info(json_encode(App\Jobs::record('delivery',fn()=>App\Delivery::tick())));
})->purpose('Deliver eligible queued events in production; hard disabled on staging.');
Artisan::command('stock:prune',function(){
    $this->info(json_encode(App\Jobs::record('retention',function(){
        $cut=now()->subDays(180);
        return ['expired_checks'=>DB::table('checks')->where('created_at','<',$cut)->delete(),
            'expired_devices'=>DB::table('devices')->where('last_seen','<',$cut)->delete()];
    })));
})->purpose('Expire obsolete checks and device metadata, never subscriptions or events.');
Artisan::command('stock:release',function(){
    $catalog=App\Workspace::release();
    if(!$catalog['queued'])return 2;
    $this->line($catalog['offer']['sha256']);
    return 0;
})->purpose('Report the approved staging package request to the maintenance tool.');
