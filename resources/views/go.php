<?php $seconds=max(1,min(10,(int)($s['go_seconds']??3))); ?>
<!doctype html>
<html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
<title><?=e($s['go_title'])?> · VPS 库存监控</title>
<link rel="stylesheet" href="/go.css?v=487633bfb30d"><script defer src="/go.js?v=5448ad682faa"></script></head>
<body><main><div class="brand"><span>V</span> VPS 库存监控</div>
<article><div class="symbol"><svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"><path d="M13 5h6v6M19 5 8 16M10 6H5a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-5"/></svg></div>
<h1><?=e($s['go_title'])?></h1><p class="info"><?=e($s['go_note'])?></p>
<div class="order"><strong><?=e($title)?></strong><div><?=e($shop)?> <span>·</span> <bdi><?=e($host)?></bdi></div></div>
<div class="track"><i id="progress"></i></div><p role="status" id="status" data-seconds="<?=$seconds?>">将在 <?=$seconds?> 秒后前往商家页面</p>
<a class="continue" id="continue" rel="nofollow sponsored noreferrer" href="<?=e($next)?>">立即前往 <span>↗</span></a>
<div class="options"><button type="button" id="pause" hidden>暂停跳转</button><a href="/">返回套餐列表</a></div>
<noscript>自动跳转未启用，请点击“立即前往”。</noscript>
</article><footer>请以商家结算页显示的价格和库存为准。</footer></main></body></html>
