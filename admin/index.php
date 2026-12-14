<?php
/**
 * @file index.php
 * @description 后台主框架页面：设计稿 UI3 外壳（side + main + topbar）+ 视图切换 + iframe 加载功能页
 * @author AI
 * @version 1.5.0
 * @date 2026-12-14
 */
declare(strict_types=1);

ini_set("display_errors", 0);
require('../inc/core/lang.php');
require('../inc/core/common.php');
require('../inc/core/icon.php');
if(!isset($islogin) || $islogin!=1) exit("<script>location.href='login.php';</script>");

$adminName = isset($conf['admin_user']) && $conf['admin_user'] !== '' ? $conf['admin_user'] : 'admin';
$siteName  = isset($conf['name']) && $conf['name'] !== '' ? $conf['name'] : 'EECMS';
$appVersion = defined('APP_VERSION') ? APP_VERSION : (string)($conf['version'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>后台首页 - <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?></title>
<link rel="shortcut icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href('../'), ENT_QUOTES, 'UTF-8');?>">
<script>
// 渲染前应用已保存主题，避免闪烁（app.js 会接管后续主题逻辑）
(function(){
    try {
        var t = localStorage.getItem('admin_theme') || 'light';
        document.documentElement.setAttribute('data-theme', t);
    } catch(e) {}
})();
// 注入网站名称，供 app.js 设置浏览器标题使用（与 $conf['name'] 一致）
window.ADMIN_SITE_NAME = '<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?>';
</script>
<link rel="stylesheet" href="../assets/css/ui3.css">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css">
<link rel="stylesheet" href="style/css/admin-page.css?v=20261215a">
</head>
<body>
<div class="app admin">
  <!-- ============ SIDEBAR ============ -->
  <aside class="side sidebar">
    <div class="who">
      <span class="avatar"><?php echo icon('image-multiple-outline'); ?></span>
      <div style="min-width:0">
        <b><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?></b>
        <div class="small muted">图床管理台</div>
      </div>
    </div>

    <div class="code-row">
      <input type="search" id="navSearch" placeholder="搜索菜单 / 命令…" aria-label="搜索菜单">
      <span class="tag mono" style="align-self:center">Ctrl K</span>
    </div>

    <nav class="menu">
      <div class="grp">主菜单</div>
      <a class="mi nav-item active" data-view="dashboard" data-url="dashboard.php" href="javascript:void(0)">
        <?php echo icon('view-dashboard-outline'); ?><span>后台首页</span>
      </a>
      <a class="mi nav-item" data-view="setting" data-url="setting.php" href="javascript:void(0)">
        <?php echo icon('cog-outline'); ?><span>网站设置</span>
      </a>
      <a class="mi nav-item" data-view="user" data-url="user.php" href="javascript:void(0)">
        <?php echo icon('account-outline'); ?><span>修改信息</span>
      </a>
      <a class="mi nav-item" data-view="api" data-url="api.php" href="javascript:void(0)">
        <?php echo icon('power-plug-outline'); ?><span>API接口设置</span>
      </a>
      <a class="mi nav-item" data-view="s3" data-url="s3.php" href="javascript:void(0)">
        <?php echo icon('cloud-outline'); ?><span>S3存储设置</span>
      </a>

      <div class="grp">用户与图片</div>
      <a class="mi nav-item" data-view="users" data-url="users.php" href="javascript:void(0)">
        <?php echo icon('account-group-outline'); ?><span>用户管理</span>
      </a>
      <a class="mi nav-item" data-view="images" data-url="images.php" href="javascript:void(0)">
        <?php echo icon('image-multiple-outline'); ?><span>图片管理</span>
      </a>
      <a class="mi nav-item" data-view="apikeys" data-url="apikeys.php" href="javascript:void(0)">
        <?php echo icon('key-variant'); ?><span>API密钥管理</span>
      </a>
      <a class="mi nav-item" data-view="regconfig" data-url="regconfig.php" href="javascript:void(0)">
        <?php echo icon('account-plus-outline'); ?><span>注册设置</span>
      </a>

      <div class="grp">套餐与权限</div>
      <a class="mi nav-item" data-view="packages" data-url="packages.php" href="javascript:void(0)">
        <?php echo icon('package-variant-closed'); ?><span>套餐管理</span>
      </a>
      <a class="mi nav-item" data-view="apigroups" data-url="apigroups.php" href="javascript:void(0)">
        <?php echo icon('group'); ?><span>接口分组</span>
      </a>
      <a class="mi nav-item" data-view="redeem" data-url="redeem.php" href="javascript:void(0)">
        <?php echo icon('ticket-outline'); ?><span>兑换码管理</span>
      </a>
      <a class="mi nav-item" data-view="access" data-url="access.php" href="javascript:void(0)">
        <?php echo icon('shield-lock-outline'); ?><span>访问控制</span>
      </a>
      <a class="mi nav-item" data-view="changelog" data-url="changelog.php" href="javascript:void(0)">
        <?php echo icon('cloud-outline'); ?><span>在线更新</span>
      </a>
    </nav>

    <div class="side-card">
      <b>图床管理系统</b>
      <div class="small muted">v<?php echo htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8');?> · PHP 8.5 + MySQL</div>
      <button class="btn sm" type="button" style="margin-top:10px" onclick="document.querySelector('.nav-item[data-view=changelog]').click()">检查更新</button>
    </div>
  </aside>

  <!-- ============ MAIN ============ -->
  <section class="main">
    <div class="topbar">
      <div class="small muted" style="display:inline-flex;gap:6px;align-items:center">
        <?php echo icon('home-outline'); ?>管理 / <b style="color:var(--ink)" id="crumbCurrent">后台首页</b>
      </div>
      <span class="sp"></span>
      <a class="btn sm" href="/" target="_blank" rel="noopener"><?php echo icon('home-outline'); ?>访问前台</a>
      <button class="btn sm" id="themeToggle" type="button" aria-label="切换主题" title="深色 / 浅色">
        <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
        <svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z"/></svg>
      </button>
      <details class="userchip-menu">
        <summary class="userchip">
          <span class="avatar"><?php echo htmlspecialchars(mb_substr($adminName, 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8');?></span>
          <span style="text-align:left;line-height:1.25"><?php echo htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8');?><br><small class="muted" style="font-weight:600">超级管理员</small></span>
        </summary>
        <div class="userchip-pop">
          <a class="mi" href="/" target="_blank" rel="noopener"><?php echo icon('home-outline'); ?>访问前台</a>
          <a class="mi nav-item-link" data-url="user.php" href="javascript:void(0)"><?php echo icon('account-outline'); ?>修改信息</a>
          <button class="mi danger" type="button" id="adminLogoutBtn"><?php echo icon('logout-variant'); ?>退出登录</button>
        </div>
      </details>
    </div>

    <!-- VIEWS：默认激活视图 dashboard 立即加载 src；其余 data-src 懒加载 -->
    <section class="view active" id="view-dashboard">
      <iframe src="dashboard.php" data-src="dashboard.php" title="后台首页"></iframe>
    </section>
    <section class="view" id="view-setting">
      <iframe data-src="setting.php" title="网站设置"></iframe>
    </section>
    <section class="view" id="view-user">
      <iframe data-src="user.php" title="修改信息"></iframe>
    </section>
    <section class="view" id="view-api">
      <iframe data-src="api.php" title="API接口设置"></iframe>
    </section>
    <section class="view" id="view-s3">
      <iframe data-src="s3.php" title="S3存储设置"></iframe>
    </section>
    <section class="view" id="view-users">
      <iframe data-src="users.php" title="用户管理"></iframe>
    </section>
    <section class="view" id="view-images">
      <iframe data-src="images.php" title="图片管理"></iframe>
    </section>
    <section class="view" id="view-apikeys">
      <iframe data-src="apikeys.php" title="API密钥管理"></iframe>
    </section>
    <section class="view" id="view-regconfig">
      <iframe data-src="regconfig.php" title="注册设置"></iframe>
    </section>
    <section class="view" id="view-packages">
      <iframe data-src="packages.php" title="套餐管理"></iframe>
    </section>
    <section class="view" id="view-apigroups">
      <iframe data-src="apigroups.php" title="接口分组"></iframe>
    </section>
    <section class="view" id="view-redeem">
      <iframe data-src="redeem.php" title="兑换码管理"></iframe>
    </section>
    <section class="view" id="view-access">
      <iframe data-src="access.php" title="访问控制"></iframe>
    </section>
    <section class="view" id="view-changelog">
      <iframe data-src="changelog.php" title="在线更新"></iframe>
    </section>
  </section>
</div>

<!-- JS -->
<script src="style/js/jquery.min.js"></script>
<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js?v=20261215a"></script>
<script src="style/js/cmodal.js"></script>
<script src="style/js/app.js?v=20261214d"></script>
<script>
// 退出登录：POST + CSRF（禁止 GET 触发写操作，防止 CSRF 登出攻击）
document.getElementById('adminLogoutBtn').addEventListener('click', function(){
    if(typeof Swal === 'undefined'){
        doLogout();
        return;
    }
    Swal.fire({
        title: '确认退出登录？',
        text: '退出后需要重新输入账号密码登录',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: '确认退出',
        cancelButtonText: '取消',
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#94a3b8',
        reverseButtons: true
    }).then(function(result){
        if(result.isConfirmed){
            doLogout();
        }
    });
});

function doLogout(){
    var fd = new FormData();
    fd.append('action', 'logout');
    fetch('login.php', {method: 'POST', body: fd, credentials: 'same-origin', headers:{'X-CSRF-Token':'<?php echo csrf_token();?>'}})
      .then(function(r){ return r.json(); })
      .then(function(res){
          if(res.code === 0){
              Swal.fire({title:'已安全退出', icon:'success', timer:1200, showConfirmButton:false})
                .then(function(){ location.href = 'login.php'; });
          } else {
              Swal.fire('错误', res.msg, 'error');
          }
      })
      .catch(function(){
          Swal.fire('错误', '网络错误，请重试！', 'error');
      });
}
</script>
</body>
</html>
