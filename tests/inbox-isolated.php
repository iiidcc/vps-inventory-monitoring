<?php

declare(strict_types=1);

use App\GuestSubscriptions;
use App\Inbox;
use App\Records;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use App\Portal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Explicit opt-in only. Runs exclusively in the disposable install wizard clone.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
$socket = getenv('LAB_SOCKET');
if (!$socket) {
    echo "inbox-isolated SKIP: disposable MySQL socket required\n";
    exit;
}
if (!str_starts_with($socket, '/') || $socket !== ini_get('pdo_mysql.default_socket')
    || realpath($socket) !== $socket || @filetype($socket) !== 'socket') {
    fwrite(STDERR, "inbox-isolated STOP: invalid isolated socket\n");
    exit(2);
}

$stage = 'bootstrap';
$count = 0;
$check = static function (bool $ok, string $label) use (&$stage, &$count): void {
    $stage = $label;
    if (!$ok) {
        throw new RuntimeException('Check failed');
    }
    ++$count;
};

try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $check(config('app.env') === 'staging' && config('app.preview') === true && config('app.alerts_enabled') === false
        && config('database.default') === 'mysql' && config('database.staging_database') === 'install_lab_empty'
        && config('database.connections.mysql.database') === 'install_lab_empty'
        && config('database.production_database') === 'unused_test', 'disposable profile');
    config(['database.connections.mysql.unix_socket' => $socket, 'session.driver' => 'array',
        'cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array']]);
    $stage = 'socket verification';
    $db = DB::connection();
    $info = $db->selectOne('SELECT @@socket AS socket_path, DATABASE() AS db_name');
    $check($info->socket_path === $socket && $info->db_name === 'install_lab_empty'
        && $db->getDatabaseName() === 'install_lab_empty' && GuestSubscriptions::lab(), 'bound MySQL socket and database');
    $check(!DB::table('settings')->where('k', 'delivery_secrets')->exists()
        && DB::table('users')->count() === 1 && DB::table('users')->where('role', 'admin')->count() === 1
        && !DB::table('delivery_jobs')->exists() && !DB::table('guest_delivery_jobs')->exists(), 'clean installation only');
    $tracked = ['users', 'devices', 'logins', 'settings', 'audit', 'vendors', 'products', 'delivery_jobs', 'guest_delivery_jobs',
        'inbox_states', 'subscriptions', 'events', 'submissions', 'checks', 'price_observations'];
    $counts = static fn () => array_map(static fn ($table) => DB::table($table)->count(), $tracked);
    $initial = $counts();
    $db->beginTransaction();
    try {
        $stage = 'temporary user fixtures';
        $session = app('session')->driver();
        $session->start();
        $req = static function (string $path, array $fields) use ($session): Request {
            $r = Request::create($path, 'POST', $fields, [], [], ['HTTP_ACCEPT' => 'application/json']);
            $r->setLaravelSession($session);
            return $r;
        };
        $person = static function (string $role) {
            $name = 'inbox_' . bin2hex(random_bytes(8));
            $pw = bin2hex(random_bytes(24));
            $id = DB::table('users')->insertGetId(['name' => $name, 'role' => $role,
                'password' => password_hash($pw, PASSWORD_DEFAULT), 'profile' => encrypt([])]);
            return [$id, $name, $pw];
        };
        $login = static function (array $fixture) use ($req, $session, $check) {
            [$uid, $name, $pw] = $fixture;
            $session->flush();
            $data = ['name' => $name, 'password' => $pw];
            if (($question = App\Accounts::challenge()) !== null) {
                [$a, $b] = explode(' + ', explode(' = ', $question)[0]);
                $data['answer'] = (string) ((int) $a + (int) $b);
            }
            (new Portal())->login($req('/login', $data));
            $check((int) $session->get('uid') === $uid, 'fixture login');
        };
        $blocked = static function (int $status, callable $op, string $label) use ($check): void {
            try {
                $op();
            } catch (HttpExceptionInterface $e) {
                $check($e->getStatusCode() === $status, $label);
                return;
            } catch (Illuminate\Validation\ValidationException $e) {
                $check($status === 422, $label);
                return;
            }
            $check(false, $label);
        };
        $a = $person('user');
        $b = $person('user');
        $admin = $person('admin');
        $login($a);
        $vendor = DB::table('vendors')->insertGetId(['name' => '演练', 'slug' => $a[1],
            'adapter' => 'json', 'domains' => '[]', 'monitor' => 0, 'notify' => 0]);
        $pid = DB::table('products')->insertGetId(['name' => '演练套餐', 'vendor_id' => $vendor,
            'pid' => 'demo', 'vurl' => 'https://example.invalid/', 'buy' => 'https://example.invalid/', 'monitor' => 0, 'notify' => 0]);
        $event = DB::table('events')->insertGetId(['product_id' => $pid, 'created_at' => now(), 'old_stock' => 0, 'stock' => 1]);
        $stock = "stock:$event:";
        $price = ['product_id' => $pid, 'period' => 'yearly', 'currency' => 'USD', 'old_amount' => '10.00',
            'created_at' => now(), 'series_key' => str_repeat('a', 64)];
        foreach ([9, 11] as $amount) {
            DB::table('price_observations')->insert($price + ['amount' => $amount]);
        }
        foreach ([$a[0], $b[0]] as $uid) {
            DB::table('subscriptions')->insert(['user_id' => $uid, 'product_id' => $pid]);
            $review = DB::table('submissions')->insertGetId(['user_id' => $uid, 'status' => 'approved',
                'created_at' => now(), 'name' => 'review' . $uid, 'url' => 'https://example.invalid/']);
            $reviewKey[$uid] = "review:$review:approved";
            // Terminal fixture with no due date; never run any worker.
            $job[$uid] = DB::table('delivery_jobs')->insertGetId(['product_id' => $pid, 'user_id' => $uid,
                'channel' => 'tg', 'kind' => 'restock', 'status' => 'failed', 'event_id' => 0,
                'created_at' => now(), 'updated_at' => now(), 'next_at' => null]);
        }
        $read = static fn (int $id) => array_column(Inbox::items($id,
            Portal::products(false, Portal::vendors(false), Portal::settings())), 'state', 'key');
        $mark = static fn (array $keys, string $state) => (new Inbox())->mark($req('/api/inbox', compact('keys', 'state')));
        $record = static fn (array $fields) => (new Records())->screen($req('/manage/records', $fields));
        $own = 'delivery:' . $job[$a[0]] . ':failed';
        $foreign = 'delivery:' . $job[$b[0]] . ':failed';
        $rows = $read($a[0]);
        $check(count($rows) === 4 && count(array_unique($rows)) === 1 && $rows[$stock] === 'unread'
            && isset($rows[$own], $rows[$reviewKey[$a[0]]]) && !isset($rows[$foreign]) && !isset($rows[$reviewKey[$b[0]]]),
            'only own items, new and falling prices');
        $blocked(409, fn () => $mark([$stock, $foreign], 'archived'), 'atomic foreign-key rejection');
        $check($read($a[0])[$stock] === 'unread', 'rejected batch unchanged');
        foreach (['read', 'archived', 'read', 'unread'] as $state) {
            $check($mark([$stock], $state)->getData(true)['changed'] === 1 && $read($a[0])[$stock] === $state,
                'mark or restore ' . $state);
            $check($read($b[0])[$stock] === 'unread', 'other user unaffected');
        }
        $mark([$own], 'read');
        DB::table('delivery_jobs')->where('id', $job[$a[0]])->update(['status' => 'cancelled']);
        $check($read($a[0])['delivery:' . $job[$a[0]] . ':cancelled'] === 'unread', 'status change reopens item');
        $blocked(409, fn () => $mark([$own], 'read'), 'stale state key');
        DB::table('products')->where('id', $pid)->update(['visible' => 0]);
        $check(count($read($a[0])) === 1, 'unlisted product excluded');
        $blocked(409, fn () => $mark([$stock], 'read'), 'unlisted item not editable');
        $blocked(403, fn () => $record(['op' => 'policy', 'days' => 30]), 'policy owner only');
        $login($admin);
        $blocked(403, fn () => $mark([$stock], 'read'), 'admin inbox read only');
        $fresh = DB::table('checks')->insertGetId(['product_id' => $pid, 'created_at' => now()]);
        $old = DB::table('checks')->insertGetId(['product_id' => $pid, 'created_at' => now()->subDays(61)]);
        $device = DB::table('devices')->insertGetId(['user_id' => $a[0], 'client' => 'lab',
            'last_seen' => now()->subDays(61), 'created_at' => now()->subDays(62)]);
        foreach ([30, 90, 180, 365, 60] as $days) {
            $record(['op' => 'policy', 'days' => $days]);
            $check(Records::retention() === $days && DB::table('checks')->where('id', $old)->exists(), 'policy without purge');
            $check(Records::expired('checks', $days)->where('id', $old)->exists() === ($days <= 60), 'retention cutoff');
        }
        $blocked(422, fn () => $record(['op' => 'policy', 'days' => 1]), 'unsupported retention');
        $check(Records::retention() === 60, 'invalid policy did not persist');
        $remove = static fn ($source, $ids) => $record(['op' => 'remove', 'source' => $source, 'ids' => $ids, 'confirm' => 1]);
        foreach (['logins', 'audit'] as $table) {
            $blocked(422, fn () => $remove($table, [1]), 'read-only ' . $table);
        }
        $blocked(409, fn () => $remove('checks', [$old, $fresh]), 'mixed expired and current blocked');
        $check(DB::table('checks')->whereIn('id', [$old, $fresh])->count() === 2, 'mixed rollback');
        $blocked(422, fn () => $record(['op' => 'remove', 'source' => 'checks', 'ids' => [$old]]), 'confirmation required');
        $remove('checks', [$old]);
        $blocked(409, fn () => $remove('devices', [$device]), 'active devices protected regardless of age');
        $check(DB::table('devices')->where('id', $device)->exists(), 'active device retained');
        DB::table('devices')->where('id', $device)->update(['revoked'=>1]);
        $remove('devices', [$device]);
        $check(DB::table('checks')->where('id', $fresh)->exists() && !DB::table('checks')->where('id', $old)->exists()
            && !DB::table('devices')->where('id', $device)->exists(), 'expired fixtures only');
        $check(DB::table('audit')->where('actor', $admin[1])->where('action', 'records_remove')->count() === 2, 'removals audited');
    } finally {
        $db->rollBack(0);
    }
    $check($initial === $counts() && !DB::table('settings')->where('k', 'delivery_secrets')->exists(), 'transaction rolled back');
    echo "inbox-isolated OK / $count assertions / socket=verified / rollback=verified / notifications=0\n";
} catch (Throwable $e) {
    // Never print request bodies, connection strings, trace arguments, credentials or raw SQL.
    fwrite(STDERR, 'inbox-isolated FAILED: ' . $stage . ' / ' . get_class($e) . ' / '
        . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
