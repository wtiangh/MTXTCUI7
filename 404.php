<?php
/**
 * @file 404.php
 * @description 404 页面不存在错误页，返回 404 状态码并渲染提示界面
 * @author AI
 * @version 1.5.0
 * @date 2026-12-14
 */
declare(strict_types=1);

http_response_code(404);
require (dirname(__FILE__) . '/header.php');
$siteName404 = isset($conf['name']) ? $conf['name'] : '图床';
$loginUrl404 = 'user/login.php';
$homeUrl404  = './';
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href(), ENT_QUOTES, 'UTF-8');?>">
<title>404 - 页面不存在 - <?php echo htmlspecialchars($siteName404);?></title>
<script>try{var t=localStorage.getItem('theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
<link rel="stylesheet" href="assets/css/ui3.css?v=20261219a">
</head>
<body>
<header class="site">
  <div class="wrap nav">
    <a class="logo" href="<?php echo $homeUrl404;?>">
      <span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span>
      <span><?php echo htmlspecialchars($siteName404, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span>
    </a>
    <span class="sp"></span>
    <button class="btn sm" type="button" data-theme-toggle aria-label="切换深色模式"></button>
    <a class="btn sm" href="<?php echo $loginUrl404;?>">用户登录</a>
  </div>
</header>

<div class="auth">
  <div class="box" style="text-align:center">
    <div style="font:800 72px var(--mono);color:var(--brand-text);line-height:1">404</div>
    <h2 style="margin:10px 0 6px;font-size:24px">页面不存在</h2>
    <p class="muted" style="margin:0 0 20px">你访问的地址可能已被移动或删除。</p>
    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
      <a class="btn primary" href="<?php echo $homeUrl404;?>">返回首页</a>
      <a class="btn" href="guide.php">使用指南</a>
      <a class="btn" href="api_doc.php">API 文档</a>
    </div>
  </div>
</div>

<script src="assets/js/ui3.js?v=20261219a"></script>
</body>
</html>
