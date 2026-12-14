<?php
/**
 * @file boltp.php
 * @description 闪电图床上传适配器（boltp.com，免登录、无需 API Key）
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

function boltp_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    boltp_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 7 * 1024 * 1024) {
    boltp_result(201, '文件大小超出限制！闪电图床单文件最大 7MB');
}
if(@getimagesize($tmp) === false) {
    boltp_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'];
if(!in_array($extension, $allowedExtensions, true)) {
    boltp_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP、TIFF 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// 获取游客分组与可用存储 ID
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://www.boltp.com/api/v2/group',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 3,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Referer: https://www.boltp.com/',
    ],
]);
curl_setup_ssl($ch);
$groupResp = curl_exec($ch);
$groupErr  = curl_error($ch);
$groupCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($groupResp === false || trim((string)$groupResp) === '') {
    boltp_result(201, '连接闪电图床失败：' . ($groupErr ?: '空响应') . ' [HTTP ' . $groupCode . ']');
}
$groupData = json_decode((string)$groupResp, true);
$storages  = $groupData['data']['storages'] ?? [];
$storageId = 0;
if(is_array($storages) && !empty($storages)) {
    $storageId = (int)($storages[0]['id'] ?? 0);
}
if($storageId <= 0) {
    boltp_result(201, '闪电图床未返回可用的游客存储');
}

$postFields = [
    'file'       => new CURLFile($tmp, $mime, $file),
    'storage_id' => (string)$storageId,
    // 游客分组不允许公开上传，关闭公共图库展示
    'is_public'  => '0',
];

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://www.boltp.com/api/v2/upload',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $postFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 90,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Origin: https://www.boltp.com',
        'Referer: https://www.boltp.com/',
    ],
]);
curl_setup_ssl($ch);
$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    boltp_result(201, '连接闪电图床失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$data = json_decode((string)$response, true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    boltp_result(201, '闪电图床返回了无法解析的响应 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if(($data['status'] ?? '') !== 'success') {
    $msg = trim((string)($data['message'] ?? ''));
    boltp_result(201, '闪电图床上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$url = trim((string)($data['data']['public_url'] ?? ''));
if($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
    boltp_result(201, '闪电图床上传成功，但未返回图片地址');
}

boltp_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
