<?php
/**
 * @file api/remit.php
 * @description Remit 图床上传适配器（img.remit.ee，网页匿名上传）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

function remit_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    remit_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 20 * 1024 * 1024) {
    remit_result(201, '文件大小超出限制！Remit 图床单文件最大 20MB');
}
if(@getimagesize($tmp) === false) {
    remit_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'];
if(!in_array($extension, $allowedExtensions, true)) {
    remit_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、TIFF 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

// 每次上传动态生成 v1 指纹，避免固定参数过期
$fingerprintSeed = implode('|', [
    'remit-upload-v1',
    (string)($_SERVER['HTTP_USER_AGENT'] ?? 'cli'),
    (string)PHP_OS,
    (string)time(),
    bin2hex(random_bytes(16)),
]);
$fingerprint = 'v1:' . hash('sha256', $fingerprintSeed);

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://img.remit.ee/api/upload',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => ['file' => new CURLFile($tmp, $mime, $file)],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 120,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'x-upload-fingerprint: ' . $fingerprint,
        'Origin: https://img.remit.ee',
        'Referer: https://img.remit.ee/',
    ],
]);
curl_setup_ssl($ch);
$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    remit_result(201, '连接 Remit 图床失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$data = json_decode((string)$response, true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    remit_result(201, 'Remit 返回了无法解析的响应 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if(empty($data['success'])) {
    $msg = trim((string)($data['error'] ?? ($data['message'] ?? '')));
    if($httpCode === 429) {
        remit_result(201, 'Remit 上传频率超限，请稍后重试');
    }
    remit_result(201, 'Remit 上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$shortUrl  = trim((string)($data['shortUrl'] ?? ''));
$directUrl = trim((string)($data['directUrl'] ?? ''));

$url = '';
if($shortUrl !== '') {
    $url = (strpos($shortUrl, 'http') === 0) ? $shortUrl : ('https://img.remit.ee/' . ltrim($shortUrl, '/'));
} elseif($directUrl !== '') {
    $url = (strpos($directUrl, 'http') === 0) ? $directUrl : ('https://img.remit.ee/' . ltrim($directUrl, '/'));
}

if($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
    remit_result(201, 'Remit 上传成功，但未返回图片地址');
}

remit_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
