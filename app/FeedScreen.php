<?php

declare(strict_types=1);

namespace App;

/**
 * BandwagonHost v1 catalogue hints, not authoritative stock transitions.
 * Only a present, unambiguous PID can corroborate an existing cart result.
 * Never request a URL supplied by an offer.
 */
final class FeedScreen
{
    private const HOSTS = ['bandwagonhost.com', 'www.bandwagonhost.com', 'bwh81.net', 'bwh88.net'];
    private const PERIODS = ['monthly', 'quarterly', 'semiannually', 'annually'];
    private const SPECS = ['vcpu_count', 'ram_mb', 'storage_gb', 'transfer_gb_per_month', 'port_speed_mbps'];

    /** Only the standard, unconstrained cart query is equivalent to a whole-PID hint. */
    public static function eligible(object $p, object $v): bool
    {
        if (($v->adapter ?? null) !== 'bwh' || !is_string($v->domains ?? null)
            || !is_string($p->vurl ?? null) || !(is_string($p->pid ?? null) || is_int($p->pid ?? null))
            || (isset($p->vendor_id, $v->id) && (string) $p->vendor_id !== (string) $v->id)) {
            return false;
        }
        foreach ([$p->rule_json ?? '', $v->rule_json ?? ''] as $raw) {
            if (!is_string($raw) || !preg_match('/^\s*(?:\{\s*\})?\s*$/D', $raw)) {
                return false;
            }
        }
        $pid = (string) $p->pid;
        if (!preg_match('/^[1-9][0-9]{0,17}$/D', $pid)
            || !preg_match('~^https://([a-z0-9.-]+)/cart\.php\?a=add&pid=([1-9][0-9]*)$~D', $p->vurl, $url)
            || $url[2] !== $pid || !in_array($url[1], self::HOSTS, true)
            || !in_array($url[1], array_map('trim', explode(',', strtolower($v->domains))), true)) {
            return false;
        }
        // Never bypass the buy/monitor PID consistency check in Monitor::probe.
        if (isset($p->buy)) {
            if (!is_string($p->buy)) {
                return false;
            }
            $query = parse_url($p->buy, PHP_URL_QUERY);
            if ($query === false) {
                return false;
            }
            parse_str($query ?? '', $args);
            if (isset($args['pid']) && $args['pid'] !== $pid) {
                return false;
            }
        }
        return true;
    }

    /** @return array<int, int> product ID => 1/0. Missing is unknown, never "sold". */
    public static function parse(string $body): array
    {
        if ($body === '' || strlen($body) > 2_097_152) {
            return [];
        }
        // Decode objects as such: {"0": ...} is not a JSON array of offers.
        $root = json_decode($body, false, 32, JSON_BIGINT_AS_STRING);
        if (!is_object($root) || ($root->schema_version ?? null) !== 1
            || !is_array($root->offers ?? null) || !$root->offers || count($root->offers) > 5000) {
            return [];
        }
        $groups = [];
        foreach ($root->offers as $offer) {
            $id = $offer->product_id ?? null;
            if (!is_int($id) || $id < 1) {
                // No reliable way to attribute this invalid variant to a specific group.
                return [];
            }
            $groups[$id][] = $offer;
        }
        $out = [];
        foreach ($groups as $id => $variants) {
            $value = self::consensus($id, $variants);
            if ($value !== null) {
                $out[$id] = $value;
            }
        }
        return $out;
    }

    private static function consensus(int $pid, array $variants): ?int
    {
        $first = $variants[0];
        if (!is_bool($first->available ?? null) || !is_string($first->name ?? null)
            || trim($first->name) === '' || !is_object($first->specifications ?? null)) {
            return null;
        }
        $locations = $options = $cycles = $pairs = [];
        foreach ($variants as $offer) {
            if (($offer->available ?? null) !== $first->available || ($offer->name ?? null) !== $first->name) {
                return null;
            }
            foreach (self::SPECS as $field) {
                $n = $offer->specifications->$field ?? null;
                if (!is_int($n) || $n < 1 || $n !== ($first->specifications->$field ?? null)) {
                    return null;
                }
            }
            $dc = $offer->location->datacenter_id ?? null;
            $period = $offer->price->billing_period ?? null;
            $cents = $offer->price->amount_cents ?? null;
            $cart = $offer->cart_url ?? null;
            if (!is_string($dc) || !preg_match('/^[A-Z0-9_]{1,64}$/D', $dc)
                || !in_array($period, self::PERIODS, true) || !is_int($cents) || $cents < 1
                || ($offer->price->currency ?? null) !== 'USD' || !is_string($cart)
                || !preg_match('~^https://bandwagonhost\.com/cart\.php\?a=add&pid=([1-9][0-9]*)&billingcycle=([a-z]+)&(configoption%5B[1-9][0-9]*%5D=[1-9][0-9]*)$~D', $cart, $m)
                || $m[1] !== (string) $pid || $m[2] !== $period) {
                return null;
            }
            $option = $m[3];
            if (isset($pairs[$dc][$period]) || ($locations[$dc] ?? $option) !== $option
                || ($options[$option] ?? $dc) !== $dc || ($cycles[$period] ?? $cents) !== $cents) {
                return null;
            }
            $pairs[$dc][$period] = true;
            $locations[$dc] = $option;
            $options[$option] = $dc;
            $cycles[$period] = $cents;
        }
        // Do not extrapolate if only some datacenters contain a given billing cycle.
        return count($variants) === count($locations) * count($cycles) ? (int) $first->available : null;
    }
}
