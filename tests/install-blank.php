<?php
declare(strict_types=1);

// Opt-in integration smoke. Never fall back to a TCP connection, application
// config or the machine's default MySQL socket. Use a disposable project copy.
if (PHP_SAPI !== 'cli') exit(2);
if (($argv[1] ?? '') !== '--isolated') {
    echo "SKIP: requires a dedicated MySQL socket and --isolated\n";
    exit(0);
}

use App\Installer;
use App\InstallerError;
use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
$root = dirname(__DIR__);
$phase = 'preflight';
function assertBlank(bool $value): void {
    if (!$value) throw new RuntimeException();
}
try {
    require $root.'/vendor/autoload.php';
    foreach (['InstallerError','PasswordPolicy','GuestRules','Installer'] as $class) {
        require_once $root.'/app/'.$class.'.php';
    }
    $raw = stream_get_contents(STDIN, 8192);
    $v = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    assertBlank(is_array($v) && ($v['db_host'] ?? '') === 'localhost'
        && preg_match('/(?:install|lab|test)/i', $v['db_name'] ?? '') === 1
        && is_string($v['socket'] ?? null) && !file_exists($root.'/.env')
        && !in_array($v['socket'], ['/tmp/mysql.sock','/var/run/mysqld/mysqld.sock','/run/mysqld/mysqld.sock','/var/lib/mysql/mysql.sock'], true));
    $v['db_port'] = (string)($v['db_port'] ?? 3306);
    $v['repeat'] = $v['password'];
    $v['confirm'] = 'yes';
    $installer = new Installer($root, $v['socket']);
    foreach (['check','install'] as $phase) {
        $installer->run(['action'=>$phase]+$v, $v['url']);
        echo "PASS: $phase\n";
    }
    $phase = 'verify published config';
    $env = Dotenv::parse(file_get_contents($root.'/.env'));
    assertBlank(is_file($root.'/storage/installed.lock') && !file_exists($root.'/storage/install.pending')
        && (fileperms($root.'/.env') & 0077) === 0
        && $env['DB_DATABASE'] === $v['db_name'] && $env['ALERTS_ENABLED'] === 'false'
        && $env['DB_PASSWORD'] === $v['db_pass'] && $env['APP_NAME'] === $v['site']);
    $key = base64_decode(substr($env['APP_KEY'], 7), true);
    $crypt = new Encrypter($key, 'AES-256-CBC');
    $phase = 'verify database';
    $db = new PDO('mysql:unix_socket='.$v['socket'].';dbname='.$v['db_name'].';charset=utf8mb4', $v['db_user'], $v['db_pass']);
    assertBlank($db->query('SELECT @@socket')->fetchColumn() === $v['socket']);
    $rows = $db->query('SELECT name, role, password, profile FROM users')->fetchAll(PDO::FETCH_ASSOC);
    assertBlank(count($rows) === 1 && $rows[0]['name'] === $v['admin'] && $rows[0]['role'] === 'admin'
        && password_verify($v['password'], $rows[0]['password']) && $crypt->decrypt($rows[0]['profile']) === []
        && (int)$db->query('SELECT COUNT(*) FROM guest_controls WHERE enabled=0')->fetchColumn() === 1
        && json_decode($db->query("SELECT val FROM settings WHERE k='title'")->fetchColumn()) === $v['site']);
    $count = $db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn();
    echo "PASS: $count tables; site, owner, password, encrypted profile, notification defaults and private config\n";
    $phase = 'block reinstallation';
    try {
        $installer->run(['action'=>'install']+$v, $v['url']);
        throw new RuntimeException();
    } catch (InstallerError $e) {
        assertBlank(str_contains($e->getMessage(), '重复安装'));
    }
    echo "PASS: reinstall blocked\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: '.$phase.'; '.($e instanceof InstallerError ? $e->getMessage() : get_class($e))."\n");
    exit(1);
}
