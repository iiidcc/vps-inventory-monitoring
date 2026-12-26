<?php

declare(strict_types=1);

namespace App;

use InvalidArgumentException as Bad;

/** Owner-facing metadata. Only non-sensitive site settings may be echoed. */
final class NoticeConfig
{
    public const NAMES = [
        'tg' => 'Telegram 私聊', 'ft' => 'Server 酱', 'email' => '邮件 SMTP', 'bark' => 'Bark',
        'pushplus' => 'PushPlus', 'tg_channel' => 'Telegram 频道', 'wecom' => '企业微信',
        'dingtalk' => '钉钉', 'feishu' => '飞书', 'webhook' => '自定义 Webhook',
    ];
    public const SAMPLE = [
        'tg' => '123456', 'ft' => 'SCTsampleonly1234', 'email' => 'sample@example.invalid',
        'bark' => 'sampleonly1234', 'pushplus' => 'example0000000000000000000000000',
    ];
    public const TEMPLATES = [
        'restock' => "{商家名称} · {套餐名称} 有货啦！\n购买地址：{go}",
        'price' => Delivery::PRICE_TEMPLATE,
    ];
    private const SITE_LABELS = [
        'tg' => 'Telegram Chat ID', 'ft' => 'Server 酱 SendKey', 'email' => '接收邮箱',
        'bark' => '设备 Key', 'pushplus' => 'PushPlus Token',
    ];

    private static function schema(string $channel): array
    {
        $fields = match ($channel) {
            'tg', 'tg_channel' => ['telegram_token' => ['Bot Token', '私聊与频道共用，格式为数字:令牌', true]],
            'email' => [
                'smtp_host' => ['SMTP 主机', '公网域名，如 smtp.example.com；站点与环境参数不混用', true, false],
                'smtp_port' => ['加密端口', '仅支持证书校验的隐式 TLS', false, false, ['465' => '465 · SMTPS']],
                'smtp_username' => ['SMTP 用户名', '发件服务的登录账号', true],
                'smtp_password' => ['SMTP 密码或授权码', '更换 SMTP 主机时必须重填或清除', true],
                'smtp_from' => ['发件邮箱', '邮件服务已验证的发件地址', true],
                'smtp_name' => ['发件人名称', '默认：库存提醒', false, false],
            ],
            'ft' => [],
            'bark' => [
                'bark_host' => ['站点 Bark 主机', '默认 api.day.app；自建域名仅用于站点接收', false, false],
                'bark_hosts' => ['自建主机白名单', '精确域名，多个用英文逗号分隔。仅 HTTPS 443', false, false],
            ],
            'pushplus' => ['pushplus_topic' => ['站点群组编码', '可选；仅站点补货，个人提醒和验证码从不发群', false]],
            'wecom' => ['wecom' => ['群机器人地址', '企业微信官方 HTTPS Webhook 或 Key', true]],
            'dingtalk' => [
                'dingtalk' => ['群机器人地址', '钉钉官方 HTTPS Webhook 或 access_token', true],
                'dingtalk_secret' => ['加签密钥', '启用加签的机器人需要填写', false],
            ],
            'feishu' => [
                'feishu' => ['群机器人地址', '飞书官方 HTTPS Webhook 或机器人标识', true],
                'feishu_secret' => ['签名密钥', '开启签名校验时填写', false],
            ],
            'webhook' => [
                'webhook' => ['接收地址', '完整 HTTPS 地址，限公网 443 端口', true],
                'webhook_hosts' => ['域名白名单', '只允许精确域名，多个用英文逗号分隔', true, false],
                'webhook_format' => ['请求格式', '固定 POST', false, false, ['json' => 'JSON', 'form' => '表单']],
                'webhook_params' => ['附加参数', '可选 JSON 对象，如 {"source":"stock"}，不能覆盖 title 或 text', false],
                'webhook_bearer' => ['Bearer 令牌', '可选，仅填令牌本身，更换主机时重填或清除', false],
                'webhook_secret' => ['HMAC 签名密钥', '可选，签名使用时间戳、英文句点及原始请求体', false],
            ],
            default => throw new Bad('请选择有效的通知渠道。'),
        };
        if ($channel === 'tg_channel') {
            $fields['telegram_channel'] = ['频道 ID', '数字 ID 或 @频道名', true];
        }
        if (isset(Delivery::PERSONAL[$channel])) {
            $fields['site_' . $channel . '_enabled'] = ['站点接收', '独立于个人订阅，仅接收公开补货', false, false,
                ['0' => '关闭', '1' => '开启']];
            $fields['site_' . $channel] = ['站点' . self::SITE_LABELS[$channel], '可选，需开启站点接收才生效；不覆盖用户偏好', false];
        }
        return $fields;
    }

    private static function hosts(string $value): string
    {
        $hosts = array_unique(array_map('trim', explode(',', strtolower($value))));
        if (count($hosts) > 16 || array_filter($hosts, static fn ($h) => !DeliveryTransport::domain($h))) {
            throw new Bad('请填写精确的公网域名；不含协议、路径、通配符或端口。');
        }
        return implode(',', $hosts);
    }

    private static function validate(string $key, string $value, array $field): string
    {
        $label = $field[0];
        if (isset($field[4]) && !isset($field[4][$value])) {
            throw new Bad($label . '选项无效。');
        }
        if (strlen($value) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new Bad($label . '过长或含控制字符。');
        }
        if (in_array($key, ['webhook_hosts', 'bark_hosts'], true)) {
            return self::hosts($value);
        }
        if (in_array($key, ['smtp_host', 'bark_host'], true)) {
            $value = strtolower($value);
        }
        $ok = match ($key) {
            'smtp_host', 'bark_host' => DeliveryTransport::domain($value),
            'smtp_from', 'site_email' => (bool) filter_var($value, FILTER_VALIDATE_EMAIL),
            'smtp_name' => mb_strlen($value) <= 80 && !preg_match('/[<>]/', $value),
            'smtp_username' => strlen($value) <= 254,
            'telegram_token' => preg_match('/^\d{4,20}:[a-zA-Z0-9_-]{20,150}$/D', $value),
            'telegram_channel', 'site_tg' => preg_match('/^(?:-?\d{1,20}|@[a-zA-Z0-9_]{5,32})$/D', $value),
            'site_ft', 'site_pushplus' => DeliveryTransport::valid(substr($key, 5), $value, []),
            'site_bark' => preg_match('/^[a-zA-Z0-9_-]{8,160}$/D', $value),
            'pushplus_topic' => preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $value),
            'wecom', 'dingtalk', 'feishu' => DeliveryTransport::valid($key, '', [$key => $value]),
            'webhook' => Monitor::target($value, [strtolower((string) parse_url($value, PHP_URL_HOST))], 'json', '', true),
            'webhook_params' => DeliveryTransport::parameters($value) !== null,
            'webhook_bearer' => preg_match('~^[a-zA-Z0-9._+/=-]{1,512}$~D', $value),
            default => strlen($value) <= 512,
        };
        if (!$ok) {
            throw new Bad($label . '格式不正确。');
        }
        return $value;
    }

    /** Empty inputs retain stored values. Only explicit, channel-bound clears remove them. */
    public static function merge(
        string $channel, #[\SensitiveParameter] array $stored, #[\SensitiveParameter] mixed $values, mixed $clear
    ): array {
        $schema = self::schema($channel);
        if (!is_array($values) || array_diff_key($values, $schema) || !is_array($clear)
            || !array_is_list($clear) || count($clear) > count($schema)) {
            throw new Bad('配置字段与渠道不匹配。');
        }
        $out = $stored;
        foreach ($clear as $key) {
            if (!is_string($key) || !isset($schema[$key])) {
                throw new Bad('清除字段与渠道不匹配。');
            }
            unset($out[$key]);
        }
        foreach ($values as $key => $value) {
            if (in_array($key, $clear, true) || $value === null || $value === '') {
                continue;
            }
            if (!is_string($value)) {
                throw new Bad('请按文本填写渠道字段。');
            }
            $value = $key === 'smtp_password' ? $value : trim($value);
            if ($value !== '') {
                $out[$key] = self::validate($key, $value, $schema[$key]);
            }
        }
        foreach (['smtp_host' => 'smtp_password', 'webhook' => 'webhook_bearer', 'bark_host' => 'site_bark'] as $host => $secret) {
            if (($stored[$host] ?? '') !== ($out[$host] ?? '') && isset($out[$secret]) && trim($values[$secret] ?? '') === '') {
                throw new Bad('更换服务地址时，请重填或清除关联的密码、令牌或设备密钥。');
            }
        }
        if ($channel === 'bark' && isset($out['bark_host'])
            && !DeliveryTransport::valid('bark', self::SAMPLE['bark'], $out, true)) {
            throw new Bad('自建 Bark 主机必须在精确白名单内。');
        }
        if ($channel === 'webhook' && isset($out['webhook']) && !DeliveryTransport::valid('webhook', '', Delivery::effective($out))) {
            throw new Bad('请核对 Webhook 地址和精确域名白名单。');
        }
        if (isset(Delivery::PERSONAL[$channel]) && !isset($out['site_' . $channel])) {
            if (($values['site_' . $channel . '_enabled'] ?? '') === '1' && !in_array('site_' . $channel, $clear, true)) {
                throw new Bad('开启站点接收前，请填写独立的站点接收地址。');
            }
            unset($out['site_' . $channel . '_enabled']);
        }
        return $out;
    }

    public static function describe(
        string $code, #[\SensitiveParameter] array $stored, #[\SensitiveParameter] array $profile, bool $enabled
    ): array {
        $keys = Delivery::effective($stored);
        $personal = isset(Delivery::PERSONAL[$code]);
        $configured = DeliveryTransport::valid($code, self::SAMPLE[$code] ?? '', $keys);
        $destination = $personal ? ($profile[Delivery::PERSONAL[$code]] ?? '') : '';
        $personalReady = $personal && is_string($destination) && DeliveryTransport::valid($code, $destination, $keys);
        $siteEnabled = !$personal || ($keys['site_' . $code . '_enabled'] ?? '') === '1';
        $siteReady = !$personal ? $configured : DeliveryTransport::valid($code, $keys['site_' . $code] ?? '', $keys, true);
        $fields = [];
        foreach (self::schema($code) as $key => $schema) {
            [$label, $hint, $required] = $schema;
            $secret = $schema[3] ?? true;
            $options = [];
            foreach ($schema[4] ?? [] as $value => $text) {
                $options[] = ['value' => (string) $value, 'label' => $text];
            }
            $env = str_starts_with($key, 'smtp_')
                ? (!DeliveryTransport::siteSmtp($stored) && config('mail.mailers.inventory_smtp.scheme') === 'smtps')
                : (($keys[$key] ?? '') !== '');
            $source = ($stored[$key] ?? '') !== '' ? 'site' : ($env ? 'env' : '');
            $value = $secret ? '' : (string) ($stored[$key] ?? $options[0]['value'] ?? '');
            $type = $options ? 'select' : ($secret ? 'password' : 'text');
            $fields[] = compact('key', 'label', 'hint', 'required', 'secret', 'type', 'value', 'options', 'source')
                + ['set' => $source !== ''];
        }
        $message = !$configured ? '站点配置不完整或格式有误' : ($personal
            ? ($personalReady ? '当前账户接收信息格式通过' : '个人接收信息由订阅者自行填写') : '站点接收配置格式通过');
        return compact('code', 'enabled', 'configured', 'fields', 'message') + [
            'name' => self::NAMES[$code], 'scope' => $personal ? 'personal' : 'public',
            'personal_ready' => $personalReady, 'site_enabled' => $siteEnabled, 'site_ready' => $siteReady,
        ];
    }

    public static function templates(mixed $input, array $current): array
    {
        if (!is_array($input) || array_diff_key($input, self::TEMPLATES)) {
            throw new Bad('请核对模板类型。');
        }
        foreach ($input as $key => $text) {
            if (!is_string($text) || mb_strlen($text) > 5000 || preg_match(
                '~https?://|www\.|\{(?:ceping|测评链接|推广链接)\}|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]~iu', $text)) {
                throw new Bad('模板限 5000 字，购买链接请使用 {go}。');
            }
            $current[$key] = trim($text) === '' ? self::TEMPLATES[$key] : trim($text);
        }
        return $current;
    }
}
