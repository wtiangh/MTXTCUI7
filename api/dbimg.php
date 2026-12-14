<?php
/**
 * @file dbimg.php
 * @description DBIMG 图床上传适配器（dbimg.app，免登录、无需 API Key）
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

function dbimg_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    dbimg_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 75 * 1024 * 1024) {
    dbimg_result(201, '文件大小超出限制！最大只能上传 75MB 的文件');
}
if(@getimagesize($tmp) === false) {
    dbimg_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'jpe', 'jfif', 'png', 'apng', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'ico', 'cur'];
if(!in_array($extension, $allowedExtensions, true)) {
    dbimg_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、TIFF、ICO 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg' || $extension === 'jpe' || $extension === 'jfif') ? 'jpeg' : $extension);
}

$postFields = [
    'file'     => new CURLFile($tmp, $mime, $file),
    // 关闭公共图库展示
    'isPublic' => 'false',
];

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://dbimg.app/api/upload',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $postFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 120,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json, text/plain, */*',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
        'X-Requested-With: XMLHttpRequest',
        'Origin: https://dbimg.app',
        'Referer: https://dbimg.app/en',
    ],
]);
curl_setup_ssl($ch);

$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    dbimg_result(201, '连接 DBIMG 失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$data = json_decode((string)$response, true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    dbimg_result(201, 'DBIMG 返回了无法解析的响应 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if($httpCode === 401 || isset($data['code']) && $data['code'] === 'api-key-required') {
    dbimg_result(201, 'DBIMG 拒绝了匿名上传，请稍后重试');
}

$url = trim((string)($data['mediaUrl'] ?? ''));
if($url === '') {
    $direct = trim((string)($data['directUrl'] ?? ''));
    if($direct !== '' && preg_match('#^https?://#i', $direct)) {
        $url = $direct;
    }
}
if($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
    $msg = trim((string)($data['error'] ?? ($data['message'] ?? '')));
    dbimg_result(201, 'DBIMG 上传失败：' . ($msg !== '' ? $msg : '未返回图片地址'));
}

$share = trim((string)($data['shareUrl'] ?? ''));
if($share !== '' && strpos($share, '/') === 0) {
    $share = 'https://dbimg.app' . $share;
}

dbimg_result(200, '上传成功！', [
    'path'  => $url,
    'url'   => $url,
    'page'  => $share,
]);
