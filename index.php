<?php
/**
 * @file index.php
 * @description 官网首页（静态设计适配真实系统），用户登录后进入用户中心
 */
require __DIR__ . '/inc/core/common.php';

$siteName = trim((string)($conf['name'] ?? ''));
if($siteName === '') $siteName = '图巢 PicNest';

$apiConfig  = get_api_config();
$apiCount   = count($apiConfig);
$regEnabled = is_registration_enabled();
$isAdmin    = isset($islogin) && $islogin == 1;
$isUser     = !empty($isUserLoggedIn);

$loginUrl      = 'user/login.php';
$registerUrl   = 'user/register.php';
$userCenterUrl = 'user/';
$apiDocUrl     = 'api_doc.php';
$pricingUrl    = 'user/pricing.php';

$apiBase = (isset($conf['site_url']) && $conf['site_url'] !== '')
    ? rtrim((string)$conf['site_url'], '/')
    : rtrim((string)$siteurl, '/');
$apiEndpoint = $apiBase . '/api/api_upload.php';

$fmtBytes = function($bytes) {
    $bytes = (int)$bytes;
    if($bytes < 0) return '不限';
    if($bytes >= 1073741824) return rtrim(rtrim(number_format($bytes / 1073741824, 2, '.', ''), '0'), '.') . ' GB';
    if($bytes >= 1048576) return round($bytes / 1048576) . ' MB';
    if($bytes >= 1024) return round($bytes / 1024) . ' KB';
    return $bytes . ' B';
};

$defaultPkg = get_default_package($DB);
$defaultStorageText = $defaultPkg ? $fmtBytes((int)$defaultPkg['storage_limit']) : '以套餐为准';

$packages = [];
$pkgRs = $DB->query("SELECT name, level, storage_limit, days, is_default FROM eecms_packages WHERE status=1 ORDER BY level ASC, id ASC");
if($pkgRs) {
    while($row = $DB->fetch($pkgRs)) {
        $packages[] = $row;
    }
}
if(empty($packages)) {
    $packages[] = [
        'name' => '默认套餐',
        'level' => 0,
        'storage_limit' => $defaultPkg ? (int)$defaultPkg['storage_limit'] : 0,
        'days' => 0,
        'is_default' => 1,
    ];
}

$primaryCtaUrl  = $isUser ? $userCenterUrl : ($isAdmin ? $loginUrl : ($regEnabled ? $registerUrl : $loginUrl));
$primaryCtaText = $isUser ? '进入个人中心' : ($isAdmin ? '用户登录' : ($regEnabled ? '免费开始使用' : '登录后使用'));

$contactEmail = trim((string)($conf['email'] ?? ''));
$icp          = trim((string)($conf['icp'] ?? ''));

// ========== 真实数据（用于首页信任栏，服务端渲染便于 SEO 抓取） ==========
$totalUsers       = pkg_safe_count($DB, "SELECT COUNT(*) FROM eecms_users");
$totalImages      = pkg_safe_count($DB, "SELECT COUNT(*) FROM eecms_images");
$totalBytes       = pkg_safe_count($DB, "SELECT COALESCE(SUM(size),0) FROM eecms_images");
$totalStorageText = $fmtBytes($totalBytes);

$runDays = 0;
if(!empty($conf['time'])) {
    $startTs = strtotime((string)$conf['time']);
    if($startTs && $startTs < time()) $runDays = (int)floor((time() - $startTs) / 86400);
}
if($runDays >= 365) {
    $runYears = (int)floor($runDays / 365);
    $runRest  = $runDays % 365;
    $runTimeText = $runYears . ' 年' . ($runRest > 0 ? ' ' . $runRest . ' 天' : '');
} elseif($runDays > 0) {
    $runTimeText = $runDays . ' 天';
} else {
    $runTimeText = '新上线';
}

// ========== SEO 基础信息 ==========
$baseUrl    = rtrim((string)$siteurl, '/');
$canonical  = $baseUrl . '/';
$guideUrl   = 'guide.php';
$logoUrl    = $baseUrl . '/admin/style/images/logo-sidebar.png';
$ogImageUrl = $baseUrl . '/assets/images/og-cover.png';
$pageTitle  = $siteName . ' — 多图床聚合上传与图片管理';
$metaDescription = $siteName . ' 内置 ' . (int)$apiCount . ' 个图床接口，支持本地上传、第三方图床与自定义 S3 存储；注册即可使用 '
    . $defaultStorageText . ' 默认配额，并提供用户中心、API 密钥与图片管理。';

// ========== 常见问题（页面与 FAQPage 结构化数据共用同一份内容） ==========
$faqItems = [
    [
        'q' => '这个系统和普通图床有什么区别？',
        'a' => '系统把 ' . (int)$apiCount . ' 个内置图床接口（含本地上传）与自定义 S3 存储统一到一套账号、套餐和图片记录中。上传时选择具体接口或默认接口，图片实际存放在对应服务商；系统不会自动跨源切换或承诺链接永久有效。',
    ],
    [
        'q' => '我的图片实际存在哪里？',
        'a' => '取决于上传时选择的接口：本地上传存于本站服务器；S3 存储存于管理员配置的对象存储桶；第三方图床存于对应服务商。系统保存上传记录与图片链接，删除记录不会自动删除第三方服务商上的原图。',
    ],
    [
        'q' => '支持哪些上传方式？',
        'a' => '登录用户中心后即可拖拽、粘贴或选择文件上传，并查看历史、复制链接和删除图片；服务端或自动化脚本可通过 API 上传。支持 JPG / PNG / GIF / WebP / BMP，具体大小与格式限制以所选接口为准。',
    ],
    [
        'q' => '如何获取 API 密钥？',
        'a' => '登录用户中心 → API 密钥管理 → 创建密钥。明文首次展示，之后列表只显示前缀，但可以点击复制获取完整密钥；每个用户最多创建 20 个，可随时禁用、删除或重新生成。',
    ],
    [
        'q' => '套餐和配额怎么算？',
        'a' => '注册后自动使用系统默认套餐（当前默认 ' . $defaultStorageText . ' 存储）。更高等级套餐由管理员配置，可通过兑换码开通；到期后自动回退默认套餐。具体可用接口由套餐绑定的接口分组决定。',
    ],
    [
        'q' => '支持自动压缩、CDN 或自定义域名吗？',
        'a' => '不提供自动压缩或自动签发证书。S3 存储可由管理员配置访问域名与路径前缀；第三方图床的链接、限流和可用性由对应服务商决定。系统不承诺跨服务商自动切换。',
    ],
];

// ========== JSON-LD 结构化数据 ==========
$faqEntities = [];
foreach($faqItems as $faqItem) {
    $faqEntities[] = [
        '@type' => 'Question',
        'name' => $faqItem['q'],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faqItem['a']],
    ];
}
$jsonLd = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'WebSite',
            '@id' => $baseUrl . '/#website',
            'url' => $baseUrl . '/',
            'name' => $siteName,
            'description' => $metaDescription,
            'inLanguage' => 'zh-CN',
            'publisher' => ['@id' => $baseUrl . '/#organization'],
        ],
        [
            '@type' => 'Organization',
            '@id' => $baseUrl . '/#organization',
            'name' => $siteName,
            'url' => $baseUrl . '/',
            'logo' => ['@type' => 'ImageObject', 'url' => $logoUrl],
        ],
        [
            '@type' => 'SoftwareApplication',
            'name' => $siteName,
            'applicationCategory' => 'MultimediaApplication',
            'operatingSystem' => 'Web',
            'url' => $baseUrl . '/',
            'description' => $metaDescription,
            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'CNY'],
        ],
        [
            '@type' => 'FAQPage',
            'mainEntity' => $faqEntities,
        ],
    ],
];
$jsonLdJson = json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<?php
// ===== 设计系统图标（内联 SVG，与 UI 设计稿一致） =====
$P = [
    'image' => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/>',
    'upload' => '<path d="M12 16V4m0 0 4 4m-4-4L8 8"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
    'cloud' => '<path d="M7 18a4.5 4.5 0 1 1 .6-8.96A5.5 5.5 0 0 1 18.3 11 3.8 3.8 0 0 1 17.5 18Z"/>',
    'code' => '<path d="m8 7-5 5 5 5M16 7l5 5-5 5"/>',
    'db' => '<ellipse cx="12" cy="5.5" rx="7.5" ry="2.8"/><path d="M4.5 5.5v13c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8v-13M4.5 12c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8"/>',
    'shield' => '<path d="M12 3 5 5.8v5.4c0 4.6 3 7.7 7 9.3 4-1.6 7-4.7 7-9.3V5.8Z"/><path d="m9.2 11.9 2 2 3.8-4.3"/>',
    'check' => '<path d="M4.8 12.6 9.6 17.4 19.2 6.8"/>',
    'copy' => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
    'arrowRight' => '<path d="M4 12h15m0 0-6-6m6 6-6 6"/>',
    'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>',
    'ticket' => '<path d="M3 9V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2.5 2.5 0 0 0 0 5v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2.5 2.5 0 0 0 0-5Z"/><path d="M13 5v2M13 11v2M13 17v2"/>',
    'crown' => '<path d="m3 18 1.5-9L9 13l3-7 3 7 4.5-4L21 18Z"/><path d="M4 21h16"/>',
    'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
    'plus' => '<path d="M12 5v14M5 12h14"/>',
    'link' => '<path d="M10 14a4 4 0 0 0 6 .4l3-3a4 4 0 1 0-5.6-5.6L12 7"/><path d="M14 10a4 4 0 0 0-6-.4l-3 3a4 4 0 1 0 5.6 5.6L12 17"/>',
    'lock' => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
    'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2.5M12 19v2.5M2.5 12H5M19 12h2.5M5 5l1.8 1.8M17.2 17.2 19 19M19 5l-1.8 1.8M6.8 17.2 5 19"/>',
    'moon' => '<path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z"/>',
];
$ic = function ($n, $s = 0) use ($P) {
    $path = isset($P[$n]) ? $P[$n] : $P['image'];
    $size = $s ? ' style="width:' . (int)$s . 'px;height:' . (int)$s . 'px"' : '';
    return '<svg class="ic"' . $size . ' viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
};
$enabledApiCount = 0;
foreach ($apiConfig as $ak => $ac) { if (api_config_enabled($conf, $ak)) $enabledApiCount++; }
$siteWarning = trim((string)($conf['Copyright'] ?? ''));
$year = date('Y');
$appVersion = defined('APP_VERSION') ? APP_VERSION : '';
$flowThumb = function ($h1, $h2, $label, $seed) {
    $sun = '<circle cx="' . (440 + $seed * 13 % 140) . '" cy="' . (92 + $seed * 29 % 80) . '" r="44" fill="rgba(255,244,214,.92)"/>';
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480">'
        . '<defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="hsl(' . $h1 . ',68%,64%)"/><stop offset="1" stop-color="hsl(' . $h2 . ',74%,40%)"/></linearGradient></defs>'
        . '<rect width="640" height="480" fill="url(#g)"/>' . $sun
        . '<path d="M0 330 Q 200 ' . (262 + $seed * 11 % 40) . ' 420 322 T 640 306 L640 480 L0 480 Z" fill="rgba(20,34,20,.38)"/>'
        . '<path d="M0 398 Q 220 ' . (344 + $seed * 7 % 30) . ' 460 392 T 640 384 L640 480 L0 480 Z" fill="rgba(12,26,16,.55)"/>'
        . '<text x="26" y="38" font-family="monospace" font-size="17" letter-spacing="3" fill="rgba(255,255,255,.62)">MTXTC 400</text>'
        . '<text x="614" y="38" text-anchor="end" font-family="monospace" font-size="17" fill="rgba(255,184,31,.9)">' . $seed . 'A</text>'
        . '<text x="30" y="442" font-family="sans-serif" font-size="29" font-weight="700" fill="rgba(255,255,255,.94)">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</text></svg>';
    return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
};
$ifaceNames = [];
foreach ($apiConfig as $ak => $ac) { $ifaceNames[] = isset($ac['name']) ? $ac['name'] : $ak; }
$flowFrames = array_slice($ifaceNames, 0, 12);
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?></title>
<meta name="description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="theme-color" content="#f0a202">
<link rel="canonical" href="<?php echo htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:url" content="<?php echo htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:image" content="<?php echo htmlspecialchars($ogImageUrl, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:locale" content="zh_CN">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?>">
<meta name="twitter:description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta name="twitter:image" content="<?php echo htmlspecialchars($ogImageUrl, ENT_QUOTES, 'UTF-8');?>">
<link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href(), ENT_QUOTES, 'UTF-8');?>">
<script type="application/ld+json"><?php echo $jsonLdJson; ?></script>
<script>try{var t=localStorage.getItem('theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
<link rel="stylesheet" href="assets/css/ui3.css">
</head>
<body>
<div class="announce"><?php echo htmlspecialchars($siteWarning !== '' ? $siteWarning : ($siteName . ' · ' . (int)$apiCount . ' 个内置图床接口，支持自建 S3 存储'), ENT_QUOTES, 'UTF-8');?></div>
<header class="site">
  <div class="wrap nav" id="siteNav">
    <a class="logo" href="index.php"><span class="mark"><?php echo $ic('image');?></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
    <button class="btn sm burger" type="button" aria-label="展开菜单" data-nav-toggle><?php echo $ic('menu', 16);?></button>
    <nav>
      <a href="#features">产品功能</a>
      <a href="#providers">图床接口</a>
      <a href="#api">开发接入</a>
      <a href="<?php echo $guideUrl;?>">使用指南</a>
      <a href="#pricing">套餐配额</a>
      <a href="#faq">常见问题</a>
    </nav>
    <span class="sp"></span>
    <button class="btn sm" type="button" data-theme-toggle aria-label="切换深色模式" title="深色 / 浅色"><?php echo $ic('moon', 16);?></button>
    <?php if ($isUser): ?>
    <a class="btn sm" href="<?php echo $userCenterUrl;?>">进入个人中心</a>
    <?php elseif ($isAdmin): ?>
    <a class="btn sm" href="<?php echo $loginUrl;?>">用户登录</a>
    <?php else: ?>
    <a class="btn sm" href="<?php echo $loginUrl;?>">登录</a>
    <?php if ($regEnabled): ?>
    <a class="btn sm primary" href="<?php echo $registerUrl;?>">免费注册</a>
    <?php else: ?>
    <a class="btn sm primary" href="<?php echo $loginUrl;?>">登录使用</a>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</header>

<main id="view">
  <div class="hero">
    <div class="wrap">
      <div class="hero-grid">
        <div>
          <span class="tag" style="background:color-mix(in srgb,var(--film-ink) 6%,transparent);color:var(--film-ink);border-color:color-mix(in srgb,var(--film-ink) 26%,transparent)"><span class="pulse-dot"></span><?php echo (int)$apiCount;?> 个接口 · 多图床聚合上传</span>
          <h1>一个地址<br><em>聚合所有图床</em></h1>
          <p class="lead">注册一个账号，即可通过网页或 API 把图片上传到 <?php echo (int)$apiCount;?> 个内置图床接口或自建 S3 兼容存储，并通过套餐、配额与接口分组实现运营与变现。上传在登录后的用户中心进行。</p>
          <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:24px">
            <a class="btn primary" href="<?php echo htmlspecialchars($primaryCtaUrl, ENT_QUOTES, 'UTF-8');?>"><?php echo htmlspecialchars($primaryCtaText, ENT_QUOTES, 'UTF-8');?></a>
            <a class="btn" href="<?php echo $apiDocUrl;?>">查看 API 文档</a>
          </div>
          <div class="checks">
            <span><?php echo $ic('check');?><?php echo (int)$apiCount;?> 个内置接口</span>
            <span><?php echo $ic('check');?>自定义 S3 存储</span>
            <span><?php echo $ic('check');?>兑换码开通套餐</span>
          </div>
        </div>
        <div>
          <div class="console" aria-label="用户中心控制台示意">
            <div class="console-head"><i style="background:#ff5f57"></i><i style="background:#febc2e"></i><i style="background:#28c840"></i><span class="url"><?php echo htmlspecialchars(preg_replace('#^https?://#', '', $apiBase), ENT_QUOTES, 'UTF-8');?>/user/</span><span class="tag warn">示意</span></div>
            <div class="console-body">
              <div class="metrics3">
                <div><b><?php echo (int)$enabledApiCount;?>/<?php echo (int)$apiCount;?></b><span>可用接口</span></div>
                <div><b><?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></b><span>默认套餐配额</span></div>
                <div><b>20 个</b><span>API 密钥上限</span></div>
              </div>
              <div class="fake-drop">
                <span class="vf tl"></span><span class="vf tr"></span><span class="vf bl"></span><span class="vf br"></span>
                <div style="font-weight:900;font-size:17px">拖拽图片到这里</div>
                <div class="small" style="color:var(--film-muted)">或 Ctrl+V 粘贴 · 登录后在用户中心使用</div>
                <a class="btn primary sm" style="margin-top:14px;position:relative;z-index:2" href="<?php echo $userCenterUrl;?>"><?php echo $ic('upload', 15);?>去用户中心上传</a>
              </div>
              <div class="prog-row"><span class="mono" style="max-width:150px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">封面图.jpg</span><span class="bar"><i style="width:100%"></i></span><span class="mono">100%</span><span class="tag ok">完成</span></div>
              <div class="prog-row"><span class="mono" style="max-width:150px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">产品截图.png</span><span class="bar"><i style="width:64%"></i></span><span class="mono">64%</span><span class="tag warn">上传中</span></div>
              <div class="term" style="white-space:pre-wrap"><b>$</b> curl -H "Authorization: Bearer sk-••••" -F file=@photo.jpg <?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>
{"code":200,"data":{"url":"https://img.example.com/local/…/photo.jpg"}}</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="marquee" id="providers" aria-label="图床接口列表"><div class="marquee-track">
    <?php foreach ($ifaceNames as $name): ?><span><?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8');?></span><?php endforeach; ?>
    <?php foreach ($ifaceNames as $name): ?><span><?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8');?></span><?php endforeach; ?>
  </div></div>

  <section class="block" style="padding:44px 0 8px">
    <div class="wrap"><div class="stats5">
      <div><b><?php echo number_format((int)$totalUsers);?></b><span>注册用户</span></div>
      <div><b><?php echo number_format((int)$totalImages);?></b><span>已托管图片</span></div>
      <div><b><?php echo htmlspecialchars($totalStorageText, ENT_QUOTES, 'UTF-8');?></b><span>累计存储用量</span></div>
      <div><b><?php echo (int)$apiCount;?><i> 个</i></b><span>内置接口</span></div>
      <div><b><?php echo htmlspecialchars($runTimeText, ENT_QUOTES, 'UTF-8');?></b><span>稳定运行</span></div>
    </div></div>
  </section>

  <section class="block" id="features">
    <div class="wrap">
      <div class="sec-head"><div><span class="eyebrow">Features</span><h2>产品功能</h2><p class="muted" style="margin:0">多图床聚合、套餐配额与接口分组，一套系统完成图片托管运营。</p></div></div>
      <div class="bento">
        <div class="card"><span class="mod">module/01</span><div class="bic"><?php echo $ic('cloud', 22);?></div><h3>多图床聚合</h3><p><?php echo (int)$apiCount;?> 个内置图床接口统一接入，每个接口可独立开关、别名与单文件大小限制，并可指定默认图床。</p></div>
        <div class="card"><span class="mod">module/02</span><div class="bic"><?php echo $ic('upload', 22);?></div><h3>网页与用户中心上传</h3><p>登录后在用户中心拖拽、粘贴或点击上传，串行队列逐张处理，结果直链一键复制。</p></div>
        <div class="card"><span class="mod">module/03</span><div class="bic"><?php echo $ic('image', 22);?></div><h3>图片与套餐管理</h3><p>图片网格管理、搜索与分页；套餐按等级与存储额度控制可用接口，过期自动回退默认套餐。</p></div>
        <div class="card"><span class="mod">module/04</span><div class="bic"><?php echo $ic('code', 22);?></div><h3>开放 API 上传</h3><p>Bearer 密钥鉴权，GET 查询可用接口、POST 上传图片，兼容 Typora / PicGo 等工具。</p>
          <div class="codebox" style="margin-top:13px"><code class="blk" style="font-size:12.5px">curl -H "Authorization: Bearer sk-••••" \
  -F file=@a.jpg <?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?></code></div>
        </div>
        <div class="card"><span class="mod">module/05</span><div class="bic"><?php echo $ic('db', 22);?></div><h3>自定义 S3 存储</h3><p>不限套数的 S3 兼容存储：AWS、R2、OSS、COS、七牛、OBS、B2、MinIO，支持 CDN 自定义域名。</p></div>
        <div class="card"><span class="mod">module/06</span><div class="bic"><?php echo $ic('shield', 22);?></div><h3>账号与接口权限</h3><p>接口分组绑定套餐决定可用范围；访客分组、强制隐藏本地上传、邮箱验证与登录限流。</p>
          <div class="chiprow"><span>接口分组</span><span>访客控制</span><span>邮箱验证</span><span>凭据加密</span></div>
        </div>
      </div>
    </div>
  </section>

  <section class="block" style="padding-top:6px">
    <div class="wrap">
      <div class="sec-head"><div><span class="eyebrow">Getting Started</span><h2>三步接入</h2></div></div>
      <div class="steps3">
        <div class="stepcard"><span class="no">STEP 01</span><h3>注册账号</h3><p>免费注册即开通默认套餐（<?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?> 存储），支持邮箱验证码注册。</p></div>
        <div class="stepcard"><span class="no">STEP 02</span><h3>创建 API 密钥</h3><p>在用户中心生成 <span class="mono">sk-••••</span> 密钥，明文仅展示一次，库中只存 SHA-256 哈希。</p></div>
        <div class="stepcard"><span class="no">STEP 03</span><h3>上传获取链接</h3><p>网页拖拽 / 粘贴或 API 上传到任意可用接口，立即获得直链与 Markdown 等格式。</p></div>
      </div>
    </div>
  </section>

  <section class="block" id="api" style="background:var(--surface);border-block:1px solid var(--line)">
    <div class="wrap"><div class="grid2" style="align-items:start">
      <div>
        <span class="eyebrow">Developer API</span><h2 style="font-size:29px;margin:8px 0">开发接入</h2>
        <p class="muted">对外接口 <span class="mono">api/api_upload.php</span>：Bearer 密钥鉴权，GET 返回你的可用接口清单，POST 上传图片；错误使用 HTTP 语义状态码（400 / 401 / 403 / 413）。</p>
        <div class="checks" style="color:var(--muted)"><span><?php echo $ic('check');?>每用户最多 20 个密钥</span><span><?php echo $ic('check');?>密钥可启停 / 重生成</span><span><?php echo $ic('check');?>CORS 全开</span></div>
        <a class="btn" style="margin-top:20px" href="<?php echo $apiDocUrl;?>">查看完整 API 文档</a>
      </div>
      <div>
        <div class="seg" role="tablist" style="margin-bottom:12px" data-code-tabs>
          <button type="button" class="on" data-code-tab="curl">cURL</button>
          <button type="button" data-code-tab="js">JavaScript</button>
          <button type="button" data-code-tab="python">Python</button>
        </div>
        <div class="codebox">
          <button class="btn sm copybtn" type="button" data-copy-code><?php echo $ic('copy', 14);?>复制</button>
          <code class="blk" data-code-panel="curl">curl -X POST "<?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>" \
  -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxx" \
  -F "file=@photo.jpg" \
  -F "api=local"</code>
          <code class="blk" data-code-panel="js" hidden>const fd = new FormData();
fd.append("file", fileInput.files[0]);
fd.append("api", "local");
const res = await fetch("<?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>", {
  method: "POST",
  headers: { Authorization: "Bearer sk-xxxxxxxxxxxxxxxx" },
  body: fd
});
const data = await res.json();
console.log(data.data.url);</code>
          <code class="blk" data-code-panel="python" hidden>import requests

with open("photo.jpg", "rb") as f:
    r = requests.post(
        "<?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>",
        headers={"Authorization": "Bearer sk-xxxxxxxxxxxxxxxx"},
        files={"file": f},
        data={"api": "local"},
    )
print(r.json()["data"]["url"])</code>
        </div>
      </div>
    </div></div>
  </section>

  <div class="flowwrap" id="flow" aria-hidden="true">
    <div class="flow-row">
      <?php foreach ($flowFrames as $i => $fname): ?><div class="frame"><img src="<?php echo $flowThumb(20 + $i * 17 % 330, 190 + $i * 23 % 120, $fname, $i + 1);?>" alt=""><b><?php echo $i + 1;?>A</b><span><?php echo htmlspecialchars($fname, ENT_QUOTES, 'UTF-8');?></span></div><?php endforeach; ?>
      <?php foreach ($flowFrames as $i => $fname): ?><div class="frame"><img src="<?php echo $flowThumb(20 + $i * 17 % 330, 190 + $i * 23 % 120, $fname, $i + 1);?>" alt=""><b><?php echo $i + 1;?>A</b><span><?php echo htmlspecialchars($fname, ENT_QUOTES, 'UTF-8');?></span></div><?php endforeach; ?>
    </div>
    <div class="flow-row rev">
      <?php foreach (array_reverse($flowFrames) as $i => $fname): ?><div class="frame"><img src="<?php echo $flowThumb(30 + $i * 19 % 320, 200 + $i * 13 % 110, $fname, 13 - $i);?>" alt=""><b><?php echo 12 - $i;?>A</b><span><?php echo htmlspecialchars($fname, ENT_QUOTES, 'UTF-8');?></span></div><?php endforeach; ?>
      <?php foreach (array_reverse($flowFrames) as $i => $fname): ?><div class="frame"><img src="<?php echo $flowThumb(30 + $i * 19 % 320, 200 + $i * 13 % 110, $fname, 13 - $i);?>" alt=""><b><?php echo 12 - $i;?>A</b><span><?php echo htmlspecialchars($fname, ENT_QUOTES, 'UTF-8');?></span></div><?php endforeach; ?>
    </div>
  </div>

  <section class="block" id="pricing">
    <div class="wrap">
      <div class="sec-head"><div><span class="eyebrow">Packages</span><h2>套餐配额</h2><p class="muted" style="margin:0">按存储额度与接口分组划分等级，高等级继承低等级接口权限；套餐由后台统一维护，实时同步。</p></div></div>
      <div class="grid4">
        <?php foreach ($packages as $pkg):
            $pkgLevel = (int)($pkg['level'] ?? 0);
            $limitBytes = (int)($pkg['storage_limit'] ?? 0);
            $storageMB = $limitBytes < 0 ? -1 : (int)round($limitBytes / 1048576);
            $pkgDays = (int)($pkg['days'] ?? 0);
            $isDefault = !empty($pkg['is_default']);
            $isHot = ($pkgLevel === 2);
            if ($storageMB < 0) { $quotaNum = '不限'; $quotaUnit = '存储额度'; }
            elseif ($storageMB >= 1024) { $quotaNum = rtrim(rtrim(number_format($storageMB / 1024, 2, '.', ''), '0'), '.'); $quotaUnit = 'GB 存储'; }
            else { $quotaNum = $storageMB; $quotaUnit = 'MB 存储'; }
        ?>
        <div class="card plan<?php echo $isHot ? ' hot' : '';?>">
          <?php if ($isHot): ?><span class="hotflag">最受欢迎</span><?php endif; ?>
          <h3><?php echo htmlspecialchars($pkg['name'] ?? '套餐', ENT_QUOTES, 'UTF-8');?> <?php if ($isDefault): ?><span class="tag blue">默认套餐</span><?php endif;?> <span class="tag">LV <?php echo $pkgLevel;?></span></h3>
          <p class="muted small" style="margin:0 0 8px"><?php echo $isDefault ? '注册即开通，适合轻量使用' : ($pkgLevel > 0 ? '更高额度与更多接口权限' : '基础图床接口');?></p>
          <div class="quota"><?php echo $quotaNum;?><small> <?php echo $quotaUnit;?></small></div>
          <ul>
            <li><?php echo $ic('check');?><span>存储额度 <?php echo $storageMB < 0 ? '不限' : htmlspecialchars($fmtBytes($limitBytes), ENT_QUOTES, 'UTF-8');?></span></li>
            <li><?php echo $ic('check');?><span>有效期 <?php echo $pkgDays ? $pkgDays . ' 天' : '永久';?></span></li>
            <li><?php echo $ic('check');?><span>绑定接口分组</span></li>
            <li><?php echo $ic('check');?><span>高等级继承低等级接口权限</span></li>
            <li><?php echo $ic('check');?><span><?php echo $pkgLevel > 0 ? '含 S3 兼容存储（视分组）' : '基础图床接口';?></span></li>
          </ul>
          <a class="btn<?php echo $isHot ? ' primary' : '';?>" href="<?php echo $isUser ? $pricingUrl : ($regEnabled ? $registerUrl : $loginUrl);?>"><?php echo $isUser ? '去套餐中心' : '登录后开通';?></a>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="card" style="margin-top:16px;border-color:var(--brand);display:flex;gap:16px;align-items:center;flex-wrap:wrap">
        <div style="flex:1;min-width:220px"><h3><?php echo $ic('ticket', 18);?> 通过兑换码开通 Pro</h3><p class="muted small" style="margin:0">已有兑换码？登录后在套餐中心输入 <span class="mono">XXXX-XXXX-XXXX-XXXX</span> 即可开通或顺延套餐。</p></div>
        <a class="btn primary" href="<?php echo $pricingUrl;?>">去兑换</a>
      </div>
    </div>
  </section>

  <section class="block" id="guide" style="padding-top:6px">
    <div class="wrap">
      <div class="sec-head"><div><span class="eyebrow">Guide</span><h2>使用指南</h2></div><a class="btn" href="<?php echo $guideUrl;?>">阅读完整指南</a></div>
      <div class="grid3">
        <a class="card" href="<?php echo $guideUrl;?>"><span class="eyebrow">01</span><h3 style="margin-top:8px">什么是图床</h3><p class="muted small" style="margin:0">图片托管与外链引用的基本概念，以及聚合图床解决的问题。</p></a>
        <a class="card" href="<?php echo $guideUrl;?>"><span class="eyebrow">02</span><h3 style="margin-top:8px">选择图床的 5 个指标</h3><p class="muted small" style="margin:0">可用性、速度、配额、接口权限与数据可控性。</p></a>
        <a class="card" href="<?php echo $guideUrl;?>"><span class="eyebrow">03</span><h3 style="margin-top:8px">上传与引用三步</h3><p class="muted small" style="margin:0">选接口、上传、复制直链 / Markdown 引用到文章。</p></a>
      </div>
    </div>
  </section>

  <section class="block" id="faq" style="padding-top:6px">
    <div class="wrap"><div class="grid2" style="align-items:start">
      <div><span class="eyebrow">FAQ</span><h2>常见问题</h2><p class="muted">没找到答案？联系支持：</p>
        <?php if ($contactEmail !== ''): ?>
        <button class="btn" type="button" data-copy="<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8');?>" data-copy-msg="联系邮箱已复制"><?php echo $ic('mail', 16);?><?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8');?></button>
        <?php else: ?>
        <a class="btn" href="<?php echo $guideUrl;?>">查看使用指南</a>
        <?php endif; ?>
      </div>
      <div>
        <?php foreach ($faqItems as $item): ?>
        <details class="faq"><summary><?php echo htmlspecialchars($item['q'], ENT_QUOTES, 'UTF-8');?><span class="faq-plus"><?php echo $ic('plus', 15);?></span></summary><p><?php echo htmlspecialchars($item['a'], ENT_QUOTES, 'UTF-8');?></p></details>
        <?php endforeach; ?>
      </div>
    </div></div>
  </section>

  <section class="block" style="padding-top:6px">
    <div class="wrap"><div class="cta-banner"><h2>一个地址，聚合所有图床</h2>
      <p>免费注册开通默认套餐，登录后在用户中心上传到 <?php echo (int)$apiCount;?> 个接口或自建 S3 存储。</p>
      <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
        <a class="btn primary" href="<?php echo htmlspecialchars($primaryCtaUrl, ENT_QUOTES, 'UTF-8');?>"><?php echo htmlspecialchars($primaryCtaText, ENT_QUOTES, 'UTF-8');?></a>
        <a class="btn" href="<?php echo $apiDocUrl;?>">API 文档</a>
      </div>
    </div></div>
  </section>
</main>

<footer class="site">
  <div class="wrap">
    <div class="foot">
      <div>
        <a class="logo" href="index.php"><span class="mark"><?php echo $ic('image');?></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
        <p class="muted small" style="max-width:300px"><?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?></p>
      </div>
      <div><h5>产品</h5><a href="#features">产品功能</a><a href="#providers">图床接口</a><a href="#pricing">套餐配额</a><a href="#faq">常见问题</a></div>
      <div><h5>开发者</h5><a href="<?php echo $apiDocUrl;?>">API 文档</a><a href="#api">开发接入</a><a href="<?php echo $guideUrl;?>">使用指南</a></div>
      <div><h5>账户</h5><a href="<?php echo $loginUrl;?>">用户登录</a><a href="<?php echo $registerUrl;?>">免费注册</a><a href="<?php echo $userCenterUrl;?>">个人中心</a><a href="admin/index.php">后台管理</a></div>
      <div><h5>联系</h5>
        <?php if ($contactEmail !== ''): ?><a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8');?>"><?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8');?></a><?php endif; ?>
        <a href="install/index.php">安装向导</a><a href="404.php">404 页</a>
      </div>
    </div>
    <div style="border-top:1px solid var(--film-line);margin-top:28px;padding-top:18px;display:flex;gap:14px;flex-wrap:wrap;justify-content:space-between" class="small muted">
      <span>© <?php echo $year;?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><?php if ($appVersion !== ''): ?> · v<?php echo htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8');?><?php endif; ?></span>
      <?php if ($icp !== ''): ?><span><?php echo htmlspecialchars($icp, ENT_QUOTES, 'UTF-8');?></span><?php endif; ?>
    </div>
  </div>
</footer>

<script src="assets/js/ui3.js"></script>
<script>
(function(){
  var nav = document.getElementById('siteNav');
  var burger = document.querySelector('[data-nav-toggle]');
  if(burger && nav){ burger.addEventListener('click', function(){ nav.classList.toggle('open'); }); }
  document.querySelectorAll('[data-code-tabs]').forEach(function(seg){
    seg.addEventListener('click', function(e){
      var btn = e.target.closest('[data-code-tab]');
      if(!btn) return;
      var key = btn.getAttribute('data-code-tab');
      seg.querySelectorAll('[data-code-tab]').forEach(function(b){ b.classList.toggle('on', b === btn); });
      document.querySelectorAll('[data-code-panel]').forEach(function(p){ p.hidden = p.getAttribute('data-code-panel') !== key; });
    });
  });
  document.querySelectorAll('[data-copy-code]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var box = btn.closest('.codebox');
      var panel = box ? box.querySelector('[data-code-panel]:not([hidden])') : null;
      if(panel && window.UI3) UI3.copy(panel.textContent, '代码已复制');
    });
  });
  document.querySelectorAll('[data-copy]').forEach(function(btn){
    btn.addEventListener('click', function(){
      if(window.UI3) UI3.copy(btn.getAttribute('data-copy'), btn.getAttribute('data-copy-msg') || '已复制');
    });
  });
})();
</script>
</body>
</html>
