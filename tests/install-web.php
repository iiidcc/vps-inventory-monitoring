<?php
declare(strict_types=1);

// Offline. Neither Laravel, database drivers, credentials, nor network needed.
if (PHP_SAPI !== 'cli') exit(2);
use App\Installer;
use App\InstallerError;
use App\InstallerWeb;
$root = dirname(__DIR__);
foreach (['InstallerError','Installer','InstallerWeb','PasswordPolicy'] as $class) require_once $root.'/app/'.$class.'.php';
function checkWeb(bool $ok): void {
    if (!$ok) throw new RuntimeException('Installer assertion failed');
}
$form = ['db_host'=>'127.0.0.1','db_port'=>'3306','db_name'=>'fresh','db_user'=>'writer','db_pass'=>bin2hex(random_bytes(10)),
    'site'=>'库存监控','url'=>'https://inventory.invalid','admin'=>'新站长','password'=>'123ABC中文','repeat'=>'123ABC中文'];
checkWeb(Installer::validate($form, $form['url'], true) === $form);
$cases = [
    ['db_host'=>'db;port=1'], ['db_host'=>'remote.invalid'], ['db_host'=>'192.0.2.1'], ['db_name'=>'../tmp'], ['db_name'=>'mysql'], ['db_user'=>'root'],
    ['db_pass'=>"invalid\nline"], ['db_port'=>'65536'], ['db_host'=>[]], ['url'=>'https://different.invalid'],
    ['url'=>'http://inventory.invalid'], ['url'=>$form['url'].'/path'], ['site'=>"\n"], ['site'=>'<b>title</b>'],
    ['admin'=>'a'], ['password'=>'1234567','repeat'=>'1234567'], ['repeat'=>'abc'], ['password'=>[]],
];
foreach ($cases as $case) {
    try { Installer::validate($case+$form, $form['url'], true); throw new RuntimeException('unexpected accept'); }
    catch (InstallerError) {}
}
$schema = new ReflectionMethod(Installer::class, 'schema');
$sql = $schema->invoke(new Installer($root));
checkWeb(isset($sql['users'],$sql['guest_controls'],$sql['monitor_runs'],$sql['guest_delivery_jobs']));
foreach ($sql as $statement) checkWeb(!str_contains($statement, 'IF NOT EXISTS') && str_starts_with($statement, 'CREATE TABLE '));
$fixture = sys_get_temp_dir().'/installer-'.bin2hex(random_bytes(10));
mkdir($fixture.'/storage', 0700, true);
try {
    $installer = new Installer($fixture);
    $expect = static function (string $reason) use ($installer,$form): void {
        try { $installer->run(['action'=>'check']+$form, $form['url']); throw new RuntimeException('Unexpected acceptance'); }
        catch (InstallerError $error) { checkWeb(str_contains($error->getMessage(), $reason)); }
    };
    $file = $fixture.'/storage/.install.mutex';
    $handle = fopen($file, 'c+b');
    checkWeb(flock($handle, LOCK_EX|LOCK_NB));
    try { $expect('正在操作'); } finally { fclose($handle); }
    file_put_contents($file, intdiv(time(),60).':12');
    $expect('过于频繁');
    foreach (['.env','storage/install.pending','storage/installed.lock'] as $name) {
        file_put_contents($fixture.'/'.$name, 'keep');
        $expect('重复安装');
        checkWeb(file_get_contents($fixture.'/'.$name) === 'keep');
        unlink($fixture.'/'.$name);
    }
} finally {
    unlink($file);
    rmdir($fixture.'/storage');
    rmdir($fixture);
}
$page = InstallerWeb::page(true, [['检查',true,'']], 'token', $form['url']);
checkWeb(str_contains($page, '只读演练') && !str_contains($page, $form['db_pass']));
echo 'PASS: '.count($cases).' invalid forms; '.count($sql)." tables; fresh site, lock and demo guards\n";
