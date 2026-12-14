<?php
/**
 * @file picui.php
 * @description PICUI 图床上传适配器（picui.cn，免登录、无需 API Key）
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

function picui_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    picui_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 20 * 1024 * 1024) {
    picui_result(201, '文件大小超出限制！最大只能上传 20MB 的文件');
}
if(@getimagesize($tmp) === false) {
    picui_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'jpe', 'jfif', 'png', 'apng', 'gif', 'webp', 'bmp', 'dib', 'tif', 'tiff', 'ico', 'cur'];
if(!in_array($extension, $allowedExtensions, true)) {
    picui_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、TIFF、ICO 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg' || $extension === 'jpe' || $extension === 'jfif') ? 'jpeg' : $extension);
}

$cookieFile = tempnam(sys_get_temp_dir(), 'picui_');
if($cookieFile === false) {
    picui_result(201, '创建上传会话失败，请稍后重试');
}
register_shutdown_function(function() use ($cookieFile) {
    @unlink($cookieFile);
});

$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// PICUI 使用 Laravel CSRF：先取页面 token 和会话 Cookie，再提交文件
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://picui.cn/upload',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 3,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 40,
    CURLOPT_COOKIEJAR      => $cookieFile,
    CURLOPT_COOKIEFILE     => $cookieFile,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    ],
]);
curl_setup_ssl($ch);
$pageHtml = curl_exec($ch);
$pageErr  = curl_error($ch);
$pageCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($pageHtml === false || trim((string)$pageHtml) === '') {
    picui_result(201, '连接 PICUI 失败：' . ($pageErr ?: '空响应') . ' [HTTP ' . $pageCode . ']');
}
// 先定位整个 meta 标签再取 content，避免依赖属性先后顺序
$token = '';
if(preg_match_all('#<meta\b[^>]*>#i', (string)$pageHtml, $tags)) {
    foreach($tags[0] as $tag) {
        if(preg_match('#name\s*=\s*["\']csrf-token["\']#i', $tag)
            && preg_match('#content\s*=\s*["\']([^"\']+)["\']#i', $tag, $m)) {
            $token = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            break;
        }
    }
}
if($token === '') {
    picui_result(201, 'PICUI 上传令牌获取失败，请稍后重试');
}

$postFields = [
    'file'        => new CURLFile($tmp, $mime, $file),
    'permission'  => '0',
    'strategy_id' => '0',
    'album_id'    => '0',
];

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://picui.cn/upload',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $postFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 90,
    CURLOPT_COOKIEJAR      => $cookieFile,
    CURLOPT_COOKIEFILE     => $cookieFile,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json, text/javascript, */*; q=0.01',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
        'X-CSRF-TOKEN: ' . $token,
        'X-Requested-With: XMLHttpRequest',
        'Origin: https://picui.cn',
        'Referer: https://picui.cn/upload',
    ],
]);
curl_setup_ssl($ch);
$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    picui_result(201, '连接 PICUI 失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$data = json_decode((string)$response, true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    picui_result(201, 'PICUI 返回了无法解析的响应 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if(empty($data['status'])) {
    $msg = isset($data['message']) ? trim((string)$data['message']) : '上传失败';
    if($httpCode === 419) {
        $msg = '上传令牌已失效，请刷新后重试';
    }
    picui_result(201, 'PICUI 上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$links = isset($data['data']['links']) && is_array($data['data']['links']) ? $data['data']['links'] : [];
$url = trim((string)($links['url'] ?? ''));
if($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
    picui_result(201, 'PICUI 上传成功，但未返回图片地址');
}

$thumb = trim((string)($links['thumbnail_url'] ?? ''));
if($thumb === '' || !filter_var($thumb, FILTER_VALIDATE_URL)) {
    $thumb = $url;
}

picui_result(200, '上传成功！', [
    'path'      => $url,
    'url'       => $url,
    'thumbnail' => $thumb,
]);
