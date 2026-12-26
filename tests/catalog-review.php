<?php
declare(strict_types=1);

// CLI-only fixture. No Laravel bootstrap, database connection, or transport.
namespace App;

if (PHP_SAPI !== 'cli' || class_exists(DiscoverySchedule::class, false)) {
    exit(2);
}
require __DIR__.'/../app/CatalogReview.php';
require __DIR__.'/../app/DiscoverySchedule.php';

final class FixtureTables
{
    public static array $rows = [];
    public static function transaction(callable $fn): mixed { return $fn(); }
    public static function table(string $name): self { return new self($name); }
    private array $tests = [];
    private function __construct(private string $name) {}
    public function orderBy(string $k): self { return $this; }
    public function lockForUpdate(): self { return $this; }
    public function where(string $k, mixed $v): self
    {
        $this->tests[] = static fn($row)=>($row->$k ?? null)===$v;
        return $this;
    }
    public function whereNull(string $k): self { return $this->where($k, null); }
    public function whereIn(string $k, array $v): self
    {
        $this->tests[] = static fn($row)=>in_array($row->$k, $v, true);
        return $this;
    }
    public function get(): array
    {
        $out = [];
        foreach (self::$rows[$this->name] as $row) {
            foreach ($this->tests as $test) {
                if (!$test($row)) {
                    continue 2;
                }
            }
            $out[] = clone $row;
        }
        return $out;
    }
    public function first(): ?object { return $this->get()[0] ?? null; }
    public function value(string $field): mixed { return $this->first()->$field ?? null; }
    public function pluck(string $field): array { return array_column($this->get(), $field); }
    public function find(int $id): ?object { return $this->where('id', $id)->first(); }
    public function update(array $changes): int
    {
        $n = 0;
        foreach (self::$rows[$this->name] as $row) {
            foreach ($this->tests as $test) {
                if (!$test($row)) {
                    continue 2;
                }
            }
            foreach ($changes as $key=>$val) {
                $row->$key = $val;
            }
            $n++;
        }
        return $n;
    }
    public function updateOrInsert(array $keys, array $changes): void
    {
        self::$rows['settings'][$keys['k']] = (object)($keys+$changes);
    }
}
class_alias(FixtureTables::class, 'Illuminate\Support\Facades\DB');

final class Portal
{
    public static array $s = ['monitor_enabled'=>1, 'tier_enabled'=>0, 'tier_sync_min'=>60, 'tier_discovery_min'=>180];
    public static function settings(): array { return self::$s; }
}
final class CatalogImport
{
    public static function version(object $v, object $s): string { return $s->revision.'|'.$s->checked_at.'|'.$s->items; }
    public static function present(object $v, array $items): array { return $items; }
}
final class Monitor
{
    public static function target(string $url): string { return 'example.org'; }
}
final class Discovery
{
    public static int $calls = 0, $now = 1800000000;
    public static mixed $hook = null;
    public static array $feed = [
        ['pid'=>'9','known'=>true,'draft'=>['cpu'=>'2核','ram'=>'2GB','monthly'=>'$4.99/月','yearly'=>'$36.99/年','flow'=>'1TB','bandwidth'=>'1.5Gbps']],
        ['pid'=>'22','known'=>false,'draft'=>['cpu'=>'8核']],
    ];
    public static function cataloguePath(string $url): bool { return true; }
    public static function scan(): array
    {
        self::$calls++;
        if (self::$hook) {
            (self::$hook)();
        }
        return ['items'=>self::$feed, 'message'=>'ready'];
    }
}
function time(): int { return Discovery::$now; }
function verify(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new \LogicException($reason);
    }
    $GLOBALS['checks']++;
}

$checks = 0;
$v = (object)['id'=>2, 'adapter'=>'json', 'enabled'=>1, 'domains'=>'example.org'];
$s = (object)['vendor_id'=>2, 'url'=>'https://example.org/offers.json', 'path'=>'offers',
    'id_field'=>'id','name_field'=>'name','enabled'=>0,'items'=>'[]','message'=>'','checked_at'=>null,
    'revision'=>3,'next_at'=>null];
$p = (object)['vendor_id'=>2,'id'=>1,'pid'=>'9','deleted_at'=>null,'cpu'=>'2 核','ram'=>'2048MB',
    'flow'=>'1000GB','bandwidth'=>'1500Mbps','monthly'=>'4.9900','yearly'=>'29.99'];
$before = clone $p;
FixtureTables::$rows = ['products'=>[$p], 'discovery_sources'=>[$s], 'vendors'=>[$v], 'settings'=>[]];
$summary = CatalogReview::compare(Discovery::$feed, [$p]);
verify($summary['matched']===1 && $summary['different']===1 && str_contains($summary['message'],'PID 9（年付）'), 'equivalent units; price discrepancy');
verify(CatalogReview::compare([],[$p])['different']===0, 'absent offer is not a price change');
verify(DiscoverySchedule::tick()['checked']===0 && !FixtureTables::$rows['settings'], 'opt-in only');
$s->enabled = 1;
$v->enabled = 0;
verify(!DiscoverySchedule::tick()['checked'], 'vendor disabled');
$v->enabled = 1;
Portal::$s['monitor_enabled'] = 0;
verify(!DiscoverySchedule::tick()['checked'], 'global pause');
Portal::$s['monitor_enabled'] = 1;
Discovery::$hook = static function () {
    Discovery::$hook = null;
    verify(DiscoverySchedule::tick()['checked']===0, 'concurrent poll discarded');
};
$first = DiscoverySchedule::tick();
verify($first['checked']===1 && $first['new']===1 && $first['reviewed']===1 && $first['differences']===1 && Discovery::$calls===1, 'one GET for two clocks, regardless of inventory tier switch');
$shown = DiscoverySchedule::all()[0];
verify(str_contains($shown['review'],'PID 9') && str_contains($shown['message'],$shown['review']), 'review visible');
verify(strtotime($s->next_at)===time()+3600 && $s->revision===4, 'first reservation committed');
Discovery::$now += 3599;
verify(DiscoverySchedule::tick()['checked']===0, 'not due');
Discovery::$now++;
Discovery::$feed[0]['draft']['monthly']='$7.99/月';
$second = DiscoverySchedule::tick();
verify($second['reviewed']===1 && $second['new']===0 && Discovery::$calls===2, 'review clock only');
verify(DiscoverySchedule::all()[0]['version']===$shown['version'] && str_contains(DiscoverySchedule::all()[0]['review'],'月付'), 'review preserves candidate version and signals changed field');
Portal::$s['tier_discovery_min']=60;
Portal::$s['tier_sync_min']=240;
verify(DiscoverySchedule::tick()['new']===1 && $s->revision===5 && Discovery::$calls===3, 'shorter discovery interval applies now');
$ver = DiscoverySchedule::all()[0]['version'];
Discovery::$now+=3600;
verify(DiscoverySchedule::tick()['checked']===1 && DiscoverySchedule::all()[0]['version']===$ver, 'unchanged discovery keeps selection valid');
Discovery::$now+=3600;
Discovery::$hook=static function () { throw new \RuntimeException('anonymous source offline'); };
verify(DiscoverySchedule::tick()['failed']===1 && DiscoverySchedule::all()[0]['version']===$ver, 'failed refresh retains last good data');
verify(!DiscoverySchedule::tick()['checked'], 'failure does not hot-loop');
Discovery::$now+=3600;
Discovery::$hook=static function () use ($s) { $s->revision++; $s->enabled=0; };
verify(DiscoverySchedule::tick()['skipped']===1 && DiscoverySchedule::tick()['checked']===0, 'disable while fetching');
verify($p==$before && count(FixtureTables::$rows['products'])===1, 'no product mutation');
echo "catalog-review OK / $checks assertions / network=0 / writes=in-memory / notifications=0",PHP_EOL;
