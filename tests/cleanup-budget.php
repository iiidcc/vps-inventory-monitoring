<?php
declare(strict_types=1);

namespace {
    if (!function_exists('sys_getloadavg')) {
        function sys_getloadavg(): array { return [$GLOBALS['load'],0,0]; }
    }
}
namespace App {

// Unit test: stand-ins for /proc and the load average, even on Windows.
if (PHP_SAPI!=='cli' || class_exists(Cleanup::class,false)) exit(2);
const PHP_OS_FAMILY='Linux';
function file_get_contents(string $path): string { return $GLOBALS['proc'][$path] ?? ''; }
function sys_getloadavg(): array { return [$GLOBALS['load'],0,0]; }
require dirname(__DIR__).'/app/Cleanup.php';

$budget=new \ReflectionMethod(Cleanup::class,'budget');
$cases=[
    [null,0,0,0,0], [399,0,0,0,0], [400,0,0,0,100], [447,0,0,0,100],
    [448,0,0,0,500], [512,5,0,0,0], [512,0,12,0,0], [512,0,0,2.5,0],
    [410,5,0,0,0], [410,0,12,0,0], [500,0,0,0.2,500],
];
foreach ($cases as [$available,$memory,$io,$load,$expected]) {
    $proc=[
        '/proc/meminfo'=>$available===null?'':'MemAvailable: '.($available*1024).' kB',
        '/proc/pressure/memory'=>'some avg10='.$memory.' avg60=0.00',
        '/proc/pressure/io'=>'some avg10='.$io.' avg60=0.00',
    ];
    if ($budget->invoke(null)!==$expected) throw new \RuntimeException('Unexpected cleanup budget');
}
echo 'cleanup-budget OK / '.count($cases)." cases / no I/O\n";
}
