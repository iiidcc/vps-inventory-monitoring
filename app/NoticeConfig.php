<?php

declare(strict_types=1);

namespace App;

use InvalidArgumentException as Bad;

/** Owner-facing metadata. Only non-sensitive site settings may be echoed. */
final class NoticeConfig
{
    public const NAMES = [
        'tg' => 'Telegram 私聊', 'ft' => 'Server 酱', 'email' => '电子邮件', 'bark' => 'Bark',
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
    private const SITE_TARGETS = [
        'tg' => ['全站补货 Chat ID', '填接收公开补货消息的聊天 ID，不是机器人的 Bot Token。'],
        'ft' => ['全站补货 SendKey', '填接收公开补货消息的 Server 酱账号的 SendKey。'],
        'email' => ['全站补货收件邮箱', '填接收公开补货邮件的地址，不是 SMTP 发件设置。'],
        'bark' => ['全站补货设备 Key', '填接收公开补货消息的 Bark 设备密钥，不要填完整网址。'],
        'pushplus' => ['全站补货 Token', '填接收公开补货消息的 PushPlus 账号的 Token。'],
    ];

    private static function schema(string $channel): array
    {
        $fields = match ($channel) {
            'tg', 'tg_channel' => ['telegram_token' => ['机器人令牌（Bot Token）', '用于发送消息，格式为“数字:令牌”。私聊和频道共用，修改会影响两者。', true]],
            'email' => [
                'smtp_host' => ['SMTP 服务器', '填邮件服务商提供的公网域名，如 smtp.example.com。', true, false],
                'smtp_port' => ['发件端口', '仅支持 465 端口，使用 TLS 加密并校验证书。', false, false, ['465' => '465 · SMTPS']],
                'smtp_username' => ['SMTP 用户名', '填登录发件服务的账号。', true],
                'smtp_password' => ['SMTP 密码或授权码', '更换 SMTP 服务器时，请重新填写或清除此项。', true],
                'smtp_from' => ['发件邮箱', '填邮件服务商已验证的发件地址。这里填写的邮箱不会自动收到提醒。', true],
                'smtp_name' => ['发件人名称', '默认：库存提醒', false, false],
            ],
            'ft' => [],
            'bark' => [
                'bark_host' => ['全站补货 Bark 服务器', '可选。默认 api.day.app；自建服务器只用于全站补货提醒，个人订阅提醒仍用官方服务。', false, false],
                'bark_hosts' => ['自建服务器域名白名单', '使用自建服务器时填写完整域名，多个用英文逗号分隔。仅支持 HTTPS 443。', false, false],
            ],
            'pushplus' => ['pushplus_topic' => ['全站补货群组编码', '可选。填写后向指定群组发送全站补货提醒，个人订阅提醒和验证码不会发到群组。', false]],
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
                'webhook' => ['全站补货 Webhook 地址', '填接收公开补货消息的完整 HTTPS 地址，限公网 443 端口。', true],
                'webhook_hosts' => ['域名白名单', '只允许精确域名，多个用英文逗号分隔', true, false],
                'webhook_format' => ['请求格式', '固定 POST', false, false, ['json' => 'JSON', 'form' => '表单']],
                'webhook_params' => ['附加参数', '可选 JSON 对象，如 {"source":"stock"}，不能覆盖 title 或 text', false],
                'webhook_bearer' => ['Bearer 令牌', '可选，仅填令牌本身，更换主机时重填或清除', false],
                'webhook_secret' => ['HMAC 签名密钥', '可选，签名使用时间戳、英文句点及原始请求体', false],
            ],
            default => throw new Bad('请选择有效的通知渠道。'),
        };
        if ($channel === 'tg_channel') {
            $fields['telegram_channel'] = ['频道 ID', '填接收公开补货消息的频道数字 ID 或 @频道名。', true];
        }
        if (isset(Delivery::PERSONAL[$channel])) {
            $fields['site_' . $channel . '_enabled'] = ['全站补货提醒', '默认关闭。开启后，无需订阅，符合条件的公开套餐补货时会额外通知下方指定的收件人，不发送降价提醒。', false, false,
                ['0' => '关闭', '1' => '开启']];
            $fields['site_' . $channel] = [...self::SITE_TARGETS[$channel], false];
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
                throw new Bad('开启全站补货提醒前，请填写「' . self::SITE_TARGETS[$channel][0] . '」。只发个人订阅提醒时，请保持关闭。');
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
        $message = match ($code) {
            'email' => $configured ? 'SMTP 发件设置格式正确' : '请检查 SMTP 发件设置',
            'tg' => $configured ? '机器人令牌格式正确' : '请检查机器人令牌',
            'ft', 'bark', 'pushplus' => '无需单独配置发送服务',
            default => $configured ? '全站补货提醒设置格式正确' : '请检查全站补货提醒设置',
        };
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
