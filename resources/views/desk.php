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
<link rel="stylesheet" href="/desk-vendor.css?v=b0141aee9e14">
<link rel="stylesheet" href="/desk.css?v=5d02a9231fd3">
<script src="/desk-vendor.js?v=28ae7a9775b1" defer></script>
<script src="/desk.js?v=ac53acc905c3" defer></script>
<?php if ($role === 'admin'): ?>
<link rel="stylesheet" href="/notice-center.css?v=e3c5e728e06c">
<script src="/notice-center.js?v=8e9b79a19fbe" defer></script>
<?php endif ?>
</head>
<body>
<div id="desk" data-name="<?= $uiEsc($name) ?>" data-role="<?= $uiEsc($role) ?>" data-csrf="<?= $uiEsc($csrf) ?>">
<div class="boot">正在打开工作台…</div>
</div>
<form id="end" method="post" action="/logout"><input type="hidden" name="_token" value="<?= $uiEsc($csrf) ?>"></form>
</body>
</html>
