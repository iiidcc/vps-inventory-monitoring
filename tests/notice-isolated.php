<?php

declare(strict_types=1);

use App\GuestSubscriptions;
use App\NoticeCenter;
use App\NoticeConfig;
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
    echo "notice-isolated SKIP: disposable MySQL socket required\n";
    exit;
}
if (!str_starts_with($socket, '/') || $socket !== ini_get('pdo_mysql.default_socket')
    || realpath($socket) !== $socket || @filetype($socket) !== 'socket') {
    fwrite(STDERR, "notice-isolated STOP: invalid isolated socket\n");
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
    $tracked = ['users', 'devices', 'logins', 'settings', 'audit', 'vendors', 'products', 'delivery_jobs', 'guest_delivery_jobs'];
    $counts = static fn () => array_map(static fn ($table) => DB::table($table)->count(), $tracked);
    $initial = $counts();
    $db->beginTransaction();
    try {
        $stage = 'temporary admin fixture';
        $name = 'notice_fixture_' . bin2hex(random_bytes(4));
        $pw = bin2hex(random_bytes(24));
        $uid = DB::table('users')->insertGetId(['name' => $name, 'role' => 'admin',
            'password' => password_hash($pw, PASSWORD_DEFAULT), 'profile' => encrypt([])]);
        $session = app('session')->driver();
        $session->start();
        $data = ['name' => $name, 'password' => $pw];
        if (($question = App\Accounts::challenge()) !== null) {
            [$a, $b] = explode(' + ', explode(' = ', $question)[0]);
            $data['answer'] = (string) ((int) $a + (int) $b);
        }
        $login = Request::create('/login', 'POST', $data);
        $login->setLaravelSession($session);
        (new Portal())->login($login);
        unset($pw, $data, $login);
        $check((int) $session->get('uid') === $uid, 'fixture login');
        $controller = new NoticeCenter();
        $request = static function (string $method, array $data = [], int $expected = 200)
            use ($controller, $session, $check, &$stage): array {
            $post = $method === 'POST';
            $op = ($data['action'] ?? 'GET') . ':' . ($data['channel'] ?? 'all');
            $stage = 'controller ' . $op;
            $r = Request::create('/api/notice-center', $method, $post ? [] : $data, [], [],
                ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => $post ? 'application/json' : ''],
                $post ? json_encode($data, JSON_THROW_ON_ERROR) : null);
            $r->setLaravelSession($session);
            $response = $post ? $controller->save($r) : $controller->index($r);
            $check($response->status() === $expected, $op . ' HTTP ' . $response->status());
            return $response->getData(true);
        };
        $initialState = $request('GET');
        $check($initialState['preview'] && !$initialState['alerts_enabled'] && !$initialState['worker_ready']
            && count($initialState['channels']) === 10, 'initial state');
        $token = str_repeat('X', 32);
        $fields = [
            'tg' => ['telegram_token' => '123456:' . $token],
            'ft' => ['site_ft' => 'SCT' . $token, 'site_ft_enabled' => '1'],
            'email' => ['smtp_host' => 'smtp.example.invalid', 'smtp_port' => '465', 'smtp_from' => 'lab@example.invalid',
                'smtp_username' => 'mailboxfixture', 'smtp_password' => 'disposable-secret', 'smtp_name' => '隔离演练'],
            'bark' => ['site_bark' => $token, 'site_bark_enabled' => '1', 'bark_hosts' => 'bark.example.invalid',
                'bark_host' => 'bark.example.invalid'],
            'pushplus' => ['site_pushplus' => $token, 'site_pushplus_enabled' => '1', 'pushplus_topic' => 'labtopic'],
            'tg_channel' => ['telegram_channel' => '@isolated_tests'],
            'wecom' => ['wecom' => $token], 'dingtalk' => ['dingtalk' => $token, 'dingtalk_secret' => $token],
            'feishu' => ['feishu' => $token, 'feishu_secret' => $token],
            'webhook' => ['webhook' => 'https://hooks.example.invalid/' . $token, 'webhook_hosts' => 'hooks.example.invalid',
                'webhook_params' => '{"source":"lab"}', 'webhook_secret' => 'disposable-signing', 'webhook_bearer' => $token],
        ];
        foreach ($fields as $code => $values) {
            $request('POST', ['action' => 'save', 'channel' => $code, 'fields' => $values, 'enabled' => true]);
        }
        $raw = DB::table('settings')->where('k', 'delivery_secrets')->value('val');
        $check(!str_contains($raw, 'disposable-secret') && decrypt($raw)['smtp_password'] === 'disposable-secret',
            'encrypted site configuration');
        $result = $request('GET');
        $check(count(array_filter($result['channels'], static fn ($c) => $c['configured'] && $c['enabled'])) === 10,
            'ten configured channels');
        $exposed = json_encode([$result, DB::table('audit')->get()], JSON_THROW_ON_ERROR);
        foreach ([$token, 'disposable-secret', 'disposable-signing', 'mailboxfixture', 'lab@example.invalid', '@isolated_tests', 'labtopic'] as $s) {
            $check(!str_contains($exposed, $s), 'redacted GET and audit');
        }
        $policy = ['quiet' => '21:00-07:00', 'attempts' => 2, 'restock' => true, 'price' => true, 'lifetime' => 15];
        $request('POST', ['action' => 'settings', 'policy' => $policy, 'templates' => ['price' => '演练 {old_price} → {price}']]);
        $check($request('GET')['policy'] === $policy, 'policy persisted');
        $before = $counts();
        foreach (array_keys(NoticeConfig::NAMES) as $code) {
            $sample = $request('POST', ['action' => 'preview', 'channel' => $code, 'kind' => 'restock']);
            $check($sample['configured'] && $sample['simulation'] && str_contains($sample['body'], '/go/1'), 'pure preview ' . $code);
        }
        $price = $request('POST', ['action' => 'preview', 'channel' => 'email', 'kind' => 'price', 'target' => 'once@example.invalid']);
        $check($price['personal_ready'] && str_contains($price['body'], '演练') && !str_contains(json_encode($price), 'once@'), 'transient target');
        $check($before === $counts() && $raw === DB::table('settings')->where('k', 'delivery_secrets')->value('val'),
            'preview did not persist or enqueue');
        $request('POST', ['action' => 'save', 'channel' => 'email', 'fields' => ['smtp_password' => '']]);
        $check(decrypt(DB::table('settings')->where('k', 'delivery_secrets')->value('val'))['smtp_password'] === 'disposable-secret',
            'blank retains');
        $request('POST', ['action' => 'save', 'channel' => 'email', 'clear' => ['smtp_password']]);
        $check(!isset(decrypt(DB::table('settings')->where('k', 'delivery_secrets')->value('val'))['smtp_password']), 'clear persisted');
        $request('POST', ['action' => 'toggle', 'channel' => 'email', 'enabled' => true], 422);
        $request('POST', ['action' => 'toggle', 'channel' => 'tg', 'enabled' => false]);
        $stage = 'non-dispatchable fixture jobs';
        $vendor = DB::table('vendors')->insertGetId(['slug' => $name, 'name' => $name, 'adapter' => 'json',
            'domains' => '[]', 'enabled' => 0, 'monitor' => 0, 'notify' => 0]);
        $product = DB::table('products')->insertGetId(['vendor_id' => $vendor, 'name' => $name, 'pid' => 'sample', 'vurl' => 'https://example.invalid/', 'buy' => 'https://example.invalid/',
            'enabled' => 0, 'monitor' => 0, 'notify' => 0]);
        // Impossible event #0, null due time and disabled fixtures; never invoke a worker.
        $ref = ['kind' => 'restock', 'channel' => 'ft', 'event_id' => 0, 'product_id' => $product, 'next_at' => null,
            'created_at' => now(), 'updated_at' => now()];
        $id = DB::table('delivery_jobs')->insertGetId($ref + ['status' => 'pending', 'user_id' => 0]);
        $gid = DB::table('guest_delivery_jobs')->insertGetId($ref + ['status' => 'failed', 'attempts' => 1,
            'subscription_id' => 0, 'revision' => 0, 'subscription_updated_at' => now()]);
        $filtered = $request('GET', ['q' => $name, 'status' => 'pending', 'channel' => 'ft', 'kind' => 'restock', 'scope' => 'public']);
        $check($filtered['total'] === 1 && $filtered['items'][0]['id'] === $id && $filtered['items'][0]['can_cancel'], 'queue filters');
        $guest = $request('GET', ['scope' => 'guest']);
        $check($guest['total'] === 1 && !$guest['items'][0]['can_retry'], 'guest lab blocks retry');
        $request('POST', ['action' => 'retry', 'queue' => 'guest', 'id' => $gid], 422);
        $request('POST', ['action' => 'cancel', 'queue' => 'member', 'id' => $id]);
        $request('POST', ['action' => 'cancel', 'queue' => 'member', 'id' => $id], 422);
        $summary = $request('GET');
        $check($summary['counts']['all'] === 2 && $summary['counts']['cancelled'] === 1 && $summary['counts']['failed'] === 1,
            'queue status totals after cancellation');
    } finally {
        $db->rollBack(0);
    }
    $check($initial === $counts() && !DB::table('settings')->where('k', 'delivery_secrets')->exists(), 'transaction rolled back');
    echo "notice-isolated OK / $count assertions / socket=verified / rollback=verified / notifications=0\n";
} catch (Throwable $e) {
    // Never print request bodies, connection strings, trace arguments, credentials or raw SQL.
    fwrite(STDERR, 'notice-isolated FAILED: ' . $stage . ' / ' . get_class($e) . ' / '
        . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
