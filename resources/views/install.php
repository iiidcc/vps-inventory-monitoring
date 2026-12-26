<?php
declare(strict_types=1);
/** @var bool $preview @var bool $ready @var array $checks @var string $token @var string $origin */
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$example = static fn(string $value): string => $preview ? 'disabled value="'.$escape($value).'"' : '';
$steps = ['环境检查', '连接数据库', '站点与账号', '确认安装', '完成'];
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= $preview ? '安装演练' : '新站安装' ?> · VPS 库存监控</title>
    <link rel="stylesheet" href="/install.css">
    <script defer src="/install.js"></script>
</head>
<body>
<header>
    <div class="brand"><span class="signal" aria-hidden="true"><i></i><i></i><i></i></span>VPS 库存监控</div>
    <?php if ($preview): ?><a href="/manage?tab=system">返回系统管理</a>
    <?php else: ?><span class="status">HTTPS 安全连接</span><?php endif ?>
</header>
<main>
    <div class="panel">
        <aside>
            <h1>安装向导</h1>
            <p class="sub"><?= $preview ? '站长演练 · 只读' : '首次安装 · 全新站点' ?></p>
            <ol aria-label="安装进度">
                <?php foreach ($steps as $i=>$step): ?>
                <li <?= $i === 0 ? 'aria-current="step"' : '' ?>><span><?= $i+1 ?></span><?= $step ?></li>
                <?php endforeach ?>
            </ol>
            <p class="note">默认关闭消息投递与游客订阅</p>
        </aside>
        <form method="post" action="<?= $preview ? '/manage/install' : '/install' ?>" autocomplete="off" id="wizard" data-preview="<?= (int)$preview ?>">
            <input type="hidden" name="_token" value="<?= $escape($token) ?>">
            <?php if ($preview): ?>
            <div class="banner">只读演练 · 全部资料均为示例，不连接目标库，不写入配置或创建账号。</div>
            <?php endif ?>
            <noscript>请启用浏览器 JavaScript 后刷新本页。</noscript>
            <section>
                <h2 tabindex="-1">检查安装环境</h2>
                <p><?= $preview ? '以下为模拟检查结果，不代表当前服务器配置。' : '请在新目录安装。已有站点请走升级流程，不要覆盖原有配置。' ?></p>
                <ul class="checks">
                    <?php foreach ($checks as [$title, $ok, $reason]): ?>
                    <li><span><?= $escape($title) ?></span>
                        <strong class="<?= $ok ? 'good' : 'bad' ?>"><?= $ok ? '✓ 通过' : '需处理' ?></strong>
                        <?php if (!$ok): ?><small><?= $escape($reason) ?></small><?php endif ?>
                    </li>
                    <?php endforeach ?>
                </ul>
                <?php if (!$ready): ?><a class="button" href="/install">重新检查</a><?php endif ?>
            </section>
            <section hidden>
                <h2 tabindex="-1">连接数据库</h2>
                <p>仅支持本机 MySQL 5.7 或以上版本、InnoDB、utf8mb4。只检查连接和空库，此步不会建表。</p>
                <?php if ($preview): ?>
                <label>选择演练场景<select name="scenario">
                    <option value="empty">全新空库 · 通过检查</option>
                    <option value="occupied">已有数据 · 阻止安装</option>
                    <option value="unavailable">连接失败 · 核对权限</option>
                </select></label>
                <?php endif ?>
                <div class="pair address">
                    <label>数据库主机<select name="db_host" required <?= $preview ? 'disabled' : '' ?>><option>127.0.0.1</option><option>localhost</option><option>::1</option></select></label>
                    <label>端口<input name="db_port" type="number" min="1" max="65535" value="3306" required <?= $preview ? 'disabled' : '' ?>></label>
                </div>
                <label>数据库名<input name="db_name" required maxlength="64" placeholder="为新站单独创建的空库" <?= $example('inventory_demo') ?>></label>
                <label>数据库账号<input name="db_user" required maxlength="32" placeholder="已创建的专属账号，不使用 root" <?= $example('inventory_writer') ?>></label>
                <label>数据库密码<input name="db_pass" type="password" required maxlength="512" autocomplete="new-password" <?= $example('••••••••••••') ?>></label>
            </section>
            <section hidden>
                <h2 tabindex="-1">设置站点与账号</h2>
                <p class="good">✓ <?= $preview ? '模拟空库校验通过' : '连接成功，已确认数据库为空' ?></p>
                <label>站点名称<input name="site" required maxlength="60" value="VPS 库存监控" <?= $preview ? 'disabled' : '' ?>></label>
                <label>HTTPS 站点地址<input type="url" name="url" required readonly value="<?= $escape($origin) ?>"></label>
                <label>首位管理员用户名<input name="admin" required minlength="2" maxlength="80" placeholder="2–80 位文字、数字或 _.@-" <?= $example('demo_owner') ?>></label>
                <div class="pair">
                    <label>管理员密码<input type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password" <?= $example('••••••••••••') ?>></label>
                    <label>确认密码<input type="password" name="repeat" required minlength="8" maxlength="72" autocomplete="new-password" <?= $example('••••••••••••') ?>></label>
                </div>
                <small>至少 8 个字符、最多 72 字节，不含首尾空格。请妥善保管，没有默认密码。</small>
            </section>
            <section hidden>
                <h2 tabindex="-1"><?= $preview ? '核对演练信息' : '确认安装' ?></h2>
                <p>新站将生成独立应用密钥，在确认的空库中创建数据表与首位管理员，并保存私有配置。</p>
                <dl>
                    <dt>站点</dt><dd id="summary-site"></dd>
                    <dt>地址</dt><dd id="summary-url"></dd>
                    <dt>数据库</dt><dd id="summary-database"></dd>
                    <dt>管理员</dt><dd id="summary-admin"></dd>
                    <dt>消息投递</dt><dd>关闭</dd>
                    <dt>游客订阅</dt><dd>关闭</dd>
                </dl>
                <label class="tick"><input type="checkbox" name="confirm" required value="yes">
                    <?= $preview ? '已核对示例信息，完成模拟安装。' : '已核对新站与空库。确认建表、生成 .env并锁定安装。' ?>
                </label>
            </section>
            <section hidden>
                <div class="success" aria-hidden="true">✓</div>
                <h2 tabindex="-1"><?= $preview ? '演练完成' : '安装完成' ?></h2>
                <?php if ($preview): ?>
                <p>没有连接示例数据库、写入配置或创建账号。全新站点安装后将关闭安装入口，站长可从登录页进入后台。</p>
                <a class="button" href="/manage?tab=system">返回系统管理</a>
                <a class="again" href="/manage/install">重新演练</a>
                <?php else: ?>
                <p>安装入口已锁定。请在主机面板备份 <code>.env</code>，收回项目根目录的临时写权限。保留 <code>storage</code> 和 <code>bootstrap/cache</code> 的必要写权限。</p>
                <p>登录后先添加商家与套餐，再到「定时任务」设置检测间隔。按页面提示在宝塔接入一次即可。先核对库存结果，再决定是否开启通知。</p>
                <a class="button" href="/login">登录管理后台</a>
                <?php endif ?>
            </section>
            <p role="alert" hidden></p>
            <div class="actions" <?= !$ready ? 'hidden' : '' ?>>
                <button class="back" type="button" hidden>上一步</button>
                <button type="submit"><?= $preview ? '开始演练' : '下一步：连接数据库' ?></button>
            </div>
        </form>
    </div>
    <footer><?= $preview ? '仅向站长提供演练。真实安装入口位于未配置新站的 /install。' : '请在 20 分钟内完成，刷新后需重新填写。安装期间请勿关闭页面。' ?></footer>
</main>
</body>
</html>
