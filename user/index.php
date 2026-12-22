<?php
/**
 * @file index.php
 * @description 用户中心仪表盘，上传管理图片、修改信息/密码、查看统计
 * @author AI
 * @version 1.4.0
 * @date 2026-08-05
 */
declare(strict_types=1);

/**
 * 用户中心 - 仪表盘
 * 上传、管理图片、修改信息/密码、查看统计
 * 超级管理员可查看所有用户图片
 */
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
require('../inc/core/common.php');

// 未登录跳转到登录页
if(!$isUserLoggedIn) {
    header('Location: login.php');
    exit;
}

// ========== 图床配置（统一配置源，与主站 index.php / api/upload.php 共用 get_api_config()） ==========
$apiConfig = get_api_config();

$defaultApi = isset($conf['api_default']) ? $conf['api_default'] : '';
// 统一口径：一律走 api_config_enabled()，与后台/仪表盘/权限校验保持一致。
// 直接判 isset($conf[$ek]) && =='1' 会漏掉"记录缺失"的情形，导致同一请求内
// 不同位置对同一接口给出不同判断。
$defaultValid = ($defaultApi !== '') && api_config_enabled($conf, $defaultApi);
if(!$defaultValid) {
    $defaultApi = '';
    foreach($apiConfig as $key => $cfg) {
        if(api_config_enabled($conf, $key)) { $defaultApi = $key; break; }
    }
}

$s3Configs = array();
if(isset($conf['s3_storage_configs']) && !empty($conf['s3_storage_configs'])) {
    $decoded = json_decode($conf['s3_storage_configs'], true);
    if(is_array($decoded)) {
        foreach($decoded as &$s3cfg) {
            if(isset($s3cfg['secret_key'])) {
                $s3cfg['secret_key'] = ct_decrypt($s3cfg['secret_key']);
            }
        }
        unset($s3cfg);
        foreach($decoded as $i => $s3) {
            if(isset($s3['enabled']) && $s3['enabled'] === '1') {
                $s3Configs[$i] = $s3;
            }
        }
    }
}

$siteName    = isset($conf['name']) ? $conf['name'] : '图床';
// 稳定运营天数：按后台「网站设置 → 建站时间」计算；未设置时不显示该段
$siteRunDays = null;
$siteBuildTime = trim((string)($conf['time'] ?? ''));
if($siteBuildTime !== '') {
    $buildTs = strtotime($siteBuildTime);
    if($buildTs && $buildTs <= time()) {
        $siteRunDays = (int)floor((time() - $buildTs) / 86400);
    }
}
// 弹窗通知内容：为空则前端不弹出；配合内容哈希实现"关闭后不再弹出，直到内容变更"
$siteNotice  = !empty($conf['jieshao']) ? $conf['jieshao'] : '';
$siteNoticeHash = $siteNotice !== '' ? md5($siteNotice) : '';
// 警告固定横幅内容
$siteWarning = !empty($conf['Copyright']) ? $conf['Copyright'] : '';
$siteEmail   = isset($conf['email']) && $conf['email'] !== '' ? $conf['email']
             : (isset($conf['picui_email']) ? $conf['picui_email'] : '');
$csrfToken   = csrf_token();
$username    = isset($currentUser['username']) ? $currentUser['username'] : '用户';
$userAvatar  = !empty($currentUser['avatar']) ? $currentUser['avatar'] : '';
$userRole    = $currentUserRole;
$isSuperAdmin = ($userRole === 'super_admin');
$firstChar   = mb_substr($username, 0, 1, 'UTF-8');

// 个人信息展示字段（用于 home-section 顶部个人信息卡）
$userEmail       = isset($currentUser['email']) && $currentUser['email'] !== '' ? $currentUser['email'] : '';
$userCreatedAt   = isset($currentUser['created_at']) && $currentUser['created_at'] ? $currentUser['created_at'] : '';
$userLastLogin   = isset($currentUser['last_login']) && $currentUser['last_login'] ? $currentUser['last_login'] : '';
$userEmailDisplay = $userEmail !== '' ? htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8') : '未设置';
$userCreatedText  = $userCreatedAt !== '' ? date('Y-m-d', strtotime($userCreatedAt)) : '-';
$userLastLoginText = $userLastLogin !== '' ? date('Y-m-d H:i', strtotime($userLastLogin)) : '从未登录';

// ========== 套餐接口过滤 ==========
$allowedApiInfo = ['api_keys'=>[], 's3_ids'=>[]];
$hasApiRestriction = false;
if(!$isSuperAdmin) {
    $allowedApiInfo = get_user_allowed_apis($DB, (int)$currentUserId);
    // has_group=true 表示用户已绑定分组，即使分组内接口全部已关闭，
    // 也应标记为受限，防止前端放行全部已启用接口
    $hasApiRestriction = !empty($allowedApiInfo['api_keys']) || !empty($allowedApiInfo['s3_ids']) || !empty($allowedApiInfo['has_group']);
    // 如果默认接口被过滤掉，选一个新的
    if($hasApiRestriction && !in_array($defaultApi, $allowedApiInfo['api_keys'])) {
        $defaultApi = '';
        foreach($allowedApiInfo['api_keys'] as $ak) {
            if(api_config_enabled($conf, $ak)) { $defaultApi = $ak; break; }
        }
    }
}
// ========== 设计稿图标（内联 SVG，feather stroke；与 assets/js/ui3.js 图标集一致） ==========
$P = [
    'image'       => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/>',
    'upload'      => '<path d="M12 16V4m0 0 4 4m-4-4L8 8"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
    'link'        => '<path d="M10 14a4 4 0 0 0 6 .4l3-3a4 4 0 1 0-5.6-5.6L12 7"/><path d="M14 10a4 4 0 0 0-6-.4l-3 3a4 4 0 1 0 5.6 5.6L12 17"/>',
    'copy'        => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
    'check'       => '<path d="M4.8 12.6 9.6 17.4 19.2 6.8"/>',
    'plus'        => '<path d="M12 5v14M5 12h14"/>',
    'alert'       => '<path d="M12 3.8 2.8 19.5h18.4Z"/><path d="M12 9.5v4.6"/><circle cx="12" cy="16.9" r=".4" fill="currentColor"/>',
    'info'        => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.2"/><circle cx="12" cy="7.8" r=".4" fill="currentColor"/>',
    'grid'        => '<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/>',
    'folder'      => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
    'key'         => '<circle cx="8" cy="15" r="4.5"/><path d="m11.2 11.8 8.3-8.3M16 7l3 3M13.5 9.5l2.5 2.5"/>',
    'user'        => '<circle cx="12" cy="8" r="4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/>',
    'users'       => '<circle cx="9" cy="8.5" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 5.5a3.5 3.5 0 0 1 0 6.4M17.8 14.2A6.5 6.5 0 0 1 21.5 20"/>',
    'shield'      => '<path d="M12 3 5 5.8v5.4c0 4.6 3 7.7 7 9.3 4-1.6 7-4.7 7-9.3V5.8Z"/><path d="m9.2 11.9 2 2 3.8-4.3"/>',
    'gear'        => '<circle cx="12" cy="12" r="3.2"/><path d="M12 2.8v3M12 18.2v3M2.8 12h3M18.2 12h3M5.5 5.5l2.1 2.1M16.4 16.4l2.1 2.1M18.5 5.5l-2.1 2.1M7.6 16.4l-2.1 2.1"/>',
    'globe'       => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.7 2.6 4 5.7 4 9s-1.3 6.4-4 9c-2.7-2.6-4-5.7-4-9s1.3-6.4 4-9Z"/>',
    'db'          => '<ellipse cx="12" cy="5.5" rx="7.5" ry="2.8"/><path d="M4.5 5.5v13c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8v-13M4.5 12c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8"/>',
    'trash'       => '<path d="M4 7h16M9 7V4h6v3M6.5 7l1 13h9l1-13M10 11v6M14 11v6"/>',
    'search'      => '<circle cx="11" cy="11" r="7"/><path d="m20.5 20.5-4.8-4.8"/>',
    'eye'         => '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="3"/>',
    'crown'       => '<path d="m3 18 1.5-9L9 13l3-7 3 7 4.5-4L21 18Z"/><path d="M4 21h16"/>',
    'ticket'      => '<path d="M3 9V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2.5 2.5 0 0 0 0 5v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2.5 2.5 0 0 0 0-5Z"/><path d="M13 5v2M13 11v2M13 17v2"/>',
    'logout'      => '<path d="M14 4h-7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h7M10 12h11m0 0-3.5-3.5M21 12l-3.5 3.5"/>',
    'moon'        => '<path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z"/>',
    'sun'         => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2.5M12 19v2.5M2.5 12H5M19 12h2.5M5 5l1.8 1.8M17.2 17.2 19 19M19 5l-1.8 1.8M6.8 17.2 5 19"/>',
    'home'        => '<path d="m3.5 11 8.5-7.5L20.5 11M6 9.5V20h12V9.5"/>',
    'x'           => '<path d="M6 6l12 12M18 6 6 18"/>',
    'lock'        => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
    'mail'        => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>',
    'refresh'     => '<path d="M20 12a8 8 0 1 1-2.3-5.7M20 3v5h-5"/>',
    'ext'         => '<path d="M14 4h6v6M20 4 11 13M19 13.5V19a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5.5"/>',
    'menu'        => '<path d="M4 7h16M4 12h16M4 17h16"/>',
    'chevron-down'=> '<path d="m6 9 6 6 6-6"/>',
    'book'        => '<path d="M5 4h13a1 1 0 0 1 1 1v15H6a2 2 0 0 1-2-2Z"/><path d="M5 16a2 2 0 0 1 2-2h12"/>',
];
$ic = function ($n, $s = 0) use ($P) {
    $path = isset($P[$n]) ? $P[$n] : $P['info'];
    $size = $s ? ' style="width:' . (int)$s . 'px;height:' . (int)$s . 'px"' : '';
    return '<svg class="ic"' . $size . ' viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
};
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href('../'), ENT_QUOTES, 'UTF-8');?>">
  <title>用户中心 - <?php echo htmlspecialchars($siteName);?></title>
  <link href="../assets/css/ui3.css?v=20261222a" rel="stylesheet">
  <script src="../assets/js/ui3.js?v=20261222a"></script>
  <style>
  /* 用户中心页面级布局（仅使用 ui3.css 设计 token） */
  .spin{animation:uc-spin .9s linear infinite}
  @keyframes uc-spin{to{transform:rotate(360deg)}}
  #menuToggle,#sidebarOverlay{display:none}
  .app{min-height:100vh}
  .main{display:flex;flex-direction:column;min-height:100vh}
  .main>*{width:100%}
  .foot-note{margin-top:auto}
  .side{top:0;height:100vh}
  @media(max-width:960px){.side{position:static;height:auto}}
  .side a.mi.active{background:var(--surface2);color:var(--ink);box-shadow:inset 3px 0 0 var(--brand)}
  .side a.mi.active svg{color:var(--brand-text)}
  .side-card .val{font:800 22px var(--mono);margin:4px 0}
  .side-card .btn{width:100%}
  .side-card p{margin:0}
  /* 账号菜单 */
  .umenu{position:relative}
  .umenu .dropdown{position:absolute;right:0;top:calc(100% + 8px);min-width:212px;display:none;z-index:60;
    background:var(--surface);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);padding:6px}
  .umenu.open .dropdown{display:block}
  .umenu .di{display:flex;align-items:center;gap:9px;width:100%;text-align:left;background:none;border:0;
    border-radius:6px;padding:9px 11px;font-weight:700;color:var(--ink);min-height:38px}
  .umenu .di:hover{background:var(--surface2)}
  .umenu .di.danger{color:var(--bad)}
  .umenu .dsep{height:1px;background:var(--line);margin:6px 4px}
  .topbar .eyebrow{display:block;margin-bottom:2px}
  /* 首页 */
  .pcard-face{display:flex;gap:16px;align-items:center;flex-wrap:wrap}
  .pcard-face .avatar{width:58px;height:58px;font-size:24px;border-radius:12px}
  .pcard-face .grow{flex:1;min-width:200px}
  .pcard-face h3{font-size:20px;margin:0 0 6px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
  .plan-name{font:800 24px var(--mono);margin:8px 0;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
  .plan .code-row .btn{width:auto;margin-top:0}
  /* 上传卡 */
  .drop .vf{position:absolute;width:22px;height:22px;border:2.5px solid var(--brand);pointer-events:none;z-index:2}
  .drop .vf.tl{top:9px;left:9px;border-right:0;border-bottom:0}
  .drop .vf.tr{top:9px;right:9px;border-left:0;border-bottom:0}
  .drop .vf.bl{bottom:9px;left:9px;border-right:0;border-top:0}
  .drop .vf.br{bottom:9px;right:9px;border-left:0;border-top:0}
  .qitem .thumb{width:46px;height:46px;border-radius:4px;flex:none;background:var(--surface2);display:grid;place-items:center;overflow:hidden}
  .qitem .thumb img{width:100%;height:100%;object-fit:cover;display:block}
  .qitem .bar{margin-top:6px}
  /* 我的图片 */
  .imgcard .veil a.btnv{width:38px;height:38px;border-radius:7px;border:1px solid rgba(255,255,255,.5);
    background:rgba(6,8,11,.6);color:#fff;display:grid;place-items:center;padding:0}
  .imgcard .veil a.btnv:hover{background:var(--brand);color:var(--brand-ink);border-color:var(--brand)}
  .imgcard .thumb .ph{position:absolute;inset:0;display:none;place-items:center;color:var(--muted)}
  .imgcard .thumb .ph svg{width:34px;height:34px}
  .imgcard .meta .sub{font-size:12.5px;color:var(--muted);line-height:1.6}
  .imgcard .meta .sub span{display:inline-flex;align-items:center;gap:4px;margin-right:8px;white-space:nowrap}
  .imgcard .meta .sub svg{width:13px;height:13px}
  .pager .page-btn{display:inline-flex;align-items:center;justify-content:center;min-width:38px;min-height:34px;
    border:1px solid var(--line);background:var(--surface);border-radius:6px;padding:0 9px;font-weight:700;color:var(--muted)}
  .pager .page-btn:hover{border-color:var(--brand);color:var(--brand-text)}
  .pager .page-btn.active{background:var(--brand);border-color:var(--brand);color:var(--brand-ink)}
  .pager .page-btn[disabled]{opacity:.45;cursor:default}
  .pager .page-info{color:var(--muted);font-size:13px}
  /* 密钥 */
  .kwrap .setrow{padding:16px;align-items:center}
  .kwrap .setrow .grow>div{line-height:1.6}
  .kacts{display:flex;gap:6px;flex-wrap:wrap;flex:none}
  /* 套餐 */
  .pricing-loading{padding:40px 16px;text-align:center;color:var(--muted)}
  .pricing-error{padding:32px 16px;text-align:center;color:var(--bad);border:1px dashed var(--line);border-radius:var(--radius)}
  /* 弹窗 / 预览 */
  .modal-bg{display:none}
  .modal-bg.show{display:grid}
  .modal .field{margin-bottom:14px}
  /* 提示胶囊语义色（设计稿仅品牌色，错误/警告沿用同形态换色以保可见性） */
  #toast.toast-error{background:var(--bad);color:#fff}
  #toast.toast-warning{background:var(--warn);color:#fff}
  .preview-bg{display:none}
  .preview-bg.show{display:grid}
  .preview-bg .viewer-close{position:fixed;top:18px;right:18px;width:42px;height:42px;border-radius:8px;
    border:1px solid rgba(255,255,255,.4);background:rgba(6,8,11,.6);color:#fff;display:grid;place-items:center}
  .preview-bg .viewer-close:hover{background:var(--brand);color:var(--brand-ink)}
  .kv{grid-template-columns:120px 1fr}
  .foot-note{border-top:1px solid var(--line);margin-top:auto;padding-top:20px;color:var(--muted);font-size:12.5px}
  .foot-note a{color:var(--brand-text);font-weight:700}
  @media(max-width:680px){.kpis.metrics3{grid-template-columns:1fr}}
  @media(max-width:960px){.umenu .dropdown{right:0}}
  </style>
</head>
<body>
  <button class="btn sm" id="menuToggle" aria-label="展开菜单"><?php echo $ic('menu', 16);?></button>
  <div id="sidebarOverlay"></div>

<?php if($siteNotice !== ''): ?>
  <!-- 站内通知弹窗 -->
  <div class="modal-bg" id="noticeModalOverlay">
    <div class="modal" role="dialog" aria-modal="true">
      <h3><?php echo $ic('alert', 18);?> 站内通知</h3>
      <div class="warnbox"><?php echo htmlspecialchars($siteNotice);?></div>
      <div class="mfoot">
        <button type="button" class="btn primary" id="noticeModalClose">知道了</button>
      </div>
    </div>
  </div>
<?php endif; ?>

  <div class="app">
    <!-- ============ SIDEBAR ============ -->
    <aside class="side" id="sidebar">
      <div class="who">
        <span class="avatar"><?php echo htmlspecialchars($firstChar, ENT_QUOTES, 'UTF-8');?></span>
        <div style="min-width:0">
          <b id="sideUserName"><?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');?></b>
          <div class="small muted" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis" id="sideUserEmail"><?php echo $userEmailDisplay;?></div>
        </div>
      </div>

      <nav class="menu side-nav">
        <a class="mi active" href="#home-section"><?php echo $ic('home');?> 首页</a>
        <a class="mi" href="#gallery-section"><?php echo $ic('image');?> 我的图片</a>
        <a class="mi" href="#pricing-section"><?php echo $ic('crown');?> 套餐中心</a>
        <a class="mi" href="#apikeys-section"><?php echo $ic('key');?> API 密钥</a>
        <?php if($isSuperAdmin): ?>
        <div class="grp">超级管理员</div>
        <a class="mi" href="../admin/index.php"><?php echo $ic('shield');?> 管理后台</a>
        <a class="mi" href="../admin/user.php"><?php echo $ic('user');?> 修改信息</a>
        <a class="mi" href="../admin/setting.php"><?php echo $ic('gear');?> 系统设置</a>
        <?php endif; ?>
        <a class="mi" href="../index.php"><?php echo $ic('globe');?> 返回首页</a>
      </nav>

      <div class="side-card">
        <div class="small muted" style="font-weight:800">我的存储</div>
        <div class="val" id="storageTag">--</div>
        <div class="bar"><i id="storageFill" style="width:0%"></i></div>
        <p class="small muted" style="margin-top:6px"><span id="storageUsed">已用 0 B</span> / <span id="storageTotal">上限 0 B</span></p>
      </div>

      <?php if(!empty($siteEmail)): ?>
      <div class="side-card">
        <div class="small muted" style="font-weight:800;margin-bottom:6px">联系我们</div>
        <button class="btn sm" type="button" onclick="copyContactEmail('<?php echo htmlspecialchars($siteEmail, ENT_QUOTES); ?>')">
          <?php echo $ic('mail', 15);?><span><?php echo htmlspecialchars($siteEmail); ?></span><span class="contact-copy-icon" style="display:inline-flex"><?php echo $ic('copy', 14);?></span>
        </button>
      </div>
      <?php endif; ?>
    </aside>

    <!-- ============ MAIN ============ -->
    <section class="main">
      <!-- TOPBAR -->
      <header class="topbar">
        <div>
          <span class="eyebrow">User Center</span>
          <h2 class="pt">个人中心</h2>
        </div>
        <span class="sp"></span>
        <span class="clock" id="clockDisplay"><span></span></span>
        <button class="btn sm" id="themeToggle" type="button" title="切换主题" aria-label="切换主题"><?php echo $ic('moon', 15);?></button>
        <a class="btn sm" href="../api_doc.php" title="API 文档"><?php echo $ic('book', 15);?> API 文档</a>
        <div class="umenu" id="userMenu">
          <button type="button" class="userchip" id="userMenuToggle" aria-haspopup="true" aria-expanded="false">
            <span class="avatar">
              <?php if($userAvatar): ?>
              <img src="<?php echo htmlspecialchars($userAvatar);?>" alt="avatar" style="width:100%;height:100%;object-fit:cover;border-radius:50%">
              <?php else: ?>
              <span id="userMenuInitial"><?php echo htmlspecialchars($firstChar);?></span>
              <?php endif; ?>
            </span>
            <span id="userMenuName"><?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');?></span>
            <?php echo $ic('chevron-down', 15);?>
          </button>
          <div class="dropdown" id="userMenuDropdown" role="menu">
            <a href="#profile-section" class="di" id="menuProfile" role="menuitem">
              <?php echo $ic('user', 16);?> 修改信息
            </a>
            <button type="button" class="di" id="menuChangePwd" role="menuitem">
              <?php echo $ic('lock', 16);?> 修改密码
            </button>
            <div class="dsep"></div>
            <button type="button" class="di danger" id="menuLogout" role="menuitem">
              <?php echo $ic('logout', 16);?> 退出登录
            </button>
          </div>
        </div>
      </header>

      <?php if($siteWarning): ?>
      <div class="warnbox" style="margin:0 0 18px"><?php echo htmlspecialchars($siteWarning);?></div>
      <?php endif; ?>

      <!-- 首页聚合：个人信息 + 统计 + 套餐 + 上传 -->
      <section id="home-section" class="page-section">
      <!-- 个人信息卡片 -->
      <article class="card" id="profileCard" style="margin-bottom:16px">
        <div class="pcard-face">
          <span class="avatar">
            <?php if($userAvatar !== ''): ?>
              <img src="<?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8'); ?>" style="width:100%;height:100%;object-fit:cover;border-radius:12px">
            <?php else: ?>
              <span><?php echo htmlspecialchars($firstChar, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php endif; ?>
          </span>
          <div class="grow">
            <h3>
              <span id="profileNameText"><?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8'); ?></span>
              <span class="tag <?php echo $isSuperAdmin ? 'warn' : 'blue'; ?>"><?php echo $isSuperAdmin ? '超级管理员' : '普通用户'; ?></span>
            </h3>
            <div class="small muted">
              <span id="profileEmailText"><?php echo $userEmailDisplay; ?></span> · 套餐 <span id="profilePkgName">-</span>
              · 注册于 <?php echo $userCreatedText; ?>
              · 最后登录 <?php echo $userLastLoginText; ?>
            </div>
          </div>
          <button class="btn" type="button" onclick="switchSection('profile-section')"><?php echo $ic('user', 15);?> 修改信息</button>
        </div>
      </article>

      <!-- 统计卡片 -->
      <div class="kpis" id="stats-section">
        <div class="kpi">
          <div class="lab"><span>累计图片</span><?php echo $ic('image');?></div>
          <b id="statMyImages">0</b>
          <div class="sub">含全部接口</div>
        </div>
        <div class="kpi">
          <div class="lab"><span>已用空间</span><?php echo $ic('db');?></div>
          <b id="statMySize">0 B</b>
          <div class="sub" id="statSizeLimit">上限 -</div>
        </div>
        <?php if($isSuperAdmin): ?>
        <div class="kpi">
          <div class="lab"><span>总用户</span><?php echo $ic('users');?></div>
          <b id="statTotalUsers">0</b>
          <div class="sub">全站注册用户</div>
        </div>
        <div class="kpi">
          <div class="lab"><span>今日上传</span><?php echo $ic('upload');?></div>
          <b id="statTodayUploads">0</b>
          <div class="sub">全站今日新增</div>
        </div>
        <?php else: ?>
        <div class="kpi">
          <div class="lab"><span>我的图片</span><?php echo $ic('grid');?></div>
          <b id="statTotalImages">0 张</b>
          <div class="sub">当前列表可见</div>
        </div>
        <div class="kpi">
          <div class="lab"><span>在线状态</span><?php echo $ic('check');?></div>
          <b>正常</b>
          <div class="sub">账号启用中</div>
        </div>
        <?php endif; ?>
      </div>

      <!-- 套餐中心 + 上传区 -->
      <div class="grid2" style="align-items:start">
        <div class="card plan" id="package-section" style="height:auto">
          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <h3 style="flex:1">我的套餐</h3>
            <span class="tag ok" id="pkgStatusBadge" style="display:none;">生效中</span>
          </div>
          <div class="plan-name">
            <?php echo $ic('crown', 20);?> <span id="pkgName">加载中...</span>
            <span class="tag" id="pkgLevelBadge">-</span>
          </div>
          <div class="small muted">
            <span id="pkgStorageLine">存储用量 0 B / 0 B</span> · <span id="pkgExpireText">到期：-</span>
          </div>
          <div class="bar"><i id="pkgStorageFill" style="width:0%"></i></div>
          <div class="field" style="margin-top:18px">
            <label class="fl">兑换码开通 / 续期</label>
            <div class="code-row">
              <input type="text" id="redeemCodeInput" placeholder="请输入兑换码" autocomplete="off">
              <button class="btn primary" id="redeemBtn" type="button"><?php echo $ic('ticket', 15);?> 兑换</button>
            </div>
            <div class="hint">同级顺延到期时间，更高等级覆盖，降级默认拦截。</div>
          </div>
          <button class="btn" type="button" onclick="switchSection('pricing-section')">查看全部套餐</button>
        </div>

        <article class="card" id="upload-section" style="height:auto">
          <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
            <h3 style="flex:1">上传图片</h3>
            <span class="tag blue" id="selectedHostName">-</span>
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap;margin:12px 0;align-items:center">
            <label class="fl" for="apiSelect" style="margin:0">选择图床</label>
            <select id="apiSelect" style="flex:1;min-width:170px;width:auto">
              <?php
              $apiIdx = 0;
              foreach($apiConfig as $key => $cfg):
                  $enableKey = 'api_'.$key.'_enable';
                  $aliasKey  = 'api_'.$key.'_alias';
                  $maxKey    = 'api_'.$key.'_maxsize';
                  $enabled = api_config_enabled($conf, $key);
                  if($enabled):
                      if($hasApiRestriction && !in_array($key, $allowedApiInfo['api_keys'])) { $apiIdx++; continue; }
                      $name = (isset($conf[$aliasKey]) && $conf[$aliasKey] !== '') ? $conf[$aliasKey] : $cfg['name'];
                      $maxSize = (isset($conf[$maxKey]) && $conf[$maxKey] !== '') ? floatval($conf[$maxKey]) : $cfg['max_size'];
                      $sel = ($defaultApi === $key) ? ' selected' : '';
              ?>
              <option value="<?php echo htmlspecialchars((string)$key);?>" data-maxsize="<?php echo $maxSize;?>" data-type="api"<?php echo $sel;?>><?php echo htmlspecialchars($name);?></option>
              <?php endif; $apiIdx++; endforeach; ?>
              <?php if(!empty($s3Configs)): ?>
              <?php
              $hasVisibleS3 = false;
              foreach($s3Configs as $i => $s3):
                  if($hasApiRestriction && !in_array($i, $allowedApiInfo['s3_ids'])) continue;
                  $hasVisibleS3 = true;
              endforeach;
              if($hasVisibleS3):
              ?>
              <optgroup label="── S3 存储 ──">
              <?php foreach($s3Configs as $i => $s3):
                  if($hasApiRestriction && !in_array($i, $allowedApiInfo['s3_ids'])) continue;
                  $s3Name = htmlspecialchars($s3['name'], ENT_QUOTES, 'UTF-8');
                  $s3MaxSize = floatval($s3['max_size'] ?? '10');
                  if($s3MaxSize <= 0) $s3MaxSize = 10;
              ?>
                <option value="s3:<?php echo $i;?>" data-maxsize="<?php echo $s3MaxSize;?>" data-type="s3" data-s3id="<?php echo $i;?>"><?php echo $s3Name;?></option>
              <?php endforeach; ?>
              </optgroup>
              <?php endif; ?>
              <?php endif; ?>
            </select>
            <span class="tag warn">最大 <span id="maxSizeDisplay">10 MB</span></span>
          </div>

          <div class="drop" id="dropZone">
            <span class="vf tl"></span><span class="vf tr"></span><span class="vf bl"></span><span class="vf br"></span>
            <span class="vf-tag">REC · UPLOAD</span>
            <div class="big" id="dropZoneIcon"><?php echo $ic('upload', 27);?></div>
            <h3 id="dropZoneTitle">拖拽图片到这里</h3>
            <p class="muted small" id="dropZoneSubtitle" style="margin:0 0 16px">或 Ctrl+V 粘贴截图 · 支持批量多图 · 超出接口上限的文件会被跳过</p>
            <div class="file-names small muted" id="dropZoneFileNames" style="display:none;margin-bottom:12px"></div>
            <button class="btn primary" id="browseBtn" type="button" style="position:relative;z-index:3"><?php echo $ic('folder', 15);?> 浏览文件</button>
            <div class="chiprow" style="justify-content:center;position:relative;z-index:3">
              <span>JPG</span><span>PNG</span><span>GIF</span><span>WebP</span><span>SVG</span><span>BMP</span>
            </div>
            <input type="file" id="fileInput" accept="image/*" multiple style="display:none;">
            <div id="fileHint" class="small muted" style="margin-top:10px;position:relative;z-index:3"></div>
          </div>

          <div id="fileListWrap" style="display:none;">
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px">
              <b style="flex:1">已选文件 <span class="tag" id="fileCountEl">0</span></b>
              <button class="btn sm" id="clearFilesBtn" type="button"><?php echo $ic('x', 14);?> 清空</button>
            </div>
            <div class="queue" id="fileListEl"></div>
          </div>

          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:14px">
            <button class="btn primary" id="uploadBtn" type="button" disabled>
              <span id="btnIcon"><?php echo $ic('upload', 15);?></span>
              <span id="btnLabel">上传</span>
              (<span id="uploadCountEl">0</span>)
            </button>
            <button class="btn" id="clearAllBtn" type="button" style="display:none;"><?php echo $ic('trash', 15);?> 清空</button>
            <span class="small muted" id="statusText">未选择文件</span>
          </div>

          <div id="progressWrap" style="display:none;margin-top:14px">
            <div class="small muted" id="progressTitle">正在上传...</div>
            <div class="bar"><i id="progressBar" style="width:0%"></i></div>
            <div class="small muted" id="progressDetail" style="margin-top:6px"></div>
          </div>

          <div id="resultWrap" style="display:none;margin-top:14px">
            <div class="result-ok" id="successBox" style="display:none;">
              <b><?php echo $ic('check', 16);?> 上传成功</b>
              <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:9px">
                <input type="text" id="resultLinkText" readonly style="flex:1;min-width:200px;font-family:var(--mono);font-size:12.5px">
                <button class="btn sm" id="copyBtn" type="button"><?php echo $ic('copy', 14);?> 复制</button>
              </div>
            </div>
            <div class="result-bad" id="errorBox" style="display:none;">
              <b><?php echo $ic('alert', 16);?> 上传失败</b>
              <p id="errorMsg" class="small" style="margin:8px 0 0;white-space:pre-wrap"></p>
            </div>
          </div>
        </article>
      </div>
      </section><!-- /home-section -->

      <!-- 修改信息 -->
      <section id="profile-section" class="page-section" style="display:none">
        <h3 style="font-size:21px;margin:0 0 18px">修改信息</h3>
        <div class="grid2" style="align-items:start">
          <div class="card" style="text-align:center">
            <span class="avatar" style="width:72px;height:72px;font-size:30px;border-radius:14px;margin:0 auto">
              <?php if($userAvatar !== ''): ?>
              <img src="<?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8');?>" alt="<?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');?>" style="width:100%;height:100%;object-fit:cover;border-radius:14px">
              <?php else: ?>
              <span id="profileAvatarInitial"><?php echo htmlspecialchars($firstChar, ENT_QUOTES, 'UTF-8');?></span>
              <?php endif; ?>
            </span>
            <h3 style="margin-top:14px;display:flex;gap:8px;align-items:center;justify-content:center;flex-wrap:wrap">
              <span id="profileSideName"><?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');?></span>
              <span class="tag <?php echo $isSuperAdmin ? 'warn' : 'blue';?>"><?php echo $isSuperAdmin ? '超级管理员' : '普通用户';?></span>
            </h3>
            <dl class="kv" style="text-align:left;margin-top:16px">
              <dt>用户名</dt><dd id="profileSideUsername"><?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');?></dd>
              <dt>邮箱</dt><dd id="profileSideEmail"><?php echo $userEmailDisplay;?></dd>
              <dt>注册时间</dt><dd><?php echo htmlspecialchars($userCreatedText, ENT_QUOTES, 'UTF-8');?></dd>
              <dt>最后登录</dt><dd><?php echo htmlspecialchars($userLastLoginText, ENT_QUOTES, 'UTF-8');?></dd>
            </dl>
          </div>
          <div class="card">
            <form id="profileForm" autocomplete="off">
              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');?>">
              <div class="field">
                <label class="fl" for="profileUsername">用户名</label>
                <input type="text" id="profileUsername" name="username" maxlength="32" value="<?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');?>">
                <div class="hint">3-32 个字符，支持字母、数字、下划线与中文。</div>
              </div>
              <div class="field">
                <label class="fl" for="profileEmail">邮箱</label>
                <input type="email" id="profileEmail" name="email" maxlength="120" value="<?php echo htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8');?>">
                <div class="hint">用于接收账号相关通知，可留空。</div>
              </div>
              <div style="display:flex;gap:10px;flex-wrap:wrap">
                <button type="button" class="btn primary" id="profileSaveBtn"><?php echo $ic('check', 15);?> 保存修改</button>
                <button type="button" class="btn" id="profileChangePwdBtn"><?php echo $ic('lock', 15);?> 修改密码</button>
              </div>
            </form>
          </div>
        </div>
      </section>

      <!-- 图片管理 -->
      <section class="page-section" id="gallery-section" style="display:none">
        <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:16px">
          <div style="flex:1;min-width:200px">
            <h3 style="font-size:21px;margin:4px 0 0">我的图片</h3>
          </div>
          <button class="btn" id="refreshGallery" type="button"><?php echo $ic('refresh', 15);?> 刷新</button>
          <button class="btn primary" type="button" onclick="switchSection('home-section')"><?php echo $ic('upload', 15);?> 上传图片</button>
        </div>
        <div class="toolbar">
          <div class="grow" style="position:relative;display:flex;align-items:center">
            <span style="position:absolute;left:12px;display:flex;color:var(--muted)"><?php echo $ic('search', 15);?></span>
            <input type="text" id="gallerySearch" placeholder="搜索文件名…" style="padding-left:36px">
          </div>
          <?php if($isSuperAdmin): ?>
          <label class="small muted" for="userFilter" style="display:inline-flex;align-items:center;gap:6px"><?php echo $ic('users', 15);?> 筛选用户</label>
          <select id="userFilter" style="width:auto">
            <option value="0">全部用户</option>
          </select>
          <?php endif; ?>
          <span class="tag" id="galleryTotal">共 0 张</span>
        </div>
        <div class="imggrid" id="galleryGrid">
          <div class="empty" style="grid-column:1/-1"><?php echo $ic('image', 42);?><div>加载中...</div></div>
        </div>
        <div class="pager" id="pagination"></div>
      </section>

      <!-- API 密钥管理 -->
      <section class="page-section" id="apikeys-section" style="display:none">
        <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
          <h3 style="font-size:21px;margin:0;flex:1">API 密钥</h3>
          <button class="btn primary" onclick="akOpenCreate()" type="button"><?php echo $ic('key', 15);?> 生成新密钥</button>
        </div>
        <p class="muted small" style="margin:0 0 14px">
          用于 Bearer API 上传（<span class="mono">Authorization: Bearer sk-xxx</span>）。
          <b style="color:var(--warn)">明文仅展示一次</b>，库中只存 SHA-256 哈希；每用户最多 20 个，当前 <b id="akCountTip">0</b> 个。
        </p>
        <div id="akListContainer">
          <div class="empty"><?php echo $ic('refresh', 18);?> 加载中...</div>
        </div>
      </section>

      <!-- 套餐购买（AJAX 加载 pricing.php?embed=1） -->
      <section id="pricing-section" class="page-section" style="display:none">
        <div class="pricing-loading" id="pricingLoading"><?php echo $ic('refresh', 16);?> 正在加载套餐购买页面...</div>
        <div class="pricing-error" id="pricingError" style="display:none">
          <p><?php echo $ic('alert', 16);?> 加载失败，请重试</p>
          <button type="button" class="btn sm" id="pricingRetry"><?php echo $ic('refresh', 14);?> 重试</button>
        </div>
        <div id="pricingContent"></div>
      </section>

      <!-- 页脚 -->
      <div class="foot-note">
        <div>&copy; <?php echo date('Y');?> <?php echo htmlspecialchars($siteName);?> 版权所有<?php if ($siteRunDays !== null): ?> · 已稳定运营 <strong><?php echo (int)$siteRunDays;?>天</strong><?php endif; ?></div>
        <?php if(!empty($conf['icp'])): ?>
        <div style="margin-top:4px;"><a target="_blank" href="https://beian.miit.gov.cn/" rel="noopener"><?php echo htmlspecialchars($conf['icp']);?></a></div>
        <?php endif; ?>
      </div>
    </section>
  </div>

  <!-- Toast 容器 -->
  <div id="toast"></div>

  <!-- 确认弹窗（由 showConfirm 动态渲染，样式对齐设计稿 .confirm-box） -->
  <div id="confirmLayer"></div>

  <!-- 修改密码弹窗 -->
  <div class="modal-bg" id="pwdModalOverlay">
    <div class="modal">
      <h3><?php echo $ic('lock', 18);?> 修改密码</h3>
      <form id="pwdForm" autocomplete="off" style="margin-top:12px">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');?>">
        <div class="field">
          <label class="fl" for="oldPassword">原密码</label>
          <input type="password" id="oldPassword" name="old_password" placeholder="请输入原密码" required>
        </div>
        <div class="field">
          <label class="fl" for="newPassword">新密码</label>
          <input type="password" id="newPassword" name="new_password" placeholder="6-64位字符" required>
        </div>
        <div class="field">
          <label class="fl" for="confirmNewPassword">确认新密码</label>
          <input type="password" id="confirmNewPassword" name="confirm_new_password" placeholder="请再次输入新密码" required>
        </div>
      </form>
      <div class="mfoot">
        <button class="btn" id="pwdCancel" type="button">取消</button>
        <button class="btn primary" id="pwdConfirm" type="button"><?php echo $ic('check', 15);?> 确认修改</button>
      </div>
    </div>
  </div>

  <!-- 生成 API 密钥弹窗 -->
  <div class="modal-bg" id="createKeyOverlay">
    <div class="modal">
      <h3><?php echo $ic('key', 18);?> 生成新 API 密钥</h3>
      <div style="margin-top:12px">
        <div class="field">
          <label class="fl" for="akKeyName">密钥名称</label>
          <input type="text" id="akKeyName" placeholder="如：CLI 上传工具 / 个人博客" maxlength="100" required>
          <div class="hint">名称用于区分不同用途的密钥，最多 100 字符。生成后明文仅展示一次。</div>
        </div>
      </div>
      <div class="mfoot">
        <button class="btn" id="akCreateCancel" type="button">取消</button>
        <button class="btn primary" id="akCreateConfirm" type="button"><?php echo $ic('check', 15);?> 生成</button>
      </div>
    </div>
  </div>

  <!-- 明文密钥展示弹窗（仅展示一次） -->
  <div class="modal-bg" id="plainKeyOverlay">
    <div class="modal">
      <h3><?php echo $ic('alert', 18);?> 密钥已生成（仅展示一次）</h3>
      <div style="margin-top:10px">
        <div class="warnbox" style="margin:0">请立即复制保存；关闭后不再显示明文，可在列表中点击复制。</div>
        <div id="akPlainBox" class="code blk mono" style="margin-top:12px;word-break:break-all"></div>
        <p class="small muted" style="margin-top:8px">前缀：<span id="akPlainPrefix" class="mono" style="color:var(--brand-text);font-weight:700"></span></p>
      </div>
      <div class="mfoot">
        <button class="btn primary" id="akCopyBtn" type="button"><?php echo $ic('copy', 15);?> 复制密钥</button>
        <button class="btn" id="akPlainClose" type="button">我已保存</button>
      </div>
    </div>
  </div>

  <!-- 图片查看器 -->
  <div class="preview-bg" id="viewerOverlay">
    <button class="viewer-close" id="viewerClose" type="button" aria-label="关闭"><?php echo $ic('x', 18);?></button>
    <div>
      <img class="viewer-img" id="viewerImg" alt="">
      <div class="cap" id="viewerInfo"></div>
    </div>
  </div>
<script>
// ===== 全局配置 =====
var csrfToken = <?php echo json_encode($csrfToken);?>;
var isSuperAdmin = <?php echo $isSuperAdmin ? 'true' : 'false';?>;
var username = <?php echo json_encode($username);?>;

// ===== 图标（复用 assets/js/ui3.js 的内联 SVG 图标集） =====
function ic(name, size, cls){
  var h = window.UI3.icon(name, size);
  return cls ? h.replace('class="ic"', 'class="ic ' + cls + '"') : h;
}
// ===== 全局工具 =====
function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}
// 复制联系邮箱到剪贴板
function copyContactEmail(email) {
  var icon = event.currentTarget.querySelector('.contact-copy-icon');
  if (navigator.clipboard) {
    navigator.clipboard.writeText(email).then(function() {
      if (icon) { icon.innerHTML = ic('check', 14); }
      setTimeout(function() { if (icon) { icon.innerHTML = ic('copy', 14); } }, 1500);
    });
  } else {
    var ta = document.createElement('textarea');
    ta.value = email; document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); if (icon) { icon.innerHTML = ic('check', 14); } setTimeout(function() { if (icon) { icon.innerHTML = ic('copy', 14); } }, 1500); } catch(e) {}
    document.body.removeChild(ta);
  }
}
function escAttr(s){return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
// L3: URL 协议白名单校验，防止 javascript:/vbscript:/data: 等 URL 注入
function safeUrl(url){
  var u=String(url).trim().toLowerCase();
  if(u===''||u==='#')return url;
  if(/^(https?:|mailto:|tel:|ftp:|\/|\.\/|\.\.\/|#|data:image\/)/.test(u))return url;
  return '';
}
function formatSize(bytes){
  if(bytes == -1) return '无限制';
  if(!bytes||bytes<=0) return '0 B';
  if(bytes<1024) return bytes+' B';
  if(bytes<1048576) return (bytes/1024).toFixed(1)+' KB';
  if(bytes<1073741824) return (bytes/1048576).toFixed(1)+' MB';
  return (bytes/1073741824).toFixed(2)+' GB';
}
function formatDate(str){
  if(!str) return '';
  return str.replace('T',' ').substring(0,16);
}

// ===== 自定义通知（设计稿 #toast） =====
function notify(msg, type){
  var t = document.getElementById('toast');
  if(!t){ t = document.createElement('div'); t.id = 'toast'; document.body.appendChild(t); }
  // 设计稿只有品牌色胶囊；错误/警告沿用同一形态但换成对应语义色，保证可见性
  t.className = 'show' + (type === 'error' ? ' toast-error' : type === 'warning' ? ' toast-warning' : '');
  t.textContent = msg;
  clearTimeout(t._h);
  t._h = setTimeout(function(){ t.className = ''; }, 2800);
}

// ===== 自定义确认框（对齐设计稿 .confirm-box：圆形图标 + 缩进正文 + 右对齐按钮） =====
function showConfirm(title, msg, confirmText){
  return new Promise(function(resolve){
    var danger = /删除|清空|退出|停用|禁用|重置|覆盖/.test(String(title) + String(confirmText || ''));
    var bg = document.getElementById('confirmLayer');
    if(!bg){
      bg = document.createElement('div');
      bg.id = 'confirmLayer';
      document.body.appendChild(bg);
    }
    bg.innerHTML = '<div class="confirm-bg">'
      + '<div class="confirm-box" role="alertdialog" aria-modal="true">'
      + '<div class="confirm-head"><span class="confirm-ic' + (danger ? ' danger' : '') + '">' + ic(danger ? 'alert' : 'info', 21) + '</span>'
      + '<h3>' + esc(title) + '</h3></div>'
      + '<p class="confirm-text">' + esc(msg) + '</p>'
      + '<div class="confirm-foot"><button class="btn" type="button" data-cancel>取消</button>'
      + '<button class="btn ' + (danger ? 'danger-solid' : 'primary') + '" type="button" data-ok>' + esc(confirmText || '确定') + '</button></div>'
      + '</div></div>';

    var box = bg.firstElementChild;
    var done = function(v){
      bg.innerHTML = '';
      document.removeEventListener('keydown', onKey);
      resolve(v);
    };
    var onKey = function(e){ if(e.key === 'Escape') done(false); };
    box.querySelector('[data-cancel]').addEventListener('click', function(){ done(false); });
    box.querySelector('[data-ok]').addEventListener('click', function(){ done(true); });
    box.addEventListener('click', function(e){ if(e.target === box) done(false); });
    document.addEventListener('keydown', onKey);
    setTimeout(function(){ var t = box.querySelector(danger ? '[data-cancel]' : '[data-ok]'); if(t) t.focus(); }, 30);
  });
}

// ===== 主题切换 =====
(function initTheme(){
  var saved = localStorage.getItem('theme') || 'light';
  document.documentElement.setAttribute('data-theme', saved);
  document.getElementById('themeToggle').innerHTML = ic(saved === 'dark' ? 'sun' : 'moon', 15);
})();
document.getElementById('themeToggle').addEventListener('click', function(){
  var cur = document.documentElement.getAttribute('data-theme');
  var next = cur === 'dark' ? 'light' : 'dark';
  document.documentElement.setAttribute('data-theme', next);
  localStorage.setItem('theme', next);
  this.innerHTML = ic(next === 'dark' ? 'sun' : 'moon', 15);
});

// ===== 时钟（设计稿仅显示时:分:秒）=====
var clockDisplay = document.getElementById('clockDisplay');
function pad2(n){ return (n < 10 ? '0' : '') + n; }
function tick(){
  var n = new Date();
  clockDisplay.querySelector('span').textContent =
    pad2(n.getHours()) + ':' + pad2(n.getMinutes()) + ':' + pad2(n.getSeconds());
}
tick(); setInterval(tick, 1000);

// ===== 侧边栏 =====
document.getElementById('menuToggle').addEventListener('click', function(){
  document.getElementById('sidebar').classList.add('open');
  document.getElementById('sidebarOverlay').classList.add('show');
});
document.getElementById('sidebarOverlay').addEventListener('click', function(){
  document.getElementById('sidebar').classList.remove('open');
  this.classList.remove('show');
});
// ===== Section 切换显示 =====
// 隐藏所有 .page-section，仅显示目标 section；同步侧边栏 active 状态
// sectionFirstLoad：首屏初始化标志，避免与脚本末尾的预加载（loadStats/loadImages/loadPackageInfo/akLoadList）重复触发 AJAX
var sectionFirstLoad = true;
function switchSection(targetId, skipPush){
  // 隐藏所有 .page-section
  document.querySelectorAll('.page-section').forEach(function(el){
    el.style.display = 'none';
  });
  // 定位目标
  var target = document.getElementById(targetId);
  if(!target){
    targetId = 'home-section';
    target = document.getElementById(targetId);
  }
  // 显示目标
  target.style.display = '';
  // 更新侧边栏 active
  document.querySelectorAll('.side-nav a').forEach(function(a){
    a.classList.remove('active');
  });
  var activeLink = document.querySelector('.side-nav a[href="#' + targetId + '"]');
  if(activeLink) activeLink.classList.add('active');
  // 切换区块时 AJAX 无感刷新对应内容（§ 2.5 无刷新操作规范）
  // pricing-section 总是触发加载（loadPricingSection 有 data-loaded 缓存，重复调用安全）
  // 其他区块首屏跳过（避免与脚本末尾的预加载重复请求），用户主动切换时刷新
  if(targetId === 'pricing-section'){
    loadPricingSection();
  } else if(!sectionFirstLoad){
    refreshSection(targetId);
  }
  // 同步 URL（不带 hash），用 pushState 便于浏览器前进/后退
  // 注意：仅用 history.state 记忆 section，不用 sessionStorage
  // 原因：history.state 跨页面跳转后丢失，重新进入用户中心时回到首页；页面内刷新时保留，仍能恢复当前 section
  if(!skipPush && history.pushState){
    history.pushState({section: targetId}, '', window.location.pathname + window.location.search);
  }
  sectionFirstLoad = false;
}

// 按区块刷新对应内容（用户切换 section 时触发，确保显示最新数据）
function refreshSection(targetId){
  switch(targetId){
    case 'home-section':
      // 首页：刷新统计卡片 + 套餐信息（上传/兑换/删除可能影响这些数据）
      loadStats();
      loadPackageInfo();
      break;
    case 'gallery-section':
      // 我的图片：刷新图片列表（保持当前页）+ 统计（删除/上传后数量变化）
      loadImages(currentPage);
      loadStats();
      break;
    case 'apikeys-section':
      // API 密钥：刷新密钥列表（生成/重置/启停/删除后状态同步）
      akLoadList();
      break;
  }
}

// ===== pricing-section AJAX 无感嵌入 =====
// 首次切换时 fetch pricing.php?embed=1，缓存后不再重复请求
function loadPricingSection(){
  var content = document.getElementById('pricingContent');
  var loading = document.getElementById('pricingLoading');
  var errorBox = document.getElementById('pricingError');
  // 已缓存则直接显示
  if(content.getAttribute('data-loaded') === '1'){
    loading.style.display = 'none';
    errorBox.style.display = 'none';
    content.style.display = '';
    return;
  }
  // 显示加载中，隐藏错误和内容
  loading.style.display = '';
  errorBox.style.display = 'none';
  content.style.display = 'none';
  fetch('pricing.php?embed=1', {credentials:'same-origin'})
    .then(function(res){
      if(!res.ok) throw new Error('HTTP ' + res.status);
      return res.text();
    })
    .then(function(html){
      content.innerHTML = html;
      loading.style.display = 'none';
      content.style.display = '';
      content.setAttribute('data-loaded', '1');
      // innerHTML 插入的 <script> 不会自动执行，需手动重建并插入 head
      content.querySelectorAll('script').forEach(function(oldScript){
        var newScript = document.createElement('script');
        if(oldScript.src){
          newScript.src = oldScript.src;
        } else {
          newScript.textContent = oldScript.textContent;
        }
        oldScript.parentNode.removeChild(oldScript);
        document.head.appendChild(newScript);
      });
    })
    .catch(function(){
      loading.style.display = 'none';
      errorBox.style.display = '';
      notify('套餐购买页面加载失败', 'error');
    });
}

// pricing 重试按钮：清除缓存后重新加载
document.getElementById('pricingRetry').addEventListener('click', function(){
  var content = document.getElementById('pricingContent');
  content.removeAttribute('data-loaded');
  content.innerHTML = '';
  loadPricingSection();
});

// 侧边栏导航点击：区段切换 / 按钮型 / 外链
document.querySelectorAll('.side-nav a').forEach(function(item){
  item.addEventListener('click', function(e){
    var href = this.getAttribute('href');
    // 区段切换链接（href 以 # 开头且长度大于 1，有对应 section）
    if(href && href.length > 1 && href.charAt(0) === '#'){
      var targetId = href.substring(1);
      if(document.getElementById(targetId)){
        e.preventDefault();
        switchSection(targetId);
      }
      // 关闭移动端抽屉
      document.getElementById('sidebar').classList.remove('open');
      document.getElementById('sidebarOverlay').classList.remove('show');
      return;
    }
    // 其他 hash 链接（href="#"）仅关闭抽屉
    if(href && href.charAt(0) === '#'){
      document.getElementById('sidebar').classList.remove('open');
      document.getElementById('sidebarOverlay').classList.remove('show');
    }
  });
});

// 监听 popstate（浏览器前进/后退导航，URL 不带 hash）
window.addEventListener('popstate', function(e){
  var s = (e.state && e.state.section) ? e.state.section : null;
  if(!s || !document.getElementById(s)){ s = 'home-section'; }
  switchSection(s, true);
});

// 首屏初始化：仅用 history.state 恢复 section；URL 始终无 hash
// history.state 跨页面跳转后丢失 → 从外部进入用户中心时回到首页
// history.state 页面内刷新时保留 → 用户中心内部刷新仍能恢复当前 section
(function initSection(){
  // 清理首屏可能残留的 hash（如旧链接分享带入）
  if(window.location.hash){
    history.replaceState(null, '', window.location.pathname + window.location.search);
  }
  var section = (history.state && history.state.section) ? history.state.section : null;
  if(!section || !document.getElementById(section)){
    section = 'home-section';
  }
  switchSection(section, true);
  if(history.replaceState){
    history.replaceState({section: section}, '', window.location.pathname + window.location.search);
  }
})();

// ===== 图片预览代理 =====
function getPreviewUrl(url){
  if(!url) return '';
  var proxyDomains = ['oss.yootn.com'];
  var baiduDomains = ['z1.oocc.top'];
  for(var i=0;i<proxyDomains.length;i++){
    if(url.indexOf(proxyDomains[i])!==-1) return '../api/imgbrige.php?url='+encodeURIComponent(url);
  }
  for(var j=0;j<baiduDomains.length;j++){
    if(url.indexOf(baiduDomains[j])!==-1) return 'https://image.baidu.com/search/down?url='+encodeURIComponent(url);
  }
  return url;
}

// ===== DOM 引用 =====
var apiSelect = document.getElementById('apiSelect');
var dropZone = document.getElementById('dropZone');
var fileInput = document.getElementById('fileInput');
var fileHint = document.getElementById('fileHint');
var fileListWrap = document.getElementById('fileListWrap');
var fileListEl = document.getElementById('fileListEl');
var fileCountEl = document.getElementById('fileCountEl');
var uploadBtn = document.getElementById('uploadBtn');
var uploadCountEl = document.getElementById('uploadCountEl');
var btnIcon = document.getElementById('btnIcon');
var btnLabel = document.getElementById('btnLabel');
var clearAllBtn = document.getElementById('clearAllBtn');
var statusText = document.getElementById('statusText');
var progressWrap = document.getElementById('progressWrap');
var progressTitle = document.getElementById('progressTitle');
var progressDetail = document.getElementById('progressDetail');
var progressBar = document.getElementById('progressBar');
var resultWrap = document.getElementById('resultWrap');
var successBox = document.getElementById('successBox');
var errorBox = document.getElementById('errorBox');
var errorMsg = document.getElementById('errorMsg');
var resultLinkText = document.getElementById('resultLinkText');
var copyBtn = document.getElementById('copyBtn');
var maxSizeDisplay = document.getElementById('maxSizeDisplay');
var galleryGrid = document.getElementById('galleryGrid');
var pagination = document.getElementById('pagination');

// ===== 状态 =====
var files = [];
var uploading = false;
var currentPage = 1;
var totalPages = 1;
var totalImages = 0;
var filterUserId = 0;
var searchKeyword = '';

// ===== 图床切换 =====
function updateDetail(){
  if(apiSelect.options.length === 0) return;
  var opt = apiSelect.options[apiSelect.selectedIndex];
  document.getElementById('selectedHostName').textContent = opt.textContent;
  var maxSize = parseFloat(opt.dataset.maxsize) || 10;
  var sizeText = maxSize >= 1 ? (maxSize+' MB') : (Math.round(maxSize*1024)+' KB');
  maxSizeDisplay.textContent = sizeText;
}
apiSelect.addEventListener('change', updateDetail);
updateDetail();

// ===== 文件处理 =====
function addFiles(newFiles){
  var imgs = Array.from(newFiles).filter(function(f){ return f.type.startsWith('image/'); });
  if(imgs.length === 0){ notify('请选择图片文件 (JPG, PNG, GIF 等)', 'warning'); return; }
  files = files.concat(imgs);
  renderFiles();
  fileInput.value = '';
  notify('已添加 '+imgs.length+' 张图片', 'info');
}
function renderFiles(){
  if(files.length === 0){
    fileListWrap.style.display = 'none';
    // 恢复拖拽区默认状态
    document.getElementById('dropZoneTitle').textContent = '拖拽图片到这里';
    document.getElementById('dropZoneSubtitle').style.display = '';
    var dzFileNames = document.getElementById('dropZoneFileNames');
    dzFileNames.style.display = 'none';
    dzFileNames.innerHTML = '';
    document.getElementById('dropZoneIcon').innerHTML = ic('upload', 27);
    document.getElementById('browseBtn').innerHTML = ic('folder', 15) + ' 浏览文件';
  }
  else {
    fileListWrap.style.display = 'block';
    fileCountEl.textContent = files.length;
    var h = '';
    files.forEach(function(f, i){
      h += '<div class="qitem">' +
        '<span class="thumb">' + ic('image', 20) + '</span>' +
        '<div class="grow"><b class="small">'+esc(f.name)+'</b>' +
        '<div class="small muted">'+(f.size/1024).toFixed(1)+' KB</div></div>' +
        '<button class="btn sm queue-cancel" type="button" data-idx="'+i+'" aria-label="移除">' + ic('x', 14) + '</button></div>';
    });
    fileListEl.innerHTML = h;
    fileListEl.querySelectorAll('.queue-cancel').forEach(function(el){
      el.addEventListener('click', function(){
        files.splice(parseInt(this.dataset.idx), 1);
        renderFiles(); updateBtn();
        notify('已移除该文件', 'info');
      });
    });

    // 更新拖拽区显示已选文件名
    var dzTitle = document.getElementById('dropZoneTitle');
    var dzSubtitle = document.getElementById('dropZoneSubtitle');
    var dzFileNames2 = document.getElementById('dropZoneFileNames');
    var dzIcon = document.getElementById('dropZoneIcon');

    if(files.length === 1){
      dzTitle.textContent = files[0].name;
      dzSubtitle.style.display = 'none';
      dzIcon.innerHTML = ic('image', 27);
    } else {
      dzTitle.textContent = '已选择 ' + files.length + ' 个文件';
      dzSubtitle.style.display = 'none';
      dzIcon.innerHTML = ic('grid', 27);
    }
    document.getElementById('browseBtn').innerHTML = ic('check', 15) + ' 已选中文件';

    // 显示文件名列表（最多5个）
    var nameHtml = '';
    var showCount = Math.min(files.length, 5);
    for(var i = 0; i < showCount; i++){
      var size = (files[i].size / 1024).toFixed(1);
      nameHtml += '<div>' + esc(files[i].name) + ' <span>(' + size + ' KB)</span></div>';
    }
    if(files.length > 5){
      nameHtml += '<div>还有 ' + (files.length - 5) + ' 个文件…</div>';
    }
    dzFileNames2.innerHTML = nameHtml;
    dzFileNames2.style.display = 'block';
  }
  updateBtn();
}
function updateBtn(){
  uploadBtn.disabled = (files.length === 0 || uploading);
  uploadCountEl.textContent = files.length;
  statusText.textContent = files.length > 0 ? '已选 '+files.length+' 个文件' : '未选择文件';
  clearAllBtn.style.display = (files.length > 0 && !uploading) ? '' : 'none';
}

// ===== 清空 =====
async function clearFiles(){
  if(files.length === 0) return;
  if(await showConfirm('清空文件', '确定要清空所有已选文件吗？')){
    files = []; renderFiles(); notify('已清空所有文件', 'success');
  }
}

// ===== 拖拽/粘贴 =====
dropZone.addEventListener('click', function(){ fileInput.click(); });
dropZone.addEventListener('dragover', function(e){ e.preventDefault(); dropZone.classList.add('over'); });
dropZone.addEventListener('dragleave', function(){ dropZone.classList.remove('over'); });
dropZone.addEventListener('drop', function(e){ e.preventDefault(); dropZone.classList.remove('over'); if(e.dataTransfer.files.length) addFiles(e.dataTransfer.files); });
fileInput.addEventListener('change', function(e){ if(e.target.files.length) addFiles(e.target.files); });
document.addEventListener('paste', function(e){
  var items = e.clipboardData && e.clipboardData.items; if(!items) return;
  var fs = [];
  for(var i=0;i<items.length;i++){ if(items[i].type.startsWith('image/')){ var f=items[i].getAsFile(); if(f) fs.push(f); } }
  if(fs.length){ addFiles(fs); fileHint.textContent='已粘贴 '+fs.length+' 张图片'; setTimeout(function(){fileHint.textContent='';},2000); }
});

// ===== 记录到全站统计（首页 api/stats.php） =====
function recordStats(successCnt, failCnt) {
  var fd = new FormData();
  fd.append('success', successCnt);
  fd.append('fail', failCnt);
  fd.append('csrf_token', csrfToken);
  fetch('../api/stats.php', { method: 'POST', body: fd })
    .then(function(r) { return r.json(); })
    .then(function(d) { /* 静默记录，不更新本页显示 */ }).catch(function() {});
}

// ===== 上传逻辑 =====
uploadBtn.addEventListener('click', function(){
  if(uploading) return;
  if(files.length === 0){ notify('请先选择要上传的图片', 'warning'); return; }

  uploading = true;
  updateBtn();
  btnIcon.innerHTML = ic('refresh', 15, 'spin');
  btnLabel.textContent = '上传中...';

  resultWrap.style.display = 'none';
  successBox.style.display = 'none';
  errorBox.style.display = 'none';

  progressWrap.style.display = 'block';
  progressTitle.textContent = '正在上传...';
  progressDetail.textContent = '准备上传 '+files.length+' 张图片';
  progressBar.style.width = '0%';

  var apiKey = apiSelect.value;
  var opt = apiSelect.options[apiSelect.selectedIndex];
  var isS3 = (opt.dataset.type === 's3');
  var url = '../api/upload.php';
  var maxSize = parseFloat(opt.dataset.maxsize) || 10;
  var maxBytes = maxSize * 1024 * 1024;
  var done = 0, okList = [], errList = [];

  var oversized = files.filter(function(f){ return f.size > maxBytes; });
  if(oversized.length > 0){
    var sizeLabel = maxSize >= 1 ? (maxSize+' MB') : (Math.round(maxSize*1024)+' KB');
    oversized.forEach(function(f){ errList.push({name:f.name, msg:'文件大小 '+(f.size/1024/1024).toFixed(1)+'MB 超过限制 '+sizeLabel}); });
    files = files.filter(function(f){ return f.size <= maxBytes; });
    if(files.length === 0){
      notify('所有文件都超过 '+sizeLabel+' 的大小限制', 'error');
      finish();
      return;
    }
    notify(oversized.length+' 个文件超过大小限制已跳过', 'warning');
    progressDetail.textContent = '准备上传 '+files.length+' 张图片（'+oversized.length+' 张跳过）';
  }

  function next(idx){
    if(idx >= files.length){ finish(); return; }
    var file = files[idx];
    var fd = new FormData();
    fd.append('file', file);
    fd.append('csrf_token', csrfToken);
    if(isS3){ fd.append('s3_id', opt.dataset.s3id); }
    else { fd.append('api', apiKey); }

    progressTitle.textContent = '上传中 '+(idx+1)+' / '+files.length;
    progressDetail.textContent = file.name;
    progressBar.style.width = ((idx/files.length)*100)+'%';

    fetch(url, {method:'POST', body:fd})
      .then(function(res){
        if(!res.ok){
          return res.text().then(function(t){
            errList.push({name:file.name, msg:'状态码 '+res.status+(t?'：'+t.substring(0,200):'')});
            done++; next(idx+1);
          });
        }
        return res.text().then(function(raw){
          var body;
          try { body = JSON.parse(raw); } catch(e){ body = null; }
          var isObj = body && typeof body === 'object';
          var code = isObj ? (Number(body.code) || (body.status === true ? 200 : 0)) : 0;
          var ok = isObj && (body.status === true || code === 200);
          var path = isObj ? (body.path || (body.data && body.data.links && body.data.links.url)) : '';
          var msg = isObj ? (body.msg || body.message || '上传失败') : ('接口返回非 JSON：'+raw.substring(0,100));
          done++;
          if(ok && path){ okList.push({name:file.name, url:path}); }
          else { errList.push({name:file.name, msg: code ? '状态码 '+code+(msg?'：'+msg:'') : msg}); }
          next(idx+1);
        });
      })
      .catch(function(err){
        done++;
        errList.push({name:file.name, msg:'网络错误：'+(err.message||'无法连接')});
        next(idx+1);
      });
  }

  function finish(){
    try {
      progressBar.style.width = '100%';
      setTimeout(function(){ progressWrap.style.display = 'none'; }, 300);
      resultWrap.style.display = 'block';

      if(okList.length > 0){
        successBox.style.display = 'block';
        errorBox.style.display = 'none';
        var lastUrl = okList[okList.length-1].url;
        resultLinkText.value = okList.length === 1 ? lastUrl : ('共 '+okList.length+' 张，最后一张：'+lastUrl);
        resultLinkText._allLinks = okList.map(function(x){ return x.url; }).join('\n');
        var msg = okList.length === 1 ? '上传成功！' : (okList.length+' 张上传成功');
        if(errList.length > 0) msg += '，'+errList.length+' 张失败';
        notify(msg, 'success');
      }
      if(errList.length > 0){
        errorBox.style.display = 'block';
        errorMsg.textContent = errList.map(function(x){ return x.name+': '+x.msg; }).join('\n');
        if(okList.length === 0){
          successBox.style.display = 'none';
          notify('上传失败，请检查网络或图床配置', 'error');
        }
      }
    } finally {
      files = [];
      renderFiles();
      uploading = false;
      btnIcon.innerHTML = ic('upload', 15);
      btnLabel.textContent = '上传';
      uploadCountEl.textContent = '0';
      uploadBtn.disabled = true;
      // 刷新统计、存储用量与图片列表
      loadStats();
      loadImages(1);
      loadPackageInfo();
      // 记录到全站统计（首页 api/stats.php）
      if (okList.length > 0 || errList.length > 0) {
        recordStats(okList.length, errList.length);
      }
    }
  }

  next(0);
});

// ===== 复制 =====
copyBtn.addEventListener('click', function(){
  var text = resultLinkText._allLinks || resultLinkText.value;
  if(!text){ notify('没有可复制的链接', 'warning'); return; }
  var origHTML = copyBtn.innerHTML;
  copyBtn.innerHTML = ic('check', 14) + ' 已复制';
  copyBtn.style.borderColor = 'var(--ok)';
  copyBtn.style.color = 'var(--ok)';
  var doneFn = function(ok){
    notify(ok ? '链接已复制到剪贴板！' : '复制失败，请手动复制', ok ? 'success' : 'error');
    setTimeout(function(){ copyBtn.innerHTML = origHTML; copyBtn.style.borderColor = ''; copyBtn.style.color = ''; }, 2000);
  };
  try {
    if(navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText(text).then(function(){doneFn(true);}).catch(function(){fallbackCopy(text,doneFn);});
    } else { fallbackCopy(text, doneFn); }
  } catch(e){ fallbackCopy(text, doneFn); }
  function fallbackCopy(t, cb){
    var ta = document.createElement('textarea');
    ta.value = t; ta.style.position='fixed'; ta.style.left='-9999px'; ta.style.top='0';
    document.body.appendChild(ta); ta.focus(); ta.select();
    try { document.execCommand('copy'); cb(true); } catch(e){ cb(false); }
    document.body.removeChild(ta);
  }
});

// ===== 统计加载 =====
function loadStats(){
  fetch('../api/user_api.php?action=stats&_t=' + Date.now())
    .then(function(r){ return r.json(); })
    .then(function(d){
      if(d.code !== 0) return;
      // 我的上传 = 当前用户上传的图片数量（直接从 eecms_images 表统计，实时准确）
      document.getElementById('statMyImages').textContent = (d.my_images||0).toLocaleString();
      document.getElementById('statMySize').textContent = d.my_size_formatted || formatSize(d.my_size);

      if(d.is_super_admin){
        document.getElementById('statTotalUsers').textContent = (d.total_users||0).toLocaleString();
        document.getElementById('statTodayUploads').textContent = (d.today_images||0).toLocaleString() + ' 张';
      } else {
        // 普通用户：我的图片 = 当前用户上传的图片数量
        document.getElementById('statTotalImages').textContent = (d.my_images||0).toLocaleString() + ' 张';
      }

      // 已用空间卡的配额副标题（无限制时明确标注，避免与 0 混淆）
      var limitEl = document.getElementById('statSizeLimit');
      if(limitEl){
        var limitRaw = parseInt(d.storage_limit, 10);
        limitEl.textContent = (limitRaw === -1)
          ? '上限 无限制'
          : '上限 ' + (d.storage_limit_formatted || formatSize(limitRaw || 0));
      }

      // 侧边栏存储概览（基于真实配额）
      var usedBytes = d.my_size || 0;
      var limitBytes = d.storage_limit || 0;
      var pct = (limitBytes > 0) ? Math.min(100, Math.round((usedBytes / limitBytes) * 100)) : 0;
      var fillEl = document.getElementById('storageFill');
      if(fillEl) fillEl.style.width = Math.max(pct, 2) + '%';
      var usedEl = document.getElementById('storageUsed');
      if(usedEl) usedEl.textContent = '已用 ' + (d.my_size_formatted || formatSize(usedBytes));
      var totalEl = document.getElementById('storageTotal');
      if(totalEl) totalEl.textContent = (limitBytes < 0) ? '上限 无限制' : '上限 ' + (d.storage_limit_formatted || formatSize(limitBytes));
    })
    .catch(function(){});
}

// ===== 图片列表加载 =====
function loadImages(page){
  currentPage = page || 1;
  var url = '../api/user_api.php?action=images&page='+currentPage+'&per_page=20&_t='+Date.now();
  if(isSuperAdmin && filterUserId > 0) url += '&user_id='+filterUserId;

  galleryGrid.innerHTML = '<div class="empty" style="grid-column:1/-1">' + ic('refresh', 18, 'spin') + '<div>加载中...</div></div>';

  fetch(url)
    .then(function(r){ return r.json(); })
    .then(function(d){
      if(d.code !== 0){
        galleryGrid.innerHTML = '<div class="empty" style="grid-column:1/-1">' + ic('alert', 42) + '<div>加载失败</div><div class="small">'+esc(d.msg||'')+'</div></div>';
        return;
      }
      totalImages = d.total || 0;
      totalPages = d.total_pages || 1;
      var totalEl = document.getElementById('galleryTotal');
      if(totalEl) totalEl.textContent = '共 ' + totalImages + ' 张';

      // 填充用户筛选器
      if(isSuperAdmin && d.users && d.users.length > 0){
        var sel = document.getElementById('userFilter');
        var curVal = sel.value;
        var h = '<option value="0">全部用户</option>';
        d.users.forEach(function(u){
          var selAttr = (parseInt(curVal) === u.id) ? ' selected' : '';
          h += '<option value="'+u.id+'"'+selAttr+'>'+esc(u.username)+(u.role==='super_admin'?' (管理员)':'')+'</option>';
        });
        sel.innerHTML = h;
      }

      var images = d.data || [];
      // 搜索过滤
      if(searchKeyword){
        images = images.filter(function(img){
          return img.filename && img.filename.toLowerCase().indexOf(searchKeyword.toLowerCase()) !== -1;
        });
      }

      if(images.length === 0){
        galleryGrid.innerHTML = '<div class="empty" style="grid-column:1/-1">' + ic('image', 42) + '<div>暂无图片，去首页上传第一张吧。</div></div>';
        pagination.innerHTML = '';
        return;
      }

      var html = '';
      images.forEach(function(img){
        var previewUrl = getPreviewUrl(img.url);
        var thumb = escAttr(safeUrl(previewUrl));
        var fullUrl = escAttr(safeUrl(img.url));
        html += '<div class="imgcard" data-id="'+img.id+'">' +
          '<div class="thumb" data-view="'+fullUrl+'" data-name="'+escAttr(img.filename)+'">' +
            '<img src="'+thumb+'" alt="'+escAttr(img.filename)+'" loading="lazy" onerror="this.style.display=\'none\';this.parentNode.querySelector(\'.ph\').style.display=\'grid\';">' +
            '<span class="ph">' + ic('image', 34) + '</span>' +
            (img.api_type ? '<span class="tag st">'+esc(img.api_type)+'</span>' : '') +
            '<div class="veil">' +
              '<button class="overlay-btn copy" type="button" data-url="'+fullUrl+'" title="复制链接" aria-label="复制链接">' + ic('copy', 17) + '</button>' +
              '<a class="overlay-btn view btnv" href="'+fullUrl+'" target="_blank" rel="noopener" title="新窗口打开" aria-label="新窗口打开" onclick="event.stopPropagation()">' + ic('ext', 17) + '</a>' +
              '<button class="overlay-btn view" type="button" data-view="'+fullUrl+'" data-name="'+escAttr(img.filename)+'" title="预览" aria-label="预览">' + ic('eye', 17) + '</button>' +
              '<button class="overlay-btn delete" type="button" data-id="'+img.id+'" data-name="'+escAttr(img.filename)+'" title="删除" aria-label="删除">' + ic('trash', 17) + '</button>' +
            '</div>' +
          '</div>' +
          '<div class="meta">' +
            '<div class="name" title="'+escAttr(img.filename)+'">'+esc(img.filename)+'</div>' +
            '<div class="sub">' +
              (isSuperAdmin ? '<span>' + ic('user', 13) + esc(img.username||'匿名') + '</span>' : '') +
              '<span>' + ic('image', 13) + formatSize(img.size) + '</span>' +
              '<span>' + ic('info', 13) + formatDate(img.created_at) + '</span>' +
            '</div>' +
          '</div>' +
        '</div>';
      });
      galleryGrid.innerHTML = html;
      renderPagination();

      // 绑定事件
      galleryGrid.querySelectorAll('.overlay-btn.copy').forEach(function(btn){
        btn.addEventListener('click', function(e){ e.stopPropagation(); copyToClipboard(this.dataset.url); });
      });
      galleryGrid.querySelectorAll('.overlay-btn.delete').forEach(function(btn){
        btn.addEventListener('click', function(e){ e.stopPropagation(); handleDeleteImage(this.dataset.id, this.dataset.name); });
      });
      galleryGrid.querySelectorAll('[data-view]').forEach(function(btn){
        btn.addEventListener('click', function(){
          openViewer(this.dataset.view, this.dataset.name);
        });
      });
    })
    .catch(function(err){
      galleryGrid.innerHTML = '<div class="empty" style="grid-column:1/-1">' + ic('alert', 42) + '<div>网络错误</div><div class="small">请稍后重试</div></div>';
    });
}

// ===== 分页渲染 =====
function renderPagination(){
  if(totalPages <= 1){ pagination.innerHTML = ''; return; }
  var html = '';
  html += '<button class="page-btn" type="button" '+(currentPage<=1?'disabled':'')+' data-page="'+(currentPage-1)+'">上一页</button>';
  var start = Math.max(1, currentPage - 2);
  var end = Math.min(totalPages, currentPage + 2);
  if(start > 1){
    html += '<button class="page-btn" type="button" data-page="1">1</button>';
    if(start > 2) html += '<span class="page-info">…</span>';
  }
  for(var i = start; i <= end; i++){
    html += '<button class="page-btn '+(i===currentPage?'active':'')+'" type="button" data-page="'+i+'">'+i+'</button>';
  }
  if(end < totalPages){
    if(end < totalPages-1) html += '<span class="page-info">…</span>';
    html += '<button class="page-btn" type="button" data-page="'+totalPages+'">'+totalPages+'</button>';
  }
  html += '<button class="page-btn" type="button" '+(currentPage>=totalPages?'disabled':'')+' data-page="'+(currentPage+1)+'">下一页</button>';
  html += '<span class="page-info">第 '+currentPage+' / '+totalPages+' 页</span>';
  pagination.innerHTML = html;
  pagination.querySelectorAll('.page-btn').forEach(function(btn){
    btn.addEventListener('click', function(){
      if(this.disabled) return;
      var p = parseInt(this.dataset.page);
      if(p && p !== currentPage) loadImages(p);
    });
  });
}

// ===== 删除图片：局部移除卡片 + 联动统计，不整页重拉（§ 2.4） =====
async function handleDeleteImage(id, name){
  var ok = await showConfirm('删除图片', '确定要删除「'+name+'」吗？此操作不可撤销。', '删除');
  if(!ok) return;
  var fd = new FormData();
  fd.append('id', id);
  fd.append('csrf_token', csrfToken);
  fetch('../api/user_api.php?action=delete_image', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(d){
      if(d.code === 0){
        notify(d.msg || '已删除', 'success');
        var card = document.querySelector('#galleryGrid .imgcard[data-id="'+id+'"]');
        if(card){
          card.style.transition = 'opacity .3s, transform .3s';
          card.style.opacity = '0';
          card.style.transform = 'scale(.92)';
        }
        setTimeout(function(){
          if(card) card.remove();
          var rest = document.querySelectorAll('#galleryGrid .imgcard').length;
          var totalEl = document.getElementById('galleryTotal');
          if(totalEl) totalEl.textContent = '共 ' + rest + ' 张';
          if(rest === 0) loadImages(currentPage);
        }, 300);
        loadStats();
      } else {
        notify(d.msg || '删除失败', 'error');
      }
    })
    .catch(function(){ notify('网络错误，删除失败', 'error'); });
}

// ===== 复制到剪贴板 =====
function copyToClipboard(text){
  if(!text){ notify('没有可复制的内容', 'warning'); return; }
  try {
    if(navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText(text).then(function(){
        notify('链接已复制！', 'success');
      }).catch(function(){ fallbackCopy(text); });
    } else { fallbackCopy(text); }
  } catch(e){ fallbackCopy(text); }
  function fallbackCopy(t){
    var ta = document.createElement('textarea');
    ta.value = t; ta.style.position='fixed'; ta.style.left='-9999px';
    document.body.appendChild(ta); ta.focus(); ta.select();
    try { document.execCommand('copy'); notify('链接已复制！', 'success'); } catch(e){ notify('复制失败，请手动复制', 'error'); }
    document.body.removeChild(ta);
  }
}

// ===== 图片预览器 =====
function openViewer(url, name){
  var overlay = document.getElementById('viewerOverlay');
  var img = document.getElementById('viewerImg');
  var info = document.getElementById('viewerInfo');
  img.src = getPreviewUrl(url);
  info.textContent = name || '';
  overlay.classList.add('show');
}
document.getElementById('viewerClose').addEventListener('click', function(){
  document.getElementById('viewerOverlay').classList.remove('show');
  document.getElementById('viewerImg').removeAttribute('src');
});
document.getElementById('viewerOverlay').addEventListener('click', function(e){
  if(e.target === this){
    this.classList.remove('show');
    document.getElementById('viewerImg').removeAttribute('src');
  }
});

// ===== 右上角用户菜单 =====
(function(){
  var menu = document.getElementById('userMenu');
  var toggle = document.getElementById('userMenuToggle');
  if(!menu || !toggle) return;

  function closeMenu(){
    menu.classList.remove('open');
    toggle.setAttribute('aria-expanded', 'false');
  }

  toggle.addEventListener('click', function(e){
    e.stopPropagation();
    var open = menu.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  document.addEventListener('click', function(e){
    if(!menu.contains(e.target)) closeMenu();
  });
  document.addEventListener('keydown', function(e){
    if(e.key === 'Escape') closeMenu();
  });

  document.getElementById('menuProfile').addEventListener('click', function(e){
    e.preventDefault();
    closeMenu();
    switchSection('profile-section');
  });
  document.getElementById('menuChangePwd').addEventListener('click', function(){
    closeMenu();
    document.getElementById('pwdModalOverlay').classList.add('show');
  });
  var profilePwdBtn = document.getElementById('profileChangePwdBtn');
  if(profilePwdBtn){
    profilePwdBtn.addEventListener('click', function(){
      document.getElementById('pwdModalOverlay').classList.add('show');
    });
  }
  document.getElementById('menuLogout').addEventListener('click', function(){
    closeMenu();
    showConfirm('退出登录', '确定要退出当前账号吗？退出后需要重新登录。', '退出登录').then(function(ok){
      if(ok) window.location.href = 'logout.php';
    });
  });
})();

// ===== 修改信息 =====
(function(){
  var saveBtn = document.getElementById('profileSaveBtn');
  if(!saveBtn) return;

  saveBtn.addEventListener('click', function(){
    var username = (document.getElementById('profileUsername').value || '').trim();
    var email = (document.getElementById('profileEmail').value || '').trim();

    if(username.length < 3 || username.length > 32){
      notify('用户名长度需要 3-32 个字符', 'warning'); return;
    }
    if(!/^[a-zA-Z0-9_\u4e00-\u9fa5]+$/.test(username)){
      notify('用户名只能包含字母、数字、下划线、中文', 'warning'); return;
    }
    if(email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)){
      notify('请输入有效的邮箱地址', 'warning'); return;
    }

    var origHTML = saveBtn.innerHTML;
    saveBtn.disabled = true;
    saveBtn.innerHTML = ic('refresh', 15, 'spin') + ' 保存中...';

    var fd = new FormData();
    fd.append('username', username);
    fd.append('email', email);
    fd.append('csrf_token', csrfToken);

    fetch('../api/user_api.php?action=update_profile', {method:'POST', body:fd})
      .then(function(r){ return r.json(); })
      .then(function(d){
        saveBtn.disabled = false;
        saveBtn.innerHTML = origHTML;
        if(d.code !== 0){
          notify(d.msg || '保存失败', 'error');
          return;
        }
        var name = d.user && d.user.username ? d.user.username : username;
        var mail = d.user && typeof d.user.email !== 'undefined' ? d.user.email : email;
        var mailText = mail !== '' ? mail : '未设置';
        var initial = name ? name.charAt(0).toUpperCase() : '';

        ['userMenuName','profileNameText','profileSideName','profileSideUsername'].forEach(function(id){
          var el = document.getElementById(id);
          if(el) el.textContent = name;
        });
        var emailCard = document.getElementById('profileEmailText');
        if(emailCard) emailCard.textContent = mailText;
        var sideEmail = document.getElementById('sideUserEmail');
        if(sideEmail) sideEmail.textContent = mailText;
        var sideName = document.getElementById('sideUserName');
        if(sideName) sideName.textContent = name;        var emailSide = document.getElementById('profileSideEmail');
        if(emailSide) emailSide.textContent = mailText;
        ['userMenuInitial','profileAvatarInitial'].forEach(function(id){
          var el = document.getElementById(id);
          if(el) el.textContent = initial;
        });
        document.getElementById('profileUsername').value = name;
        document.getElementById('profileEmail').value = mail;
        notify(d.msg || '个人信息已保存', 'success');
      })
      .catch(function(){
        saveBtn.disabled = false;
        saveBtn.innerHTML = origHTML;
        notify('网络错误，请重试', 'error');
      });
  });
})();

// ===== 修改密码 =====
document.getElementById('pwdCancel').addEventListener('click', function(){
  document.getElementById('pwdModalOverlay').classList.remove('show');
  document.getElementById('pwdForm').reset();
});
document.getElementById('pwdModalOverlay').addEventListener('click', function(e){
  if(e.target === this){
    this.classList.remove('show');
    document.getElementById('pwdForm').reset();
  }
});
document.getElementById('pwdConfirm').addEventListener('click', function(){
  var oldPwd = document.getElementById('oldPassword').value;
  var newPwd = document.getElementById('newPassword').value;
  var confirmPwd = document.getElementById('confirmNewPassword').value;
  if(!oldPwd || !newPwd || !confirmPwd){ notify('请填写所有字段', 'warning'); return; }
  if(newPwd.length < 6 || newPwd.length > 64){ notify('新密码长度需要 6-64 个字符', 'warning'); return; }
  if(newPwd !== confirmPwd){ notify('两次输入的新密码不一致', 'warning'); return; }

  var btn = this;
  var origHTML = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = ic('refresh', 15, 'spin') + ' 提交中...';

  var fd = new FormData();
  fd.append('old_password', oldPwd);
  fd.append('new_password', newPwd);
  fd.append('csrf_token', csrfToken);

  fetch('../api/user_api.php?action=change_password', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(d){
      btn.disabled = false;
      btn.innerHTML = origHTML;
      if(d.code === 0){
        btn.disabled = true;
        notify(d.msg || '密码修改成功，即将跳转到登录页...', 'success');
        document.getElementById('pwdModalOverlay').classList.remove('show');
        document.getElementById('pwdForm').reset();
        setTimeout(function(){
          window.location.href = 'login.php';
        }, 1500);
      } else {
        notify(d.msg || '修改失败', 'error');
      }
    })
    .catch(function(){
      btn.disabled = false;
      btn.innerHTML = origHTML;
      notify('网络错误，修改失败', 'error');
    });
});

// ===== 搜索 =====
var searchTimer;
document.getElementById('gallerySearch').addEventListener('input', function(){
  searchKeyword = this.value.trim();
  clearTimeout(searchTimer);
  searchTimer = setTimeout(function(){ loadImages(1); }, 350);
});

// ===== 用户筛选 =====
if(isSuperAdmin){
  document.getElementById('userFilter').addEventListener('change', function(){
    filterUserId = parseInt(this.value) || 0;
    loadImages(1);
  });
}

// ===== 刷新按钮 =====
document.getElementById('refreshGallery').addEventListener('click', function(){
  var icon = this.querySelector('svg');
  if(icon) icon.classList.add('spin');
  loadImages(currentPage);
  loadStats();
  setTimeout(function(){ if(icon) icon.classList.remove('spin'); }, 800);
});

// ===== 事件绑定 =====
document.getElementById('clearFilesBtn').addEventListener('click', clearFiles);
clearAllBtn.addEventListener('click', clearFiles);

// ===== 套餐中心 =====
function loadPackageInfo(){
  fetch('../api/user_api.php?action=package_info&_t=' + Date.now())
    .then(function(r){ return r.json(); })
    .then(function(d){
      if(d.code !== 0 || !d.data) return;
      var info = d.data;
      var nameEl = document.getElementById('pkgName');
      var badgeEl = document.getElementById('pkgLevelBadge');
      var expireTextEl = document.getElementById('pkgExpireText');
      var statusBadge = document.getElementById('pkgStatusBadge');

      nameEl.textContent = info.package_name || '免费版';

      // 同步填充个人信息卡的套餐名 + 到期时间
      var profilePkgEl = document.getElementById('profilePkgName');
      if(profilePkgEl){
        var pkgText = info.package_name || '免费版';
        if(info.is_expired){
          pkgText += '（已过期）';
        } else if(info.level > 0){
          // 避免套餐名已含 VIP 等级时重复拼接（如 package_name="VIP1" + level=1 → "VIP1 · VIP1"）
          var levelStr = 'VIP' + info.level;
          if(pkgText.toUpperCase().indexOf(levelStr.toUpperCase()) === -1){
            pkgText += ' · VIP' + info.level;
          }
        }
        // 追加到期时间：永久 / 具体日期（已过期也显示，便于用户知晓过期时间）
        if(info.is_permanent){
          pkgText += ' · 永久';
        } else if(info.expire_time){
          var expDate = String(info.expire_time).replace('T',' ').substring(0, 10);
          if(expDate){
            pkgText += ' · ' + expDate + '到期';
          }
        }
        profilePkgEl.textContent = pkgText;
      }

      // 等级徽章（设计稿为 LV n 胶囊，等级 0 即默认套餐）
      badgeEl.className = 'tag';
      if(info.is_expired){
        badgeEl.classList.add('bad');
        badgeEl.textContent = '已过期';
      } else {
        badgeEl.textContent = info.level > 0 ? ('LV ' + info.level) : '默认';
      }

      // 状态徽章：与设计稿一致，始终展示当前套餐状态
      if(statusBadge){
        statusBadge.style.display = '';
        if(info.is_expired){
          statusBadge.className = 'tag bad';
          statusBadge.textContent = '已过期';
        } else {
          statusBadge.className = 'tag ok';
          statusBadge.textContent = '生效中';
        }
      }

      // 到期时间
      if(info.is_permanent){
        expireTextEl.textContent = '到期：永久';
      } else if(info.expire_time){
        var expStr = formatDate(info.expire_time);
        if(info.is_expired){
          expireTextEl.innerHTML = '到期：' + esc(expStr) + ' <span class="tag bad">已过期，请兑换续期</span>';
        } else {
          expireTextEl.textContent = '到期：' + expStr;
        }
      } else {
        expireTextEl.textContent = '到期：永久';
      }

      // 存储用量
      var used = parseInt(info.storage_used) || 0;
      var limit = parseInt(info.storage_limit);
      if(isNaN(limit)) limit = 0;
      var isUnlimited = (limit === -1);
      var pct = 0;
      if(!isUnlimited && limit > 0){
        pct = Math.min(100, Math.round((used / limit) * 100));
      }
      document.getElementById('pkgStorageLine').textContent =
        '存储用量 ' + formatSize(used) + ' / ' + (isUnlimited ? '无限制' : formatSize(limit));

      var fillEl = document.getElementById('pkgStorageFill');
      fillEl.className = '';
      if(isUnlimited){
        fillEl.style.width = '100%';
      } else {
        if(pct >= 90){
          fillEl.classList.add('bad');
        } else if(pct >= 70){
          fillEl.classList.add('warn');
        }
        fillEl.style.width = Math.max(pct, 2) + '%';
      }

      // 同步更新侧边栏存储概览（使用真实配额）
      var sideFill = document.getElementById('storageFill');
      var sideTag = document.getElementById('storageTag');
      var sideUsed = document.getElementById('storageUsed');
      var sideTotal = document.getElementById('storageTotal');
      if(sideFill){
        sideFill.style.width = isUnlimited ? '100%' : Math.max(pct, 4) + '%';
      }
      if(sideTag){
        if(isUnlimited){ sideTag.textContent = '无限'; sideTag.style.color = ''; }
        else if(pct >= 90){ sideTag.textContent = '已满'; sideTag.style.color = 'var(--bad)'; }
        else if(pct >= 70){ sideTag.textContent = '紧张'; sideTag.style.color = 'var(--warn)'; }
        else { sideTag.textContent = '正常'; sideTag.style.color = ''; }
      }
      if(sideUsed){ sideUsed.textContent = '已用 ' + formatSize(used); }
      if(sideTotal){ sideTotal.textContent = isUnlimited ? '上限 无限制' : '上限 ' + formatSize(limit); }
    })
    .catch(function(){});
}

document.getElementById('redeemBtn').addEventListener('click', function(){
  var code = document.getElementById('redeemCodeInput').value.trim();
  if(!code){ notify('请输入兑换码', 'warning'); return; }

  var btn = this;
  var origHTML = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = ic('refresh', 15, 'spin') + ' 兑换中...';

  var fd = new FormData();
  fd.append('code', code);
  fd.append('csrf_token', csrfToken);

  fetch('../api/user_api.php?action=redeem', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(d){
      btn.disabled = false;
      btn.innerHTML = origHTML;
      if(d.code === 0){
        notify(d.msg || '兑换成功，正在刷新以应用新套餐...', 'success');
        document.getElementById('redeemCodeInput').value = '';
        // 刷新整页：图床接口下拉是 PHP 按当前套餐渲染的，AJAX 无法局部更新；
        // 用带时间戳的跳转强制浏览器重新拉取页面（绕过任何缓存），同步接口列表/存储/套餐名等所有数据
        setTimeout(function(){
          var url = window.location.href.split('#')[0];
          var sep = url.indexOf('?') >= 0 ? '&' : '?';
          window.location.href = url + sep + '_t=' + Date.now();
        }, 1500);
      } else {
        notify(d.msg || '兑换失败', 'error');
      }
    })
    .catch(function(){
      btn.disabled = false;
      btn.innerHTML = origHTML;
      notify('网络错误，兑换失败', 'error');
    });
});

// 回车提交兑换码
document.getElementById('redeemCodeInput').addEventListener('keydown', function(e){
  if(e.key === 'Enter'){ e.preventDefault(); document.getElementById('redeemBtn').click(); }
});

// ===== 弹窗通知（首次打开弹出，关闭后不再弹出，直到内容变更）=====
(function(){
  var overlay = document.getElementById('noticeModalOverlay');
  if(!overlay) return;
  var noticeHash = '<?php echo $siteNoticeHash;?>';
  var STORAGE_KEY = 'site_notice_closed_hash';
  var savedHash = null;
  try { savedHash = localStorage.getItem(STORAGE_KEY); } catch(e){}
  if(savedHash !== noticeHash){
    overlay.classList.add('show');
  }
  document.getElementById('noticeModalClose').addEventListener('click', function(){
    overlay.classList.remove('show');
    try { localStorage.setItem(STORAGE_KEY, noticeHash); } catch(e){}
  });
})();

// ===== 初始化 =====
loadStats();
loadImages(1);
loadPackageInfo();
// ===== API 密钥管理 =====
function akShowOverlay(id){ document.getElementById(id).classList.add('show'); }
function akHideOverlay(id){ document.getElementById(id).classList.remove('show'); }
var akCurrentPlain = '';

function akLoadList(){
  var c = document.getElementById('akListContainer');
  c.innerHTML = '<div class="empty">' + ic('refresh', 18, 'spin') + ' 加载中...</div>';
  fetch('../api/api_keys.php?action=list&_t='+Date.now())
    .then(function(r){return r.json();})
    .then(function(res){
      if(res.code !== 0){ c.innerHTML = '<div class="warnbox">'+esc(res.msg)+'</div>'; return; }
      akRenderList(res.data || []);
    })
    .catch(function(){ c.innerHTML = '<div class="warnbox">网络错误</div>'; });
}

function akRenderList(list){
  var c = document.getElementById('akListContainer');
  var cntTip = document.getElementById('akCountTip');
  if(cntTip) cntTip.textContent = (list ? list.length : 0);
  if(!list || list.length === 0){
    c.innerHTML = '<div class="empty">' + ic('key', 42) + '<div>暂无 API 密钥，点击右上角生成。</div></div>';
    return;
  }
  var html = '';
  list.forEach(function(k){
    var isOn = k.status===1;
    var stHtml = isOn
      ? '<span class="tag ok">启用</span>'
      : '<span class="tag bad">停用</span>';
    var toggleTitle = isOn?'停用':'启用';
    html += '<div class="setrow">'
      + '<span class="avatar" style="width:38px;height:38px;border-radius:8px">' + ic('key', 18) + '</span>'
      + '<div class="grow">'
      + '  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><b>'+esc(k.name)+'</b>'+stHtml+'</div>'
      + '  <div class="mono muted">'+esc(k.key_prefix)+'••••••••</div>'
      + '  <div class="small muted">创建 '+esc(k.created_at||'-')+' · 最后使用 '+(k.last_used_at?esc(k.last_used_at):'未使用')+'</div>'
      + '</div>'
      + '<div class="kacts">'
      + '  <button class="btn sm" type="button" onclick="akCopyExisting('+k.id+')" title="复制密钥">' + ic('copy', 14) + ' 复制</button>'
      + '  <button class="btn sm" type="button" onclick="akRegen('+k.id+')" title="重新生成">' + ic('refresh', 14) + ' 重生成</button>'
      + '  <button class="btn sm" type="button" onclick="akToggle('+k.id+','+k.status+')" title="'+toggleTitle+'">'+toggleTitle+'</button>'
      + '  <button class="btn sm danger" type="button" onclick="akDelete('+k.id+')" title="删除">删除</button>'
      + '</div>'
      + '</div>';
  });
  c.innerHTML = '<div class="listcard kwrap">' + html + '</div>';
}

function akOpenCreate(){
  document.getElementById('akKeyName').value = '';
  akShowOverlay('createKeyOverlay');
  setTimeout(function(){ document.getElementById('akKeyName').focus(); }, 50);
}
document.getElementById('akCreateCancel').addEventListener('click', function(){ akHideOverlay('createKeyOverlay'); });
document.getElementById('akCreateConfirm').addEventListener('click', function(){
  var name = document.getElementById('akKeyName').value.trim();
  if(name === ''){ notify('请输入密钥名称', 'warning'); return; }
  if(name.length > 100){ notify('名称不能超过 100 字符', 'warning'); return; }
  var btn = document.getElementById('akCreateConfirm');
  btn.disabled = true; btn.innerHTML = ic('refresh', 15, 'spin') + ' 生成中';
  var fd = new FormData();
  fd.append('csrf_token', csrfToken);
  fd.append('name', name);
  fetch('../api/api_keys.php?action=create', {method:'POST', body:fd})
    .then(function(r){return r.json();})
    .then(function(res){
      btn.disabled = false; btn.innerHTML = ic('check', 15) + ' 生成';
      if(res.code !== 0){ notify(res.msg, 'error'); return; }
      akHideOverlay('createKeyOverlay');
      akShowPlain(res.api_key, res.key_prefix);
      akLoadList();
      notify('密钥已生成，请立即复制保存', 'success');
    })
    .catch(function(){ btn.disabled = false; btn.innerHTML = ic('check', 15) + ' 生成'; notify('网络错误', 'error'); });
});

function akShowPlain(plain, prefix){
  akCurrentPlain = plain;
  document.getElementById('akPlainBox').textContent = plain;
  document.getElementById('akPlainPrefix').textContent = prefix;
  akShowOverlay('plainKeyOverlay');
}
document.getElementById('akCopyBtn').addEventListener('click', function(){
  if(!akCurrentPlain) return;
  var ta = document.createElement('textarea');
  ta.value = akCurrentPlain; ta.style.position='fixed'; ta.style.opacity='0';
  document.body.appendChild(ta); ta.select();
  try{ document.execCommand('copy'); notify('已复制到剪贴板', 'success'); }
  catch(e){ notify('复制失败，请手动选择复制', 'warning'); }
  document.body.removeChild(ta);
});
document.getElementById('akPlainClose').addEventListener('click', function(){
  akCurrentPlain = '';
  akHideOverlay('plainKeyOverlay');
});

// 复制已有密钥：向服务端请求明文后直接写入剪贴板，不在页面中展示
function akCopyFallback(text){
  var ta = document.createElement('textarea');
  ta.value = text;
  ta.style.position = 'fixed'; ta.style.opacity = '0';
  document.body.appendChild(ta);
  ta.select();
  var ok = false;
  try { ok = document.execCommand('copy'); } catch(e) {}
  document.body.removeChild(ta);
  return ok;
}
function akCopyExisting(id){
  var fd = new FormData();
  fd.append('csrf_token', csrfToken);
  fd.append('id', id);
  fetch('../api/api_keys.php?action=copy', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(res){
      if(res.code !== 0){ notify(res.msg || '复制失败', 'warning'); return; }
      var text = res.api_key || '';
      if(navigator.clipboard && window.isSecureContext){
        navigator.clipboard.writeText(text).then(function(){
          notify('密钥已复制到剪贴板', 'success');
        }).catch(function(){
          var ok = akCopyFallback(text);
          notify(ok ? '密钥已复制到剪贴板' : '复制失败，请重试', ok ? 'success' : 'warning');
        });
      } else {
        var ok = akCopyFallback(text);
        notify(ok ? '密钥已复制到剪贴板' : '复制失败，请重试', ok ? 'success' : 'warning');
      }
    })
    .catch(function(){ notify('网络错误', 'error'); });
}

function akRegen(id){
  showConfirm('重新生成密钥', '旧密钥明文将立即失效，使用旧密钥的客户端需更新。新明文仅展示一次，之后可在列表中复制。', '确认重置').then(function(ok){
    if(!ok) return;
    var fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('id', id);
    fetch('../api/api_keys.php?action=regen', {method:'POST', body:fd})
      .then(function(r){return r.json();})
      .then(function(res){
        if(res.code !== 0){ notify(res.msg, 'error'); return; }
        akShowPlain(res.api_key, res.key_prefix);
        akLoadList();
        notify('密钥已重新生成', 'success');
      })
      .catch(function(){ notify('网络错误', 'error'); });
  });
}

function akToggle(id, status){
  var act = status===1?'禁用':'启用';
  showConfirm(act+'密钥', '确定要'+act+'此密钥吗？', act).then(function(ok){
    if(!ok) return;
    var fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('id', id);
    fd.append('status', status===1?0:1);
    fetch('../api/api_keys.php?action=toggle', {method:'POST', body:fd})
      .then(function(r){return r.json();})
      .then(function(res){
        if(res.code !== 0){ notify(res.msg, 'error'); return; }
        notify(res.msg, 'success');
        akLoadList();
      })
      .catch(function(){ notify('网络错误', 'error'); });
  });
}

function akDelete(id){
  showConfirm('删除密钥', '删除后该密钥立即失效，且无法恢复。确定删除？', '删除').then(function(ok){
    if(!ok) return;
    var fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('id', id);
    fetch('../api/api_keys.php?action=delete', {method:'POST', body:fd})
      .then(function(r){return r.json();})
      .then(function(res){
        if(res.code !== 0){ notify(res.msg, 'error'); return; }
        notify(res.msg, 'success');
        akLoadList();
      })
      .catch(function(){ notify('网络错误', 'error'); });
  });
}

// 页面加载时拉取 API 密钥列表
akLoadList();
</script>
</body>
</html>
