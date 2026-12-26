<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\Mail;
use Throwable;

/** No test send endpoint. inspect() only validates local configuration syntax. */
final class DeliveryTransport
{
    public static function valid(
        string $channel, #[\SensitiveParameter] string $target, #[\SensitiveParameter] array $keys, bool $site = false
    ): bool {
        try {
            return self::build($channel, $target, $keys, '格式检测', '不发送', $site) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    public static function siteEnabled(string $channel, #[\SensitiveParameter] array $keys): bool
    {
        $field = 'site_' . $channel;
        return isset(Delivery::PERSONAL[$channel]) && ($keys[$field . '_enabled'] ?? '') === '1'
            && is_string($keys[$field] ?? null) && self::valid($channel, $keys[$field], $keys, true);
    }

    public static function domain(string $value): bool
    {
        return preg_match('/^[a-z0-9.-]+$/iD', $value)
            && Monitor::target('https://' . $value . '/', [strtolower($value)], 'json', '', true) !== null;
    }

    /** Only bounded scalar metadata. Never override content, headers or the endpoint. */
    public static function parameters(#[\SensitiveParameter] string $value): ?array
    {
        if ($value === '') {
            return [];
        }
        $fields = json_decode($value, false, 3);
        if (!is_object($fields) || count((array) $fields) > 12 || strlen($value) > 2048) {
            return null;
        }
        foreach ($fields as $k => $v) {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/D', $k)
                || in_array(strtolower($k), ['title', 'text', 'body', 'url', 'link', 'content', 'prototype', 'constructor'], true)
                || !is_scalar($v) || (is_float($v) && !is_finite($v)) || strlen((string) $v) > 256
                || preg_match('/[\x00-\x1F\x7F]|:\/\//', (string) $v)) {
                return null;
            }
        }
        return (array) $fields;
    }

    public static function siteSmtp(#[\SensitiveParameter] array $keys): bool
    {
        foreach (['smtp_host', 'smtp_username', 'smtp_password', 'smtp_from', 'smtp_name'] as $field) {
            if (($keys[$field] ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    public static function inspect(#[\SensitiveParameter] array $secrets, #[\SensitiveParameter] array $profile = []): array
    {
        $checks = [];
        foreach ([...array_keys(Delivery::PERSONAL), ...Delivery::PUBLIC_CHANNELS] as $channel) {
            $field = Delivery::PERSONAL[$channel] ?? null;
            $target = $field ? ($profile[$field] ?? '') : '';
            try {
                $configured = is_string($target) && self::build($channel, $target, $secrets, '格式检测', '不发送') !== null;
            } catch (Throwable) {
                $configured = false;
            }
            $checks[$channel] = [
                'configured' => $configured,
                'message' => $configured ? '本地格式通过，未发送' : '缺少接收信息或渠道配置，未发送',
            ];
        }
        return $checks;
    }

    /** Returns request material for in-memory use only. Never log or serialize. */
    private static function build(
        string $channel, #[\SensitiveParameter] string $target, #[\SensitiveParameter] array $keys,
        string $title, string $body, bool $site = false
    ): ?array {
        $target = trim($target);
        $format = 'json';
        switch ($channel) {
            case 'email':
                if (!filter_var($target, FILTER_VALIDATE_EMAIL)) {
                    return null;
                }
                if (self::siteSmtp($keys)) {
                    if (!self::domain($keys['smtp_host'] ?? '') || ($keys['smtp_port'] ?? '465') !== '465'
                        || ($keys['smtp_username'] ?? '') === '' || ($keys['smtp_password'] ?? '') === ''
                        || !filter_var($keys['smtp_from'] ?? '', FILTER_VALIDATE_EMAIL)
                        || preg_match('/[\x00-\x1f\x7f]/', $keys['smtp_username'] . $keys['smtp_password'] . ($keys['smtp_name'] ?? ''))) {
                        return null;
                    }
                    return ['format' => 'site_mail'];
                }
                if (config('mail.mailers.inventory_smtp.transport') !== 'smtp'
                    || config('mail.mailers.inventory_smtp.scheme') !== 'smtps') {
                    return null;
                }
                return ['format' => 'mail'];
            case 'tg':
            case 'tg_channel':
                $token = (string) ($keys['telegram_token'] ?? config('app.telegram_token'));
                if ($channel === 'tg_channel') {
                    $target = (string) ($keys['telegram_channel'] ?? config('app.telegram_channel'));
                }
                if (!preg_match('/^\d{4,20}:[a-zA-Z0-9_-]{20,150}$/D', $token)
                    || !preg_match('/^(?:-?\d{1,20}|@[a-zA-Z0-9_]{5,32})$/D', $target)) {
                    return null;
                }
                $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
                $data = ['chat_id' => $target, 'text' => $body, 'link_preview_options' => ['is_disabled' => true]];
                break;
            case 'ft':
                if (!preg_match('/^SC[UT][a-zA-Z0-9_-]{8,200}$/D', $target)) {
                    return null;
                }
                $turbo = str_starts_with($target, 'SCT');
                $url = ($turbo ? 'https://sctapi.ftqq.com/' : 'https://sc.ftqq.com/') . $target . '.send';
                $data = [($turbo ? 'title' : 'text') => $title, 'desp' => $body];
                $format = 'form';
                break;
            case 'bark':
                $host = $site ? strtolower($keys['bark_host'] ?? 'api.day.app') : 'api.day.app';
                $hosts = array_map('trim', explode(',', strtolower($keys['bark_hosts'] ?? '')));
                if (!self::domain($host) || ($host !== 'api.day.app' && !in_array($host, $hosts, true))
                    || !preg_match('~^(?:https://' . preg_quote($host, '~') . '/)?([a-zA-Z0-9_-]{8,160})/?$~D', $target, $m)) {
                    return null;
                }
                $url = 'https://' . $host . '/push';
                $data = ['device_key' => $m[1], 'title' => $title, 'body' => $body];
                break;
            case 'pushplus':
                if (!preg_match('/^[a-zA-Z0-9_-]{12,128}$/D', $target)) {
                    return null;
                }
                $url = 'https://www.pushplus.plus/send';
                $data = ['token' => $target, 'title' => $title, 'content' => $body, 'template' => 'txt'];
                if ($site && ($keys['pushplus_topic'] ?? '') !== '') {
                    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $keys['pushplus_topic'])) {
                        return null;
                    }
                    $data['topic'] = $keys['pushplus_topic'];
                }
                break;
            case 'wecom':
            case 'dingtalk':
            case 'feishu':
                $root = match ($channel) {
                    'wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=',
                    'dingtalk' => 'https://oapi.dingtalk.com/robot/send?access_token=',
                    'feishu' => 'https://open.feishu.cn/open-apis/bot/v2/hook/',
                };
                $value = trim((string) ($keys[$channel] ?? ''));
                $key = str_starts_with($value, $root) ? substr($value, strlen($root)) : $value;
                if (!preg_match('/^[A-Za-z0-9_-]{12,200}$/D', $key)) {
                    return null;
                }
                $url = $root . $key;
                $data = ['msgtype' => 'text', 'text' => ['content' => $body]];
                $secret = (string) ($keys[$channel . '_secret'] ?? '');
                if ($channel === 'dingtalk' && $secret !== '') {
                    $stamp = (string) (int) (microtime(true) * 1000);
                    $signature = base64_encode(hash_hmac('sha256', $stamp . "\n" . $secret, $secret, true));
                    $url .= '&timestamp=' . $stamp . '&sign=' . rawurlencode($signature);
                }
                if ($channel === 'feishu') {
                    $data = ['msg_type' => 'text', 'content' => ['text' => $body]];
                    if ($secret !== '') {
                        $stamp = (string) time();
                        $data['timestamp'] = $stamp;
                        $data['sign'] = base64_encode(hash_hmac('sha256', '', $stamp . "\n" . $secret, true));
                    }
                }
                break;
            case 'webhook':
                $url = trim((string) ($keys['webhook'] ?? ''));
                $hosts = array_map('trim', explode(',', strtolower((string) ($keys['webhook_hosts'] ?? ''))));
                if (!Monitor::target($url, $hosts, 'json', '', true)) {
                    return null;
                }
                $extra = self::parameters($keys['webhook_params'] ?? '');
                $format = $keys['webhook_format'] ?? 'json';
                if ($extra === null || !in_array($format, ['json', 'form'], true)
                    || !preg_match('~^[a-zA-Z0-9._+/=-]{0,512}$~D', $keys['webhook_bearer'] ?? '')) {
                    return null;
                }
                $data = ['title' => $title, 'text' => $body] + $extra;
                return compact('url', 'data', 'format') + ['bearer' => $keys['webhook_bearer'] ?? '',
                    'secret' => $keys['webhook_secret'] ?? ''];
                break;
            default:
                return null;
        }
        return compact('url', 'data', 'format');
    }

    /** Ambiguous network state is not a safe signal to send again. */
    public static function receipt(string $channel, int $http, string $body, int $errno = 0): array
    {
        if (in_array($errno, [5, 6, 7], true) || ($errno === 0 && $http === 429)) {
            return ['retry', '连接未建立或渠道限流'];
        }
        if ($errno || $http < 100 || $http >= 500) {
            return ['uncertain', '回执不明确，不自动重发'];
        }
        if ($http < 200 || $http >= 300) {
            return ['failed', '渠道拒绝：HTTP ' . $http];
        }
        if ($channel === 'webhook') {
            return ['sent', 'Webhook 已接受'];
        }
        $r = json_decode($body, true);
        if (!is_array($r)) {
            return ['uncertain', '未收到结构化回执，不自动重发'];
        }
        $code = match ($channel) {
            'tg', 'tg_channel' => ($r['ok'] ?? null) === true ? 0 : ($r['error_code'] ?? null),
            'ft' => $r['code'] ?? $r['errno'] ?? $r['errNo'] ?? null,
            'wecom', 'dingtalk' => $r['errcode'] ?? null,
            'feishu' => $r['code'] ?? $r['StatusCode'] ?? null,
            'bark', 'pushplus' => $r['code'] ?? null,
            default => null,
        };
        if ($code === null || !is_numeric($code)) {
            return ['uncertain', '渠道回执缺少结果码'];
        }
        if (in_array($channel, ['tg', 'tg_channel'], true)) {
            if ((string) $code === '429') {
                return ['retry', 'Telegram 限流'];
            }
            $ok = ($r['ok'] ?? false) === true;
        } else {
            $expected = in_array($channel, ['bark', 'pushplus'], true) ? '200' : '0';
            $ok = (string) $code === $expected;
        }
        if ($channel === 'ft' && (string) ($r['data']['errno'] ?? 0) !== '0') {
            $ok = false;
        }
        return $ok ? ['sent', '渠道已接受'] : ['failed', '渠道明确返回失败'];
    }

    private static function https(#[\SensitiveParameter] array $request, string $channel, int $jobId): array
    {
        $url = $request['url'];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ips = @gethostbynamel($host . '.');
        if (!$ips) {
            return ['retry', '无法解析通知服务地址'];
        }
        foreach ($ips as $ip) {
            if (!Monitor::publicIp($ip)) {
                return ['failed', '不允许向非公网地址发送'];
            }
        }
        $json = $request['format'] === 'json';
        $data = $json ? json_encode($request['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : http_build_query($request['data'], '', '&', PHP_QUERY_RFC3986);
        $headers = ['Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded')];
        if ($channel === 'webhook') {
            $headers[] = 'Idempotency-Key: inventory-' . $jobId;
            if ($request['bearer'] !== '') {
                $headers[] = 'Authorization: Bearer ' . $request['bearer'];
            }
            if ($request['secret'] !== '') {
                $stamp = (string) time();
                $headers[] = 'X-Inventory-Timestamp: ' . $stamp;
                $headers[] = 'X-Inventory-Signature: sha256=' . hash_hmac('sha256', $stamp . '.' . $data, $request['secret']);
            }
        }
        $reply = '';
        $ch = curl_init($url);
        if (!$ch || !curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]], CURLOPT_FRESH_CONNECT => true,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FORBID_REUSE => true,
            CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$reply): int {
                if (strlen($reply) + strlen($chunk) > 131072) {
                    return 0;
                }
                $reply .= $chunk;
                return strlen($chunk);
            },
        ])) {
            return ['failed', '通知组件不可用'];
        }
        $result = curl_exec($ch);
        $errno = curl_errno($ch);
        return self::receipt($channel, (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $reply,
            $result === false && !$errno ? -1 : $errno);
    }

    /** A code has a fixed, link-free template, distinct from all event messages. */
    public static function verification(
        int $id, string $channel, #[\SensitiveParameter] string $target, #[\SensitiveParameter] array $keys,
        #[\SensitiveParameter] string $code
    ): array {
        if (!Alerts::readySince() || $id <= 0 || !isset(Delivery::PERSONAL[$channel])
            || !preg_match('/^[0-9]{6}$/D', $code)) {
            return ['cancelled', '当前不可发送验证码'];
        }
        return self::dispatch($id, $channel, $target, $keys, '库存订阅验证码',
            '您的免注册订阅验证码为 ' . $code . '，仅用于本次确认。请勿转发；非本人操作请忽略。');
    }

    /** Called only after a successful single-use claim by the worker. */
    public static function send(
        object $job, #[\SensitiveParameter] string $target, #[\SensitiveParameter] array $keys, string $body,
        #[\SensitiveParameter] ?string $unsubscribe = null
    ): array {
        if (!Alerts::readySince()) {
            return ['cancelled', '禁止通知投递'];
        }
        $footer = "\n购买：" . rtrim((string) config('app.url'), '/') . '/go/' . (int) $job->product_id;
        if (!str_ends_with($body, $footer)
            || preg_match('/[\/\\\\@=]|(?<![0-9])[.:]|[.:](?![0-9])/u', substr($body, 0, -strlen($footer)))) {
            return ['failed', '购买链接格式不符合规则'];
        }
        if (isset($job->subscription_id) || $unsubscribe !== null) {
            if (empty($job->subscription_id) || !isset(Delivery::PERSONAL[$job->channel])
                || !preg_match('~^/guest/unsubscribe#[a-f0-9]{64}$~D', $unsubscribe ?? '')) {
                return ['failed', '退订链接格式不符合规则'];
            }
            $body .= "\n取消订阅：" . rtrim((string) config('app.url'), '/') . $unsubscribe;
        }
        $title = $job->kind === 'price' ? '套餐降价提醒' : '套餐补货提醒';
        $site = isset($job->user_id) && (int) $job->user_id === 0 && !isset($job->subscription_id);
        if ($site && ($job->kind !== 'restock' || (isset(Delivery::PERSONAL[$job->channel])
            && (!self::siteEnabled($job->channel, $keys) || $target !== $keys['site_' . $job->channel])))) {
            return ['cancelled', '全站补货提醒的设置或发送条件已变化'];
        }
        return self::dispatch((int) $job->id, $job->channel, $target, $keys, $title, $body, $site);
    }

    private static function dispatch(
        int $id, string $channel, #[\SensitiveParameter] string $target,
        #[\SensitiveParameter] array $keys, string $title, #[\SensitiveParameter] string $body, bool $site = false
    ): array {
        if (!Alerts::readySince()) {
            return ['cancelled', '禁止通知投递'];
        }
        $request = self::build($channel, $target, $keys, $title, $body, $site);
        if (!$request) {
            return ['failed', '渠道配置或接收信息不完整'];
        }
        try {
            if ($request['format'] === 'site_mail') {
                return DeliverySmtp::send($keys, $target, $title, $body);
            }
            if ($request['format'] === 'mail') {
                $sent = Mail::mailer('inventory_smtp')->raw($body,
                    static fn ($message) => $message->to(trim($target))->subject($title));
                return $sent ? ['sent', 'SMTP 已接受'] : ['uncertain', 'SMTP 未返回送达结果'];
            }
            return self::https($request, $channel, $id);
        } catch (Throwable) {
            return ['uncertain', '发送异常，禁止自动重发'];
        }
    }
}
