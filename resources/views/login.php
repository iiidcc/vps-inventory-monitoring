<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>账号登录 · VPS 库存监控</title>
<style>
*{box-sizing:border-box}body{font:15px/1.6 system-ui,'Microsoft Yahei',sans-serif;background:#f0f5fa;display:grid;min-height:100dvh;place-items:center;margin:0;color:#142539}main{background:white;width:min(92%,418px);padding:38px;border:1px solid #d6e3ed;box-shadow:0 14px 46px #27497110;border-radius:18px}h1{font-size:26px;margin:26px 0 18px}label{display:block;margin:18px 0 7px;font-weight:500}input,button{display:block;border-radius:8px;width:100%;padding:12px 14px;border:1px solid #bacbdd;font:inherit}button{background:#1662c5;color:white;border:0;margin:26px 0 16px;cursor:pointer}button:hover{background:#144f9d}a,b{color:#1765c7;text-decoration:none}p{color:#b43c3c}footer{display:flex;justify-content:space-between;color:#657d92;font-size:13px}
</style></head><body><main>
<b>VPS 库存监控</b><h1>登录账号</h1>
<?php if(session('notice')):?><p style="color:#166442"><?=e(session('notice'))?></p><?php endif?><?php if($error):?><p role="alert"><?=e($error)?></p><?php endif?>
<form method="post" action="/login"><input type="hidden" name="_token" value="<?=e($csrf)?>">
<label for="name">用户名</label><input name="name" id="name" autocomplete="username" required maxlength="190">
<label for="password">密码</label><input name="password" type="password" id="password" required autocomplete="current-password" maxlength="512">
<?php if($captcha):?><label for="answer">验证码 <?=e($captcha)?></label><input name="answer" id="answer" autocomplete="off" inputmode="numeric" required><?php endif?>
<button type="submit">登录</button></form>
<footer><a href="/recover">使用恢复码找回密码</a><?php if($register):?><a href="/register">注册账号</a><?php endif?></footer><br><footer><a href="/">← 返回库存首页</a><?=config('app.preview')?'内部预览 · 通知关闭':'管理员与用户共用入口'?></footer>
</main></body></html>
