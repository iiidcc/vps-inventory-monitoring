<?php

declare(strict_types=1);

namespace App;

// Standalone CLI. No autoload/bootstrap. Fake DB, SMTP, HTTP, clock marker and DNS only.
ob_start();
require __DIR__ . '/alerts-offline.php';
ob_end_clean();
$firstCheck = Fixture::$n;
foreach (['NoticeConfig', 'NoticeCenter', 'NoticeQueue', 'DeliverySmtp'] as $file) {
    require dirname(__DIR__) . '/app/' . $file . '.php';
}

final class Portal
{
    public static function settings(): array
    {
        return ['monitor_enabled' => 1, 'notification_template' => NoticeConfig::TEMPLATES['restock']];
    }
}

final class SimulatedMail
{
    public static array $ssl = [];
    public function __construct(...$args)
    {
        if (count($args) === 3) {
            Fixture::check($args === ['8.8.8.8', 465, true], 'site SMTP IP pinning and port');
        }
    }
    public function getStream(): self { return $this; }
    public function setStreamOptions(array $options): void { self::$ssl = $options['ssl']; }
    public function setTimeout(int $s): void { Fixture::check($s === 10, 'bounded timeout'); }
    public function setUsername(string $v): void { Fixture::check($v === 'demo', 'isolated login'); }
    public function setPassword(string $v): void { Fixture::check($v === 'fakepass', 'isolated password'); }
    public function from(self $v): self { return $this; }
    public function to(string $to): self { return $this; }
    public function subject(string $title): self { return $this; }
    public function text(string $text): self { return $this; }
    public function send(self $mail): bool { return true; }
}
class_alias(SimulatedMail::class, 'Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport');
class_alias(SimulatedMail::class, 'Symfony\Component\Mime\Address');
class_alias(SimulatedMail::class, 'Symfony\Component\Mime\Email');

$bad = static function (callable $call) use ($check): void {
    try {
        $call();
    } catch (\InvalidArgumentException) {
        $check(true, 'rejected invalid configuration');
        return;
    }
    $check(false, 'invalid configuration accepted');
};
$before = [Fixture::$dns, Fixture::$attempts, $tables];
$original = Fixture::$keys;
$site = [];
foreach (Delivery::PERSONAL as $code => $name) {
    $site = NoticeConfig::merge($code, $site, [
        'site_' . $code => Fixture::$profile[$name], 'site_' . $code . '_enabled' => '1',
    ], []);
}
$mail = ['smtp_host' => 'smtp.example.com', 'smtp_port' => '465', 'smtp_username' => 'demo',
    'smtp_password' => 'fakepass', 'smtp_from' => 'sender@example.com', 'smtp_name' => '虚拟站点'];
$keys = NoticeConfig::merge('email', $original + $site, $mail, []);
$keys = NoticeConfig::merge('pushplus', $keys, ['pushplus_topic' => 'example-group'], []);
$keys = NoticeConfig::merge('webhook', $keys, ['webhook_format' => 'form',
    'webhook_params' => '{"source":"fixture"}', 'webhook_secret' => 'fake-secret', 'webhook_bearer' => 'fake-bearer'], []);
$keys = NoticeConfig::merge('bark', $keys, ['bark_host' => 'bark.example.com',
    'bark_hosts' => 'bark.example.com', 'site_bark' => 'example-site-key'], []);
$check(count(NoticeConfig::NAMES) === 10, 'ten channels');
foreach (array_keys(NoticeConfig::NAMES) as $code) {
    $item = NoticeConfig::describe($code, $keys, Fixture::$profile, true);
    $check($item['configured'] && $item['site_ready'] && $item['site_enabled'], $code . ' configured');
    $check($item['personal_ready'] === isset(Delivery::PERSONAL[$code]), $code . ' scope');
    $fields = array_column($item['fields'], null, 'key');
    $target = 'site_' . $code;
    $toggle = $target . '_enabled';
    if (isset(Delivery::PERSONAL[$code])) {
        $check($fields[$toggle]['label'] === '全站补货提醒' && str_contains($fields[$toggle]['hint'], '无需订阅')
            && str_contains($fields[$target]['label'], '全站补货'), $code . ' optional public restock labels');
        $withoutSite = NoticeConfig::merge($code, $keys, [], [$target]);
        $subOnly = NoticeConfig::describe($code, $withoutSite, Fixture::$profile, true);
        $check($subOnly['configured'] && $subOnly['personal_ready'] && !$subOnly['site_enabled']
            && !$subOnly['site_ready'], $code . ' subscriptions work without a public destination');
        $bad(fn () => NoticeConfig::merge($code, $withoutSite, [$toggle => '1'], []));
    } else {
        $check(!isset($fields[$toggle]) && str_contains($item['message'], '全站补货提醒'), $code . ' public only');
    }
    if ($code === 'email') {
        $check($fields['smtp_from']['label'] === '发件邮箱' && $fields['site_email']['label'] === '全站补货收件邮箱'
            && str_contains($item['message'], 'SMTP 发件'), 'mail sender and recipient are distinct');
    }
    foreach ($item['fields'] as $field) {
        $check(!$field['secret'] || $field['value'] === '', $code . ' redaction');
    }
    $serialized = json_encode($item);
    foreach (['fakepass', 'sender@example.com', 'example-group', 'fake-bearer', 'fake-secret', 'example-site-key', $key] as $secret) {
        $check(!str_contains($serialized, $secret), $code . ' secret omitted');
    }
}
$check(NoticeConfig::merge('email', $keys, ['smtp_password' => ''], []) === $keys, 'empty retains');
$cleared = NoticeConfig::merge('email', $keys, [], ['smtp_password', 'site_email']);
$check(!DeliveryTransport::siteEnabled('email', $cleared) && !isset($cleared['smtp_password'], $cleared['site_email_enabled']), 'clear');
$check(!DeliveryTransport::valid('email', Fixture::$profile['email'], $cleared), 'never mix partial SMTP with env');
$bad(fn () => NoticeConfig::merge('email', $keys, ['smtp_host' => 'new.example.com'], []));
$bad(fn () => NoticeConfig::merge('email', $keys, ['smtp_port' => '25'], []));
$bad(fn () => NoticeConfig::merge('email', $keys, ['smtp_from' => "x@y.invalid\r\nbad"], []));
$bad(fn () => NoticeConfig::merge('bark', $keys, ['bark_hosts' => '*'], []));
$bad(fn () => NoticeConfig::merge('bark', $keys, [], ['bark_hosts']));
$bad(fn () => NoticeConfig::merge('ft', $keys, [], ['smtp_password']));
$bad(fn () => NoticeConfig::merge('tg', $keys, ['telegram_token' => 'bad'], []));
$bad(fn () => NoticeConfig::merge('pushplus', $keys, ['pushplus_topic' => "hello\n"], ['site_email']));
$bad(fn () => NoticeConfig::merge('webhook', $keys, ['webhook_params' => '{"text":"other"}'], []));
$bad(fn () => NoticeConfig::merge('webhook', $keys, ['webhook_bearer' => "fake\nbad"], []));
$bad(fn () => NoticeConfig::merge('webhook', [], ['webhook' => 'https://api.example.com/', 'webhook_hosts' => 'example.com'], []));
$bad(fn () => NoticeConfig::merge('webhook', [], ['webhook' => 'http://api.example.com/', 'webhook_hosts' => 'api.example.com'], []));
$bad(fn () => NoticeConfig::templates(['price' => 'https://example.com'], NoticeConfig::TEMPLATES));
$build = new \ReflectionMethod(DeliveryTransport::class, 'build');
$request = static fn ($code, $site) => $build->invoke(null, $code,
    $site ? ($keys['site_' . $code] ?? '') : (Fixture::$profile[Delivery::PERSONAL[$code]] ?? ''), $keys, '测试', '预演', $site);
$check($request('bark', true)['url'] === 'https://bark.example.com/push', 'site Bark allowed host');
$check($request('bark', false)['url'] === 'https://api.day.app/push', 'personal never passes device key to site host');
$check(!isset($request('pushplus', false)['data']['topic'])
    && $request('pushplus', true)['data']['topic'] === 'example-group', 'site-only topic');
$check($request('webhook', true)['format'] === 'form'
    && $request('webhook', true)['data']['source'] === 'fixture', 'bounded extra fields');
$check(isset($request('feishu', true)['data']['sign']) && str_contains($request('dingtalk', true)['url'], '&sign='), 'signed hooks');
$preview = new \ReflectionMethod(NoticeCenter::class, 'preview');
Fixture::$keys = $keys;
foreach (array_keys(NoticeConfig::NAMES) as $code) {
    $sample = $preview->invoke(null, ['channel' => $code, 'scope' => 'site', 'product_id' => 6], (object) ['profile' => 'active']);
    $check($sample['simulation'] && $sample['configured'] && $sample['site_ready']
        && str_ends_with($sample['body'], '/go/6') && !str_contains(json_encode($sample), $key), $code . ' preview');
    $check(str_contains(implode(' ', $sample['checks']), '全站补货提醒'), $code . ' public restock preview scope');
    if (isset(Delivery::PERSONAL[$code])) {
        $sample = $preview->invoke(null, ['channel' => $code, 'scope' => 'personal', 'kind' => 'price'], (object) ['profile' => 'active']);
        $check($sample['personal_ready'] && str_contains(implode(' ', $sample['checks']), '个人订阅提醒'),
            $code . ' personal price preview scope');
        $dual = $preview->invoke(null, [
            'channel' => $code, 'scope' => 'personal', 'kind' => ['restock', 'price'], 'product_id' => 6,
            'templates' => ['restock' => '已补货', 'price' => '{old_price} 降至 {price}'],
        ], (object) ['profile' => 'active']);
        $check($dual['simulation'] && $dual['personal_ready'] && array_column($dual['previews'], 'kind') === ['restock', 'price']
            && str_starts_with($dual['previews'][0]['body'], '已补货') && str_ends_with($dual['previews'][0]['body'], '/go/6')
            && str_starts_with($dual['previews'][1]['body'], '129.00 降至 99.00') && str_ends_with($dual['previews'][1]['body'], '/go/6')
            && !str_contains(json_encode($dual), $key), $code . ' dual personal preview');
    }
}
$sample = $preview->invoke(null, ['channel' => 'email', 'scope' => 'site', 'clear' => ['site_email']], (object) ['profile' => 'active']);
$check($sample['personal_ready'] && !$sample['site_ready']
    && str_contains(implode(' ', $sample['checks']), '全站补货提醒已关闭'), 'disabled public target does not block personal email');
$bad(fn () => $preview->invoke(null, ['channel' => 'email', 'scope' => 'site', 'kind' => 'price'], (object) ['profile' => '']));
$sample = $preview->invoke(null, ['channel' => 'email', 'target' => 'once@example.invalid',
    'kind' => 'price', 'templates' => ['price' => '{old_price} 降至 {price}']], (object) ['profile' => '']);
$check($sample['personal_ready'] && !str_contains(json_encode($sample), 'once@')
    && str_contains($sample['body'], '129.00 降至 99.00'), 'one-time preview');
$bad(fn () => $preview->invoke(null, ['channel' => 'wecom', 'kind' => 'price'], (object) ['profile' => '']));
foreach ([[], ['price', 'price'], ['price', 'unknown'], ['restock', 'price', 'price'], [['price']], ['one' => 'restock'], null] as $invalid) {
    $bad(fn () => $preview->invoke(null, ['channel' => 'email', 'kind' => $invalid], (object) ['profile' => '']));
}
foreach (['wecom', 'email'] as $channel) {
    $bad(fn () => $preview->invoke(null, ['channel' => $channel, 'scope' => 'site', 'kind' => ['restock', 'price']], (object) ['profile' => '']));
}
$check(DeliverySmtp::send($keys, 'fixture@example.com', 'test', 'test')[0] === 'cancelled', 'preview no mail');
$check($before === [Fixture::$dns, Fixture::$attempts, $tables], 'inspection and preview: no writes, DNS or transports');
$state = ['alerts_enabled' => true, 'monitor_enabled' => true, 'worker_ready' => true, 'preview' => false,
    'baseline' => time() - 120, 'policy' => Delivery::POLICY, 'enabled' => ['tg']];
$job = ['status' => 'failed', 'kind' => 'restock', 'channel' => 'tg', 'created_at' => date('Y-m-d H:i:s'), 'attempts' => 1];
$check(NoticeQueue::canRetry((object) $job, $state), 'fresh failed retry');
foreach (['uncertain', 'sent', 'pending', 'sending', 'retry', 'cancelled', 'expired'] as $status) {
    $row = (object) (['status' => $status] + $job);
    $check(!NoticeQueue::canRetry($row, $state), 'never replay ' . $status);
    $check(NoticeQueue::canCancel($row) === in_array($status, ['pending', 'retry'], true), 'cancel ' . $status);
}
$check(!NoticeQueue::canRetry((object) $job, ['preview' => true] + $state), 'never retry test site');
$check(!NoticeQueue::canRetry((object) (['attempts' => 3] + $job), $state), 'attempt cap');
$check(!NoticeQueue::canRetry((object) (['created_at' => date('Y-m-d H:i:s', time() - 150)] + $job), $state), 'baseline');
$check(!Delivery::validPolicy(['attempts' => 4] + Delivery::POLICY)
    && !Delivery::validPolicy(['lifetime' => 31] + Delivery::POLICY), 'bounded policy');
$check(!Delivery::permits(['quiet' => '00:00-00:00'] + Delivery::POLICY, 'restock'), 'global quiet');
$check(Delivery::outcome('retry', 1, 1) === ['failed', 0], 'lowered retry cap');
Fixture::$config['app.preview'] = false;
$check(DeliverySmtp::send($keys, 'fixture@example.com', 'test', 'test')[0] === 'sent'
    && SimulatedMail::$ssl['peer_name'] === 'smtp.example.com' && SimulatedMail::$ssl['verify_peer_name'], 'mock-only TLS verification');
$tables['settings'][0]['val'] = json_encode('tg,ft,email,bark,pushplus');
$tables['delivery_jobs'] = [];
$tables['settings'][] = ['k' => 'notice_policy', 'val' => json_encode(['restock' => false] + Delivery::POLICY)];
Delivery::enqueue('restock', 20, 6);
$check(!$tables['delivery_jobs'], 'policy gates enqueue');
array_pop($tables['settings']);
Delivery::enqueue('restock', 20, 6);
$check(count($tables['delivery_jobs']) === 10 && count(array_filter($tables['delivery_jobs'],
    static fn ($row) => $row['user_id'] === 0)) === 5, 'five independent site jobs plus personal destinations');
$tables['delivery_jobs'] = [];
Delivery::enqueue('price', 20, 6, (object) ['period' => 'yearly', 'amount' => '99', 'old_amount' => '129']);
$check(!array_filter($tables['delivery_jobs'], static fn ($row) => $row['user_id'] === 0), 'no public price event');
echo 'notice-offline OK / ' . (Fixture::$n - $firstCheck) . " assertions / network=0 / writes=in-memory / notifications=0\n";
