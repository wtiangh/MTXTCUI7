<?php
/**
 * @file api/z2m.php
 * @description z2m 图床上传适配器（pic.z2m.store，网页匿名上传，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 大文件转发耗时较长，放宽脚本执行时长
@set_time_limit(300);
@ignore_user_abort(true);

// 全局时间预算：首页 + 最多 3 个入口 JS + 上传，各阶段超时按剩余预算动态收敛。
// 若按静态值叠加（40+40×3+300=460s）会突破 set_time_limit 而被强制中断，
// 表现为返回空白 JSON 而非错误提示
$scriptDeadline = microtime(true) + 285.0;

function z2m_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const Z2M_MAX_SIZE = 5242880; // 5MB
const Z2M_SITE     = 'https://pic.z2m.store';

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    z2m_result(201, '未收到上传文件');
}
if($size <= 0 || $size > Z2M_MAX_SIZE) {
    z2m_result(201, '文件大小超出限制！z2m 图床单文件最大 5MB');
}
if(@getimagesize($tmp) === false) {
    z2m_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
// 上游底层为 imgur 存储，实测不支持 WebP / BMP，仅接受 JPG / PNG / GIF
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
if(!in_array($extension, $allowedExtensions, true)) {
    z2m_result(201, '只允许上传 JPG、PNG、GIF 格式的图片（z2m 图床不支持 WebP / BMP）');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

/* ---------- 1) 建立会话并抓取首页，读取动态上传端点 ----------
 * 网页端 uploadAPI 由 location.origin + '/upload' 动态拼接，
 * 同时从 HTML 中解析运行时配置（AcceptTypes / MaxSize 等）作为兜底校验
 */
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'z2m_' . bin2hex(random_bytes(8)) . '.txt';

/**
 * @param string|null        $url
 * @param array|string|null  $postFields
 */
$request = static function(?string $url, array|string|null $postFields, array $headers, int $timeout) use ($userAgent, $cookieJar): array {
    $ch = curl_init();
    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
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

$home = $request(Z2M_SITE . '/', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], (int)max(8, min(40, $scriptDeadline - microtime(true))));

if($home['body'] === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    z2m_result(201, '连接 z2m 图床失败：' . ($home['err'] !== '' ? $home['err'] : '空响应') . ' [HTTP ' . $home['code'] . ']');
}

/* 动态配置解析：该站为 Vite SPA，运行时配置（上传端点 / 大小上限 / 白名单类型）
 * 打包在 /assets/index-*.js 中，HTML 内不含。先扫 HTML，再按需拉取入口 JS 扫描
 */
$configSources = [$home['body']];
$entryScripts  = [];
if(preg_match_all('#<script[^>]+src="(/assets/[^"]+\.js)"#i', $home['body'], $m)) {
    $entryScripts = array_slice(array_unique($m[1]), 0, 3);
}
foreach($entryScripts as $scriptPath) {
    // 按剩余预算收敛，避免 3 个 JS × 40s 在上传前就耗尽执行时间
    $remainJs = $scriptDeadline - microtime(true);
    if($remainJs < 10) { break; }
    $script = $request(Z2M_SITE . $scriptPath, null, [
        'Accept: */*',
        'Referer: ' . Z2M_SITE . '/',
    ], (int)min(40, $remainJs));
    if($script['body'] !== '') {
        $configSources[] = $script['body'];
    }
}
$configText = implode("\n", $configSources);

// 动态解析上传端点：优先「站点 origin + 配置中的上传路径」，兜底站点固定路径
$uploadPath = '/upload';
if(preg_match('#upload(?:API|Url|Endpoint|Path)?["\']?\s*[:=]\s*["\']([^"\']{1,60})["\']#i', $configText, $m)) {
    $candidate = trim($m[1]);
    if($candidate !== '' && ($candidate[0] === '/' || strpos($candidate, 'http') === 0 || strpos($candidate, '//') === 0)) {
        $uploadPath = $candidate;
    }
}
if(strpos($uploadPath, '//') === 0) {
    $uploadEndpoint = 'https:' . $uploadPath;
} elseif(strpos($uploadPath, 'http') === 0) {
    $uploadEndpoint = $uploadPath;
} else {
    $uploadEndpoint = Z2M_SITE . '/' . ltrim($uploadPath, '/');
}

// 解析声明的单文件大小上限，与常量取较小值，避免上游调整后误传
$maxSize = Z2M_MAX_SIZE;
if(preg_match('#MaxSize["\']?\s*[:=]\s*["\']?(\d+(?:\.\d+)?)#i', $configText, $m)) {
    $value = (float)$m[1];
    // 大于 100 视为字节数，否则视为 MB
    $declared = $value > 100 ? (int)$value : (int)round($value * 1048576);
    // 直接采用站点声明值（放宽或收紧都跟随），并设 100MB 上界防止异常值导致上限失控
    if($declared > 0 && $declared <= 104857600) { $maxSize = $declared; }
}
if($size > $maxSize) {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    z2m_result(201, '文件大小超出限制！z2m 图床单文件最大 ' . round($maxSize / 1048576, 2) . 'MB');
}

// ---------- 2) 提交上传（字段对齐网页：FormData file） ----------
// 上传超时按剩余预算收敛，保证不会突破 set_time_limit 而被强制中断
$upload = $request($uploadEndpoint, [
    'file' => new CURLFile($tmp, $mime, $file),
], [
    'Accept: application/json, text/plain, */*',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Origin: ' . Z2M_SITE,
    'Referer: ' . Z2M_SITE . '/',
], (int)max(15, min(300, $scriptDeadline - microtime(true))));

if(is_file($cookieJar)) { @unlink($cookieJar); }

if($upload['body'] === '') {
    z2m_result(201, '连接 z2m 图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

$data = json_decode($upload['body'], true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags($upload['body'])), 0, 200);
    z2m_result(201, 'z2m 图床返回了无法解析的响应 [HTTP ' . $upload['code'] . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

// 网页端判定：status === 200 && success === true && data 存在
if(empty($data['success']) || empty($data['data']) || !is_array($data['data'])) {
    if($upload['code'] === 413) {
        z2m_result(201, '文件大小超过 z2m 图床限制（5MB）');
    }
    $msg = trim((string)($data['error'] ?? ($data['message'] ?? ($data['data']['error'] ?? ''))));
    z2m_result(201, 'z2m 图床上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

/* ---------- 3) 组装分发地址 ----------
 * 上游返回的 link 指向 i.imgur.com（部分网络不可直连），
 * 网页端会改写为「站点域名 + /v2/ + link 末段」走自身分发，此处保持一致
 */
$link = trim((string)($data['data']['link'] ?? ''));
$url  = '';
if($link !== '') {
    $segments = explode('/', rtrim($link, '/'));
    $id = trim((string)end($segments));
    if($id !== '') {
        $url = Z2M_SITE . '/v2/' . $id;
    }
}
// 兜底：无 link 时尝试直接使用上游字段
if($url === '') {
    foreach(['url', 'direct_link', 'path'] as $field) {
        $candidate = trim((string)($data['data'][$field] ?? ''));
        if($candidate !== '') { $url = $candidate; break; }
    }
}
if($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
    z2m_result(201, 'z2m 图床上传成功，但未返回图片地址');
}

z2m_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
