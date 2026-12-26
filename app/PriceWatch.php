<?php

declare(strict_types=1);

namespace App;

use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Optional price readings are a separate series; never overwrite imported display prices. */
final class PriceWatch
{
    public const PERIODS = [
        'monthly' => '月付', 'quarterly' => '季付', 'semiannually' => '半年付',
        'yearly' => '年付', 'biennially' => '两年付', 'triennially' => '三年付',
    ];

    /** Canonical, positive decimal representation that fits MySQL DECIMAL(16,4). */
    public static function decimal(mixed $value): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $value = json_encode($value);
        }
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^(\d{1,12})(?:\.(\d{1,4}))?$/D', trim((string) $value), $m)) {
            return null;
        }
        $whole = ltrim($m[1], '0') ?: '0';
        $result = $whole . '.' . str_pad($m[2] ?? '', 4, '0');
        return $result === '0.0000' ? null : $result;
    }

    private static function units(?string $value): int
    {
        return (int) str_replace('.', '', self::decimal($value) ?? '0');
    }

    public static function save(int $uid, int $pid, array $fields): void
    {
        $row = ['user_id' => $uid, 'product_id' => $pid];
        DB::transaction(static function () use ($row, $fields): void {
            if (!DB::table('subscriptions')->where($row)->lockForUpdate()->first()) {
                throw new InvalidArgumentException('请先订阅这个套餐');
            }
            $data = array_intersect_key($fields, array_flip(['restock', 'price_drop', 'period', 'threshold', 'channels']));
            $data += (array) DB::table('subscription_rules')->where($row)->first();
            $data += ['restock' => 1, 'price_drop' => 0, 'period' => 'yearly', 'threshold' => null, 'channels' => ''];
            foreach (['restock', 'price_drop'] as $flag) {
                if (!in_array($data[$flag], [true, false, 1, 0, '1', '0'], true)) {
                    throw new InvalidArgumentException('请核对提醒开关');
                }
                $data[$flag] = (int) $data[$flag];
            }
            if (!is_string($data['period']) || !isset(self::PERIODS[$data['period']])) {
                throw new InvalidArgumentException('请选择支持的计费周期');
            }
            if ($data['threshold'] === null || $data['threshold'] === '') {
                $data['threshold'] = null;
            } elseif (($data['threshold'] = self::decimal($data['threshold'])) === null) {
                throw new InvalidArgumentException('提醒阈值须大于零，最多四位小数；留空则关闭阈值提醒');
            }
            $channels = $data['channels'] ?? '';
            if (is_string($channels)) {
                $channels = array_filter(array_map('trim', explode(',', $channels)), 'strlen');
            }
            if (!is_array($channels) || array_filter($channels, static fn ($item) => !is_string($item))
                || array_diff($channels, array_keys(Delivery::PERSONAL))) {
                throw new InvalidArgumentException('提醒渠道不在可选范围内');
            }
            $data['channels'] = implode(',', array_unique($channels));
            unset($data['user_id'], $data['product_id']);
            DB::table('subscription_rules')->updateOrInsert($row, $data);
        });
    }

    public static function qualifies(?object $preferences, object $change): bool
    {
        if (!$preferences || ($preferences->period ?? null) !== $change->period) {
            return false;
        }
        $old = self::units((string) ($change->old_amount ?? ''));
        $new = self::units((string) $change->amount);
        $limit = self::units((string) ($preferences->threshold ?? ''));
        return $new > 0 && $old > $new && (!empty($preferences->price_drop)
            || ($limit > 0 && $old > $limit && $new <= $limit));
    }

    private static function value(mixed $row, string $path): mixed
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+){0,15}$/D', $path)) {
            return null;
        }
        foreach (explode('.', $path) as $key) {
            if (!is_array($row) || !array_key_exists($key, $row)) {
                return null;
            }
            $row = $row[$key];
        }
        return $row;
    }

    private static function money(mixed $raw, string $currency): ?string
    {
        if (!is_string($raw)) {
            return self::decimal($raw);
        }
        $currencyMark = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'CNY' => '¥', 'JPY' => '¥'];
        $mark = preg_quote($currencyMark[$currency] ?? '', '~');
        $prefix = $mark === '' ? $currency : "$currency|$mark";
        // No ranges, crossed-out prices, thousands ambiguity, alternate currencies
        // or discount percentages. A single explicit price must fill the field.
        if (!preg_match("~^\\s*(?:$prefix)?\\s*([0-9]{1,12}(?:\\.[0-9]{1,4})?)\\s*(?:$currency)?\\s*$~iuD", $raw, $m)) {
            return null;
        }
        return self::decimal($m[1]);
    }

    /** Extract only configured fields from the same confirmed product response. */
    public static function extract(string $adapter, string $body, array $rule, string $currency): array
    {
        $paths = $rule['prices'] ?? null;
        $currency = strtoupper($currency);
        if (!is_array($paths) || !$paths || !preg_match('/^[A-Z]{3}$/D', $currency)
            || (isset($rule['price_currency']) && $rule['price_currency'] !== $currency)) {
            return [];
        }
        $prices = [];
        try {
            if ($adapter === 'json') {
                $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
                if (isset($rule['currency_path']) && (!is_string($rule['currency_path'])
                    || self::value($json, $rule['currency_path']) !== $currency)) {
                    return [];
                }
            } elseif (in_array($adapter, ['html', 'whmcs', 'bwh'], true)) {
                $doc = HTMLDocument::createFromString($body, LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
                foreach ($doc->querySelectorAll('script,style,noscript,template,[hidden],[aria-hidden="true"],del,s') as $node) {
                    $node->remove();
                }
            } else {
                return [];
            }
            foreach (array_intersect_key($paths, self::PERIODS) as $period => $path) {
                if (!is_string($path) || strlen($path) > 190) {
                    continue;
                }
                if ($adapter === 'json') {
                    $value = self::value($json, $path);
                } else {
                    if (!preg_match('/^[.#][a-zA-Z_][a-zA-Z0-9_-]*$/D', $path)) {
                        continue;
                    }
                    $nodes = $doc->querySelectorAll($path);
                    if (count($nodes) !== 1) {
                        continue;
                    }
                    $value = $nodes->item(0)->textContent;
                }
                $amount = self::money($value, $currency);
                if ($amount !== null) {
                    $prices[$period] = $amount;
                }
            }
        } catch (Throwable) {
            // Invalid optional data must not alter inventory classification.
            return [];
        }
        return $prices;
    }

    /** Under the product row lock. Record the initial point and changes only. */
    public static function record(
        object $product, object $vendor, array $prices, string $now, ?Alerts $batch, int $priceInterval = 0
    ): void
    {
        $currency = strtoupper((string) $product->currency);
        $series = hash('sha256', json_encode([
            $vendor->id, $vendor->adapter, $vendor->rule_json, $product->pid, $product->vurl, $product->rule_json, $currency,
        ], JSON_THROW_ON_ERROR));
        $changes = [];
        foreach (array_intersect_key($prices, self::PERIODS) as $period => $amount) {
            $key = ['product_id' => $product->id, 'period' => $period];
            $last = DB::table('price_observations')->where($key)->orderByDesc('id')->first();
            $old = ($last && $last->series_key === $series && !empty($product->last_success_at))
                ? self::decimal($last->amount) : null;
            if ($old !== $amount) {
                $changes[$period] = $key + [
                    'currency' => $currency, 'old_amount' => $old, 'amount' => $amount,
                    'created_at' => $now, 'series_key' => $series,
                ];
            }
        }
        $historyId = null;
        if (isset($changes['monthly']) || isset($changes['yearly'])) {
            $historyId = DB::table('price_history')->insertGetId([
                'product_id' => $product->id, 'monthly' => $prices['monthly'] ?? null,
                'yearly' => $prices['yearly'] ?? null, 'created_at' => $now,
            ]);
        }
        foreach ($changes as $period => $data) {
            $data['history_id'] = in_array($period, ['monthly', 'yearly'], true) ? $historyId : null;
            $data['id'] = DB::table('price_observations')->insertGetId($data);
            if ($batch && self::units($data['old_amount']) > self::units($data['amount'])) {
                $batch->priceChanged((object) $data, $product, $vendor, $priceInterval);
            }
        }
    }
}
