<?php
namespace App;
use Illuminate\Support\Facades\DB;
final class Jobs{
    public static function record(string $task,callable $work):array {
        $q=DB::table('monitor_heartbeat');
        $q->updateOrInsert(['task'=>$task],['started_at'=>now(),'finished_at'=>null,'stats'=>null]);
        try{
            $stats=$work();
        }catch(\Throwable $e){
            $stats=['error'=>class_basename($e)];throw $e;
        }finally{
            DB::table('monitor_heartbeat')->where('task',$task)->update(['finished_at'=>now(),'stats'=>json_encode($stats,JSON_UNESCAPED_UNICODE)]);
        }
        return $stats;
    }
}
