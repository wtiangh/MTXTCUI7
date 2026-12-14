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
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?></title>
<meta name="description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="theme-color" content="#00d084">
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
<noscript><style>.reveal{opacity:1!important;transform:none!important}</style></noscript>
<style>
  /* ============================================================
     DCSHOP 深色翡翠主题（对齐参考站实际皮肤）
     ------------------------------------------------------------
     1. 语义 Token：翡翠主色 / 深色底 / 玻璃面板
     2. 浮动胶囊导航 + 深色 Hero
     3. 1px 分隔的模块化卡片矩阵
     ============================================================ */
  :root {
    /* 品牌色 */
    --primary: #00d084;
    --hero: #00e0a4;
    --hero-rgb: 0, 224, 164;
    --secondary: #08b7ff;
    --accent: #ffb547;

    /* 背景层级 */
    --dark: #06080d;
    --section: #05070b;
    --panel: #07111f;
    --panel-2: #0b111c;

    /* 文本 */
    --text: #f8fafc;
    --body: rgba(226, 232, 240, .72);
    --muted: rgba(226, 232, 240, .52);
    --faint: rgba(226, 232, 240, .38);

    /* 描边 */
    --line: rgba(255, 255, 255, .09);
    --line-strong: rgba(255, 255, 255, .16);
    --line-soft: rgba(255, 255, 255, .06);

    /* 渐变 */
    --grad: linear-gradient(135deg, #08131a 0%, #071018 48%, #05070b 100%);
    --grad-panel: linear-gradient(180deg, rgba(255, 255, 255, .05), rgba(255, 255, 255, .032));
    --grad-hero: linear-gradient(180deg, #0c121d, #060a10);

    /* 字体 */
    --font: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC",
      "Microsoft YaHei", "Hiragino Sans GB", "Helvetica Neue", Arial, sans-serif;
    --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;

    /* 圆角与阴影 */
    --r-sm: 10px;
    --r-md: 12px;
    --r-lg: 18px;
    --r-xl: 24px;
    --r-2xl: 28px;
    --r-3xl: 34px;
    --r-full: 999px;
    --sh-panel: 0 32px 100px rgba(0, 0, 0, .42), inset 0 1px 0 rgba(255, 255, 255, .08);
    --sh-green: 0 14px 34px rgba(var(--hero-rgb), .24);

    /* 动效 */
    --ease: cubic-bezier(.22, .61, .36, 1);
    --ease-out: cubic-bezier(0, 0, .2, 1);
  }

  /* ============================================================
     Reset & Base
     ============================================================ */
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  html { scroll-behavior: smooth; -webkit-text-size-adjust: 100%; }
  body {
    font-family: var(--font);
    font-size: 16px;
    line-height: 1.7;
    color: var(--body);
    background: var(--section);
    -webkit-font-smoothing: antialiased;
    text-rendering: optimizeLegibility;
    overflow-x: hidden;
  }
  h1, h2, h3, h4 { font-weight: 800; line-height: 1.15; color: var(--text); }
  p { color: var(--body); }
  a { color: inherit; text-decoration: none; }
  img, svg { display: block; }
  button { font: inherit; color: inherit; background: none; border: none; cursor: pointer; }
  ul { list-style: none; }
  code { font-family: var(--mono); }
  kbd {
    font-family: var(--mono); font-size: .78em; padding: 2px 6px;
    border: 1px solid rgba(255, 255, 255, .18); border-bottom-width: 2px;
    border-radius: 5px; background: rgba(255, 255, 255, .06); color: #e2e8f0; white-space: nowrap;
  }
  :focus-visible { outline: 2px solid var(--hero); outline-offset: 3px; border-radius: 4px; }
  ::selection { background: rgba(var(--hero-rgb), .28); color: #fff; }

  .container { width: 100%; max-width: 1280px; margin: 0 auto; padding: 0 24px; }
  .section {
    padding: 118px 0 120px; position: relative; overflow: hidden;
    background: var(--section); border-top: 1px solid var(--line);
  }
  .section--soft { background: var(--panel); }
  .section[id], section[id] { scroll-margin-top: 96px; }

  /* 区块标题：左标题 + 右说明 */
  .sec-head {
    max-width: none; margin: 0 0 54px; text-align: left;
    display: grid; grid-template-columns: minmax(0, 1fr) minmax(280px, 520px);
    gap: 40px; align-items: end;
  }
  .eyebrow {
    grid-column: 1 / -1; justify-self: start;
    display: inline-flex; align-items: center; gap: 8px;
    padding: 7px 12px; border-radius: var(--r-full);
    background: rgba(0, 208, 132, .1); border: 1px solid rgba(0, 208, 132, .28);
    font-family: var(--mono); font-size: 12px; font-weight: 600;
    letter-spacing: .08em; text-transform: uppercase; color: #b7ffe5;
    margin-bottom: 0;
  }
  .eyebrow::before { display: none; }
  .sec-head h2 {
    grid-column: 1; font-size: 46px; font-weight: 800; color: #fff;
    letter-spacing: -.055em; line-height: 1.08; margin: 0;
  }
  .sec-head p {
    grid-column: 2; font-size: 16px; line-height: 1.9;
    color: var(--body); margin: 0; max-width: none;
  }

  /* 按钮 */
  .btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 10px;
    padding: 15px 24px; border-radius: var(--r-md);
    font-size: 14px; font-weight: 600; white-space: nowrap;
    transition: transform .3s var(--ease), box-shadow .3s var(--ease),
                background-color .3s var(--ease), border-color .3s var(--ease), color .3s var(--ease);
  }
  .btn svg { width: 17px; height: 17px; flex: none; }
  .btn--primary { background: var(--hero); color: #03110c; box-shadow: var(--sh-green); }
  .btn--primary:hover { transform: translateY(-3px); box-shadow: 0 18px 44px rgba(var(--hero-rgb), .34); }
  .btn--ghost {
    background: rgba(255, 255, 255, .04); color: #fff;
    border: 1px solid rgba(255, 255, 255, .14);
  }
  .btn--ghost:hover { background: rgba(255, 255, 255, .09); border-color: rgba(255, 255, 255, .24); transform: translateY(-3px); }
  .btn--lg { padding: 15px 26px; font-size: 14.5px; }
  .btn--white { background: var(--hero); color: #03110c; box-shadow: var(--sh-green); }
  .btn--white:hover { transform: translateY(-3px); box-shadow: 0 18px 44px rgba(var(--hero-rgb), .34); }
  .btn--onDark { background: rgba(255, 255, 255, .04); color: #fff; border: 1px solid rgba(255, 255, 255, .14); }
  .btn--onDark:hover { background: rgba(255, 255, 255, .09); border-color: rgba(255, 255, 255, .24); transform: translateY(-3px); }

  /* 滚动进场 */
  .reveal { opacity: 0; transform: translateY(26px); transition: opacity .7s var(--ease-out), transform .7s var(--ease-out); }
  .reveal.is-in { opacity: 1; transform: none; }

  /* ============================================================
     导航：浮动深色胶囊
     ============================================================ */
  .nav {
    position: fixed; top: 0; left: 0; right: 0; z-index: 1000;
    padding: 12px 24px; background: transparent;
    transition: background-color .3s;
  }
  .nav-inner {
    max-width: 1328px; margin: 0 auto; padding: 0 14px 0 18px;
    height: 58px; display: flex; align-items: center; justify-content: space-between; gap: 20px;
    background: rgba(5, 8, 13, .58);
    border: 1px solid rgba(255, 255, 255, .08);
    border-radius: 18px;
    backdrop-filter: blur(18px); -webkit-backdrop-filter: blur(18px);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .06);
    transition: background-color .3s, box-shadow .3s;
  }
  .nav.is-stuck .nav-inner {
    background: rgba(5, 8, 13, .84);
    box-shadow: 0 18px 48px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .07);
  }
  .logo { display: inline-flex; align-items: center; gap: 12px; flex: none; }
  .logo-mark {
    width: 26px; height: 26px; border-radius: 8px;
    background: rgba(0, 208, 132, .12); border: 1px solid rgba(0, 208, 132, .3);
    display: grid; place-items: center;
    filter: drop-shadow(0 0 14px rgba(0, 208, 132, .35));
  }
  .logo-mark svg { width: 16px; height: 16px; }
  .logo-text { font-size: 21px; font-weight: 900; letter-spacing: -.04em; color: #fff; }
  .logo-text em {
    font-style: normal; font-size: 10px; font-weight: 600; letter-spacing: .08em;
    color: #b7ffe5; background: rgba(0, 208, 132, .1);
    border: 1px solid rgba(0, 208, 132, .26);
    padding: 3px 7px; border-radius: 6px; margin-left: 8px; vertical-align: 2px;
    text-transform: uppercase;
  }
  .nav-links {
    display: flex; align-items: center; gap: 2px;
    margin-left: auto; margin-right: auto;
    padding: 4px; border-radius: var(--r-md);
    background: rgba(255, 255, 255, .035);
    border: 1px solid rgba(255, 255, 255, .06);
  }
  .nav-links a {
    padding: 8px 14px; border-radius: 8px;
    font-size: 14px; font-weight: 500; color: rgba(255, 255, 255, .74);
    transition: color .2s, background-color .2s;
  }
  .nav-links a:hover { color: #fff; background: rgba(255, 255, 255, .06); }
  .nav-actions { display: flex; align-items: center; gap: 8px; flex: none; }
  .nav-login {
    padding: 9px 15px; font-size: 13px; font-weight: 600;
    color: #c9ffe8; background: rgba(0, 208, 132, .12);
    border: 1px solid rgba(0, 208, 132, .32); border-radius: var(--r-sm);
    transition: background-color .2s, transform .2s;
  }
  .nav-login:hover { background: rgba(0, 208, 132, .2); transform: translateY(-1px); }
  .nav-actions .btn { padding: 10px 20px; font-size: 13.5px; border-radius: var(--r-sm); }
  .nav-actions .btn--primary { background: var(--hero); color: #03110c; box-shadow: none; border: none; }
  .nav-actions .btn--primary:hover { background: #00f0b0; box-shadow: 0 10px 28px rgba(var(--hero-rgb), .22); }
  .nav-toggle {
    display: none; width: 44px; height: 44px; border-radius: 11px; place-items: center;
    background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .12);
  }
  .nav-toggle span { display: block; width: 18px; height: 1.8px; background: #fff; border-radius: 2px; transition: transform .3s var(--ease), opacity .2s; }
  .nav-toggle span + span { margin-top: 4px; }
  .nav-toggle[aria-expanded="true"] span:nth-child(1) { transform: translateY(5.8px) rotate(45deg); }
  .nav-toggle[aria-expanded="true"] span:nth-child(2) { opacity: 0; }
  .nav-toggle[aria-expanded="true"] span:nth-child(3) { transform: translateY(-5.8px) rotate(-45deg); }
  .nav-mobile {
    display: none; margin: 10px auto 0; max-width: 1328px; padding: 10px 18px 20px;
    background: rgba(7, 17, 31, .98); border: 1px solid var(--line);
    border-radius: 18px; box-shadow: 0 30px 60px rgba(0, 0, 0, .45);
  }
  .nav-mobile.is-open { display: block; }
  .nav-mobile a {
    display: block; padding: 13px 4px; font-size: 15px; font-weight: 500;
    color: rgba(255, 255, 255, .82); border-bottom: 1px solid var(--line);
  }
  .nav-mobile .btn { width: 100%; margin-top: 16px; color: #03110c; }

  /* ============================================================
     Hero
     ============================================================ */
  .hero {
    position: relative; overflow: hidden; isolation: isolate;
    min-height: 760px; display: flex; align-items: center;
    padding: 0; background: var(--section); color: #fff;
  }
  .hero::before {
    content: ""; position: absolute; inset: 0; z-index: 0; pointer-events: none;
    background:
      linear-gradient(rgba(255, 255, 255, .035) 1px, transparent 1px),
      linear-gradient(90deg, rgba(255, 255, 255, .035) 1px, transparent 1px);
    background-size: 72px 72px;
    mask-image: linear-gradient(to bottom, rgba(0, 0, 0, .85), rgba(0, 0, 0, .35), transparent);
    -webkit-mask-image: linear-gradient(to bottom, rgba(0, 0, 0, .85), rgba(0, 0, 0, .35), transparent);
  }
  .hero::after {
    content: ""; position: absolute; inset: auto -20% -44% -20%; height: 52%; z-index: 0;
    background: radial-gradient(ellipse at center, rgba(var(--hero-rgb), .2), transparent 64%);
    filter: blur(28px); opacity: .8; pointer-events: none;
  }
  .hero-glow {
    position: absolute; width: 560px; height: 560px; border-radius: 50%;
    filter: blur(120px); opacity: .3; pointer-events: none; z-index: 0;
  }
  .hero-glow-1 { top: -240px; right: -140px; background: #00d084; }
  .hero-glow-2 { bottom: -240px; left: -160px; background: #08b7ff; opacity: .16; }
  .hero .container {
    max-width: 1280px; padding: 150px 24px 92px;
    display: grid; grid-template-columns: 1.06fr .94fr; column-gap: 70px;
    align-items: center; position: relative; z-index: 2;
  }
  .hero-badge {
    display: inline-flex; align-items: center; gap: 10px;
    padding: 8px 13px; margin-bottom: 24px;
    background: rgba(255, 255, 255, .055);
    border: 1px solid rgba(255, 255, 255, .12); border-radius: var(--r-sm);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .08);
    font-size: 12px; font-weight: 600; letter-spacing: .06em;
    color: rgba(236, 253, 245, .88);
  }
  .hero-badge .tag {
    padding: 2px 8px; border-radius: 7px;
    background: rgba(0, 208, 132, .12); border: 1px solid rgba(0, 208, 132, .28);
    color: #b7ffe5; font-family: var(--mono); font-size: 10.5px; font-weight: 700;
  }
  .live-dot {
    width: 7px; height: 7px; border-radius: 50%; flex: none;
    background: var(--hero);
    box-shadow: 0 0 0 6px rgba(var(--hero-rgb), .12), 0 0 18px rgba(var(--hero-rgb), .8);
    animation: pulse 2.4s infinite;
  }
  @keyframes pulse {
    0%, 100% { box-shadow: 0 0 0 4px rgba(var(--hero-rgb), .14), 0 0 18px rgba(var(--hero-rgb), .7); }
    50% { box-shadow: 0 0 0 9px rgba(var(--hero-rgb), .04), 0 0 18px rgba(var(--hero-rgb), .45); }
  }
  .hero h1 {
    font-size: clamp(2.5rem, 4.45vw, 4rem);
    font-weight: 900; line-height: 1.06; letter-spacing: -.06em;
    color: #fff; margin-bottom: 24px; text-wrap: balance;
  }
  .grad-text {
    display: inline; color: var(--hero);
    text-shadow: 0 0 28px rgba(var(--hero-rgb), .22);
  }
  .grad-text::after { display: none; }
  .hero-sub {
    font-size: 17px; line-height: 1.95; color: var(--body);
    max-width: 590px; margin-bottom: 32px;
  }
  .hero-sub strong { color: #fff; font-weight: 650; }
  .hero-cta { display: flex; flex-wrap: wrap; gap: 14px; margin-bottom: 30px; }
  .hero .btn--primary { background: var(--hero); color: #03110c; }
  .hero .btn--ghost { background: rgba(255, 255, 255, .04); color: #fff; border: 1px solid rgba(255, 255, 255, .14); }
  .hero-note { display: flex; flex-wrap: wrap; gap: 10px 22px; font-size: 13px; color: var(--muted); }
  .hero-note span { display: inline-flex; align-items: center; gap: 7px; }
  .hero-note svg { width: 14px; height: 14px; color: var(--hero); flex: none; }

  /* Hero 右侧玻璃控制台 */
  .hero-visual { position: relative; perspective: 1200px; min-width: 0; }
  .tech-orbit {
    position: absolute; inset: -40px; z-index: 0;
    border: 1px solid rgba(255, 255, 255, .07); border-radius: 34px;
    transform: rotate(-2deg); pointer-events: none;
  }
  .tech-orbit::before, .tech-orbit::after {
    content: ""; position: absolute; border-radius: inherit;
    border: 1px solid rgba(var(--hero-rgb), .14);
  }
  .tech-orbit::before { inset: 34px; transform: rotate(5deg); }
  .tech-orbit::after { inset: 72px; transform: rotate(-7deg); }
  .console {
    position: relative; z-index: 2; overflow: hidden;
    background: linear-gradient(180deg, rgba(12, 18, 29, .86), rgba(6, 10, 16, .82));
    border: 1px solid rgba(255, 255, 255, .12);
    border-radius: var(--r-2xl);
    backdrop-filter: blur(28px); -webkit-backdrop-filter: blur(28px);
    box-shadow: var(--sh-panel);
    animation: floatCard 7s ease-in-out infinite;
  }
  .console::after {
    content: ""; position: absolute; inset: 0; border-radius: inherit; pointer-events: none;
    border: 1px solid rgba(var(--hero-rgb), .14);
  }
  @keyframes floatCard {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-12px); }
  }
  .console-head {
    display: flex; align-items: center; gap: 10px;
    padding: 13px 16px;
    border-bottom: 1px solid rgba(255, 255, 255, .09);
    background: rgba(255, 255, 255, .025);
  }
  .dots { display: flex; gap: 6px; }
  .dots i { width: 9px; height: 9px; border-radius: 50%; background: rgba(255, 255, 255, .25); }
  .dots i:first-child { background: #ff5f57; }
  .dots i:nth-child(2) { background: #ffbd2e; }
  .dots i:nth-child(3) { background: #28ca42; }
  .console-url {
    flex: 1; min-width: 0; text-align: center;
    font-family: var(--mono); font-size: 11px; letter-spacing: .06em;
    color: rgba(226, 232, 240, .56);
    background: rgba(255, 255, 255, .04);
    border: 1px solid rgba(255, 255, 255, .07);
    border-radius: 8px; padding: 4px 10px;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  }
  .console-badge {
    flex: none; display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 9px; border-radius: 7px;
    background: rgba(var(--hero-rgb), .12); border: 1px solid rgba(var(--hero-rgb), .28);
    color: #d9fff2; font-family: var(--mono); font-size: 10px; letter-spacing: .04em;
  }
  .console-secure { display: inline-flex; align-items: center; gap: 4px; font-size: 10px; font-weight: 700; color: var(--hero); letter-spacing: .05em; }
  .console-secure svg { width: 12px; height: 12px; }

  .console-metrics {
    display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px;
    margin: 16px 18px 0; padding: 1px; border-radius: 16px;
    background: rgba(255, 255, 255, .1); overflow: hidden;
  }
  .console-metric { min-width: 0; padding: 12px 14px; background: rgba(255, 255, 255, .045); }
  .console-metric span {
    display: block; margin-bottom: 6px;
    font-family: var(--mono); font-size: 10px; letter-spacing: .08em;
    color: rgba(226, 232, 240, .42); text-transform: uppercase;
  }
  .console-metric strong { display: block; font-size: 19px; font-weight: 800; line-height: 1; color: #fff; letter-spacing: -.03em; }
  .console-metric em { display: block; margin-top: 6px; font-style: normal; font-size: 11px; color: #9fffdc; }

  .dropzone {
    margin: 14px 18px 0; padding: 22px 18px;
    border: 1.5px dashed rgba(255, 255, 255, .16); border-radius: var(--r-lg);
    background: rgba(255, 255, 255, .025);
    text-align: center; transition: border-color .2s, background-color .2s;
  }
  .dropzone:hover { border-color: rgba(var(--hero-rgb), .42); background: rgba(0, 208, 132, .05); }
  .dz-icon {
    width: 44px; height: 44px; margin: 0 auto 12px; border-radius: 12px;
    display: grid; place-items: center; color: var(--hero);
    background: rgba(0, 208, 132, .1); border: 1px solid rgba(0, 208, 132, .28);
  }
  .dz-icon svg { width: 22px; height: 22px; }
  .dz-title { font-size: 14px; font-weight: 700; color: #fff; margin-bottom: 4px; }
  .dz-sub { font-size: 11.5px; color: var(--muted); }

  .filelist { padding: 14px 18px 4px; display: grid; gap: 9px; }
  .file {
    display: grid; grid-template-columns: 34px 1fr auto; align-items: center; gap: 10px;
    padding: 8px; border-radius: 12px;
    border: 1px solid rgba(255, 255, 255, .08);
    background: rgba(255, 255, 255, .045);
    transition: background-color .2s, border-color .2s;
  }
  .file:hover { background: rgba(0, 208, 132, .075); border-color: rgba(var(--hero-rgb), .28); }
  .file-thumb { width: 34px; height: 34px; border-radius: 8px; background-image: var(--img); background-size: cover; }
  .file-name {
    font-size: 11.5px; font-weight: 650; color: #fff;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  }
  .file-meta { font-family: var(--mono); font-size: 10px; color: var(--muted); }
  .bar { height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .12); overflow: hidden; margin-top: 5px; }
  .bar span {
    display: block; height: 100%; width: var(--w); border-radius: 3px;
    background: linear-gradient(90deg, var(--hero), rgba(var(--hero-rgb), .5));
    transform-origin: left; animation: fill 1.5s var(--ease-out) both;
  }
  @keyframes fill { from { transform: scaleX(0); } to { transform: scaleX(1); } }
  .file-state {
    font-size: 10px; font-weight: 700; color: #9fffdc;
    display: inline-flex; align-items: center; gap: 3px;
  }
  .file-state svg { width: 11px; height: 11px; }
  .file-state.is-syncing { color: #a5f3fc; }
  .file-state .spin { width: 10px; height: 10px; border: 1.5px solid rgba(255, 255, 255, .25); border-top-color: var(--hero); border-radius: 50%; animation: spin .9s linear infinite; }
  @keyframes spin { to { transform: rotate(360deg); } }

  .console-foot {
    display: flex; align-items: center; justify-content: space-between; gap: 10px;
    padding: 12px 18px; margin-top: 10px;
    border-top: 1px solid rgba(255, 255, 255, .08);
    background: rgba(255, 255, 255, .025);
  }
  .chip {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 4px 10px; border-radius: var(--r-full);
    font-family: var(--mono); font-size: 10px; letter-spacing: .04em;
    color: rgba(226, 232, 240, .68);
    background: rgba(255, 255, 255, .045); border: 1px solid rgba(255, 255, 255, .08); white-space: nowrap;
  }
  .chip svg { width: 11px; height: 11px; color: var(--hero); }
  .chip--ok { color: #9fffdc; background: rgba(0, 208, 132, .09); border-color: rgba(0, 208, 132, .22); }
  .chip--ok svg { color: var(--hero); }
  .terminal-strip {
    position: relative; padding: 12px 14px; margin: 0 18px 16px;
    background: #05070b; border: 1px solid rgba(255, 255, 255, .08);
    border-radius: 14px;
    font-family: var(--mono); font-size: 11px; line-height: 1.9;
    color: rgba(226, 232, 240, .72); overflow: hidden;
  }
  .terminal-strip em { font-style: normal; color: var(--hero); }
  .terminal-strip::after {
    content: ""; display: inline-block; width: 7px; height: 13px;
    margin-left: 4px; vertical-align: -2px;
    background: var(--hero); animation: blink 1s steps(2, end) infinite;
  }
  @keyframes blink { 50% { opacity: 0; } }

  /* 浮动小卡 */
  .float-card {
    position: absolute; z-index: 3;
    display: flex; align-items: center; gap: 8px;
    padding: 10px 14px; border-radius: 16px;
    background: rgba(8, 13, 22, .9);
    border: 1px solid rgba(255, 255, 255, .12);
    box-shadow: 0 18px 48px rgba(0, 0, 0, .3);
    backdrop-filter: blur(18px); -webkit-backdrop-filter: blur(18px);
    font-size: 12px; font-weight: 650; color: #fff;
    animation: bob 6s ease-in-out infinite;
  }
  .float-card svg { width: 14px; height: 14px; color: var(--hero); }
  .float-a { top: -18px; left: -28px; }
  .float-a .live { width: 7px; height: 7px; border-radius: 50%; background: var(--hero); box-shadow: 0 0 14px rgba(var(--hero-rgb), .8); }
  .float-b { bottom: -20px; right: -20px; animation-delay: -3s; }
  @keyframes bob { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-6px); } }

  /* ============================================================
     存储源跑马灯
     ============================================================ */
  .providers { padding: 54px 0; background: var(--section); border-bottom: 1px solid var(--line); }
  .providers-label {
    text-align: center; font-family: var(--mono); font-size: 12px;
    letter-spacing: .08em; text-transform: uppercase;
    color: var(--muted); margin-bottom: 28px;
  }
  .marquee {
    overflow: hidden;
    mask-image: linear-gradient(90deg, transparent, #000 12%, #000 88%, transparent);
    -webkit-mask-image: linear-gradient(90deg, transparent, #000 12%, #000 88%, transparent);
  }
  .marquee-track { display: flex; width: max-content; animation: slide 34s linear infinite; }
  .marquee:hover .marquee-track { animation-play-state: paused; }
  @keyframes slide { to { transform: translateX(-50%); } }
  .prov-set { display: flex; align-items: center; gap: 46px; padding-right: 46px; }
  .prov {
    display: inline-flex; align-items: center; gap: 8px;
    font-size: 15px; font-weight: 700; letter-spacing: -.01em;
    color: rgba(226, 232, 240, .45); white-space: nowrap;
    transition: color .2s;
  }
  .prov:hover { color: var(--hero); }
  .prov i { width: 6px; height: 6px; border-radius: 2px; background: currentColor; opacity: .7; }

  /* ============================================================
     数据条
     ============================================================ */
  .stats { padding: 80px 0; background: var(--section); }
  .stats-grid {
    display: grid; grid-template-columns: repeat(5, 1fr); gap: 1px;
    padding: 1px; border-radius: 26px; overflow: hidden;
    background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .1);
  }
  .stat {
    padding: 30px 26px; text-align: left;
    background: linear-gradient(180deg, rgba(255, 255, 255, .05), rgba(255, 255, 255, .032));
    transition: background .3s;
  }
  .stat:hover { background: rgba(0, 208, 132, .075); }
  .stat-num {
    display: flex; align-items: baseline; gap: 2px;
    font-size: 30px; font-weight: 800; letter-spacing: -.04em;
    line-height: 1.1; color: #fff; font-variant-numeric: tabular-nums;
  }
  .stat-num em { font-style: normal; font-size: .45em; font-weight: 700; color: var(--hero); }
  .stat-label { margin-top: 8px; font-size: 13px; color: var(--muted); }

  /* ============================================================
     使用指南
     ============================================================ */
  .guide-grid {
    display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px;
    padding: 1px; border-radius: var(--r-2xl); overflow: hidden;
    background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .1);
  }
  .guide-card {
    display: flex; flex-direction: column; gap: 8px;
    padding: 34px 30px; background: var(--grad-panel);
    color: #fff; text-decoration: none;
    transition: background .3s;
  }
  .guide-card:hover { background: linear-gradient(180deg, rgba(0, 208, 132, .085), rgba(255, 255, 255, .04)); }
  .guide-num {
    display: inline-flex; align-items: center; justify-content: center;
    width: 48px; height: 48px; border-radius: 14px; margin-bottom: 18px;
    background: rgba(255, 255, 255, .045); border: 1px solid rgba(255, 255, 255, .1);
    color: var(--hero); font-family: var(--mono); font-size: 14px; font-weight: 800;
    letter-spacing: .06em;
  }
  .guide-card h3 { font-size: 19px; font-weight: 700; color: #fff; }
  .guide-card p { font-size: 14px; line-height: 1.85; color: rgba(226, 232, 240, .56); }
  .guide-link {
    margin-top: auto; padding-top: 14px;
    display: inline-flex; align-items: center; gap: 6px;
    font-size: 13px; font-weight: 700; color: var(--hero);
  }
  .guide-card:hover .guide-link { gap: 10px; }
  .guide-topics {
    margin-top: 28px; display: flex; flex-wrap: wrap; align-items: center;
    justify-content: center; gap: 10px 20px; font-size: 13.5px;
  }
  .guide-topics-label { font-family: var(--mono); font-size: 11px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; color: var(--faint); }
  .guide-topics a { color: var(--muted); text-decoration: none; border-bottom: 1px solid transparent; transition: color .2s, border-color .2s; }
  .guide-topics a:hover { color: var(--hero); border-color: var(--hero); }

  /* ============================================================
     功能卡片：1px 分隔矩阵
     ============================================================ */
  .bento {
    counter-reset: module;
    display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px;
    padding: 1px; border-radius: var(--r-2xl); overflow: hidden;
    background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .1);
  }
  .bcard {
    counter-increment: module;
    position: relative; overflow: hidden;
    grid-column: span 1;
    padding: 34px 30px 36px; min-height: 255px;
    background: var(--grad-panel);
    display: flex; flex-direction: column;
    transition: background .35s;
  }
  .bcard::before {
    content: "module / 0" counter(module);
    display: block; margin-bottom: 28px;
    font-family: var(--mono); font-size: 11px; letter-spacing: .08em;
    color: var(--faint);
  }
  .bcard::after {
    content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 2px;
    background: linear-gradient(90deg, var(--primary), transparent);
    transform: scaleX(0); transform-origin: left; transition: transform .35s;
  }
  .bcard:hover { background: linear-gradient(180deg, rgba(0, 208, 132, .085), rgba(255, 255, 255, .04)); }
  .bcard:hover::after { transform: scaleX(1); }
  .bcard--4, .bcard--3 { grid-column: span 1; }
  .bcard--accent { background: linear-gradient(180deg, rgba(0, 208, 132, .07), rgba(255, 255, 255, .032)); }
  .bcard-icon {
    position: absolute; right: 28px; top: 28px;
    width: 48px; height: 48px; border-radius: 14px;
    display: grid; place-items: center; margin: 0;
    background: rgba(255, 255, 255, .045); border: 1px solid rgba(255, 255, 255, .1);
    color: var(--hero);
    transition: background .3s, border-color .3s;
  }
  .bcard:hover .bcard-icon { background: rgba(0, 208, 132, .1); border-color: rgba(0, 208, 132, .28); }
  .bcard-icon svg { width: 24px; height: 24px; }
  .bcard h3 { margin-top: 34px; margin-bottom: 10px; font-size: 22px; font-weight: 700; color: #fff; letter-spacing: -.025em; }
  .bcard p { font-size: 14px; line-height: 1.9; color: rgba(226, 232, 240, .58); }

  /* 卡片内可视化：存储节点 */
  .nodes {
    margin-top: 20px; display: grid; gap: 6px; padding: 10px;
    border-radius: 14px; background: rgba(0, 0, 0, .22);
    border: 1px solid rgba(255, 255, 255, .08);
  }
  .node {
    display: flex; align-items: center; gap: 9px;
    font-size: 11.5px; font-weight: 600; color: rgba(226, 232, 240, .62);
    padding: 6px 8px; border-radius: 8px;
  }
  .node.is-active { background: rgba(0, 208, 132, .09); color: #e2e8f0; box-shadow: inset 0 0 0 1px rgba(0, 208, 132, .22); }
  .node-dot { width: 6px; height: 6px; border-radius: 50%; background: var(--hero); box-shadow: 0 0 8px rgba(var(--hero-rgb), .6); flex: none; }
  .node-dot.warn { background: var(--accent); box-shadow: none; }
  .node-dot.off { background: rgba(255, 255, 255, .25); box-shadow: none; }
  .node-name { flex: 1; }
  .node-latency { font-family: var(--mono); font-size: 10px; color: var(--faint); }
  .node-flag {
    font-family: var(--mono); font-size: 9px; font-weight: 800; letter-spacing: .06em;
    color: #b7ffe5; background: rgba(0, 208, 132, .12);
    border: 1px solid rgba(0, 208, 132, .24);
    padding: 1px 6px; border-radius: 5px;
  }

  /* 卡片内可视化：参数 */
  .compress { margin-top: 20px; display: grid; gap: 9px; }
  .cbar-row { display: flex; align-items: center; gap: 8px; font-family: var(--mono); font-size: 10.5px; color: var(--faint); }
  .cbar { height: 7px; border-radius: 4px; background: rgba(255, 255, 255, .08); flex: 1; overflow: hidden; }
  .cbar i { display: block; height: 100%; border-radius: 4px; width: var(--w); }
  .cbar i.raw { background: rgba(255, 255, 255, .18); }
  .cbar i.out { background: linear-gradient(90deg, var(--hero), rgba(var(--hero-rgb), .5)); }
  .save-badge {
    display: inline-flex; align-items: center; gap: 5px;
    margin-top: 4px; align-self: flex-start;
    font-size: 11px; font-weight: 700; color: #9fffdc;
    background: rgba(0, 208, 132, .1); border: 1px solid rgba(0, 208, 132, .24);
    padding: 3px 10px; border-radius: var(--r-full);
  }

  /* 卡片内可视化：代码 */
  .mini-code {
    margin-top: 20px; border-radius: 14px; overflow: hidden;
    background: #05070b; border: 1px solid rgba(255, 255, 255, .08);
    font-family: var(--mono); font-size: 10.5px; line-height: 1.9;
  }
  .mini-code-bar { display: flex; gap: 4px; padding: 8px 11px; border-bottom: 1px solid rgba(255, 255, 255, .07); }
  .mini-code-bar i { width: 6px; height: 6px; border-radius: 50%; background: rgba(255, 255, 255, .18); }
  .mini-code pre { padding: 12px 14px; overflow: hidden; color: rgba(226, 232, 240, .72); }
  .mini-code .k { color: #a5f3fc; }
  .mini-code .s { color: #9fffdc; }
  .mini-code .c { color: rgba(226, 232, 240, .32); }
  .mini-code .f { color: #7dd3fc; }
  .mini-code .p { color: rgba(226, 232, 240, .5); }

  /* 卡片内可视化：域名标签 */
  .domain-stack { margin-top: 20px; display: grid; gap: 8px; }
  .domain-chip {
    display: flex; align-items: center; gap: 9px;
    padding: 9px 12px; border-radius: 10px;
    background: rgba(255, 255, 255, .04);
    border: 1px solid rgba(255, 255, 255, .08);
    font-family: var(--mono); font-size: 11px; color: rgba(226, 232, 240, .72);
  }
  .domain-chip svg { width: 13px; height: 13px; color: var(--hero); flex: none; }
  .domain-chip span { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .domain-chip b { font-family: var(--font); font-size: 9px; font-weight: 800; letter-spacing: .05em; color: var(--faint); }

  /* 卡片内可视化：防护标签 */
  .guard-tags { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 18px; }
  .guard-tags span {
    font-family: var(--mono); font-size: 10.5px; font-weight: 600; letter-spacing: .04em;
    color: #aefedf; padding: 5px 9px; border-radius: 8px;
    background: rgba(0, 208, 132, .075); border: 1px solid rgba(0, 208, 132, .16);
  }

  /* ============================================================
     三步接入
     ============================================================ */
  .steps {
    display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px;
    padding: 1px; border-radius: 26px; overflow: hidden;
    background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .1);
  }
  .step {
    padding: 34px 28px;
    background: var(--grad-panel);
    transition: background .3s;
  }
  .step:hover { background: rgba(0, 208, 132, .075); }
  .step::after { display: none; }
  .step-num {
    display: inline-block; padding: 4px 10px; margin-bottom: 20px;
    font-family: var(--mono); font-size: 11px; font-weight: 700; letter-spacing: .08em;
    color: #b7ffe5; background: rgba(0, 208, 132, .1);
    border: 1px solid rgba(0, 208, 132, .28); border-radius: var(--r-full);
  }
  .step h3 { font-size: 18px; color: #fff; margin-bottom: 10px; letter-spacing: -.02em; }
  .step p { font-size: 14px; line-height: 1.85; color: rgba(226, 232, 240, .56); }
  .step-code {
    margin-top: 18px; display: inline-flex; align-items: center; gap: 7px;
    font-family: var(--mono); font-size: 11px; color: rgba(226, 232, 240, .72);
    background: rgba(255, 255, 255, .045); border: 1px solid rgba(255, 255, 255, .08);
    padding: 6px 11px; border-radius: var(--r-full);
  }
  .step-code i { width: 6px; height: 6px; border-radius: 50%; background: var(--hero); box-shadow: 0 0 8px rgba(var(--hero-rgb), .6); }

  /* ============================================================
     API 区
     ============================================================ */
  .api-wrap { display: grid; grid-template-columns: .92fr 1.08fr; gap: 60px; align-items: center; }
  .api-copy h2 { font-size: clamp(1.9rem, 3.2vw, 2.6rem); letter-spacing: -.045em; margin-bottom: 16px; }
  .api-copy > p { font-size: 16px; line-height: 1.9; margin-bottom: 26px; color: var(--body); }
  .api-list { display: grid; gap: 16px; margin-bottom: 30px; }
  .api-list li { display: flex; gap: 12px; align-items: flex-start; }
  .api-list .tick {
    width: 24px; height: 24px; border-radius: 50%; flex: none; margin-top: 1px;
    display: grid; place-items: center;
    background: rgba(0, 208, 132, .1); color: #b7ffe5;
    border: 1px solid rgba(0, 208, 132, .24);
  }
  .api-list .tick svg { width: 12px; height: 12px; }
  .api-list strong { display: block; font-size: 14.5px; font-weight: 700; color: #fff; margin-bottom: 2px; }
  .api-list span { font-size: 13.5px; color: rgba(226, 232, 240, .62); line-height: 1.7; }
  .api-list code { font-size: .92em; background: rgba(255, 255, 255, .06); padding: 1px 6px; border-radius: 5px; color: #b7ffe5; }
  .api-clients { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 12.5px; color: var(--faint); }

  .codebox {
    border-radius: 24px; overflow: hidden;
    background: #05070b; border: 1px solid rgba(255, 255, 255, .1);
    box-shadow: 0 32px 90px rgba(0, 0, 0, .36);
  }
  .codebox-head {
    display: flex; align-items: center; gap: 6px;
    padding: 10px 14px; background: rgba(255, 255, 255, .035);
    border-bottom: 1px solid rgba(255, 255, 255, .08);
  }
  .tabs { display: flex; gap: 4px; }
  .tab {
    padding: 6px 13px; border-radius: var(--r-full);
    font-family: var(--mono); font-size: 11px; font-weight: 600;
    color: rgba(226, 232, 240, .5); transition: color .2s, background-color .2s;
  }
  .tab:hover { color: #e2e8f0; background: rgba(255, 255, 255, .06); }
  .tab[aria-selected="true"] { color: #b7ffe5; background: rgba(0, 208, 132, .12); }
  .copy-btn {
    margin-left: auto; display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 11px; border-radius: var(--r-full);
    font-size: 10.5px; font-weight: 600;
    color: rgba(226, 232, 240, .5); border: 1px solid rgba(255, 255, 255, .1);
    transition: all .2s;
  }
  .copy-btn:hover { color: #fff; border-color: rgba(255, 255, 255, .22); background: rgba(255, 255, 255, .06); }
  .copy-btn svg { width: 11px; height: 11px; }
  .code-body { position: relative; }
  .code-panel { display: none; padding: 20px 22px 24px; overflow-x: auto; }
  .code-panel.is-active { display: block; }
  .code-panel pre { font-family: var(--mono); font-size: 12px; line-height: 1.95; color: rgba(226, 232, 240, .78); }
  .code-panel .k { color: #a5f3fc; }
  .code-panel .s { color: #9fffdc; }
  .code-panel .c { color: rgba(226, 232, 240, .32); font-style: italic; }
  .code-panel .f { color: #7dd3fc; }
  .code-panel .n { color: #ffd89a; }
  .code-panel .p { color: rgba(226, 232, 240, .5); }
  .code-panel .v { color: #e2e8f0; }

  /* ============================================================
     图片流
     ============================================================ */
  .flow { overflow: hidden; }
  .flow-rows { display: grid; gap: 18px; margin-top: 12px; }
  .flow-row {
    overflow: hidden;
    mask-image: linear-gradient(90deg, transparent, #000 8%, #000 92%, transparent);
    -webkit-mask-image: linear-gradient(90deg, transparent, #000 8%, #000 92%, transparent);
  }
  .flow-track { display: flex; width: max-content; gap: 18px; animation: slideFlow 48s linear infinite; }
  .flow-row--rev .flow-track { animation-direction: reverse; animation-duration: 58s; }
  .flow-row:hover .flow-track { animation-play-state: paused; }
  @keyframes slideFlow { to { transform: translateX(calc(-50% - 9px)); } }
  .shot {
    position: relative; width: 240px; height: 160px; flex: none;
    border-radius: 18px; overflow: hidden;
    border: 1px solid rgba(255, 255, 255, .1);
    transition: transform .35s var(--ease), box-shadow .35s var(--ease);
  }
  .shot:hover { transform: scale(1.04); box-shadow: 0 22px 50px rgba(0, 0, 0, .5); border-color: rgba(var(--hero-rgb), .3); }
  .shot::before { content: ""; position: absolute; inset: 0; background-image: var(--img); }
  .shot::after {
    content: ""; position: absolute; inset: 0;
    background: linear-gradient(180deg, transparent 42%, rgba(5, 7, 11, .85) 100%);
  }
  .shot-info {
    position: absolute; left: 12px; right: 12px; bottom: 10px; z-index: 1;
    display: flex; align-items: center; justify-content: space-between; gap: 8px;
  }
  .shot-name {
    font-family: var(--mono); font-size: 10.5px; color: rgba(255, 255, 255, .95);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 500;
  }
  .shot-tag {
    font-family: var(--mono); font-size: 9px; font-weight: 800; letter-spacing: .05em;
    color: #03110c; background: var(--hero);
    padding: 2px 7px; border-radius: 5px; flex: none;
  }
  .flow-note { text-align: center; font-size: 13.5px; color: var(--faint); margin-top: 38px; }
  .flow-note b { color: rgba(226, 232, 240, .72); font-weight: 650; }

  /* 抽象图渐变 */
  .g1 { --img: radial-gradient(circle at 22% 18%, #FDE68A, transparent 55%), radial-gradient(circle at 78% 72%, #FB7185, transparent 58%), linear-gradient(135deg, #6366F1, #0EA5E9); }
  .g2 { --img: radial-gradient(circle at 70% 22%, #A7F3D0, transparent 55%), radial-gradient(circle at 24% 82%, #38BDF8, transparent 52%), linear-gradient(160deg, #064E3B, #065F46); }
  .g3 { --img: radial-gradient(circle at 30% 74%, #FDBA74, transparent 52%), radial-gradient(circle at 80% 26%, #F472B6, transparent 56%), linear-gradient(135deg, #4C1D95, #1E1B4B); }
  .g4 { --img: radial-gradient(circle at 26% 24%, #BFDBFE, transparent 52%), radial-gradient(circle at 74% 78%, #C4B5FD, transparent 56%), linear-gradient(135deg, #1E3A8A, #312E81); }
  .g5 { --img: radial-gradient(circle at 68% 30%, #FEF08A, transparent 50%), radial-gradient(circle at 22% 80%, #F97316, transparent 54%), linear-gradient(150deg, #7F1D1D, #B45309); }
  .g6 { --img: radial-gradient(circle at 32% 30%, #99F6E4, transparent 55%), radial-gradient(circle at 76% 74%, #6EE7B7, transparent 52%), linear-gradient(140deg, #0F766E, #134E4A); }
  .g7 { --img: radial-gradient(circle at 74% 24%, #DDD6FE, transparent 54%), radial-gradient(circle at 20% 76%, #F9A8D4, transparent 52%), linear-gradient(135deg, #312E81, #701A75); }
  .g8 { --img: radial-gradient(circle at 24% 30%, #FECDD3, transparent 52%), radial-gradient(circle at 72% 72%, #FDA4AF, transparent 56%), linear-gradient(130deg, #881337, #4C0519); }
  .g9 { --img: radial-gradient(circle at 64% 26%, #BAE6FD, transparent 54%), radial-gradient(circle at 26% 74%, #93C5FD, transparent 52%), linear-gradient(135deg, #1D4ED8, #172554); }
  .g10 { --img: radial-gradient(circle at 30% 26%, #FEF3C7, transparent 55%), radial-gradient(circle at 76% 76%, #D9F99D, transparent 50%), linear-gradient(135deg, #3F6212, #14532D); }
  .g11 { --img: radial-gradient(circle at 70% 30%, #E9D5FF, transparent 54%), radial-gradient(circle at 28% 78%, #A78BFA, transparent 54%), linear-gradient(150deg, #4C1D95, #1E3A8A); }
  .g12 { --img: radial-gradient(circle at 26% 26%, #FBCFE8, transparent 52%), radial-gradient(circle at 74% 74%, #FDBA74, transparent 52%), linear-gradient(135deg, #9D174D, #7C2D12); }

  /* ============================================================
     套餐
     ============================================================ */
  .price-grid {
    display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px;
    padding: 1px; border-radius: 30px;
    background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .1);
    align-items: stretch;
  }
  .price-grid--two { grid-template-columns: repeat(2, minmax(0, 1fr)); max-width: none; margin: 0; justify-content: stretch; }
  .plan {
    position: relative; padding: 38px 34px; overflow: hidden;
    background: linear-gradient(180deg, rgba(255, 255, 255, .055), rgba(255, 255, 255, .032));
    color: #fff; transition: background .3s, box-shadow .3s;
  }
  .plan::before {
    content: ""; position: absolute; inset: 0; opacity: 0; transition: opacity .35s; pointer-events: none;
    background: radial-gradient(circle at 20% 0%, rgba(0, 208, 132, .1), transparent 42%);
  }
  .plan:hover::before { opacity: 1; }
  .plan--pro {
    background: linear-gradient(180deg, rgba(0, 208, 132, .16), rgba(255, 255, 255, .045));
    border: 1px solid rgba(0, 208, 132, .34);
    box-shadow: 0 0 0 1px rgba(0, 208, 132, .18), 0 28px 90px rgba(0, 208, 132, .1);
  }
  .plan--pro h3, .plan--pro .plan-price { color: #fff; }
  .plan--pro .plan-desc, .plan--pro .plan-features li { color: rgba(226, 232, 240, .68); }
  .plan--pro .plan-features li svg { color: #9fffdc; }
  .plan-badge {
    position: static; display: inline-flex; align-items: center; gap: 4px;
    margin-bottom: 14px; padding: 5px 10px; border-radius: var(--r-full);
    background: rgba(0, 208, 132, .14); border: 1px solid rgba(0, 208, 132, .3);
    color: #b7ffe5; font-size: 11px; font-weight: 700; letter-spacing: .04em;
    box-shadow: none;
  }
  .plan-name { font-family: var(--mono); font-size: 12px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #b7ffe5; margin-bottom: 10px; }
  .plan h3 { font-size: 24px; color: #fff; margin-bottom: 6px; letter-spacing: -.03em; }
  .plan-desc { font-size: 13.5px; color: rgba(226, 232, 240, .55); margin-bottom: 22px; min-height: 20px; }
  .plan-price { display: flex; align-items: baseline; gap: 5px; margin-bottom: 4px; padding: 22px 0; border-top: 1px solid rgba(255, 255, 255, .08); border-bottom: 1px solid rgba(255, 255, 255, .08); }
  .plan-price b { font-family: var(--mono); font-size: 44px; font-weight: 800; letter-spacing: -.06em; line-height: 1; color: #fff; }
  .plan-price span { font-size: 13px; color: rgba(226, 232, 240, .48); font-weight: 500; }
  .plan--pro .plan-price span { color: rgba(226, 232, 240, .6); }
  .plan-year { font-size: 12px; color: var(--faint); margin: 12px 0 22px; }
  .plan .btn { width: 100%; margin-bottom: 24px; }
  .plan--pro .btn--white { background: var(--hero); color: #03110c; }
  .plan-features { display: grid; gap: 11px; padding-top: 22px; border-top: 1px solid rgba(255, 255, 255, .08); }
  .plan--pro .plan-features { border-top-color: rgba(255, 255, 255, .12); }
  .plan-features li { display: flex; gap: 9px; align-items: flex-start; font-size: 13px; color: rgba(226, 232, 240, .66); line-height: 1.7; }
  .plan-features svg { width: 14px; height: 14px; flex: none; margin-top: 2px; color: var(--hero); }
  .plan-features .off { color: rgba(226, 232, 240, .3); opacity: 1; }
  .plan-features .off svg { color: rgba(255, 255, 255, .2); }

  /* ============================================================
     FAQ
     ============================================================ */
  .faq-wrap { display: grid; grid-template-columns: .74fr 1.26fr; gap: 56px; align-items: start; }
  .faq-list { display: grid; gap: 12px; }
  .faq-item {
    background: rgba(255, 255, 255, .035);
    border: 1px solid rgba(255, 255, 255, .08);
    border-radius: var(--r-lg); overflow: hidden;
    transition: border-color .3s, background .3s;
  }
  .faq-item:hover { background: rgba(255, 255, 255, .05); }
  .faq-item[open] { border-color: rgba(0, 208, 132, .3); background: rgba(0, 208, 132, .045); }
  .faq-q {
    width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 20px;
    padding: 21px 22px; text-align: left;
    font-size: 15px; font-weight: 650; color: #fff; letter-spacing: -.01em;
    transition: color .16s;
  }
  .faq-q:hover { color: var(--hero); }
  .faq-q .ico {
    position: relative; width: 22px; height: 22px; flex: none;
    border-radius: 50%; border: 1px solid rgba(255, 255, 255, .14);
    background: rgba(255, 255, 255, .04);
    transition: transform .3s var(--ease), border-color .2s, background-color .2s;
  }
  .faq-q .ico::before, .faq-q .ico::after {
    content: ""; position: absolute; top: 50%; left: 50%;
    background: rgba(226, 232, 240, .6);
    transform: translate(-50%, -50%); transition: background-color .2s, opacity .2s;
  }
  .faq-q .ico::before { width: 9px; height: 1.4px; }
  .faq-q .ico::after { width: 1.4px; height: 9px; }
  .faq-item[open] .faq-q .ico { transform: rotate(90deg); background: rgba(0, 208, 132, .16); border-color: rgba(0, 208, 132, .4); }
  .faq-item[open] .faq-q .ico::before, .faq-item[open] .faq-q .ico::after { background: var(--hero); }
  .faq-item[open] .faq-q .ico::after { opacity: 0; }
  .faq-a { padding: 0 22px 22px; }
  .faq-a p { font-size: 14px; line-height: 1.9; color: rgba(226, 232, 240, .62); }
  summary::-webkit-details-marker { display: none; }
  summary { list-style: none; }

  /* ============================================================
     CTA
     ============================================================ */
  .cta-band { padding: 0 0 120px; background: var(--section); border-top: 1px solid var(--line); }
  .cta-inner {
    position: relative; overflow: hidden; border-radius: 30px;
    padding: 72px 64px;
    background:
      radial-gradient(circle at 12% 0%, rgba(0, 208, 132, .22), transparent 40%),
      radial-gradient(circle at 88% 90%, rgba(8, 183, 255, .14), transparent 42%),
      linear-gradient(135deg, #07111f, #05070b);
    border: 1px solid rgba(0, 208, 132, .22);
    box-shadow: 0 40px 100px rgba(0, 0, 0, .4);
  }
  .cta-inner::before {
    content: ""; position: absolute; inset: 0; pointer-events: none;
    background-image:
      linear-gradient(rgba(255, 255, 255, .03) 1px, transparent 1px),
      linear-gradient(90deg, rgba(255, 255, 255, .03) 1px, transparent 1px);
    background-size: 60px 60px;
    mask-image: linear-gradient(to bottom, rgba(0, 0, 0, .7), transparent 80%);
    -webkit-mask-image: linear-gradient(to bottom, rgba(0, 0, 0, .7), transparent 80%);
  }
  .cta-content { position: relative; z-index: 1; max-width: 580px; }
  .cta-content .eyebrow { background: rgba(0, 208, 132, .1); border-color: rgba(0, 208, 132, .28); color: #b7ffe5; }
  .cta-content h2 { font-size: clamp(1.9rem, 3.4vw, 2.6rem); color: #fff; margin-bottom: 14px; letter-spacing: -.045em; }
  .cta-content p { font-size: 16px; line-height: 1.9; color: var(--body); margin-bottom: 30px; }
  .cta-actions { display: flex; flex-wrap: wrap; gap: 14px; }
  .cta-meta { display: flex; gap: 22px; flex-wrap: wrap; margin-top: 26px; font-size: 12.5px; color: var(--muted); }
  .cta-meta span { display: inline-flex; align-items: center; gap: 6px; }
  .cta-meta svg { width: 13px; height: 13px; color: var(--hero); }

  /* ============================================================
     Footer
     ============================================================ */
  .footer {
    position: relative; overflow: hidden;
    background:
      radial-gradient(circle at 20% 0%, rgba(0, 208, 132, .1), transparent 34%),
      radial-gradient(circle at 88% 45%, rgba(8, 183, 255, .07), transparent 32%),
      linear-gradient(180deg, #05070b 0%, #030509 100%);
    color: rgba(226, 232, 240, .52);
    padding: 72px 0 0;
  }
  .footer::before {
    content: ""; position: absolute; left: 18px; right: 18px; top: 0; height: 1px;
    background: linear-gradient(90deg, transparent, rgba(0, 208, 132, .56), transparent);
  }
  .footer-top { display: grid; grid-template-columns: 1.6fr repeat(4, 1fr); gap: 40px; padding-bottom: 56px; }
  .footer-brand .logo-mark { background: rgba(0, 208, 132, .12); border-color: rgba(0, 208, 132, .3); }
  .footer-brand .logo-text { color: #fff; }
  .footer-brand .logo-text em { color: #b7ffe5; }
  .footer-brand p { font-size: 13.5px; line-height: 1.85; color: rgba(226, 232, 240, .46); margin: 18px 0 20px; max-width: 300px; }
  .footer-status {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 6px 13px; border-radius: var(--r-full);
    background: rgba(0, 208, 132, .09); border: 1px solid rgba(0, 208, 132, .24);
    font-family: var(--mono); font-size: 11px; font-weight: 600; color: #9fffdc;
  }
  .footer-status i { width: 6px; height: 6px; border-radius: 50%; background: var(--hero); box-shadow: 0 0 12px rgba(var(--hero-rgb), .72); }
  .footer-col h4 {
    font-family: var(--mono); font-size: 11px; font-weight: 800; letter-spacing: .12em;
    text-transform: uppercase; color: #fff; margin-bottom: 18px;
  }
  .footer-col ul { display: grid; gap: 12px; }
  .footer-col a, .footer-col span { font-size: 13.5px; color: rgba(226, 232, 240, .5); transition: color .16s; }
  .footer-col a:hover { color: var(--hero); }
  .footer-bottom {
    border-top: 1px solid rgba(255, 255, 255, .08);
    padding: 22px 0 26px; display: flex; justify-content: space-between;
    align-items: center; gap: 16px; flex-wrap: wrap;
    font-size: 12.5px; color: rgba(226, 232, 240, .38);
  }
  .footer-bottom-links { display: flex; gap: 22px; flex-wrap: wrap; }
  .footer-bottom a:hover { color: rgba(226, 232, 240, .8); }

  /* 复制提示 */
  .toast {
    position: fixed; left: 50%; bottom: 34px; z-index: 200;
    display: inline-flex; align-items: center; gap: 8px;
    padding: 11px 18px; border-radius: var(--r-full);
    background: rgba(7, 17, 31, .96); color: #fff; font-size: 13px; font-weight: 600;
    border: 1px solid rgba(0, 208, 132, .3);
    box-shadow: 0 20px 50px rgba(0, 0, 0, .55);
    opacity: 0; transform: translate(-50%, 12px); pointer-events: none;
    transition: opacity .25s var(--ease), transform .25s var(--ease);
  }
  .toast.is-on { opacity: 1; transform: translate(-50%, 0); }
  .toast svg { width: 14px; height: 14px; color: var(--hero); }

  /* ============================================================
     Responsive
     ============================================================ */
  @media (max-width: 1120px) {
    .hero .container { column-gap: 44px; }
    .nav-links a { padding: 8px 10px; font-size: 13px; }
    .footer-top { grid-template-columns: 1.4fr repeat(2, 1fr); row-gap: 36px; }
  }
  @media (max-width: 1024px) {
    .sec-head { grid-template-columns: 1fr; gap: 18px; align-items: start; }
    .sec-head p { grid-column: 1; max-width: 680px; }
    .bento, .steps, .guide-grid, .price-grid, .stats-grid { grid-template-columns: repeat(2, 1fr); }
    .bcard, .bcard--4, .bcard--3 { grid-column: span 1; }
    .stats-grid .stat:last-child { grid-column: span 2; }
    .price-grid--two { grid-template-columns: repeat(2, 1fr); }
  }
  @media (max-width: 960px) {
    .section { padding: 88px 0; }
    .nav { padding: 10px 16px; }
    .nav-links { display: none; }
    .nav-login { display: none; }
    .nav-toggle { display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .nav-actions .btn--primary { display: none; }
    .hero { min-height: auto; }
    .hero .container { grid-template-columns: 1fr; row-gap: 56px; padding: 128px 24px 80px; }
    .hero-sub { max-width: 100%; }
    .hero-visual { max-width: 540px; margin: 0 auto; width: 100%; }
    .api-wrap { grid-template-columns: 1fr; gap: 36px; }
    .faq-wrap { grid-template-columns: 1fr; gap: 28px; }
    .cta-inner { padding: 52px 36px; }
    .footer-top { grid-template-columns: 1fr 1fr; }
    .footer-brand { grid-column: span 2; }
  }
  @media (max-width: 640px) {
    .section { padding: 68px 0; }
    .container { padding: 0 18px; }
    .sec-head { margin-bottom: 38px; }
    .sec-head h2 { font-size: 32px; letter-spacing: -.045em; }
    .sec-head p { font-size: 15px; }
    .hero .container { padding: 112px 18px 64px; }
    .hero h1 { font-size: clamp(2rem, 9vw, 2.6rem); }
    .hero-sub { font-size: 15px; }
    .hero-cta .btn { flex: 1 1 100%; }
    .float-a { top: -14px; left: 0; }
    .float-b { bottom: -16px; right: 0; }
    .console-url { display: none; }
    .console-metrics { grid-template-columns: 1fr; }
    .console-event { grid-template-columns: 38px minmax(0, 1fr); }
    .bento, .steps, .guide-grid, .price-grid, .stats-grid { grid-template-columns: 1fr; }
    .bcard, .bcard--4, .bcard--3 { grid-column: span 1; }
    .stats-grid .stat:last-child { grid-column: span 1; }
    .stat { padding: 24px 22px; }
    .guide-topics { justify-content: flex-start; }
    .plan { padding: 30px 24px; }
    .plan-price b { font-size: 38px; }
    .cta-band { padding-bottom: 72px; }
    .cta-inner { padding: 42px 24px; border-radius: 24px; }
    .footer { padding-top: 56px; }
    .footer-top { grid-template-columns: 1fr; gap: 32px; }
    .footer-brand { grid-column: span 1; }
    .footer-bottom { flex-direction: column; align-items: flex-start; }
    .faq-a { padding-right: 18px; }
    .shot { width: 190px; height: 128px; }
    .code-panel { padding: 16px 14px 18px; }
    .code-panel pre { font-size: 11px; }
    .terminal-strip { margin: 0 14px 14px; }
  }

  /* 减少动效 */
  @media (prefers-reduced-motion: reduce) {
    html { scroll-behavior: auto; }
    *, *::before, *::after {
      animation-duration: .001ms !important;
      animation-iteration-count: 1 !important;
      transition-duration: .001ms !important;
    }
    .reveal { opacity: 1; transform: none; }
    .marquee-track, .flow-track { animation: none; }
  }
</style>
</head>
<body>

<!-- ============ 导航 ============ -->
<header class="nav" id="nav">
  <div class="nav-inner">
    <a href="./" class="logo" aria-label="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?> 首页">
      <span class="logo-mark">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M4 15.5l8-10 8 10"/><circle cx="12" cy="18" r="2.1" fill="#fff" stroke="none"/>
        </svg>
      </span>
      <span class="logo-text"><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span>
    </a>

    <nav class="nav-links" aria-label="主导航">
      <a href="#features">产品功能</a>
      <a href="#providers">图床接口</a>
      <a href="#api">开发接入</a>
      <a href="<?php echo $guideUrl;?>">使用指南</a>
      <a href="#pricing">套餐配额</a>
      <a href="#faq">常见问题</a>
    </nav>

    <div class="nav-actions">
      <?php if($isUser): ?>
      <a href="<?php echo $userCenterUrl;?>" class="btn btn--primary">进入个人中心
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
      <?php elseif($isAdmin): ?>
      <a href="<?php echo $loginUrl;?>" class="nav-login">用户登录</a>
      <?php else: ?>
      <a href="<?php echo $loginUrl;?>" class="nav-login">登录</a>
      <a href="<?php echo $regEnabled ? $registerUrl : $loginUrl;?>" class="btn btn--primary"><?php echo $regEnabled ? '免费注册' : '登录使用';?>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
      <?php endif; ?>
      <button class="nav-toggle" id="navToggle" aria-expanded="false" aria-controls="navMobile" aria-label="展开菜单">
        <span></span><span></span><span></span>
      </button>
    </div>
  </div>

  <div class="nav-mobile" id="navMobile">
    <a href="#features">产品功能</a>
    <a href="#providers">图床接口</a>
    <a href="#api">开发接入</a>
    <a href="<?php echo $guideUrl;?>">使用指南</a>
    <a href="#pricing">套餐配额</a>
    <a href="#faq">常见问题</a>
    <?php if($isUser): ?>
    <a href="<?php echo $userCenterUrl;?>">个人中心</a>
    <?php elseif($isAdmin): ?>
    <a href="<?php echo $loginUrl;?>">用户登录</a>
    <?php else: ?>
    <a href="<?php echo $loginUrl;?>">登录</a>
    <?php endif; ?>
    <a href="<?php echo $primaryCtaUrl;?>" class="btn btn--primary"><?php echo htmlspecialchars($primaryCtaText, ENT_QUOTES, 'UTF-8');?></a>
  </div>
</header>

<main>

<!-- ============ Hero ============ -->
<section class="hero">
  <span class="hero-glow hero-glow-1" aria-hidden="true"></span>
  <span class="hero-glow hero-glow-2" aria-hidden="true"></span>
  <div class="container hero-inner">
    <div class="hero-text">
      <div class="hero-badge">
        <span class="live-dot"></span>
        <span class="tag">v<?php echo htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8');?></span>
        多图床聚合上传已上线
      </div>

      <h1>一个地址<br><span class="grad-text">聚合所有图床</span></h1>

      <p class="hero-sub">
        把 <?php echo (int)$apiCount;?> 个内置图床接口（含本地上传）与自定义 S3 存储，
        收进一个账号、一个上传入口。网页上传、用户中心与 API 密钥上传都使用同一套套餐与图片记录。
      </p>

      <div class="hero-cta">
        <a href="<?php echo $primaryCtaUrl;?>" class="btn btn--primary btn--lg"><?php echo htmlspecialchars($primaryCtaText, ENT_QUOTES, 'UTF-8');?>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>
        <a href="<?php echo $apiDocUrl;?>" class="btn btn--ghost btn--lg">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l-6-6 6-6M15 6l6 6-6 6"/></svg>
          查看 API 文档
        </a>
      </div>

      <div class="hero-note">
        <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg><?php echo (int)$apiCount;?> 个内置接口</span>
        <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>默认套餐 <?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></span>
        <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>API 密钥接入</span>
      </div>
    </div>

    <!-- 上传控制台示意 -->
    <div class="hero-visual">
      <span class="tech-orbit" aria-hidden="true"></span>
      <div class="float-card float-a">
        <span class="live"></span> 已内置 <?php echo (int)$apiCount;?> 个接口
      </div>
      <div class="float-card float-b">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2L3 14h8l-1 8 10-12h-8l1-8z"/></svg>
        密钥 / 会话隔离
      </div>

      <div class="console" aria-hidden="true">
        <div class="console-head">
          <div class="dots"><i></i><i></i><i></i></div>
          <div class="console-url"><?php echo htmlspecialchars(parse_url($apiBase, PHP_URL_HOST) ?: 'localhost', ENT_QUOTES, 'UTF-8');?>/user/</div>
          <span class="console-badge">运行中</span>
          <div class="console-secure">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
            SSL
          </div>
        </div>

        <div class="console-metrics" aria-hidden="true">
          <div class="console-metric">
            <span>接口</span>
            <strong><?php echo (int)$apiCount;?></strong>
            <em>内置图床</em>
          </div>
          <div class="console-metric">
            <span>配额</span>
            <strong><?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></strong>
            <em>默认套餐</em>
          </div>
          <div class="console-metric">
            <span>密钥</span>
            <strong>Bearer</strong>
            <em>API 上传</em>
          </div>
        </div>

        <div class="dropzone">
          <div class="dz-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
          </div>
          <p class="dz-title">拖拽图片到这里</p>
          <p class="dz-sub">或 <kbd>Ctrl</kbd> + <kbd>V</kbd> 粘贴 · JPG / PNG / GIF / WebP</p>
        </div>

        <div class="filelist">
          <div class="file">
            <div class="file-thumb g1"></div>
            <div>
              <div class="file-name">mountain-sunrise.jpg</div>
              <div class="bar"><span style="--w:100%; animation-delay:.1s"></span></div>
            </div>
            <div class="file-state">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
              已上传
            </div>
          </div>

          <div class="file">
            <div class="file-thumb g3"></div>
            <div>
              <div class="file-name">studio-portrait.png</div>
              <div class="bar"><span style="--w:100%; animation-delay:.28s"></span></div>
            </div>
            <div class="file-state">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
              已上传
            </div>
          </div>

          <div class="file">
            <div class="file-thumb g6"></div>
            <div>
              <div class="file-name">product-shot-04.webp</div>
              <div class="bar"><span style="--w:68%; animation-delay:.46s"></span></div>
            </div>
            <div class="file-state is-syncing">
              <span class="spin"></span>
              调度中
            </div>
          </div>
        </div>

        <div class="console-foot">
          <span class="chip">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 4v5c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V7l7-4z"/></svg>
            目标接口 · 按套餐可用
          </span>
          <span class="chip chip--ok">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
            3 / 3 完成
          </span>
        </div>
        <div class="terminal-strip">
          <span>$ picnest upload --api=local</span><br>
          <span>返回: <em>直链 / 文件名 / 大小 / 接口类型</em></span>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ============ 存储源 ============ -->
<section class="providers" id="providers">
  <?php
  // 展示系统实际内置接口中的代表性名称 + 本地/S3 两类存储
  $providerNames = ['本地上传', 'PICUI图床', 'DBIMG图床', '闪电图床', 'tuchuang图床', 'LINK图床', '帧屿图床', '8upload图床', '自建图床', '360图床', '七牛云', 'PlcGO图床', 'ImgURL图床', 'You图床', 'uploads图床', '500图床', 'z2m图床', '嘿咯图床', 'PostImage', 'Remit图床', 'Telegraph图床', 'PHOTO图床', 'IMGLOC图床', '极速图床', '有图床', 'S3 兼容存储', '自定义 S3'];
  ?>
  <p class="providers-label">已内置 <?php echo (int)$apiCount;?> 个图床接口，覆盖本地上传、第三方图床与 S3 兼容存储</p>
  <div class="marquee" aria-label="支持的图床接口">
    <div class="marquee-track">
      <?php for($set = 0; $set < 2; $set++): ?>
      <div class="prov-set"<?php echo $set === 1 ? ' aria-hidden="true"' : '';?>>
        <?php foreach($providerNames as $providerName): ?>
        <span class="prov"><i></i><?php echo htmlspecialchars($providerName, ENT_QUOTES, 'UTF-8');?></span>
        <?php endforeach; ?>
      </div>
      <?php endfor; ?>
    </div>
  </div>
</section>

<!-- ============ 真实数据信任栏 ============ -->
<section class="stats" aria-label="平台实时数据">
  <div class="container">
    <div class="stats-grid reveal">
      <div class="stat">
        <div class="stat-num"><span data-count="<?php echo (int)$totalUsers;?>" data-decimals="0"><?php echo (int)$totalUsers;?></span><em>位</em></div>
        <div class="stat-label">注册用户</div>
      </div>
      <div class="stat">
        <div class="stat-num"><span data-count="<?php echo (int)$totalImages;?>" data-decimals="0"><?php echo (int)$totalImages;?></span><em>张</em></div>
        <div class="stat-label">已托管图片</div>
      </div>
      <div class="stat">
        <div class="stat-num"><span><?php echo htmlspecialchars($totalStorageText, ENT_QUOTES, 'UTF-8');?></span></div>
        <div class="stat-label">累计存储用量</div>
      </div>
      <div class="stat">
        <div class="stat-num"><span data-count="<?php echo (int)$apiCount;?>" data-decimals="0"><?php echo (int)$apiCount;?></span><em>个</em></div>
        <div class="stat-label">内置图床接口</div>
      </div>
      <div class="stat">
        <div class="stat-num"><span><?php echo htmlspecialchars($runTimeText, ENT_QUOTES, 'UTF-8');?></span></div>
        <div class="stat-label">稳定运行</div>
      </div>
    </div>
  </div>
</section>

<!-- ============ 功能 Bento ============ -->
<section class="section" id="features">
  <div class="container">
    <div class="sec-head reveal">
      <div class="eyebrow">核心能力</div>
      <h2>从上传到管理，一套账号就够了</h2>
      <p>不需要在多个图床服务之间来回切换。接口、图片记录、套餐配额与 API 密钥都在同一套系统里。</p>
    </div>

    <div class="bento">
      <!-- 多图床聚合 -->
      <article class="bcard bcard--4 reveal">
        <div class="bcard-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M18.4 5.6l-2.1 2.1M7.7 16.3l-2.1 2.1"/></svg>
        </div>
        <h3>多图床聚合</h3>
        <p>内置 <?php echo (int)$apiCount;?> 个图床接口，并支持添加自定义 S3 存储。管理员可启停接口、设置默认接口，并按套餐分组授权可用范围。</p>
        <div class="nodes">
          <div class="node is-active">
            <span class="node-dot"></span>
            <span class="node-name">本地上传</span>
            <span class="node-latency">可用</span>
            <span class="node-flag">默认</span>
          </div>
          <div class="node">
            <span class="node-dot"></span>
            <span class="node-name">自建图床 / 360 图床</span>
            <span class="node-latency">可用</span>
          </div>
          <div class="node">
            <span class="node-dot"></span>
            <span class="node-name">第三方公共图床</span>
            <span class="node-latency">按套餐</span>
          </div>
          <div class="node">
            <span class="node-dot"></span>
            <span class="node-name">自定义 S3 存储</span>
            <span class="node-latency">按配置</span>
          </div>
        </div>
      </article>

      <!-- 网页上传 -->
      <article class="bcard reveal">
        <div class="bcard-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2L3 14h8l-1 8 10-12h-8l1-8z"/></svg>
        </div>
        <h3>网页与用户中心上传</h3>
        <p>拖拽、粘贴或选择文件即可上传，登录后自动记录到用户中心；支持 JPG / PNG / GIF / WebP / BMP，具体上限以所选接口为准。</p>
        <div class="compress">
          <div class="cbar-row"><span style="width:60px;color:var(--ink);font-weight:700">网页上传</span><span>拖拽 / 粘贴 / 选择</span></div>
          <div class="cbar-row"><span style="width:60px">API 上传</span><span>Bearer 密钥鉴权</span></div>
        </div>
      </article>

      <!-- 图片管理 -->
      <article class="bcard reveal">
        <div class="bcard-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20V10M10 20V4M16 20v-7M22 20V8"/></svg>
        </div>
        <h3>图片与套餐管理</h3>
        <p>用户中心统一查看上传历史、复制链接、删除图片，并管理套餐配额、兑换码与 API 密钥。</p>
        <div class="compress">
          <div class="cbar-row"><span style="width:60px">默认配额</span><span><?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></span></div>
          <div class="cbar-row"><span style="width:60px">用量统计</span><span>用户中心实时查看</span></div>
          <span class="save-badge">套餐可升级</span>
        </div>
      </article>

      <!-- 开放 API -->
      <article class="bcard bcard--4 reveal">
        <div class="bcard-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/></svg>
        </div>
        <h3>开放 API 上传</h3>
        <p>一套 Bearer Token 鉴权的上传接口，支持服务端调用；传 <code>api</code> 选择图床接口，或用 <code>s3_id</code> 使用自定义 S3。</p>
        <div class="mini-code" aria-hidden="true">
          <div class="mini-code-bar"><i></i><i></i><i></i></div>
          <pre><span class="c">// 上传并拿到图片直链</span>
<span class="f">curl</span> <span class="p">-X POST</span> <?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?> \
  <span class="p">-H</span> <span class="s">"Authorization: Bearer sk-..."</span> \
  <span class="p">-F</span> <span class="s">"file=@cover.jpg"</span> <span class="p">-F</span> <span class="s">"api=local"</span></pre>
        </div>
      </article>

      <!-- 自定义 S3 -->
      <article class="bcard bcard--3 reveal">
        <div class="bcard-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></svg>
        </div>
        <h3>自定义 S3 存储</h3>
        <p>管理员可添加多个 S3 兼容存储，配置 Bucket、Region、访问域名与路径前缀，适合自有对象存储或私有部署。</p>
        <div class="domain-stack">
          <div class="domain-chip">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
            <span>s3.example.com</span><b>S3</b>
          </div>
          <div class="domain-chip">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2L3 14h8l-1 8 10-12h-8l1-8z"/></svg>
            <span>bucket / path-prefix</span><b>自定义</b>
          </div>
        </div>
      </article>

      <!-- 安全 -->
      <article class="bcard bcard--3 reveal">
        <div class="bcard-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7.5 4v5.2c0 4.7-3.2 7.8-7.5 9.3-4.3-1.5-7.5-4.6-7.5-9.3V7L12 3z"/><path d="M9 12l2 2 4-4"/></svg>
        </div>
        <h3>账号与接口权限</h3>
        <p>密码 bcrypt 存储、CSRF 校验、API 密钥哈希与加密副本、独立登录会话；套餐可绑定可用接口分组。</p>
        <div class="guard-tags">
          <span>bcrypt 密码</span>
          <span>CSRF 校验</span>
          <span>API 密钥</span>
          <span>套餐分组</span>
          <span>会话隔离</span>
        </div>
      </article>
    </div>
  </div>
</section>

<!-- ============ 三步接入 ============ -->
<section class="section section--soft">
  <div class="container">
    <div class="sec-head reveal">
      <div class="eyebrow">接入流程</div>
      <h2>三步开始，先用默认套餐跑起来</h2>
      <p>注册账号 → 创建 API 密钥 → 网页上传或调用接口。接口与存储由管理员统一配置，不需要自己维护服务器。</p>
    </div>

    <div class="steps">
      <div class="step reveal">
        <span class="step-num">STEP 01</span>
        <h3>注册 / 登录账号</h3>
        <p>注册后自动使用系统默认套餐；已有账号可直接登录用户中心查看配额与上传记录。</p>
        <span class="step-code"><i></i><?php echo $regEnabled ? '免费注册' : '登录使用';?></span>
      </div>
      <div class="step reveal" style="transition-delay:.08s">
        <span class="step-num">STEP 02</span>
        <h3>创建 API 密钥</h3>
        <p>在用户中心创建 Bearer 密钥，明文首次展示，之后可在列表中复制，无需再次记录。</p>
        <span class="step-code"><i></i>sk-••••••••••••</span>
      </div>
      <div class="step reveal" style="transition-delay:.16s">
        <span class="step-num">STEP 03</span>
        <h3>上传并获取链接</h3>
        <p>使用网页上传或调用 API，成功后返回图片直链；登录用户可在用户中心统一查看和删除。</p>
        <span class="step-code"><i></i>200 OK · JSON</span>
      </div>
    </div>
  </div>
</section>

<!-- ============ API ============ -->
<section class="section" id="api">
  <div class="container api-wrap">
    <div class="api-copy reveal">
      <div class="eyebrow">开发者体验</div>
      <h2>你写 Markdown<br>上传交给 API</h2>
      <p>使用 Bearer API 密钥调用统一上传接口，图片上传到指定图床接口或自定义 S3，返回 JSON 直链。</p>

      <ul class="api-list">
        <li>
          <span class="tick"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>
          <div>
            <strong>Bearer 密钥鉴权</strong>
            <span>在用户中心创建 API 密钥，请求头携带 <code>Authorization: Bearer sk-...</code>。</span>
          </div>
        </li>
        <li>
          <span class="tick"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>
          <div>
            <strong>接口 / S3 二选一</strong>
            <span><code>api</code> 传图床接口标识（如 <code>local</code>、<code>360</code>），或用 <code>s3_id</code> 使用自定义 S3。</span>
          </div>
        </li>
        <li>
          <span class="tick"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>
          <div>
            <strong>标准 JSON 返回</strong>
            <span>成功返回图片直链、文件名、大小与接口类型；失败返回明确的错误码与提示。</span>
          </div>
        </li>
      </ul>

      <div class="api-clients">
        适用于服务端脚本、自动化工具与支持自定义 HTTP 上传的客户端
      </div>
    </div>

    <div class="codebox reveal" style="transition-delay:.08s">
      <div class="codebox-head">
        <div class="tabs" role="tablist" aria-label="接口示例">
          <button class="tab" role="tab" aria-selected="true" aria-controls="panel-curl" id="tab-curl">cURL</button>
          <button class="tab" role="tab" aria-selected="false" aria-controls="panel-js" id="tab-js">JavaScript</button>
          <button class="tab" role="tab" aria-selected="false" aria-controls="panel-py" id="tab-py">Python</button>
        </div>
        <button class="copy-btn" data-copy-target="code-curl">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1"/></svg>
          复制
        </button>
      </div>
      <div class="code-body">
        <div class="code-panel is-active" id="panel-curl" role="tabpanel" aria-labelledby="tab-curl">
<pre id="code-curl"><span class="c"># 上传图片并得到 JSON 直链</span>
<span class="f">curl</span> <span class="p">-X POST</span> <span class="s">"<?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>"</span> \
  <span class="p">-H</span> <span class="s">"Authorization: Bearer sk-..."</span> \
  <span class="p">-F</span> <span class="s">"file=@cover.jpg"</span> \
  <span class="p">-F</span> <span class="s">"api=local"</span>

<span class="c"># 200 OK</span>
{
  <span class="s">"code"</span>: <span class="n">200</span>,
  <span class="s">"msg"</span>: <span class="s">"上传成功"</span>,
  <span class="s">"data"</span>: {
    <span class="s">"url"</span>: <span class="s">"https://example.com/image.png"</span>,
    <span class="s">"filename"</span>: <span class="s">"cover.jpg"</span>,
    <span class="s">"size"</span>: <span class="n">102400</span>,
    <span class="s">"api_type"</span>: <span class="s">"local"</span>
  }
}</pre>
        </div>

        <div class="code-panel" id="panel-js" role="tabpanel" aria-labelledby="tab-js">
<pre id="code-js"><span class="c">// 浏览器 / Node.js 使用 FormData 上传</span>
<span class="k">const</span> form = <span class="k">new</span> <span class="f">FormData</span>();
form.<span class="f">append</span>(<span class="s">"file"</span>, file);
form.<span class="f">append</span>(<span class="s">"api"</span>, <span class="s">"local"</span>); <span class="c">// 或 form.append("s3_id", "0")</span>

<span class="k">const</span> res = <span class="k">await</span> <span class="f">fetch</span>(<span class="s">"<?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>"</span>, {
  method: <span class="s">"POST"</span>,
  headers: { <span class="s">"Authorization"</span>: <span class="s">"Bearer sk-..."</span> },
  body: form
}).<span class="f">then</span>(r =&gt; r.<span class="f">json</span>());

<span class="k">if</span> (res.code === <span class="n">200</span>) console.<span class="f">log</span>(res.data.url);</pre>
        </div>

        <div class="code-panel" id="panel-py" role="tabpanel" aria-labelledby="tab-py">
<pre id="code-py"><span class="k">import</span> requests

resp = requests.<span class="f">post</span>(
    <span class="s">"<?php echo htmlspecialchars($apiEndpoint, ENT_QUOTES, 'UTF-8');?>"</span>,
    headers={<span class="s">"Authorization"</span>: <span class="s">"Bearer sk-..."</span>},
    files={<span class="s">"file"</span>: <span class="f">open</span>(<span class="s">"cover.jpg"</span>, <span class="s">"rb"</span>)},
    data={<span class="s">"api"</span>: <span class="s">"local"</span>},  <span class="c"># 或 {"s3_id": "0"}</span>
    timeout=<span class="n">30</span>,
)

<span class="f">print</span>(resp.<span class="f">json</span>()[<span class="s">"data"</span>][<span class="s">"url"</span>])</pre>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ============ 图片流 ============ -->
<section class="section section--soft flow">
  <div class="container">
    <div class="sec-head reveal">
      <div class="eyebrow">图片记录</div>
      <h2>每一张图片，都有它的记录</h2>
      <p>用户中心统一查看上传历史、复制链接与删除图片；管理员可查看全站图片记录。</p>
    </div>
  </div>

  <div class="flow-rows" aria-hidden="true">
    <div class="flow-row">
      <div class="flow-track">
        <div class="shot g1"><span class="shot-info"><span class="shot-name">mountain-sunrise.jpg</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g2"><span class="shot-info"><span class="shot-name">forest-fog-02.webp</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g3"><span class="shot-info"><span class="shot-name">studio-portrait.png</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g4"><span class="shot-info"><span class="shot-name">ocean-wide.jpg</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g5"><span class="shot-info"><span class="shot-name">desert-dusk.jpg</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g6"><span class="shot-info"><span class="shot-name">mint-abstract.webp</span><span class="shot-tag">MINIO</span></span></div>
        <div class="shot g7"><span class="shot-info"><span class="shot-name">violet-gradient.png</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g1"><span class="shot-info"><span class="shot-name">mountain-sunrise.jpg</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g2"><span class="shot-info"><span class="shot-name">forest-fog-02.webp</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g3"><span class="shot-info"><span class="shot-name">studio-portrait.png</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g4"><span class="shot-info"><span class="shot-name">ocean-wide.jpg</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g5"><span class="shot-info"><span class="shot-name">desert-dusk.jpg</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g6"><span class="shot-info"><span class="shot-name">mint-abstract.webp</span><span class="shot-tag">MINIO</span></span></div>
        <div class="shot g7"><span class="shot-info"><span class="shot-name">violet-gradient.png</span><span class="shot-tag">S3</span></span></div>
      </div>
    </div>

    <div class="flow-row flow-row--rev">
      <div class="flow-track">
        <div class="shot g8"><span class="shot-info"><span class="shot-name">rose-field.jpg</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g9"><span class="shot-info"><span class="shot-name">blue-hour-01.jpg</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g10"><span class="shot-info"><span class="shot-name">olive-leaf.webp</span><span class="shot-tag">360</span></span></div>
        <div class="shot g11"><span class="shot-info"><span class="shot-name">lavender-mesh.png</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g12"><span class="shot-info"><span class="shot-name">peach-soft.jpg</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g1"><span class="shot-info"><span class="shot-name">banner-hero.webp</span><span class="shot-tag">CDN</span></span></div>
        <div class="shot g3"><span class="shot-info"><span class="shot-name">product-shot-04.webp</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g8"><span class="shot-info"><span class="shot-name">rose-field.jpg</span><span class="shot-tag">LOCAL</span></span></div>
        <div class="shot g9"><span class="shot-info"><span class="shot-name">blue-hour-01.jpg</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g10"><span class="shot-info"><span class="shot-name">olive-leaf.webp</span><span class="shot-tag">360</span></span></div>
        <div class="shot g11"><span class="shot-info"><span class="shot-name">lavender-mesh.png</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g12"><span class="shot-info"><span class="shot-name">peach-soft.jpg</span><span class="shot-tag">S3</span></span></div>
        <div class="shot g1"><span class="shot-info"><span class="shot-name">banner-hero.webp</span><span class="shot-tag">CDN</span></span></div>
        <div class="shot g3"><span class="shot-info"><span class="shot-name">product-shot-04.webp</span><span class="shot-tag">LOCAL</span></span></div>
      </div>
    </div>
  </div>

  <p class="flow-note reveal">图片存放位置取决于所选接口：本地上传存于服务器，S3 存于管理员配置的存储桶，第三方图床存于对应服务商。</p>
</section>

<!-- ============ 价格 ============ -->
<section class="section" id="pricing">
  <div class="container">
    <div class="sec-head reveal">
      <div class="eyebrow">套餐与配额</div>
      <h2>先用默认套餐，需要时再升级</h2>
      <p>默认套餐无需付费即可使用；更高等级套餐由管理员配置，通过兑换码开通，到期后自动回退到默认套餐。</p>
    </div>

    <div class="price-grid<?php echo (count($packages) + 1) <= 2 ? ' price-grid--two' : '';?>">
      <?php foreach($packages as $idx => $pkg):
        $pkgStorage = $fmtBytes((int)$pkg['storage_limit']);
        $pkgDays    = (int)$pkg['days'] === 0 ? '长期有效' : ((int)$pkg['days'] . ' 天有效期');
        $pkgLabel   = (int)$pkg['level'] > 0 ? ('VIP' . (int)$pkg['level']) : 'Free';
        $pkgIsDefault = !empty($pkg['is_default']);
        $pkgCtaUrl  = $isUser ? $pricingUrl : ($regEnabled ? $registerUrl : $loginUrl);
        $pkgCtaText = $isUser ? '查看我的套餐' : ($regEnabled ? '免费注册' : '登录使用');
      ?>
      <article class="plan reveal" style="transition-delay:<?php echo $idx * 0.08;?>s">
        <?php if($pkgIsDefault): ?><span class="plan-badge">默认套餐</span><?php endif; ?>
        <div class="plan-name"><?php echo htmlspecialchars($pkgLabel, ENT_QUOTES, 'UTF-8');?></div>
        <h3><?php echo htmlspecialchars((string)$pkg['name'], ENT_QUOTES, 'UTF-8');?></h3>
        <p class="plan-desc"><?php echo $pkgIsDefault ? '注册后自动使用，无需额外操作' : '由管理员配置的可用套餐';?></p>
        <div class="plan-price"><b><?php echo htmlspecialchars($pkgStorage, ENT_QUOTES, 'UTF-8');?></b><span>存储配额</span></div>
        <p class="plan-year"><?php echo htmlspecialchars($pkgDays, ENT_QUOTES, 'UTF-8');?></p>
        <a href="<?php echo $pkgCtaUrl;?>" class="btn btn--ghost"><?php echo $pkgCtaText;?></a>
        <ul class="plan-features">
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg><?php echo htmlspecialchars($pkgStorage, ENT_QUOTES, 'UTF-8');?> 存储配额</li>
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>网页上传与图片管理</li>
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>API 密钥上传</li>
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>套餐绑定的可用接口</li>
        </ul>
      </article>
      <?php endforeach; ?>

      <article class="plan plan--pro reveal" style="transition-delay:<?php echo count($packages) * 0.08;?>s">
        <span class="plan-badge">可升级</span>
        <div class="plan-name">Custom</div>
        <h3>更高等级套餐</h3>
        <p class="plan-desc">适合需要更大存储或更多接口的用户</p>
        <div class="plan-price"><b>按需</b><span>配额</span></div>
        <p class="plan-year">由管理员配置，通过兑换码开通</p>
        <a href="<?php echo $isUser ? $pricingUrl : $loginUrl;?>" class="btn btn--white"><?php echo $isUser ? '查看可用套餐' : '登录查看套餐';?></a>
        <ul class="plan-features">
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>更高存储配额</li>
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>更多可用图床接口</li>
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>兑换码自助开通</li>
          <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>到期回退默认套餐</li>
        </ul>
      </article>
    </div>
  </div>
</section>

<!-- ============ 使用指南（SEO 内容入口） ============ -->
<section class="section" id="guide">
  <div class="container">
    <div class="sec-head reveal">
      <div class="eyebrow">使用指南</div>
      <h2>第一次用图床？从这里开始</h2>
      <p>不堆术语，只讲清楚三件事：怎么选、怎么传、怎么用 API 自动化。看完再去注册，会少走很多弯路。</p>
    </div>

    <div class="guide-grid">
      <a class="guide-card reveal" href="<?php echo $guideUrl;?>#choose">
        <span class="guide-num">01</span>
        <h3>先选对图床</h3>
        <p>稳定性、存储位置、配额、API 与隐私，五个指标决定图片能不能长期可用。</p>
        <span class="guide-link">查看选购要点<span aria-hidden="true">→</span></span>
      </a>
      <a class="guide-card reveal" href="<?php echo $guideUrl;?>#upload" style="transition-delay:.06s">
        <span class="guide-num">02</span>
        <h3>上传与引用</h3>
        <p>注册后拖拽或粘贴上传，复制直链即可用于博客、论坛与文档。</p>
        <span class="guide-link">查看上传流程<span aria-hidden="true">→</span></span>
      </a>
      <a class="guide-card reveal" href="<?php echo $guideUrl;?>#api" style="transition-delay:.12s">
        <span class="guide-num">03</span>
        <h3>用 API 自动化</h3>
        <p>创建 API 密钥，把上传接进脚本、编辑器或自己的业务工作流。</p>
        <span class="guide-link">查看接入示例<span aria-hidden="true">→</span></span>
      </a>
    </div>

    <div class="guide-topics reveal">
      <span class="guide-topics-label">指南目录</span>
      <a href="<?php echo $guideUrl;?>#what">什么是图床</a>
      <a href="<?php echo $guideUrl;?>#choose">如何选择</a>
      <a href="<?php echo $guideUrl;?>#upload">上传与引用</a>
      <a href="<?php echo $guideUrl;?>#api">API 接入</a>
      <a href="<?php echo $guideUrl;?>#faq">常见误区</a>
    </div>
  </div>
</section>

<!-- ============ FAQ ============ -->
<section class="section section--soft" id="faq">
  <div class="container faq-wrap">
    <div class="reveal">
      <div class="eyebrow">常见问题</div>
      <h2 style="font-size:clamp(1.8rem,3.2vw,2.3rem);margin-bottom:14px;">还有疑问？</h2>
      <p style="font-size:14.5px;line-height:1.85;margin-bottom:22px;">这里整理了接入前最常被问到的几个点。套餐、接口与配额以管理员配置和用户中心实际显示为准。</p>
      <a href="<?php echo $contactEmail !== '' ? 'mailto:' . htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8') : '#faq';?>" class="btn btn--ghost" style="font-size:13.5px;padding:11px 18px;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
        <?php echo $contactEmail !== '' ? '联系支持' : '查看常见问题';?>
      </a>
    </div>

    <div class="faq-list reveal" style="transition-delay:.08s">
      <?php foreach($faqItems as $faqIndex => $faqItem): ?>
      <details class="faq-item"<?php echo $faqIndex === 0 ? ' open' : '';?>>
        <summary class="faq-q"><?php echo htmlspecialchars($faqItem['q'], ENT_QUOTES, 'UTF-8');?><span class="ico"></span></summary>
        <div class="faq-a"><p><?php echo htmlspecialchars($faqItem['a'], ENT_QUOTES, 'UTF-8');?></p></div>
      </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ============ CTA ============ -->
<section class="cta-band">
  <div class="container">
    <div class="cta-inner reveal">
      <div class="cta-content">
        <div class="eyebrow">开始使用</div>
        <h2>现在就把图片，收进一个账号</h2>
        <p>注册后即可使用默认套餐，API 密钥在用户中心创建。网页上传与接口上传共用同一套图片记录。</p>
        <div class="cta-actions">
          <a href="<?php echo $primaryCtaUrl;?>" class="btn btn--white btn--lg"><?php echo htmlspecialchars($primaryCtaText, ENT_QUOTES, 'UTF-8');?>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
          </a>
          <a href="<?php echo $apiDocUrl;?>" class="btn btn--onDark btn--lg">查看 API 文档</a>
        </div>
        <div class="cta-meta">
          <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>默认套餐 <?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?></span>
          <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>支持 API 密钥上传</span>
        </div>
      </div>
    </div>
  </div>
</section>

</main>

<!-- ============ Footer ============ -->
<footer class="footer">
  <div class="container">
    <div class="footer-top">
      <div class="footer-brand">
        <a href="./" class="logo">
          <span class="logo-mark">
            <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M4 15.5l8-10 8 10"/><circle cx="12" cy="18" r="2.1" fill="#fff" stroke="none"/>
            </svg>
          </span>
          <span class="logo-text"><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span>
        </a>
        <p>把多个图床接口、本地上传与自定义 S3 收进一个账号，统一管理图片、套餐与 API 密钥。</p>
        <span class="footer-status"><i></i><?php echo (int)$apiCount;?> 个接口 · 用户中心 · API 上传</span>
      </div>

      <div class="footer-col">
        <h4>产品</h4>
        <ul>
          <li><a href="#features">功能概览</a></li>
          <li><a href="#providers">图床接口</a></li>
          <li><a href="<?php echo $guideUrl;?>">使用指南</a></li>
          <li><a href="#pricing">套餐配额</a></li>
          <li><a href="#faq">常见问题</a></li>
        </ul>
      </div>

      <div class="footer-col">
        <h4>开发者</h4>
        <ul>
          <li><a href="<?php echo $apiDocUrl;?>">API 文档</a></li>
          <li><a href="<?php echo $userCenterUrl;?>">用户中心</a></li>
          <li><a href="<?php echo $userCenterUrl;?>">API 密钥</a></li>
          <li><a href="#faq">常见问题</a></li>
        </ul>
      </div>

      <div class="footer-col">
        <h4>账户</h4>
        <ul>
          <?php if(!$isUser): ?><li><a href="<?php echo $loginUrl;?>">登录</a></li><?php endif; ?>
          <?php if(!$isUser && $regEnabled): ?><li><a href="<?php echo $registerUrl;?>">注册</a></li><?php endif; ?>
          <li><a href="<?php echo $pricingUrl;?>">套餐与兑换码</a></li>
          <li><a href="<?php echo $userCenterUrl;?>">API 密钥</a></li>
        </ul>
      </div>

      <div class="footer-col">
        <h4>联系</h4>
        <ul>
          <?php if($contactEmail !== ''): ?>
          <li><a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8');?>"><?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8');?></a></li>
          <?php endif; ?>
          <li><a href="<?php echo $userCenterUrl;?>">用户中心</a></li>
          <?php if($icp !== ''): ?><li><span><?php echo htmlspecialchars($icp, ENT_QUOTES, 'UTF-8');?></span></li><?php endif; ?>
          <li><a href="<?php echo $apiDocUrl;?>">接口说明</a></li>
        </ul>
      </div>
    </div>

    <div class="footer-bottom">
      <span>&copy; <?php echo date('Y');?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?>. 保留所有权利。</span>
      <div class="footer-bottom-links">
        <a href="<?php echo $apiDocUrl;?>">API 文档</a>
        <a href="<?php echo $pricingUrl;?>">套餐配额</a>
        <a href="<?php echo $userCenterUrl;?>">用户中心</a>
      </div>
    </div>
  </div>
</footer>

<div class="toast" id="toast" role="status" aria-live="polite">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
  <span>已复制到剪贴板</span>
</div>

<script>
(function () {
  'use strict';

  /* ---------- 导航吸顶阴影 ---------- */
  var nav = document.getElementById('nav');
  var onScroll = function () {
    nav.classList.toggle('is-stuck', window.scrollY > 8);
  };
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  /* ---------- 移动端菜单 ---------- */
  var toggle = document.getElementById('navToggle');
  var mobile = document.getElementById('navMobile');
  toggle.addEventListener('click', function () {
    var open = toggle.getAttribute('aria-expanded') === 'true';
    toggle.setAttribute('aria-expanded', String(!open));
    mobile.classList.toggle('is-open', !open);
    toggle.setAttribute('aria-label', open ? '展开菜单' : '收起菜单');
  });
  mobile.addEventListener('click', function (e) {
    if (e.target.closest('a')) {
      toggle.setAttribute('aria-expanded', 'false');
      mobile.classList.remove('is-open');
    }
  });

  /* ---------- 滚动进场 ---------- */
  var reveals = document.querySelectorAll('.reveal');
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-in');
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -60px 0px' });
    reveals.forEach(function (el) { io.observe(el); });
  } else {
    reveals.forEach(function (el) { el.classList.add('is-in'); });
  }

  /* ---------- 数字滚动 ---------- */
  var counters = document.querySelectorAll('[data-count]');
  var runCount = function (el) {
    var target = parseFloat(el.getAttribute('data-count'));
    var dec = parseInt(el.getAttribute('data-decimals'), 10) || 0;
    var dur = 1500, start = null;

    var tick = function (now) {
      if (!start) start = now;
      var p = Math.min((now - start) / dur, 1);
      var eased = 1 - Math.pow(1 - p, 3);
      var val = target * eased;
      el.textContent = dec > 0
        ? val.toFixed(dec)
        : Math.round(val).toLocaleString('en-US');
      if (p < 1) requestAnimationFrame(tick);
      else el.textContent = dec > 0 ? target.toFixed(dec) : target.toLocaleString('en-US');
    };
    requestAnimationFrame(tick);
  };

  if ('IntersectionObserver' in window) {
    var ioNum = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          runCount(entry.target);
          ioNum.unobserve(entry.target);
        }
      });
    }, { threshold: 0.6 });
    counters.forEach(function (el) { ioNum.observe(el); });
  } else {
    counters.forEach(runCount);
  }

  /* ---------- 代码 Tab 切换 ---------- */
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
  var copyBtn = document.querySelector('.copy-btn');

  var activate = function (tab) {
    tabs.forEach(function (t) {
      var on = t === tab;
      t.setAttribute('aria-selected', String(on));
      var panel = document.getElementById(t.getAttribute('aria-controls'));
      if (panel) panel.classList.toggle('is-active', on);
    });
    if (copyBtn) copyBtn.setAttribute('data-copy-target', 'code-' + tab.id.replace('tab-', ''));
  };

  tabs.forEach(function (tab, i) {
    tab.addEventListener('click', function () { activate(tab); });
    tab.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      e.preventDefault();
      var next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      next.focus();
      activate(next);
    });
  });

  /* ---------- 复制 + Toast ---------- */
  var toast = document.getElementById('toast');
  var toastTimer;
  var showToast = function (msg) {
    toast.querySelector('span').textContent = msg || '已复制到剪贴板';
    toast.classList.add('is-on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toast.classList.remove('is-on'); }, 1900);
  };

  var copyText = function (text, msg) {
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () { showToast(msg); })
        .catch(function () { legacyCopy(text, msg); });
    } else {
      legacyCopy(text, msg);
    }
  };

  var legacyCopy = function (text, msg) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); showToast(msg); } catch (err) { showToast('复制失败，请手动选择'); }
    document.body.removeChild(ta);
  };

  if (copyBtn) {
    copyBtn.addEventListener('click', function () {
      var el = document.getElementById(copyBtn.getAttribute('data-copy-target'));
      var pre = el ? (el.tagName === 'PRE' ? el : el.querySelector('pre')) : null;
      if (!pre) return;
      copyText(pre.innerText, '代码已复制');
    });
  }
})();
</script>

</body>
</html>
