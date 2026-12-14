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
<link href="../assets/css/ui3-icons.css" rel="stylesheet">
<link href="../assets/css/ui3.css" rel="stylesheet">
<link href="../assets/css/ui3-legacy.css" rel="stylesheet">
</head>
<body>
<header class="site auth-header">
  <div class="wrap nav" id="authNav">
    <a class="logo" href="../index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
    <button class="btn sm burger" type="button" aria-label="展开菜单" data-auth-toggle><i class="mdi mdi-menu"></i></button>
    <nav>
      <a href="../index.php">首页</a>
      <a href="../index.php#features">产品功能</a>
      <a href="../index.php#providers">图床接口</a>
      <a href="../guide.php">使用指南</a>
      <a href="../api_doc.php">API 文档</a>
      <a href="../index.php#pricing">套餐配额</a>
    </nav>
    <span class="sp"></span>
    <button class="btn sm" id="themeToggle" type="button" title="切换主题" aria-label="切换深浅色"><i class="mdi mdi-weather-night"></i></button>
  </div>
</header>

<div class="orb o1"></div>
<div class="orb o2"></div>
<div class="orb o3"></div>

<div class="login-wrap">
  <div class="login-card">
    <div class="brand-area">
      <div class="brand-logo"><?php echo htmlspecialchars(mb_substr($siteName, 0, 1, 'UTF-8'));?></div>
      <div class="brand-name"><?php echo htmlspecialchars($siteName);?></div>
    </div>
    <div class="seg auth-tabs">
      <a class="on" href="login.php">登录</a>
      <a class="" href="register.php">注册</a>
    </div>
    <h1 class="login-title">欢迎回来</h1>

    <div class="auth-perks" aria-label="平台特性">
      <span><i class="mdi mdi-image-multiple-outline"></i><?php echo (int)$apiCount;?> 个图床</span>
      <span><i class="mdi mdi-harddisk-outline"></i>默认 <?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></span>
      <span><i class="mdi mdi-api"></i>API 接入</span>
    </div>

    <form id="loginForm" autocomplete="off">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');?>">
      <div class="form-group">
        <label class="form-label" for="username">用户名</label>
        <div class="input-wrap">
          <input type="text" class="form-input" id="username" name="username" placeholder="请输入用户名" required autofocus>
          <i class="mdi mdi-account-outline"></i>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="password">密码</label>
        <div class="input-wrap">
          <input type="password" class="form-input" id="password" name="password" placeholder="请输入密码" required>
          <i class="mdi mdi-lock-outline"></i>
        </div>
      </div>
      <button type="submit" class="btn-submit" id="submitBtn">
        <i class="mdi mdi-login"></i> <span>登 录</span>
      </button>
    </form>

    <div class="divider">或</div>

    <?php if($regEnabled): ?>
    <div class="login-footer">
      还没有账号？ <a href="register.php">立即注册 &rarr;</a>
    </div>
    <?php endif; ?>

    <a href="../index.php" class="back-home">
      <i class="mdi mdi-home-outline"></i> 返回首页
    </a>

    <div class="auth-links">
      <a href="../guide.php">使用指南</a>
      <span>·</span>
      <a href="../api_doc.php">API 文档</a>
    </div>
  </div>
</div>

<div class="notif-container" id="notifContainer"></div>

<script>
var csrfToken = <?php echo json_encode($csrfToken);?>;
var regEnabled = <?php echo $regEnabled ? 'true' : 'false';?>;

// ===== 主题切换 =====
(function initTheme(){
  var saved = localStorage.getItem('theme') || 'light';
  document.documentElement.setAttribute('data-theme', saved);
  var icon = document.querySelector('#themeToggle i');
  if(icon) icon.className = saved === 'dark' ? 'mdi mdi-weather-sunny' : 'mdi mdi-weather-night';
})();
document.getElementById('themeToggle').addEventListener('click', function(){
  var cur = document.documentElement.getAttribute('data-theme');
  var next = cur === 'dark' ? 'light' : 'dark';
  document.documentElement.setAttribute('data-theme', next);
  localStorage.setItem('theme', next);
  this.querySelector('i').className = next === 'dark' ? 'mdi mdi-weather-sunny' : 'mdi mdi-weather-night';
});

// ===== 通知 =====
function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}
function notify(msg, type){
  type = type || 'info';
  var icons = {success:'mdi-check-circle',error:'mdi-alert-circle',warning:'mdi-alert',info:'mdi-information'};
  var el = document.createElement('div');
  el.className = 'notif ' + type;
  el.innerHTML = '<i class="mdi '+(icons[type]||icons.info)+'"></i><span>'+esc(msg)+'</span>';
  document.getElementById('notifContainer').appendChild(el);
  setTimeout(function(){
    el.classList.add('notif-out');
    setTimeout(function(){ if(el.parentNode) el.parentNode.removeChild(el); }, 300);
  }, 3000);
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
  btn.innerHTML = '<i class="mdi mdi-loading mdi-spin"></i> <span>登录中...</span>';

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
</script>
<script>
(function(){
  var t=document.querySelector('[data-auth-toggle]');
  if(t){t.addEventListener('click',function(){document.getElementById('authNav').classList.toggle('open');});}
})();
</script>
</body>
</html>
