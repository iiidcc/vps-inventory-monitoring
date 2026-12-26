<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException as Bad;

/** Job references only, without any joins to targets, profiles, challenges or credentials. */
final class NoticeQueue
{
    private const STATES = ['pending', 'retry', 'sending', 'failed', 'uncertain', 'cancelled', 'sent', 'expired'];
    private const TABLES = ['member' => 'delivery_jobs', 'guest' => 'guest_delivery_jobs'];

    private static function source(string $queue)
    {
        $scope = $queue === 'guest' ? "'guest'" : "CASE WHEN j.user_id=0 THEN 'public' ELSE 'member' END";
        return DB::table(self::TABLES[$queue] . ' as j')->select('j.id', 'j.product_id', 'j.channel',
            'j.kind', 'j.status', 'j.attempts', 'j.next_at', 'j.reason', 'j.created_at', 'j.updated_at', 'j.event_id')
            ->selectRaw("'$queue' as queue, $scope as scope");
    }

    /** Never revive an ambiguous, stale, exhausted or already-delivered job. */
    public static function canRetry(object $job, array $state): bool
    {
        $time = strtotime($job->created_at);
        return $job->status === 'failed' && !$state['preview'] && $state['worker_ready'] && $state['alerts_enabled']
            && $state['monitor_enabled'] && $state['baseline'] !== null
            && $job->attempts >= 1 && $job->attempts < $state['policy']['attempts']
            && $time <= time() && $time >= max($state['baseline'], time() - 60 * $state['policy']['lifetime'])
            && Delivery::permits($state['policy'], $job->kind)
            && in_array($job->channel, $state['enabled'], true);
    }

    public static function canCancel(object $job): bool
    {
        return in_array($job->status, ['pending', 'retry'], true);
    }

    public static function listing(array $data, array $state): array
    {
        $filters = ['channel' => array_keys(NoticeConfig::NAMES), 'kind' => ['restock', 'price'],
            'scope' => ['member', 'guest', 'public'], 'status' => self::STATES];
        $union = self::source('member')->unionAll(self::source('guest'));
        $q = DB::query()->fromSub($union, 'jobs');
        foreach ($filters as $key => $allowed) {
            $v = $data[$key] ?? '';
            if ($v === '' || $v === 'all') {
                continue;
            }
            if (!in_array($v, $allowed, true)) {
                throw new Bad('筛选项无效。');
            }
            if ($key !== 'status') {
                $q->where('jobs.' . $key, $v);
            }
        }
        $search = $data['q'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 100) {
            throw new Bad('搜索词请控制在 100 字以内。');
        }
        $search = trim($search);
        if ($search !== '') {
            $q->where(static function ($q) use ($search) {
                $q->whereIn('jobs.product_id', DB::table('products')->select('id')
                    ->whereRaw('LOCATE(?,name)>0', [$search])->orWhere('pid', $search));
                if (ctype_digit($search)) {
                    $q->orWhere('jobs.product_id', (int) $search)->orWhere('jobs.id', (int) $search);
                }
            });
        }
        $counts = array_fill_keys(self::STATES, 0);
        foreach ((clone $q)->selectRaw('jobs.status, count(*) as n')->groupBy('jobs.status')->get() as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->n;
            }
        }
        $counts['all'] = array_sum($counts);
        $status = ($data['status'] ?? '') ?: 'all';
        if ($status !== 'all') {
            $q->where('jobs.status', $status);
        }
        $total = $counts[$status];
        $page = max(1, min((int) ceil($total / 20), (int) ($data['page'] ?? 1)));
        $items = $q->orderByDesc('jobs.created_at')->orderByDesc('jobs.id')->orderBy('jobs.queue')
            ->forPage($page, 20)->get();
        $names = DB::table('products')->whereIn('id', $items->pluck('product_id'))->pluck('name', 'id');
        foreach ($items as $item) {
            foreach (['id', 'product_id', 'attempts', 'event_id'] as $key) {
                $item->$key = (int) $item->$key;
            }
            $item->product = mb_substr(trim(strip_tags($names[$item->product_id] ?? '套餐已移除')), 0, 120);
            // The worker writes fixed messages, never response bodies. Suppress old imported URLs or identifiers.
            if (preg_match('~://|@|[a-zA-Z0-9_-]{20,}~', $item->reason)) {
                $item->reason = '历史信息已隐藏';
            }
            $item->can_cancel = self::canCancel($item);
            $item->can_retry = self::canRetry($item, $state);
        }
        return compact('counts', 'total', 'items', 'page') + ['per_page' => 20];
    }

    /** In the caller's transaction. A manual retry preserves the attempt count, event and creation timestamp. */
    public static function change(array $data, array $state): string
    {
        $queue = $data['queue'] ?? null;
        $id = $data['id'] ?? null;
        $action = $data['action'] ?? null;
        if (!is_string($queue) || !isset(self::TABLES[$queue]) || !is_int($id) || $id <= 0
            || !in_array($action, ['retry', 'cancel'], true)) {
            throw new Bad('任务标识无效。');
        }
        $q = DB::table(self::TABLES[$queue])->where('id', $id);
        $job = (clone $q)->lockForUpdate()->first();
        $retry = $action === 'retry';
        if (!$job || !($retry ? self::canRetry($job, $state) : self::canCancel($job))) {
            throw new Bad($retry ? '当前任务不能重试；请核对环境、有效期、尝试次数及投递状态。' : '只可取消尚未领取的待投递或重试任务。');
        }
        $n = $q->where('status', $job->status)->where('attempts', $job->attempts)->update([
            'status' => $retry ? 'retry' : 'cancelled', 'next_at' => $retry ? now() : null, 'updated_at' => now(),
            'reason' => $retry ? '站长申请重试，待后台复核' : '站长已取消',
        ]);
        if ($n !== 1) {
            throw new Bad('任务状态已更新，请刷新列表。');
        }
        return $retry ? '已申请重试；后台会重新核验投递条件。' : '任务已取消。';
    }
}
