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
<link rel="stylesheet" href="/desk.css?v=94fadaeef77f">
<script src="/desk-vendor.js?v=6973ef54b510" defer></script>
<script src="/desk.js?v=fb8fa363c10f" defer></script>
<?php if ($role === 'admin'): ?>
<link rel="stylesheet" href="/notice-center.css?v=b7d468e909d8">
<script src="/notice-center.js?v=853f86db250d" defer></script>
<?php endif ?>
</head>
<body>
<div id="desk" data-name="<?= $uiEsc($name) ?>" data-role="<?= $uiEsc($role) ?>" data-csrf="<?= $uiEsc($csrf) ?>">
<div class="boot">正在打开工作台…</div>
</div>
<form id="end" method="post" action="/logout"><input type="hidden" name="_token" value="<?= $uiEsc($csrf) ?>"></form>
</body>
</html>
