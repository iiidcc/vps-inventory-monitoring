<?php
declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class Cleanup
{
    public const DAYS=[7,14,30,60,90,180,365];
    public const POLICY='cleanup_policy_v1';
    private const STATE='cleanup_state_v1';
    private const BUSY=['queued','running','deferred'];

    private static function read(string $key): ?array
    {
        $raw=DB::table('settings')->where('k',$key)->value('val');
        if ($raw===null) return null;
        $value=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new RuntimeException('Invalid housekeeping data');
        return $value;
    }

    private static function write(string $key,array $value): void
    {
        DB::table('settings')->upsert([['k'=>$key,'val'=>json_encode($value,
            JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]],['k'],['val']);
    }

    private static function validate(array $policy): array
    {
        if (!is_bool($policy['enabled']??null) || !is_string($policy['time']??null)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$policy['time'])) {
            throw new \InvalidArgumentException('请检查每天开始时间。');
        }
        $rules=[];
        foreach (CleanupRecords::TYPES as $key=>[, $preset]) {
            if ($preset===null) continue;
            $rule=$policy['rules'][$key]??[];
            if (!is_bool($rule['enabled']??null) || !in_array($rule['days']??null,$preset?self::DAYS:[0],true)) {
                throw new \InvalidArgumentException('请检查每一项的保留时间。');
            }
            $rules[$key]=['enabled'=>$rule['enabled'],'days'=>$rule['days']];
        }
        if ($policy['enabled'] && !in_array(true,array_column($rules,'enabled'),true)) {
            throw new \InvalidArgumentException('请至少选择一类需要清理的记录。');
        }
        return ['enabled'=>$policy['enabled'],'time'=>$policy['time'],'rules'=>$rules];
    }

    public static function policy(): array
    {
        $saved=self::read(self::POLICY);
        if ($saved!==null) return self::validate($saved);
        $old=(int)DB::table('settings')->where('k','retention_days')->value('val');
        $rules=[];
        foreach (CleanupRecords::TYPES as $key=>[, $days]) {
            if ($days===null) continue;
            if (in_array($key,['checks','devices'],true) && in_array($old,self::DAYS,true)) $days=$old;
            $rules[$key]=['enabled'=>true,'days'=>$days];
        }
        return ['enabled'=>false,'time'=>'03:38','rules'=>$rules];
    }

    public static function revision(array $policy): string
    {
        return hash('sha256',json_encode($policy,JSON_THROW_ON_ERROR));
    }

    public static function state(): array
    {
        return self::read(self::STATE)??['status'=>'idle','removed'=>0,'counts'=>[],'elapsed_ms'=>0];
    }

    public static function rows(array $policy,bool $preview): array
    {
        return CleanupRecords::rows(self::validate($policy),$preview);
    }

    private static function locked(callable $callback,bool $skip=false): mixed
    {
        $db=DB::connection();
        $lock='cleanup-'.substr(hash('sha256',$db->getDatabaseName()),0,40);
        if ((int)$db->selectOne('SELECT GET_LOCK(?,0) AS held',[$lock],false)->held!==1) {
            if ($skip) return ['status'=>'busy'];
            throw new \DomainException('正在处理一批数据，请稍后再试。');
        }
        try { return $callback(); }
        finally { $db->selectOne('SELECT RELEASE_LOCK(?) AS released',[$lock],false); }
    }

    private static function change(string $revision,callable $update): void
    {
        self::locked(static function() use ($revision,$update) {
            DB::transaction(static function() use ($revision,$update) {
                $policy=self::policy();
                if (!hash_equals(self::revision($policy),$revision)) {
                    throw new \DomainException('设置已经更新，请刷新后重试。');
                }
                $update($policy,self::state());
            });
        });
    }

    public static function save(array $policy,string $revision): void
    {
        $next=self::validate($policy);
        self::change($revision,static function($current,$state) use ($next) {
            if (in_array($state['status'],self::BUSY,true)) {
                throw new \DomainException('请先取消本次清理，或等它结束后再修改设置。');
            }
            self::write(self::POLICY,$next);
            // Do not retroactively trigger today's missed window just because settings changed.
            if (now()->format('H:i')>=$next['time']) $state['day']=now()->toDateString();
            self::write(self::STATE,$state);
        });
    }

    private static function start(array $policy): array
    {
        $keys=array_keys(array_filter($policy['rules'],static fn($r)=>$r['enabled']));
        if (!$keys) throw new \DomainException('请先选择需要清理的类别。');
        return ['status'=>'queued','pending'=>$keys,'cursor'=>0,'revision'=>self::revision($policy),
            'day'=>now()->toDateString(),'cutoff'=>now()->format('Y-m-d H:i:s'),
            'started_at'=>null,'finished_at'=>null,'counts'=>[],'removed'=>0,'elapsed_ms'=>0,'note'=>'等待下一轮库存巡检。'];
    }

    public static function request(string $revision): void
    {
        self::change($revision,static function($policy,$state) {
            if (in_array($state['status'],self::BUSY,true)) throw new \DomainException('已有任务在处理。');
            $next=self::start($policy);
            $next['minute']=$state['minute']??null;
            self::write(self::STATE,$next);
        });
    }

    public static function cancel(string $revision): void
    {
        self::change($revision,static function($policy,$state) {
            if (!in_array($state['status'],self::BUSY,true)) throw new \DomainException('当前没有等待中的任务。');
            $state['day']=now()->toDateString();
            $state['status']='cancelled';
            $state['finished_at']=now()->format('Y-m-d H:i:s');
            $state['note']='已取消，不再处理本次剩余记录。';
            unset($state['pending']);
            self::write(self::STATE,$state);
        });
    }

    private static function budget(): int
    {
        if (PHP_OS_FAMILY!=='Linux') return 500;
        $mem=(string)@file_get_contents('/proc/meminfo');
        // Measured after PHP and the inventory pass are already resident.
        // With 400-448 MiB available, do a fifth of the normal work.
        if (!preg_match('/^MemAvailable:\s*(\d+)/m',$mem,$m) || (int)$m[1]<409600) return 0;
        $budget=(int)$m[1]<458752 ? 100 : 500;
        if (function_exists('sys_getloadavg') && (sys_getloadavg()[0]??0)>2) return 0;
        foreach (['memory'=>5,'io'=>12] as $type=>$limit) {
            $line=(string)@file_get_contents('/proc/pressure/'.$type);
            if (preg_match('/^some avg10=([\d.]+)/',$line,$m) && (float)$m[1]>=$limit) return 0;
        }
        return $budget;
    }

    /** Always called AFTER the inventory pass. No sleeps, extra workers or full-table rebuild. */
    public static function tick(): array
    {
        if (PHP_SAPI!=='cli') return ['status'=>'disabled'];
        try {
            $mode=config('app.preview')?'staging':'production';
            if (config('app.env')!==$mode || config('database.'.$mode.'_database')!==DB::connection()->getDatabaseName()) {
                return ['status'=>'disabled'];
            }
            $result=self::locked(static function() {
                $policy=self::policy();
                $state=self::state();
                $now=now();
                $day=$now->toDateString();
                if (($state['minute']??'')===$now->format('Y-m-d H:i')) return ['status'=>'skipped'];
                if (!in_array($state['status'],self::BUSY,true)) {
                    if (!$policy['enabled'] || ($state['day']??'')>=$day || $now->format('H:i')<$policy['time']) {
                        return ['status'=>'idle'];
                    }
                    $state=self::start($policy);
                }
                if (!hash_equals($state['revision'],self::revision($policy))) throw new RuntimeException('Policy mismatch');
                $state['minute']=$now->format('Y-m-d H:i');
                $state['day']=$day;
                return self::step($state,$policy);
            },true);
            return $result;
        } catch (Throwable $e) {
            error_log('Cleanup skipped: '.get_class($e));
            return ['status'=>'failed'];
        }
    }

    private static function step(array $state,array $policy): array
    {
        $db=DB::connection();
        $start=hrtime(true);
        $timeouts=$db->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS row_s, @@SESSION.lock_wait_timeout AS meta_s',[],false);
        try {
            $db->statement('SET SESSION innodb_lock_wait_timeout=1, SESSION lock_wait_timeout=1');
            $budget=self::budget();
            if (!$budget) {
                $state['status']='deferred';
                $state['note']='服务器繁忙，等有余量时继续。';
                self::write(self::STATE,$state);
                return $state;
            }
            $state['started_at']??=now()->format('Y-m-d H:i:s');
            try {
                return $db->transaction(static function() use ($policy,$state,$start,$budget) {
                    while ($budget>0 && $state['pending'] && hrtime(true)-$start<500000000) {
                        $key=$state['pending'][0];
                        if (!CleanupRecords::batch($key,$policy['rules'][$key]['days'],$state,$budget)) break;
                        array_shift($state['pending']);
                        $state['cursor']=0;
                    }
                    $state['status']=$state['pending']?'running':'done';
                    $state['note']=$state['pending']?'本轮已结束，下一轮巡检后继续。':'本次清理已结束。';
                    if (!$state['pending']) $state['finished_at']=now()->format('Y-m-d H:i:s');
                    $state['elapsed_ms']+=(int)ceil((hrtime(true)-$start)/1000000);
                    self::write(self::STATE,$state);
                    return $state;
                });
            } catch (Throwable $e) {
                // The whole slice was rolled back. Do not spin on a broken table or a long-held lock.
                $state['status']='failed';
                $state['note']='本批未完成，已停止本次清理。请检查数据库负载及表结构，再重新预览。';
                $state['finished_at']=now()->format('Y-m-d H:i:s');
                $state['elapsed_ms']+=(int)ceil((hrtime(true)-$start)/1000000);
                error_log('Cleanup batch stopped: '.get_class($e).' code '.$e->getCode());
                if ($db->transactionLevel()===0) self::write(self::STATE,$state);
                return $state;
            }
        } finally {
            $db->statement('SET SESSION innodb_lock_wait_timeout='.(int)$timeouts->row_s.
                ', SESSION lock_wait_timeout='.(int)$timeouts->meta_s);
        }
    }
}
