<?php
/**
 * @file pricing.php
 * @description 套餐购买独立页面，展示所有可用套餐及其详细介绍，支持兑换码直接兑换
 * @author AI
 * @version 1.4.0
 * @date 2026-08-05
 */
declare(strict_types=1);

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
require('../inc/core/common.php');

if(!$isUserLoggedIn) {
    header('Location: login.php');
    exit;
}

$siteName    = isset($conf['name']) ? $conf['name'] : '图床';
$siteEmail   = isset($conf['email']) && $conf['email'] !== '' ? $conf['email']
             : (isset($conf['picui_email']) ? $conf['picui_email'] : '');
$csrfToken   = csrf_token();
$username    = isset($currentUser['username']) ? $currentUser['username'] : '用户';
$userAvatar  = !empty($currentUser['avatar']) ? $currentUser['avatar'] : '';
$firstChar   = mb_substr($username, 0, 1, 'UTF-8');
$isSuperAdmin = ($currentUserRole === 'super_admin');
$themeAttr   = isset($_COOKIE['theme']) ? htmlspecialchars($_COOKIE['theme']) : 'light';

// SubTask 1.1: 检测 embed 模式（?embed=1 时返回 partial 内容片段）
$isEmbedMode = (isset($_GET['embed']) && (string)$_GET['embed'] === '1');

// SubTask 1.2 & 1.3: embed 模式只输出核心内容片段 + 内联样式 + 必要脚本
// 不输出 DOCTYPE/html/head/body 外壳、notifContainer、confirmModal、topbar、footer
if($isEmbedMode) {
?>
<link rel="stylesheet" href="../admin/style/css/sweetalert2.min.css">
<div class="pricing-embed">
  <div class="pricing-shell">

    <!-- Hero -->
    <section class="hero">
      <div class="hero-badge">🚀 极速 · 稳定 · 安全</div>
      <h1>选择适合你的套餐</h1>
      <p>专为不同需求打造，从个人轻量到企业级存储，总有一款适合你。</p>
      <div class="trust-row">
        <span><i class="mdi mdi-database"></i> 多接口存储</span>
        <span><i class="mdi mdi-lightning-bolt"></i> 毫秒级响应</span>
        <span><i class="mdi mdi-shield-check-outline"></i> 安全防盗链</span>
        <span><i class="mdi mdi-image-multiple"></i> CDN 加速</span>
      </div>
    </section>

    <!-- 核心卖点 -->
    <div class="features-grid">
      <div class="feature-item">
        <i class="mdi mdi-flash-outline"></i>
        <h3>毫秒级加载</h3>
        <p>智能路由 + 边缘缓存</p>
      </div>
      <div class="feature-item">
        <i class="mdi mdi-shield-lock-outline"></i>
        <h3>企业级安全</h3>
        <p>防盗链 · SSL · 权限</p>
      </div>
      <div class="feature-item">
        <i class="mdi mdi-image-multiple-outline"></i>
        <h3>智能处理</h3>
        <p>多格式支持 · API 上传</p>
      </div>
      <div class="feature-item">
        <i class="mdi mdi-headphones"></i>
        <h3>专属支持</h3>
        <p>7×24 快速响应</p>
      </div>
    </div>

    <!-- 定价区标题 -->
    <div class="section-head">
      <p class="eyebrow">Pricing Plans</p>
      <h2><i class="mdi mdi-tag-outline"></i> 套餐方案</h2>
    </div>

    <!-- 套餐卡片（JS 动态渲染） -->
    <div class="pricing-grid" id="pricingGrid">
      <div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;">
        <i class="mdi mdi-loading mdi-spin" style="font-size:36px;display:block;margin-bottom:12px;"></i>
        加载中...
      </div>
    </div>

    <!-- 兑换码输入区 -->
    <div class="redeem-box">
      <h2><i class="mdi mdi-ticket-confirmation-outline"></i> 输入兑换码</h2>
      <p>已有兑换码？直接输入即可升级或续期套餐</p>
      <div class="redeem-row">
        <input type="text" id="pricingRedeemInput" placeholder="请输入兑换码" autocomplete="off">
        <button type="button" id="pricingRedeemBtn">
          <i class="mdi mdi-ticket-confirmation-outline"></i> 立即兑换
        </button>
      </div>
    </div>

    <!-- FAQ -->
    <section class="faq-box">
      <h2>🤔 常见问题</h2>
      <div class="faq-item active">
        <div class="faq-q">
          <span>如何获取套餐兑换码？</span>
          <i class="mdi mdi-chevron-down"></i>
        </div>
        <div class="faq-a">兑换码由管理员发放，可通过活动赠送、合作渠道或直接联系管理员获取。获取后在上方输入框中输入即可激活对应套餐。</div>
      </div>
      <div class="faq-item">
        <div class="faq-q">
          <span>套餐可以降级吗？</span>
          <i class="mdi mdi-chevron-down"></i>
        </div>
        <div class="faq-a">不支持手动降级。套餐到期后会自动回退到默认套餐。如需更换更低等级套餐，请等待当前套餐到期后再兑换。</div>
      </div>
      <div class="faq-item">
        <div class="faq-q">
          <span>永久套餐可以重复兑换吗？</span>
          <i class="mdi mdi-chevron-down"></i>
        </div>
        <div class="faq-a">永久套餐（有效期为永久）不支持同级重复兑换，因为再兑换也是无意义的。您可以兑换更高等级的套餐进行升级。</div>
      </div>
      <div class="faq-item">
        <div class="faq-q">
          <span>套餐升级后有效期怎么算？</span>
          <i class="mdi mdi-chevron-down"></i>
        </div>
        <div class="faq-a">升级到更高等级套餐时，有效期从当前时间重新计算（覆盖模式）。同级续期时，有效期在原到期时间基础上顺延。已过期套餐兑换后按新开通处理。</div>
      </div>
    </section>

  </div>
</div>
<script src="../admin/style/js/sweetalert2.min.js"></script>
<script>
// SubTask 1.3: embed 模式 JS 初始化（guard 防重复执行）
if(typeof window.__pricingEmbedInit === 'undefined'){
  window.__pricingEmbedInit = true;

  var CSRF_TOKEN = '<?php echo $csrfToken;?>';
  var _currentPkgLevel = -1;
  var _pkgIcons = ['mdi-seed-outline','mdi-rocket-launch-outline','mdi-apartment','mdi-domain','mdi-crown-outline','mdi-diamond-outline','mdi-star-shooting-outline','mdi-trophy-outline'];

  function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}

  // ===== Toast 通知（复用父页 notifContainer，禁止原生 alert/confirm/prompt）=====
  function toast(type, msg, timer){
    var container = document.getElementById('notifContainer');
    if(!container) return;
    var icons = {success:'mdi-check-circle',error:'mdi-alert-circle',warning:'mdi-alert',info:'mdi-information'};
    var n = document.createElement('div');
    n.className = 'notif ' + type;
    n.innerHTML = '<i class="mdi ' + (icons[type]||icons.info) + '"></i><span>' + esc(msg) + '</span>';
    container.appendChild(n);
    setTimeout(function(){
      n.classList.add('notif-out');
      setTimeout(function(){ if(n.parentNode) n.parentNode.removeChild(n); }, 300);
    }, timer || 3000);
  }

  // ===== 主题同步：从父页 document.documentElement.dataset.theme 读取 =====
  // pricing 样式使用 [data-theme="dark"] 选择器，自动响应父页 <html data-theme="...">
  // 不显示自己的 themeToggle 按钮，主题切换由父页 index.php 统一管理

  // ===== 加载当前套餐信息 =====
  function pkgQuotaHtml(text){
    var t = String(text || '');
    var m = t.match(/^([\d.]+|不限)\s*(.*)$/);
    if(!m) return '<b>' + esc(t) + '</b>';
    return '<b>' + esc(m[1]) + '</b>' + (m[2] ? '<small>' + esc(m[2]) + '</small>' : '');
  }
  function loadCurrentPackage(){
    fetch('../api/user_api.php?action=package_info&_t=' + Date.now())
      .then(function(r){return r.json();})
      .then(function(d){
        if(d.code === 0 && d.data && !d.data.is_expired){
          _currentPkgLevel = d.data.level;
        }
        loadPricingPlans();
      })
      .catch(function(){ loadPricingPlans(); });
  }

  // ===== 加载套餐列表 =====
  function loadPricingPlans(){
    fetch('../api/user_api.php?action=packages_list&_t=' + Date.now())
      .then(function(r){return r.json();})
      .then(function(d){
        var grid = document.getElementById('pricingGrid');
        if(!grid) return;
        if(d.code !== 0 || !d.data || !d.data.packages){
          grid.innerHTML = '<div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;"><i class="mdi mdi-alert-circle-outline" style="font-size:36px;display:block;margin-bottom:12px;"></i>' + esc(d.msg || '加载失败') + '</div>';
          return;
        }
        var list = d.data.packages;
        if(!list.length){
          grid.innerHTML = '<div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;"><i class="mdi mdi-package-variant-closed" style="font-size:48px;display:block;margin-bottom:12px;"></i>暂无可用套餐</div>';
          return;
        }
        var html = '';
        list.forEach(function(pkg, idx){
          var isCurrent = pkg.level === _currentPkgLevel;
          var icon = _pkgIcons[idx % _pkgIcons.length];
          var badgeHtml = pkg.level > 0
            ? '<span class="level-badge vip">VIP' + pkg.level + '</span>'
            : '<span class="level-badge free">免费</span>';
          var defaultHtml = pkg.is_default ? '<span class="default-tag">⭐ 默认</span>' : '';
          var recommendHtml = (pkg.level > 0 && idx === 1) ? '<span class="recommend-tag">最受欢迎</span>' : '';
          var featuresHtml = '';
          pkg.features.forEach(function(f){
            featuresHtml += '<li class="feat-li"><i class="mdi mdi-check-circle"></i>' + esc(f) + '</li>';
          });
          var btnHtml = '';
          if(isCurrent){
            btnHtml = '<button class="pkg-btn current-btn" disabled><i class="mdi mdi-check-circle"></i> 当前套餐</button>';
          } else if(pkg.level <= _currentPkgLevel && _currentPkgLevel >= 0){
            btnHtml = '<button class="pkg-btn locked" disabled><i class="mdi mdi-lock"></i> 已拥有更高等级</button>';
          } else {
            btnHtml = '<button class="pkg-btn upgrade" onclick="scrollToRedeem()"><i class="mdi mdi-ticket-confirmation-outline"></i> 输入兑换码升级</button>';
          }
          html += '<div class="pricing-card' + (isCurrent ? ' current' : '') + '">' +
            recommendHtml +
            defaultHtml +
            '<div class="pkg-head">' +
              '<div><span class="pkg-name">' + esc(pkg.name) + '</span>' + badgeHtml + '</div>' +
              '<div class="pkg-icon"><i class="mdi ' + icon + '"></i></div>' +
            '</div>' +
            '<div class="pkg-quota">' + pkgQuotaHtml(pkg.storage_text) + '</div>' +
            '<div class="pkg-desc">' + (pkg.level > 0 ? '<span class="hi">VIP' + pkg.level + ' 等级</span> · ' : '') + esc(pkg.storage_text) + ' · ' + esc(pkg.days_text) + '</div>' +
            '<ul class="feat-list">' + featuresHtml + '</ul>' +
            btnHtml +
          '</div>';
        });
        grid.innerHTML = html;
      })
      .catch(function(){
        var grid = document.getElementById('pricingGrid');
        if(grid) grid.innerHTML = '<div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;"><i class="mdi mdi-alert-circle-outline" style="font-size:36px;display:block;margin-bottom:12px;"></i>网络错误，请刷新重试</div>';
      });
  }

  // ===== 滚动到兑换码输入区（暴露到全局供动态生成的 onclick 调用）=====
  function scrollToRedeem(){
    var el = document.querySelector('.pricing-embed .redeem-box');
    if(el) el.scrollIntoView({behavior:'smooth', block:'center'});
    var input = document.getElementById('pricingRedeemInput');
    if(input) setTimeout(function(){ input.focus(); }, 400);
  }
  window.scrollToRedeem = scrollToRedeem;

  // ===== 兑换码（SweetAlert2 二次确认 reverseButtons + POST + X-CSRF-Token Header）=====
  function doRedeem(){
    var input = document.getElementById('pricingRedeemInput');
    if(!input) return;
    var code = input.value.trim();
    if(!code){ toast('warning', '请输入兑换码'); return; }
    Swal.fire({
      title: '确认兑换',
      text: '确定要使用此兑换码兑换套餐吗？兑换后套餐等级将变更。',
      icon: 'question',
      showCancelButton: true,
      confirmButtonText: '确认兑换',
      cancelButtonText: '取消',
      reverseButtons: true
    }).then(function(result){
      if(!result.isConfirmed) return;
      var btn = document.getElementById('pricingRedeemBtn');
      var origHtml = btn.innerHTML;
      btn.disabled = true;
      btn.innerHTML = '<i class="mdi mdi-loading mdi-spin"></i> 兑换中...';
      // POST + Body + CSRF Token（Header X-CSRF-Token），符合规范 § 5.4
      fetch('../api/user_api.php?action=redeem', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-CSRF-Token': CSRF_TOKEN
        },
        body: 'code=' + encodeURIComponent(code)
      })
      .then(function(r){return r.json();})
      .then(function(d){
        btn.disabled = false;
        btn.innerHTML = origHtml;
        if(d.code === 0){
          // 局部更新：刷新套餐卡片高亮 + Toast 成功提示，禁止 location.reload()
          toast('success', d.msg || '兑换成功', 2000);
          loadCurrentPackage();
          input.value = '';
        } else {
          toast('error', d.msg || '兑换失败');
        }
      })
      .catch(function(){
        btn.disabled = false;
        btn.innerHTML = origHtml;
        toast('error', '网络错误，请重试');
      });
    });
  }

  // ===== FAQ 折叠（限定 embed 容器范围，避免影响父页元素）=====
  document.querySelectorAll('.pricing-embed .faq-item').forEach(function(item){
    var q = item.querySelector('.faq-q');
    q.addEventListener('click', function(){
      var isActive = item.classList.contains('active');
      document.querySelectorAll('.pricing-embed .faq-item').forEach(function(i){ i.classList.remove('active'); });
      if(!isActive) item.classList.add('active');
    });
  });

  // ===== 回车提交兑换码 =====
  document.getElementById('pricingRedeemInput').addEventListener('keydown', function(e){
    if(e.key === 'Enter'){ e.preventDefault(); doRedeem(); }
  });

  // ===== 兑换按钮点击 =====
  document.getElementById('pricingRedeemBtn').addEventListener('click', doRedeem);

  // ===== 初始化 =====
  loadCurrentPackage();
}
</script>
<?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="<?php echo $themeAttr;?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href('../'), ENT_QUOTES, 'UTF-8');?>">
  <title>套餐购买 - <?php echo htmlspecialchars($siteName);?></title>
  <link href="../assets/css/ui3-icons.css" rel="stylesheet">
  <link href="../assets/css/ui3.css" rel="stylesheet">
  <link href="../assets/css/ui3-legacy.css" rel="stylesheet">
</head>
<body>
  <div class="notif-container" id="notifContainer"></div>
  <!-- 确认弹窗 -->
  <div class="modal-overlay" id="confirmModal">
    <div class="modal-box">
      <div class="modal-title" id="confirmTitle"><i class="mdi mdi-help-circle-outline"></i> 确认兑换</div>
      <div class="modal-body" id="confirmBody">确定要使用此兑换码兑换套餐吗？兑换后套餐等级将变更。</div>
      <div class="modal-actions">
        <button class="modal-btn cancel" onclick="closeConfirm()"><i class="mdi mdi-close"></i> 取消</button>
        <button class="modal-btn confirm" id="confirmOkBtn"><i class="mdi mdi-check"></i> 确认兑换</button>
      </div>
    </div>
  </div>

<div class="pricing-shell">

  <!-- 顶部导航条 -->
  <div class="topbar">
    <div class="brand">
      <i class="mdi mdi-package-variant"></i>
      <span><?php echo htmlspecialchars($siteName);?> · 套餐中心</span>
    </div>
    <div class="actions">
      <button id="themeToggle" title="切换主题"><i class="mdi mdi-weather-night"></i></button>
      <a href="index.php" class="back-btn">
        <i class="mdi mdi-arrow-left"></i> 返回用户中心
      </a>
    </div>
  </div>

  <!-- Hero -->
  <section class="hero">
    <div class="hero-badge">🚀 极速 · 稳定 · 安全</div>
    <h1>选择适合你的套餐</h1>
    <p>专为不同需求打造，从个人轻量到企业级存储，总有一款适合你。</p>
    <div class="trust-row">
      <span><i class="mdi mdi-database"></i> 多接口存储</span>
      <span><i class="mdi mdi-lightning-bolt"></i> 毫秒级响应</span>
      <span><i class="mdi mdi-shield-check-outline"></i> 安全防盗链</span>
      <span><i class="mdi mdi-image-multiple"></i> CDN 加速</span>
    </div>
  </section>

  <!-- 核心卖点 -->
  <div class="features-grid">
    <div class="feature-item">
      <i class="mdi mdi-flash-outline"></i>
      <h3>毫秒级加载</h3>
      <p>智能路由 + 边缘缓存</p>
    </div>
    <div class="feature-item">
      <i class="mdi mdi-shield-lock-outline"></i>
      <h3>企业级安全</h3>
      <p>防盗链 · SSL · 权限</p>
    </div>
    <div class="feature-item">
      <i class="mdi mdi-image-multiple-outline"></i>
      <h3>智能处理</h3>
      <p>多格式支持 · API 上传</p>
    </div>
    <div class="feature-item">
      <i class="mdi mdi-headphones"></i>
      <h3>专属支持</h3>
      <p>7×24 快速响应</p>
    </div>
  </div>

  <!-- 定价区标题 -->
  <div class="section-head">
    <p class="eyebrow">Pricing Plans</p>
    <h2><i class="mdi mdi-tag-outline"></i> 套餐方案</h2>
  </div>

  <!-- 套餐卡片（JS 动态渲染） -->
  <div class="pricing-grid" id="pricingGrid">
    <div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;">
      <i class="mdi mdi-loading mdi-spin" style="font-size:36px;display:block;margin-bottom:12px;"></i>
      加载中...
    </div>
  </div>

  <!-- 兑换码输入区 -->
  <div class="redeem-box">
    <h2><i class="mdi mdi-ticket-confirmation-outline"></i> 输入兑换码</h2>
    <p>已有兑换码？直接输入即可升级或续期套餐</p>
    <div class="redeem-row">
      <input type="text" id="redeemInput" placeholder="请输入兑换码" autocomplete="off">
      <button type="button" id="redeemBtn" onclick="doRedeem()">
        <i class="mdi mdi-ticket-confirmation-outline"></i> 立即兑换
      </button>
    </div>
  </div>

  <!-- FAQ -->
  <section class="faq-box">
    <h2>🤔 常见问题</h2>
    <div class="faq-item active">
      <div class="faq-q">
        <span>如何获取套餐兑换码？</span>
        <i class="mdi mdi-chevron-down"></i>
      </div>
      <div class="faq-a">兑换码由管理员发放，可通过活动赠送、合作渠道或直接联系管理员获取。获取后在上方输入框中输入即可激活对应套餐。</div>
    </div>
    <div class="faq-item">
      <div class="faq-q">
        <span>套餐可以降级吗？</span>
        <i class="mdi mdi-chevron-down"></i>
      </div>
      <div class="faq-a">不支持手动降级。套餐到期后会自动回退到默认套餐。如需更换更低等级套餐，请等待当前套餐到期后再兑换。</div>
    </div>
    <div class="faq-item">
      <div class="faq-q">
        <span>永久套餐可以重复兑换吗？</span>
        <i class="mdi mdi-chevron-down"></i>
      </div>
      <div class="faq-a">永久套餐（有效期为永久）不支持同级重复兑换，因为再兑换也是无意义的。您可以兑换更高等级的套餐进行升级。</div>
    </div>
    <div class="faq-item">
      <div class="faq-q">
        <span>套餐升级后有效期怎么算？</span>
        <i class="mdi mdi-chevron-down"></i>
      </div>
      <div class="faq-a">升级到更高等级套餐时，有效期从当前时间重新计算（覆盖模式）。同级续期时，有效期在原到期时间基础上顺延。已过期套餐兑换后按新开通处理。</div>
    </div>
  </section>

  <!-- 页脚 -->
  <div class="footer">
    🖼️ 所有套餐均享受多接口存储 &nbsp;·&nbsp; 支持兑换码升级
    <?php if(!empty($siteEmail)): ?>
    &nbsp;·&nbsp; <a onclick="copyEmail('<?php echo htmlspecialchars($siteEmail, ENT_QUOTES);?>')"><?php echo htmlspecialchars($siteEmail);?></a>
    <?php endif; ?>
  </div>

</div>

<script>
var CSRF_TOKEN = '<?php echo $csrfToken;?>';
var _currentPkgLevel = -1;
var _pkgIcons = ['mdi-seed-outline','mdi-rocket-launch-outline','mdi-apartment','mdi-domain','mdi-crown-outline','mdi-diamond-outline','mdi-star-shooting-outline','mdi-trophy-outline'];

function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}

// ===== Toast 通知（自定义组件，禁止原生 alert/confirm/prompt）=====
function toast(type, msg, timer){
  var container = document.getElementById('notifContainer');
  if(!container) return;
  var icons = {success:'mdi-check-circle',error:'mdi-alert-circle',warning:'mdi-alert',info:'mdi-information'};
  var n = document.createElement('div');
  n.className = 'notif ' + type;
  n.innerHTML = '<i class="mdi ' + (icons[type]||icons.info) + '"></i><span>' + esc(msg) + '</span>';
  container.appendChild(n);
  setTimeout(function(){
    n.classList.add('notif-out');
    setTimeout(function(){ if(n.parentNode) n.parentNode.removeChild(n); }, 300);
  }, timer || 3000);
}

// ===== 确认弹窗（自定义 Modal）=====
var _confirmCallback = null;
function showConfirm(title, body, callback){
  document.getElementById('confirmTitle').innerHTML = '<i class="mdi mdi-help-circle-outline"></i> ' + esc(title);
  document.getElementById('confirmBody').textContent = body;
  _confirmCallback = callback;
  document.getElementById('confirmModal').classList.add('show');
}
function closeConfirm(){
  document.getElementById('confirmModal').classList.remove('show');
  _confirmCallback = null;
}
document.getElementById('confirmOkBtn').addEventListener('click', function(){
  closeConfirm();
  if(typeof _confirmCallback === 'function') _confirmCallback();
});
document.getElementById('confirmModal').addEventListener('click', function(e){
  if(e.target === this) closeConfirm();
});

// ===== 复制邮箱 =====
function copyEmail(email){
  if(navigator.clipboard){
    navigator.clipboard.writeText(email).then(function(){
      toast('success', '邮箱已复制：' + email);
    }).catch(function(){ toast('error', '复制失败，请手动复制'); });
  } else {
    var ta=document.createElement('textarea');ta.value=email;document.body.appendChild(ta);ta.select();
    try{document.execCommand('copy');toast('success', '邮箱已复制');}catch(e){ toast('error', '复制失败，请手动复制'); }
    document.body.removeChild(ta);
  }
}

// ===== 主题切换 =====
var themeToggle = document.getElementById('themeToggle');
var htmlEl = document.documentElement;
function updateThemeIcon(){
  var isDark = htmlEl.getAttribute('data-theme') === 'dark';
  themeToggle.innerHTML = '<i class="mdi ' + (isDark ? 'mdi-white-balance-sunny' : 'mdi-weather-night') + '"></i>';
}
updateThemeIcon();
themeToggle.addEventListener('click', function(){
  var isDark = htmlEl.getAttribute('data-theme') === 'dark';
  var newTheme = isDark ? 'light' : 'dark';
  htmlEl.setAttribute('data-theme', newTheme);
  document.cookie = 'theme=' + newTheme + ';path=/;max-age=31536000';
  updateThemeIcon();
});

// ===== 加载当前套餐信息 =====
function pkgQuotaHtml(text){
  var t = String(text || '');
  var m = t.match(/^([\d.]+|不限)\s*(.*)$/);
  if(!m) return '<b>' + esc(t) + '</b>';
  return '<b>' + esc(m[1]) + '</b>' + (m[2] ? '<small>' + esc(m[2]) + '</small>' : '');
}
function loadCurrentPackage(){
  fetch('../api/user_api.php?action=package_info&_t=' + Date.now())
    .then(function(r){return r.json();})
    .then(function(d){
      if(d.code === 0 && d.data && !d.data.is_expired){
        _currentPkgLevel = d.data.level;
      }
      loadPricingPlans();
    })
    .catch(function(){ loadPricingPlans(); });
}

// ===== 加载套餐列表 =====
function loadPricingPlans(){
  fetch('../api/user_api.php?action=packages_list&_t=' + Date.now())
    .then(function(r){return r.json();})
    .then(function(d){
      var grid = document.getElementById('pricingGrid');
      if(!grid) return;
      if(d.code !== 0 || !d.data || !d.data.packages){
        grid.innerHTML = '<div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;"><i class="mdi mdi-alert-circle-outline" style="font-size:36px;display:block;margin-bottom:12px;"></i>' + esc(d.msg || '加载失败') + '</div>';
        return;
      }
      var list = d.data.packages;
      if(!list.length){
        grid.innerHTML = '<div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;"><i class="mdi mdi-package-variant-closed" style="font-size:48px;display:block;margin-bottom:12px;"></i>暂无可用套餐</div>';
        return;
      }
      var html = '';
      list.forEach(function(pkg, idx){
        var isCurrent = pkg.level === _currentPkgLevel;
        var icon = _pkgIcons[idx % _pkgIcons.length];
        var badgeHtml = pkg.level > 0
          ? '<span class="level-badge vip">VIP' + pkg.level + '</span>'
          : '<span class="level-badge free">免费</span>';
        var defaultHtml = pkg.is_default ? '<span class="default-tag">⭐ 默认</span>' : '';
        var recommendHtml = (pkg.level > 0 && idx === 1) ? '<span class="recommend-tag">最受欢迎</span>' : '';
        var featuresHtml = '';
        pkg.features.forEach(function(f){
          featuresHtml += '<li class="feat-li"><i class="mdi mdi-check-circle"></i>' + esc(f) + '</li>';
        });
        // 按钮逻辑
        var btnHtml = '';
        if(isCurrent){
          btnHtml = '<button class="pkg-btn current-btn" disabled><i class="mdi mdi-check-circle"></i> 当前套餐</button>';
        } else if(pkg.level <= _currentPkgLevel && _currentPkgLevel >= 0){
          btnHtml = '<button class="pkg-btn locked" disabled><i class="mdi mdi-lock"></i> 已拥有更高等级</button>';
        } else {
          btnHtml = '<button class="pkg-btn upgrade" onclick="scrollToRedeem()"><i class="mdi mdi-ticket-confirmation-outline"></i> 输入兑换码升级</button>';
        }
        html += '<div class="pricing-card' + (isCurrent ? ' current' : '') + '">' +
          recommendHtml +
          defaultHtml +
          '<div class="pkg-head">' +
            '<div><span class="pkg-name">' + esc(pkg.name) + '</span>' + badgeHtml + '</div>' +
            '<div class="pkg-icon"><i class="mdi ' + icon + '"></i></div>' +
          '</div>' +
          '<div class="pkg-quota">' + pkgQuotaHtml(pkg.storage_text) + '</div>' +
          '<div class="pkg-desc">' + (pkg.level > 0 ? '<span class="hi">VIP' + pkg.level + ' 等级</span> · ' : '') + esc(pkg.storage_text) + ' · ' + esc(pkg.days_text) + '</div>' +
          '<ul class="feat-list">' + featuresHtml + '</ul>' +
          btnHtml +
        '</div>';
      });
      grid.innerHTML = html;
    })
    .catch(function(){
      var grid = document.getElementById('pricingGrid');
      if(grid) grid.innerHTML = '<div style="text-align:center;padding:48px;color:var(--muted);grid-column:1/-1;"><i class="mdi mdi-alert-circle-outline" style="font-size:36px;display:block;margin-bottom:12px;"></i>网络错误，请刷新重试</div>';
    });
}

// ===== 滚动到兑换码输入区 =====
function scrollToRedeem(){
  var el = document.querySelector('.redeem-box');
  if(el) el.scrollIntoView({behavior:'smooth', block:'center'});
  var input = document.getElementById('redeemInput');
  if(input) setTimeout(function(){ input.focus(); }, 400);
}

// ===== 兑换码（含二次确认弹窗）=====
function doRedeem(){
  var code = document.getElementById('redeemInput').value.trim();
  if(!code){ toast('warning', '请输入兑换码'); return; }
  showConfirm('确认兑换', '确定要使用此兑换码兑换套餐吗？兑换后套餐等级将变更。', function(){
    var btn = document.getElementById('redeemBtn');
    var origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="mdi mdi-loading mdi-spin"></i> 兑换中...';
    fetch('../api/user_api.php?action=redeem', {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: 'code=' + encodeURIComponent(code) + '&csrf_token=' + CSRF_TOKEN
    })
    .then(function(r){return r.json();})
    .then(function(d){
      btn.disabled = false;
      btn.innerHTML = origHtml;
      if(d.code === 0){
        toast('success', d.msg || '兑换成功', 2000);
        loadCurrentPackage();
        document.getElementById('redeemInput').value = '';
      } else {
        toast('error', d.msg || '兑换失败');
      }
    })
    .catch(function(){
      btn.disabled = false;
      btn.innerHTML = origHtml;
      toast('error', '网络错误，请重试');
    });
  });
}

// ===== FAQ 折叠 =====
document.querySelectorAll('.faq-item').forEach(function(item){
  var q = item.querySelector('.faq-q');
  q.addEventListener('click', function(){
    var isActive = item.classList.contains('active');
    document.querySelectorAll('.faq-item').forEach(function(i){ i.classList.remove('active'); });
    if(!isActive) item.classList.add('active');
  });
});

// ===== 回车提交兑换码 =====
document.getElementById('redeemInput').addEventListener('keydown', function(e){
  if(e.key === 'Enter'){ e.preventDefault(); doRedeem(); }
});

// ===== 初始化 =====
loadCurrentPackage();
</script>
</body>
</html>
