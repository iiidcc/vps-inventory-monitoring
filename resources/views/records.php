<?php $link=fn($p)=>'/manage/records?'.http_build_query(['source'=>$source,'from'=>$from,'to'=>$to,'q'=>$search,'page'=>$p,'expired'=>(int)$expired]); ?>
<!doctype html><html lang="zh-CN"><head><title>日志管理 · VPS 库存监控</title>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/ops.css?v=2a612c18e446"><script src="/records.js?v=1" defer></script></head>
<body><header><div><a class="brand" href="/admin">VPS 库存监控</a> · 日志管理</div><a href="/admin">← 返回管理后台</a></header>
<div class="layout"><aside><?php foreach($sources as $k=>$v):?><a class="<?= $source===$k?'active':'' ?>" href="/manage/records?source=<?=e($k)?>"><?=e($v[0])?></a><?php endforeach?>
<a href="/admin#alerts">投递记录</a><a href="/manage?tab=system">运行与版本</a></aside><main>
<div class="row"><h1><?=e($title)?></h1><span class="pill">共 <?=number_format($total)?> 条 · 第 <?=$page?> / <?=$pages?> 页</span></div>
<?php if(session('info')):?><p class="good"><?=e(session('info'))?></p><?php endif?>
<?php if(isset($errors)&&$errors->any()):?><p class="danger">请先选择过期记录，再勾选确认。</p><?php endif?>
<article><form method="get" class="row">
<input type="hidden" name="source" value="<?=e($source)?>">
<label>关键词<input type="search" name="q" value="<?=e($search)?>" maxlength="64"></label>
<label>从<input type="date" name="from" value="<?=e($from)?>"></label><label>至<input type="date" name="to" value="<?=e($to)?>"></label>
<?php if($mutable):?><label><input type="checkbox" name="expired" value="1" <?=$expired?'checked':''?>> 仅看已过期</label><?php endif?>
<button>查询</button> <a href="/manage/records?source=<?=e($source)?>">重置</a></form></article>
<article><form method="post" action="/manage/records">
<?=csrf_field()?><input type="hidden" name="source" value="<?=e($source)?>"><input type="hidden" name="op" value="remove">
<div style="overflow:auto"><table><thead><tr><?php if($mutable):?><th><input aria-label="全选本页过期记录" type="checkbox" id="all"></th><?php endif?><th>编号</th>
<?php foreach($columns as $c):?><th><?=e($c)?></th><?php endforeach?><th><?=$time==='last_seen'?'最后活跃':'时间'?></th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr>
<?php if($mutable):?><td><input type="checkbox" aria-label="选择 #<?=(int)$r->id?>" name="ids[]" value="<?=(int)$r->id?>" <?=$r->$time&&$r->$time<$cut?'':'disabled'?>></td><?php endif?>
<td>#<?=(int)$r->id?></td><?php foreach($columns as $key=>$label):?><td style="overflow-wrap:anywhere"><?=e($key==='stock'?([0=>'缺货',1=>'有货'][$r->$key]??'未知'):($r->$key??'—'))?></td><?php endforeach?><td><?=e($r->$time)?></td></tr><?php endforeach?>
<?php if(!$total):?><tr><td colspan="7">暂无符合条件的记录</td></tr><?php endif?></tbody></table></div>
<div class="row"><?php if($page>1):?><a href="<?=e($link($page-1))?>">上一页</a><?php endif?><?php if($page<$pages):?><a href="<?=e($link($page+1))?>">下一页</a><?php endif?></div>
<?php if($mutable):?><p>只能删除超过 <?=$days?> 天的检测或设备记录，删除后不可恢复。</p>
<label><input type="checkbox" name="confirm" value="1" required> 确认永久删除所选过期记录</label> <button id="remove" disabled>删除所选</button>
<?php else:?><p>此类日志只读，不参与过期清理。</p><?php endif?></form></article>
<article><h2>检测和设备记录保留策略</h2><form method="post" class="row" action="/manage/records">
<?=csrf_field()?><input type="hidden" name="op" value="policy"><input type="hidden" name="source" value="<?=e($source)?>">
<label>保留天数<select name="days"><?php foreach([30,60,90,180,365] as $d):?><option <?=$d===$days?'selected':''?>><?=$d?></option><?php endforeach?></select></label><button>保存策略</button></form>
<p>保存不触发删除。服务器执行过期清理任务时生效，不会清除订阅、库存事件、投递或审计记录。</p></article>
</main></div></body></html>
