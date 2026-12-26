<?php
declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CleanupPage
{
    public function screen(Request $r)
    {
        $u=Portal::account($r);
        if (!$u) return redirect('/login');
        abort_unless(Accounts::owner($u) && Portal::admin($r,$u),403);
        $policy=Cleanup::policy();
        $revision=Cleanup::revision($policy);
        $sessionKey='cleanup_preview_'.$u->id;

        if ($r->isMethod('POST')) {
            $params=$r->validate(['revision'=>'required|string|size:64','op'=>'required|in:save,run,cancel']);
            $version=$params['revision'];
            $op=$params['op'];
            try {
                if ($op==='save') {
                    $data=$r->validate(['time'=>'required|date_format:H:i','enabled'=>'sometimes|boolean',
                        'rules'=>'required|array','rules.*'=>'array:days,enabled','rules.*.enabled'=>'sometimes|boolean',
                        'rules.*.days'=>'sometimes|integer|in:'.implode(',',Cleanup::DAYS)]);
                    $rules=[];
                    foreach (CleanupRecords::TYPES as $key=>[, $days]) {
                        if ($days===null) continue;
                        $rule=$data['rules'][$key]??[];
                        $rules[$key]=['enabled'=>(bool)($rule['enabled']??false),'days'=>$days?(int)($rule['days']??0):0];
                    }
                    Cleanup::save(['enabled'=>$r->boolean('enabled'),'time'=>$data['time'],'rules'=>$rules],$version);
                    $message='设置已保存。自动清理会在下一次设定时间开始，保存时不会删除记录。';
                } elseif ($op==='run') {
                    $r->validate(['confirm'=>'accepted']);
                    $seen=$r->session()->pull($sessionKey);
                    if (!$seen || $seen['expires']<time() || !hash_equals($seen['revision'],$version)) {
                        throw new \DomainException('请先重新预览清理范围，再确认提交。');
                    }
                    Cleanup::request($version);
                    $message='本次清理已排队，将在库存巡检后分批执行。';
                } else {
                    Cleanup::cancel($version);
                    $message='已取消本次清理，后续批次不会再执行。';
                }
            } catch (\DomainException|\InvalidArgumentException $e) {
                return redirect('/manage/cleanup')->with('oops',$e->getMessage());
            }
            $r->session()->forget($sessionKey);
            DB::table('audit')->insert(['actor'=>$u->name,'action'=>'cleanup_'.$op,'detail'=>$message,'created_at'=>now()]);
            return redirect('/manage/cleanup')->with('info',$message);
        }

        $state=Cleanup::state();
        $preview=$r->boolean('preview');
        $rows=Cleanup::rows($policy,$preview);
        if ($preview) {
            $r->session()->forget($sessionKey);
            $eligible=[];
            foreach ($policy['rules'] as $key=>$rule) {
                if ($rule['enabled']) $eligible[]=$rows[$key]['expired'];
            }
            if (!in_array(null,$eligible,true) && array_sum($eligible)>0
                && !in_array($state['status'],['queued','deferred','running'],true)) {
                $r->session()->put($sessionKey,['expires'=>time()+600,'revision'=>$revision]);
            }
        }
        return response()->view('cleanup',compact('policy','state','revision','preview','rows'));
    }
}
