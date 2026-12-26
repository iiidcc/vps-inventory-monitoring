<?php

declare(strict_types=1);

namespace App;

/** Read-only comparison. Neither a quotation nor a missing offer is a stock transition. */
final class CatalogReview
{
    private const FIELDS = [
        'cpu'=>'CPU', 'ram'=>'内存', 'disk'=>'硬盘', 'frame'=>'架构', 'flow'=>'流量',
        'bandwidth'=>'带宽', 'ip4'=>'IPv4', 'ip6'=>'IPv6', 'currency'=>'币种',
        'monthly'=>'月付', 'yearly'=>'年付', 'price_extra'=>'其他周期',
    ];

    /** Always derive deadlines from last attempts and the *current* preferences, never a stale next_at. */
    public static function plan(array $settings, array $state, ?string $checkedAt, int $now): array
    {
        $seconds = static fn(string $key): int => 60 * max(60, min(10080, (int)($settings[$key] ?? 1440)));
        $discovery = max((int)($state['scan'] ?? 0), (int)strtotime($checkedAt ?? ''));
        $review = (int)($state['sync'] ?? 0);
        $discoverAt = $discovery ? $discovery + $seconds('tier_discovery_min') : $now;
        $reviewAt = $review ? $review + $seconds('tier_sync_min') : $now;
        return ['discover'=>$discoverAt <= $now, 'sync'=>$reviewAt <= $now, 'next'=>min($discoverAt, $reviewAt)];
    }

    private static function normalise(string $field, string $text): string
    {
        $s = strtoupper((string)preg_replace('/[\s\p{Z}]+/u', '', strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        if ($field === 'monthly' || $field === 'yearly') {
            $pattern = $field === 'monthly' ? '月|MONTH|MONTHLY' : '年|YEAR|YEARLY|ANNUALLY';
            if (preg_match('~^(?:USD|\$)?(\d+)(?:\.(\d+))?(?:USD)?(?:/(?:'.$pattern.'))?$~D', $s, $parts)) {
                return (int)$parts[1].'.'.rtrim($parts[2] ?? '', '0');
            }
        }
        if ($field === 'ram' && preg_match('/^(\d+)GB$/D', $s, $m)) {
            return ((int)$m[1] * 1024).'MB';
        }
        if ($field === 'flow' && preg_match('/^(\d+(?:\.\d+)?)TB$/D', $s, $m)) {
            return ((float)$m[1] * 1000).'GB';
        }
        if ($field === 'bandwidth' && preg_match('/^(\d+(?:\.\d+)?)GBPS$/D', $s, $m)) {
            return ((float)$m[1] * 1000).'MBPS';
        }
        return $s;
    }

    /** Never compare titles, manually curated labels, AFF parameters, or links. */
    public static function compare(array $items, iterable $products): array
    {
        $offers = array_column($items, 'draft', 'pid');
        $matched = $different = 0;
        $examples = [];
        foreach ($products as $p) {
            $draft = $offers[$p->pid] ?? [];
            if (!$draft) {
                continue;
            }
            $fields = [];
            $seen = false;
            $hasPrice = !empty($draft['monthly']) || !empty($draft['yearly']) || !empty($draft['price_extra']);
            foreach (self::FIELDS as $k=>$label) {
                $value = (string)($draft[$k] ?? '');
                $stored = (string)($p->$k ?? '');
                // A missing vendor field is not a deletion. An omitted billing period
                // on a priced offer is flagged for review, not silently cleared.
                if ($value === '' && !($hasPrice && $stored !== '' && in_array($k, ['monthly','yearly','price_extra'], true))) {
                    continue;
                }
                $seen = true;
                if (self::normalise($k, $stored) !== self::normalise($k, $value)) {
                    $fields[] = $label;
                }
            }
            $matched += (int)$seen;
            if ($fields) {
                $different++;
                $sample = 'PID '.mb_substr((string)$p->pid, 0, 32).'（'.implode('、', $fields).'）';
                if (mb_strlen(implode('；', $examples)) + mb_strlen($sample) < 360) {
                    $examples[] = $sample;
                }
            }
        }
        $msg = "配置与价格核对：匹配 {$matched} 条，{$different} 条差异。";
        if ($examples) {
            $msg .= implode('；', $examples).($different > count($examples) ? ' 等' : '').'。仅供复核，未修改套餐。';
        }
        return ['matched'=>$matched, 'different'=>$different, 'message'=>$msg];
    }
}
