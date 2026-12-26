<?php
declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;

/** Fixed identifiers only. Neither the form nor saved JSON can supply a table/column name. */
final class CleanupRecords
{
    // Title, retention, cutoff column, additional conditions.
    public const TYPES = [
        'checks'=>['检测记录',7,'created_at','每次检测套餐的结果'],
        'monitor_runs'=>['巡检轮次',7,'finished_at','仅已结束的轮次，清理后看板历史会缩短'],
        'price_history'=>['历史价格',180,'created_at','保留每个套餐的最新价格及仍被引用的记录'],
        'price_observations'=>['自动采价记录',180,'created_at','保留每个计费周期的最新价格及通知所需记录'],
        'delivery_jobs'=>['用户通知记录',30,'updated_at','保留待发、重试中和结果不确定的记录'],
        'guest_delivery_jobs'=>['游客通知记录',30,'updated_at','保留待发、重试中和结果不确定的记录'],
        'alert_log'=>['补货发送日志',30,'updated_at','仅处理已结束的发送记录'],
        'logins'=>['登录日志',30,'created_at','不影响账号'],
        'devices'=>['登录设备',30,'last_seen','只清理已撤销的设备'],
        'audit'=>['操作日志',90,'created_at','管理员的操作记录'],
        'guest_challenges'=>['游客验证码',0,'expires_at','只清理已过期且不在发送中的验证码'],
        'events'=>['库存变化',null,null,'补货、售罄记录始终保留'],
    ];
    private const TERMINAL = "('sent','failed','cancelled','expired')";

    /** Limit each SELECT even when the installation is missing a time index. */
    private static function read(string $sql, array $params=[]): array
    {
        $db=DB::connection();
        if ($db->isMaria()) {
            $sql='SET STATEMENT max_statement_time=0.15 FOR '.$sql;
        } else {
            $sql=preg_replace('/^SELECT /','SELECT /*+ MAX_EXECUTION_TIME(150) */ ',$sql,1);
        }
        return $db->select($sql,$params,false);
    }

    private static function condition(string $key, bool $select): string
    {
        $field=self::TYPES[$key][2];
        if ($field===null) throw new \LogicException('Protected record');
        $where="$key.$field < ?";
        $where.=match($key) {
            'monitor_runs'=>" AND status IN ('success','partial','failed','interrupted')",
            'delivery_jobs','guest_delivery_jobs','alert_log'=>' AND status IN '.self::TERMINAL,
            'devices'=>' AND revoked=1',
            'guest_challenges'=>" AND dispatch <> 'sending'",
            'price_observations'=>" AND NOT EXISTS (SELECT 1 FROM delivery_jobs j
                WHERE j.kind='price' AND j.event_id=price_observations.id)
                AND NOT EXISTS (SELECT 1 FROM guest_delivery_jobs g
                WHERE g.kind='price' AND g.event_id=price_observations.id)",
            'price_history'=>' AND NOT EXISTS (SELECT 1 FROM price_observations o
                WHERE o.history_id=price_history.id)',
            default=>'',
        };
        // A newer row is never itself the last row. Avoid MySQL's same-table subquery on DELETE.
        if ($select && in_array($key,['price_history','price_observations'],true)) {
            $period=$key==='price_history'?'':' AND n.period=price_observations.period';
            $where.=" AND EXISTS (SELECT 1 FROM $key n WHERE n.product_id=$key.product_id
                AND n.id>$key.id$period)";
        }
        return $where;
    }

    private static function cutoff(string $at, int $days): string
    {
        return (new \DateTimeImmutable($at))->modify("-$days days")->format('Y-m-d H:i:s');
    }

    public static function rows(array $policy, bool $preview): array
    {
        $rows=$stats=[];
        $start=hrtime(true);
        $at=now()->format('Y-m-d H:i:s');
        try {
            foreach (self::read("SELECT TABLE_NAME AS name, TABLE_ROWS AS n,
                    DATA_LENGTH+INDEX_LENGTH AS bytes FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'") as $info) {
                $stats[$info->name]=$info;
            }
        } catch (\Throwable) {
            // Estimates may not be available to a restricted database user.
        }
        foreach (self::TYPES as $key=>[$title,$preset,$field,$hint]) {
            $mutable=$field!==null;
            $meta=$stats[$key]??null;
            $count=isset($meta->n)?(int)$meta->n:null;
            $bytes=isset($meta->bytes)?(int)$meta->bytes:null;
            $approx=true;
            $expired=null;
            try {
                if (($count??0)<=20000 && hrtime(true)-$start<1200000000) {
                    $n=(int)self::read("SELECT COUNT(*) AS n FROM (SELECT 1 FROM $key LIMIT 20001) t")[0]->n;
                    if ($n<=20000) { $count=$n; $approx=false; }
                    else $count=max($n,$count??0);
                }
                if ($preview && $mutable && $policy['rules'][$key]['enabled'] && hrtime(true)-$start<1200000000) {
                    $cut=self::cutoff($at,$policy['rules'][$key]['days']);
                    $where=self::condition($key,true);
                    $expired=(int)self::read("SELECT COUNT(*) AS n FROM
                        (SELECT 1 FROM $key WHERE $where LIMIT 20001) t",[$cut])[0]->n;
                }
            } catch (\Throwable) {
                // Never turn an incomplete preview into a confirmed zero.
            }
            $rows[$key]=compact('title','hint','count','approx','bytes','expired','mutable');
        }
        return $rows;
    }

    /**
     * Indexed time windows for large traffic tables. Other tables are visited in
     * bounded primary-key windows: do not restart a full scan at each wake-up.
     * The caller commits the progress cursor and the deletes together.
     */
    public static function batch(string $key, int $days, array &$state, int &$budget): bool
    {
        $field=self::TYPES[$key][2];
        $cut=self::cutoff($state['cutoff'],$days);
        $pk=$key==='guest_challenges'?'challenge':'id';
        $where=self::condition($key,true);
        $limit=$budget;
        if (in_array($key,['checks','monitor_runs','guest_challenges'],true)) {
            $rows=self::read("SELECT $pk FROM $key WHERE $where ORDER BY $field, $pk LIMIT $limit",[$cut]);
            $ids=array_column($rows,$pk);
            $visited=count($ids);
        } else {
            $window=self::read("SELECT id FROM $key WHERE id>? ORDER BY id LIMIT $limit",[$state['cursor']]);
            $visited=count($window);
            if (!$visited) return true;
            $end=(int)end($window)->id;
            $ids=array_column(self::read("SELECT id FROM $key FORCE INDEX (PRIMARY)
                WHERE id>? AND id<=? AND $where LIMIT $limit",[$state['cursor'],$end,$cut]),'id');
            $state['cursor']=$end;
        }
        $budget-=$visited;
        if ($ids) {
            // Recheck mutable conditions on the write. The more expensive price
            // references are append-only and were checked in the timed SELECT.
            $q=DB::table($key)->whereIn($pk,$ids);
            if (in_array($key,['price_history','price_observations'],true)) {
                $q->where($field,'<',$cut);
            } else {
                $q->whereRaw(self::condition($key,false),[$cut]);
            }
            $n=$q->delete();
            $state['counts'][$key]=($state['counts'][$key]??0)+$n;
            $state['removed']+=$n;
        }
        return $visited<$limit;
    }
}
