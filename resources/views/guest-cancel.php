<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
<title>取消游客订阅 · VPS 库存监控</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;min-height:100dvh;display:grid;place-items:center;padding:20px;background:#f4f7fb;font:15px/1.7 system-ui,sans-serif;color:#233352}main{width:min(100%,430px);background:white;box-shadow:0 12px 44px #18336210;border:1px solid #e4ebf3;padding:32px;border-radius:16px}small{color:#1862cc;font-weight:600}h1{font-size:24px;margin:16px 0 8px}p{color:#546783;margin:0 0 18px}button,a{font:inherit;padding:10px 16px;border-radius:8px;display:inline-block;text-decoration:none;margin-top:8px}a{color:#365579;border:1px solid #dee5f0}button{background:#1664d7;color:white;border:1px solid #1664d7;cursor:pointer;margin-right:8px}button:disabled{opacity:.6}footer{color:#7b89a1;font-size:13px;margin-top:24px}button[hidden]{display:none}
</style>
<script defer src="/guest-cancel.js?v=31"></script></head>
<body><main><small>VPS 库存监控 / 游客订阅</small>
<h1 id="title">确认取消这条订阅？</h1><p id="detail" role="status">只取消此链接对应的提醒，其他订阅不受影响。确认后会清除这条记录的接收信息。</p>
<button id="cancel" data-csrf="<?=e($csrf)?>" disabled>确认退订</button><a href="/">返回首页</a>
<footer><?= !empty($preview)?'测试站 · 本次操作不会向接收渠道发送消息。':'请勿将个人退订链接分享给他人。' ?></footer>
</main></body></html>
