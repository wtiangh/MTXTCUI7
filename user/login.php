<?php
/**
 * @file login.php
 * @description 用户登录页，玻璃拟态设计，含登录态校验与跳转
 * @author AI
 * @version 1.4.0
 * @date 2026-08-04
 */
declare(strict_types=1);

/**
 * 用户登录页
 * 玻璃拟态设计，与主站 index.php 保持一致
 */
require('../inc/core/common.php');

// 已登录则跳转到用户中心
if($isUserLoggedIn) {
    header('Location: index.php');
    exit;
}

$siteName    = isset($conf['name']) ? $conf['name'] : '图床';
$regEnabled  = is_registration_enabled();
$csrfToken   = csrf_token();
$apiCount    = count(get_api_config());
$defaultPkg  = get_default_package($DB);
$defaultStorageText = '以套餐为准';
if($defaultPkg) {
    $limitBytes = (int)$defaultPkg['storage_limit'];
    if($limitBytes < 0) $defaultStorageText = '不限';
    elseif($limitBytes >= 1073741824) $defaultStorageText = round($limitBytes / 1073741824, 1) . ' GB';
    elseif($limitBytes >= 1048576) $defaultStorageText = round($limitBytes / 1048576) . ' MB';
    elseif($limitBytes >= 1024) $defaultStorageText = round($limitBytes / 1024) . ' KB';
    else $defaultStorageText = $limitBytes . ' B';
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href('../'), ENT_QUOTES, 'UTF-8');?>">
<title>用户登录 - <?php echo htmlspecialchars($siteName);?></title>
<script>try{var t=localStorage.getItem('theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
<link href="../assets/css/ui3.css" rel="stylesheet">
</head>
<body>
<header class="site">
  <div class="wrap nav" id="authNav">
    <a class="logo" href="../index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
    <button class="btn sm burger" type="button" aria-label="展开菜单" data-nav-toggle></button>
    <nav>
      <a href="../index.php">首页</a>
      <a href="../index.php#features">产品功能</a>
      <a href="../index.php#providers">图床接口</a>
      <a href="../api_doc.php">API 文档</a>
      <a href="../guide.php">使用指南</a>
      <a href="../index.php#pricing">套餐配额</a>
    </nav>
    <span class="sp"></span>
    <button class="btn sm" type="button" data-theme-toggle id="themeToggle" aria-label="切换深浅色"></button>
    <a class="btn sm primary" href="register.php">免费注册</a>
  </div>
</header>

<div class="auth">
  <div class="box">
    <div class="brandrow">
      <a class="logo" href="../index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
    </div>

    <div class="seg" style="display:flex;margin-bottom:22px">
      <a class="on" href="login.php" style="flex:1;text-align:center;text-decoration:none">登录</a>
      <a href="register.php" style="flex:1;text-align:center;text-decoration:none">注册</a>
    </div>

    <h2 style="margin:0 0 6px;font-size:24px">欢迎回来</h2>
    <p class="muted small" style="margin:0 0 14px">登录后进入用户中心上传与管理图片。</p>

    <div class="chiprow" style="margin:0 0 20px">
      <span><?php echo (int)$apiCount;?> 个接口</span>
      <span>默认配额 <?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></span>
      <span>API 接入</span>
    </div>

    <form id="loginForm" autocomplete="off">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');?>">
      <div class="field">
        <label class="fl" for="username">用户名</label>
        <input type="text" id="username" name="username" placeholder="请输入用户名" required autofocus autocomplete="username">
      </div>
      <div class="field">
        <label class="fl" for="password">密码</label>
        <input type="password" id="password" name="password" placeholder="请输入密码" required autocomplete="current-password">
      </div>
      <button type="submit" class="btn primary" id="submitBtn" style="width:100%;padding:11px">
        <span>登 录</span>
      </button>
    </form>

    <?php if($regEnabled): ?>
    <p class="small muted" style="text-align:center;margin:16px 0 0">还没有账号？<a href="register.php" style="color:var(--brand-text);font-weight:800">立即注册 →</a></p>
    <?php endif; ?>

    <p class="small" style="text-align:center;margin:18px 0 0">
      <a href="../index.php" class="muted">返回首页</a> ·
      <a href="../guide.php" class="muted">使用指南</a> ·
      <a href="../api_doc.php" class="muted">API 文档</a>
    </p>
  </div>
</div>

<script src="../assets/js/ui3.js"></script>
<script>
var csrfToken = <?php echo json_encode($csrfToken);?>;
var regEnabled = <?php echo $regEnabled ? 'true' : 'false';?>;

// ===== 通知（设计稿 Toast） =====
function notify(msg, type){
  if(window.UI3) UI3.toast(msg);
}

// ===== 回车提交 =====
document.getElementById('password').addEventListener('keypress', function(e){
  if(e.key === 'Enter') document.getElementById('loginForm').requestSubmit();
});

// ===== 登录提交 =====
document.getElementById('loginForm').addEventListener('submit', function(e){
  e.preventDefault();
  var username = document.getElementById('username').value.trim();
  var password = document.getElementById('password').value;
  if(!username || !password){
    notify('请填写用户名和密码', 'warning');
    return;
  }

  var btn = document.getElementById('submitBtn');
  var origHTML = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = '<span>登录中…</span>';

  var fd = new FormData();
  fd.append('username', username);
  fd.append('password', password);
  fd.append('csrf_token', csrfToken);

  fetch('../api/user_api.php?action=login', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(data){
      if(data.code === 0){
        notify(data.msg || '登录成功，即将跳转...', 'success');
        setTimeout(function(){ window.location.href = data.redirect || 'index.php'; }, 1200);
      } else {
        notify(data.msg || '登录失败', 'error');
        btn.disabled = false;
        btn.innerHTML = origHTML;
      }
    })
    .catch(function(err){
      notify('网络错误，请稍后重试', 'error');
      btn.disabled = false;
      btn.innerHTML = origHTML;
    });
});

// 移动端菜单
(function(){
  var t = document.querySelector('[data-nav-toggle]');
  if(t) t.addEventListener('click', function(){ document.getElementById('authNav').classList.toggle('open'); });
})();
</script>
</body>
</html>
