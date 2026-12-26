<?php
use App\Accounts;
use App\Workspace;
use App\PriceWatch;
function beginOp($op,$id=null,$class='form'){
    echo '<form method="post" action="/workspace" enctype="multipart/form-data" class="'.e($class).'">'.csrf_field().'<input type="hidden" name="op" value="'.e($op).'">';
    if($id!==null)echo '<input type="hidden" name="id" value="'.(int)$id.'">';
}
function fieldOp($k,$label,$v='',$type='text',$extra=''){
    echo '<label>'.e($label).'<input type="'.e($type).'" name="'.e($k).'" value="'.e($v).'" '.$extra.'></label>';
}
function chkOp($k,$label,$value=1,$checked=false){
    echo '<label class="tick"><input type="checkbox" name="'.e($k).'" value="'.e($value).'" '.($checked?'checked':'').'>'.e($label).'</label>';
}
function selectOp($k,$label,$options,$sel=null){
    echo '<label>'.e($label).'<select name="'.e($k).'">';
    foreach($options as $id=>$s)echo '<option value="'.e($id).'" '.((string)$id===(string)$sel?'selected':'').'>'.e($s).'</option>';
    echo '</select></label>';
}
function finishOp($name='保存',$warn=false){
    echo '<button type="submit"'.($warn?' class="red" data-confirm="1"':'').'>'.e($name).'</button></form>';
}
function titleOp($raw){return trim(html_entity_decode(strip_tags((string)$raw),ENT_QUOTES|ENT_HTML5,'UTF-8'));}
function gridOp($header,$lines){
    echo '<div class="scroll"><table><thead><tr>';
    foreach($header as $c)echo '<th>'.e($c).'</th>';
    echo '</tr></thead><tbody>';
    $empty=true;foreach($lines as $line){
        echo '<tr>';foreach($line as $v)echo '<td>'.e($v??'—').'</td>';echo '</tr>';$empty=false;
    }
    if($empty)echo '<tr><td colspan="'.count($header).'">暂无记录</td></tr>';
    echo '</tbody></table></div>';
}
?>
<!doctype html><html lang="zh-CN"><head>
<meta name="viewport" content="width=device-width,initial-scale=1"><meta charset="utf-8">
<title><?=e($tabs[$tab])?> · VPS 库存监控</title>
<link rel="stylesheet" href="/ops.css?v=2a612c18e446"><script src="/ops.js?v=66c0221cce7e" defer></script></head>
<body>
<header><div><a class="brand" href="/">VPS 库存监控</a> <span><?= $admin?'运营管理':'个人设置'?></span></div>
<a href="<?=$admin?'/admin':'/user'?>">← 返回<?=$admin?'管理后台':'用户中心'?></a></header>
<div class="layout"><aside><?php foreach($tabs as $k=>$label):?>
<a class="<?= $tab===$k?'active':'' ?>" href="/<?=e($area)?>?tab=<?=e($k)?>"><?=e($label)?></a>
<?php endforeach?></aside>
<main><div class="row"><h1><?=e($tabs[$tab])?></h1>
<span class="pill"><?=config('app.preview')?'独立测试站 · 投递关闭':(config('app.alerts_enabled')?'正式站':'正式站 · 投递关闭')?></span></div>
<?php if($ok=session('info')):?><p class="good"><?=e($ok)?></p><?php endif?>
<?php if($msg=session('oops')):?><p class="danger"><?=e($msg)?></p><?php endif?>
<?php if($review=session('review')):?>
<article><h2>变更预览 · <?=count($review['rows'])?> 条</h2><p>请核对清单。草稿十分钟内有效，未确认不会写入。</p>
<?php gridOp(['名称','原地址 / 商家编号','新地址'],array_map(fn($x)=>[titleOp($x['name']??''),$x['old']??$x['vendor_id'],$x['buy']],$review['rows']));
beginOp($review['action']);fieldOp('ticket','',$review['token'],'hidden');fieldOp('count','输入上面的变更条数','','number','required');finishOp('确认整批提交',true);?>
</article>
<?php endif?>
<?php if($tab==='reports'):?>
<section class="stats"><?php foreach($stats as $k=>$val):?><article><small><?=e($k)?></small><strong><?=number_format($val)?></strong></article><?php endforeach?></section>
<article><h2>商家检测 · 近 7 天</h2><?php gridOp(['商家','已判定 / 总数','成功率','平均耗时'], $uptime->map(fn($v)=>[$v->name,$v->success.' / '.$v->total,round($v->success*100/$v->total,1).'%',$v->ms.' ms']));?></article>
<article><h2>订阅与转化</h2><p>按订阅量排序。仅统计前往商家页面的点击，不代表订单；测试站不计推广点击。</p>
<?php gridOp(['套餐','订阅人数','近 30 天补货','累计点击'], $items->sortByDesc(fn($p)=>$subs[$p->id]??0)->map(fn($p)=>[titleOp($p->name),$subs[$p->id]??0,$change[$p->id]??0,$hits[$p->id]??0]));?></article>
<article><h2>投递结果</h2><?php gridOp(['渠道','状态','次数'],$counts->map(fn($r)=>[$r->channel,$r->status,$r->n]));?></article>
<?php elseif($tab==='channels'):?>
<article><h2>通知正文预览</h2><p>仅渲染模板，不进行网络投递。所有购买地址收口到本站 GO 页面。</p>
<?php beginOp('preview_notice');selectOp('id','选择套餐',$items->map(fn($p)=>titleOp($p->name)));finishOp('生成预览');?>
<?php if($sample=session('sample')):?><pre><?=e($sample)?></pre><?php endif?></article>
<article><h2>配置状态</h2><p>只检查当前字段格式，不代表能够送达。用户接收方式由个人设置控制。</p>
<?php gridOp(['渠道','本地校验'],collect($channelCheck)->map(fn($d,$c)=>[$c,$d['message']]));?></article>
<article><h2>公共渠道与机器人</h2><p>配置加密保存，不回显原值。留空即保留，勾选清除后需重新配置。SMTP 由服务器环境配置。测试站无需填写正式密钥。</p>
<?php beginOp('secrets');foreach(Workspace::SECRET_LABELS as $k=>$label){
   fieldOp($k,$label.(in_array($k,$saved,true)?' · 已保存':''),'','password','autocomplete="new-password"');
   if(in_array($k,$saved,true))chkOp('forget[]','清除此项',$k);
}finishOp('加密保存',true);?></article>
<?php elseif($tab==='groups'):?>
<article><h2>新增或更新权限组</h2><p>同名组保存后更新整组权限。普通用户分组不会授予管理员权限。分组管理员默认有只读套餐权限；账号管理和本页仅限未受限的主管理员。</p>
<?php beginOp('group');fieldOp('name','组名','','text','required maxlength="90"');
foreach(Accounts::CAPS as $k=>$s)chkOp('caps[]',$s,$k);finishOp('保存组',true);?>
<?php foreach($groups as $g):?><div class="row"><div><b><?=e($g->name)?></b><p><?=e(implode(' / ',array_intersect_key(Accounts::CAPS,array_flip(json_decode($g->capabilities,true))))?:'仅查看')?></p></div>
<?php beginOp('dropgroup',$g->id,'inline');finishOp('删除空组',true);?></div><?php endforeach?></article>
<article><h2>分配账号</h2><p>先将新账号分组，再按需设为管理员。当前账号及锁定的原始账号不能被重新分配。</p>
<?php if(!count($people)):?><p>暂无可分组的其他账号。</p><?php endif?>
<?php foreach($people as $p){
    beginOp('assign',$p->id);selectOp('group_id',$p->name.' · '.($p->role==='admin'?'管理员':'普通用户'),[0=>'未分组']+$groups->pluck('name','id')->all(),$membership[$p->id]??0);
    finishOp('更新并注销该账号的旧会话',true);
}?></article>
<?php elseif($tab==='sessions'):?>
<article><h2>我的在线设备</h2><?php foreach($devices as $dev):?><div class="row"><div><b><?=e($dev->client)?></b> · 最近活动 <?=e($dev->last_seen)?></div><?php if($dev->id===session('device_id')):?>当前设备<?php else:beginOp('revoke',$dev->id,'inline');finishOp('注销',true);endif?></div><?php endforeach?></article>
<article><h2>最近 100 条登录记录</h2><?php gridOp(['时间','账号','事件'],$logins->map(fn($l)=>[$l->created_at,$l->name,$l->entry]));?></article>
<?php elseif($tab==='recover'):?>
<article><h2>一次性恢复码</h2><p>用于忘记密码时自助重设，无需邮件。重新生成时，原恢复码作废。勿将恢复码发到聊天中。</p>
<?php if($code=session('code')):?><p>仅本次显示，请自行妥善保存。</p><pre><?=e($code)?></pre><?php endif?>
<?php beginOp('recovery');fieldOp('password','验证当前密码','','password','autocomplete="current-password" required');finishOp('生成新恢复码',true);?></article>
<?php elseif($tab==='preferences'):?>
<article><h2>分套餐设置提醒</h2><p>请先在用户中心订阅。金额使用该套餐币种，只有商家配置了相应周期的价格采集规则，才有可比较的价格。未选渠道时沿用全局偏好。</p>
<?php if(!$items->count()):?><a href="/user#products">浏览套餐并订阅 →</a><?php endif?></article>
<?php foreach($items as $p):$r=$rules[$p->id]??null;?>
<article><h2><?=e(titleOp($p->name))?></h2>
<?php beginOp('subscription',$p->id);
foreach(['restock'=>'确认补货','price_drop'=>'价格下降'] as $k=>$val){
    fieldOp($k,'',0,'hidden');chkOp($k,$val,1,$r->$k??($k==='restock'));
}
selectOp('period','计费周期',PriceWatch::PERIODS,$r->period??'yearly');
fieldOp('threshold','提醒阈值 · '.$p->currency.'（选填）',$r->threshold??'','number','min="0.0001" step="0.0001"');
foreach(['tg'=>'Telegram','ft'=>'Server 酱','email'=>'邮件','bark'=>'Bark','pushplus'=>'PushPlus'] as $key=>$text)chkOp('channels[]',$text,$key,in_array($key,explode(',',$r->channels??'')));
finishOp('保存此套餐偏好');?></article><?php endforeach?>
<?php elseif($tab==='catalog'):?>
<article><h2>新增字典项</h2><p>供多周期价格页选择。删除字典项不会改动已有套餐。</p><?php beginOp('dictionary');selectOp('kind','类型',Workspace::DICT);fieldOp('label','名称','','text','required');finishOp('添加');?></article>
<?php foreach(Workspace::DICT as $kind=>$label):?><article><h2><?=e($label)?></h2>
<?php foreach($terms[$kind]??[] as $d){beginOp('dropdict',$d->id,'inline');echo '<span>'.e($d->label).'</span>';finishOp('移除',true);} if(empty($terms[$kind]))echo '<p>尚未添加字典项。</p>';?></article><?php endforeach?>
<?php elseif($tab==='pricing'):?>
<article><h2>选择套餐</h2><form method="get" action="/manage" class="form"><input type="hidden" name="tab" value="pricing"><?php selectOp('id','套餐',$items->map(fn($r)=>titleOp($r->name)),$selected->id??0);?><button>打开</button></form></article>
<?php if($selected):?>
<article><h2><?=e(titleOp($selected->name))?></h2><p>扩展价格独立保存，不覆盖原首页月价和年价。自动采集值另存为历史序列，不与手填价格混用。</p>
<?php beginOp('metadata',$selected->id);
foreach(Workspace::DICT as $k=>$label){
    $col=$k==='tag'?'tags':$k;fieldOp($col,$label,$meta->$col??$selected->$col??'','text','list="terms-'.$k.'"');
    echo '<datalist id="terms-'.$k.'">';foreach($terms[$k]??[] as $item)echo '<option value="'.e($item->label).'">';echo '</datalist>';
}
$cycles=json_decode($meta->cycle_prices??'{}',true);
foreach(PriceWatch::PERIODS as $k=>$label)fieldOp($k,$label.' · '.$selected->currency,$cycles[$k]??'','number','min="0.0001" step="0.0001"');
finishOp('保存计费和分类信息');?></article>
<article><h2>自动采价记录</h2><?php gridOp(['时间','周期','价格','币种'],$samples->map(fn($row)=>[$row->created_at,PriceWatch::PERIODS[$row->period],$row->amount,$row->currency]));?></article>
<?php endif?>
<?php elseif($tab==='affiliate'):?>
<article><h2>批量替换推广编号</h2><p>仅处理白名单内、PID 一致的标准搬瓦工推广链接。保留其余参数。先比较差异，再确认提交。</p>
<?php beginOp('aff_preview');selectOp('vendor_id','商家',$vendors->pluck('name','id'));fieldOp('aff','新的数字 AFF 编号','','text','required inputmode="numeric"');finishOp('生成差异预览');?></article>
<?php elseif($tab==='import'):?>
<article><h2>Excel 导入与导出</h2><p>下载现有表格作为模板。仅支持单表、无公式的 XLSX，最多 500 行、4 MiB。只新增，不覆盖，导入后默认不展示、不监控、不通知。</p>
<a class="link" href="/manage/products.xlsx">下载套餐表格 ↓</a>
<?php beginOp('xlsx');fieldOp('xlsx','选择工作簿','','file','accept=".xlsx" required');finishOp('校验并预览');?></article>
<?php elseif($tab==='system'):?>
<article><h2>版本与调度</h2><p>版本 <?=e($releases['version']??'开发快照')?> · Laravel <?=e(app()->version())?> · PHP <?=e(PHP_VERSION)?></p>
<p>最近一条库存检测 <?=e($checks??'暂无')?>。<?=config('app.preview')?'测试站无常驻任务，不能自动对外投递。':'投递由生产策略控制。'?> 待处理任务：<?=e($pending)?></p>
<?php gridOp(['任务','开始','完成','最近结果'],$tasks->map(fn($r)=>[$r->task,$r->started_at,$r->finished_at,$r->stats]));?></article>
<?php if(config('app.preview')):?><article><h2>测试站更新</h2>
<p>仅显示维护端核准的测试包。网页不接受程序文件或下载网址。维护端复核后才会安装，写入前备份代码，不覆盖配置和数据库。</p>
<?php if(!empty($offer)):?>
<h3><?=e($offer['from'])?> → <?=e($offer['version'])?></h3>
<p><?=e($offer['note']??'')?> · SHA-256：<code style="overflow-wrap:anywhere"><?=e($offer['sha256'])?></code></p>
<?php if($queued):?><p>已申请 · 等待维护端复核</p><?php beginOp('cancel_update');fieldOp('sha256','',$offer['sha256'],'hidden');finishOp('撤回申请');?>
<?php else: beginOp('queue_update');fieldOp('sha256','',$offer['sha256'],'hidden');fieldOp('version','确认目标版本号','','text','required');finishOp('申请升级测试站',true);endif;?>
<?php else:?><p>当前没有待安装的核准版本。</p><?php endif?></article><?php endif?>
<article><h2>清理过期数据</h2><p>仅清理过期检测和设备记录，不删除库存事件、账号、订阅和操作日志。</p>
<?php beginOp('prune');selectOp('days','保留天数',[30=>30,60=>60,90=>90,180=>180,365=>365],90);finishOp('清理过期记录',true);?></article>
<?php endif?>
</main></div></body></html>
