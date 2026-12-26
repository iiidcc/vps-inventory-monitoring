<?php

declare(strict_types=1);

use App\FeedScreen;

require_once __DIR__ . '/../app/FeedScreen.php';

$n = 0;
$check = static function (bool $ok, string $what) use (&$n): void {
    ++$n;
    if (!$ok) {
        throw new RuntimeException($what);
    }
};
$offer = static function (int $pid, bool $available, int $location = 127, string $cycle = 'monthly'): array {
    return [
        'product_id' => $pid,
        'name' => "KVM $pid",
        'specifications' => [
            'vcpu_count' => 2, 'ram_mb' => 2048, 'storage_gb' => 40,
            'transfer_gb_per_month' => 500, 'port_speed_mbps' => 1500,
        ],
        'location' => ['datacenter_id' => "DC_$location"],
        'price' => ['currency' => 'USD', 'billing_period' => $cycle, 'amount_cents' => 4999],
        'available' => $available,
        'cart_url' => "https://bandwagonhost.com/cart.php?a=add&pid=$pid&billingcycle=$cycle&configoption%5B31%5D=$location",
    ];
};
$parse = static fn (array $o) => FeedScreen::parse(json_encode(['schema_version' => 1, 'offers' => $o], JSON_THROW_ON_ERROR));
$yes = $offer(134, true);
$no = $offer(135, false);
$year = $offer(134, true, 127, 'annually');
$other = $offer(134, true, 128);
$otherYear = $offer(134, true, 128, 'annually');
$check($parse([$yes, $no]) === [134 => 1, 135 => 0], 'strict boolean signals');
$check($parse([$no, $offer(135, false, 128)]) === [135 => 0], 'sold out everywhere');
$check($parse([$otherYear, $yes, $year, $other]) === [134 => 1], 'all variants agree');
$check($parse([$yes, $year, $other, $no]) === [135 => 0], 'missing location / period combination');
$check($parse([$yes, $offer(134, false, 128), $no]) === [135 => 0], 'conflicting location');
$check($parse([$yes, $offer(134, false, 127, 'annually'), $no]) === [135 => 0], 'conflicting cycle');
$check($parse([$yes, $yes, $no]) === [135 => 0], 'duplicate variant');
$check($parse([$yes, $no, null]) === [], 'bad row with no identifiable pid');
foreach (['', 'null', '{}', '[]', '{"offers":[]}', '{"schema_version":2,"offers":[]}',
    '{"schema_version":1,"offers":{}}', '{"schema_version":1,"offers":[', '<html>oops', str_repeat('x', 2097153)] as $bad) {
    $check(FeedScreen::parse($bad) === [], 'malformed / unsupported document');
}
foreach ([null, '134', -1, 0, '0134', true, []] as $id) {
    $check($parse([array_replace($yes, ['product_id' => $id])]) === [], 'invalid pid type');
}
foreach ([null, 1, 0, 'yes', 'false', [], ['false']] as $bad) {
    $check($parse([$yes, array_replace($year, ['available' => $bad]), $no]) === [135 => 0], 'not a bool');
}
foreach (array_keys($year) as $key) {
    $bad = $year;
    unset($bad[$key]);
    $check($parse([$yes, $bad, $no]) === ($key === 'product_id' ? [] : [135 => 0]), "missing $key");
}
foreach ([
    ['name' => 'another plan'], ['name' => []], ['price' => null],
    ['price' => ['amount_cents' => 0]], ['price' => ['currency' => 'EUR']],
    ['location' => ['datacenter_id' => 'DC_129']], ['specifications' => ['ram_mb' => 1024]],
] as $bad) {
    $check($parse([$yes, array_replace_recursive($year, $bad), $no]) === [135 => 0], 'inconsistent offer');
}
foreach ([
    'bandwagonhost.com' => 'bandwagonhost.com.example.org', 'https:' => 'http:', 'cart.php' => 'aff.php',
    'pid=134' => 'pid=135', 'a=add' => 'a=checkout', 'annually' => 'monthly',
    'configoption' => 'aff', '=127' => '=128', '?a=' => '?pid=134&a=',
] as $find => $replace) {
    $bad = $year;
    $bad['cart_url'] = str_replace($find, $replace, $bad['cart_url']);
    $check($parse([$yes, $bad, $no]) === [135 => 0], 'forged cart URL: ' . $find);
}
$v = ['id' => 1, 'adapter' => 'bwh', 'domains' => 'bwh81.net, bwh88.net,example.org', 'rule_json' => '{}'];
$p = ['vendor_id' => 1, 'pid' => '134', 'vurl' => 'https://bwh88.net/cart.php?a=add&pid=134',
    'buy' => 'https://bwh88.net/aff.php?aff=123&pid=134', 'rule_json' => null];
$eligible = static fn (array $pp = [], array $vv = []) => FeedScreen::eligible((object) ($pp + $p), (object) ($vv + $v));
$check($eligible(), 'standard BWH');
$check($eligible(['pid' => 134, 'rule_json' => '{  }', 'vurl' => 'https://bwh81.net/cart.php?a=add&pid=134']), 'numeric pid and whitespace');
foreach (['http://bwh88.net', 'https://bwh88.net.evil.test', 'https://example.org', 'https://user@bwh88.net',
    'https://bwh88.net:444', 'https://127.0.0.1', 'https://[::1]'] as $origin) {
    $check(!$eligible(['vurl' => "$origin/cart.php?a=add&pid=134"]), 'invalid host');
}
foreach (['&pid=134', '&aff=123', '&billingcycle=monthly', '&configoption%5B31%5D=7', '#', "\n"] as $suffix) {
    $check(!$eligible(['vurl' => $p['vurl'] . $suffix]), 'noncanonical cart URL');
}
foreach ([['vendor_id' => 2], ['pid' => '0134'], ['pid' => '135'], ['pid' => []],
    ['buy' => 'https://bwh88.net/aff.php?aff=123&pid=135'], ['buy' => 'https://bwh88.net/aff.php?pid[]=134']] as $change) {
    $check(!$eligible($change), 'inconsistent product');
}
foreach (['whmcs', 'html', 'json', ''] as $adapter) {
    $check(!$eligible([], ['adapter' => $adapter]), 'unsupported adapter');
}
$check(!$eligible([], ['domains' => 'bwh81.net']), 'host absent from allow-list');
foreach (['{"in":"yes","out":"no"}', '{"prices":{"monthly":".cost"}}', 'malformed', false, []] as $rule) {
    $check(!$eligible(['rule_json' => $rule]), 'nonstandard product rule');
    $check(!$eligible([], ['rule_json' => $rule]), 'nonstandard vendor rule');
}
echo "feed-screen OK / $n assertions / network=0 / writes=0 / notifications=0\n";
