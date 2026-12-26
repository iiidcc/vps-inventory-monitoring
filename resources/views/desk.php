<?php
$uiEsc = static fn($x) => htmlspecialchars((string) $x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="referrer" content="same-origin">
<title><?= $role === 'admin' ? '管理后台' : '用户中心' ?> · VPS 库存监控</title>
<link rel="stylesheet" href="/desk-vendor.css?v=bf3bf8dfea80">
<link rel="stylesheet" href="/desk.css?v=b6db228860b3">
<script src="/desk-vendor.js?v=461d8bf30930" defer></script>
<script src="/desk.js?v=a72051bc108e" defer></script>
</head>
<body>
<div id="desk" data-name="<?= $uiEsc($name) ?>" data-role="<?= $uiEsc($role) ?>" data-csrf="<?= $uiEsc($csrf) ?>">
<div class="boot">正在打开工作台…</div>
</div>
<form id="end" method="post" action="/logout"><input type="hidden" name="_token" value="<?= $uiEsc($csrf) ?>"></form>
</body>
</html>
