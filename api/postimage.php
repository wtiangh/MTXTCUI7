<?php
/**
 * @file postimage.php
 * @description PostImage（postimages.org）官方 API 上传适配器
 * @author AI
 * @version 1.4.0
 * @date 2026-11-16
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');
/* 上游单次 HTTP 超时最高可达 120s，而 PHP 默认 max_execution_time 通常为 30s。
 * 若不放宽执行时限，大文件或上游变慢时会被强制中断，返回空白响应而非错误提示。
 */
@set_time_limit(180);
@ignore_user_abort(true);

function postimage_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

// 官方 API 必须使用账户 API Key；官网页面明确禁止自动化直传
$apiKey = isset($conf['api_postimage_key']) ? trim((string)$conf['api_postimage_key']) : '';
if($apiKey === '') {
    postimage_result(201, '请先在后台 API 接口设置中填写 PostImage API Key');
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    postimage_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 32 * 1024 * 1024) {
    postimage_result(201, '文件大小超出限制！最大只能上传 32MB 的文件');
}
if(@getimagesize($tmp) === false) {
    postimage_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'];
if(!in_array($extension, $allowedExtensions, true)) {
    postimage_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、TIFF 格式的图片');
}

/* 本接口只能以 base64 方式提交，内存开销约为文件体积的 6~6.5 倍
 * （原文 + base64(4/3) + http_build_query 的 URL 编码副本）。
 * 若不做预检，超出 memory_limit 会直接 fatal error 并返回空白响应，
 * 前端只能看到「解析失败」。此处按实际可用内存提前拦截并给出明确提示。
 */
$memLimit = trim((string)ini_get('memory_limit'));
$memLimitBytes = 0;
if($memLimit !== '' && $memLimit !== '-1') {
    $unit = strtolower(substr($memLimit, -1));
    $num  = (float)$memLimit;
    $memLimitBytes = (int)round($num * ($unit === 'g' ? 1073741824 : ($unit === 'm' ? 1048576 : ($unit === 'k' ? 1024 : 1))));
}
if($memLimitBytes > 0) {
    $available = $memLimitBytes - memory_get_usage(true);
    // 系数 6.6 取实测峰值上浮，留少量余量
    if($size * 6.6 > $available) {
        postimage_result(201, '文件过大：PostImage 需以 base64 转发，' . round($size / 1048576, 1)
            . 'MB 的文件约需 ' . round($size * 6.6 / 1048576) . 'MB 内存，'
            . '超过当前可用的 ' . round(max(0, $available) / 1048576) . 'MB。请压缩后重试');
    }
}

$data = @file_get_contents($tmp);
if($data === false || $data === '') {
    postimage_result(201, '读取上传文件失败');
}

$baseName = pathinfo($file, PATHINFO_FILENAME);
if($baseName === '') $baseName = 'image_' . time();
$type = ($extension === 'jpeg') ? 'jpg' : $extension;

// PostImage API v1；o/m 为公开的客户端标识，key 为用户账户 API Key
$payload = [
    'key'      => $apiKey,
    'gallery'  => '',
    'o'        => '2b819584285c102318568238c7d4a4c7',
    'm'        => '59c2ad4b46b0c1e12d5703302bff0120',
    'version'  => '1.0.1',
    'portable' => '1',
    'name'     => $baseName,
    'type'     => $type,
    'image'    => base64_encode($data),
];
// 原文已编码进 image，及时释放可降低峰值约 1/6（32MB 文件约省 34MB）
unset($data);

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://api.postimage.org/1/upload',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 120,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
        'Accept: application/xml,text/xml,*/*',
        'Origin: https://postimages.org',
        'Referer: https://postimages.org/',
    ],
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
]);
curl_setup_ssl($ch);

$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    postimage_result(201, '连接 PostImage 失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$previousXmlErrors = libxml_use_internal_errors(true);
$xml = simplexml_load_string((string)$response);
libxml_clear_errors();
libxml_use_internal_errors($previousXmlErrors);

if($xml === false) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    postimage_result(201, 'PostImage 返回了无法解析的响应 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

$success = ((string)($xml['success'] ?? '') === '1');
$error   = trim((string)($xml->error ?? ''));
if(!$success) {
    if(stripos($error, 'Invalid Account API Key') !== false) {
        postimage_result(201, 'PostImage API Key 无效，请检查后台配置');
    }
    postimage_result(201, 'PostImage 上传失败：' . ($error !== '' ? $error : '未知错误'));
}

// API v1 的直链在 <links><hotlink>/<thumbnail> 中；
// 兼容旧响应可能在根节点返回 url/display_url。
$links = isset($xml->links) ? $xml->links : null;
$page = trim((string)($links->page ?? $xml->page ?? ''));

$direct = '';
$candidates = [];
if($links !== null) {
    $candidates[] = (string)($links->hotlink ?? '');
    $candidates[] = (string)($links->thumbnail ?? '');
}
foreach(['url', 'hotlink', 'thumbnail', 'display_url'] as $tag) {
    $candidates[] = (string)($xml->$tag ?? '');
}
foreach($candidates as $candidate) {
    $candidate = trim($candidate);
    if($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $candidate)) {
        $direct = $candidate;
        break;
    }
}

// API 只返回分享页时，再从分享页解析 i.postimg.cc 直链
if($direct === '' && $page !== '' && filter_var($page, FILTER_VALIDATE_URL)) {
    $host = strtolower((string)parse_url($page, PHP_URL_HOST));
    if(in_array($host, ['postimg.cc', 'postimg.org', 'postimages.org', 'www.postimages.org'], true)) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $page,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ]);
        curl_setup_ssl($ch);
        $pageHtml = curl_exec($ch);
        unset($ch);

        if(is_string($pageHtml) && $pageHtml !== '') {
            $pageHtml = html_entity_decode($pageHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $patterns = [
                '#https://i\.postimg\.cc/[A-Za-z0-9]+/[^"\'<>\s]+\?dl=1#i',
                '#https://i\.postimg\.cc/[A-Za-z0-9]+/[^"\'<>\s]+#i',
                '#<meta[^>]+property=["\']og:image["\'][^>]+content=["\'](https://i\.postimg\.cc/[^"\']+)#i',
                '#<img[^>]+src=["\'](https://i\.postimg\.cc/[^"\']+)#i',
            ];
            foreach($patterns as $pattern) {
                if(preg_match($pattern, $pageHtml, $m)) {
                    $direct = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    break;
                }
            }
        }
    }
}

if($direct === '') {
    postimage_result(201, 'PostImage 上传成功，但未能解析图片直链', [
        'page' => $page,
    ]);
}

$direct = preg_replace('/\?dl=1$/i', '', $direct);
if(!filter_var($direct, FILTER_VALIDATE_URL)) {
    postimage_result(201, 'PostImage 返回的图片地址无效');
}

postimage_result(200, '上传成功！', [
    'path' => $direct,
    'url'  => $direct,
    'page' => $page,
]);
