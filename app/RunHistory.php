<?php
declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The inventory advisory lock covers this entire lifecycle, including final persistence. */
final class RunHistory
{
    private const TABLE='monitor_runs';
    private const STALE_SEC=300;
    private ?int $id=null;
    private bool $warned=false;

    private function warn(Throwable $e):void
    {
        if(!$this->warned)error_log('Inventory history unavailable: '.get_class($e));
        $this->warned=true;
    }

    private static function encode(array $data):string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function start(string $mode,RunMeter $meter):void
    {
        try{
            // No other sweep can hold this database's lock. A prior open row was interrupted.
            DB::table(self::TABLE)->where('status','running')->update([
                'status'=>'interrupted','finished_at'=>DB::raw('heartbeat_at')
            ]);
            $at=date('Y-m-d H:i:s');
            $this->id=(int)DB::table(self::TABLE)->insertGetId([
                'started_at'=>$at,'heartbeat_at'=>$at,'status'=>'running','mode'=>$mode,
                'backlog_before'=>RunBacklog::snapshot(false)['due'],
                'metrics'=>self::encode($meter->snapshot()),
            ]);
        }catch(Throwable $e){$this->warn($e);}
    }

    private function save(RunMeter $meter,string $status):void
    {
        if($this->id===null)return;
        try{
            $at=date('Y-m-d H:i:s');
            $data=$meter->snapshot();
            $fields=['status'=>$status,'elapsed_ms'=>$meter->elapsed(),'heartbeat_at'=>$at,
                     'metrics'=>self::encode($data)];
            if($status!=='running'){
                $fields['finished_at']=$at;
                try{$fields['backlog_after']=RunBacklog::snapshot(false)['due'];}
                catch(Throwable $e){$this->warn($e);}
            }
            DB::table(self::TABLE)->where('id',$this->id)->where('status','running')->update($fields);
        }catch(Throwable $e){$this->warn($e);}
    }

    public static function track(string $mode,callable $run):array
    {
        $log=new self();
        $meter=new RunMeter(static fn(RunMeter $m)=>$log->save($m,'running'));
        if($mode==='scheduled'){
            try{
                $now=time();
                $recent=DB::table(self::TABLE)->where('mode','scheduled')->where('finished_at','>=',date('Y-m-d H:i:s',$now-900))
                    ->orderByDesc('id')->limit(16)->get(['status','finished_at','metrics'])->all();
                $meter->learn($recent,$now);
            }catch(Throwable $e){$log->warn($e);}
        }
        $log->start($mode,$meter);
        $status='failed';
        try{
            $result=$run($meter);
            $metrics=$meter->snapshot();
            $status=($metrics['unknown']||$metrics['skipped']||$metrics['checked']!==$metrics['expected'])?'partial':'success';
            return $result+[
                'run_id'=>$log->id,'http_requests'=>$metrics['requests'],'http_catalog'=>$metrics['catalog_requests'],
                'http_cart'=>$metrics['cart_requests'],'http_errors'=>$metrics['errors'],'estimated_saved'=>$metrics['saved']
            ];
        }finally{
            // A failed history write must not manufacture an inventory failure, or cause a retry of an order check.
            $log->save($meter,$status);
        }
    }

    public static function row(object $r,int $now):array
    {
        $d=json_decode($r->metrics,true,12,JSON_THROW_ON_ERROR);
        $status=$r->status;
        $elapsed=(int)$r->elapsed_ms;
        $end=$r->finished_at;
        if($status==='running'){
            $age=max(0,$now-(int)strtotime($r->heartbeat_at));
            if($age>self::STALE_SEC){
                $status='interrupted';$end=$r->heartbeat_at;
            }else{
                $elapsed+=$age*1000;
            }
        }
        return ['id'=>(int)$r->id,'mode'=>$r->mode,'status'=>$status,
            'started_at'=>$r->started_at,'finished_at'=>$end,'elapsed_ms'=>$elapsed,
            'backlog_before'=>$r->backlog_before===null?null:(int)$r->backlog_before,
            'backlog_after'=>$r->backlog_after===null?null:(int)$r->backlog_after]+$d;
    }

    public function board(Request $request)
    {
        $user=Portal::account($request);
        abort_unless($user,401);
        abort_unless(Portal::admin($request,$user)&&Accounts::allows($user,'monitor'),403);
        $now=time();
        $runs=[];
        foreach(DB::table(self::TABLE)->orderByDesc('id')->limit(50)->get() as $row){
            $runs[]=self::row($row,$now);
        }
        return response()->json(['now'=>date('Y-m-d H:i:s',$now),'enabled'=>(bool)Portal::settings()['monitor_enabled'],
            'guard'=>WorkerStatus::guard(),'backlog'=>RunBacklog::snapshot(),'runs'=>$runs])
            ->header('Cache-Control','no-store, private');
    }
}
