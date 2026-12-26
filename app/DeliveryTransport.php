<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\Mail;
use Throwable;

/** No test send endpoint. inspect() only validates local configuration syntax. */
final class DeliveryTransport
{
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
        string $channel, #[\SensitiveParameter] string $target, #[\SensitiveParameter] array $keys, string $title, string $body
    ): ?array {
        $target = trim($target);
        $format = 'json';
        switch ($channel) {
            case 'email':
                if (!filter_var($target, FILTER_VALIDATE_EMAIL)
                    || config('mail.mailers.inventory_smtp.transport') !== 'smtp'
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
                if (!preg_match('~^(?:https://api\.day\.app/)?([a-zA-Z0-9_-]{8,160})/?$~D', $target, $m)) {
                    return null;
                }
                $url = 'https://api.day.app/push';
                $data = ['device_key' => $m[1], 'title' => $title, 'body' => $body];
                break;
            case 'pushplus':
                if (!preg_match('/^[a-zA-Z0-9_-]{12,128}$/D', $target)) {
                    return null;
                }
                $url = 'https://www.pushplus.plus/send';
                $data = ['token' => $target, 'title' => $title, 'content' => $body, 'template' => 'txt'];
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
                $data = ['title' => $title, 'text' => $body];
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
        if (!Alerts::enabled()) {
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
        return self::dispatch((int) $job->id, $job->channel, $target, $keys, $title, $body);
    }

    private static function dispatch(
        int $id, string $channel, #[\SensitiveParameter] string $target,
        #[\SensitiveParameter] array $keys, string $title, #[\SensitiveParameter] string $body
    ): array {
        if (!Alerts::enabled()) {
            return ['cancelled', '禁止通知投递'];
        }
        $request = self::build($channel, $target, $keys, $title, $body);
        if (!$request) {
            return ['failed', '渠道配置或接收信息不完整'];
        }
        try {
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
