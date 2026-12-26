<?php
// Match the existing homepage. The old template's hidden account forms are
// intentionally removed: the separate user centre owns subscription actions.
$defaults = require __DIR__.'/../defaults.php';
$s = array_replace($defaults, (array) $settings);
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$link = static function ($raw) use ($e) {
    $url = trim((string) $raw);
    return preg_match('~^https?://~i', $url) && filter_var($url, FILTER_VALIDATE_URL)
        && !str_contains($url, chr(92)) && !isset(parse_url($url)['user'])
        && !preg_match('~(?:/aff\.php|[?&](?:aff|affiliate|ref)=)~i', rawurldecode($url)) ? $e($url) : '#';
};
$image = static function ($value): string {
    $path = trim((string)$value);
    return preg_match('~^/static/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*\.(?:png|jpe?g|gif|webp|ico)$~D', $path) ? $path : '';
};
$zone = new DateTimeZone('Asia/Shanghai');
$campaignDate = static function ($value) use ($zone) {
    $text = str_replace('T', ' ', trim((string)$value));
    if ($text === '') return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $text, $zone);
    return $date && $date->format('Y-m-d H:i') === $text ? $date : false;
};
$start = $campaignDate($s['campaign_start']);
$end = $campaignDate($s['campaign_end']);
$now = new DateTimeImmutable('now', $zone);
$active = ($start === null || ($start && $now >= $start)) && ($end === null || ($end && $now < $end));
$labels = ['name'=>'套餐','cpu'=>'CPU','ram'=>'内存','disk'=>'硬盘','bandwidth'=>'带宽','flow'=>'每月流量',
    'route'=>'可选机房','yearly'=>'年付价格','ceping'=>'测速网站','stock'=>'库存状态','buy'=>'优惠链接',
    'vendor'=>'商家','place'=>'地区','monthly'=>'月付价格','frame'=>'架构','ip4'=>'IPv4','ip6'=>'IPv6','remark'=>'备注'];
$order = array_map('trim', explode(',', (string)$s['columns']));
if (!array_intersect($order, array_keys($labels))) $order = explode(',', $defaults['columns']);
$columns = ['name'=>$labels['name']];
foreach ($order as $key) if (isset($labels[$key])) $columns[$key] = $labels[$key];
$shown = [];
foreach ($vendors as $v) {
    $v = (array) $v;
    if (($v['enabled'] ?? 1) && ($v['visible'] ?? 1) && !empty($v['id'])) $shown[(int) $v['id']] = $v;
}
$vendor = (int) $vendor;
$current = $shown[$vendor] ?? null;
$single = $current ?: (count($shown) === 1 ? reset($shown) : null);
$brand = $single['name'] ?? 'VPS';
$legacy = ($single && in_array($single['slug'] ?? '', ['bwh','bandwagonhost'], true)) || $brand === '搬瓦工';
$title = $s['title'];
if ($vendor && !$legacy) $title = $brand.'库存状态实时监控';
$seoTitle = $vendor && !$legacy ? $title : ($s['seo_title'] ?: $title);
$coupon = (!$legacy && $single) ? (string) ($single['coupon'] ?? '') : (string) $s['coupon'];
if ($current && !empty($current['coupon'])) $coupon = $current['coupon'];
$offerLink = ($legacy || !$single) && trim((string)$s['coupon_url']) !== '';
$discount = (!$legacy && $single) ? ($single['discount'] ?? '') : $s['discount'];
$banner = $s['announcement'];
if (!$legacy && $single) $banner = $single['announcement'] ?? ($coupon !== '' ? '{vendor}优惠码：{coupon}' : '');
$banner = strtr($banner, ['{vendor}' => $brand, '{coupon}' => $coupon, '{discount}' => $discount]);
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?= $e($seoTitle) ?></title>
    <meta name="keywords" content="<?= $e($s['seo_keywords']) ?>">
    <meta name="description" content="<?= $e($s['seo_description']) ?>">
    <?php if ($icon = $image($s['favicon_path'])): ?><link rel="icon" href="<?= $e($icon) ?>"><?php endif ?>
    <link rel="stylesheet" href="/home.css?v=b9de303a3be7">
    <script src="/home.js?v=1f328891970d" defer></script>
</head>
<body>
<header>
    <?php if ($active && $s['show_announcement'] && $banner !== ''): ?>
    <div class="new-promotion"><?= $e($banner) ?></div>
    <?php endif ?>
    <h1><?php if ($logo = $image($s['logo_path'])): ?><img class="siteLogo" src="<?= $e($logo) ?>" alt=""><?php endif ?><?= $e($title) ?></h1>
    <?php if ($s['show_links'] && ($legacy || !$single)): ?>
    <p><strong><a href="<?= $link($s['recommend_url']) ?>" target="_blank" rel="noopener"><?= $e($brand) ?>便宜套餐推荐</a> - <a href="<?= $link($s['tutorial_url']) ?>" target="_blank" rel="noopener"><?= $e($brand) ?>新手购买教程</a> - 补货通知微信群：<a href="<?= $link($s['group_url']) ?>" target="_blank" rel="external nofollow noopener"><?= $e($s['group_label']) ?></a></strong></p>
    <?php endif ?>
    <?php if ($active && $s['show_coupon'] && $coupon !== ''): ?>
    <p><strong><span class="mid red"><?= $e($brand) ?> <?= $e($s['coupon_year']) ?> 最新优惠码：</span><button type="button" id="coupon" class="btn warning" value="<?= $e($coupon) ?>" title="点击复制优惠码"><?= $e($coupon) ?>(点击复制)</button><span class="mid"><?php if ($discount !== ''): ?>（优惠 <?= $e($discount) ?>）<?php endif ?><?php if ($offerLink): ?>🎁<a href="/go/coupon" target="_blank" rel="noopener noreferrer">立即使用优惠码 &gt;&gt;</a><?php endif ?></span></strong></p>
    <?php endif ?>
    <?php if ($s['note'] !== ''): ?><p><?= $e($s['note']) ?></p><?php endif ?>
    <?php if ($s['show_vendors']): ?>
    <nav><a href="/">全部商家</a><?php foreach ($shown as $item): ?> · <a href="/vendor/<?= rawurlencode($item['slug']) ?>"><?= $e($item['name']) ?></a><?php endforeach ?></nav>
    <?php endif ?>
</header>
<main>
    <?php if ($s['show_filters']): ?>
    <div class="filters" role="group" aria-label="筛选套餐">
        <select id="stockFilter" aria-label="库存状态"><option value="">全部状态</option><option value="yes">有货</option><option value="no">缺货</option><option value="other">待核实或暂停</option></select>
        <select id="placeFilter" aria-label="地区或机房"><option value="">全部地区 / 机房</option></select>
        <select id="tagFilter" aria-label="套餐标签"><option value="">全部标签</option><option value="hot">热销</option><option value="featured">推荐</option></select>
        <label>年付 <input id="minPrice" type="number" min="0" step="0.01" placeholder="最低" aria-label="最低年付价格"> – <input id="maxPrice" type="number" min="0" step="0.01" placeholder="最高" aria-label="最高年付价格"></label>
        <button id="resetFilters" type="button" class="btn info">重置筛选</button>
    </div>
    <?php endif ?>
    <div class="toolbar">
        <?php if ($s['show_user']): ?>
        <div><a href="/user">用户中心</a><?php if ($role === 'admin'): ?> · <a href="/admin">管理后台</a><?php endif ?></div>
        <?php endif ?>
        <input id="search" type="text" placeholder="搜索" aria-label="搜索套餐">
        <button class="btn" type="button" id="refresh" title="刷新" aria-label="刷新"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M13 3a7 7 0 0 0-12 4h2a5 5 0 0 1 8.6-2.6L10 6h5V1ZM3 13a7 7 0 0 0 12-4h-2a5 5 0 0 1-8.6 2.6L6 10H1v5Z"/></svg></button>
    </div>
    <div class="scroller" tabindex="0">
        <table id="table" data-vendor="<?= $vendor ?>" data-vendors="<?= $e(json_encode(array_column($shown, 'name', 'id'), JSON_INVALID_UTF8_SUBSTITUTE)) ?>" data-soldout="<?= (int) $s['show_soldout'] ?>" data-time="<?= (int) $s['show_time'] ?>">
            <thead><tr><?php foreach ($columns as $key=>$caption): ?><th scope="col" data-key="<?= $e($key) ?>"><?= $e($caption) ?></th><?php endforeach ?></tr></thead>
            <tbody aria-live="polite"><tr><td colspan="<?= count($columns) ?>">正在加载数据，请稍候…</td></tr></tbody>
        </table>
    </div>
    <footer>
        <?php if ($legacy && $s['footer_link_1'] && $s['footer_link_2'] && $s['footer_link_3']): ?>Power By <a href="<?= $link($s['footer_link_1']) ?>" target="_blank" rel="noopener">搬瓦工</a> / <a href="<?= $link($s['footer_link_2']) ?>" target="_blank" rel="noopener">搬瓦工中文网</a> / <a href="<?= $link($s['footer_link_3']) ?>" target="_blank" rel="noopener">搬瓦工官网中文版</a><?php endif ?>
        <?php if ($s['footer'] !== ''): ?><p>&copy; <?= $e($s['footer']) ?> <a href="/"><?= $e($title) ?></a><b>✔</b> 保留所有权利.</p><?php endif ?>
        <?php if (trim((string)$s['icp_number']) !== ''): ?><p><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer"><?= $e($s['icp_number']) ?></a></p><?php endif ?>
    </footer>
</main>
</body>
</html>
