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

    public static function assert(bool $ok, string $detail): void
    {
        if (!$ok) {
            throw new LogicException($detail);
        }
        self::$count++;
    }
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
Fixtures::$responses=[$feed,$yes,$no,$yes,$no];
$meter=new RunMeter();
$out=Monitor::sweep(false,$meter);
$s=$meter->snapshot();
Fixtures::assert($s['requests']===5 && $s['catalog_requests']===1 && $s['cart_requests']===4,'catalog and cart actual attempts');
Fixtures::assert($s['saved']===1 && $s['screened']===2 && $s['cart_products']===3 && $s['confirmations']===1,'conservative estimate and second check');
Fixtures::assert($s['unknown']===1 && $s['checked']===5 && $s['errors']===0,'semantic failure is not a transport error');
Fixtures::assert($out['screened']===2&&$out['cart_products']===3&&$out['catalog_requests']===1,'screen and confirm');
Fixtures::assert($out['changed']===1&&$out['missing']===1&&$out['unconfirmed']===1,'no assumption for absent or new');
Fixtures::assert(count(Fixtures::$requests)===$prior+5&&count($tables['checks'])===5,'one feed, three carts, one restock repeat');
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
Fixtures::$responses=[$no];
$out=Monitor::sweep(false,$meter);
Fixtures::assert($out['sold']===1&&$out['catalog_requests']===0&&$out['cart_products']===1&&str_starts_with(end(Fixtures::$requests),'https://bwh81.net/'),'single sold direct via healthy alias');
Fixtures::assert(str_starts_with($tables['products'][101]['vurl'],'https://bwh88.net/'),'original URL untouched');
Fixtures::$responses=[[0,''],$no];
Monitor::sweep(true,$meter);
Fixtures::assert(!$meter->prefer81(5)&&str_starts_with(end(Fixtures::$requests),'https://bwh88.net/'),'error restores original route');
Fixtures::$addresses=['127.0.0.1'];
$meter=new RunMeter();
Monitor::sweep(true,$meter);
$m=$meter->snapshot();
Fixtures::assert($m['requests']===0 && $m['avg_ms']===null && $m['checked']===1,'no transfer means no HTTP or fake zero latency');
echo 'monitor-state OK / ' . Fixtures::$count . " assertions / network=0 / writes=in-memory / notifications=0\n";
