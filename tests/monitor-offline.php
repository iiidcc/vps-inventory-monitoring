<?php

declare(strict_types=1);

// Standalone, no Composer bootstrap, database, network or real user data.
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once dirname(__DIR__) . '/app/Monitor.php';

use App\Monitor;

$count = 0;
function check(mixed $actual, mixed $expected, string $detail): void
{
    global $count;
    if ($actual !== $expected) {
        throw new RuntimeException("$detail: " . var_export($actual, true) . ' != ' . var_export($expected, true));
    }
    $count++;
}

$cart = '<h1>Product Configuration</h1><form action="cart.php?a=confproduct&i=0">'
    . '<select name="billingcycle"><option>Annually</option></select></form>';
$no = '<h2>Out of Stock</h2>';
foreach ([
    [$cart, 1], [$no, 0], [$cart . $no, 0],
    ['We are currently out of stock on this plan.', 0],
    ['<div class="errorbox"><b>SOLD OUT!</b></div>', 0],
    ['<title>Just a moment...</title>' . $cart, null],
    ['<form id="challenge-form"></form>' . $cart, null],
    ['<!--' . $cart . '--> Login', null],
    ['<script>' . $no . '</script>' . $cart, 1],
    ['<div hidden>' . $cart . '</div>', null],
    ['<p>This item is currently out of stock</p>', 0],
    ['<h1>Product Configuration</h1><form action="cart.php?a=confproduct"><button type="submit">Continue</button></form>',1],
    ['<h1>Product Configuration</h1><form action="cart.php?a=confproduct"><button disabled>Continue</button></form>',null],
    ['<h1>Product not found</h1>',0],
    ['<h2>VPS Catalogue</h2>', null], ['', null],
    [str_replace('billingcycle', 'unrelated', $cart), null],
    [str_replace('select name', 'select disabled name', $cart), null],
    [str_replace('Product Configuration', 'Empty page', $cart), null],
    ['<h1>Product Configuration</h1><select name="billingcycle"></select>', null],
    [str_repeat('x', 2097153), null],
] as [$input, $expected]) {
    check(Monitor::classify('bwh', 200, $input)['stock'], $expected, substr($input, 0, 48));
}
foreach ([204, 301, 302, 403, 404, 429, 500, 502, 503] as $http) {
    check(Monitor::classify('bwh', $http, $cart)['stock'], null, "http $http");
}
check(Monitor::classify('whmcs', 200, str_replace('Product Configuration', '配置产品', $cart))['stock'], 1, 'WHMCS');
$html = ['in' => '可购买', 'out' => '已售罄'];
foreach ([
    ['<span>可购买</span>', 1], ['<div>已售罄</div>', 0], ['<span>可购买</span>已售罄', null],
    ['<script>可购买</script>', null], ['<div hidden>可购买</div>已售罄', 0],
    ['访问受限', null], ['人机验证 可购买', null],
] as [$input, $expected]) {
    check(Monitor::classify('html', 200, $input, $html)['stock'], $expected, $input);
}
$rule = ['path' => 'data.0.stock', 'in' => true, 'out' => false];
foreach ([
    ['{"data":[{"stock":true}]}', 1], ['{"data":[{"stock":false}]}', 0],
    ['{"data":[{"stock":"true"}]}', null], ['{"data":[{"stock":1}]}', null],
    ['{"data":[{}]}', null], ['<html>captcha</html>', null], ['invalid', null],
] as [$input, $expected]) {
    check(Monitor::classify('json', 200, $input, $rule)['stock'], $expected, $input);
}
check(Monitor::classify('json', 200, '{"stock":0}', ['path' => 'stock', 'in' => 1, 'out' => 0])['stock'], 0, 'numeric zero');
check(Monitor::classify('json', 200, '{"stock":0}', ['path' => 'stock', 'in' => 0, 'out' => 0])['stock'], null, 'conflicting rule');
$hosts = ['bwh88.net', 'catalogue.example.com'];
$url = 'https://bwh88.net/cart.php?a=add&pid=87';
$last = 'https://bwh88.net/cart.php?a=confproduct&i=0';
check(Monitor::target($url, $hosts, 'bwh', '87', true), 'bwh88.net', 'cart input');
check(Monitor::target($last, $hosts, 'bwh', '87', false), 'bwh88.net', 'cart final');
check(Monitor::target($last, $hosts, 'bwh', '87', true), null, 'cart no pid');
check(Monitor::target($url, $hosts, 'bwh', '88', true), null, 'wrong PID');
check(Monitor::target($url . '&pid=87', $hosts, 'bwh', '87', true), null, 'duplicate PID');
check(Monitor::target($url, ['other.example.com'], 'bwh', '87', true), null, 'vendor must approve');
check(Monitor::target('https://catalogue.example.com/cart.php?a=add&pid=87', $hosts, 'bwh', '87', true), null, 'BWH host set');
check(Monitor::target('https://catalogue.example.com/store/cart.php?a=add&pid=87', $hosts, 'whmcs', '87', true), 'catalogue.example.com', 'WHMCS folder');
check(Monitor::target('https://catalogue.example.com/stock.json', $hosts, 'json', '', true), 'catalogue.example.com', 'permitted API');
foreach ([
    'https://u:b@bwh88.net/', 'https://bwh88.net@other.example.com/', 'https://bwh88.net:8443/',
    'https://bwh88.net.evil.example/', 'http://bwh88.net/', 'https://bwh88.net\other/', 'https://bwh88.net#foo',
    'https://127.0.0.1/', 'https://192.168.0.1', 'https://[::1]/', 'https://internal.local/', 'file:///tmp/a',
] as $input) {
    check(Monitor::target($input, [...$hosts, '127.0.0.1', '192.168.0.1', 'internal.local'], 'html', '', false), null, $input);
}
foreach (['0.0.0.0','127.0.0.1','::1','10.0.0.1','172.16.0.1','192.168.0.1','100.64.0.1','169.254.169.254',
          '198.18.0.1','224.0.0.1','192.0.2.1','192.88.99.1','255.255.255.255','127.1'] as $ip) {
    check(Monitor::publicIp($ip), false, $ip);
}
check(Monitor::publicIp('8.8.8.8'), true, 'public address');
$yes = ['stock' => 1, 'reason' => 'ok'];
foreach ([null, ['stock' => 0], ['stock' => null]] as $other) {
    check(Monitor::transition(0, $yes, $other)['stock'], null, 'failed reconfirmation');
}
check(Monitor::transition(0, $yes, $yes)['stock'], 1, 'restock confirmed');
check(Monitor::transition(null, $yes, null)['stock'], 1, 'baseline');
check(Monitor::stale([]), true, 'no successful reading');
check(Monitor::stale((object) ['last_success_at' => date('Y-m-d H:i:s')]), false, 'recent reading');
check(Monitor::stale(['last_success_at' => date('Y-m-d H:i:s', time() - 901)]), true, 'expired reading');
echo "monitor-offline OK / $count assertions / network=0 / writes=0 / notifications=0\n";
