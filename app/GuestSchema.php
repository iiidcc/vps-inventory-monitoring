<?php
declare(strict_types=1);
namespace App;

use Illuminate\Support\Facades\DB;

final class GuestSchema
{
    /** Additive only. Safe to repeat; neither resets switches nor imports lab data. */
    public static function install():void
    {
        if(PHP_SAPI!=='cli'||config('app.alerts_enabled')!==false||!GuestSubscriptions::supported())
            throw new \LogicException('Require a recognized database and disabled delivery.');
        $db=DB::connection();
        if($db->selectOne('SELECT DATABASE() AS db')->db!==$db->getDatabaseName())
            throw new \LogicException('Database mismatch.');
        $schema=$db->getSchemaBuilder();
        foreach(['products','vendors','delivery_jobs','monitor_heartbeat'] as $base)
            if(!$schema->hasTable($base))throw new \LogicException('Requires an installed v3.0.0 site.');
        $columns=[
            'guest_controls'=>['id','enabled','channels','revision'],
            'guest_challenges'=>['preview','target_ref','code_cipher','issued_at','dispatch','proof','binding','options'],
            'guest_subscriptions'=>['preview','target_cipher','cancel_cipher','target_ref','cancel_digest','status','mask'],
            'guest_delivery_jobs'=>['subscription_updated_at','revision','subscription_id','event_id','status']
        ];
        foreach($columns as $name=>$keys)
            if($schema->hasTable($name)&&!$schema->hasColumns($name,$keys))
                throw new \LogicException('Incompatible preview schema. Preserve the existing data and use a clean v3 database.');
        foreach(['guests.sql','guest-delivery.sql'] as $file){
            $text=file_get_contents(database_path($file));
            if(!$text)throw new \LogicException('Missing guest schema.');
            foreach(explode(';',preg_replace('/^\s*--[^\n]*/m','',$text)) as $sql){
                if(($sql=trim($sql))==='')continue;
                if(!preg_match('/^CREATE TABLE IF NOT EXISTS (guest_[a-z_]+)\s*\(/',$sql,$m)||!isset($columns[$m[1]]))
                    throw new \LogicException('Unexpected migration statement.');
                $db->statement($sql);
            }
        }
        foreach($columns as $name=>$keys)if(!$schema->hasColumns($name,$keys))throw new \LogicException('Incomplete guest schema.');
        $db->table('guest_controls')->insertOrIgnore(['id'=>1,'enabled'=>0,'channels'=>implode(',',GuestRules::CHANNELS),
            'revision'=>1,'updated_at'=>now()]);
        if(!$db->table('guest_controls')->where('id',1)->exists())throw new \LogicException('Missing guest settings.');
    }
}
