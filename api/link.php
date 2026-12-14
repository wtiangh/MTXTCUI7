<?php
/**
 * @file link.php
 * @description LINK 图床上传适配器（imgto.link，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 令牌获取 + 预签名 + 分片上传多阶段，放宽执行时长并按剩余预算收敛各阶段超时
@set_time_limit(180);
@ignore_user_abort(true);
$scriptDeadline = microtime(true) + 165.0;

function link_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 获取/刷新 LINK 匿名访客令牌。
 * 令牌由网站 /api/auth/anonymous 动态签发，避免写死参数失效。
 */
function link_get_token(bool $force = false): string {
    $cacheFile = sys_get_temp_dir() . '/imgto_link_token_' . md5(__DIR__) . '.json';
    // 令牌有效期：上游匿名令牌会过期，缓存若不校验时间会一直复用失效令牌，
    // 导致该接口在上游轮换后永久失败且无自愈能力
    $ttl = 1800;
    if(!$force && is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if(is_array($cached) && !empty($cached['token']) && is_string($cached['token'])) {
            $created = isset($cached['created']) ? (int)$cached['created'] : 0;
            // created 缺失视为旧格式缓存，直接视为过期以强制刷新
            if($created > 0 && (time() - $created) < $ttl) {
                return $cached['token'];
            }
        }
    }
    $fingerprint = bin2hex(random_bytes(16));
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => 'https://imgto.link/api/auth/anonymous',
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['fingerprint' => $fingerprint]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Origin: https://imgto.link',
            'Referer: https://imgto.link/zh-CN/free-image-hosting',
            'Expect:',
        ],
    ]);
    curl_setup_ssl($ch);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if($resp === false || trim((string)$resp) === '') {
        return '';
    }
    $data = json_decode((string)$resp, true);
    $token = '';
    if(is_array($data)) {
        $token = trim((string)($data['data']['token'] ?? ($data['token'] ?? ($data['data']['anonymousId'] ?? ''))));
    }
    if($token === '') {
        return '';
    }
    @file_put_contents($cacheFile, json_encode(['token' => $token, 'created' => time()]), LOCK_EX);
    return $token;
}

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    link_result(201, '未收到上传文件');
}
if($size <= 0 || $size > 5 * 1024 * 1024) {
    link_result(201, '文件大小超出限制！LINK 图床单文件最大 5MB');
}
if(@getimagesize($tmp) === false) {
    link_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
if(!in_array($extension, $allowedExtensions, true)) {
    link_result(201, 'LINK 仅支持 JPG、PNG、GIF、WebP、AVIF 格式');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$data = @file_get_contents($tmp);
if($data === false || $data === '') {
    link_result(201, '读取上传文件失败');
}

$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$token = link_get_token();
if($token === '') {
    link_result(201, 'LINK 匿名访客令牌获取失败，请稍后重试');
}
$cookie = 'imgto_link_anonymous_id=' . $token;
$apiHeaders = [
    'Accept: application/json',
    'Origin: https://imgto.link',
    'Referer: https://imgto.link/zh-CN/free-image-hosting',
    'Cookie: ' . $cookie,
];

// 1. 获取预签名上传地址
$presignFields = [
    'filename'      => $file,
    'fileSize'      => (string)$size,
    'contentType'   => $mime,
    'fileKey'       => $file,
    'directoryPath' => '',
    'anonymousId'   => $token,
];
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://imgto.link/api/v1/upload/presigned',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $presignFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => (int)max(12, min(40, $scriptDeadline - microtime(true))),
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => array_merge($apiHeaders, ['Expect:']),
]);
curl_setup_ssl($ch);
$presignResp = curl_exec($ch);
$presignErr  = curl_error($ch);
$presignCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($presignResp === false || trim((string)$presignResp) === '') {
    link_result(201, '连接 LINK 图床失败：' . ($presignErr ?: '空响应') . ' [HTTP ' . $presignCode . ']');
}
$presign = json_decode((string)$presignResp, true);
if(!is_array($presign)) {
    link_result(201, 'LINK 预签名返回异常 [HTTP ' . $presignCode . ']');
}
// 预签名被拒（令牌过期 / 无效）时强制刷新令牌并重试一次，实现自愈。
// 必须在「非 200 直接返回」之前处理，否则该分支永远不可达
if((int)($presign['code'] ?? -1) !== 200) {
    $code = (int)($presign['code'] ?? -1);
    $retried = false;
    if($code === 401 || $code === 403 || $code === 400) {
        $newToken = link_get_token(true);
        if($newToken !== '') {
            $presignFields['anonymousId'] = $newToken;
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => 'https://imgto.link/api/v1/upload/presigned',
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $presignFields,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => (int)max(12, min(40, $scriptDeadline - microtime(true))),
                CURLOPT_ENCODING       => '',
                CURLOPT_USERAGENT      => $ua,
                CURLOPT_HTTPHEADER     => array_merge($apiHeaders, ['Expect:']),
            ]);
            curl_setup_ssl($ch);
            $retryResp = curl_exec($ch);
            unset($ch);
            $retry = json_decode((string)$retryResp, true);
            if(is_array($retry)) { $presign = $retry; $retried = true; }
        }
    }
    if(!$retried || (int)($presign['code'] ?? -1) !== 200) {
        $msg = trim((string)($presign['message'] ?? ''));
        link_result(201, 'LINK 预签名失败：' . ($msg !== '' ? $msg : '未知错误'));
    }
}

$uploadUrl = trim((string)($presign['data']['uploadUrl'] ?? ''));
$key       = trim((string)($presign['data']['key'] ?? ''));
$expiresAt = trim((string)($presign['data']['expiresAt'] ?? ''));
if($uploadUrl === '' || $key === '' || !filter_var($uploadUrl, FILTER_VALIDATE_URL)) {
    link_result(201, 'LINK 未返回有效的上传地址');
}

// 2. 上传文件到预签名地址
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => $uploadUrl,
    CURLOPT_CUSTOMREQUEST  => 'PUT',
    CURLOPT_POSTFIELDS     => $data,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => (int)max(15, min(90, $scriptDeadline - microtime(true))),
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: ' . $mime,
        'Content-Length: ' . strlen($data),
    ],
]);
curl_setup_ssl($ch);
$putResp = curl_exec($ch);
$putErr  = curl_error($ch);
$putCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($putCode < 200 || $putCode >= 300) {
    link_result(201, 'LINK 文件上传失败：' . ($putErr ?: 'HTTP ' . $putCode));
}

// 3. 保存文件记录并获取公开链接
$saveFields = [
    'key'         => $key,
    'filename'    => $file,
    'fileSize'    => (string)$size,
    'size'        => (string)$size,
    'mimetype'    => $mime,
    'expiresAt'   => $expiresAt,
    'directoryId' => '',
    'anonymousId' => $token,
];
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://imgto.link/api/v1/files/save',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $saveFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 40,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $ua,
    CURLOPT_HTTPHEADER     => array_merge($apiHeaders, ['Expect:']),
]);
curl_setup_ssl($ch);
$saveResp = curl_exec($ch);
$saveErr  = curl_error($ch);
$saveCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
unset($ch);

if($saveResp === false || trim((string)$saveResp) === '') {
    link_result(201, 'LINK 保存文件记录失败：' . ($saveErr ?: '空响应') . ' [HTTP ' . $saveCode . ']');
}
$save = json_decode((string)$saveResp, true);
if(!is_array($save)) {
    link_result(201, 'LINK 保存记录返回异常 [HTTP ' . $saveCode . ']');
}
if((int)($save['code'] ?? -1) !== 200) {
    $msg = trim((string)($save['message'] ?? ''));
    link_result(201, 'LINK 保存记录失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$url = trim((string)($save['data']['publicPath'] ?? ''));
if($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
    link_result(201, 'LINK 上传成功，但未返回图片地址');
}

link_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
