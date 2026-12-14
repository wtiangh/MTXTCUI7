<?php
/**
 * @file api/uploads.php
 * @description uploads 图床上传适配器（uploads.tw，网页匿名上传，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 大文件上传耗时较长，放宽脚本执行时长（最多 10 分钟）
@set_time_limit(600);
@ignore_user_abort(true);

function uploads_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const UPLOADS_MAX_SIZE = 52428800; // 50MB，网页端图片上限
const UPLOADS_SITE     = 'https://uploads.tw';

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    uploads_result(201, '未收到上传文件');
}
if($size <= 0 || $size > UPLOADS_MAX_SIZE) {
    uploads_result(201, '文件大小超出限制！uploads 图床单文件最大 50MB');
}
if(@getimagesize($tmp) === false) {
    uploads_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
if(!in_array($extension, $allowedExtensions, true)) {
    uploads_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、AVIF 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// 同一会话贯穿：首页取 CSRF → 提交上传
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'uploads_' . bin2hex(random_bytes(8)) . '.txt';
$cookies   = [];
$cookieStr = static function() use (&$cookies): string {
    $pairs = [];
    foreach($cookies as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }
    return implode('; ', $pairs);
};

$request = static function(string $url, ?array $postFields, array $headers, int $timeout) use ($userAgent, $cookieJar, &$cookies): array {
    $ch = curl_init();
    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADERFUNCTION => static function($ch, string $header) use (&$cookies): int {
            if(stripos($header, 'set-cookie:') === 0) {
                $pair = explode(';', trim(substr($header, 11)))[0];
                $kv   = explode('=', $pair, 2);
                if(count($kv) === 2) {
                    $cookies[trim($kv[0])] = trim($kv[1]);
                }
            }
            return strlen($header);
        },
    ];
    if($postFields !== null) {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = $postFields;
    }
    curl_setopt_array($ch, $options);
    curl_setup_ssl($ch);
    $body     = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    unset($ch);
    return ['body' => (string)$body, 'code' => $httpCode, 'err' => $curlErr];
};

// ---------- 1) 建立会话，抓取页面 CSRF Token（ups.tw 为 64 位动态 token） ----------
$home = $request(UPLOADS_SITE . '/', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], 40);

if($home['body'] === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    uploads_result(201, '连接 uploads 图床失败：' . ($home['err'] !== '' ? $home['err'] : '空响应') . ' [HTTP ' . $home['code'] . ']');
}

$token = '';
// 先定位整个标签再取属性值：属性顺序与中间夹带的其它属性都不影响解析。
// 原写法要求 value/content 紧跟 id/name 之后，站点调整属性顺序即失效
if(preg_match_all('#<(?:input|meta)\b[^>]*>#i', $home['body'], $tags)) {
    foreach($tags[0] as $tag) {
        if(!preg_match('#(?:id|name)\s*=\s*["\']csrf[_-]?token["\']#i', $tag)) { continue; }
        if(preg_match('#(?:value|content)\s*=\s*["\']([^"\']+)["\']#i', $tag, $m) && trim($m[1]) !== '') {
            $token = trim($m[1]);
            break;
        }
    }
}

if($token === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    uploads_result(201, 'uploads 图床未返回 CSRF Token [HTTP ' . $home['code'] . ']');
}

// ---------- 2) 提交上传（字段对齐网页：file/is_public/is_nsfw/csrf_token/title/description/tags/expires_in/album） ----------
$upload = $request(UPLOADS_SITE . '/api/upload.php', [
    'file'        => new CURLFile($tmp, $mime, $file),
    'is_public'   => '0',
    'is_nsfw'     => '0',
    'csrf_token'  => $token,
    'title'       => '',
    'description' => '',
    'tags'        => '',
    'expires_in'  => '',
    'album'       => '',
], [
    'Accept: application/json, text/plain, */*',
    'X-Requested-With: XMLHttpRequest',
    'Origin: ' . UPLOADS_SITE,
    'Referer: ' . UPLOADS_SITE . '/',
    'Cookie: ' . $cookieStr(),
], 300);

if(is_file($cookieJar)) { @unlink($cookieJar); }

if($upload['body'] === '') {
    uploads_result(201, '连接 uploads 图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

$data = json_decode($upload['body'], true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags($upload['body'])), 0, 200);
    uploads_result(201, 'uploads 图床返回了无法解析的响应 [HTTP ' . $upload['code'] . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if(empty($data['ok'])) {
    $msg = trim((string)($data['error'] ?? ($data['msg'] ?? '')));
    if($upload['code'] === 413) {
        $msg = '文件大小超过 uploads 图床限制（50MB）';
    } elseif($upload['code'] === 429) {
        $msg = '上传过于频繁，请稍后重试';
    }
    uploads_result(201, 'uploads 图床上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

// 优先取原图直链 raw_url（R2 源站，不经 WebP 转码展示页）
$url = trim((string)($data['raw_url'] ?? ''));
if($url === '') {
    $url = trim((string)($data['url'] ?? ''));
}
if($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
    uploads_result(201, 'uploads 图床上传成功，但未返回图片地址');
}

uploads_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
