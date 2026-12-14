<?php
/**
 * @file api/521.php
 * @description 521图床上传适配器（https://521.im/）
 *              免登录匿名上传，无需 API Key。
 *              采用网页端原生上传逻辑：表单直传 index.php（字段名 file），
 *              服务端返回 JSON {success, message, url}。
 *              站点不校验任何动态令牌，但每次上传仍会先访问首页建立会话，
 *              以便沿用它可能下发的 Cookie / 会话上下文；同时实时读取
 *              页面声明的 MAX_BYTES 与格式白名单，站点调整限制后自动跟随。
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

// 全局时间预算：整个脚本（首页探测 + 上传）必须在 set_time_limit 内完成，
// 各阶段超时按此处剩余时间动态收敛，避免超限被强制中断而返回空白 JSON
$scriptDeadline = microtime(true) + 168.0;

function i521_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const I521_SITE      = 'https://521.im';
const I521_MAX_SIZE  = 10485760; // 10MB，页面 MAX_BYTES = 10485760 兜底值
const I521_MIN_SIDE  = 32;       // 页面 MIN_W / MIN_H 兜底值

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    i521_result(201, '未收到上传文件');
}

$imageInfo = @getimagesize($tmp);
if($imageInfo === false) {
    i521_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if($extension === '') {
    $extMap = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp', IMAGETYPE_BMP => 'bmp'];
    $extension = $extMap[$imageInfo[2]] ?? 'png';
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'i521_' . bin2hex(random_bytes(8)) . '.txt';
$cleanup = static function() use ($cookieJar): void {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
};

/**
 * @param array|string|null $postFields
 * @return array{body: string, code: int, err: string}
 */
$request = static function(string $url, array|string|null $postFields, array $headers, int $timeout, bool $follow = true) use ($userAgent, $cookieJar): array {
    $ch = curl_init();
    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_HTTPHEADER     => $headers,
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

// ---------- 1) 建立会话并实时读取页面声明的限制（不依赖写死值） ----------
$maxSize   = I521_MAX_SIZE;
$minSide   = I521_MIN_SIDE;
$allowed   = ['jpg', 'jpeg', 'png', 'webp'];

$page = $request(I521_SITE . '/', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], (int)max(8, min(45, $scriptDeadline - microtime(true))));

// 首页仅用于读取站点声明的限制（本接口无需任何令牌），探测失败不应阻断上传，
// 此时沿用内置兜底值继续提交，避免因首页临时不可用导致整体不可用
$html = $page['body'];

// 大小上限：var MAX_BYTES = 10485760; / file.size > 10 * 1024 * 1024
// 直接采用页面声明值（不论放宽或收紧），确保站点调整限制后本接口自动跟随；
// 仅在页面解析不到或值非法时才沿用内置兜底值。上界用于防止异常值导致上限失控
if(preg_match('#MAX_BYTES\s*=\s*(\d+)#i', $html, $m)) {
    $bytes = (int)$m[1];
    if($bytes > 0 && $bytes <= 104857600) { $maxSize = $bytes; } // ≤100MB
} elseif(preg_match('#file\.size\s*>\s*(\d+)\s*\*\s*1024\s*\*\s*1024#i', $html, $m)) {
    $bytes = (int)$m[1] * 1048576;
    if($bytes > 0 && $bytes <= 104857600) { $maxSize = $bytes; }
}

// 最小边长：var MIN_W = 32; var MIN_H = 32;
// 同上，直接跟随页面声明值（取两者中较大者用于统一校验）
if(preg_match('#MIN_W\s*=\s*(\d+)#i', $html, $m)) {
    $w = (int)$m[1];
    if($w > 0) { $minSide = $w; }
}
if(preg_match('#MIN_H\s*=\s*(\d+)#i', $html, $m)) {
    $h = (int)$m[1];
    if($h > $minSide) { $minSide = $h; }
}

// 格式白名单：/^image\/(jpeg|png|webp)$/i
$fromPage = [];
if(preg_match('#\^image\\\\?/\(([^)]+)\)#i', $html, $m)) {
    foreach(explode('|', $m[1]) as $ext) {
        $ext = strtolower(trim($ext));
        if($ext === 'jpeg' || $ext === 'jpg') {
            foreach(['jpg', 'jpeg'] as $one) {
                if(!in_array($one, $fromPage, true)) { $fromPage[] = $one; }
            }
        } elseif($ext !== '' && preg_match('#^[a-z0-9]{2,5}$#', $ext) && !in_array($ext, $fromPage, true)) {
            $fromPage[] = $ext;
        }
    }
}
// 兜底：解析 accept 属性
if($fromPage === [] && preg_match('#accept="([^"]+)"#i', $html, $m)) {
    foreach(explode(',', $m[1]) as $type) {
        $type = strtolower(trim($type));
        if(strpos($type, 'image/') === 0) {
            $ext = substr($type, 6);
            if($ext === 'jpeg') { $ext = 'jpg'; }
            if($ext !== '' && $ext !== '*' && !in_array($ext, $fromPage, true)) {
                $fromPage[] = $ext;
                if($ext === 'jpg') { $fromPage[] = 'jpeg'; }
            }
        }
    }
}
if($fromPage !== []) { $allowed = array_values(array_unique($fromPage)); }

if($size > $maxSize) {
    $cleanup();
    i521_result(201, '文件大小超出限制！521图床单文件最大 ' . round($maxSize / 1048576, 2) . 'MB');
}
if(isset($imageInfo[0], $imageInfo[1]) && ($imageInfo[0] < $minSide || $imageInfo[1] < $minSide)) {
    $cleanup();
    i521_result(201, '图片尺寸过小，宽高均需不小于 ' . $minSide . 'px');
}
if(!in_array($extension, $allowed, true)) {
    $cleanup();
    i521_result(201, '只允许上传 ' . implode('、', array_map('strtoupper', array_unique($allowed))) . ' 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = (string)($imageInfo['mime'] ?? 'image/png');
}

// ---------- 2) 按网页端逻辑提交：POST index.php，字段名 file ----------
// 单次超时按剩余预算收敛：固定写 150s 会超出 set_time_limit，
// 被 PHP 强制中断后返回空白而非错误提示
$upload = $request(I521_SITE . '/index.php', [
    'file' => new CURLFile($tmp, $mime, 'image.' . $extension),
], [
    'Accept: application/json, text/plain, */*',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Origin: ' . I521_SITE,
    'Referer: ' . I521_SITE . '/',
    'X-Requested-With: XMLHttpRequest',
], (int)max(10, min(150, $scriptDeadline - microtime(true))), false);

$cleanup();

if($upload['body'] === '') {
    i521_result(201, '连接521图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

$data = json_decode($upload['body'], true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags($upload['body'])), 0, 180);
    i521_result(201, '521图床返回非 JSON 响应 [HTTP ' . $upload['code'] . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

// ---------- 3) 解析响应 {success, message, url} ----------
$pickUrl = static function(array $data): string {
    $candidates = [
        $data['url']              ?? '',
        $data['data']['url']      ?? '',
        $data['image']['url']     ?? '',
        $data['data']['links']['url'] ?? '',
    ];
    foreach($candidates as $candidate) {
        $candidate = trim((string)$candidate);
        if($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL) !== false) {
            return $candidate;
        }
    }
    return '';
};

$message = (string)($data['message'] ?? ($data['msg'] ?? ''));
if(isset($data['success']) && $data['success'] === true) {
    $url = $pickUrl($data);
    if($url !== '') {
        i521_result(200, '上传成功！', ['path' => $url, 'url' => $url]);
    }
    i521_result(201, '521图床返回成功但未取到图片地址');
}
$url = $pickUrl($data);
if($url !== '' && $message === '') {
    i521_result(200, '上传成功！', ['path' => $url, 'url' => $url]);
}

if($upload['code'] === 413) {
    i521_result(201, '文件大小超过521图床限制');
}
if($upload['code'] === 429) {
    i521_result(201, '521图床请求过于频繁，请稍后再试（429）');
}

i521_result(201, '521图床上传失败 [HTTP ' . $upload['code'] . ']：' . ($message !== '' ? $message : '未知错误'));
