<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Transactional MySQL outbox. Jobs contain references only, never credentials,
 * raw promotion links or recipient data. Destinations are re-resolved at send time.
 */
final class Delivery
{
    public const PERSONAL = [
        'tg' => 'telegram', 'ft' => 'serverchan', 'email' => 'email',
        'bark' => 'bark', 'pushplus' => 'pushplus',
    ];
    public const PUBLIC_CHANNELS = ['tg_channel', 'wecom', 'dingtalk', 'feishu', 'webhook'];
    private const LIFETIME = 1800;
    private const ATTEMPTS = 3;

    private static function setting(string $name): mixed
    {
        return json_decode((string) DB::table('settings')->where('k', $name)->value('val'), true);
    }

    private static function channels(): array
    {
        $raw = self::setting('channels');
        return is_string($raw)
            ? array_intersect([...array_keys(self::PERSONAL), ...self::PUBLIC_CHANNELS], array_map('trim', explode(',', $raw)))
            : [];
    }

    private static function secretConfig(): array
    {
        $raw = DB::table('settings')->where('k', 'delivery_secrets')->value('val');
        $keys = $raw ? decrypt($raw) : [];
        if (!is_array($keys)) {
            return [];
        }
        $keys['telegram_token'] = ($keys['telegram_token'] ?? '') ?: config('app.telegram_token');
        $keys['telegram_channel'] = ($keys['telegram_channel'] ?? '') ?: config('app.telegram_channel');
        $keys['webhook_hosts'] = ($keys['webhook_hosts'] ?? '') ?: config('mail.inventory_webhook_hosts', '');
        return $keys;
    }

    /** Read-only capability check for both the web form and CLI. It never opens a transport. */
    public static function guestChannels(): array
    {
        if (config('app.alerts_enabled', false) !== true || config('app.env') !== 'production'
            || config('app.preview', true) !== false || !GuestSubscriptions::supported()
            || !preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/?$~D', (string) config('app.url'))) {
            return [];
        }
        try {
            $enabled = self::channels();
            if (!array_intersect($enabled, array_keys(self::PERSONAL))) {
                return [];
            }
            // Synthetic addresses are used solely to validate site-side prerequisites.
            $checks = DeliveryTransport::inspect(self::secretConfig(), [
                'email' => 'format@example.invalid', 'telegram' => '123456',
                'serverchan' => 'SCT' . str_repeat('X', 16), 'bark' => str_repeat('X', 16),
                'pushplus' => str_repeat('X', 32),
            ]);
            $names = [];
            foreach (self::PERSONAL as $code => $name) {
                if (in_array($code, $enabled, true) && !empty($checks[$code]['configured'])
                    && ($code === 'email' || function_exists('curl_init'))) {
                    $names[] = $name;
                }
            }
            return $names;
        } catch (Throwable) {
            return [];
        }
    }

    /** Only claimed verification challenges may call this. Never accept an arbitrary message. */
    public static function guestSend(
        string $channel, #[\SensitiveParameter] string $target, #[\SensitiveParameter] string $body, int $id
    ): array {
        if (!Alerts::readySince() || !GuestDelivery::production() || $id <= 0
            || !preg_match('/^[0-9]{6}$/D', $body)) {
            return ['cancelled', '当前不可发送验证码'];
        }
        $code = array_search($channel, self::PERSONAL, true);
        if ($code === false || !in_array($channel, GuestDelivery::activeChannels(), true)) {
            return ['cancelled', '此接收渠道未开放'];
        }
        try {
            $target = GuestRules::canonical($channel, $target);
            return DeliveryTransport::verification($id, $code, $target, self::secretConfig(), $body);
        } catch (Throwable) {
            return ['failed', '接收渠道或配置异常'];
        }
    }

    private static function profile(object $row): ?array
    {
        try {
            $profile = !empty($row->profile) ? decrypt($row->profile) : [];
        } catch (Throwable) {
            return null;
        }
        if (!is_array($profile) || !in_array($profile['notices'] ?? 0, [1, true, '1'], true)
            || Alerts::quiet((string) ($profile['quiet'] ?? ''), date('H:i'))) {
            return null;
        }
        return $profile;
    }

    private static function subscribers(int $id)
    {
        return DB::table('subscriptions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('subscription_rules as r', static function ($join) {
                $join->on('r.user_id', '=', 's.user_id')->on('r.product_id', '=', 's.product_id');
            })->where('s.product_id', $id)->where('u.enabled', 1)
            ->select('u.id', 'u.profile', 'r.restock', 'r.price_drop', 'r.threshold', 'r.period', 'r.channels');
    }

    public static function recipientChannels(array $allowed, object $row, array $profile, ?object $price): array
    {
        if ($price ? !PriceWatch::qualifies($row, $price) : !(int) ($row->restock ?? 1)) {
            return [];
        }
        if (!empty($row->channels)) {
            $allowed = array_intersect($allowed, explode(',', $row->channels));
        }
        $selected = [];
        foreach (self::PERSONAL as $code => $field) {
            if (!empty($profile[$field]) && in_array($code, $allowed, true)) {
                $selected[] = $code;
            }
        }
        return $selected;
    }

    public static function enqueue(string $kind, int $event, int $product, ?object $price = null): void
    {
        if (!Alerts::enabled() || !$event || !$product || $kind !== ($price ? 'price' : 'restock')) {
            return;
        }
        $allowed = self::channels();
        if (!$allowed) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $write = static function (int $uid, string $channel) use ($kind, $event, $product, $now): void {
            DB::table('delivery_jobs')->insertOrIgnore([
                'kind' => $kind, 'event_id' => $event, 'user_id' => $uid, 'channel' => $channel,
                'product_id' => $product, 'status' => 'pending', 'attempts' => 0, 'next_at' => $now,
                'created_at' => $now, 'updated_at' => $now, 'reason' => '待投递',
            ]);
        };
        // A personal price preference must never produce a public broadcast.
        if ($kind === 'restock') {
            foreach (array_intersect($allowed, self::PUBLIC_CHANNELS) as $channel) {
                $write(0, $channel);
            }
        }
        if (!array_intersect($allowed, array_keys(self::PERSONAL))) {
            return;
        }
        foreach (self::subscribers($product)->lazyById(100, 'u.id', 'id') as $row) {
            $profile = self::profile($row);
            if ($profile) {
                foreach (self::recipientChannels($allowed, $row, $profile, $price) as $channel) {
                    $write((int) $row->id, $channel);
                }
            }
        }
        if (class_exists(GuestDelivery::class) && GuestDelivery::production()) {
            GuestDelivery::enqueue($kind, $event, $product, $price, $now);
        }
    }

    /** The retry classification is conservative: never retry ambiguous receipt. */
    public static function outcome(string $status, int $attempt): array
    {
        if ($status === 'retry') {
            return $attempt >= self::ATTEMPTS ? ['failed', 0] : ['retry', $attempt === 1 ? 60 : 300];
        }
        return [in_array($status, ['sent', 'failed', 'cancelled', 'uncertain', 'expired'], true)
            ? $status : 'uncertain', 0];
    }

    /** Recheck current eligibility and the exact event immediately before dispatch. */
    private static function deliver(object $job, int $baseline, bool $guest): array
    {
        if (strtotime($job->created_at) < max($baseline, time() - self::LIFETIME)) {
            return ['expired', '消息超过有效期，未补发'];
        }
        $allowed = self::channels();
        if (!in_array($job->channel, $allowed, true) || in_array(self::setting('monitor_enabled'), [0, false, '0'], true)) {
            return ['cancelled', '渠道或监控已停用'];
        }
        $product = DB::table('products')->whereNull('deleted_at')->find($job->product_id);
        $vendor = $product ? DB::table('vendors')->find($product->vendor_id) : null;
        foreach ([$product, $vendor] as $row) {
            if (!$row || !$row->enabled || !$row->monitor || !$row->visible || !$row->notify) {
                return ['cancelled', '套餐或商家已不满足投递条件'];
            }
        }
        if ((int) $product->stock !== 1 || $product->failures || Monitor::stale($product, (int) $vendor->interval_sec)) {
            return ['cancelled', '库存不再确认为有货'];
        }
        $price = null;
        if ($job->kind === 'price') {
            $price = DB::table('price_observations')->where('product_id', $product->id)->find($job->event_id);
            if (!$price || (!$guest && !$job->user_id) || $price->currency !== strtoupper($product->currency)
                || (int) DB::table('price_observations')->where('product_id', $product->id)
                    ->where('period', $price->period)->max('id') !== (int) $job->event_id) {
                return ['cancelled', '价格事件已失效'];
            }
            $product->price = $price->amount;
            $product->old_price = $price->old_amount;
            $product->period = PriceWatch::PERIODS[$price->period] ?? $price->period;
            $template = '【降价提醒】{vendor} · {name}，{period} {old_price} 降至 {price} {currency}';
        } elseif ($job->kind === 'restock') {
            $event = DB::table('events')->where('product_id', $product->id)->orderByDesc('id')->first();
            if (!$event || (int) $event->id !== (int) $job->event_id || (string) $event->old_stock !== '0'
                || (string) $event->stock !== '1') {
                return ['cancelled', '补货事件已失效'];
            }
            $template = self::setting('notification_template');
        } else {
            return ['cancelled', '事件类型无效'];
        }
        $target = '';
        $unsubscribe = null;
        if ($guest) {
            $recipient = GuestDelivery::resolve($job, $product, $price);
            if (!$recipient) {
                return ['cancelled', '游客订阅、渠道或接收条件已变更'];
            }
            [$target, $unsubscribe] = $recipient;
        } elseif ($job->user_id) {
            $sub = self::subscribers($product->id)->where('u.id', $job->user_id)->first();
            $profile = $sub ? self::profile($sub) : null;
            if (!$profile || !in_array($job->channel, self::recipientChannels($allowed, $sub, $profile, $price), true)) {
                return ['cancelled', '订阅或用户偏好已变化'];
            }
            $target = (string) $profile[self::PERSONAL[$job->channel]];
        } elseif (!in_array($job->channel, self::PUBLIC_CHANNELS, true)) {
            return ['cancelled', '无有效接收人'];
        }
        $body = Alerts::render(is_string($template) ? $template : '', $product, $vendor,
            (string) config('app.url'), $job->created_at);
        return DeliveryTransport::send($job, $target, self::secretConfig(), $body, $unsubscribe);
    }

    /** Serialized by an atomic per-job claim; safe with overlapping CLI workers. */
    public static function tick(int $limit = 30): array
    {
        $stats = array_fill_keys(['sent', 'failed', 'retry', 'cancelled', 'uncertain', 'expired'], 0);
        $baseline = Alerts::readySince();
        if (!$baseline) {
            return $stats + ['disabled' => true];
        }
        $now = date('Y-m-d H:i:s');
        $limit = min(100, max(1, $limit));
        $tables = ['delivery_jobs'];
        if (class_exists(GuestDelivery::class) && GuestDelivery::production()) {
            $tables[] = 'guest_delivery_jobs';
        }
        $jobs = [];
        foreach ($tables as $table) {
            // A process killed after dispatch may already have sent it. Do not replay.
            $stats['uncertain'] += DB::table($table)->where('status', 'sending')
                ->where('updated_at', '<', date('Y-m-d H:i:s', time() - 180))
                ->update(['status' => 'uncertain', 'reason' => '投递中断，禁止自动重发', 'updated_at' => $now]);
            $due = DB::table($table)->whereIn('status', ['pending', 'retry'])
                ->where('next_at', '<=', $now)->where('attempts', '<', self::ATTEMPTS)
                ->orderBy('next_at')->orderBy('id')->limit($limit)->get();
            foreach ($due as $job) {
                $jobs[] = [$job->next_at, $job->id, $table, $job];
            }
        }
        // Keep the original bound across both queues, prioritising the earliest due time.
        usort($jobs, static fn ($a, $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        foreach (array_slice($jobs, 0, $limit) as [, , $table, $job]) {
            $guest = $table === 'guest_delivery_jobs';
            if (!Alerts::enabled()) {
                break;
            }
            $attempt = (int) $job->attempts + 1;
            $claim = DB::table($table)->where('id', $job->id)->where('status', $job->status)
                ->where('attempts', $job->attempts)->update([
                    'status' => 'sending', 'attempts' => $attempt, 'updated_at' => date('Y-m-d H:i:s'),
                    'reason' => '正在处理', 'next_at' => null,
                ]);
            if ($claim !== 1) {
                continue;
            }
            try {
                [$raw, $reason] = self::deliver($job, $baseline, $guest);
            } catch (Throwable) {
                [$raw, $reason] = ['uncertain', '处理异常，未自动重发'];
            }
            [$status, $delay] = self::outcome($raw, $attempt);
            if ($raw === 'retry' && $status === 'failed') {
                $reason = '达到三次投递上限';
            }
            $finished = date('Y-m-d H:i:s');
            $update = ['status' => $status, 'reason' => $reason, 'updated_at' => $finished];
            $written = DB::table($table)->where('id', $job->id)->where('status', 'sending')
                ->where('attempts', $attempt)->update($update + [
                    'next_at' => $delay ? date('Y-m-d H:i:s', time() + $delay) : null,
                ]);
            if ($written !== 1) {
                continue;
            }
            $stats[$status]++;
            if (!$guest && $job->kind === 'restock' && $status !== 'retry') {
                DB::table('alert_log')->insertOrIgnore($update + [
                    'event_id' => $job->event_id, 'user_id' => $job->user_id, 'channel' => $job->channel,
                    'created_at' => $job->created_at,
                ]);
            }
        }
        return $stats + ['disabled' => false];
    }
}
