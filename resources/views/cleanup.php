<?php
$target = '/manage/cleanup';
$refresh = $target.($preview ? '?preview=1' : '');
$daysList = [7,14,30,60,90,180,365];
$statuses = [
    'idle'=>'尚无清理记录','queued'=>'等待清理','running'=>'正在清理',
    'done'=>'已完成','failed'=>'未完成','deferred'=>'已延后','cancelled'=>'已取消',
];
$status = $state['status'] ?? 'idle';
$busy = in_array($status, ['queued','running','deferred'], true);
$space = static function (?int $bytes): string {
    if ($bytes === null) return '—';
    if ($bytes === 0) return '0 B';
    $units = ['B','KB','MB','GB','TB'];
    $n = max(0, min(4, (int)floor(log($bytes, 1024))));
    return number_format($bytes / 1024 ** $n, $n < 2 ? 0 : 2).' '.$units[$n];
};
$estimated = static fn(int $n) => $n > 20000 ? '超过 20,000' : number_format($n);
$enabled = $incomplete = $over = $total = 0;
$bytes = array_column($rows, 'bytes');
foreach ($rows as $key => $row) {
    if (!$row['mutable'] || empty($policy['rules'][$key]['enabled'])) continue;
    $enabled++;
    if (!$preview) continue;
    if ($row['expired'] === null) $incomplete++;
    elseif ($row['expired'] > 20000) { $over++; $total += 20000; }
    else $total += $row['expired'];
}
$counts = array_filter($state['counts'] ?? [], static fn($count) => $count > 0);
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?=$preview?'清理预览':'数据清理'?> · VPS 库存监控</title>
    <link rel="stylesheet" href="/ops.css?v=2a612c18e446">
    <link rel="stylesheet" href="/cleanup.css?v=1">
</head>
<body>
<header>
    <div><a class="brand" href="/admin">VPS 库存监控</a> · 管理员后台</div>
    <a href="/admin">← 返回管理后台</a>
</header>
<div class="layout">
<aside>
    <a href="<?=$target?>" class="active" aria-current="page">数据清理</a>
    <a href="/manage/records">日志管理</a>
    <a href="/admin#alerts">投递记录</a>
    <a href="/manage?tab=system">运行与版本</a>
</aside>
<main>
    <div class="row">
        <h1><?=$preview?'清理预览':'数据清理'?></h1>
        <?php if ($preview): ?>
            <a href="<?=$target?>">← 返回清理设置</a>
        <?php else: ?>
            <a class="link" href="<?=$target?>?preview=1">预览待清理记录</a>
        <?php endif ?>
    </div>
    <?php if ($message = session('info')): ?><p class="good" role="status"><?=e($message)?></p><?php endif ?>
    <?php if ($message = session('oops')): ?><p class="danger" role="alert"><?=e($message)?></p><?php endif ?>
    <?php if (isset($errors) && $errors->any()): ?><p class="danger" role="alert"><?=e($errors->first())?></p><?php endif ?>

    <?php if (!$preview || $busy): ?>
    <article>
        <div class="row">
            <h2><?=$busy?'清理进度':'上次清理'?> <span class="tag <?= $status==='failed'?'failed':'' ?>"><?=e($statuses[$status] ?? '状态未知')?></span></h2>
            <a href="<?=$refresh?>">刷新状态</a>
        </div>
        <?php if ($status !== 'idle'): ?>
        <dl class="summary">
            <div><dt>开始时间</dt><dd><?=e($state['started_at'] ?? '—')?></dd></div>
            <div><dt>结束时间</dt><dd><?=e($state['finished_at'] ?? '—')?></dd></div>
            <div><dt>已清理</dt><dd><?=number_format($state['removed'] ?? 0)?> 条</dd></div>
            <div><dt>处理耗时</dt><dd><?=number_format($state['elapsed_ms'] ?? 0)?> 毫秒</dd></div>
        </dl>
        <?php if ($counts): ?>
            <details><summary>查看各类清理数量</summary><ul>
                <?php foreach ($counts as $key=>$count): ?>
                    <li><?=e($rows[$key]['title'] ?? '其他')?>：<?=number_format($count)?> 条</li>
                <?php endforeach ?>
            </ul></details>
        <?php endif ?>
        <?php endif ?>
        <?php if (!empty($state['note'])): ?><p><?=e($state['note'])?></p><?php endif ?>
        <?php if ($busy): ?>
            <form class="row controls" method="post" action="<?=$target?>">
                <?=csrf_field()?><input type="hidden" name="revision" value="<?=e($revision)?>">
                <input type="hidden" name="op" value="cancel">
                <small>取消只会停止后续清理，已经删除的记录无法恢复。</small>
                <button class="red">取消本次清理</button>
            </form>
        <?php endif ?>
    </article>
    <?php endif ?>

    <?php if (!$preview): ?>
    <form method="post" action="<?=$target?>">
        <?=csrf_field()?>
        <input type="hidden" name="revision" value="<?=e($revision)?>">
        <input type="hidden" name="op" value="save">
        <article>
            <div class="row">
                <label class="switch"><input type="checkbox" role="switch" name="enabled" value="1" <?=$policy['enabled']?'checked':''?>>自动清理</label>
                <label class="time">每天开始时间 <input type="time" name="time" required value="<?=e($policy['time'])?>"> <small>北京时间</small></label>
            </div>
            <p>由库存监控任务分批清理，不用额外添加计划任务。库存巡检优先，服务器繁忙时会延后清理。</p>
        </article>
    <?php endif ?>

    <article>
        <div class="row">
            <h2><?=$preview?'预计清理数量':'分类设置'?></h2>
            <small><?=in_array(null,$bytes,true)?'部分记录的占用空间暂时无法统计':'下列记录共占用 '.e($space(array_sum($bytes)))?></small>
        </div>
        <?php if ($preview): ?>
            <p>按已保存的设置预览，不会删除记录。确认后只处理已勾选的类别，即使关闭自动清理也能手动执行。</p>
        <?php else: ?>
            <p>勾选参与清理的类别。只删除超过保留天数的旧记录，不删除账号、订阅和库存变化记录。</p>
        <?php endif ?>
        <table>
            <thead><tr>
                <th scope="col">记录类型</th>
                <th scope="col">当前条数</th>
                <th scope="col">占用空间</th>
                <th scope="col">保留时间</th>
                <th scope="col"><?=$preview?'预计清理（条）':'参与清理'?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $key=>$row):
                $rule = $policy['rules'][$key] ?? [];
                $selected = $row['mutable'] && !empty($rule['enabled']);
            ?>
            <tr>
                <th scope="row"><?=e($row['title'])?><?php if (!empty($row['hint'])): ?><small><?=e($row['hint'])?></small><?php endif ?></th>
                <td data-label="当前条数"><?=$row['count'] === null ? '—' : ($row['approx']?'约 ':'').number_format($row['count'])?></td>
                <td data-label="占用空间"><?=e($space($row['bytes']))?></td>
                <td data-label="保留时间">
                    <?php if (!$row['mutable']): ?>长期保留
                    <?php elseif ($key==='guest_challenges'): ?>到期为止
                    <?php elseif ($preview): ?><?=(int)$rule['days']?> 天
                    <?php else: ?>
                        <select name="rules[<?=e($key)?>][days]" aria-label="<?=e($row['title'])?>保留时间">
                        <?php foreach ($daysList as $days): ?>
                            <option value="<?=$days?>" <?=(int)$rule['days']===$days?'selected':''?>><?=$days?> 天</option>
                        <?php endforeach ?>
                        </select>
                    <?php endif ?>
                </td>
                <td data-label="<?=$preview?'预计清理（条）':'参与清理'?>">
                    <?php if ($preview): ?>
                        <?php if (!$selected): ?><small>不清理</small>
                        <?php elseif ($row['expired']===null): ?><strong>未统计</strong>
                        <?php else: ?><strong><?=e($estimated($row['expired']))?></strong><?php endif ?>
                    <?php elseif (!$row['mutable']): ?><small>不清理</small>
                    <?php else: ?>
                        <label class="choice"><input type="checkbox" name="rules[<?=e($key)?>][enabled]" value="1" aria-label="<?=e($row['title'])?>参与清理" <?=$selected?'checked':''?>></label>
                    <?php endif ?>
                </td>
            </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <p class="fine">占用空间包含索引，清理后数据库可复用空间，磁盘占用不一定马上减少。标有「约」的是估算值，横线表示暂无数据。</p>
        <?php if (!$preview): ?>
            <div class="row controls">
                <small>保存不会立刻删除数据。修改后请先保存，再预览。</small>
                <button>保存设置</button>
            </div>
        <?php endif ?>
    </article>
    <?php if (!$preview): ?>
    </form>
    <?php else: ?>
    <article>
        <?php if ($busy): ?>
            <p>已有任务在处理，请等本次清理结束。</p>
        <?php elseif (!$enabled): ?>
            <p>没有选择参与清理的类别。<a href="<?=$target?>">返回设置</a></p>
        <?php elseif ($incomplete): ?>
            <p class="danger">有 <?=$incomplete?> 类记录未能统计，暂时不能提交。请稍后<a href="<?=$refresh?>">重新预览</a>，或返回设置取消勾选。</p>
        <?php elseif (!$total): ?>
            <h2>暂无需要清理的记录</h2>
            <p>已选类别里没有超过保留期限的记录。</p>
        <?php else: ?>
            <h2>预计清理<?=$over?'超过':''?> <?=number_format($total)?> 条记录</h2>
            <p>数量以实际清理时为准。提交后由库存监控任务分批处理，不用保持页面打开。</p>
            <form method="post" action="<?=$target?>" class="row controls">
                <?=csrf_field()?>
                <input type="hidden" name="revision" value="<?=e($revision)?>">
                <input type="hidden" name="op" value="run">
                <label class="tick"><input type="checkbox" name="confirm" value="1" required>我已核对预览，确认永久删除这些过期记录。</label>
                <button class="remove">提交本次清理</button>
            </form>
        <?php endif ?>
    </article>
    <?php endif ?>
</main>
</div>
</body>
</html>
