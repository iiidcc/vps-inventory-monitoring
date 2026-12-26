<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;

/**
 * A sweep may only enqueue confirmed, *new* transitions in its own transaction.
 * No network transport is reachable from this class or from the web application.
 */
final class Alerts
{
    private bool $closed = false;

    private function __construct(
        private readonly string $file,
        private readonly int $baseline,
        private readonly bool $initial,
        private readonly int $floor,
        private readonly int $priceFloor,
    ) {}

    private static function production(): bool
    {
        return PHP_SAPI === 'cli' && config('app.preview', true) === false
            && config('app.env') === 'production'
            && (string) config('database.production_database') !== ''
            && config('database.connections.mysql.database') === config('database.production_database')
            && DB::connection()->getDatabaseName() === config('database.production_database');
    }

    public static function enabled(): bool
    {
        return self::production() && config('app.alerts_enabled', false) === true
            && self::origin((string) config('app.url'), true) !== '';
    }

    private static function marker(): string
    {
        return storage_path('framework/inventory-alerts-v2-' . substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 20));
    }

    public static function readySince(): ?int
    {
        if (!self::enabled()) {
            return null;
        }
        return self::workerBaseline();
    }

    /** Read-only status for a bound owner dashboard. Not a transport permission. */
    public static function workerBaseline(): ?int
    {
        if (config('app.preview', true) !== false || config('app.env') !== 'production'
            || config('app.alerts_enabled', false) !== true
            || !(string) config('database.production_database')
            || config('database.connections.mysql.database') !== config('database.production_database')
            || DB::connection()->getDatabaseName() !== config('database.production_database')
            || self::origin((string) config('app.url'), true) === '') {
            return null;
        }
        $file = self::marker();
        clearstatcache(true, $file);
        $state = is_file($file) ? (string) @file_get_contents($file) : '';
        if (!preg_match('/^ready:(\d+)$/D', $state, $match)
            || (int) $match[1] < 1 || (int) $match[1] > time()
            || (int) @filemtime($file) < time() - 86400) {
            return null;
        }
        return (int) $match[1];
    }

    public static function begin(): ?self
    {
        if (!self::production()) {
            return null;
        }
        $file = self::marker();
        if (!self::enabled()) {
            if (is_file($file)) {
                @file_put_contents($file, 'disabled', LOCK_EX);
            }
            return null;
        }
        $baseline = self::readySince();
        if (@file_put_contents($file, 'running', LOCK_EX) !== 7) {
            return null;
        }
        return new self($file, $baseline ?? time(), $baseline === null,
            (int) DB::table('events')->max('id'), (int) DB::table('price_observations')->max('id'));
    }

    public function calibrating(): bool
    {
        return $this->initial;
    }

    public function complete(): void
    {
        $this->closed = true;
        @file_put_contents($this->file, 'ready:' . $this->baseline, LOCK_EX);
    }

    public static function quiet(string $window, string $now): bool
    {
        if ($window === '') {
            return false;
        }
        $clock = '(?:[01]\d|2[0-3]):[0-5]\d';
        if (!preg_match('/^(' . $clock . ')-(' . $clock . ')$/D', $window, $m)) {
            return true;
        }
        return $m[1] < $m[2] ? ($now >= $m[1] && $now < $m[2]) : ($now >= $m[1] || $now < $m[2]);
    }

    private static function origin(string $base, bool $secure): string
    {
        $base = rtrim(trim($base), '/');
        if (!preg_match('~^(https?)://([a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?$~D', $base, $m)
            || ($secure && $m[1] !== 'https') || !filter_var($m[2], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || (isset($m[3]) && ((int) $m[3] < 1 || (int) $m[3] > 65535))) {
            return '';
        }
        return $base;
    }

    private static function plain(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = (string) $value;
        for ($i = 0; $i < 2; $i++) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($text)));
    }

    /** No user URL, markup, markdown links or raw affiliate parameters survive.
     * Only numeric decimal points have a meaning in the plain-text portion. */
    private static function textOnly(string $text): string
    {
        $text = str_replace(["\r", '。', '．', '｡', '：', '／', '＼'], ["\n", '.', '.', '.', ':', '/', '/'], $text);
        $text = (string) preg_replace('/[^\P{C}\n]/u', '', $text);
        $text = (string) preg_replace('~(?:[a-z][a-z0-9+.-]*://|(?:http|https|mailto|tg|ftp|file|javascript|tel):|www\.|//|(?:aff(?:iliate)?|ref|utm_\w+)=)[^\s]*~iu', ' ', $text);
        $text = (string) preg_replace('~(?:[\p{L}\p{N}_-]+\.)+[\p{L}][\p{L}\p{N}-]*(?:/[^\s]*)?|\b\d{1,3}(?:\.\d{1,3}){3}\b~u', ' ', $text);
        $text = (string) preg_replace('~(?<![0-9])\.(?![0-9])|(?<![0-9])\.|\.(?![0-9])|(?<![0-9]):|:(?![0-9])~u', ' ', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}\p{M} .:\n,!，！？、；（）【】+$¥€£%#_-]/u', ' ', $text);
        $text = (string) preg_replace('/\d+(?:\.\d+){2,}/', ' ', $text);
        $text = (string) preg_replace('/ +/', ' ', $text);
        $text = (string) preg_replace('/ *\n(?: *\n)* */', "\n", $text);
        return trim($text);
    }

    /**
     * Pure preview formatter. Legacy purchase placeholders become the canonical
     * purchase footer, even if repeated or omitted. No executable template code.
     */
    public static function render(string $template, object $product, object $vendor, string $base, ?string $time = null): string
    {
        $base = self::origin($base, false);
        $id = (int) ($product->id ?? 0);
        if ($base === '' || $id < 1) {
            throw new \InvalidArgumentException('请配置有效站点根地址和套餐编号');
        }
        $template = trim($template) !== '' ? $template : '您关注的{name}有货啦！';
        $values = [
            'vendor' => $vendor->name ?? '', 'name' => $product->name ?? '', 'pid' => $product->pid ?? '',
            'place' => $product->place ?? '', 'cpu' => $product->cpu ?? '', 'ram' => $product->ram ?? '',
            'disk' => $product->disk ?? '', 'flow' => $product->flow ?? '', 'bandwidth' => $product->bandwidth ?? '',
            'monthly' => $product->monthly ?? '', 'yearly' => $product->yearly ?? '', 'coupon' => $vendor->coupon ?? '',
            'time' => $time ?? date('Y-m-d H:i:s'), 'price' => $product->price ?? '',
            'old_price' => $product->old_price ?? '', 'period' => $product->period ?? '',
            'currency' => $product->currency ?? '',
        ];
        $aliases = [
            'vendor' => '商家名称', 'name' => '套餐名称', 'pid' => '产品编号', 'place' => '机房位置',
            'cpu' => 'CPU', 'ram' => '内存', 'disk' => '硬盘', 'flow' => '流量', 'bandwidth' => '带宽',
            'monthly' => '月付价格', 'yearly' => '年付价格', 'coupon' => '优惠码', 'time' => '检测时间',
            'price' => '当前价格', 'old_price' => '原价格', 'period' => '周期', 'currency' => '币种',
        ];
        $tokens = [];
        foreach ($values as $key => $value) {
            $tokens['{' . $key . '}'] = $tokens['{' . $aliases[$key] . '}'] = self::plain($value);
        }
        $template = (string) preg_replace('~(?:购买地址|测评地址|购买链接|测评链接|推广链接)?[ :：]*\{(?:buy|go|ceping|推广链接|购买链接|测评链接)\}~u', '', $template);
        $lines = explode("\n", mb_substr($template, 0, 5000));
        $text = self::textOnly(strtr(implode("\n", array_map(self::plain(...), $lines)), $tokens));
        $text = trim(mb_strcut($text, 0, 1600, 'UTF-8'));
        return ($text === '' ? '套餐状态更新' : $text) . "\n购买：" . $base . '/go/' . $id;
    }

    private function accepts(object $before, object $vendor, int $priceInterval = 0): bool
    {
        $last = strtotime((string) ($before->last_success_at ?? ''));
        if ($this->initial || $this->closed || !self::enabled() || empty($before->notify)
            || empty($vendor->notify) || $last === false || $last < $this->baseline) {
            return false;
        }
        if (!Monitor::stale($before, (int) $vendor->interval_sec)) {
            return true;
        }
        // A normal in-stock price check may run less often than the vendor
        // interval. Allow only its due round plus two minutes for scheduler lag.
        $age = time() - $last;
        return $priceInterval >= 60 && $priceInterval <= 86400 && empty($before->failures)
            && ($before->checked_at ?? null) === $before->last_success_at
            && $age >= $priceInterval && $age <= $priceInterval + 120;
    }

    public function restocked(int $event, object $before, object $vendor): void
    {
        if ($event > $this->floor && (string) $before->stock === '0' && $this->accepts($before, $vendor)) {
            Delivery::enqueue('restock', $event, (int) $before->id);
        }
    }

    public function priceChanged(object $change, object $before, object $vendor, int $priceInterval = 0): void
    {
        // Monitor records prices only on confirmed stock. A restock sets the
        // new price baseline, but must not also send a price-drop alert.
        if ($change->id > $this->priceFloor && (string) ($before->stock ?? '') === '1'
            && $this->accepts($before, $vendor, $priceInterval)) {
            Delivery::enqueue('price', $change->id, (int) $before->id, $change);
        }
    }
}
