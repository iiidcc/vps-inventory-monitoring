<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Separate outbox: a guest subscription ID never doubles as a registered user ID. */
final class GuestDelivery
{
    public static function production(): bool
    {
        return Alerts::enabled() && GuestSubscriptions::supported() && !GuestSubscriptions::lab();
    }

    public static function activeChannels(?array $state = null): array
    {
        if (!self::production()) {
            return [];
        }
        $state ??= GuestSubscriptions::state();
        if (empty($state['enabled'])) {
            return [];
        }
        $settings = Portal::settings();
        if (empty($settings['allow_sub']) || empty($settings['monitor_enabled'])) {
            return [];
        }
        return array_values(array_intersect($state['channels'], Delivery::guestChannels()));
    }

    private static function matches(object $row, string $kind, int $product, ?object $price): bool
    {
        return (int) $row->preview === 0 && GuestRules::matches((array) $row, $kind, $price ?? (object) [
            'product_id' => $product, 'old_stock' => 0, 'stock' => 1,
        ]);
    }

    /** Called in the same transaction as a newly confirmed event. No recipient decryption here. */
    public static function enqueue(string $kind, int $event, int $product, ?object $price, string $now): void
    {
        if (!self::production() || $kind !== ($price ? 'price' : 'restock') || $event <= 0 || $product <= 0) {
            return;
        }
        $state = GuestSubscriptions::state();
        $channels = self::activeChannels($state);
        if (!$channels || !DB::table('products')->where('id', $product)->value('allow_sub')) {
            return;
        }
        $rows = DB::table('guest_subscriptions')
            ->where(['product_id' => $product, 'preview' => 0, 'status' => 'active'])
            ->whereIn('channel', $channels)
            ->select('id', 'product_id', 'channel', 'preview', 'status', 'restock', 'price_drop',
                'threshold', 'period', 'updated_at');
        foreach ($rows->lazyById(100) as $row) {
            $code = array_search($row->channel, Delivery::PERSONAL, true);
            if ($code === false || !self::matches($row, $kind, $product, $price)) {
                continue;
            }
            DB::table('guest_delivery_jobs')->insertOrIgnore([
                'kind' => $kind, 'event_id' => $event, 'product_id' => $product, 'channel' => $code,
                'subscription_id' => $row->id, 'subscription_updated_at' => $row->updated_at,
                'revision' => $state['revision'], 'status' => 'pending', 'attempts' => 0,
                'next_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'reason' => '待投递',
            ]);
        }
    }

    /** The common worker has already checked freshness, event ID, product and vendor switches. */
    public static function resolve(object $job, object $product, ?object $price): ?array
    {
        if (!self::production() || empty($product->allow_sub) || !isset(Delivery::PERSONAL[$job->channel])) {
            return null;
        }
        $state = GuestSubscriptions::state();
        $name = Delivery::PERSONAL[$job->channel];
        if ((int) $job->revision !== (int) $state['revision']
            || !in_array($name, self::activeChannels($state), true)) {
            return null;
        }
        $row = DB::table('guest_subscriptions')->where([
            'product_id' => $product->id, 'channel' => $name, 'status' => 'active', 'preview' => 0,
            'updated_at' => $job->subscription_updated_at,
        ])->find((int) $job->subscription_id);
        if (!$row || empty($row->target_ref) || empty($row->target_cipher)
            || !self::matches($row, $job->kind, (int) $product->id, $price)) {
            return null;
        }
        try {
            $target = GuestRules::canonical($name, Crypt::decryptString($row->target_cipher));
            $ref = hash_hmac('sha256', "guest-channel\0" . $name . "\0" . $target, config('app.key'));
            if (!hash_equals($row->target_ref, $ref)) {
                return null;
            }
            return [$target, GuestSubscriptions::unsubscribePath($row)];
        } catch (Throwable) {
            return null;
        }
    }
}
