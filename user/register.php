<?php
/**
 * @file register.php
 * @description 用户注册页，含邮箱验证与注册开关控制
 * @author AI
 * @version 1.4.0
 * @date 2026-08-04
 */
declare(strict_types=1);

/**
 * 用户注册页
 * 玻璃拟态设计，与登录页保持一致
 */
require('../inc/core/common.php');

// 已登录则跳转到用户中心
if($isUserLoggedIn) {
    header('Location: index.php');
    exit;
}

$siteName       = isset($conf['name']) ? $conf['name'] : '图床';
$regEnabled     = is_registration_enabled();
$emailVerifyReq = is_email_verify_required();
$csrfToken      = csrf_token();
$apiCount       = count(get_api_config());
$defaultPkg     = get_default_package($DB);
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
<title>用户注册 - <?php echo htmlspecialchars($siteName);?></title>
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

<div class="register-wrap">
  <div class="register-card">
    <div class="brand-area">
      <div class="brand-logo"><?php echo htmlspecialchars(mb_substr($siteName, 0, 1, 'UTF-8'));?></div>
      <div class="brand-name"><?php echo htmlspecialchars($siteName);?></div>
    </div>
    <div class="seg auth-tabs">
      <a class="" href="login.php">登录</a>
      <a class="on" href="register.php">注册</a>
    </div>

    <?php if(!$regEnabled): ?>
    <div class="reg-closed">
      <div class="icon"><i class="mdi mdi-account-lock-outline"></i></div>
      <div class="title">注册已关闭</div>
      <div class="desc">当前站点已关闭新用户注册功能，如需账号请联系管理员。</div>
    </div>
    <a href="login.php" class="back-home">
      <i class="mdi mdi-arrow-left"></i> 返回登录
    </a>
    <?php else: ?>
    <h1 class="register-title">创建账号</h1>
    <p class="register-subtitle">注册即可享受图床上传与管理服务</p>

    <div class="auth-perks" aria-label="平台特性">
      <span><i class="mdi mdi-image-multiple-outline"></i><?php echo (int)$apiCount;?> 个图床</span>
      <span><i class="mdi mdi-harddisk-outline"></i>默认 <?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></span>
      <span><i class="mdi mdi-api"></i>API 接入</span>
    </div>

    <form id="registerForm" method="post" autocomplete="off">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');?>">
      <div class="form-group">
        <label class="form-label" for="username">用户名</label>
        <div class="input-wrap">
          <input type="text" class="form-input" id="username" name="username" placeholder="3-32位，支持字母数字下划线中文" required autofocus>
          <i class="mdi mdi-account-outline"></i>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="password">密码</label>
        <div class="input-wrap">
          <input type="password" class="form-input" id="password" name="password" placeholder="6-64位，需包含字母和数字" required>
          <i class="mdi mdi-lock-outline"></i>
        </div>
        <div class="pwd-strength"><div class="pwd-strength-bar" id="pwdStrengthBar"></div></div>
      </div>
      <div class="form-group">
        <label class="form-label" for="confirmPassword">确认密码</label>
        <div class="input-wrap">
          <input type="password" class="form-input" id="confirmPassword" name="confirm_password" placeholder="请再次输入密码" required>
          <i class="mdi mdi-lock-check-outline"></i>
        </div>
      </div>
      <?php if($emailVerifyReq): ?>
      <div class="form-group">
        <label class="form-label" for="email">邮箱</label>
        <div class="input-wrap">
          <input type="email" class="form-input" id="email" name="email" placeholder="请输入邮箱地址" required>
          <i class="mdi mdi-email-outline"></i>
        </div>
        <div class="form-hint">用于接收注册验证码，请填写有效邮箱</div>
      </div>
      <div class="form-group">
        <label class="form-label" for="verifyCode">邮箱验证码</label>
        <div class="code-row">
          <div class="input-wrap">
            <input type="text" class="form-input" id="verifyCode" name="verify_code" placeholder="请输入 6 位验证码" maxlength="6" required>
            <i class="mdi mdi-shield-key-outline"></i>
          </div>
          <button type="button" class="btn-send-code" id="btnSendCode">
            <i class="mdi mdi-email-send-outline"></i> <span id="sendCodeText">发送验证码</span>
          </button>
        </div>
        <div class="form-hint" id="codeHint">验证码 10 分钟内有效</div>
      </div>
      <?php endif; ?>
      <button type="submit" class="btn-submit" id="submitBtn">
        <i class="mdi mdi-account-plus"></i> <span>注 册</span>
      </button>
    </form>

    <div class="register-footer">
      已有账号？ <a href="login.php">返回登录 &rarr;</a>
    </div>
    <a href="../index.php" class="back-home">
      <i class="mdi mdi-home-outline"></i> 返回首页
    </a>
    <div class="auth-links">
      <a href="../guide.php">使用指南</a>
      <span>·</span>
      <a href="../api_doc.php">API 文档</a>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="notif-container" id="notifContainer"></div>

<script>
var csrfToken = <?php echo json_encode($csrfToken);?>;
var emailVerifyReq = <?php echo $emailVerifyReq ? 'true' : 'false';?>;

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

// ===== 密码强度 =====
document.getElementById('password').addEventListener('input', function(){
  var v = this.value;
  var score = 0;
  if(v.length >= 6) score++;
  if(v.length >= 10) score++;
  if(/[a-z]/.test(v) && /[A-Z]/.test(v)) score++;
  if(/\d/.test(v)) score++;
  if(/[^a-zA-Z0-9]/.test(v)) score++;
  var bar = document.getElementById('pwdStrengthBar');
  var widths = [0, 25, 45, 65, 85, 100];
  var colors = ['transparent', '#ff4757', '#ff4757', '#ffa600', '#7dd3fc', '#00c896'];
  bar.style.width = widths[score] + '%';
  bar.style.background = colors[score];
});

// ===== 发送验证码 =====
var sendCodeTimer = null;
var sendCodeCountdown = 60;
var btnSendCodeEl = document.getElementById('btnSendCode');
if(btnSendCodeEl) btnSendCodeEl.addEventListener('click', function(){
  var email = document.getElementById('email').value.trim();
  if(!email){
    notify('请先输入邮箱地址', 'warning');
    return;
  }
  if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)){
    notify('请输入有效的邮箱地址', 'warning');
    return;
  }

  var btn = this;
  var btnText = document.getElementById('sendCodeText');
  btn.disabled = true;
  btnText.textContent = '发送中...';

  var fd = new FormData();
  fd.append('email', email);
  fd.append('csrf_token', csrfToken);

  fetch('../api/user_api.php?action=send_code', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(data){
      if(data.code === 0){
        notify(data.msg || '验证码已发送', 'success');
        // 开始倒计时
        sendCodeCountdown = 60;
        btnText.textContent = sendCodeCountdown + 's 后重发';
        sendCodeTimer = setInterval(function(){
          sendCodeCountdown--;
          if(sendCodeCountdown <= 0){
            clearInterval(sendCodeTimer);
            sendCodeTimer = null;
            btn.disabled = false;
            btnText.textContent = '重新发送';
          } else {
            btnText.textContent = sendCodeCountdown + 's 后重发';
          }
        }, 1000);
      } else {
        notify(data.msg || '发送失败', 'error');
        btn.disabled = false;
        btnText.textContent = '发送验证码';
      }
    })
    .catch(function(){
      notify('网络错误，请稍后重试', 'error');
      btn.disabled = false;
      btnText.textContent = '发送验证码';
    });
});

// ===== 注册提交 =====
document.getElementById('registerForm').addEventListener('submit', function(e){
  e.preventDefault();
  var username = document.getElementById('username').value.trim();
  var password = document.getElementById('password').value;
  var confirmPassword = document.getElementById('confirmPassword').value;
  var email = emailVerifyReq ? document.getElementById('email').value.trim() : '';
  var verifyCode = emailVerifyReq ? document.getElementById('verifyCode').value.trim() : '';

  if(username.length < 3 || username.length > 32){
    notify('用户名长度需要 3-32 个字符', 'warning'); return;
  }
  if(password.length < 6 || password.length > 64){
    notify('密码长度需要 6-64 位字符', 'warning'); return;
  }
  // M7: 前端密码复杂度校验
  if(!/[a-zA-Z]/.test(password) || !/[0-9]/.test(password)){
    notify('密码必须包含字母和数字', 'warning'); return;
  }
  if(password !== confirmPassword){
    notify('两次输入的密码不一致', 'warning'); return;
  }
  if(emailVerifyReq && !email){
    notify('请输入邮箱地址', 'warning'); return;
  }
  if(emailVerifyReq && !verifyCode){
    notify('请输入邮箱验证码', 'warning'); return;
  }

  var btn = document.getElementById('submitBtn');
  var origHTML = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = '<i class="mdi mdi-loading mdi-spin"></i> <span>注册中...</span>';

  var fd = new FormData();
  fd.append('username', username);
  fd.append('password', password);
  if(emailVerifyReq){
    fd.append('email', email);
    fd.append('verify_code', verifyCode);
  }
  fd.append('csrf_token', csrfToken);

  fetch('../api/user_api.php?action=register', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(data){
      if(data.code === 0){
        notify(data.msg || '注册成功，即将跳转到登录页面', 'success');
        setTimeout(function(){ window.location.href = 'login.php'; }, 1500);
      } else {
        notify(data.msg || '注册失败', 'error');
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
