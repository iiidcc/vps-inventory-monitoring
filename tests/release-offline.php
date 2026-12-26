<?php
declare(strict_types=1);

// No Laravel bootstrap, app files, credentials or actual database. Temporary fixtures only.
if (PHP_SAPI !== 'cli') exit(2);
if (!class_exists(ZipArchive::class)) {
    echo "SKIP: enable ext-zip for isolated staging update tests.\n";
    exit(0);
}
use App\ReleaseManager;
use App\Workspace;

final class UpdateDb {
    public static ?string $request = null;
    public static function connection(): self { return new self(); }
    public function getDatabaseName(): string { return 'lab_test'; }
    public function selectOne(string $sql): object {
        if ($sql !== 'SELECT DATABASE() AS db') throw new LogicException();
        return (object)['db'=>'lab_test'];
    }
    public static function table(string $table): self {
        if ($table !== 'settings') throw new LogicException();
        return new self();
    }
    public function where(string $key, string $value): self {
        if ($key !== 'k' || $value !== 'staging_release') throw new LogicException();
        return $this;
    }
    public function value(string $key): ?string { return self::$request; }
    public function lockForUpdate(): self { return $this; }
    public function first(): ?object { return self::$request ? (object)['val'=>self::$request] : null; }
    public function delete(): void { self::$request = null; }
    public static function transaction(Closure $work): void { $work(); }
}
class_alias(UpdateDb::class, 'Illuminate\Support\Facades\DB');
require dirname(__DIR__).'/app/ReleaseManager.php';
require dirname(__DIR__).'/app/Workspace.php';
function config(string $key): mixed { return $GLOBALS['cfg'][$key] ?? null; }
function base_path(string $name=''): string { return $GLOBALS['base'].($name !== '' ? '/'.$name : ''); }
function releaseCheck(bool $ok): void {
    if (!$ok) throw new LogicException('Unexpected maintenance result');
    ++$GLOBALS['assertions'];
}
function refuseRelease(Closure $fn): void {
    try { $fn(); } catch (RuntimeException | ParseError) { releaseCheck(true); return; }
    throw new LogicException('Unsafe package accepted');
}
function packageFixture(array $files, string $version='3.1.0'): string {
    global $maintenance;
    $zip = new ZipArchive();
    $path = $maintenance.'/fixture.zip';
    releaseCheck($zip->open($path, ZipArchive::CREATE|ZipArchive::OVERWRITE) === true);
    foreach ($files as $file=>$body) $zip->addFromString($file, $body);
    $zip->close();
    $digest = hash_file('sha256', $path);
    rename($path, $maintenance.'/'.$digest.'.zip');
    $catalog = ['from'=>'3.0.0','version'=>$version,'sha256'=>$digest,'note'=>'Offline only'];
    file_put_contents(base_path('approved-update.json'), json_encode($catalog));
    UpdateDb::$request = json_encode(['digest'=>$digest,'from'=>'3.0.0','version'=>$version,'expires'=>time()+900]);
    return $digest;
}

$cfg = ['app.env'=>'staging','app.preview'=>true,'app.alerts_enabled'=>false,
    'database.production_database'=>'elsewhere','database.staging_database'=>'lab_test','database.connections.mysql.host'=>'127.0.0.1'];
$assertions = 0;
$temp = realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'inventory-test-'.bin2hex(random_bytes(12));
$base = $temp.'/isolated';
$maintenance = $temp.'/.inventory-maintenance-isolated';
mkdir($base.'/public',0700,true);
mkdir($base.'/app',0700);
mkdir($maintenance,0700);
try {
    $original = ['schema'=>['schema.sql'],'notification_mode'=>'disabled-by-default','version'=>'3.0.0'];
    file_put_contents(base_path('release.json'), json_encode($original));
    file_put_contents(base_path('public/asset.css'), 'old');
    file_put_contents(base_path('.env'), 'unchanged');
    $next = ['version'=>'3.1.0']+$original;
    $files = ['release.json'=>json_encode($next),'public/asset.css'=>'new','app/Fixture.php'=>'<?php return 1;'];
    foreach (['app.env'=>'production','app.preview'=>false,'app.alerts_enabled'=>true,
        'database.staging_database'=>'mismatch','database.connections.mysql.host'=>'other.invalid'] as $name=>$bad) {
        $saved = $cfg[$name]; $cfg[$name] = $bad;
        refuseRelease(fn()=>new ReleaseManager());
        $cfg[$name] = $saved;
    }
    $manager = new ReleaseManager();
    foreach (['../escape','public/index.php','.env','routes/release.php','app/ReleaseManager.php','public/Asset.css'] as $bad) {
        $digest = packageFixture($files+[$bad=>'invalid']);
        refuseRelease(fn()=>$manager->run(null,null));
    }
    $digest = packageFixture(['release.json'=>json_encode(['schema'=>[]]+$next)]+$files);
    refuseRelease(fn()=>$manager->run(null,null));
    $digest = packageFixture(['app/Fixture.php'=>'<?php if (']+$files);
    refuseRelease(fn()=>$manager->run(null,null));
    $digest = packageFixture($files);
    $zip = $maintenance.'/'.$digest.'.zip';
    $valid = file_get_contents($zip);
    file_put_contents($zip,'corrupt');
    refuseRelease(fn()=>$manager->run(null,null));
    file_put_contents($zip,$valid);
    releaseCheck($manager->run(null,null) === $digest && !file_exists($maintenance.'/maintenance.lock'));
    $queue = UpdateDb::$request;
    UpdateDb::$request = null;
    refuseRelease(fn()=>$manager->run($digest,null));
    UpdateDb::$request = json_encode(['expires'=>time()-10]+json_decode($queue,true));
    refuseRelease(fn()=>$manager->run($digest,null));
    UpdateDb::$request = $queue;
    refuseRelease(fn()=>$manager->run(str_repeat('b',64),null));
    refuseRelease(fn()=>$manager->run($digest,$digest));
    $manager->run($digest,null);
    releaseCheck(UpdateDb::$request === null && file_get_contents(base_path('public/asset.css')) === 'new'
        && is_file(base_path('app/Fixture.php')) && Workspace::release()['offer'] === null);
    refuseRelease(fn()=>$manager->run($digest,null));
    refuseRelease(fn()=>$manager->run(null,str_repeat('b',64)));
    file_put_contents(base_path('public/asset.css'),'manually edited');
    refuseRelease(fn()=>$manager->run(null,$digest));
    file_put_contents(base_path('public/asset.css'),'new');
    // Simulate interrupted publication with unchanged old metadata and replaced body.
    $state = json_decode(file_get_contents($maintenance.'/current.json'),true);
    $state['phase'] = 'writing';
    file_put_contents($maintenance.'/current.json',json_encode($state));
    file_put_contents(base_path('release.json'),json_encode($original));
    refuseRelease(fn()=>$manager->run($digest,null));
    $manager->run(null,$digest);
    releaseCheck(file_get_contents(base_path('public/asset.css')) === 'old'
        && !file_exists(base_path('app/Fixture.php')) && file_get_contents(base_path('.env')) === 'unchanged'
        && file_get_contents(base_path('release.json')) === json_encode($original));
    refuseRelease(fn()=>$manager->run(null,$digest));
    echo 'PASS: '.$assertions." isolated staging checks including no-op, apply, interrupted rollback, expiry and file integrity\n";
} finally {
    $verified = realpath($temp);
    if ($verified !== $temp || dirname($verified) !== realpath(sys_get_temp_dir())
        || !preg_match('/^inventory-test-[a-f0-9]{24}$/D',basename($verified))) throw new LogicException('Fixture path mismatch');
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($verified, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isLink() || $item->isFile()) unlink($item->getPathname());
        else rmdir($item->getPathname());
    }
    rmdir($verified);
}
