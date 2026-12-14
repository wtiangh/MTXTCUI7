<?php
/**
 * @file tuchuang.php
 * @description tuchuang 图床上传适配器（tuchuang.cloud，免登录、无需 API Key）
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

function tuchuang_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    tuchuang_result(201, '未收到上传文件');
}
// 站点游客上限为 10,240,000 字节
if($size <= 0 || $size > 10240000) {
    tuchuang_result(201, '文件大小超出限制！tuchuang 单文件最大 10MB');
}
if(@getimagesize($tmp) === false) {
    tuchuang_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];
if(!in_array($extension, $allowedExtensions, true)) {
    tuchuang_result(201, 'tuchuang 仅支持 JPG、PNG、GIF、BMP、WebP 格式');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

// 网页上传要求 fp 指纹头；随机 32 位访客 ID 即可
$fp = bin2hex(random_bytes(16));
$postFields = [
    'file' => new CURLFile($tmp, $mime, $file),
];

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://api.tuchuang.cloud/users/upload',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $postFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 90,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Origin: https://www.tuchuang.cloud',
        'Referer: https://www.tuchuang.cloud/',
        'fp: ' . $fp,
    ],
]);
curl_setup_ssl($ch);
$response = curl_exec($ch);
$curlErr  = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($response === false || trim((string)$response) === '') {
    tuchuang_result(201, '连接 tuchuang 失败：' . ($curlErr ?: '空响应') . ' [HTTP ' . $httpCode . ']');
}

$data = json_decode((string)$response, true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags((string)$response)), 0, 200);
    tuchuang_result(201, 'tuchuang 返回了无法解析的响应 [HTTP ' . $httpCode . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if((int)($data['code'] ?? -1) !== 0) {
    $msg = trim((string)($data['message'] ?? ''));
    tuchuang_result(201, 'tuchuang 上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$url = trim((string)($data['data']['url'] ?? ''));
if($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
    tuchuang_result(201, 'tuchuang 上传成功，但未返回图片地址');
}

tuchuang_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
