<?php

declare(strict_types=1);

// Run as an isolated CLI process. All I/O is replaced in memory; this script
// never bootstraps the application or opens a socket/database connection.
namespace App;

use LogicException;

if (PHP_SAPI !== 'cli' || class_exists(Monitor::class, false)) {
    exit(2);
}

final class Fixtures
{
    public static array $requests = [], $responses = [], $addresses = ['8.8.8.8'];
    public static int $count = 0;
    public static bool $catalogue = false;
    public static int $parallelism = 1, $peak = 0, $pacing = 0;
    public static bool $abortWave = false, $tiers=false;
    public static array $proof=[];
    public static int $clockOffsetNs = 0, $avail=330000;
    public static string|false $budget=false;

    public static function assert(bool $ok, string $detail): void
    {
        if (!$ok) {
            throw new LogicException($detail);
        }
        self::$count++;
    }
}

function getenv(string $name):string|false
{
    return $name==='INVENTORY_BUDGET'?Fixtures::$budget:\getenv($name);
}
function file_exists(string $path):bool
{
    return str_starts_with($path,'/proc/pressure/') || \file_exists($path);
}
function file_get_contents(string $path):string|false
{
    return match($path){
        '/proc/meminfo'=>"MemAvailable: ".Fixtures::$avail." kB\n",
        '/proc/loadavg'=>'0.30 0.20 0.10',
        '/proc/pressure/io','/proc/pressure/memory'=>'some avg10=0.01 avg60=0.00',
        default=>\file_get_contents($path),
    };
}
function hrtime(bool $as_number = false): int|array
{
    $ns = \hrtime(true) + Fixtures::$clockOffsetNs;
    return $as_number ? $ns : [intdiv($ns, 1_000_000_000), $ns % 1_000_000_000];
}
function gethostbynamel(string $host): array { return Fixtures::$addresses; }
function resource_path(string $path): string { return dirname(__DIR__).'/resources/'.$path; }
function config(string $key, mixed $default = null): mixed
{
    return match ($key) { 'app.preview' => true, 'app.vendor_parallelism' => Fixtures::$parallelism, default => $default };
}
function usleep(int $delay): void
{
    Fixtures::assert($delay >= 0, 'backoff');
    if(Fixtures::$budget)Fixtures::$clockOffsetNs+=$delay*1000;
    if ($delay > 1_000_000) {
        Fixtures::$pacing++;
    }
}
function curl_init(): object { return new \stdClass(); }
function curl_setopt_array(object $ch, array $options): bool
{
    Fixtures::assert(!$options[CURLOPT_FOLLOWLOCATION] && $options[CURLOPT_PROXY] === '', 'no uncontrolled redirect/proxy');
    Fixtures::assert($options[CURLOPT_SSL_VERIFYPEER] && $options[CURLOPT_SSL_VERIFYHOST] === 2, 'TLS verification');
    Fixtures::assert(str_ends_with($options[CURLOPT_RESOLVE][0], ':443:8.8.8.8'), 'address pinning');
    Fixtures::assert($options[CURLOPT_TIMEOUT_MS] > 0 && $options[CURLOPT_TIMEOUT_MS] <= 10000, 'timeout');
    if (Fixtures::$catalogue) {
        Fixtures::assert(($options[CURLOPT_HTTPGET] ?? false) && !isset($options[CURLOPT_COOKIEFILE])
            && !isset($options[CURLOPT_POSTFIELDS]) && ($options[CURLOPT_HTTPHEADER] ?? []) === ['Accept: application/json'],
            'catalogue is anonymous, read-only JSON');
    }
    $ch->options = $options;
    return true;
}
function curl_exec(object $ch): bool
{
    Fixtures::$requests[] = $ch->options[CURLOPT_URL];
    [$ch->code, $body, $ch->redirect] = array_pad(array_shift(Fixtures::$responses) ?? [503, 'Unavailable'], 3, '');
    if (is_callable($body)) {
        $body = $body();
    }
    return $ch->code !== 0 && $ch->options[CURLOPT_WRITEFUNCTION]($ch, $body) === strlen($body);
}
function curl_getinfo(object $ch, int $key): string|int
{
    if (defined('CURLINFO_TOTAL_TIME_T')&&$key===CURLINFO_TOTAL_TIME_T) return 203000;
    return $key === CURLINFO_HTTP_CODE ? $ch->code : $ch->redirect;
}
function curl_errno(object $ch): int { return 28; }
function curl_multi_init(): object { return (object) ['handles' => [], 'events' => []]; }
function curl_multi_add_handle(object $pool, object $ch): int
{
    $domain = parse_url($ch->options[CURLOPT_URL], PHP_URL_HOST);
    foreach ($pool->handles as $other) {
        Fixtures::assert(parse_url($other->options[CURLOPT_URL], PHP_URL_HOST) !== $domain, 'same vendor never overlaps');
    }
    $pool->handles[spl_object_id($ch)] = $ch;
    Fixtures::$peak = max(Fixtures::$peak, count($pool->handles));
    return CURLM_OK;
}
function curl_multi_remove_handle(object $pool, object $ch): int
{
    unset($pool->handles[spl_object_id($ch)]);
    return CURLM_OK;
}
function curl_multi_exec(object $pool, mixed &$running): int
{
    if (Fixtures::$abortWave) {
        return CURLM_INTERNAL_ERROR;
    }
    foreach (array_reverse($pool->handles) as $ch) {
        $pool->events[] = ['handle' => $ch, 'result' => curl_exec($ch) ? 0 : 28];
    }
    $running = 0;
    return CURLM_OK;
}
function curl_multi_info_read(object $pool): array|false { return array_shift($pool->events) ?? false; }
function curl_multi_select(object $pool, float $seconds): int { return 1; }

final class MockLock
{
    public static array $held = [];
    public static bool $busy = false;
    private int $granted = 0;
    public function __construct(private string $sql) {}
    public function execute(array $bind): void
    {
        $key = $bind[0];
        if ($this->sql === 'SELECT RELEASE_LOCK(?)') {
            unset(self::$held[$key]);
        } elseif (!self::$busy && !isset(self::$held[$key])) {
            $this->granted = 1;
            self::$held[$key] = true;
        }
    }
    public function fetchColumn(): int { return $this->granted; }
    public function closeCursor(): void { $this->granted = 0; }
}

final class FixtureDB
{
    public static array $tables = ['products' => [], 'vendors' => [], 'checks' => [], 'events' => [], 'settings' => []];
    private int $id = 0;
    private int $vendor = 0;
    private array $pids = [];
    private bool $due = false;
    public function __construct(private string $table = '') {}
    public static function connection(): self { return new self(); }
    public function getDatabaseName(): string { return 'sandbox_test'; }
    public function getPdo(): self { return $this; }
    public function prepare(string $sql): MockLock { return new MockLock($sql); }
    public static function table(string $table): self
    {
        if ($table === 'products as p') {
            return new self('sweep');
        }
        Fixtures::assert(isset(self::$tables[$table]), 'Only inventory tables may be accessed');
        return new self($table);
    }
    public static function transaction(callable $fn, int $attempts): array { return $fn(); }
    public function where(string|callable $field, int|string $value = ''): self
    {
        if ($this->table==='checks')return $this;
        if ($this->table === 'products' && $field === 'vendor_id') {
            $this->vendor = $value;
            return $this;
        }
        if ($this->table === 'settings') {
            return $this;
        }
        if ($this->table === 'sweep') {
            if (!is_string($field)) {
                $this->due = true;
            }
            return $this;
        }
        Fixtures::assert($field === 'id', 'ID predicate');
        $this->id = $value;
        return $this;
    }
    public function whereNull(string $key): self
    {
        if (isset(self::$tables[$this->table][$this->id][$key])) {
            $this->id = -1;
        }
        return $this;
    }
    public function distinct():self{return $this;}
    public function whereNotNull(string $field):self{return $this;}
    public function selectRaw(string $field):self{return $this;}
    public function groupBy(string $field):self{return $this;}
    public function whereIn(string $field, array $values): self
    {
        if ($this->table==='checks')return $this;
        if ($this->table==='settings'){
            Fixtures::assert($field==='k'&&in_array('tier_enabled',$values,true)&&!in_array('delivery_secrets',$values,true),'only public defaults requested');
            return $this;
        }
        Fixtures::assert($field === 'pid' && count($values) <= 500, 'bounded matching query');
        $this->pids = $values;
        return $this;
    }
    public function pluck(string $field, ?string $key=null): array|object
    {
        if ($this->table==='subscriptions')return new class{public function all(){return [];}};
        if ($this->table==='checks')return Fixtures::$proof;
        if ($this->table==='settings')return ['tier_enabled'=>Fixtures::$tiers?'1':'0'];
        Fixtures::assert($this->table === 'products' && $field === 'pid' && $this->vendor > 0, 'read PIDs by vendor only');
        return array_column(array_filter(self::$tables['products'], fn ($row) => $row['vendor_id'] === $this->vendor
            && in_array($row['pid'], $this->pids, true)), 'pid');
    }
    public function lockForUpdate(): self { return $this; }
    public function value(string $key): string { return '1'; }
    public function join(string ...$args): self { return $this; }
    public function orderBy(string $field): self { return $this; }
    public function get(array $fields): array
    {
        if ($this->table==='vendors') return array_map(fn($v)=>(object)$v,self::$tables['vendors']);
        if ($fields === ['pid','deleted_at']) {
            Fixtures::assert($this->table==='products' && $this->vendor>0, 'vendor scoped catalogue');
            return array_map(static fn($p)=>(object)['pid'=>$p['pid'],'deleted_at'=>$p['deleted_at']??null],
                array_filter(self::$tables['products'],fn($p)=>$p['vendor_id']===$this->vendor&&in_array($p['pid'],$this->pids,true)));
        }
        return array_map(static fn ($row) => (object) $row, array_filter(self::$tables['products'], fn ($row) =>
            $row['enabled'] && $row['monitor'] && empty($row['deleted_at'])
            && (!$this->due || empty($row['next_at']) || strtotime($row['next_at']) <= time())
        ));
    }
    public function first(): ?object
    {
        $row = self::$tables[$this->table][$this->id] ?? null;
        return $row ? (object) $row : null;
    }
    public function insert(array $entry): void { self::$tables[$this->table][] = $entry; }
    public function update(array $entry): void
    {
        self::$tables[$this->table][$this->id] = array_replace(self::$tables[$this->table][$this->id], $entry);
    }
}

class_alias(FixtureDB::class, 'Illuminate\Support\Facades\DB');
require_once dirname(__DIR__) . '/app/FeedScreen.php';
require_once dirname(__DIR__) . '/app/TierPolicy.php';
require_once dirname(__DIR__) . '/app/InventoryPlan.php';
require_once dirname(__DIR__) . '/app/RunMeter.php';
require_once dirname(__DIR__) . '/app/Monitor.php';
require_once dirname(__DIR__) . '/app/Alerts.php';
require_once dirname(__DIR__) . '/app/Discovery.php';
require_once dirname(__DIR__) . '/app/CatalogFields.php';
require_once dirname(__DIR__) . '/app/CatalogImport.php';
require_once dirname(__DIR__) . '/app/Portal.php';

$tables =& FixtureDB::$tables;
$tables['vendors'][5] = [
    'id' => 5, 'enabled' => 1, 'monitor' => 1, 'domains' => 'bwh88.net, bwh81.net',
    'interval_sec' => 300, 'timeout_sec' => 10, 'retries' => 1, 'adapter' => 'bwh', 'rule_json' => null,
];
$url = 'https://bwh88.net/cart.php?a=add&pid=87';
$tables['products'][2] = [
    'id' => 2, 'vendor_id' => 5, 'enabled' => 1, 'monitor' => 1, 'pid' => '87', 'vurl' => $url,
    'buy' => 'https://bwh88.net/aff.php?pid=87', 'rule_json' => null, 'stock' => null, 'failures' => 0,
];
$yes = [200, '<h1>Product Configuration</h1><form action="cart.php?a=confproduct&i=0">'
    . '<input name="billingcycle" value="annually"></form>'];
$no = [200, '<h1>Out of stock!</h1>'];
$before = $tables;
MockLock::$busy = true;
Fixtures::assert(Monitor::run(2)['skipped'] && Monitor::sweep()['busy'], 'overlapping worker skipped');
MockLock::$busy = false;
Fixtures::$addresses = ['8.8.8.8', '127.0.0.1'];
Fixtures::assert(Monitor::run(2, true)['stock'] === null && count(Fixtures::$requests) === 0, 'mixed DNS not contacted');
Fixtures::$addresses = ['8.8.8.8'];
Fixtures::$responses = [[302, '', 'https://elsewhere.example.com/cart.php?a=confproduct&i=0'], $yes];
Fixtures::assert(Monitor::run(2, true)['stock'] === null && count(Fixtures::$requests) === 1, 'redirect must be approved');
Fixtures::$responses = [[302, '', 'https://bwh88.net/cart.php?a=confproduct&i=0'], $yes];
Fixtures::assert(Monitor::run(2, true)['stock'] === 1 && count(Fixtures::$requests) === 3, 'approved redirect');
Fixtures::assert($tables === $before, 'preview writes nothing');
Fixtures::$responses = [[0, ''], $no];
Fixtures::assert(Monitor::run(2)['stock'] === 0 && str_starts_with(end(Fixtures::$requests), 'https://bwh81.net/'), 'vendor alias retry');
Fixtures::assert(count($tables['events']) === 0 && count($tables['checks']) === 1, 'baseline only');
$last = $tables['products'][2]['last_success_at'];
Fixtures::$responses = [$yes, $no];
Fixtures::assert(Monitor::run(2)['stock'] === null && $tables['products'][2]['stock'] === 0, 'failed confirmation preserves stock');
Fixtures::assert($tables['products'][2]['failures'] === 1 && $tables['products'][2]['last_success_at'] === $last, 'failure preserves last success');
Fixtures::$responses = [$yes, $yes, $yes];
Fixtures::assert(Monitor::run(2)['stock'] === 1 && $tables['products'][2]['failures'] === 0, 'confirmed recovery');
Fixtures::assert(Monitor::run(2)['stock'] === 1 && count($tables['events']) === 1, 'no duplicate restock event');
Fixtures::assert($tables['events'][0]['old_stock'] === 0 && $tables['events'][0]['stock'] === 1, 'transition fields');
Fixtures::$responses = [[429, 'rate limit'], $yes];
Fixtures::assert(Monitor::run(2)['stock'] === null && count(Fixtures::$responses) === 1, 'no retries on 429');
Fixtures::$responses = [$no];
Fixtures::assert(Monitor::run(2)['stock'] === 0 && count($tables['events']) === 2, 'sold out');
Fixtures::$responses = [[200, static function () {
    FixtureDB::$tables['products'][2]['monitor'] = 0;
    return '<h1>Out of stock!</h1>';
}]];
$checks = count($tables['checks']);
Fixtures::assert(Monitor::run(2)['skipped'] && count($tables['checks']) === $checks, 'discard result after concurrent edit');
Fixtures::assert(Monitor::run(2)['skipped'] && !MockLock::$held, 'paused and all locks released');
$tables['products'][2]['monitor'] = 1;
Fixtures::assert(Monitor::sweep()['checked'] === 0, 'scheduled cycle respects next_at');
Fixtures::$responses = [$yes, $yes];
Fixtures::assert(Monitor::sweep(true)['available'] === 1, 'forced cycle is silent');
$tables['products'][2]['next_at'] = null;
Fixtures::$responses = [$no];
Fixtures::assert(Monitor::sweep()['sold'] === 1, 'scheduled preview stores a change');
$tables['products'][2]['next_at'] = null;
Fixtures::$responses = [$yes, $yes];
Fixtures::assert(Monitor::sweep()['available'] === 1, 'preview restock updates with no notification data access');
Fixtures::assert(!MockLock::$held, 'all sweep and individual locks released');

$tables['vendors'][5]['adapter'] = 'json';
$tables['vendors'][5]['rule_json'] = '{"path":"stock","in":1,"out":0}';
$tables['products'][2]['vurl'] = 'https://bwh88.net/inventory.json';
foreach (['{}', '{ }', '', null] as $empty) {
    $tables['products'][2]['rule_json'] = $empty;
    Fixtures::$responses = [[200, '{"stock":1}']];
    Fixtures::assert(Monitor::run(2, true)['stock'] === 1, 'empty object inherits vendor rule');
}
$tables['products'][2]['rule_json'] = '{"path":"other","in":"active","out":"inactive"}';
Fixtures::$responses = [[200, '{"stock":1,"other":"inactive"}']];
Fixtures::assert(Monitor::run(2, true)['stock'] === 0, 'explicit product rule still overrides');

Fixtures::$catalogue = true;
$vendor = (object) $tables['vendors'][5];
$catalogue = 'https://bwh88.net/order/catalog.json';
$tables['products'][3] = ['pid' => '99', 'vendor_id' => 5, 'deleted_at' => '2025-01-01 00:00:00'];
$tables['products'][4] = ['pid' => '88', 'vendor_id' => 6];
$snapshot = $tables;
Fixtures::$responses = [[200, '[{"id":87,"name":"<b>Example</b>"},{"id":"88","name":"New"},{"id":"99"},{"id":87},{"id":null},{"id":[]} ]']];
$scan = Discovery::scan($vendor, $catalogue);
$core = static fn(array $list):array=>array_map(static fn($r)=>['pid'=>$r['pid'],'name'=>$r['name'],'known'=>$r['known']],$list);
Fixtures::assert($scan['items'][2]['archived']===true && !$scan['items'][1]['ready'],'archived, missing affiliate');
Fixtures::assert($core($scan['items']) === [
    ['pid' => '87', 'name' => 'Example', 'known' => true],
    ['pid' => '88', 'name' => 'New', 'known' => false],
    ['pid' => '99', 'name' => 'PID 99', 'known' => true],
], 'root array, text-only names, deduplication, vendor scope and archived product');
Fixtures::$responses = [[200, '{"data":[{"plans":[{"product":{"id":"A-78","name":"HK"}}]}]}']];
$scan = Discovery::scan($vendor, 'https://bwh88.net/api/products?page=1', '$.data.0.plans', 'product.id', 'product.name');
Fixtures::assert($core($scan['items']) === [['pid' => 'A-78', 'name' => 'HK', 'known' => false]], 'nested arrays and fields');
Fixtures::$responses = [[200, '[{"id":123456789012345678902,"name":"Private"}]']];
$scan = Discovery::scan($vendor, $catalogue, '', 'id', '');
Fixtures::assert($scan['items'][0]['name'] === 'PID 123456789012345678902', 'no numeric precision loss; optional name');
$start = count(Fixtures::$requests);
foreach ([$url, 'https://other.example.com/catalog.json', 'http://bwh88.net/catalog.json',
    'https://bwh88.net/products?a=add', 'https://bwh88.net/api/checkout.json', 'https://bwh88.net/buy/products',
    'https://bwh88.net/%2e%2e/cart.json', 'https://bwh88.net/logout'] as $forbidden) {
    Fixtures::assert(Discovery::scan($vendor, $forbidden)['items'] === [], 'blocked non-catalogue request');
}
Fixtures::assert(Discovery::scan($vendor, $catalogue, 'data..items')['items'] === [], 'invalid path rejected before request');
Fixtures::$addresses = ['10.1.2.3'];
Fixtures::assert(Discovery::scan($vendor, $catalogue)['items'] === [], 'private destination refused');
Fixtures::assert(count(Fixtures::$requests) === $start, 'no disallowed catalogue requests');
Fixtures::$addresses = ['8.8.8.8'];
Fixtures::$responses = [[302, '', $url], [200, '[{"id":123}]']];
Fixtures::assert(Discovery::scan($vendor, $catalogue)['items'] === [] && count(Fixtures::$requests) === $start + 1,
    'catalogue never follows redirect to cart');
foreach ([[404, '[{"id":123}]'], [200, '<html>Error</html>'], [200, '{"nested":[]}'],
    [200, '[]'], [200, str_repeat('x', 2097153)]] as $response) {
    Fixtures::$responses = [$response];
    Fixtures::assert(Discovery::scan($vendor, $catalogue)['items'] === [], 'bad or empty response');
}
Fixtures::$responses = [[200, json_encode(array_map(fn ($n) => ['id' => $n], range(1, 501)))]];
$scan = Discovery::scan($vendor, $catalogue);
Fixtures::assert(count($scan['items']) === 500 && str_contains($scan['message'], '500'), 'bounded preview');
Fixtures::assert($snapshot === $tables, 'catalogue makes no state changes');
Fixtures::$catalogue = false;
Fixtures::$parallelism = 99;
$baseProduct = $tables['products'][2];
$baseVendor = $tables['vendors'][5];
$tables['products'] = [];
foreach ([5, 5, 6, 7, 8, 9, 10, 5] as $i => $vendorId) {
    $domain = "vendor$vendorId.example.com";
    $tables['vendors'][$vendorId] = ['id' => $vendorId, 'domains' => $domain, 'retries' => 0] + $baseVendor;
    $tables['products'][$i+1] = [
        'id' => $i + 1, 'vendor_id' => $vendorId, 'vurl' => "https://$domain/products.json", 'stock' => 1, 'rule_json' => '{}',
    ] + $baseProduct;
}
Fixtures::$responses = array_fill(0, 8, [200, '{"stock":1}']);
Fixtures::$responses[1] = [503, 'busy'];
$meter=new RunMeter();
$result = Monitor::sweep(true,$meter);
$summary=$meter->snapshot();
Fixtures::assert($summary['requests']===8 && $summary['errors']===1 && count($summary['vendors'])===6,'parallel run real transfer totals');
foreach($summary['vendors'] as $shop){
    Fixtures::assert($shop['expected']===$shop['requests'] && $shop['requests']===$shop['checked'],'fibre attributed by vendor, not completion order');
    Fixtures::assert($shop['errors']===(int)($shop['id']===7),'only the second completed vendor failed');
}
Fixtures::assert(Fixtures::$peak === 4, 'parallel vendor limit capped at four');
Fixtures::assert($result['checked'] === 8 && $result['available'] === 7 && $result['unknown'] === 1, 'every row counted once, including failed vendor');
Fixtures::assert(Fixtures::$pacing >= 2 && !MockLock::$held, 'sequential pacing within one vendor and locks released');
Fixtures::$abortWave = true;
try {
    Monitor::sweep(true);
    throw new \LogicException('multi error not propagated');
} catch (\RuntimeException) {
    Fixtures::assert(!MockLock::$held, 'interrupted wave releases all product and sweep locks');
}
// Exercise scheduler boundaries including error fallback and a false positive stock signal.
Fixtures::$abortWave=false;
Fixtures::$parallelism=1;
Fixtures::$tiers=true;
$tables['vendors']=[5=>['id'=>5,'monitor'=>1,'enabled'=>1,'interval_sec'=>600,'timeout_sec'=>10,
    'adapter'=>'bwh','rule_json'=>'{}','retries'=>0,'domains'=>'bwh81.net,bwh88.net']];
$tables['products']=$tables['events']=$tables['checks']=[];
$tables['subscriptions']=[];
$offers=[];
$start=date('Y-m-d H:i:s',time()-3600);
foreach([101=>1,102=>0,103=>1,104=>0,105=>null] as $id=>$old){
    $tables['products'][$id]=['pid'=>(string)$id,'id'=>$id,'enabled'=>1,'monitor'=>1,'stock'=>$old,'vendor_id'=>5,
        'failures'=>0,'rule_json'=>'{}','buy'=>'','vurl'=>"https://bwh88.net/cart.php?a=add&pid=$id",
        'checked_at'=>$start,'last_success_at'=>$old===null?null:$start,'next_at'=>$start];
    if($id===103)continue;
    $offers[]=['product_id'=>$id,'name'=>"plan$id",'available'=>$id!==104,
        'location'=>['datacenter_id'=>'TEST_1'],'price'=>['currency'=>'USD','billing_period'=>'monthly','amount_cents'=>199],
        'specifications'=>['storage_gb'=>40,'ram_mb'=>2048,'vcpu_count'=>2,'transfer_gb_per_month'=>500,'port_speed_mbps'=>1000],
        'cart_url'=>"https://bandwagonhost.com/cart.php?a=add&pid=$id&billingcycle=monthly&configoption%5B31%5D=127"];
}
Fixtures::$proof=[101=>$start,102=>$start,103=>$start,104=>$start];
$feed=[200,json_encode(['schema_version'=>1,'offers'=>$offers])];
$prior=count(Fixtures::$requests);
$remaining=static function()use($yes,$no){
    return str_ends_with(end(Fixtures::$requests),'pid=105')?$yes[1]:$no[1];
};
Fixtures::$responses=[$yes,$no,[200,$remaining],$feed,[200,$remaining],[200,$remaining]];
$meter=new RunMeter();
$out=Monitor::sweep(false,$meter);
$s=$meter->snapshot();
Fixtures::assert(array_slice(Fixtures::$requests,$prior,3)===[$tables['products'][102]['vurl'],
    $tables['products'][102]['vurl'],$tables['products'][104]['vurl']]
    && str_ends_with(Fixtures::$requests[$prior+3],'/order/catalog.json'),'patrol and confirmation precede any directory');
Fixtures::assert($s['requests']===6 && $s['catalog_requests']===1 && $s['cart_requests']===5,'catalog and cart actual attempts');
Fixtures::assert($s['saved']===0 && $s['screened']===1 && $s['cart_products']===4 && $s['confirmations']===1,'conservative estimate and second check');
Fixtures::assert($s['watch_total']===2 && $s['watch_done']===1,'failed confirmation is not a completed patrol');
Fixtures::assert($s['unknown']===1 && $s['checked']===5 && $s['errors']===0,'semantic failure is not a transport error');
Fixtures::assert($out['screened']===1&&$out['cart_products']===4&&$out['catalog_requests']===1,'screen and confirm');
Fixtures::assert($out['direct']===2&&$out['changed']===0&&$out['missing']===1&&$out['unconfirmed']===1,'only available and unknown products use feed');
Fixtures::assert(count(Fixtures::$requests)===$prior+6&&count($tables['checks'])===5,'one feed, four carts, one restock repeat');
Fixtures::assert($tables['products'][102]['stock']===0&&$tables['products'][102]['failures']===1,'conflicting repeat does not set available');
Fixtures::assert($tables['products'][103]['stock']===0&&$tables['products'][105]['stock']===1,'absent and first reading from cart');
Fixtures::assert(count($tables['events'])===1&&$tables['events'][0]['product_id']===103,'no event from catalogue');
Fixtures::assert(!Monitor::sweep()['checked']&&!Fixtures::$responses,'no early work');
$tables['products'][101]['next_at']=null;
Fixtures::$responses=[[503,'offline'],$no];
$out=Monitor::sweep();
Fixtures::assert($out['catalog_failed']===1&&$out['cart_products']===1&&$out['sold']===1,'feed failure goes to cart');
$tables['products'][104]['next_at']=null;
Fixtures::$responses=[[200,static function()use($feed){FixtureDB::$tables['products'][104]['pid']='999';return $feed[1];}]];
$out=Monitor::sweep();
Fixtures::assert($out['skipped']===1&&!$out['checked']&&!MockLock::$held,'concurrent edit invalidates cached match');
$tables['products']=[101=>$tables['products'][101]];
$tables['vendors'][5]['retries']=1;
Fixtures::$responses=[[0,''],[302,'','https://bwh88.net/cart.php?a=confproduct&i=0'],$no];
$meter=new RunMeter();
Monitor::sweep(true,$meter);
$m=$meter->snapshot();
Fixtures::assert($m['requests']===3 && $m['retries']===1 && $m['redirects']===1 && $m['errors']===1,'timeout then retry then valid redirect');
Fixtures::$responses=[[302,'','https://other.example.com/cart.php?a=add&pid=101']];
$meter=new RunMeter();
Monitor::sweep(true,$meter);
$m=$meter->snapshot();
Fixtures::assert($m['requests']===1 && $m['redirects']===0 && $m['unknown']===1,'forbidden hop never made');
$fixture=(object)['status'=>'success','finished_at'=>date('Y-m-d H:i:s'),'metrics'=>json_encode(['vendors'=>[[
    'id'=>5,'transport'=>['bwh88.net main E28:tls'=>['n'=>4],'bwh88.net main HTTP200'=>['n'=>5],'bwh81.net retry HTTP200'=>['n'=>5]]
]]])];
$meter=new RunMeter();
$meter->learn([$fixture],time()+905);
Fixtures::assert(!$meter->prefer81(5),'preference expires');
$meter->learn([$fixture],time());
Fixtures::assert($meter->prefer81(5)&&!$meter->prefer81(6),'scoped fallback');
$tables['products'][101]['stock']=0;
$tables['products'][101]['next_at']=null;
// A scheduled sold-out item uses its original PID, even on a healthy alias.
Fixtures::$responses=[$no];
$out=Monitor::sweep(false,$meter);
Fixtures::assert($out['sold']===1&&$out['catalog_requests']===0&&$out['cart_products']===1&&end(Fixtures::$requests)==='https://bwh81.net/cart.php?a=add&pid=101','single sold item uses healthy alias, no directory');
Fixtures::assert(str_starts_with($tables['products'][101]['vurl'],'https://bwh88.net/'),'original URL untouched');
Fixtures::$responses=[[0,''],$no];
Monitor::sweep(true,$meter);
Fixtures::assert(!$meter->prefer81(5)&&str_starts_with(end(Fixtures::$requests),'https://bwh88.net/'),'error restores original route');
Fixtures::$addresses=['127.0.0.1'];
$meter=new RunMeter();
Monitor::sweep(true,$meter);
$m=$meter->snapshot();
Fixtures::assert($m['requests']===0 && $m['avg_ms']===null && $m['checked']===1,'no transfer means no HTTP or fake zero latency');

// Only definitive evidence at the original BWH cart can retire a promotion.
// Preview mode must never write a new stock value, retry time, check or event.
Fixtures::$addresses=['8.8.8.8'];
$tables['vendors'][5]['retries']=0;
$tables['products'][101]['stock']=1;
$hidden=static fn(string $pid)=>[200,str_replace('</form>','<input type="hidden" name="pid" value="'.$pid.'"></form>',$yes[1])];
$before=$tables;
foreach([
    [[404,''],0],[[410,'Gone'],0],
    [[302,'','https://bwh81.net/cart.php?a=add&pid=999'],0],
    [[302,'','https://unrelated.example.com/cart.php?a=add&pid=999'],null],
    [[403,$yes[1]],null],[[429,$no[1]],null],[[0,''],null],
    [$hidden('999'),0],[$hidden('101'),1],
] as [$response,$expected]){
    $prior=count(Fixtures::$requests);
    Fixtures::$responses=[$response];
    Fixtures::assert(Monitor::run(101,true)['stock']===$expected,'original PID evidence: HTTP '.$response[0]);
    Fixtures::assert(array_slice(Fixtures::$requests,$prior)===[$before['products'][101]['vurl']],
        'never follow a redirect to a replacement plan');
}
Fixtures::assert($tables===$before,'preview evidence does not change stored stock');

// Eleven promotional PIDs, including custom rules and a PID absent from the
// public feed. A regular interval in the future must not suppress patrol.
Fixtures::$proof=[];
$tables['products']=$tables['checks']=$tables['events']=[];
$now=time();
$watchItem=static function(int $id,int $age=90)use($now):array{
    $checked=date('Y-m-d H:i:s',$now-$age);
    return ['id'=>$id,'pid'=>(string)$id,'vendor_id'=>5,
        'monitor'=>1,'enabled'=>1,'stock'=>0,'failures'=>0,'buy'=>'','rule_json'=>'{}',
        'vurl'=>"https://bwh88.net/cart.php?a=add&pid=$id",'checked_at'=>$checked,
        'last_success_at'=>$checked,'next_at'=>date('Y-m-d H:i:s',$now-$age+600)];
};
foreach(range(111,101) as $id)$tables['products'][$id]=$watchItem($id);
$tables['products'][103]=['rule_json'=>'{"custom":true}']+$watchItem(103,300);
$tables['products'][107]=$watchItem(107,180);
$tables['products'][109]=$watchItem(109,180);
$tables['products'][112]=['stock'=>1]+$watchItem(112);
$tables['products'][113]=['stock'=>null]+$watchItem(113);
$before=$tables['products'];
$prior=count(Fixtures::$requests);
// The oldest promotion restocks. Budget expires during its second check.
Fixtures::$responses=[$yes,[200,static function()use($yes){
    Fixtures::$clockOffsetNs+=46_000_000_000;
    return $yes[1];
}]];
$meter=new RunMeter();
$out=Monitor::sweep(false,$meter);
$m=$meter->snapshot();
$cart=$before[103]['vurl'];
Fixtures::assert(array_slice(Fixtures::$requests,$prior)===[$cart,$cart]
    && $m['confirmations']===1 && !$m['catalog_requests'],'double-check the oldest sold-out PID directly');
Fixtures::assert($m['watch_total']===11 && $m['watch_done']===1 && $m['vendors'][0]['watch_total']===11
    && $m['vendors'][0]['watch_done']===1,'promotion patrol counts all sold-out plans and confirmed results only');
Fixtures::assert($m['checked']===1 && $m['expected']===1 && $m['deferred']===10 && !$m['skipped']
    && !$m['unknown'] && !$out['skipped'] && $m['vendors'][0]['deferred']===10,'deferred work is not failed or skipped');
Fixtures::assert($tables['products'][103]['stock']===1 && array_column($tables['checks'],'product_id')===[103]
    && array_column($tables['events'],'product_id')===[103],'only a confirmed cart creates a restock event');
unset($before[103]);
Fixtures::assert(array_diff_key($tables['products'],[103=>true])===$before && !MockLock::$held,
    'deferred and non-due ordinary items stay untouched and all locks are released');

// A new meter has a fresh budget. Check time wins over ID, then ties use
// ascending ID. The available plan and the unknown plan are not yet due.
$prior=count(Fixtures::$requests);
$order=[107,109,101,102,104,105,106,108,110,111];
$urls=array_map(static fn(int $id)=>$before[$id]['vurl'],$order);
Fixtures::$responses=array_fill(0,count($order),$no);
$meter=new RunMeter();
Monitor::sweep(false,$meter);
$m=$meter->snapshot();
Fixtures::assert(array_slice(Fixtures::$requests,$prior)===$urls && $m['checked']===10 && $m['expected']===10
    && $m['watch_done']===10 && !$m['deferred'] && !$m['catalog_requests']
    && array_column($tables['checks'],'product_id')===[103,...$order],'oldest first, ties by ID, no fixed batch limit');

// A blocked page is not a confirmed patrol. A failed PID waits for backoff
// without touching its last known stock or being counted as budget deferral.
$tables['products']=[106=>$watchItem(106)];
Fixtures::$responses=[[429,'Too Many Requests']];
$meter=new RunMeter();
Monitor::sweep(false,$meter);
$m=$meter->snapshot();
Fixtures::assert($m['unknown']===1 && !$m['watch_done'] && $tables['products'][106]['stock']===0
    && $tables['products'][106]['failures']===1,'transient error preserves last trusted stock');
$before=$tables;
$prior=count(Fixtures::$requests);
$meter=new RunMeter();
Monitor::sweep(false,$meter);
$m=$meter->snapshot();
Fixtures::assert(count(Fixtures::$requests)===$prior && $tables===$before && !$m['expected']
    && !$m['deferred'] && !$m['watch_done'],'scheduled patrol honors error backoff');

// Simulate successive one-minute launches: the first 11 requests must be
// current sold-out products, even if a slow directory offers no evidence.
Fixtures::$budget='eco';
$tables['products']=$tables['checks']=$tables['events']=[];
foreach(range(1,62) as $id){
    $tables['products'][$id]=['stock'=>(int)($id>11)]+$watchItem($id,$id>11?3600+$id:5);
}
$slow=static fn(array $r,int $ms)=>[$r[0],static function()use($r,$ms){
    Fixtures::$clockOffsetNs+=$ms*1_000_000;
    return $r[1];
}];
$waiting=range(62,12);
for($round=0;$round<10 && $waiting;$round++){
    $prior=count(Fixtures::$requests);
    Fixtures::$responses=[...array_fill(0,11,$slow($no,2000)),$slow([200,'{}'],4800),
        ...array_fill(0,count($waiting),$slow($yes,600))];
    $meter=new RunMeter();
    Monitor::sweep(false,$meter);
    $m=$meter->snapshot();
    $sent=array_slice(Fixtures::$requests,$prior);
    Fixtures::assert($m['watch_done']===11 && $m['watch_total']===11 && !$m['unknown']
        && str_ends_with($sent[11],'/order/catalog.json'),'all patrols before slow feed');
    $done=$m['checked']-11;
    Fixtures::assert($done>0 && $m['deferred']===count($waiting)-$done && $meter->elapsed()<50000,
        'bounded catch-up and honest deferral');
    $ids=array_splice($waiting,0,$done);
    Fixtures::assert(array_slice($sent,12)===array_map(static fn($id)=>$tables['products'][$id]['vurl'],$ids),
        'oldest overdue ordinary plans first across minutes');
    Fixtures::$clockOffsetNs+=(60000-$meter->elapsed())*1_000_000;
}
Fixtures::assert(!$waiting && !$tables['events'] && !MockLock::$held,'mixed 62-plan backlog drained without stock flips');

// A pressure spike after one result cannot turn unstarted work into a
// negative check, not even a directory lookup or reserved catch-up slot.
$tables['products']=[1=>$watchItem(1,200),2=>$watchItem(2),3=>['stock'=>1]+$watchItem(3,4000)];
$before=$tables['products'];
$prior=count(Fixtures::$requests);
Fixtures::$responses=[[200,static function()use($no){Fixtures::$avail=210000;return $no[1];}]];
$meter=new RunMeter();
Monitor::sweep(false,$meter);
$m=$meter->snapshot();
Fixtures::assert($m['watch_done']===1 && $m['deferred']===2 && $m['requests']===1
    && $before[2]===$tables['products'][2] && $before[3]===$tables['products'][3],
    'pressure cuts new work only; old timestamps intact');
Fixtures::$avail=330000;
Fixtures::$budget=false;
// A partial round with proven recoveries can guide a single early retry
// of a timed-out cart. Never short-circuit HTTP or repeated error backoff.
$routes=['bwh88.net main E28:tls'=>['n'=>6],'bwh88.net main E28:body'=>['n'=>1],
    'bwh88.net main HTTP200'=>['n'=>3],'bwh81.net retry HTTP200'=>['n'=>6]];
$learn=static function(array $trace):RunMeter{
    $meter=new RunMeter();
    $meter->learn([(object)['status'=>'partial','finished_at'=>date('Y-m-d H:i:s'),
        'metrics'=>json_encode(['vendors'=>[['id'=>5,'transport'=>$trace,'unknown'=>1,'checked'=>10]]])]],time());
    return $meter;
};
Fixtures::assert(!$learn($routes+['bwh88.net main HTTP429'=>['n'=>1]])->prefer81(5)
    && !$learn($routes+['bwh81.net retry E28:tls'=>['n'=>1]])->prefer81(5),'never learn around throttling or broken alternate');
$tables['vendors'][5]['retries']=1;
$tables['products']=[
    1=>['failures'=>1,'reason'=>'网络错误 28']+$watchItem(1),
    2=>['failures'=>1,'reason'=>'HTTP 429']+$watchItem(2),
    3=>['failures'=>2,'reason'=>'网络错误 28']+$watchItem(3),
    4=>['failures'=>1,'reason'=>'网络错误 28']+$watchItem(4,12),
    5=>['failures'=>1,'reason'=>'网络错误 28','vurl'=>'https://bwh88.net/cart.php?a=add&pid=5&foo=1']+$watchItem(5)
];
$prior=count(Fixtures::$requests);
$meter=$learn($routes);
Fixtures::$responses=[$no];
Monitor::sweep(false,$meter);
Fixtures::assert(array_slice(Fixtures::$requests,$prior)===['https://bwh81.net/cart.php?a=add&pid=1']
    && $tables['products'][1]['failures']===0,'only the first eligible timeout gets a new route');
$tables['products']=[1=>$watchItem(1),2=>$watchItem(2),3=>$watchItem(3)];
$meter=new RunMeter();
$meter->learn([],time());
$prior=count(Fixtures::$requests);
Fixtures::$responses=[[0,''],$no,[0,''],$no,$no];
Monitor::sweep(false,$meter);
Fixtures::assert(count(Fixtures::$requests)===$prior+5
    && end(Fixtures::$requests)==='https://bwh81.net/cart.php?a=add&pid=3'
    && $meter->snapshot()['watch_done']===3,'two recovered transport failures switch remaining carts within a round');
echo 'monitor-state OK / ' . Fixtures::$count . " assertions / network=0 / writes=in-memory / notifications=0\n";
