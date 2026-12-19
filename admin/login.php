<?php
/**
 * @file login.php
 * @description 管理员登录页面，处理登录认证、CSRF校验、防爆破锁定及登录会话管理
 * @author AI
 * @version 1.4.0
 * @date 2026-08-08
 */
declare(strict_types=1);

ini_set("display_errors", 0);
require('../inc/core/lang.php');
require('../inc/core/common.php');
require('../inc/core/icon.php');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

// 登录页不缓存：登录态与 CSRF 令牌必须每次取最新的，否则浏览器回退/缓存旧页面会导致"提交无反应"
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

// 统一 JSON 响应并终止（登录/登出均返回 JSON，前端 AJAX 处理，禁止 header Location 整页刷新）
function login_json(int $code, string $msg, array $data = []): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

// ========== 登录处理（POST + CSRF，禁止 GET 触发）==========
if(isset($_POST['action']) && $_POST['action'] === 'login') {
    // 判定是否 AJAX：fetch 会带 X-CSRF-Token 头或 X-Requested-With；
    // 非 AJAX 走原生提交时改为重定向回登录页并携带提示，避免直接暴露 JSON
    $isAjax = isset($_SERVER['HTTP_X_CSRF_TOKEN'])
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $failRedirect = function(string $msg) use ($isAjax) {
        if($isAjax) login_json(1, $msg);
        header('Location: login.php?err=' . urlencode($msg));
        exit;
    };
    if(!csrf_verify()) $failRedirect('安全校验失败，请刷新页面后重试！');
    $user = trim((string)($_POST['user'] ?? ''));
    $pass = (string)($_POST['pass'] ?? '');
    if($user === '' || $pass === '') $failRedirect('请填写完整的用户名和密码！');
    // 防爆破：基于服务端文件的失败计数（按 IP），清 Cookie/换会话无法绕过
    $f2bKey = 'admin_login_' . (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown');
    $lockRemain = f2b_locked_seconds($f2bKey);
    if($lockRemain > 0) {
        $wait = ceil($lockRemain / 60);
        $failRedirect("登录尝试过于频繁，请 {$wait} 分钟后再试！");
    }
    $stored = isset($conf['admin_pwd']) ? (string)$conf['admin_pwd'] : '';
    // 分别检测 bcrypt/argon2/MD5/SHA1，非已知格式一律拒绝
    $isBcrypt = (strpos($stored, '$2y$') === 0);
    $isArgon2 = (strpos($stored, '$argon2') === 0);
    $isMd5    = !$isBcrypt && !$isArgon2 && (strlen($stored) === 32 && ctype_xdigit($stored));
    $isSha1   = !$isBcrypt && !$isArgon2 && !$isMd5 && (strlen($stored) === 40 && ctype_xdigit($stored));
    $isHashed = $isBcrypt || $isArgon2;
    $needMigrate = false; // 标记需要迁移到 bcrypt
    if($isBcrypt || $isArgon2) {
        $passOk = password_verify($pass, $stored);
    } elseif($isMd5) {
        // MD5 用对应算法比对后标记迁移
        $passOk = hash_equals($stored, md5($pass));
        $needMigrate = true;
    } elseif($isSha1) {
        // SHA1 用对应算法比对后标记迁移
        $passOk = hash_equals($stored, sha1($pass));
        $needMigrate = true;
    } else {
        // 非已知格式一律拒绝，防止明文密码被探测
        $passOk = false;
    }
    if($user === $conf['admin_user'] && $passOk) {
        f2b_reset($f2bKey);
        // 会话固定攻击防护：重新生成 session ID
        session_regenerate_id(true);
        // 密码哈希迁移：MD5/SHA1 → bcrypt（明文不再支持，已拒绝）
        if($needMigrate) {
            $newHash = password_hash($pass, PASSWORD_DEFAULT);
            $DB->query_prepared("UPDATE eecms_config SET main=? WHERE name=?", 'ss', [$newHash, 'admin_pwd']);
            $stored = $newHash;
        }
        // 会话令牌使用 hash_hmac('sha256')，禁止 MD5/SHA1
        $session = hash_hmac('sha256', $user . $stored, SYS_KEY);
        $token = authcode("{$user}\t{$session}", 'ENCODE', SYS_KEY);
        // Cookie 增加 SameSite=Lax（通过数组形式设置 options）
        $cookieOpts = [
            'expires'  => time() + 604800,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        // 清除历史版本残留在其它 path 下的同名 Cookie，避免浏览器带上旧令牌导致反复回到登录页
        foreach(['/admin', '/admin/', '/user', '/user/'] as $stalePath) {
            setcookie('admin_token', '', [
                'expires'  => time() - 604800,
                'path'     => $stalePath,
                'domain'   => '',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        setcookie("admin_token", $token, $cookieOpts);
        if(!$isAjax) {
            header('Location: index.php');
            exit;
        }
        login_json(0, '登录成功');
    } else {
        f2b_hit($f2bKey, 5, 600, 600);
        $failRedirect('用户名或密码不正确！');
    }
}
// ========== 登出处理（POST + CSRF，禁止 GET 触发写操作，防止 CSRF 登出攻击）==========
elseif(isset($_POST['action']) && $_POST['action'] === 'logout') {
    if(!csrf_verify()) login_json(1, '安全校验失败，请刷新页面后重试！');
    // 登出 cookie 同样设置 SameSite
    $cookieOpts = [
        'expires'  => time() - 604800,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
    setcookie("admin_token", "", $cookieOpts);
    login_json(0, '已安全退出');
}
// ========== 已登录态访问登录页 → 前端 JS 跳转（禁止 header Location）==========
elseif(isset($islogin) && $islogin == 1) {
    echo '<!DOCTYPE html><html lang="zh"><head><meta charset="utf-8"><title>跳转中</title></head><body><script>window.location.href="index.php";</script></body></html>';
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh" data-theme="light">
<head>
<script>
(function(){try{var t=localStorage.getItem('admin_theme')||'light';document.documentElement.setAttribute('data-theme',t);}catch(e){}})();
</script>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=0, minimal-ui">
<title><?php echo $lang->admin->login;?> - <?php echo $lang->admin->title;?></title>
<link rel="shortcut icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href('../'), ENT_QUOTES, 'UTF-8');?>">
<link rel="stylesheet" href="../assets/css/ui3.css?v=20261219a">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css?v=20261215b">
<link rel="stylesheet" href="style/css/admin-page.css?v=20261215d">
</head>
<body class="admin-auth">
<div class="auth">
  <div class="box">
    <div class="brandrow">
      <a class="logo" href="index.php" aria-label="<?php echo htmlspecialchars($conf['name'] ?? '首页', ENT_QUOTES, 'UTF-8');?>">
        <span class="mark"><?php echo icon('image-multiple-outline'); ?></span>
        <span><?php echo htmlspecialchars($conf['name'] ?? '图床系统', ENT_QUOTES, 'UTF-8');?><em>管理台</em></span>
      </a>
    </div>
    <h2 style="margin:0 0 18px;font-size:24px">欢迎回来</h2>

    <form method="post" id="loginForm" autocomplete="off">
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');?>">
      <div class="field">
        <label class="fl" for="user">用户名</label>
        <input type="text" id="user" name="user" placeholder="请输入用户名" required autofocus autocomplete="username">
      </div>
      <div class="field">
        <label class="fl" for="pass">密码</label>
        <div class="code-row">
          <input type="password" id="pass" name="pass" placeholder="请输入密码" required autocomplete="current-password">
          <button type="button" class="btn" id="pwdToggle" title="显示/隐藏密码" aria-label="显示/隐藏密码">
            <?php echo icon('eye-outline'); ?>
          </button>
        </div>
      </div>
      <button class="btn primary" type="submit" style="width:100%;padding:11px">
        <?php echo icon('login-variant'); ?> 登录系统
      </button>
    </form>
    <p class="small muted" style="text-align:center;margin:20px 0 0"><?php echo htmlspecialchars($conf['name'] ?? '图床系统', ENT_QUOTES, 'UTF-8'); ?>. All Rights Reserved.</p>
  </div>
</div>

<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js?v=20261215b"></script>
<script>
// 密码可见性切换（内联 SVG 整体替换）
document.getElementById('pwdToggle').addEventListener('click', function(){
    var btn = this;
    var pwd = document.getElementById('pass');
    if (pwd.type === 'password') {
        pwd.type = 'text';
        btn.innerHTML = '<?php echo icon("eye-off-outline"); ?>';
    } else {
        pwd.type = 'password';
        btn.innerHTML = '<?php echo icon("eye-outline"); ?>';
    }
    pwd.focus();
});
// 提示统一走底部轻提示胶囊（ui3-dialog.js 拦截 Swal.fire 后按类型着色）
function toast(type, msg){
    Swal.fire({title: msg, icon: type || 'info'});
}
document.getElementById('loginForm').addEventListener('submit', function(e) {
    e.preventDefault(); // 始终阻止默认提交，走 AJAX（禁止整页刷新）
    var u = document.getElementById('user').value.trim();
    var p = document.getElementById('pass').value.trim();
    if (!u || !p) {
        toast('warning', '请填写完整的用户名和密码！', 3000);
        return;
    }
    var btn = this.querySelector('button[type="submit"]');
    var oldHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<?php echo icon("loading", "icon-spin"); ?>' + ' 登录中...';
    var fd = new FormData(this);
    fetch('login.php', {method: 'POST', body: fd, credentials: 'same-origin', headers:{'X-CSRF-Token':'<?php echo csrf_token();?>'}})
      .then(function(r){ return r.json(); })
      .then(function(res){
          if(res.code === 0) {
              window.location.href = 'index.php';
          } else {
              toast('error', res.msg, 3000);
              btn.disabled = false;
              btn.innerHTML = oldHtml;
          }
      })
      .catch(function(){
          toast('error', '网络错误，请重试！', 3000);
          btn.disabled = false;
          btn.innerHTML = oldHtml;
      });
});

// 非 AJAX 提交失败时由服务端重定向带回 ?err=，页面加载即提示
(function(){
    var m = /[?&]err=([^&]*)/.exec(window.location.search);
    if(m && m[1]){
        try { toast('error', decodeURIComponent(m[1]), 4000); } catch(e) {}
    }
})();
</script>
</body>
</html>