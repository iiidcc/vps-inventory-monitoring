<?php
declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;

/** Read-only snapshot of products due under the normal scheduler, not a count of queued alerts. */
final class RunBacklog
{
    private const LIMIT = 20;

    public static function snapshot(bool $details = true): array
    {
        $out = ['enabled'=>0, 'due'=>0, 'overdue'=>0, 'oldest_sec'=>0, 'items'=>[]];
        $cfg = Portal::settings();
        if (empty($cfg['monitor_enabled'])) {
            return $out;
        }

        $subscribed = !empty($cfg['tier_enabled'])
            ? array_fill_keys(DB::table('subscriptions')->distinct()->pluck('product_id')->all(), true)
            : [];
        if (!empty($cfg['tier_enabled']) && class_exists(GuestSubscriptions::class)) {
            foreach (GuestSubscriptions::counts() as $id => $count) {
                if ($count > 0) $subscribed[$id] = true;
            }
        }
        $query = DB::table('products as p')->join('vendors as v', 'p.vendor_id', '=', 'v.id')
            ->whereNull('p.deleted_at')->where('p.enabled', 1)->where('p.monitor', 1)
            ->where('v.enabled', 1)->where('v.monitor', 1)
            ->select(['p.id','p.stock','p.hot','p.failures','p.checked_at','p.next_at','v.interval_sec','v.adapter']);
        if ($details) {
            $query->addSelect(['p.pid','v.name as vendor'])->selectRaw('SUBSTR(p.name,1,240) AS name');
        }

        $now = time();
        $compare = static fn(array $a,array $b):int =>
            ($b['overdue_sec'] <=> $a['overdue_sec']) ?: ($a['id'] <=> $b['id']);
        foreach ($query->cursor() as $p) {
            ++$out['enabled'];
            // Wake the feed check even with no due carts. Keep the cheap queue
            // projection: the planner validates the actual product URL and rules.
            if(!empty($cfg['tier_enabled']) && ($p->adapter??'')==='bwh'
                && isset($p->stock) && (int)$p->stock===0) $out['patrol']=true;
            [$tier, , $due] = TierPolicy::timing($p, $cfg, (int)$p->interval_sec, isset($subscribed[$p->id]));
            if ($due > $now) {
                continue;
            }

            ++$out['due'];
            // A missing timestamp means "check now"; the actual waiting time is unknown.
            $wait = $due ? $now - $due : 0;
            $out['overdue'] += (int)($wait > 60);
            $out['oldest_sec'] = max($out['oldest_sec'], $wait);
            if (!$details) {
                continue;
            }
            $item = [
                'id'=>(int)$p->id, 'pid'=>(string)$p->pid,
                'name'=>trim(strip_tags((string)$p->name)), 'vendor'=>trim(strip_tags((string)$p->vendor)),
                'tier'=>$tier, 'due_at'=>$due ? date('Y-m-d H:i:s', $due) : null, 'overdue_sec'=>$wait,
            ];
            if (count($out['items']) === self::LIMIT && $compare($item, $out['items'][self::LIMIT-1]) >= 0) {
                continue;
            }
            $out['items'][] = $item;
            usort($out['items'], $compare);
            if (count($out['items']) > self::LIMIT) {
                array_pop($out['items']);
            }
        }
        return $out;
    }
}
