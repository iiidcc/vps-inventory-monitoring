<?php
$preview = env('APP_PREVIEW',true) !== false || env('APP_ENV') !== 'production'
    || !env('DB_PRODUCTION_DATABASE') || env('DB_DATABASE') !== env('DB_PRODUCTION_DATABASE');
return [
 'vendor_parallelism'=>(int)env('VENDOR_PARALLELISM',1),
 'name'=>env('APP_NAME','VPS 库存监控'),'env'=>env('APP_ENV','staging'),'debug'=>false,
 'url'=>env('APP_URL','http://localhost'),'timezone'=>'Asia/Shanghai',
 'locale'=>'zh_CN','fallback_locale'=>'en','key'=>env('APP_KEY'),'cipher'=>'AES-256-CBC',
 'preview'=>$preview,'alerts_enabled'=>!$preview && env('ALERTS_ENABLED',false)===true,
 'telegram_token'=>$preview?'':env('TG_TOKEN',''),'telegram_channel'=>$preview?'':env('TG_CHANNEL',''),
];
