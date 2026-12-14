<?php
/**
 * @file sitemap.php
 * @description 动态 sitemap.xml：只收录可公开访问、允许索引的页面
 */
declare(strict_types=1);

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
// 应用根目录相对 Web 根目录的路径（兼容子目录部署与 .htaccess 重写）
$docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', (string)(realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT'])), '/') : '';
$appRoot = rtrim(str_replace('\\', '/', (string)realpath(dirname(__DIR__))), '/');
$basePath = ($docRoot !== '' && strpos($appRoot, $docRoot) === 0) ? rtrim(substr($appRoot, strlen($docRoot)), '/') : '';
$base = $scheme . '://' . $host . $basePath;

$pages = [
    ['loc' => '/',           'file' => dirname(__DIR__) . '/index.php',       'priority' => '1.0', 'changefreq' => 'daily'],
    ['loc' => '/guide.php',  'file' => __DIR__ . '/guide.php',                'priority' => '0.8', 'changefreq' => 'weekly'],
    ['loc' => '/api_doc.php','file' => __DIR__ . '/api_doc.php',             'priority' => '0.6', 'changefreq' => 'monthly'],
];

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach($pages as $page) {
    $lastmod = is_file($page['file']) ? date('Y-m-d', filemtime($page['file']) ?: time()) : date('Y-m-d');
    echo "  <url>\n";
    echo '    <loc>' . htmlspecialchars($base . $page['loc'], ENT_QUOTES | ENT_XML1, 'UTF-8') . "</loc>\n";
    echo '    <lastmod>' . $lastmod . "</lastmod>\n";
    echo '    <changefreq>' . $page['changefreq'] . "</changefreq>\n";
    echo '    <priority>' . $page['priority'] . "</priority>\n";
    echo "  </url>\n";
}
echo '</urlset>' . "\n";
