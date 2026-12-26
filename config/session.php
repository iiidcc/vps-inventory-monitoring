<?php
return ['driver'=>'file','lifetime'=>120,'encrypt'=>true,'expire_on_close'=>true,
 'files'=>storage_path('framework/sessions'),'lottery'=>[2,100],
 'cookie'=>env('APP_ENV')==='production'?'inventory_secure':'inventory_preview',
 'path'=>'/','domain'=>null,'secure'=>env('APP_ENV')==='production','http_only'=>true,'same_site'=>'lax'];
