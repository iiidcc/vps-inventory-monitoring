<?php
use Illuminate\Http\Request;
define('LARAVEL_START',microtime(true));
$base = dirname(__DIR__);
// Laravel cannot bootstrap without a database profile. Never intercept a
// configured site, including deployments using cached or process config.
if (!file_exists($base.'/.env') && !is_link($base.'/.env')
    && !file_exists($base.'/bootstrap/cache/config.php')
    && !isset($_SERVER['APP_CONFIG_CACHE']) && !isset($_ENV['APP_CONFIG_CACHE']) && getenv('APP_CONFIG_CACHE') === false
    && !isset($_SERVER['APP_KEY']) && !isset($_ENV['APP_KEY']) && getenv('APP_KEY') === false
    && !isset($_SERVER['DB_DATABASE']) && !isset($_ENV['DB_DATABASE']) && getenv('DB_DATABASE') === false) {
    require_once $base.'/app/InstallerWeb.php';
    App\InstallerWeb::serve($base);
}
unset($base);
require __DIR__.'/../vendor/autoload.php';
$app=require_once __DIR__.'/../bootstrap/app.php';
$app->handleRequest(Request::capture());
