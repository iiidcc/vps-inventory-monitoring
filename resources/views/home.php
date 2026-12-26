<?php
// Render neither the form nor its CSRF token when guest subscriptions are unavailable.
$guestNames = ['email'=>'邮箱','telegram'=>'Telegram','bark'=>'Bark','serverchan'=>'Server酱','pushplus'=>'PushPlus'];
$guestChannels = array_intersect_key($guestNames, array_flip($guest['channels'] ?? []));
$guestPreview = ($guest['preview'] ?? null) === true;
$guestLive = ($guest['live'] ?? null) === true;
$guestOn = $role === 'guest' && !empty($guest['enabled']) && $guestPreview !== $guestLive
    && !empty($guest['csrf']) && $guestChannels;
if ($guestOn && $guestPreview) {
    $samples = [
        'email'=>['guest-@n@example.com','仅使用示例邮箱，不会实际发信。'],
        'telegram'=>['99999999@n','填写 5 至 16 位数字（首位非 0），不是用户名或机器人令牌。'],
        'bark'=>['demo_bark_@n','仅填写设备 Key，不要粘贴完整推送地址。'],
        'serverchan'=>['SCTdemo_@n','以 SCT 开头，请勿使用真实密钥。'],
        'pushplus'=>['DEMODEMODEMODEMODEMODEMO@n','填写 32 位英文字母或数字，请勿使用真实令牌。']
    ];
}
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
    <link rel="stylesheet" href="/home.css?v=ea2104d75c23">
    <script src="/home.js?v=a21b73f3e0af" defer></script>
</head>
<body>
<header>
    <?php if ($active && $s['show_announcement'] && $banner !== ''): ?>
    <div class="new-promotion"><?= $e($banner) ?></div>
    <?php endif ?>
    <h1><?php if ($logo = $image($s['logo_path'])): ?><img class="siteLogo" src="<?= $e($logo) ?>" alt=""><?php endif ?><?= $e($title) ?></h1>
    <?php if ($s['show_links'] && ($legacy || !$single)): ?>
    <p><strong><a href="<?= $link($s['recommend_url']) ?>" target="_blank" rel="noopener"><?= $e($brand) ?>便宜套餐推荐</a> - <a href="<?= $link($s['tutorial_url']) ?>" target="_blank" rel="noopener"><?= $e($brand) ?>新手购买教程</a> - 补货通知微信群：<a href="<?= $link($s['group_url']) ?>" target="_blank" rel="external nofollow noopener" title="给机器人发搬瓦工自动拉群"><?= $e($s['group_label']) ?></a></strong></p>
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
        <?php if ($legacy): ?>Power By <a href="<?= $link($s['footer_link_1']) ?>" target="_blank" rel="noopener">搬瓦工</a> / <a href="<?= $link($s['footer_link_2']) ?>" target="_blank" rel="noopener">搬瓦工中文网</a> / <a href="<?= $link($s['footer_link_3']) ?>" target="_blank" rel="noopener">搬瓦工官网中文版</a><?php endif ?>
        <?php if ($s['footer'] !== ''): ?><p>&copy; <?= $e($s['footer']) ?> <a href="/"><?= $e($title) ?></a><b>✔</b> 保留所有权利.</p><?php endif ?>
        <?php if (trim((string)$s['icp_number']) !== ''): ?><p><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer"><?= $e($s['icp_number']) ?></a></p><?php endif ?>
    </footer>
</main>
<?php if ($guestOn): ?>
<dialog id="guestDialog" aria-labelledby="gTitle" aria-describedby="gPlan gNotice" data-csrf="<?= $e($guest['csrf']) ?>" data-mode="<?= $guestPreview?'preview':'live' ?>">
    <div class="gHeading">
        <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 10a7 7 0 1 1 14 0c0 3 2 5 2 7H3c0-2 2-4 2-7ZM9 20a4 4 0 0 0 6 0"/></svg>
        <h2 id="gTitle" tabindex="-1">免注册订阅</h2>
        <button type="button" id="gClose" aria-label="关闭订阅窗口">×</button>
    </div>
    <div class="gContent">
        <p id="gPlan"></p>
        <p id="gNotice"><?= $guestPreview?'内网预览 · 仅使用模拟信息，不会发送通知，也不验证渠道归属。':'无需注册。只向你选择的渠道发送验证码和订阅提醒，确认后生效，可随时退订。' ?></p>
        <form id="gForm" method="dialog" autocomplete="off">
            <label for="gChannel">通知渠道</label>
            <select id="gChannel">
                <?php foreach ($guestChannels as $key=>$caption): ?>
                <option value="<?= $e($key) ?>"<?php if ($guestPreview): ?> data-sample="<?= $e($samples[$key][0]) ?>" data-hint="<?= $e($samples[$key][1]) ?>"<?php endif ?>><?= $e($caption) ?></option>
                <?php endforeach ?>
            </select>
            <div class="gInline">
                <label id="gLabel" for="gTarget">接收地址</label>
                <?php if ($guestPreview): ?><button type="button" class="gText" id="gSample">填入示例</button><?php endif ?>
            </div>
            <input id="gTarget" type="text" required spellcheck="false" autocomplete="off" autocapitalize="off" aria-describedby="gHint">
            <small id="gHint"></small>
            <fieldset>
                <legend>提醒条件 <small>可多选</small></legend>
                <div class="gSplit">
                    <label><input type="checkbox" id="gStock"> 补货提醒</label>
                    <label><input type="checkbox" id="gPrice"> 降价提醒</label>
                </div>
            </fieldset>
            <div id="gExtra" class="gSplit" hidden>
                <label>计费周期<select id="gPeriod"><option value="yearly">年付</option><option value="monthly">月付</option></select></label>
                <label><span id="gAmountLabel">价格上限</span><input type="text" id="gAmount" inputmode="decimal" maxlength="17" placeholder="留空即任意降价"></label>
            </div>
            <div class="gActions">
                <a id="gLogin" href="/user">已有账号？登录订阅</a>
                <button type="submit" id="gSend"><?= $guestPreview?'获取测试码':'发送验证码' ?></button>
            </div>
        </form>
        <form id="gVerify" method="dialog" autocomplete="off" hidden>
            <?php if ($guestPreview): ?>
            <div class="gProof">
                <div>测试码 <strong id="gSampleCode"></strong></div>
                <button type="button" id="gFill" class="gText">填入测试码</button>
            </div>
            <label for="gCode">输入 6 位测试码</label>
            <?php else: ?>
            <div class="gProof" id="gSent" role="status"></div>
            <label for="gCode">输入 6 位验证码</label>
            <?php endif ?>
            <input id="gCode" type="text" inputmode="numeric" maxlength="6" autocomplete="<?= $guestPreview?'off':'one-time-code' ?>" required pattern="[0-9]{6}" placeholder="6 位数字" aria-describedby="gExpiry">
            <small id="gExpiry"></small>
            <div class="gActions">
                <button class="gText" type="button" id="gBack">返回修改</button>
                <button type="submit" id="gSubmit">确认订阅</button>
            </div>
        </form>
        <div id="gDone" hidden>
            <p id="gResult"></p>
            <label for="gLink">专属退订链接</label>
            <input id="gLink" type="text" readonly>
            <small id="gCopyHint" role="status">请妥善保存。持有此链接的人可以取消这条订阅。</small>
            <?php if ($guestPreview): ?><details id="gPreviewDetails" hidden><summary>查看提醒示例</summary><p id="gPreviewText"></p></details><?php endif ?>
            <div class="gActions">
                <a id="gCancelSub" rel="noreferrer" href="/">前往退订</a>
                <button type="button" id="gCopy">复制退订链接</button>
            </div>
        </div>
        <div id="gError" role="alert"></div>
    </div>
</dialog>
<?php endif ?>
</body>
</html>
