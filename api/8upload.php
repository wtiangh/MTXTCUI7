<?php
/**
 * @file 8upload.php
 * @description 8upload 图床上传适配器（8upload.com，免登录、无需 API Key）
 * @author AI
 * @version 1.6.6
 * @date 2026-12-09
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

function eightupload_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    eightupload_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 12 * 1024 * 1024) {
    eightupload_result(201, '文件大小超出限制！8upload 单文件最大 12MB');
}
if(@getimagesize($tmp) === false) {
    eightupload_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'];
if(!in_array($extension, $allowedExtensions, true)) {
    eightupload_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、TIFF 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// ========== 步骤1：创建上传批次，获取 X-Batch-Token ==========
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://api.8upload.com/create-batch',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode(['count' => 1]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Accept: application/json',
        'Origin: https://8upload.com',
        'Referer: https://8upload.com/',
    ],
]);
curl_setup_ssl($ch);
$batchResp = curl_exec($ch);
$batchErr  = curl_error($ch);
$batchCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($batchResp === false || trim((string)$batchResp) === '') {
    eightupload_result(201, '连接 8upload 创建批次失败：' . ($batchErr ?: '空响应') . ' [HTTP ' . $batchCode . ']');
}
$batchData = json_decode((string)$batchResp, true);
$batchToken = is_array($batchData) ? (string)($batchData['token'] ?? '') : '';
if($batchToken === '') {
    $snippet = mb_substr(trim(strip_tags((string)$batchResp)), 0, 200);
    eightupload_result(201, '8upload 创建批次失败 [HTTP ' . $batchCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

// ========== 步骤2：上传图片（原始字节 + X-Batch-Token 头） ==========
$raw = file_get_contents($tmp);
if($raw === false) {
    eightupload_result(201, '读取上传文件失败');
}
$slug = random_name(12);

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://api.8upload.com/upload?slug=' . urlencode($slug) . '&batch_position=0',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $raw,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 90,
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'X-Batch-Token: ' . $batchToken,
        'Content-Type: ' . $mime,
        'Accept: application/json',
        'Origin: https://8upload.com',
        'Referer: https://8upload.com/',
    ],
]);
curl_setup_ssl($ch);
$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    eightupload_result(201, '连接 8upload 上传失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$decoded = json_decode((string)$response, true);
$direct = is_array($decoded) ? (string)($decoded['data']['url'] ?? ($decoded['data']['display_url'] ?? '')) : '';

if($direct === '' || !filter_var($direct, FILTER_VALIDATE_URL)) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    eightupload_result(201, '8upload 上传失败 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

eightupload_result(200, '上传成功！', [
    'path' => $direct,
    'url'  => $direct,
]);
