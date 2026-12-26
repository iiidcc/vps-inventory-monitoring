<?php

declare(strict_types=1);

namespace App;

// Pure PHP values and an in-memory subscription fixture, no HTTP/DB bootstrap.
if (PHP_SAPI !== 'cli' || class_exists(PriceWatch::class, false) || class_exists('Illuminate\Support\Facades\DB', false)) {
    exit(2);
}
require_once dirname(__DIR__) . '/app/Alerts.php';
require_once dirname(__DIR__) . '/app/Delivery.php';
require_once dirname(__DIR__) . '/app/PriceWatch.php';

final class SubscriptionFixture
{
    public static array $saved = [];
    private array $filters = [];
    public function __construct(private string $table) {}
    public static function transaction(callable $fn): void { $fn(); }
    public static function table(string $table): self { return new self($table); }
    public function where(array $row): self { $this->filters = $row; return $this; }
    public function lockForUpdate(): self { return $this; }
    public function first(): ?object
    {
        if ($this->filters !== ['user_id' => 3, 'product_id' => 4]) {
            return null;
        }
        return $this->table === 'subscriptions' ? (object) $this->filters : (object) self::$saved;
    }
    public function updateOrInsert(array $key, array $data): void
    {
        if ($this->table !== 'subscription_rules') {
            throw new \LogicException('Wrong target');
        }
        self::$saved = $key + $data;
    }
}
class_alias(SubscriptionFixture::class, 'Illuminate\Support\Facades\DB');

$n = 0;
$check = static function (bool $test, string $label) use (&$n): void {
    if (!$test) {
        throw new \LogicException($label);
    }
    ++$n;
};
foreach (['-2', '0.00', '+3', '1e4', '.23', '1.23456', '1,000', '1234567890123', null, [], true, NAN, INF] as $bad) {
    $check(PriceWatch::decimal($bad) === null, 'reject ambiguous amount');
}
$check(PriceWatch::decimal('00123.40') === '123.4000', 'decimal normalization');
$check(PriceWatch::decimal('0.0001') === '0.0001', 'precision');
$check(PriceWatch::decimal('999999999999.9999') === '999999999999.9999', 'maximum');
$rule = ['prices' => ['yearly' => 'data.0.y', 'monthly' => 'data.0.m'], 'currency_path' => 'currency'];
$json = '{"currency":"USD","data":[{"y":169.99,"m":"USD 14.99"}]}';
$check(PriceWatch::extract('json', $json, $rule, 'USD') === ['yearly' => '169.9900', 'monthly' => '14.9900'], 'typed JSON');
$check(PriceWatch::extract('json', $json, $rule, 'EUR') === [], 'currency mismatch rejected');
$check(PriceWatch::extract('json', $json, [], 'USD') === [], 'no rule, no automatic price parsing');
$check(PriceWatch::extract('json', '<html>unavailable</html>', $rule, 'USD') === [], 'invalid JSON ignored');
foreach (array_keys(PriceWatch::PERIODS) as $period) {
    $html = '<span id="cost"><del>USD 50.00</del>$40.00 USD</span>';
    $check(PriceWatch::extract('whmcs', $html, ['prices' => [$period => '#cost']], 'USD') === [$period => '40.0000'], 'WHMCS explicit period');
}
foreach ([
    '<b class="cost">5.00 EUR</b>', '<b class="cost">USD 5.00 – 10.00</b>',
    '<b class="cost">20% OFF</b>', '<b hidden class="cost">5.00</b>',
    '<span class="cost">1</span><span class="cost">2</span>',
    '<b class="cost">USD 1,234.99</b>', '<script class="cost">19</script>',
] as $html) {
    $check(PriceWatch::extract('html', $html, ['prices' => ['yearly' => '.cost']], 'USD') === [], 'ambiguous HTML rejected');
}

PriceWatch::save(3, 4, ['threshold' => '100', 'channels' => ['ft', 'tg', 'ft']]);
$settings = (object) SubscriptionFixture::$saved;
$check($settings->period === 'yearly' && $settings->threshold === '100.0000' && $settings->channels === 'ft,tg', 'canonical user rule');
$change = (object) ['old_amount' => '120', 'amount' => '100', 'period' => 'yearly'];
$check(PriceWatch::qualifies($settings, $change), 'crossing exact threshold');
$allowed = Delivery::recipientChannels(['ft', 'tg', 'email'], $settings, ['email' => 'fake', 'serverchan' => 'fake'], $change);
$check($allowed === ['ft'], 'per-subscription channel filter');
$change->old_amount = '100';
$change->amount = '90';
$check(!PriceWatch::qualifies($settings, $change), 'under threshold repeated not sent');
PriceWatch::save(3, 4, ['price_drop' => 1, 'threshold' => '', 'restock' => 0]);
$settings = (object) SubscriptionFixture::$saved;
$check(PriceWatch::qualifies($settings, $change), 'any decrease');
$check(!Delivery::recipientChannels(['ft'], $settings, ['serverchan' => 'fake'], null), 'restock disabled separately');
$change->period = 'monthly';
$check(!PriceWatch::qualifies($settings, $change), 'same period only');
$change->period = 'yearly';
$change->old_amount = null;
$check(!PriceWatch::qualifies($settings, $change), 'baseline is not price drop');
$change->old_amount = '50.0100';
$check(!PriceWatch::qualifies($settings, $change), 'increase is not price drop');
foreach ([['period'=>'bad'],['channels'=>['webhook']],['channels'=>[[]]],['restock'=>2],['threshold'=>'abc']] as $bad) {
    try {
        PriceWatch::save(3, 4, $bad);
        $check(false, 'invalid policy accepted');
    } catch (\InvalidArgumentException) {
        $check(true, 'invalid policy rejected');
    }
}
try {
    PriceWatch::save(7, 4, []);
    $check(false, 'unsubscribed user accepted');
} catch (\InvalidArgumentException) {
    $check(true, 'unsubscribe checked');
}

$vendor = (object) ['name'=>'样本商家','coupon'=>'TEST10'];
$row = (object) [
    'id'=>6, 'name'=>'<b>套餐</b>样本', 'pid'=>'87', 'place'=>'HK', 'cpu'=>'1 核', 'ram'=>'1G',
    'disk'=>'20G', 'flow'=>'1T', 'bandwidth'=>'100M', 'monthly'=>'10.99', 'yearly'=>'99.99',
    'price'=>'99.99', 'old_price'=>'109.99', 'period'=>'年付', 'currency'=>'USD',
];
$base = 'https://unit.example.com/';
$time = '2026-12-01 12:01:02';
$cn = '{商家名称} {套餐名称} {产品编号} {机房位置} {CPU} {内存} {硬盘} {流量} {带宽} {月付价格} {年付价格} {优惠码} {推广链接} {测评链接} {检测时间} {原价格} {当前价格} {周期} {币种}';
$en = '{vendor} {name} {pid} {place} {cpu} {ram} {disk} {flow} {bandwidth} {monthly} {yearly} {coupon} {buy} {ceping} {time} {old_price} {price} {period} {currency}';
$expected = "样本商家 套餐样本 87 HK 1 核 1G 20G 1T 100M 10.99 99.99 TEST10 $time 109.99 99.99 年付 USD\n购买：{$base}go/6";
$check(Alerts::render($cn, $row, $vendor, $base, $time) === $expected, 'Chinese placeholder compatibility');
$check(Alerts::render($en, $row, $vendor, $base, $time) === $expected, 'English placeholder compatibility');
$row->name = '产品 http://outside.example.com/?aff=aaaa';
foreach ([
    '', '{go}{go}{go}', '购买地址：{推广链接} 测评地址：{测评链接}',
    '链接：//outside.example.com/a 【https://outside.example.com】',
    'https&#58;&#47;&#47;outside.example.com', 'www.outside.example.com/cart.php?a=add&pid=2',
    '[other](https://outside.example.com?a=aff)', 'https://unit.example.com/go/999',
    '<a href="https://outside.example.com/">名称</a>', str_repeat('测试内容', 999),
] as $template) {
    $body = Alerts::render($template, $row, $vendor, $base);
    $check(substr_count($body, 'https://') === 1 && str_ends_with($body, 'https://unit.example.com/go/6')
        && !str_contains($body, 'outside.example.com') && !str_contains($body, 'aff=') && strlen($body) < 1900, 'one site purchase link');
}
echo "price-offline OK / $n assertions / network=0 / writes=in-memory / notifications=0\n";
