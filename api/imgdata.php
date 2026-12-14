<?php
/**
 * @file api/imgdata.php
 * @description ImgURL 图床上传适配器（imgdata.cn，网页匿名上传，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

@set_time_limit(180);
@ignore_user_abort(true);

function imgdata_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const IMGDATA_MAX_SIZE = 5242880;   // 5MB，游客单图上限
const IMGDATA_SITE     = 'https://www.imgdata.cn';

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    imgdata_result(201, '未收到上传文件');
}
if($size <= 0 || $size > IMGDATA_MAX_SIZE) {
    imgdata_result(201, '文件大小超出限制！ImgURL 图床单文件最大 5MB');
}
if(@getimagesize($tmp) === false) {
    imgdata_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
if(!in_array($extension, $allowedExtensions, true)) {
    imgdata_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// 本次会话 Cookie（网页端会下发会话，上传时需带上保持上下文一致）
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'imgdata_' . bin2hex(random_bytes(8)) . '.txt';
$cookies   = [];
$cookieStr = static function() use (&$cookies): string {
    $pairs = [];
    foreach($cookies as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }
    return implode('; ', $pairs);
};

$request = static function(string $url, array|string|null $postFields, array $headers, int $timeout) use ($userAgent, $cookieJar, &$cookies): array {
    $ch = curl_init();
    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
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

// ---------- 1) 打开首页建立会话，同时解析动态存储引擎（storage 单选值） ----------
$home = $request(IMGDATA_SITE . '/', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], 30);

if($home['body'] === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    imgdata_result(201, '连接 ImgURL 图床失败：' . ($home['err'] !== '' ? $home['err'] : '空响应') . ' [HTTP ' . $home['code'] . ']');
}

// 页面按存储引擎生成上传路由 /upload/{storage}，默认 localhost
$storage = 'localhost';
if(preg_match('#name\s*=\s*[\'"]storage[\'"]\s+value\s*=\s*[\'"]([a-z0-9_-]+)[\'"][^>]*checked#i', $home['body'], $m)
   || preg_match('#name\s*=\s*[\'"]storage[\'"]\s+value\s*=\s*[\'"]([a-z0-9_-]+)[\'"]#i', $home['body'], $m)) {
    $storage = strtolower($m[1]);
}

// ---------- 2) 网页粘贴上传接口：POST /upload/parse（字段 name + content(base64)） ----------
$imageContent = @file_get_contents($tmp);
if($imageContent === false || $imageContent === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    imgdata_result(201, '读取临时文件失败');
}

$upload = $request(IMGDATA_SITE . '/upload/parse', http_build_query([
    'name'    => 'imgurl',
    'content' => base64_encode($imageContent),
]), [
    'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
    'Accept: application/json, text/javascript, */*; q=0.01',
    'X-Requested-With: XMLHttpRequest',
    'Origin: ' . IMGDATA_SITE,
    'Referer: ' . IMGDATA_SITE . '/',
    'Cookie: ' . $cookieStr(),
], 120);

unset($imageContent);

// /upload/parse 不可用时回退到首页拖拽上传接口 /upload/{storage}（multipart）
if($upload['code'] !== 200 || $upload['body'] === '') {
    $upload = $request(IMGDATA_SITE . '/upload/' . $storage, [
        'file' => new CURLFile($tmp, $mime, $file),
        'name' => 'imgurl',
    ], [
        'Accept: application/json, text/javascript, */*; q=0.01',
        'X-Requested-With: XMLHttpRequest',
        'Origin: ' . IMGDATA_SITE,
        'Referer: ' . IMGDATA_SITE . '/',
        'Cookie: ' . $cookieStr(),
    ], 120);
}

if(is_file($cookieJar)) { @unlink($cookieJar); }

if($upload['body'] === '') {
    imgdata_result(201, '连接 ImgURL 图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

$data = json_decode($upload['body'], true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags($upload['body'])), 0, 200);
    imgdata_result(201, 'ImgURL 图床返回了无法解析的响应 [HTTP ' . $upload['code'] . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if((int)($data['code'] ?? 0) !== 200) {
    $msg = trim((string)($data['msg'] ?? ($data['message'] ?? '')));
    if($upload['code'] === 413) {
        $msg = '文件大小超过 ImgURL 图床限制（5MB）';
    }
    imgdata_result(201, 'ImgURL 图床上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$url = trim((string)($data['url'] ?? ''));
if($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
    imgdata_result(201, 'ImgURL 图床上传成功，但未返回图片地址');
}

imgdata_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
