<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/** Explicit admin preview only. No follow-up requests based on returned data. */
final class Discovery
{
    private const LIMIT = 500;

    /** Checked on every hop, in addition to Monitor's host and public IP checks. */
    public static function cataloguePath(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (!preg_match('~^/(?:[a-z0-9_-]+/)*[a-z0-9_-]+(?:\.[a-z0-9_-]+)*/?$~iD', $path)) {
            return false;
        }
        $path = strtolower(rtrim($path, '/'));
        // The BandwagonHost data feed is /order/catalog.json, not /cart.php.
        if ($path !== '/order/catalog.json' && preg_match(
            '~(?:^|[/_-])(?:cart|basket|add|addtocart|buy|order|orders|checkout|purchase|pay|payment|subscribe|create|update|cancel|delete|remove|login|logout)(?=[/_.-]|$)~',
            $path
        )) {
            return false;
        }
        if (!str_ends_with($path, '.json')
            && !preg_match('~/(?:products?|catalog(?:ue)?|plans?|packages?|offers?|inventory|list|items|services|servers|stock|pricing)$~D', $path)) {
            return false;
        }
        $query = (string) parse_url($url, PHP_URL_QUERY);
        if ($query !== '') {
            foreach (explode('&', $query) as $part) {
                if (!preg_match('/^(?:page|per_page|limit|offset|lang|locale|region|category|currency|group|format)=[a-zA-Z0-9_-]{1,48}$/D', $part)) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function message(string $text): array
    {
        return ['items' => [], 'message' => $text];
    }

    private static function valid(string $path): bool
    {
        return strlen($path) <= 240 && (bool) preg_match('/^[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+){0,15}$/uD', $path);
    }

    private static function field(mixed $item, string $path): mixed
    {
        if ($path === '') {
            return $item;
        }
        foreach (explode('.', $path) as $key) {
            $item = is_array($item) ? ($item[$key] ?? null) : (is_object($item) ? ($item->{$key} ?? null) : null);
            if ($item === null) {
                break;
            }
        }
        return $item;
    }

    public static function scan(
        object $vendor, string $url, string $path = '', string $idField = 'id', string $nameField = 'name'
    ): array {
        $path = trim($path);
        $path = $path === '$' ? '' : (str_starts_with($path, '$.') ? substr($path, 2) : $path);
        $idField = trim($idField);
        $nameField = trim($nameField);
        if ((int) ($vendor->id ?? 0) < 1 || empty($vendor->domains)) {
            return self::message('请先配置商家和允许的检测域名');
        }
        if (($path !== '' && !self::valid($path)) || !self::valid($idField) || ($nameField !== '' && !self::valid($nameField))) {
            return self::message('请填写产品编号字段；目录与字段路径使用点号分隔，如 data.products');
        }
        try {
            $response = Monitor::catalogue($vendor, trim($url));
        } catch (Throwable) {
            return self::message('目录请求未完成，请检查网络和商家配置');
        }
        if (!isset($response['body'])) {
            return self::message($response['reason'] ?? '无法读取商家目录');
        }
        try {
            $root = json_decode($response['body'], false, 48, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return self::message('商家未返回有效 JSON 目录');
        }
        $rows = self::field($root, $path);
        if (!is_array($rows)) {
            return self::message('指定位置不是 JSON 数组；根节点为数组时请留空目录路径');
        }
        $items = [];
        $groups = [];
        $ignored = 0;
        $limited = false;
        foreach ($rows as $row) {
            $value = self::field($row, $idField);
            $pid = is_string($value) || is_int($value) ? trim((string) $value) : '';
            if (!preg_match('~^[\p{L}\p{N}_][\p{L}\p{N}_./:-]{0,189}$~uD', $pid)) {
                $ignored++;
                continue;
            }
            if (isset($items[$pid])) {
                $groups[$pid][]=$row;
                continue;
            }
            if (count($items) >= self::LIMIT) {
                $limited = true;
                continue;
            }
            $groups[$pid]=[$row];
            $value = $nameField !== '' ? self::field($row, $nameField) : null;
            $name = is_string($value) ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($name)));
            $items[$pid] = [
                'pid' => $pid, 'name' => $name === '' ? 'PID ' . $pid : mb_substr($name, 0, 240), 'known' => false,
            ];
        }
        if (!$items) {
            return self::message($rows ? '没有有效的产品编号，请核对编号字段' : '该商家目录当前为空');
        }
        foreach ($items as $key=>$item) {
            $pid=$item['pid'];
            $fields=CatalogFields::extract($groups[$key],$vendor,$pid,$item['name']);
            $items[$key]['draft']=$fields + CatalogImport::sourceLinks($vendor,$groups[$key][0],$pid);
        }
        $items=array_column(CatalogImport::present($vendor,array_values($items)),null,'pid');
        $known=count(array_filter($items,fn($item)=>$item['known']));
        $total = count($items);
        $new = $total - $known;
        $message = "预览 {$total} 个套餐，已收录（含归档）{$known} 个，新发现 {$new} 个，未写入或发布。";
        if ($ignored) {
            $message .= "已跳过 {$ignored} 条无效编号。";
        }
        if ($limited) {
            $message .= '仅显示前 500 个有效套餐。';
        }
        return ['items' => array_values($items), 'message' => $message];
    }
}
