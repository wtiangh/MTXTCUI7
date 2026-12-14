<?php
/**
 * @file guide.php
 * @description 图床选购与使用指南（SEO 内容页），服务端渲染，供搜索引擎收录
 */
declare(strict_types=1);

require __DIR__ . '/../inc/core/common.php';

$siteName = trim((string)($conf['name'] ?? ''));
if($siteName === '') $siteName = '图床系统';

$apiConfig  = get_api_config();
$apiCount   = count($apiConfig);
$regEnabled = is_registration_enabled();
$isUser     = !empty($isUserLoggedIn);

$defaultPkg = get_default_package($DB);
$fmtBytes = function($bytes) {
    $bytes = (int)$bytes;
    if($bytes < 0) return '不限';
    if($bytes >= 1073741824) return rtrim(rtrim(number_format($bytes / 1073741824, 2, '.', ''), '0'), '.') . ' GB';
    if($bytes >= 1048576) return round($bytes / 1048576) . ' MB';
    if($bytes >= 1024) return round($bytes / 1024) . ' KB';
    return $bytes . ' B';
};
$defaultStorageText = $defaultPkg ? $fmtBytes((int)$defaultPkg['storage_limit']) : '以套餐为准';

$baseUrl   = rtrim((string)$siteurl, '/');
$canonical = $baseUrl . '/guide.php';
$logoUrl   = $baseUrl . '/admin/style/images/logo-sidebar.png';
$ogImage   = $baseUrl . '/assets/images/og-cover.png';
$loginUrl  = 'user/login.php';
$registerUrl = 'user/register.php';
$ctaUrl    = $isUser ? 'user/' : ($regEnabled ? $registerUrl : $loginUrl);
$ctaText   = $isUser ? '进入个人中心' : ($regEnabled ? '免费注册使用' : '登录后使用');
$updatedAt = date('Y-m-d', filemtime(__FILE__) ?: time());
$pageTitle = '图床怎么选？图床选购与使用指南 - ' . $siteName;
$metaDescription = '从稳定性、存储位置、配额、API 与隐私五个维度讲清图床怎么选，并整理上传引用、API 接入与常见误区，附 ' . (int)$apiCount . ' 个图床接口的聚合使用流程。';

$faqItems = [
    [
        'q' => '图床和网盘有什么区别？',
        'a' => '图床更偏向「可外链的图片存储」，返回的是能直接嵌入网页、Markdown 的图片地址；网盘主要面向文件保存与下载，外链能力和稳定性通常不是重点。做博客、论坛或文档配图时优先选图床。',
    ],
    [
        'q' => '第三方图床的链接会永久有效吗？',
        'a' => '没有任何图床能承诺永久有效。第三方服务可能限流、清理内容、调整域名或停止服务；本系统只保存上传记录与链接，不会自动跨服务商切换。重要图片建议保留原图备份。',
    ],
    [
        'q' => '本地上传、第三方图床和 S3 应该怎么选？',
        'a' => '本地上传适合自有服务器、可控性高；第三方图床接入简单、通常免登录；S3 适合团队和长期项目，可配置自有域名与路径前缀。可以按图片用途分别选择，无需全部使用同一种。',
    ],
    [
        'q' => 'API 上传需要什么？',
        'a' => '登录用户中心创建 API 密钥，然后在请求头使用 Bearer 鉴权即可。密钥明文只在创建时展示一次，之后可复制完整密钥；请勿把密钥写进前端代码或公开仓库。',
    ],
];

$faqEntities = [];
foreach($faqItems as $item) {
    $faqEntities[] = [
        '@type' => 'Question',
        'name' => $item['q'],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
    ];
}
$articleJsonLd = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'Article',
            'headline' => $pageTitle,
            'description' => $metaDescription,
            'inLanguage' => 'zh-CN',
            'datePublished' => $updatedAt,
            'dateModified' => $updatedAt,
            'mainEntityOfPage' => $canonical,
            'author' => ['@type' => 'Organization', 'name' => $siteName, 'url' => $baseUrl . '/'],
            'publisher' => [
                '@type' => 'Organization',
                'name' => $siteName,
                'logo' => ['@type' => 'ImageObject', 'url' => $logoUrl],
            ],
        ],
        [
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => '首页', 'item' => $baseUrl . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => '使用指南', 'item' => $canonical],
            ],
        ],
        ['@type' => 'FAQPage', 'mainEntity' => $faqEntities],
    ],
];
$jsonLd = json_encode($articleJsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?></title>
<meta name="description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="theme-color" content="#f0a202">
<link rel="canonical" href="<?php echo htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:type" content="article">
<meta property="og:site_name" content="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:url" content="<?php echo htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:image" content="<?php echo htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8');?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');?>">
<meta name="twitter:description" content="<?php echo htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8');?>">
<meta name="twitter:image" content="<?php echo htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8');?>">
<link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href(), ENT_QUOTES, 'UTF-8');?>">
<script type="application/ld+json"><?php echo $jsonLd; ?></script>
<link href="assets/css/ui3.css" rel="stylesheet">
<link href="assets/css/ui3-legacy.css" rel="stylesheet">
</head>
<body>
<header class="nav">
  <div class="nav-inner">
    <a class="logo" href="./" aria-label="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?> 首页">
      <span class="logo-mark" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15.5l8-10 8 10"/><circle cx="12" cy="18" r="2.1" fill="#fff" stroke="none"/></svg>
      </span>
      <span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?></span>
    </a>
    <nav class="nav-links" aria-label="页面导航">
      <a href="./">首页</a>
      <a href="./#providers">图床接口</a>
      <a href="api_doc.php">API 文档</a>
      <a href="guide.php" aria-current="page">使用指南</a>
    </nav>
    <button class="btn sm" type="button" data-theme-toggle aria-label="切换深色模式" title="深色 / 浅色"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z"/></svg></button>
    <a class="nav-cta" href="<?php echo $ctaUrl;?>"><?php echo $ctaText;?></a>
  </div>
</header>

<main class="wrap">
  <section class="hero">
    <span class="eyebrow">图床指南</span>
    <h1>图床怎么选？一篇看懂选购、上传与 API 接入</h1>
    <p class="lead">如果你刚开始写博客、做论坛或维护文档，图床是可以先把事情跑起来的基础设施。这篇指南不推荐某一家服务，而是讲清楚选择标准、上传流程和常见误区，最后再说明本站 <?php echo (int)$apiCount;?> 个接口的用法。</p>
    <div class="meta">
      <span>更新于 <time datetime="<?php echo $updatedAt;?>"><?php echo $updatedAt;?></time></span>
      <span>约 8 分钟阅读</span>
      <span>适用于网页上传与 API 上传</span>
    </div>
  </section>

  <div class="layout">
    <article class="article">
      <h2 id="what">什么是图床？</h2>
      <p>图床可以理解为「专门存放图片、并能直接对外提供链接的存储服务」。上传一张图片后，它会返回一个可访问的 URL，你可以把这个地址放进 Markdown、HTML、论坛帖子或文档里。和网盘相比，图床更关注外链稳定性与访问速度；和直接把图片放在项目仓库里相比，图床能减少仓库体积，也方便更换图片而不改代码。</p>
      <p>常见的图床有三类：本地上传（图片存在自己的服务器）、第三方公共图床（接入简单，但受服务商策略影响）、对象存储 S3（可控性高，适合团队和长期项目）。本站把这三类放在同一套账号、套餐和图片记录里管理，但图片实际存放在你选择的那个服务上。</p>

      <h2 id="choose">选择图床的 5 个指标</h2>
      <div class="metric-grid">
        <div class="metric"><b>1. 稳定性与限流</b><span>是否经常维护、是否有明确的限流策略。免费服务尤其要看这一点。</span></div>
        <div class="metric"><b>2. 存储位置</b><span>图片在自己的服务器、对象存储还是第三方平台，决定了可控性与迁移成本。</span></div>
        <div class="metric"><b>3. 配额与费用</b><span>存储空间、单文件上限、月流量。先按真实用量估算，不要只看“无限”。</span></div>
        <div class="metric"><b>4. API 与鉴权</b><span>是否提供稳定的上传接口、密钥管理和错误返回，方便脚本与业务接入。</span></div>
        <div class="metric"><b>5. 隐私与备份</b><span>图片是否公开、删除策略如何。重要图片一定要保留原图备份。</span></div>
        <div class="metric"><b>6. 链接可迁移性</b><span>能否使用自定义域名或路径前缀，未来换服务时是否容易批量替换。</span></div>
      </div>
      <div class="callout"><strong>一个实用建议：</strong>把「临时配图」和「长期素材」分开。临时图可以用第三方图床，长期素材优先放本地上传或自有 S3，并保留原始文件。</div>

      <h2 id="upload">上传与引用：三步跑通</h2>
      <div class="steps">
        <div class="step"><b>注册并登录。</b>注册后自动使用默认套餐（当前默认 <?php echo htmlspecialchars($defaultStorageText, ENT_QUOTES, 'UTF-8');?> 存储）。如果需要更高配额，可在用户中心查看套餐或使用兑换码。</div>
        <div class="step"><b>选择接口并上传。</b>在用户中心选择默认接口或具体接口，拖拽、粘贴或选择图片。支持 JPG / PNG / GIF / WebP / BMP，具体大小限制以接口为准。</div>
        <div class="step"><b>复制链接并使用。</b>上传完成后复制直链，粘贴到 Markdown、HTML 或论坛编辑器。建议同时在本地保留原图，避免服务商策略变化导致图片失效。</div>
      </div>
      <p>如果你在首页直接上传，系统会按当前默认接口处理；登录后上传的图片会进入用户中心，方便后续复制、删除和查看记录。第三方图床的图片删除记录不会自动删除服务商上的原图，这一点需要特别注意。</p>

      <h2 id="api">用 API 自动化上传</h2>
      <p>当图片来自脚本、编辑器插件或业务系统时，API 比手动上传更合适。先在用户中心创建 API 密钥，然后通过请求头完成鉴权。下面是一个最小示例（具体字段以 <a href="api_doc.php">API 文档</a> 为准）：</p>
      <pre><code>curl -X POST "<?php echo htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8');?>/api/api_upload.php" \
  -H "Authorization: Bearer 你的API密钥" \
  -F "image=@./cover.png"</code></pre>
      <p>接口会返回图片地址与上传结果。生产环境请把密钥放在服务端环境变量中，不要写进前端代码、公开仓库或截图。需要更换密钥时，在用户中心禁用旧密钥并重新生成即可。</p>
      <div class="callout"><strong>安全提醒：</strong>API 密钥等同于账号的上传权限。一旦泄露，请立即禁用；不要把完整密钥发到群聊或工单里。</div>

      <h2 id="faq">常见误区</h2>
      <ul>
        <li><b>“免费图床一定永久有效”。</b>没有任何服务能承诺永久。请保留原图，并定期检查重要图片是否可访问。</li>
        <li><b>“图片放在图床就不用备份”。</b>图床只负责外链，不负责你的素材安全。重要图片至少保留一份本地或对象存储备份。</li>
        <li><b>“所有图片都应该用同一种存储”。</b>临时配图、长期素材、团队资源可以用不同方案，按用途选择更划算。</li>
      </ul>

      <h2 id="faq-detail">常见问题</h2>
      <?php foreach($faqItems as $i => $item): ?>
      <details class="faq-item"<?php echo $i === 0 ? ' open' : '';?>>
        <summary><?php echo htmlspecialchars($item['q'], ENT_QUOTES, 'UTF-8');?></summary>
        <div class="faq-a"><?php echo htmlspecialchars($item['a'], ENT_QUOTES, 'UTF-8');?></div>
      </details>
      <?php endforeach; ?>

      <div class="cta">
        <h2>先把第一张图片传上去</h2>
        <p>注册后即可使用默认套餐，网页上传和 API 上传共用同一套图片记录。</p>
        <a href="<?php echo $ctaUrl;?>"><?php echo $ctaText;?> <span aria-hidden="true">→</span></a>
      </div>
    </article>

    <aside class="toc" aria-label="文章目录">
      <h2>文章目录</h2>
      <a href="#what">什么是图床</a>
      <a href="#choose">选择图床的 5 个指标</a>
      <a href="#upload">上传与引用</a>
      <a href="#api">用 API 自动化上传</a>
      <a href="#faq">常见误区</a>
      <a href="#faq-detail">常见问题</a>
      <div class="toc-cta">需要接口细节？<br><a href="api_doc.php">查看 API 文档 →</a></div>
    </aside>
  </div>
</main>

<footer>
  <div class="wrap footer-inner">
    <span>&copy; <?php echo date('Y');?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?></span>
    <div class="footer-links">
      <a href="./">首页</a>
      <a href="api_doc.php">API 文档</a>
      <a href="guide.php">使用指南</a>
      <a href="<?php echo $loginUrl;?>">登录</a>
    </div>
  </div>
</footer>
<script src="assets/js/ui3.js"></script>
</body>
</html>
