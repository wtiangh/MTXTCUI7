<?php
/**
 * @file robots.php
 * @description 动态 robots.txt：自动带上当前站点域名与 sitemap 地址
 */
declare(strict_types=1);

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
// 应用根目录相对 Web 根目录的路径（兼容子目录部署与 .htaccess 重写）
$docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', (string)(realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT'])), '/') : '';
$appRoot = rtrim(str_replace('\\', '/', (string)realpath(dirname(__DIR__))), '/');
$basePath = ($docRoot !== '' && strpos($appRoot, $docRoot) === 0) ? rtrim(substr($appRoot, strlen($docRoot)), '/') : '';
$base = $scheme . '://' . $host . $basePath;

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');

echo "User-agent: *\n";
echo "Allow: /\n";
echo "Disallow: /admin/\n";
echo "Disallow: /api/\n";
echo "Disallow: /inc/\n";
echo "Disallow: /frontend/\n";
echo "Disallow: /install/\n";
echo "Disallow: /backup/\n";
echo "Disallow: /temp_update/\n";
echo "Disallow: /user/index.php\n";
echo "Disallow: /user/login.php\n";
echo "Disallow: /user/register.php\n";
echo "Disallow: /user/logout.php\n";
echo "Disallow: /user/pricing.php\n";
echo "\n";
echo "Sitemap: " . $base . "/sitemap.xml\n";
