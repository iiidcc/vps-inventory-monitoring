<?php
declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('stock:install',function(){
    if(PHP_SAPI!=='cli'||!$this->input->isInteractive()){
        $this->error('首次安装必须在交互式命令行中完成。');
        return 2;
    }
    if(config('app.alerts_enabled')||!config('app.key')){
        $this->error('请保持 ALERTS_ENABLED=false 并先生成 APP_KEY。');
        return 2;
    }
    $db=DB::connection();
    $name=$db->getDatabaseName();
    if($db->selectOne('SELECT DATABASE() AS db')->db!==$name){
        throw new RuntimeException('Connected database does not match the configured name.');
    }
    $exists=static fn()=>(bool)$db->selectOne('SELECT 1 AS present FROM information_schema.tables WHERE table_schema=DATABASE() LIMIT 1');
    if($exists()){
        $this->error('仅允许安装到全新的空数据库，不会覆盖现有站点。');
        return 2;
    }
    $admin=trim((string)$this->ask('首个管理员用户名（2 至 80 位）'));
    if(!preg_match('~^[\p{L}\p{N}_.@-]{2,80}$~uD',$admin)){
        $this->error('用户名只可使用文字、数字、下划线、点、@ 或短横线。');
        return 2;
    }
    $password=(string)$this->secret('设置管理员密码（至少 12 个字符，最多 72 字节）',false);
    if(mb_strlen($password)<12||strlen($password)>72||trim($password)!==$password
        ||str_contains($password,"\0")||!hash_equals($password,(string)$this->secret('再次输入密码',false))){
        $this->error('密码长度、首尾空格或两次输入不符合要求。');
        return 2;
    }
    $row=['name'=>$admin,'role'=>'admin','password'=>password_hash($password,PASSWORD_DEFAULT),'profile'=>encrypt([])];
    unset($password);
    $queries=[];
    foreach(['schema.sql','operations.sql','delivery.sql','discovery.sql','runs.sql','guests.sql','guest-delivery.sql'] as $file){
        $raw=file_get_contents(database_path($file));
        if(!$raw)throw new RuntimeException('Missing schema: '.$file);
        foreach(explode(';',preg_replace('/^\s*--[^\n]*/m','',$raw)) as $statement){
            $statement=trim($statement);
            if($statement==='')continue;
            if(!str_starts_with($statement,'CREATE TABLE '))throw new RuntimeException('Unexpected schema statement in '.$file);
            $queries[]=$statement;
        }
    }
    $this->line('目标数据库：'.$name);
    if(!$this->confirm('在此空库创建数据表和首个管理员？',false))return 2;
    $key='inventory-install-'.substr(hash('sha256',$name),0,40);
    if((int)$db->selectOne('SELECT GET_LOCK(?,0) AS held',[$key])->held!==1){
        $this->error('另一进程正在安装。');
        return 2;
    }
    try{
        if($exists())throw new RuntimeException('Database is no longer empty.');
        foreach($queries as $sql)$db->statement($sql);
        $db->table('guest_controls')->insert(['id'=>1,'enabled'=>0,'revision'=>1,
            'channels'=>implode(',',App\GuestRules::CHANNELS),'updated_at'=>date('Y-m-d H:i:s')]);
        $db->table('users')->insert($row);
    }finally{
        $db->selectOne('SELECT RELEASE_LOCK(?) AS released',[$key]);
    }
    $this->info('初始化成功。请访问 /login 登录管理后台；消息投递保持关闭。');
    return 0;
})->purpose('在空数据库上交互式安装，并创建首个站长。');
