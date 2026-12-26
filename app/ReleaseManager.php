<?php
declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Offline, same-schema staging updates only. Web gets catalogue metadata, never a
 * path, command, archive reader, or deployment method. PHP-FPM must not own or
 * have write access to the application tree or its sibling maintenance folder.
 */
final class ReleaseManager
{
    private const VERSION = '/^\d{1,6}\.\d{1,6}\.\d{1,6}(?:-rc\.\d{1,6})?$/D';
    private const DIGEST = '/^[a-f0-9]{64}$/D';
    private readonly string $root;
    private readonly string $dir;

    private static function check(bool $ok, string $reason): void
    {
        if (!$ok) throw new RuntimeException($reason);
    }

    private static function eligible(): bool
    {
        $name = config('database.staging_database');
        return config('app.preview') === true && config('app.env') === 'staging'
            && config('app.alerts_enabled') === false && is_string($name) && $name !== ''
            && strcasecmp($name, (string)config('database.production_database')) !== 0
            && in_array(config('database.connections.mysql.host'), ['localhost','127.0.0.1','::1'], true)
            && DB::connection()->getDatabaseName() === $name;
    }

    private static function metadata(string $path): array
    {
        if (!is_file($path) || is_link($path) || filesize($path) > 65536) return [];
        $data = json_decode((string)@file_get_contents($path), true, 12);
        return is_array($data) ? $data : [];
    }

    public static function offer(): ?array
    {
        if (!self::eligible()) return null;
        $manifest = base_path('approved-update.json');
        if (PHP_SAPI !== 'cli' && (is_writable($manifest) || is_writable(base_path()))) return null;
        $offer = self::metadata($manifest);
        $installed = self::metadata(base_path('release.json'));
        foreach (['version','from','sha256'] as $key) if (!is_string($offer[$key] ?? null)) return null;
        if (!preg_match(self::VERSION, $offer['version']) || !preg_match(self::VERSION, $offer['from'])
            || !preg_match(self::DIGEST, $offer['sha256']) || ($installed['version'] ?? '') !== $offer['from']
            || !version_compare($offer['version'], $offer['from'], '>')) return null;
        return [
            'from'=>$offer['from'], 'version'=>$offer['version'], 'sha256'=>$offer['sha256'],
            'note'=>is_string($offer['note'] ?? null) ? mb_substr($offer['note'], 0, 300) : '',
        ];
    }

    public function __construct()
    {
        self::check(PHP_SAPI === 'cli' && self::eligible(), '只能在已获准维护且关闭投递的隔离环境中执行。');
        self::check(DB::connection()->selectOne('SELECT DATABASE() AS db')->db === config('database.staging_database'),
            '当前数据库不在维护范围内。');
        $base = realpath(base_path());
        self::check($base !== false && !is_link(base_path()), '项目路径异常。');
        $this->root = $base;
        $this->dir = dirname($base).'/.inventory-maintenance-'.basename($base);
        self::check(is_dir($this->dir) && !is_link($this->dir), '请先准备站点专用的本机维护目录。');
    }

    private function target(string $file): string
    {
        self::check($file === 'release.json' || (
            $file !== 'app/ReleaseManager.php'
            && preg_match('~^(?:app/[a-zA-Z][a-zA-Z0-9_]*\.php|resources/(?:views/[a-zA-Z0-9_-]+|defaults)\.php|routes/web\.php|public/[a-zA-Z0-9][a-zA-Z0-9_.-]*\.(?:css|js))$~D', $file)
            && !str_contains($file, '..')), '包内含超出增量更新范围的文件。');
        $path = $this->root.'/'.$file;
        $parent = dirname($path);
        self::check(str_replace('\\', '/', (string)realpath($parent)) === str_replace('\\','/', $parent)
            && !is_link($path) && (!file_exists($path) || is_file($path)), '更新目标存在链接或路径异常。');
        return $path;
    }

    /** Return bytes held in memory, not paths to re-open after validation. */
    private function plan(string $digest): array
    {
        $offer = self::offer();
        self::check($offer && hash_equals($offer['sha256'], $digest), '无匹配的本机核准清单。');
        $path = $this->dir.'/'.$digest.'.zip';
        self::check(!is_link($path) && is_file($path) && filesize($path) <= 33554432
            && hash_file('sha256', $path) === $digest, '核准包缺失、过大或 SHA-256 不符。');
        $archive = new ZipArchive();
        self::check($archive->open($path, ZipArchive::RDONLY|ZipArchive::CHECKCONS) === true, '无法读取维护包。');
        $files = $seen = [];
        $total = 0;
        try {
            self::check($archive->numFiles >= 2 && $archive->numFiles <= 256, '包内文件数须为 2 至 256。');
            for ($i=0; $i<$archive->numFiles; ++$i) {
                $stat = $archive->statIndex($i);
                $name = $stat['name'] ?? '';
                $this->target($name);
                self::check(!isset($seen[strtolower($name)]) && $stat['size'] > 0 && $stat['size'] <= 8388608
                    && ($total += $stat['size']) <= 33554432, '包内文件重复、为空或超出限额。');
                $seen[strtolower($name)] = true;
                self::check($archive->getExternalAttributesIndex($i, $os, $attrs)
                    && in_array(($attrs >> 16) & 0170000, [0,0100000], true), '禁止压缩包中的链接及特殊文件。');
                $bytes = $archive->getFromIndex($i, $stat['size']+1);
                self::check(is_string($bytes) && strlen($bytes) === $stat['size'], '读取维护包失败。');
                if (str_ends_with($name, '.php')) token_get_all($bytes, TOKEN_PARSE);
                $files[$name] = $bytes;
            }
        } finally { $archive->close(); }
        self::check(hash_file('sha256', $path) === $digest, '核准包在预检中变化。');
        $before = self::metadata($this->root.'/release.json');
        $after = json_decode($files['release.json'] ?? '', true);
        self::check(($after['version'] ?? null) === $offer['version'] && isset($before['schema'])
            && ($after['schema'] ?? null) === $before['schema']
            && ($after['notification_mode'] ?? null) === 'disabled-by-default', '版本、表结构或通知策略不兼容。');
        $release = $files['release.json'];
        unset($files['release.json']);
        $files['release.json'] = $release; // Publish version last.
        return $files;
    }

    private function write(string $path, string $bytes, int $mode = 0600): void
    {
        $tmp = dirname($path).'/.release-'.bin2hex(random_bytes(12));
        $out = @fopen($tmp, 'xb');
        self::check((bool)$out, '无法创建临时文件。');
        try {
            try {
                self::check(chmod($tmp, $mode) && fwrite($out, $bytes) === strlen($bytes)
                    && fflush($out) && fsync($out), '无法完整保存维护文件。');
            } finally { fclose($out); }
            self::check(!is_link($path) && @rename($tmp, $path), '无法原子替换维护文件。');
        } finally { if (file_exists($tmp)) @unlink($tmp); }
    }

    private function journal(array $state): void
    {
        $this->write($this->dir.'/current.json', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function state(): ?array
    {
        $file = $this->dir.'/current.json';
        if (!file_exists($file) && !is_link($file)) return null;
        self::check(!is_link($file) && is_file($file) && filesize($file) <= 262144, '维护日志异常。');
        $state = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        self::check(is_array($state) && preg_match(self::DIGEST, $state['digest'] ?? '') === 1
            && preg_match('/^[a-f0-9]{24}$/D', $state['backup'] ?? '') === 1
            && isset($state['files']['release.json'])
            && in_array($state['phase'] ?? '', ['writing','applied','restoring','restored'], true), '维护记录不完整。');
        return $state;
    }

    private function restore(array $state): void
    {
        $backup = $this->dir.'/'.$state['backup'];
        self::check(!is_link($backup) && is_dir($backup), '未找到独立备份目录。');
        $originals = [];
        // Validate the entire rollback first; never discard subsequent manual edits.
        foreach ($state['files'] as $file=>$entry) {
            $path = $this->target($file);
            $live = is_file($path) ? hash_file('sha256', $path) : null;
            self::check($live === $entry['before'] || $live === $entry['after'], '存在安装后手动修改，请先核对差异。');
            if ($entry['before'] !== null) {
                $copy = $backup.'/'.hash('sha256', $file);
                self::check(is_file($copy) && !is_link($copy) && filesize($copy) <= 8388608, '备份文件异常。');
                $bytes = file_get_contents($copy);
                self::check(is_string($bytes) && hash('sha256', $bytes) === $entry['before'], '备份校验失败。');
                $originals[$file] = $bytes;
            }
        }
        $state['phase'] = 'restoring';
        $this->journal($state);
        foreach ($state['files'] as $file=>$entry) {
            $path = $this->target($file);
            $live = is_file($path) ? hash_file('sha256', $path) : null;
            if ($live === $entry['before']) continue;
            self::check($live === $entry['after'], '文件在恢复期间发生变化。');
            if (isset($originals[$file])) $this->write($path, $originals[$file], $entry['mode']);
            else self::check(unlink($path), '无法撤回新增文件。');
        }
        $state['phase'] = 'restored';
        $this->journal($state);
    }

    private function deploy(string $digest, array $files): void
    {
        $state = ['digest'=>$digest, 'backup'=>bin2hex(random_bytes(12)), 'phase'=>'writing', 'files'=>[]];
        $backup = $this->dir.'/'.$state['backup'];
        self::check(mkdir($backup, 0700), '无法创建独立备份目录。');
        $size = 0;
        foreach ($files as $name=>$bytes) {
            $target = $this->target($name);
            $before = null;
            $mode = 0644;
            if (is_file($target)) {
                self::check(filesize($target) <= 8388608 && ($size += filesize($target)) <= 33554432, '原文件超过备份限额。');
                $old = file_get_contents($target);
                self::check(is_string($old), '无法读取原文件。');
                $before = hash('sha256', $old);
                $mode = fileperms($target) & 0777;
                $this->write($backup.'/'.hash('sha256', $name), $old);
            }
            $state['files'][$name] = ['before'=>$before, 'after'=>hash('sha256', $bytes), 'mode'=>$mode];
        }
        $this->journal($state);
        try {
            foreach ($files as $name=>$bytes) {
                $path = $this->target($name);
                $entry = $state['files'][$name];
                self::check((is_file($path) ? hash_file('sha256', $path) : null) === $entry['before'], '原文件在部署期间变化。');
                $this->write($path, $bytes, $entry['mode']);
                self::check(hash_file('sha256', $path) === $entry['after'], '写入后复核失败。');
            }
            $state['phase'] = 'applied';
            $this->journal($state);
        } catch (Throwable $e) {
            $this->restore($state);
            throw new RuntimeException('更新中断，已恢复原文件。', 0, $e);
        }
    }

    /** The no-option path must not even create a mutex file. */
    public function run(?string $apply, ?string $rollback): string
    {
        self::check($apply === null || $rollback === null, '更新与回滚参数互斥。');
        if ($apply === null && $rollback === null) {
            $state = $this->state();
            if ($state && in_array($state['phase'], ['writing','restoring'], true)) return '存在未完成的维护操作，待回滚：'.$state['digest'];
            $catalog = Workspace::release();
            if (!$catalog['queued']) return '无有效申请。'.($state ? '最近状态：'.$state['phase'].' · '.$state['digest'] : '');
            $digest = $catalog['offer']['sha256'];
            $this->plan($digest);
            return $digest;
        }
        $digest = $apply ?? $rollback;
        self::check(preg_match(self::DIGEST, $digest) === 1, '请指定完整的核准 SHA-256。');
        $lock = $this->dir.'/maintenance.lock';
        self::check(!is_link($lock), '维护锁异常。');
        $handle = @fopen($lock, 'cb');
        self::check((bool)$handle, '无法打开维护锁。');
        try {
            self::check(flock($handle, LOCK_EX|LOCK_NB), '另一维护进程正在执行。');
            $state = $this->state();
            if ($rollback !== null) {
                self::check($state && $state['digest'] === $digest && $state['phase'] !== 'restored', '摘要不匹配或已经回滚。');
                $this->restore($state);
                return '已恢复维护前的文件。';
            }
            self::check(!$state || in_array($state['phase'], ['applied','restored'], true), '上次操作未结束，请先回滚。');
            $files = $this->plan($digest);
            // Consume the one-time request before filesystem changes. A crash
            // cannot make a previously authorized request reusable on rollback.
            DB::transaction(function () use ($digest) {
                $row = DB::table('settings')->where('k','staging_release');
                self::check((bool)$row->lockForUpdate()->first(), '未找到有效的站长申请。');
                $catalog = Workspace::release();
                self::check($catalog['queued'] && $catalog['offer']['sha256'] === $digest, '站长申请已过期、撤回或变更。');
                $row->delete();
            });
            $this->deploy($digest, $files);
            return '已复核并更新程序文件。请复查版本和页面，必要时使用相同摘要回滚。';
        } finally { fclose($handle); }
    }
}
