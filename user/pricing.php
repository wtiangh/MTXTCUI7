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
    // ========== 套餐内容片段（embed 与整页共用同一结构） ==========
    if(!function_exists('pricing_fragment')) {
        function pricing_fragment(): void {
?>
<div class="pricing-embed">
  <div style="text-align:center;margin-bottom:22px">
    <span class="tag blue">极速 · 稳定 · 安全</span>
    <h3 style="font-size:27px;margin:12px 0 6px">选择适合你的套餐</h3>
    <div class="checks" style="justify-content:center;color:var(--muted)">
      <span>多接口存储</span><span>API 上传</span><span>兑换码开通</span><span>套餐分组权限</span>
    </div>
  </div>

  <h3 style="margin:6px 0 18px">套餐方案</h3>
  <div class="grid4" id="pricingGrid">
    <div class="card empty" style="grid-column:1/-1">加载中…</div>
  </div>

  <div class="card" style="margin-top:18px">
    <h3>兑换码开通</h3>
    <div style="display:flex;gap:9px;flex-wrap:wrap">
      <input type="text" id="pricingRedeemInput" placeholder="兑换码 XXXX-XXXX-XXXX-XXXX" autocomplete="off" style="flex:1;min-width:200px;font-family:var(--mono)">
      <button type="button" class="btn primary" id="pricingRedeemBtn">兑换</button>
    </div>
  </div>

  <h3 style="margin:26px 0 6px">常见问题</h3>
  <details class="faq" open>
    <summary>如何获取套餐兑换码？<span class="faq-plus">+</span></summary>
    <p>兑换码由管理员发放，可通过活动赠送、合作渠道或直接联系管理员获取。获取后在上方输入框中输入即可激活对应套餐。</p>
  </details>
  <details class="faq">
    <summary>套餐可以降级吗？<span class="faq-plus">+</span></summary>
    <p>不支持手动降级。套餐到期后会自动回退到默认套餐。如需更换更低等级套餐，请等待当前套餐到期后再兑换。</p>
  </details>
  <details class="faq">
    <summary>永久套餐可以重复兑换吗？<span class="faq-plus">+</span></summary>
    <p>永久套餐（有效期为永久）不支持同级重复兑换。您可以兑换更高等级的套餐进行升级。</p>
  </details>
  <details class="faq">
    <summary>套餐升级后有效期怎么算？<span class="faq-plus">+</span></summary>
    <p>升级到更高等级套餐时，有效期从当前时间重新计算（覆盖模式）。同级续期时，有效期在原到期时间基础上顺延。已过期套餐兑换后按新开通处理。</p>
  </details>

  <!-- 兑换二次确认（设计稿确认框） -->
  <div class="confirm-bg" id="redeemConfirmBg" style="display:none">
    <div class="confirm-box" role="dialog" aria-modal="true" aria-labelledby="redeemConfirmTitle">
      <div class="confirm-head">
        <span class="confirm-ic">?</span>
        <div>
          <h3 id="redeemConfirmTitle" style="margin:0 0 4px;font-size:18px">确认兑换</h3>
          <p class="muted small" style="margin:0">确定要使用此兑换码兑换套餐吗？兑换后套餐等级将变更。</p>
        </div>
      </div>
      <div class="confirm-foot">
        <button type="button" class="btn" id="redeemConfirmCancel">取消</button>
        <button type="button" class="btn primary" id="redeemConfirmOk">确认兑换</button>
      </div>
    </div>
  </div>
</div>
<?php
        }
    }

    // ========== 套餐脚本（embed 与整页共用） ==========
    if(!function_exists('pricing_scripts')) {
        function pricing_scripts(string $csrfToken): void {
?>
<script>
if(typeof window.__pricingEmbedInit === 'undefined'){
  window.__pricingEmbedInit = true;

  var CSRF_TOKEN = <?php echo json_encode($csrfToken); ?>;
  var _currentPkgLevel = -1;

  function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}

  function toast(type, msg){
    if(window.UI3){ UI3.toast(msg); return; }
    var t = document.getElementById('toast');
    if(!t){ t = document.createElement('div'); t.id = 'toast'; document.body.appendChild(t); }
    t.textContent = msg; t.classList.add('show');
    clearTimeout(t._h); t._h = setTimeout(function(){ t.classList.remove('show'); }, 2600);
  }

  var CHECK_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.8 12.6 9.6 17.4 19.2 6.8"/></svg>';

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

  function loadPricingPlans(){
    fetch('../api/user_api.php?action=packages_list&_t=' + Date.now())
      .then(function(r){return r.json();})
      .then(function(d){
        var grid = document.getElementById('pricingGrid');
        if(!grid) return;
        if(d.code !== 0 || !d.data || !d.data.packages){
          grid.innerHTML = '<div class="card empty" style="grid-column:1/-1"><div>' + esc(d.msg || '加载失败') + '</div></div>';
          return;
        }
        var list = d.data.packages;
        if(!list.length){
          grid.classList.remove('single');
          grid.innerHTML = '<div class="card empty" style="grid-column:1/-1"><div>暂无可用套餐</div></div>';
          return;
        }
        grid.classList.toggle('single', list.length === 1);
        var html = '';
        list.forEach(function(pkg, idx){
          var isCurrent = pkg.level === _currentPkgLevel;
          var hot = pkg.level > 0 && idx === 1;
          var badge = pkg.level > 0
            ? '<span class="tag blue">VIP' + pkg.level + '</span>'
            : '<span class="tag">免费</span>';
          var defaultHtml = pkg.is_default ? ' <span class="tag ok">默认</span>' : '';
          var featuresHtml = '';
          (pkg.features || []).forEach(function(f){
            featuresHtml += '<li>' + CHECK_SVG + esc(f) + '</li>';
          });
          var btnHtml = '';
          if(isCurrent){
            btnHtml = '<button type="button" class="btn" disabled>当前套餐</button>';
          } else if(pkg.level <= _currentPkgLevel && _currentPkgLevel >= 0){
            btnHtml = '<button type="button" class="btn" disabled>已拥有更高等级</button>';
          } else {
            btnHtml = '<button type="button" class="btn primary" onclick="scrollToRedeem()">输入兑换码升级</button>';
          }
          html += '<div class="card plan' + (hot ? ' hot' : '') + '">' +
            (hot ? '<span class="hotflag">最受欢迎</span>' : '') +
            '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><h3 style="margin:0">' + esc(pkg.name) + '</h3>' + badge + defaultHtml + '</div>' +
            '<div class="quota" style="margin-top:14px">' + pkgQuotaHtml(pkg.storage_text) + '</div>' +
            '<div class="small muted">' + esc(pkg.days_text) + '</div>' +
            '<ul>' + featuresHtml + '</ul>' +
            btnHtml +
          '</div>';
        });
        grid.innerHTML = html;
      })
      .catch(function(){
        var grid = document.getElementById('pricingGrid');
        if(grid) grid.innerHTML = '<div class="card empty" style="grid-column:1/-1"><div>网络错误，请刷新重试</div></div>';
      });
  }

  function scrollToRedeem(){
    var input = document.getElementById('pricingRedeemInput');
    if(input){
      input.scrollIntoView({behavior:'smooth', block:'center'});
      setTimeout(function(){ input.focus(); }, 400);
    }
  }
  window.scrollToRedeem = scrollToRedeem;

  // 兑换码：设计稿确认框 → POST（X-CSRF-Token）
  function doRedeem(){
    var input = document.getElementById('pricingRedeemInput');
    if(!input) return;
    var code = input.value.trim();
    if(!code){ toast('warning', '请输入兑换码'); input.focus(); return; }
    var bg = document.getElementById('redeemConfirmBg');
    if(bg){ bg.style.display = 'grid'; return; }
    submitRedeem(code);
  }

  function submitRedeem(code){
    var input = document.getElementById('pricingRedeemInput');
    var btn = document.getElementById('pricingRedeemBtn');
    var origHtml = btn ? btn.innerHTML : '';
    if(btn){ btn.disabled = true; btn.innerHTML = '兑换中…'; }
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
      if(btn){ btn.disabled = false; btn.innerHTML = origHtml; }
      if(d.code === 0){
        toast('success', d.msg || '兑换成功');
        if(input) input.value = '';
        loadCurrentPackage();
      } else {
        toast('error', d.msg || '兑换失败');
      }
    })
    .catch(function(){
      if(btn){ btn.disabled = false; btn.innerHTML = origHtml; }
      toast('error', '网络错误，请重试');
    });
  }

  (function initPricing(){
    var input = document.getElementById('pricingRedeemInput');
    var btn = document.getElementById('pricingRedeemBtn');
    if(input){
      input.addEventListener('keydown', function(e){
        if(e.key === 'Enter'){ e.preventDefault(); doRedeem(); }
      });
    }
    if(btn) btn.addEventListener('click', doRedeem);

    var bg = document.getElementById('redeemConfirmBg');
    var ok = document.getElementById('redeemConfirmOk');
    var cancel = document.getElementById('redeemConfirmCancel');
    if(cancel) cancel.addEventListener('click', function(){ if(bg) bg.style.display = 'none'; });
    if(ok) ok.addEventListener('click', function(){
      if(bg) bg.style.display = 'none';
      var el = document.getElementById('pricingRedeemInput');
      if(el) submitRedeem(el.value.trim());
    });
    if(bg) bg.addEventListener('click', function(e){ if(e.target === bg) bg.style.display = 'none'; });

    loadCurrentPackage();
  })();
}
</script>
<?php
        }
    }

    if($isEmbedMode) {
        pricing_fragment();
        pricing_scripts((string)$csrfToken);
        exit;
    }
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="<?php echo $themeAttr;?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href('../'), ENT_QUOTES, 'UTF-8');?>">
  <title>套餐中心 - <?php echo htmlspecialchars($siteName);?></title>
  <script>try{var t=localStorage.getItem('theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
  <link href="../assets/css/ui3.css?v=20261222a" rel="stylesheet">
</head>
<body>
<header class="site">
  <div class="wrap nav" id="pricingNav">
    <a class="logo" href="index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>套餐中心</em></span></a>
    <span class="sp"></span>
    <button class="btn sm" type="button" data-theme-toggle aria-label="切换深浅色"></button>
    <a class="btn sm" href="index.php">返回用户中心</a>
  </div>
</header>

<main class="wrap" style="padding-top:34px;padding-bottom:60px">
<?php pricing_fragment(); ?>
</main>

<footer class="site">
  <div class="wrap">
    <?php
      $pricingDesc = trim((string)($conf['description'] ?? ''));
      $pricingEmail = trim((string)($conf['email'] ?? ''));
    ?>
    <div class="foot<?php echo $pricingEmail === '' ? ' cols3' : ''; ?>">
      <div>
        <a class="logo" href="../index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
        <?php if ($pricingDesc !== ''): ?><p class="muted small" style="max-width:300px"><?php echo htmlspecialchars($pricingDesc, ENT_QUOTES, 'UTF-8');?></p><?php endif; ?>
      </div>
      <div><h5>产品</h5><a href="../index.php">首页</a><a href="../index.php#pricing">套餐配额</a><a href="../index.php#faq">常见问题</a></div>
      <div><h5>开发者</h5><a href="../api_doc.php">API 文档</a><a href="../guide.php">使用指南</a></div>
      <?php if ($pricingEmail !== ''): ?>
      <div><h5>联系</h5><a href="mailto:<?php echo htmlspecialchars($pricingEmail, ENT_QUOTES, 'UTF-8');?>"><?php echo htmlspecialchars($pricingEmail, ENT_QUOTES, 'UTF-8');?></a></div>
      <?php endif; ?>
    </div>
    <div style="border-top:1px solid var(--film-line);margin-top:28px;padding-top:18px" class="small muted">
      <span>© <?php echo date('Y');?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?></span>
    </div>
  </div>
</footer>

<script src="../assets/js/ui3.js?v=20261222a"></script>
<?php pricing_scripts((string)$csrfToken); ?>
</body>
</html>
