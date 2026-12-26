<?php $reg=$flow==='register';$title=$reg?'注册账号':'找回密码'; ?>
<!DOCTYPE html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?></title><link rel="stylesheet" href="/ops.css?v=2a612c18e446"><body><main class="solo"><article><h1><?=e($title)?></h1>
<?php if($error):?><p class="danger"><?=e($error)?></p><?php endif?>
<form method="post"><input type="hidden" name="_token" value="<?=e($csrf)?>">
<label>用户名<input required name="name" autocomplete="username"></label>
<?php if(!$reg):?><label>一次性恢复码<input required name="recovery" type="password" autocomplete="off"></label><p>请输入此前在「用户中心 → 密码恢复」生成的恢复码。重设后，旧设备将全部退出。</p><?php endif?>
<?php $min=\App\PasswordPolicy::MIN_LENGTH; ?>
<label>新密码（至少 <?= $min ?> 个字符）<input required name="password" type="password" minlength="<?= $min ?>" autocomplete="new-password"></label>
<label>再次输入密码<input required name="repeat" type="password" minlength="<?= $min ?>" autocomplete="new-password"></label>
<?php if($captcha):?><label>验证码 <?=e($captcha)?><input name="answer" required inputmode="numeric"></label><?php endif?>
<button>确认<?=e($title)?></button> <a href="/login">返回登录</a></form></article></main></body></html>
