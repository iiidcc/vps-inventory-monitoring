<?php
declare(strict_types=1);

namespace App;

/** Before Composer: even missing PHP extensions or dependencies should give a usable checklist. */
final class InstallerWeb
{
    private const COOKIE = '__Host-inventory-install';
    public const HEADERS = [
        'Cache-Control'=>'no-store, private',
        'Referrer-Policy'=>'no-referrer',
        'X-Content-Type-Options'=>'nosniff',
        'X-Frame-Options'=>'DENY',
        'X-Robots-Tag'=>'noindex, nofollow',
        'Content-Security-Policy'=>"default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
    ];

    public static function checks(string $root): array
    {
        $extensions = ['ctype','curl','dom','fileinfo','filter','hash','mbstring','openssl','pdo_mysql','session','tokenizer','xml','zip'];
        $missing = array_diff($extensions, get_loaded_extensions());
        $dirs = ['storage','storage/framework/views','storage/framework/sessions','storage/framework/cache/data','storage/logs','bootstrap/cache'];
        $writable = true;
        foreach ($dirs as $dir) {
            if (!is_dir($root.'/'.$dir) || !is_writable($root.'/'.$dir)) $writable = false;
        }
        $storage = @stat($root.'/storage');
        $app = @stat($root);
        return [
            ['PHP 8.4 至 8.x', PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 90000, '请切换网站 PHP 版本，推荐 8.6。'],
            ['PHP 扩展', !$missing, '请启用 '.implode('、', $missing).'。'],
            ['Laravel 13 与 Composer 依赖', is_file($root.'/vendor/autoload.php')
                && is_file($root.'/vendor/laravel/framework/src/Illuminate/Encryption/Encrypter.php'),
                '先在面板安装 Composer 依赖，或上传含 vendor 的完整安装包。'],
            ['网站运行目录', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') === realpath($root.'/public'),
                '请将域名的运行目录设为项目内的 public/。'],
            ['缓存、日志与会话目录', $writable, '请确认 Composer 初始化完成，storage 与 bootstrap/cache 的子目录可写。'],
            ['安全写入配置', is_writable($root) && $storage && $app && $storage['dev'] === $app['dev']
                && function_exists('link') && function_exists('fsync') && function_exists('flock')
                && function_exists('unlink') && function_exists('umask'),
                '仅在安装期间允许站点用户写入项目根目录；storage 须在同一文件系统，须支持硬链接、同步和文件锁。'],
        ];
    }

    public static function page(bool $preview, array $checks, string $token, string $origin): string
    {
        $ready = !in_array(false, array_column($checks, 1), true);
        ob_start();
        require dirname(__DIR__).'/resources/views/install.php';
        return (string) ob_get_clean();
    }

    private static function result(int $status, string $message): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok'=>$status === 200, 'message'=>$message], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private static function stop(int $status, string $message): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
        exit;
    }

    /** Do not trust forwarded headers. A reverse proxy must set HTTPS in FastCGI itself. */
    public static function serve(string $root): never
    {
        ini_set('display_errors', '0');
        foreach (self::HEADERS as $name=>$value) header($name.': '.$value);
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
        if (!in_array($method, ['GET','POST'], true)) {
            header('Allow: GET, POST');
            self::stop(405, '仅接受 GET 或 POST。');
        }
        if ($path === '/' && $method === 'GET') {
            header('Location: /install', true, 302);
            exit;
        }
        if ($path !== '/install') self::stop(404, '页面不存在。');
        if (file_exists($root.'/storage/installed.lock') || file_exists($root.'/storage/install.pending')) {
            self::stop(409, '本目录已有安装记录。请核对原配置和数据库，不可在此处重新安装。');
        }
        if (!in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on','1'], true)) {
            self::stop(403, '请先为站点配置 HTTPS，再通过安全地址打开 /install。');
        }
        $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
        if (!preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/D', $host)) self::stop(400, '网站主机名无效。');
        $origin = 'https://'.preg_replace('/:443$/D', '', $host);
        $checks = self::checks($root);
        if ($method === 'GET') {
            $token = bin2hex(random_bytes(32));
            setcookie(self::COOKIE, $token, [
                'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Strict', 'expires'=>time()+1200,
            ]);
            header('Content-Type: text/html; charset=UTF-8');
            echo self::page(false, $checks, $token, $origin);
            exit;
        }
        $cookie = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($cookie) || !preg_match('/^[a-f0-9]{64}$/D', $cookie)
            || !is_string($_POST['_token'] ?? null) || !hash_equals($cookie, $_POST['_token'])
            || ($_SERVER['HTTP_ORIGIN'] ?? $origin) !== $origin
            || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') {
            self::result(419, '安装页面已失效，请刷新并重新验证。');
        }
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 12288 || $_FILES
            || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded')) {
            self::result(400, '请求格式不正确，请刷新页面。');
        }
        if (in_array(false, array_column($checks, 1), true)) self::result(409, '请先通过环境检查。');
        try {
            require_once $root.'/vendor/autoload.php';
            (new Installer($root))->run($_POST, $origin);
            if ($_POST['action'] === 'install') {
                setcookie(self::COOKIE, '', ['path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Strict', 'expires'=>1]);
            }
            self::result(200, '完成。');
        } catch (InstallerError $e) {
            self::result(422, $e->getMessage());
        } catch (\Throwable) {
            self::result(500, '安装检查未完成，请核对安装包、文件权限及数据库环境。');
        }
    }
}
