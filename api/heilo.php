<?php
/**
 * @file api/heilo.php
 * @description 嘿咯图床上传适配器（heilo.cn，网页表单匿名上传，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 上传 + 结果页解析耗时较长，放宽脚本执行时长
@set_time_limit(300);
@ignore_user_abort(true);

// 全局时间预算：首页 + 上传 + 回访校验，各阶段超时按剩余预算动态收敛。
// 若按静态值叠加（40+300+20=360s）会突破 set_time_limit 而被强制中断，返回空白而非错误提示
$scriptDeadline = microtime(true) + 285.0;

function heilo_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const HEILO_MAX_SIZE = 10485760; // 10MB，网页端 data-max-size
const HEILO_SITE     = 'https://heilo.cn';

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    heilo_result(201, '未收到上传文件');
}
if($size <= 0 || $size > HEILO_MAX_SIZE) {
    heilo_result(201, '文件大小超出限制！嘿咯图床单文件最大 10MB');
}
if(@getimagesize($tmp) === false) {
    heilo_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
// 扩展名白名单在抓取首页后按 accept 属性动态确定（见下方 $allowedExtensions）
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// 同一会话贯穿：首页取 CSRF → 表单提交 → 结果页取直链
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'heilo_' . bin2hex(random_bytes(8)) . '.txt';
$cookies   = [];
$cookieStr = static function() use (&$cookies): string {
    $pairs = [];
    foreach($cookies as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }
    return implode('; ', $pairs);
};

/**
 * @param array|string|null $postFields
 */
$request = static function(string $url, array|string|null $postFields, array $headers, int $timeout, bool $follow = true) use ($userAgent, $cookieJar, &$cookies): array {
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

// ---------- 1) 建立会话，抓取动态 CSRF Token 与上传方式 ----------
$home = $request(HEILO_SITE . '/', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], (int)max(8, min(40, $scriptDeadline - microtime(true))));

if($home['body'] === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    heilo_result(201, '连接嘿咯图床失败：' . ($home['err'] !== '' ? $home['err'] : '空响应') . ' [HTTP ' . $home['code'] . ']');
}

$token = '';
// 先定位整个标签，再从中取属性值：属性顺序与中间夹带的其它属性都不影响解析，
// 避免因站点调整属性顺序或新增属性导致取不到 token
if(preg_match_all('#<(?:input|meta)\b[^>]*>#i', $home['body'], $tags)) {
    foreach($tags[0] as $tag) {
        if(!preg_match('#name\s*=\s*["\'](csrf[-_]token)["\']#i', $tag, $mn)) { continue; }
        if(preg_match('#(?:value|content)\s*=\s*["\']([^"\']+)["\']#i', $tag, $mv) && trim($mv[1]) !== '') {
            $token = trim($mv[1]);
            break;
        }
    }
}
if($token === '') {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    heilo_result(201, '嘿咯图床未返回 CSRF Token [HTTP ' . $home['code'] . ']');
}

// 上传方式：网页默认 third_party（第三方存储），跟随页面动态值
$uploadMethod = 'third_party';
if(preg_match_all('#<input\b[^>]*>#i', $home['body'], $tags)) {
    foreach($tags[0] as $tag) {
        if(!preg_match('#name\s*=\s*["\']upload_method["\']#i', $tag, $mn)) { continue; }
        if(preg_match('#value\s*=\s*["\']([^"\']+)["\']#i', $tag, $mv) && trim($mv[1]) !== '') {
            $uploadMethod = trim($mv[1]);
            break;
        }
    }
}

// 动态文件字段名：默认 images[]，在任意 type="file" 的 input 上取 name（属性顺序无关）
$fileField = 'images[]';
if(preg_match('#<input[^>]*type="file"[^>]*>#i', $home['body'], $m)) {
    if(preg_match('#name="([^"]+)"#i', $m[0], $mn) && trim($mn[1]) !== '') {
        $fileField = trim($mn[1]);
    }
} elseif(preg_match('#<input[^>]*name="([^"]*)"[^>]*type="file"#i', $home['body'], $m)) {
    $fileField = trim($m[1]);
}

// 动态解析允许的图片扩展名（对齐 input accept 属性）
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
if(preg_match('#accept="([^"]+)"#i', $home['body'], $m)) {
    $fromAccept = [];
    foreach(explode(',', $m[1]) as $type) {
        $type = strtolower(trim($type));
        if(strpos($type, 'image/') === 0) {
            $ext = substr($type, 6);
            if($ext === 'jpeg') { $ext = 'jpg'; }
            if($ext !== '' && !in_array($ext, $fromAccept, true)) {
                $fromAccept[] = $ext;
                if($ext === 'jpg') { $fromAccept[] = 'jpeg'; }
            }
        }
    }
    if($fromAccept !== []) { $allowedExtensions = $fromAccept; }
}

// 扩展名校验（白名单已按页面 accept 属性动态更新）
if(!in_array($extension, $allowedExtensions, true)) {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    heilo_result(201, '只允许上传 ' . implode('、', array_map('strtoupper', array_unique($allowedExtensions))) . ' 格式的图片');
}

// 页面声明的单文件上限（data-max-size 字节）
// 直接采用站点声明值（放宽或收紧都跟随），100MB 上界防止异常值导致上限失控
$maxSize = HEILO_MAX_SIZE;
if(preg_match('#data-max-size\s*=\s*["\'](\d+)["\']#i', $home['body'], $m)) {
    $declared = (int)$m[1];
    if($declared > 0 && $declared <= 104857600) { $maxSize = $declared; }
}
if($size > $maxSize) {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
    heilo_result(201, '文件大小超出限制！嘿咯图床单文件最大 ' . round($maxSize / 1048576, 2) . 'MB');
}

// ---------- 2) 提交表单上传（对齐网页：csrf_token + upload_method + images[]） ----------
$upload = $request(HEILO_SITE . '/', [
    'csrf_token'    => $token,
    'upload_method' => $uploadMethod,
    $fileField      => new CURLFile($tmp, $mime, $file),
], [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Origin: ' . HEILO_SITE,
    'Referer: ' . HEILO_SITE . '/',
    'Cookie: ' . $cookieStr(),
], (int)max(15, min(300, $scriptDeadline - microtime(true))), true);

if(is_file($cookieJar)) { @unlink($cookieJar); }

if($upload['body'] === '') {
    heilo_result(201, '连接嘿咯图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

// ---------- 3) 解析结果页：优先「本次上传的图片」区块，兜底全页首个图片直链 ----------
$html = $upload['body'];

// 失败提示优先判定（页面 alert--danger 区块）
if(preg_match('#alert alert--danger[^>]*>\s*([^<]{2,200})#i', $html, $m)) {
    $msg = trim(preg_replace('/\s+/', ' ', $m[1]));
    if($msg !== '') {
        heilo_result(201, '嘿咯图床上传失败：' . $msg);
    }
}

$url = '';
// 直链特征：/images/{uuid}/jpg,png,gif,webp
if(preg_match_all('#(?:href|src|data-copy)="(https?://[^"]*/images/[0-9a-f\-]{8,}/[^"]*)"#i', $html, $matches)) {
    foreach($matches[1] as $candidate) {
        $candidate = trim($candidate);
        if($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL) !== false) {
            $url = $candidate;
            break;
        }
    }
}
// 兜底：结果卡片中的任意图片地址（排除站点 logo / 静态资源）
if($url === '') {
    if(preg_match_all('#<img[^>]+src="(https?://[^"]+)"#i', $html, $matches)) {
        foreach($matches[1] as $candidate) {
            if(stripos($candidate, '/script/') !== false || stripos($candidate, 'logo') !== false) {
                continue;
            }
            if(preg_match('#\.(png|jpe?g|gif|webp)(\?|$)#i', $candidate) || stripos($candidate, '/images/') !== false) {
                $url = trim($candidate);
                break;
            }
        }
    }
}

if($url === '') {
    // 无直链时回传上游提示，便于定位（如触发风控、格式限制）
    $snippet = '';
    if(preg_match('#alert alert--[a-z]+[^>]*>\s*([^<]{2,200})#i', $html, $m)) {
        $snippet = trim(preg_replace('/\s+/', ' ', $m[1]));
    }
    if($snippet === '') {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($html)));
        $snippet = mb_substr($text, 0, 120);
    }
    heilo_result(201, '嘿咯图床上传后未获取到图片地址' . ($snippet !== '' ? '（' . $snippet . '）' : ''));
}

/* ---------- 4) 解析跳转终点 ----------
 * 该站直链形如 /images/{uuid}/jpg,png,gif,webp，访问时 302 到真正的 CDN 地址
 * （如 https://p0.ssl.qhimg.com/t1xxxx.png）。网页端展示的是跳转后的地址，
 * 这里用 HEAD 跟随重定向取最终 Location，不下载图片正文
 */
$finalUrl = $url;
$head = curl_init();
curl_setopt_array($head, [
    CURLOPT_URL            => $url,
    CURLOPT_NOBODY         => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 4,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_USERAGENT      => $userAgent,
    CURLOPT_HTTPHEADER     => ['Accept: image/*,*/*;q=0.8'],
]);
curl_setup_ssl($head);
curl_exec($head);
$effective = (string)curl_getinfo($head, CURLINFO_EFFECTIVE_URL);
$httpCode  = (int)curl_getinfo($head, CURLINFO_HTTP_CODE);
unset($head);

// 仅当跳转落在真实图片地址且请求成功时采用，避免把错误页地址当直链
if($effective !== '' && $httpCode === 200 && $effective !== $url
    && filter_var($effective, FILTER_VALIDATE_URL) !== false
    && preg_match('#\.(png|jpe?g|gif|webp|bmp)$#i', (string)parse_url($effective, PHP_URL_PATH))) {
    $finalUrl = $effective;
}

heilo_result(200, '上传成功！', [
    'path' => $finalUrl,
    'url'  => $finalUrl,
]);
