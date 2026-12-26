<?php
declare(strict_types=1);

namespace App;

use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;
use PDO;
use Throwable;

/** Fresh installations only. No Laravel bootstrap and no configured app connection. */
final class Installer
{
    private const SCHEMAS = ['schema', 'operations', 'delivery', 'discovery', 'runs', 'guests', 'guest-delivery'];

    public function __construct(private readonly string $root, private readonly ?string $testSocket = null)
    {
        if ($testSocket !== null && (PHP_SAPI !== 'cli' || !preg_match('~^/[a-zA-Z0-9._/-]+$~D', $testSocket)
            || !is_readable($testSocket) || filetype($testSocket) !== 'socket')) {
            throw new InstallerError('测试仅支持私有 UNIX socket。');
        }
    }

    public static function validate(#[\SensitiveParameter] array $input, string $origin, bool $full): array
    {
        $keys = ['db_host','db_port','db_name','db_user','db_pass'];
        if ($full) $keys = [...$keys, 'site','url','admin','password','repeat'];
        $v = [];
        foreach ($keys as $k) {
            $s = $input[$k] ?? '';
            if (!is_string($s) || $s === '' || strlen($s) > 512 || !mb_check_encoding($s, 'UTF-8')
                || preg_match('/[\x00-\x1f\x7f]/', $s)) {
                throw new InstallerError('请填写全部必填项，内容不能过长或包含控制字符。');
            }
            $v[$k] = $s;
        }
        if (!in_array($v['db_host'], ['localhost','127.0.0.1','::1'], true)) {
            throw new InstallerError('网页安装仅支持本机 MySQL：127.0.0.1、localhost 或 ::1。');
        }
        if (!preg_match('/^[1-9][0-9]{0,4}$/D', $v['db_port']) || (int)$v['db_port'] > 65535) {
            throw new InstallerError('端口应为 1 至 65535。');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $v['db_name'])
            || in_array(strtolower($v['db_name']), ['mysql','information_schema','performance_schema','sys'], true)
            || $v['db_name'] === '0') {
            throw new InstallerError('请提供独立空库，库名限 1 至 64 位英文、数字、下划线和短横线。');
        }
        if (!preg_match('/^[A-Za-z0-9_.@-]{1,32}$/D', $v['db_user'])
            || in_array(strtolower($v['db_user']), ['root','0'], true)) {
            throw new InstallerError('请使用该库专属的非 root 账号，限 32 位英文、数字或 _.@-。');
        }
        if (!$full) return $v;
        $v['url'] = strtolower(rtrim($v['url'], '/'));
        if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $v['url'])
            || !filter_var($v['url'], FILTER_VALIDATE_URL) || strtolower($origin) !== $v['url']) {
            throw new InstallerError('网站地址须为当前站点的 HTTPS 根地址，不含路径、用户信息或参数。');
        }
        if (trim($v['site']) !== $v['site'] || mb_strlen($v['site'], 'UTF-8') > 60 || strpbrk($v['site'], '<>') !== false) {
            throw new InstallerError('网站名称最多 60 字，不能有首尾空格或尖括号。');
        }
        if (!preg_match('~^[\p{L}\p{N}_.@-]{2,80}$~uD', $v['admin'])) {
            throw new InstallerError('管理员用户名为 2 至 80 位文字、数字或 _.@-。');
        }
        if (!PasswordPolicy::accepts($v['password']) || !hash_equals($v['password'], $v['repeat'])) {
            throw new InstallerError('密码至少 8 个字符、最多 72 字节，不含首尾空格，两次输入须一致。');
        }
        return $v;
    }

    /** Reject both existing installations and interrupted or externally configured ones. */
    private function assertFresh(): void
    {
        clearstatcache();
        foreach (glob($this->root.'/.env.*') ?: [] as $candidate) {
            if (basename($candidate) !== '.env.example') {
                throw new InstallerError('本目录含其他环境配置。请保留原站，另建空白站点。');
            }
        }
        foreach (['.env','bootstrap/cache/config.php','storage/installed.lock','storage/install.pending',
                  'public/storage','storage/framework/down','storage/maintenance.php'] as $file) {
            if (file_exists($this->root.'/'.$file) || is_link($this->root.'/'.$file)) {
                throw new InstallerError('已存在配置、安装锁或历史文件，不能重复安装。请核对原站状态。');
            }
        }
        foreach (['APP_KEY','APP_ENV','APP_PREVIEW','APP_URL','APP_NAME','APP_CONFIG_CACHE','ALERTS_ENABLED',
                  'DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','DB_PRODUCTION_DATABASE','DB_STAGING_DATABASE'] as $name) {
            if (isset($_SERVER[$name]) || isset($_ENV[$name]) || getenv($name) !== false) {
                throw new InstallerError('检测到外部环境配置，请为新站使用独立运行环境。');
            }
        }
    }

    private function schema(): array
    {
        $queries = [];
        foreach (self::SCHEMAS as $file) {
            $raw = @file_get_contents($this->root.'/database/'.$file.'.sql');
            if (!$raw) throw new InstallerError('数据库结构文件缺失，请检查安装包。');
            foreach (explode(';', preg_replace('/^\s*--[^\n]*/m', '', $raw)) as $sql) {
                $sql = trim($sql);
                if ($sql === '') continue;
                // A concurrent object creation must fail; never adopt a table.
                $sql = preg_replace('/^CREATE TABLE IF NOT EXISTS /', 'CREATE TABLE ', $sql);
                if (!preg_match('/^CREATE TABLE ([a-z_]+)(?:\s*\(| LIKE [a-z_]+$)/D', $sql, $m)
                    || isset($queries[$m[1]])) throw new InstallerError('建表文件格式异常，请重新核对安装包。');
                $queries[$m[1]] = $sql;
            }
        }
        return $queries;
    }

    private function connect(#[\SensitiveParameter] array $v): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $v['db_host'], $v['db_port'], $v['db_name']);
        if ($this->testSocket !== null) {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $this->testSocket, $v['db_name']);
        }
        try {
            $pdo = new PDO($dsn, $v['db_user'], $v['db_pass'], [
                PDO::ATTR_TIMEOUT=>5, PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES=>false, \Pdo\Mysql::ATTR_MULTI_STATEMENTS=>false,
                \Pdo\Mysql::ATTR_LOCAL_INFILE=>false,
            ]);
            if ($this->testSocket !== null && $pdo->query('SELECT @@socket')->fetchColumn() !== $this->testSocket) {
                throw new InstallerError('测试数据库套接字不符。');
            }
            $row = $pdo->query('SELECT DATABASE(), VERSION(), @@character_set_database, CURRENT_USER()')->fetch(PDO::FETCH_NUM);
            if (!str_starts_with($row[3], $v['db_user'].'@')) {
                throw new InstallerError('请使用本机数据库中已创建的专属账号登录。');
            }
            if ($row[0] !== $v['db_name'] || !version_compare($row[1], '5.7', '>=') || $row[2] !== 'utf8mb4') {
                throw new InstallerError('请确认当前库名，使用 MySQL 5.7 或以上版本及 utf8mb4 字符集。');
            }
            if (!$pdo->query("SELECT 1 FROM information_schema.engines WHERE engine='InnoDB' AND support IN ('YES','DEFAULT')")->fetchColumn()) {
                throw new InstallerError('数据库需要启用 InnoDB。');
            }
            return $pdo;
        } catch (\PDOException) {
            throw new InstallerError('连接或检查数据库失败。请核对地址、端口、库名、密码及专属账号权限。');
        }
    }

    private function assertEmpty(PDO $pdo): void
    {
        if ($pdo->query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() LIMIT 1')->fetchColumn()) {
            throw new InstallerError('数据库内已有表或视图，请选择新的空数据库；不会清空或复用现有数据。');
        }
    }

    /** Verify the exact dotenv parse before touching MySQL DDL. */
    private function config(#[\SensitiveParameter] array $v, #[\SensitiveParameter] string $key): string
    {
        $fields = [
            'APP_NAME'=>$v['site'], 'APP_KEY'=>'base64:'.base64_encode($key), 'APP_URL'=>$v['url'],
            'DB_HOST'=>$v['db_host'], 'DB_PORT'=>$v['db_port'], 'DB_DATABASE'=>$v['db_name'],
            'DB_USERNAME'=>$v['db_user'], 'DB_PASSWORD'=>$v['db_pass'], 'DB_PRODUCTION_DATABASE'=>$v['db_name'],
            'DB_STAGING_DATABASE'=>strcasecmp($v['db_name'], 'unused_preview') ? 'unused_preview' : 'unused_preview_2',
        ];
        $text = "APP_ENV=production\nAPP_PREVIEW=false\nAPP_DEBUG=false\nALERTS_ENABLED=false\nVENDOR_PARALLELISM=1\n";
        foreach ($fields as $name=>$value) {
            // Laravel env() casts these literals even when quoted in dotenv.
            if (preg_match('~^(?:true|false|empty|null|\((?:true|false|empty|null)\)|".*"|\'.*\')$~iD', $value)) {
                throw new InstallerError('名称、库信息或数据库密码含环境配置保留值，请更换后再试。');
            }
            $text .= $name.'="'.addcslashes($value, "\\\"\$")."\"\n";
        }
        try {
            $parsed = Dotenv::parse($text);
            if (!array_diff_assoc($fields, $parsed) && count($parsed) === count($fields)+5) return $text;
        } catch (Throwable) {}
        throw new InstallerError('无法无损保存配置，请检查网站名和数据库参数。');
    }

    private function writeNew(string $name, #[\SensitiveParameter] string $content): void
    {
        $previous = umask(0077);
        try {
            $file = @fopen($name, 'xb');
            if (!$file) throw new InstallerError('无法独占创建文件，请核对目录权限或安装状态。');
            try {
                if (fwrite($file, $content) !== strlen($content) || !fflush($file) || !fsync($file)) {
                    throw new InstallerError('写入文件失败，请核对剩余空间。');
                }
            } finally { fclose($file); }
        } finally { umask($previous); }
    }

    /** Verify a pre-existing local MySQL account and empty schema on each request. */
    public function run(#[\SensitiveParameter] array $input, string $origin): void
    {
        $actions = ['check','install'];
        $action = $input['action'] ?? '';
        if (!in_array($action, $actions, true)) throw new InstallerError('操作无效。');
        $this->assertFresh();
        $v = self::validate($input, $origin, $action === 'install');
        $path = $this->root.'/storage/.install.mutex';
        if (is_link($path) || (file_exists($path) && !is_file($path))) throw new InstallerError('安装互斥文件异常。');
        $mutex = @fopen($path, 'c+b');
        if (!$mutex) throw new InstallerError('无法写入安装互斥文件，请核对 storage 目录权限。');
        try {
            if (!flock($mutex, LOCK_EX | LOCK_NB)) throw new InstallerError('另一位站长正在操作，请稍后再试。');
            $this->assertFresh();
            // Bound unauthenticated database attempts. The mutex contains only a
            // minute number and an aggregate count, never addresses or credentials.
            $window = intdiv(time(), 60);
            $counts = explode(':', (string)fread($mutex, 48), 2);
            $count = (int)$counts[0] === $window ? (int)($counts[1] ?? 0) : 0;
            if ($count >= 12) throw new InstallerError('连接尝试过于频繁，请稍后再试。');
            $record = $window.':'.($count+1);
            if (!rewind($mutex) || !ftruncate($mutex, 0) || fwrite($mutex, $record) !== strlen($record) || !fflush($mutex)) {
                throw new InstallerError('无法记录安装检查状态。');
            }
            $queries = $this->schema();
            $db = $this->connect($v);
            $this->assertEmpty($db);
            if ($action === 'check') return;
            if (($input['confirm'] ?? '') !== 'yes') throw new InstallerError('请确认目标空库和首次安装。');
            $key = random_bytes(32);
            $config = $this->config($v, $key);
            $profile = (new Encrypter($key, 'AES-256-CBC'))->encrypt([]);
            $hash = password_hash($v['password'], PASSWORD_DEFAULT);
            // Coordinate with the CLI installer even across different app roots.
            $lock = 'inventory-install-'.substr(hash('sha256', $v['db_name']), 0, 40);
            $take = $db->prepare('SELECT GET_LOCK(?,0)');
            $take->execute([$lock]);
            if ((int)$take->fetchColumn() !== 1) throw new InstallerError('数据库正由其他安装进程使用，请稍后再试。');
            try {
                $this->assertFresh();
                $this->assertEmpty($db);
                $this->commit($db, $queries, $config, $v['admin'], $hash, $profile, $v['site']);
            } finally {
                try { $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); } catch (Throwable) {}
            }
        } finally { fclose($mutex); }
    }

    private function commit(PDO $db, array $queries, #[\SensitiveParameter] string $config,
        string $admin, #[\SensitiveParameter] string $hash, string $profile, string $site): void
    {
        $dir = $this->root.'/storage/';
        $pending = $dir.'install.pending';
        $stamp = gmdate('c')."\n";
        $staged = $dir.'.install-'.bin2hex(random_bytes(12));
        $this->writeNew($pending, $stamp);
        try {
            $this->writeNew($staged, $config);
            foreach ($queries as $sql) $db->exec($sql);
            $db->beginTransaction();
            $db->prepare('INSERT INTO guest_controls (id,enabled,revision,channels,updated_at) VALUES (1,0,1,?,NOW())')
                ->execute([implode(',', GuestRules::CHANNELS)]);
            $db->prepare('INSERT INTO users (name,role,password,profile) VALUES (?,\'admin\',?,?)')->execute([$admin,$hash,$profile]);
            $db->prepare('INSERT INTO settings (k,val) VALUES (\'title\',?)')->execute([json_encode($site, JSON_THROW_ON_ERROR)]);
            $db->commit();
            $this->writeNew($dir.'installed.lock', $stamp);
            // Atomic no-clobber publication. Never rename over a concurrently created .env.
            if (!@link($staged, $this->root.'/.env')) throw new InstallerError('配置发布失败。');
            @unlink($pending);
        } catch (Throwable) {
            if ($db->inTransaction()) $db->rollBack();
            throw new InstallerError('安装未完成，已停止重试。MySQL 可能保留部分表，请保留现场，按安装指南在新目录和空库重试。');
        } finally { @unlink($staged); }
    }
}
