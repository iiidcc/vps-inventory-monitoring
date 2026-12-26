<?php
declare(strict_types=1);

$production=env('DB_PRODUCTION_DATABASE');
$staging=env('DB_STAGING_DATABASE');
$expected=match(env('APP_ENV')) {
    'production'=>env('APP_PREVIEW',true)===false ? $production : null,
    'staging'=>env('APP_PREVIEW',true)===true ? $staging : null,
    default=>null,
};
if(!is_string($expected)||!preg_match('~^[A-Za-z0-9_-]{1,64}$~D',$expected)
    || $expected!==env('DB_DATABASE') || !env('DB_USERNAME')
    || strcasecmp((string)$production,(string)$staging)===0){
    throw new RuntimeException('Site and database profile mismatch: check APP_ENV, APP_PREVIEW, DB_DATABASE, DB_USERNAME and DB_*_DATABASE.');
}
return [
    'default'=>'mysql',
    'production_database'=>$production,
    'staging_database'=>$staging,
    'connections'=>['mysql'=>[
        'driver'=>'mysql','host'=>env('DB_HOST','127.0.0.1'),'port'=>(int)env('DB_PORT',3306),
        'database'=>$expected,'username'=>env('DB_USERNAME'),'password'=>env('DB_PASSWORD'),
        'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci',
        'strict'=>true,'prefix'=>'','engine'=>'InnoDB',
    ]],
];
