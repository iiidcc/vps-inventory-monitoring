<?php
declare(strict_types=1);

// No framework, database, network requests or credentials required.
if (PHP_SAPI !== 'cli') exit(1);
foreach (['bootstrap/cache','storage/logs','storage/framework/views','storage/framework/sessions','storage/framework/cache/data'] as $dir) {
    $path=dirname(__DIR__).'/'.$dir;
    if (!is_dir($path) && !mkdir($path,0770,true) && !is_dir($path)) {
        throw new RuntimeException('Unable to create: '.$dir);
    }
}
