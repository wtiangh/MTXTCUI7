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
<link href="../admin/style/css/materialdesignicons.min.css" rel="stylesheet">
<style>
*,*::before,*::after{margin:0;padding:0;box-sizing:border-box}
html{-webkit-font-smoothing:antialiased}
:root{
  --primary:#00e0a4;--primary-soft:#00d084;--primary-deep:#00b873;
  --secondary:#08b7ff;--secondary-soft:#38cfff;
  --accent:#7dd3fc;--success:#00d084;--warning:#ffa600;--danger:#ff4757;
  --surface:rgba(255,255,255,0.045);
  --surface-2:rgba(255,255,255,0.03);
  --surface-solid:#0a111c;
  --surface-hover:rgba(255,255,255,0.07);
  --border:rgba(255,255,255,0.08);
  --border-strong:rgba(255,255,255,0.14);
  --text:#f8fafc;--text-2:rgba(226,232,240,0.72);--text-muted:rgba(226,232,240,0.46);--text-light:rgba(226,232,240,0.30);
  --shadow-sm:0 2px 10px rgba(0,0,0,0.22);
  --shadow-lg:0 24px 60px rgba(0,0,0,0.32);
  --shadow-xl:0 32px 80px rgba(0,0,0,0.42);
  --radius-sm:12px;--radius-md:16px;--radius-lg:20px;--radius-xl:26px;--radius-full:999px;
  --font-display:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei","Helvetica Neue",Arial,sans-serif;
  --font-body:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei","Helvetica Neue",Arial,sans-serif;
  --ease-out:cubic-bezier(0.16,1,0.3,1);
  --ease-spring:cubic-bezier(0.34,1.56,0.64,1);
}
[data-theme="dark"]{
  --primary:#9b7dff;--primary-soft:#b4a3ff;--primary-deep:#7b8cff;
  --secondary:#ff7fa8;
  --accent:#7dd3fc;--success:#10d99c;--warning:#ffb84d;--danger:#ff5a6a;
  --surface:rgba(30,26,46,0.65);
  --surface-2:rgba(30,26,46,0.42);
  --surface-solid:#1e1a2e;
  --surface-hover:rgba(40,35,60,0.75);
  --border:rgba(123,140,255,0.12);
  --border-strong:rgba(123,140,255,0.25);
  --text:#f0edf8;--text-2:#c8c4d6;--text-muted:#8a85a0;--text-light:#605c70;
  --shadow-sm:0 2px 10px rgba(0,0,0,0.2);
  --shadow-lg:0 16px 48px rgba(0,0,0,0.3);
  --shadow-xl:0 24px 64px rgba(0,0,0,0.35);
}
body{
  font-family:var(--font-body);
  min-height:100vh;display:flex;align-items:center;justify-content:center;color:var(--text);
  position:relative;overflow-x:hidden;
  transition:background .4s ease,color .4s ease;
}
[data-theme="light"] body{background:radial-gradient(circle at 12% 8%,rgba(0,208,132,.16),transparent 34%),radial-gradient(circle at 88% 90%,rgba(8,183,255,.12),transparent 34%),linear-gradient(135deg,#04120e 0%,#050a12 50%,#041018 100%)}
[data-theme="dark"] body{background:radial-gradient(circle at 12% 8%,rgba(0,208,132,.14),transparent 34%),linear-gradient(135deg,#03080c 0%,#05101a 50%,#02070b 100%)}
.orb{position:fixed;border-radius:50%;filter:blur(60px);opacity:.5;pointer-events:none;z-index:0;animation:orbFloat 20s ease-in-out infinite}
.orb.o1{width:420px;height:420px;background:radial-gradient(circle,rgba(0,208,132,.38),transparent 70%);top:-120px;right:-100px}
.orb.o2{width:380px;height:380px;background:radial-gradient(circle,rgba(8,183,255,.26),transparent 70%);bottom:-120px;left:-80px;animation-delay:-7s}
.orb.o3{width:300px;height:300px;background:radial-gradient(circle,rgba(0,224,164,.22),transparent 70%);top:40%;left:50%;animation-delay:-14s}
@keyframes orbFloat{0%,100%{transform:translate(0,0) scale(1)}33%{transform:translate(30px,-40px) scale(1.08)}66%{transform:translate(-25px,30px) scale(0.95)}}
[data-theme="dark"] .orb{opacity:.35}
::-webkit-scrollbar{width:6px}
::-webkit-scrollbar-thumb{background:var(--border-strong);border-radius:999px}

.register-wrap{position:relative;z-index:1;width:440px;max-width:92%;padding:0 10px}
.register-card{
  background:var(--surface);
  backdrop-filter:blur(28px) saturate(1.5);-webkit-backdrop-filter:blur(28px) saturate(1.5);
  border:1px solid var(--border);
  border-radius:var(--radius-xl);
  padding:38px 36px;
  box-shadow:var(--shadow-xl);
  animation:cardIn .5s var(--ease-spring);
}
@keyframes cardIn{from{opacity:0;transform:translateY(24px) scale(.96)}to{opacity:1;transform:translateY(0) scale(1)}}

.brand-area{display:flex;align-items:center;gap:12px;margin-bottom:8px;justify-content:center}
.brand-logo{
  width:48px;height:48px;border-radius:14px;
  background:linear-gradient(135deg,#00e0a4,#00b873);
  display:grid;place-items:center;color:#03110c;font-size:24px;font-weight:800;
  box-shadow:0 14px 34px rgba(0,224,164,.24);position:relative;overflow:hidden;
  font-family:var(--font-display);
}
.brand-logo::after{content:'';position:absolute;inset:0;background:linear-gradient(135deg,transparent 35%,rgba(255,255,255,.4) 50%,transparent 65%);animation:shine 4s ease-in-out infinite}
@keyframes shine{0%,100%{transform:translateX(-120%)}50%{transform:translateX(120%)}}
.brand-name{font-family:var(--font-display);font-weight:800;font-size:22px;letter-spacing:-.5px}
.register-title{text-align:center;font-family:var(--font-display);font-size:24px;font-weight:800;margin:22px 0 4px;letter-spacing:-.5px}
.register-subtitle{text-align:center;font-size:13px;color:var(--text-muted);margin-bottom:26px}

.form-group{margin-bottom:16px;position:relative}
.form-label{display:block;font-size:12px;font-weight:600;color:var(--text-2);margin-bottom:7px;letter-spacing:.2px}
.form-hint{font-size:11px;color:var(--text-light);margin-top:4px}
.input-wrap{position:relative}
.input-wrap .mdi{position:absolute;left:15px;top:50%;transform:translateY(-50%);font-size:20px;color:var(--text-light);z-index:2;pointer-events:none;transition:color .2s}
.form-input{
  width:100%;padding:13px 16px 13px 46px;border-radius:var(--radius-sm);
  background:var(--surface-solid);border:1.5px solid var(--border-strong);
  color:var(--text);font-size:14px;font-family:var(--font-body);
  transition:all .2s var(--ease-out);outline:none;
}
.form-input:focus{border-color:var(--primary);box-shadow:0 0 0 4px rgba(0,224,164,.14)}
.input-wrap:focus-within .mdi{color:var(--primary)}
.form-input::placeholder{color:var(--text-light)}

/* 验证码输入 */
.code-row{display:flex;gap:10px}
.code-row .input-wrap{flex:1}
.btn-send-code{
  flex-shrink:0;padding:13px 18px;border-radius:var(--radius-sm);border:1.5px solid var(--primary);
  background:var(--surface-2);color:var(--primary);font-size:13px;font-weight:600;font-family:var(--font-body);
  cursor:pointer;transition:all .2s var(--ease-out);white-space:nowrap;display:flex;align-items:center;gap:6px;
}
.btn-send-code:hover:not(:disabled){background:var(--primary);color:#fff}
.btn-send-code:disabled{opacity:.5;cursor:not-allowed}

/* 密码强度 */
.pwd-strength{height:4px;border-radius:999px;background:var(--border-strong);margin-top:8px;overflow:hidden}
.pwd-strength-bar{height:100%;width:0;border-radius:999px;transition:width .3s,background .3s}

.btn-submit{
  width:100%;padding:14px;border-radius:var(--radius-sm);border:none;cursor:pointer;
  background:#00e0a4;color:#03110c;
  font-size:15px;font-weight:700;font-family:var(--font-body);
  box-shadow:0 14px 34px rgba(0,224,164,.24);transition:all .25s var(--ease-out);
  display:flex;align-items:center;justify-content:center;gap:8px;margin-top:8px;
}
.btn-submit:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 18px 44px rgba(0,224,164,.34)}
.btn-submit:disabled{opacity:.6;cursor:not-allowed}
.btn-submit .mdi-spin{animation:spin .8s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}

.register-footer{margin-top:22px;text-align:center;font-size:13px;color:var(--text-muted)}
.register-footer a{color:var(--primary);font-weight:600;text-decoration:none;transition:opacity .2s}
.register-footer a:hover{opacity:.8;text-decoration:underline}
.back-home{display:flex;align-items:center;justify-content:center;gap:6px;margin-top:14px;padding:10px;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--surface-2);color:var(--text-2);font-size:13px;font-weight:600;text-decoration:none;transition:all .2s}
.back-home:hover{background:var(--surface-hover);color:var(--primary);border-color:var(--primary)}
.auth-perks{display:flex;flex-wrap:wrap;justify-content:center;gap:8px;margin:4px 0 18px}
.auth-perks span{display:inline-flex;align-items:center;gap:5px;padding:6px 10px;border-radius:999px;background:var(--surface-2);border:1px solid var(--border);font-size:12px;font-weight:600;color:var(--text-2)}
.auth-perks i{font-size:15px;color:var(--primary)}
.auth-links{display:flex;justify-content:center;gap:10px;margin-top:12px;font-size:12.5px;color:var(--text-muted)}
.auth-links a{color:var(--primary);text-decoration:none;font-weight:600}
.auth-links a:hover{text-decoration:underline}

.theme-toggle{position:fixed;top:20px;right:20px;z-index:10;width:44px;height:44px;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--surface);backdrop-filter:blur(12px);display:grid;place-items:center;cursor:pointer;color:var(--text-2);font-size:20px;transition:all .2s}
.theme-toggle:hover{background:var(--surface-hover);color:var(--primary);transform:translateY(-2px)}

/* 注册关闭提示 */
.reg-closed{
  text-align:center;padding:32px 20px;
}
.reg-closed .icon{font-size:56px;color:var(--text-light);margin-bottom:16px}
.reg-closed .title{font-family:var(--font-display);font-size:20px;font-weight:700;margin-bottom:8px}
.reg-closed .desc{font-size:13.5px;color:var(--text-muted);line-height:1.6}

.notif-container{position:fixed;top:20px;left:50%;transform:translateX(-50%);z-index:99999;display:flex;flex-direction:column;gap:10px;pointer-events:none;width:90%;max-width:400px}
.notif{pointer-events:auto;display:flex;align-items:center;gap:10px;padding:13px 20px;border-radius:var(--radius-sm);background:var(--surface-solid);border:1px solid var(--border-strong);box-shadow:var(--shadow-lg);font-size:13.5px;font-weight:600;color:var(--text);animation:notifIn .35s var(--ease-spring)}
@keyframes notifIn{from{opacity:0;transform:translateY(-20px)}to{opacity:1;transform:translateY(0)}}
.notif.notif-out{animation:notifOut .3s var(--ease-out) forwards}
@keyframes notifOut{to{opacity:0;transform:translateY(-20px)}}
.notif i{font-size:20px;flex-shrink:0}
.notif.success i{color:var(--success)}
.notif.error i{color:var(--danger)}
.notif.warning i{color:var(--warning)}
.notif.info i{color:var(--primary)}

@media(max-width:480px){
  .register-card{padding:28px 22px}
  .register-title{font-size:21px}
}
</style>
</head>
<body>
<button class="theme-toggle" id="themeToggle" title="切换主题">
  <i class="mdi mdi-weather-night"></i>
</button>

<div class="orb o1"></div>
<div class="orb o2"></div>
<div class="orb o3"></div>

<div class="register-wrap">
  <div class="register-card">
    <div class="brand-area">
      <div class="brand-logo"><?php echo htmlspecialchars(mb_substr($siteName, 0, 1, 'UTF-8'));?></div>
      <div class="brand-name"><?php echo htmlspecialchars($siteName);?></div>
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
</body>
</html>
