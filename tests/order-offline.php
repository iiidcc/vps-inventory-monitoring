<?php
declare(strict_types=1);
namespace App;

// Exercise the actual controller with in-memory rows. No Laravel bootstrap or database.
if (PHP_SAPI !== 'cli' || class_exists(ProductOrder::class, false)) exit(2);
require dirname(__DIR__).'/app/ProductOrder.php';

function check(bool $ok, string $label): void
{
    if (!$ok) throw new \LogicException($label);
    ++$GLOBALS['checks'];
}
function abort_unless(mixed $ok, int $status, string $msg = ''): void
{
    if (!$ok) throw new \RuntimeException($msg, $status);
}
function abort_if(mixed $fail, int $status, string $msg = ''): void { abort_unless(!$fail, $status, $msg); }
function now(): string { return '2026-01-01 00:00:00'; }
function response(): OrderRequest { return new OrderRequest(); }
final class OrderRequest
{
    public function __construct(private mixed $body = null, private bool $json = true) {}
    public function getContent(): string { return json_encode($this->body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION); }
    public function isJson(): bool { return $this->json; }
    public function json(array $data): array { return $data; }
}
final class Portal
{
    public static bool $signed = true, $admin = true;
    public static function account(OrderRequest $r): ?object { return self::$signed ? (object)['name'=>'tester'] : null; }
    public static function admin(OrderRequest $r, object $u): bool { return self::$admin; }
}
final class Accounts
{
    public static bool $catalog = true;
    public static function allows(object $u, string $scope): bool { return $scope === 'catalog' && self::$catalog; }
}

final class OrderDB
{
    public static array $rows = [], $audit = [];
    public static bool $locked = false, $failAudit = false;
    public static int $chunks = 0;
    private array $clauses = [];
    public function __construct(private string $name) {}
    public static function table(string $name): self { return new self($name); }
    public function whereNull(string $key): self { $this->clauses[] = "null:$key"; return $this; }
    public function orderByDesc(string $key): self { $this->clauses[] = "desc:$key"; return $this; }
    public function orderBy(string $key): self { $this->clauses[] = "asc:$key"; return $this; }
    public function lockForUpdate(): self { self::$locked = true; return $this; }
    public static function ordered(): array
    {
        $ids = array_keys(self::$rows);
        usort($ids, static fn($a, $b) => ((self::$rows[$b] ?? PHP_INT_MIN) <=> (self::$rows[$a] ?? PHP_INT_MIN)) ?: ($a <=> $b));
        return $ids;
    }
    public function get(array $columns): array
    {
        if ($this->name !== 'products' || !$GLOBALS['tx'] || !self::$locked || $columns !== ['id','sort']
            || $this->clauses !== ['null:deleted_at','desc:sort','asc:id']) throw new \LogicException('unlocked/incomplete read');
        return array_map(static fn($id) => (object)['id'=>$id, 'sort'=>self::$rows[$id]], self::ordered());
    }
    public static function transaction(\Closure $work, int $attempts): array
    {
        $snapshot = [self::$rows, self::$audit];
        $GLOBALS['tx'] = true;
        try { return $work(); }
        catch (\Throwable $e) { [self::$rows, self::$audit] = $snapshot; throw $e; }
        finally { $GLOBALS['tx'] = self::$locked = false; }
    }
    public static function update(string $sql, array $params): int
    {
        if (!self::$locked || !$GLOBALS['tx'] || !preg_match('/^UPDATE products SET sort = CASE id( WHEN \? THEN \?)+ END WHERE deleted_at IS NULL AND id IN \([?,]+\)$/D', $sql)
            || substr_count($sql, '?') !== count($params)) throw new \LogicException('unexpected update');
        $n = intdiv(count($params), 3);
        ++self::$chunks;
        for ($i = 0; $i < $n; ++$i) {
            $id = $params[2*$i];
            $weight = $params[2*$i+1];
            if ($id !== $params[2*$n+$i] || !array_key_exists($id, self::$rows) || self::$rows[$id] === $weight
                || ($weight !== null && (!is_int($weight) || abs($weight) >= 2147483647))) throw new \LogicException('invalid change');
            self::$rows[$id] = $weight;
        }
        return $n;
    }
    public function insert(array $entry): void
    {
        if ($this->name !== 'audit' || !$GLOBALS['tx'] || !self::$locked || $entry['actor'] !== 'tester'
            || $entry['action'] !== 'product_order') throw new \LogicException('invalid audit');
        if (self::$failAudit) throw new \RuntimeException('rollback', 500);
        self::$audit[] = $entry;
    }
}
class_alias(OrderRequest::class, 'Illuminate\Http\Request');
class_alias(OrderDB::class, 'Illuminate\Support\Facades\DB');
function save(mixed $ids, mixed $original = null, bool $json = true): array
{
    $original ??= OrderDB::ordered();
    return (new ProductOrder())->save(new OrderRequest(compact('original', 'ids'), $json));
}
function rejected(int $status, mixed $ids, mixed $original = null, bool $json = true): void
{
    $before = [OrderDB::$rows, OrderDB::$audit];
    try { save($ids, $original, $json); }
    catch (\RuntimeException $e) {
        check($e->getCode() === $status && $before === [OrderDB::$rows, OrderDB::$audit], 'wrong refusal or partial update');
        return;
    }
    throw new \LogicException('invalid request accepted');
}

$checks = 0;
OrderDB::$rows = [1=>100, 2=>80, 3=>10, 4=>0, 5=>-10, 6=>null];
Portal::$signed = false;
rejected(401, [2,1]);
Portal::$signed = true;
Portal::$admin = false;
rejected(403, [2,1]);
Portal::$admin = true;
Accounts::$catalog = false;
rejected(403, [2,1]);
Accounts::$catalog = true;
rejected(415, [2,1], null, false);
foreach ([null, [], [1], [1,1], ['2',1], [2.0,1], [false,1], [[2],1], [2,0], [-1,2], [7,2],
    [9007199254740992,1], (object)[2,1]] as $bad) rejected(422, $bad);
rejected(422, [2,1], [1,1,2]);
rejected(409, [2,1], [1,2,3]);
rejected(409, [2,1], [2,1,3,4,5,6]);
OrderDB::$failAudit = true;
rejected(500, [4,2]);
OrderDB::$failAudit = false;
$saved = save([4,2]);
check($saved['ok'] && $saved['order'] === [1,4,3,2,5,6] && $saved['order'] === OrderDB::ordered(), 'filtered slots');
check(OrderDB::$rows === [1=>100, 2=>0, 3=>10, 4=>80, 5=>-10, 6=>null], 'unmoved weights');
check(is_object($saved['weights']) && count(OrderDB::$audit) === 1, 'object response + audit');
save([4,2]);
check(count(OrderDB::$audit) === 1, 'no writes on no-op');
rejected(409, [2,4], [1,2,3,4,5,6]);
OrderDB::$rows = array_fill(1, 5, 0);
save([5,1]);
check(OrderDB::$rows === [1=>-1, 2=>0, 3=>0, 4=>0, 5=>1], 'ties with fixed anchors');
OrderDB::$rows = [1=>2147483647,2=>2147483646,3=>-2147483646,4=>-2147483648,5=>null,6=>null];
check(save([6,5,4,3,2,1])['order'] === OrderDB::ordered(), 'signed extremes and null suffix');
OrderDB::$rows = array_fill(1, 503, 0);
OrderDB::$chunks = 0;
$reversed = range(503,1);
save($reversed);
check(OrderDB::$chunks === 3 && OrderDB::ordered() === $reversed, 'bounded multi-batch update');

mt_srand(7301);
for ($trial = 0; $trial < 400; ++$trial) {
    $n = mt_rand(2, 40);
    OrderDB::$rows = [];
    $values = [null, null, -2147483646, -3, -1, 0, 0, 0, 1, 2, 2147483646];
    for ($id = 1; $id <= $n; ++$id) OrderDB::$rows[$id] = $values[array_rand($values)];
    $current = OrderDB::ordered();
    $slots = (array)array_rand($current, mt_rand(2, $n));
    $ids = array_map(static fn($i) => $current[$i], $slots);
    shuffle($ids);
    $expected = $current;
    foreach ($slots as $i=>$slot) $expected[$slot] = $ids[$i];
    $result = save($ids, $current);
    check($result['order'] === $expected && OrderDB::ordered() === $expected
        && (array)$result['weights'] == OrderDB::$rows, 'SQL order round-trip #'.$trial);
}
echo "order-offline OK / $checks assertions / database=mock / network=0\n";
