<?php

declare(strict_types=1);

namespace App;

// Isolated CLI only. No Laravel bootstrap, DB driver, real secrets, DNS, files,
// SMTP transport or cURL requests. Production code is exercised with RAM doubles.
if (PHP_SAPI !== 'cli' || class_exists(Alerts::class, false) || class_exists('Illuminate\Support\Facades\DB', false)) {
    exit(2);
}

final class Fixture
{
    public static int $n = 0, $touches = 0, $dns = 0, $attempts = 0;
    public static string $marker = '', $db = 'test_production_db', $reply = 'ok';
    public static array $bodies = [], $targets = [], $keys = [], $profile = [];
    public static array $config = [
        'app.env' => 'production', 'app.alerts_enabled' => true, 'app.url' => 'https://unit.example.com',
        'database.production_database' => 'test_production_db',
        'database.connections.mysql.database' => 'test_production_db',
        'mail.mailers.inventory_smtp.transport' => 'smtp', 'mail.mailers.inventory_smtp.scheme' => 'smtps',
    ];
    public static function check(bool $ok, string $label): void
    {
        if (!$ok) {
            throw new \LogicException($label);
        }
        ++self::$n;
    }
}

function config(string $key, mixed $default = null): mixed { return Fixture::$config[$key] ?? $default; }
function storage_path(string $s): string { return 'fixture://' . $s; }
function is_file(string $s): bool { return Fixture::$marker !== ''; }
function file_get_contents(string $s): string { return Fixture::$marker; }
function filemtime(string $s): int { return time(); }
function file_put_contents(string $s, string $value, int $flags): int
{
    Fixture::$marker = $value;
    return strlen($value);
}
function decrypt(string $value): array
{
    return match ($value) {
        'secret_fixture' => Fixture::$keys,
        'active' => Fixture::$profile,
        'quiet' => ['quiet' => '00:00-00:00'] + Fixture::$profile,
        default => ['notices' => 0],
    };
}
function gethostbynamel(string $host): array { Fixture::$dns++; return ['8.8.8.8']; }
function curl_init(string $url): object { return (object) ['host' => parse_url($url, PHP_URL_HOST)]; }
function curl_setopt_array(object $ch, array $options): bool
{
    Fixture::check(!$options[CURLOPT_FOLLOWLOCATION] && $options[CURLOPT_SSL_VERIFYPEER] && $options[CURLOPT_SSL_VERIFYHOST] === 2, 'TLS enforced');
    Fixture::check($options[CURLOPT_RESOLVE] === [$ch->host . ':443:8.8.8.8'] && $options[CURLOPT_PROXY] === '', 'public IP pinned');
    $ch->options = $options;
    return true;
}
function curl_exec(object $ch): bool
{
    Fixture::$attempts++;
    Fixture::$targets[] = $ch->host;
    $raw = $ch->options[CURLOPT_POSTFIELDS];
    $data = json_decode($raw, true);
    if (!$data) {
        parse_str($raw, $data);
    }
    Fixture::$bodies[] = $data['desp'] ?? $data['body'] ?? $data['text']['content'] ?? $data['content']['text']
        ?? $data['text'] ?? $data['content'] ?? '';
    $reply = match ($ch->host) {
        'api.telegram.org' => '{"ok":true}',
        'sc.ftqq.com', 'sctapi.ftqq.com' => '{"errno":0}',
        'api.day.app', 'www.pushplus.plus' => '{"code":200}',
        'open.feishu.cn' => '{"code":0}',
        'oapi.dingtalk.com', 'qyapi.weixin.qq.com' => '{"errcode":0}',
        'hooks.example.com' => '',
        default => throw new \LogicException('Unexpected transport'),
    };
    $ch->options[CURLOPT_WRITEFUNCTION]($ch, $reply);
    return Fixture::$reply !== 'lost';
}
function curl_getinfo(object $ch, int $key): int { return Fixture::$reply === 'limit' ? 429 : 200; }
function curl_errno(object $ch): int { return Fixture::$reply === 'lost' ? 28 : 0; }

final class MailFixture
{
    public static function mailer(string $name): self
    {
        Fixture::check($name === 'inventory_smtp', 'dedicated mailer only');
        return new self();
    }
    public function to(string $address): self { return $this; }
    public function subject(string $title): self { return $this; }
    public function raw(string $body, callable $address): self
    {
        $address($this);
        Fixture::$bodies[] = $body;
        Fixture::$targets[] = 'mail.example.com';
        Fixture::$attempts++;
        return $this;
    }
}

final class DBFixture
{
    public static array $tables = [
        'settings' => [], 'products' => [], 'vendors' => [], 'subscriptions as s' => [], 'delivery_jobs' => [],
        'events' => [], 'alert_log' => [], 'price_observations' => [], 'price_history' => [],
    ];
    private array $filters = [];
    private bool $desc = false;
    public function __construct(private string $table = '') {}
    public static function connection(): self { ++Fixture::$touches; return new self(); }
    public static function table(string $name): self
    {
        ++Fixture::$touches;
        Fixture::check(array_key_exists($name, self::$tables), 'no unapproved table');
        return new self($name);
    }
    public function getDatabaseName(): string { return Fixture::$db; }
    public function max(string $key): int
    {
        return max([0, ...array_column($this->get(), $key)]);
    }
    public function where(array|string $key, mixed ...$args): self
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $this->where($k, $v);
            }
            return $this;
        }
        $field = preg_replace('/^[su]\./', '', $key);
        $op = count($args) > 1 ? $args[0] : '=';
        $expected = end($args);
        $this->filters[] = static fn ($r) => match ($op) {
            '=' => ($r[$field] ?? null) == $expected,
            '<' => $r[$field] < $expected, '<=' => $r[$field] <= $expected,
            default => throw new \LogicException('filter'),
        };
        return $this;
    }
    public function whereIn(string $key, array $list): self
    {
        $this->filters[] = static fn ($r) => in_array($r[$key], $list, true);
        return $this;
    }
    public function whereNull(string $key): self { return $this->where($key, null); }
    public function limit(int $n): self { return $this; }
    public function orderBy(string $field): self { return $this; }
    public function orderByDesc(string $field): self { $this->desc = true; return $this; }
    public function join(mixed ...$args): self { return $this; }
    public function leftJoin(mixed ...$args): self { return $this; }
    public function select(mixed ...$args): self { return $this; }
    public function lazyById(mixed ...$args): array { return $this->get(); }
    private function matches(array $row): bool
    {
        foreach ($this->filters as $check) {
            if (!$check($row)) {
                return false;
            }
        }
        return true;
    }
    public function get(): array
    {
        $items = array_values(array_filter(self::$tables[$this->table], $this->matches(...)));
        return array_map(static fn ($row) => (object) $row, $this->desc ? array_reverse($items) : $items);
    }
    public function first(): ?object { return $this->get()[0] ?? null; }
    public function find(int $id): ?object { return $this->where('id', $id)->first(); }
    public function value(string $field): mixed { return $this->first()->{$field} ?? null; }
    public function insertOrIgnore(array $fields): int
    {
        foreach (self::$tables[$this->table] as $existing) {
            if (!array_diff_assoc(array_intersect_key($fields, array_flip(['kind','event_id','channel','user_id'])), $existing)) {
                return 0;
            }
        }
        $this->insertGetId($fields);
        return 1;
    }
    public function insertGetId(array $fields): int
    {
        $id = count(self::$tables[$this->table]) + 1;
        self::$tables[$this->table][$id] = $fields + ['id' => $id];
        return $id;
    }
    public function update(array $patch): int
    {
        $n = 0;
        foreach (self::$tables[$this->table] as $key => $existing) {
            if ($this->matches($existing)) {
                self::$tables[$this->table][$key] = $patch + $existing;
                ++$n;
            }
        }
        return $n;
    }
}

class_alias(DBFixture::class, 'Illuminate\Support\Facades\DB');
class_alias(MailFixture::class, 'Illuminate\Support\Facades\Mail');
foreach (['Monitor', 'Alerts', 'Delivery', 'DeliveryTransport', 'PriceWatch'] as $name) {
    require_once dirname(__DIR__) . '/app/' . $name . '.php';
}
$check = Fixture::check(...);
$key = str_repeat('X', 30);
Fixture::$keys = [
    'telegram_token' => '123456:' . $key, 'telegram_channel' => '@ExampleTest',
    'wecom' => $key, 'dingtalk' => $key, 'feishu' => $key,
    'dingtalk_secret' => $key, 'feishu_secret' => $key,
    'webhook' => 'https://hooks.example.com/notify', 'webhook_hosts' => 'hooks.example.com',
];
Fixture::$profile = [
    'notices' => 1, 'telegram' => '12345678', 'serverchan' => 'SCT' . $key,
    'bark' => $key, 'pushplus' => $key, 'email' => 'fixture@example.com',
];
$check(Alerts::begin() === null, 'missing preview flag defaults closed');
Fixture::$config['app.preview'] = true;
Delivery::enqueue('restock', 1, 1);
$check(Delivery::tick()['disabled'] && Alerts::begin() === null && Fixture::$touches === 0 && !Fixture::$marker, 'zero preview side effects');
$check(DeliveryTransport::send((object) [], '', [], '')[0] === 'cancelled', 'preview transport hard stop');
$inspection = DeliveryTransport::inspect(Fixture::$keys, Fixture::$profile);
$check(count($inspection) === 10 && !array_filter($inspection, fn ($item) => !$item['configured']), 'all ten channel configurations');
$check(!DeliveryTransport::inspect(['webhook' => 'https://other.example.com/', 'webhook_hosts' => 'hooks.example.com'])['webhook']['configured'], 'webhook allowlist');
$check(!str_contains(json_encode($inspection), $key) && !Fixture::$dns && !Fixture::$attempts, 'inspect has no network or credentials');
Fixture::$config['app.preview'] = false;
Fixture::$config['app.env'] = 'staging';
$check(Alerts::begin() === null && !Fixture::$touches, 'staging cannot send');
Fixture::$config['app.env'] = 'production';
Fixture::$db = 'test_staging_db';
$check(Alerts::begin() === null && Delivery::tick()['disabled'], 'wrong DB never sends');
Fixture::$db = 'test_production_db';
Fixture::$config['app.alerts_enabled'] = false;
$check(Alerts::begin() === null && Delivery::tick()['disabled'], 'master disabled');
Fixture::$config['app.alerts_enabled'] = true;

$tables =& DBFixture::$tables;
$tables['settings'] = [
    ['k' => 'channels', 'val' => json_encode(implode(',', array_keys($inspection)))],
    ['k' => 'delivery_secrets', 'val' => 'secret_fixture'],
    ['k' => 'notification_template', 'val' => json_encode("{name}\n{buy} {go} {ceping} {测评链接} {推广链接} https://other.example.com?aff=private")],
];
$flags = ['notify' => 1, 'enabled' => 1, 'visible' => 1, 'monitor' => 1];
$tables['vendors'][5] = $flags + ['id' => 5, 'name' => '测试商家', 'interval_sec' => 300, 'rule_json' => '{}', 'adapter' => 'json'];
$tables['products'][6] = $flags + [
    'id' => 6, 'vendor_id' => 5, 'stock' => 1, 'failures' => 0, 'last_success_at' => date('Y-m-d H:i:s'),
    'name' => '测试产品 https://vendor.example.com/aff.php?aff=raw', 'currency' => 'USD',
    'vurl' => 'https://feed.example.com/products/87', 'pid' => '87', 'rule_json' => '{}',
];
$vendor = (object) $tables['vendors'][5];
$before = (object) (['stock' => 0] + $tables['products'][6]);
$tables['events'][1] = ['product_id' => 6, 'id' => 1, 'stock' => 1, 'old_stock' => 0];
foreach ([1 => 'active', 2 => 'disabled', 3 => 'quiet'] as $uid => $profile) {
    $tables['subscriptions as s'][$uid] = [
        'id' => $uid, 'enabled' => 1, 'product_id' => 6, 'profile' => $profile,
        'period' => 'yearly', 'price_drop' => 1, 'threshold' => null,
    ];
}
$batch = Alerts::begin();
$check($batch->calibrating(), 'first launch muted');
$batch->restocked(2, $before, $vendor);
$check(!Fixture::$attempts && !$tables['delivery_jobs'], 'no jobs during calibration');
$batch->complete();
$batch = Alerts::begin();
$check(!$batch->calibrating(), 'initial calibration finished');
// Simulate interruption without complete().
$batch = Alerts::begin();
$check($batch->calibrating(), 'interruption requires recalibration');
$batch->complete();
$batch = Alerts::begin();
$before->last_success_at = date('Y-m-d H:i:s');
$batch->restocked(1, $before, $vendor);
$vendor->notify = 0;
$batch->restocked(2, $before, $vendor);
$vendor->notify = 1;
$before->notify = 0;
$batch->restocked(2, $before, $vendor);
$before->notify = 1;
$before->stock = null;
$batch->restocked(2, $before, $vendor);
$drop = (object) ['id' => 1, 'period' => 'yearly', 'old_amount' => '169.9900', 'amount' => '139.9900'];
$batch->priceChanged($drop, $before, $vendor);
$before->stock = 0;
$check(!Fixture::$attempts && !$tables['delivery_jobs'], 'history, muted products and unknowns skipped');
$tables['events'][2] = ['id' => 2] + $tables['events'][1];
$batch->priceChanged($drop, $before, $vendor);
$check(!$tables['delivery_jobs'], 'a lower price on restock does not create a second notification');
$batch->restocked(2, $before, $vendor);
$batch->restocked(2, $before, $vendor);
$jobs =& $tables['delivery_jobs'];
$check(Fixture::$attempts === 0 && count($jobs) === 10, 'only opted-in recipient, deduped, no inline delivery');
$check(!str_contains(json_encode($jobs), $key) && !str_contains(json_encode($jobs), 'http'), 'queue stores no credentials or links');
$check(Delivery::tick()['disabled'], 'sweep interrupted mid-run cannot dispatch');
$batch->complete();
$result = Delivery::tick();
$check($result['sent'] === 10 && Fixture::$attempts === 10 && count($tables['alert_log']) === 10, 'all distinct simulated transports acknowledged');
$check(Delivery::tick()['sent'] === 0 && Fixture::$attempts === 10, 'no replay');
foreach (Fixture::$bodies as $body) {
    $check(substr_count($body, 'https://') === 1 && str_ends_with($body, 'https://unit.example.com/go/6')
        && !preg_match('/aff|other\.|ceping|vendor\./i', $body), 'no promo URL in transport body');
}

$tables['settings'][0]['val'] = json_encode('tg');
$tables['events'][3] = ['id' => 3] + $tables['events'][1];
Delivery::enqueue('restock', 3, 6);
Fixture::$reply = 'limit';
for ($n = 1; $n <= 3; $n++) {
    $jobs[11]['next_at'] = '2000-01-01 00:00:00';
    Delivery::tick();
    $check($jobs[11]['status'] === ($n === 3 ? 'failed' : 'retry') && $jobs[11]['attempts'] === $n, 'limited attempts');
}
$tables['events'][4] = ['id' => 4] + $tables['events'][1];
Delivery::enqueue('restock', 4, 6);
Fixture::$reply = 'lost';
$check(Delivery::tick()['uncertain'] === 1 && Delivery::tick()['uncertain'] === 0, 'lost response never retried');
$tables['events'][5] = ['id' => 5] + $tables['events'][1];
Delivery::enqueue('restock', 5, 6);
$tables['subscriptions as s'][1]['enabled'] = 0;
$check(Delivery::tick()['cancelled'] === 1 && Fixture::$attempts === 14, 'disabled recipient rechecked');
$tables['subscriptions as s'][1]['enabled'] = 1;
$tables['events'][6] = ['id' => 6] + $tables['events'][1];
Delivery::enqueue('restock', 6, 6);
$jobs[14]['created_at'] = '2000-01-01 00:00:00';
$check(Delivery::tick()['expired'] === 1, 'no old messages sent');
$jobs[14]['status'] = 'sending';
$jobs[14]['updated_at'] = '2000-01-01 00:00:00';
$check(Delivery::tick()['uncertain'] === 1 && Fixture::$attempts === 14, 'abandoned claim not replayed');
$check(Alerts::quiet('22:00-08:00', '23:00') && Alerts::quiet('22:00-08:00', '06:00'), 'overnight quiet period');
$check(!Alerts::quiet('22:00-08:00', '08:00') && !Alerts::quiet('', '02:00'), 'quiet period end');
$check(Delivery::outcome('retry', 1) === ['retry', 60] && Delivery::outcome('retry', 2) === ['retry', 300], 'backoff');
$check(DeliveryTransport::receipt('tg', 200, '{"ok":false,"error_code":429}')[0] === 'retry', 'explicit throttling');
$check(DeliveryTransport::receipt('ft', 200, '{"code":0,"data":{"errno":1}}')[0] === 'failed', 'nested rejection');
$check(DeliveryTransport::receipt('wecom', 503, '')[0] === 'uncertain', 'uncertain upstream error');
$check(DeliveryTransport::receipt('bark', 0, '', 7)[0] === 'retry', 'no connection retry');

$now = date('Y-m-d H:i:s');
$previousMarker = Fixture::$marker;
Fixture::$marker = 'ready:' . (time() - 7200);
$batch = Alerts::begin();
PriceWatch::record($before, $vendor, ['yearly' => '169.9900'], $now, $batch);
PriceWatch::record($before, $vendor, ['yearly' => '169.9900'], $now, $batch);
$check(count($tables['price_observations']) === 1 && count($jobs) === 14, 'baseline and repeated price muted');
$before->stock = 1;
foreach ([0, 1] as $restock) {
    foreach ([0, 1] as $price) {
        $prefs = (object) ['restock' => $restock, 'price_drop' => $price, 'period' => 'yearly'];
        $check((bool) Delivery::recipientChannels(['tg'], $prefs, Fixture::$profile, null) === (bool) $restock
            && (bool) Delivery::recipientChannels(['tg'], $prefs, Fixture::$profile, $drop) === (bool) $price,
            'restock and price choices are independent');
    }
}
$before->checked_at = $before->last_success_at = date('Y-m-d H:i:s', time() - 1840);
$check(Monitor::stale($before, (int) $vendor->interval_sec), 'vendor freshness is shorter than the 30-minute in-stock tier');
$batch->priceChanged($drop, $before, $vendor);
$batch->priceChanged($drop, $before, $vendor, 900);
$batch->priceChanged($drop, $before, $vendor, 3600);
$failed = clone $before;
$failed->failures = 1;
$batch->priceChanged($drop, $failed, $vendor, 1800);
$late = clone $before;
$late->checked_at = $late->last_success_at = date('Y-m-d H:i:s', time() - 2000);
$batch->priceChanged($drop, $late, $vendor, 1800);
$sold = clone $before;
$sold->stock = 0;
$batch->restocked(7, $sold, $vendor);
$check(count($jobs) === 14, 'no stale, early, failed, overdue or stale restock notifications');
PriceWatch::record($before, $vendor, ['yearly' => '139.9900'], $now, $batch, 1800);
$batch->complete();
Fixture::$marker = $previousMarker;
$check(count($jobs) === 15 && $jobs[15]['kind'] === 'price' && $jobs[15]['user_id'] === 1 && $jobs[15]['event_id'] === 2, 'private price transition queue');
Fixture::$reply = 'ok';
$check(Delivery::tick()['sent'] === 1 && str_contains(end(Fixture::$bodies), '139.9900') && str_contains(end(Fixture::$bodies), '/go/6'), 'price dispatch');
$check(count($tables['price_history']) === 2 && $tables['price_observations'][2]['history_id'] === 2, 'price evidence linked');
Fixture::$config['app.preview'] = true;
$tablesBefore = $tables;
PriceWatch::record($before, $vendor, ['yearly' => '99.9900'], $now, null);
$check($jobs === $tablesBefore['delivery_jobs'] && Delivery::tick()['disabled'], 'price preview never enqueues');

echo 'alerts-offline OK / ' . Fixture::$n . " assertions / network=0 / writes=in-memory / notifications=0\n";
