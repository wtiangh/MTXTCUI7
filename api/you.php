<?php
/**
 * @file api/you.php
 * @description You 图床上传适配器（yourimageshare.com，网页匿名上传，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 大文件需分片上传，放宽脚本执行时长（最多 10 分钟）
@set_time_limit(600);
@ignore_user_abort(true);

// 全局时间预算：分片数量随文件增大而增多，单片超时若按静态 300s 叠加，
// 会轻易突破 set_time_limit 而被强制中断（返回空白而非错误提示）
$scriptDeadline = microtime(true) + 585.0;

function you_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/* 网页上传参数（对齐前端 upload-modal 实际逻辑）
 * - ot=8388608 为触发分片的阈值，it=5242880 为每片实际大小（服务端实测 >5MB 分片会被拒）
 * - 单文件上限 200MB（data-max-mb 默认 200）
 * - keep_original=1 表示保留原图画质
 */
const YOU_MAX_SIZE      = 209715200;
const YOU_CHUNK_SIZE    = 5242880;
const YOU_CHUNK_THRESH  = 8388608;
const YOU_SITE         = 'https://yourimageshare.com';
const YOU_PAGE         = 'https://yourimageshare.com/zh-hans';

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    you_result(201, '未收到上传文件');
}
if($size <= 0 || $size > YOU_MAX_SIZE) {
    you_result(201, '文件大小超出限制！You 图床单文件最大 200MB');
}
if(@getimagesize($tmp) === false) {
    you_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
if(!in_array($extension, $allowedExtensions, true)) {
    you_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$referer   = 'https://yourimageshare.com/zh-hans';

// 会话 Cookie 容器（同一会话贯穿首页 → csrf-token → 上传/分片）
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'you_' . bin2hex(random_bytes(8)) . '.txt';
$cookies   = [];
$cookieStr = static function() use (&$cookies): string {
    $pairs = [];
    foreach($cookies as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }
    return implode('; ', $pairs);
};

$request = static function(string $url, ?array $postFields, array $headers = [], int $timeout = 120) use ($userAgent, $referer, $cookieJar, &$cookies): array {
    $headers[] = 'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8';
    $ch = curl_init();
    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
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

$cleanup = static function() use ($cookieJar): void {
    if(is_file($cookieJar)) { @unlink($cookieJar); }
};

// ---------- 1) 建立会话，解析页面动态参数 ----------
$home = $request(YOU_PAGE, null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
], (int)max(8, min(30, $scriptDeadline - microtime(true))));
if($home['body'] === '') {
    $cleanup();
    you_result(201, '连接 You 图床失败：' . ($home['err'] !== '' ? $home['err'] : '空响应') . ' [HTTP ' . $home['code'] . ']');
}

// 会话 Cookie 之外，网页还会写入门户标识 o_key；缺失时上传会被 JS 校验拦截
$alphaNum = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
$oKey = '';
for($i = 0; $i < 62; $i++) { $oKey .= $alphaNum[random_int(0, 61)]; }
$cookies['o_key']    = $oKey;
$cookies['vfp']      = bin2hex(random_bytes(16));
$cookies['yis_lang'] = 'zh-hans';

// ---------- 2) 动态获取 CSRF Token ----------
$csrf = $request(YOU_SITE . '/csrf-token', null, [
    'Accept: application/json, text/plain, */*',
    'X-Requested-With: XMLHttpRequest',
    'Referer: ' . $referer,
], (int)max(8, min(30, $scriptDeadline - microtime(true))));
$csrfJson = json_decode($csrf['body'], true);
$token    = is_array($csrfJson) ? trim((string)($csrfJson['token'] ?? '')) : '';
if($token === '') {
    // 兜底：先定位整个 meta 标签再取 content，属性顺序无关
    if(preg_match_all('#<meta\b[^>]*>#i', $home['body'], $tags)) {
        foreach($tags[0] as $tag) {
            if(preg_match('#name\s*=\s*["\']csrf-token["\']#i', $tag)
                && preg_match('#content\s*=\s*["\']([^"\']+)["\']#i', $tag, $m)) {
                $token = trim($m[1]);
                break;
            }
        }
    }
}
if($token === '') {
    $cleanup();
    you_result(201, 'You 图床未返回 CSRF Token [HTTP ' . $csrf['code'] . ']');
}

$ajaxHeaders = static function() use ($token, $referer, $cookieStr): array {
    return [
        'Accept: application/json, text/plain, */*',
        'X-CSRF-TOKEN: ' . $token,
        'X-Requested-With: XMLHttpRequest',
        'Origin: https://yourimageshare.com',
        'Referer: ' . $referer,
        'Cookie: ' . $cookieStr(),
    ];
};

$clientRef = bin2hex(random_bytes(8));

// ---------- 3) 上传（小于 8MB 走单次 POST，超过则按网页逻辑 5MB 分片） ----------
if($size <= YOU_CHUNK_THRESH) {
    $fields = [
        'uploads'        => new CURLFile($tmp, $mime, $file),
        'titles[]'       => '',
        'descriptions[]' => '',
        'tags[]'         => '',
        'keep_original'  => '1',
        'client_ref'     => $clientRef,
    ];
    $upload = $request(YOU_SITE . '/upload', $fields, $ajaxHeaders(), 300);
} else {
    // 动态 upload_id（网页为 32 位十六进制），分片按 5MB 切分
    $uploadId  = bin2hex(random_bytes(16));
    $total     = (int)ceil($size / YOU_CHUNK_SIZE);
    $handle    = @fopen($tmp, 'rb');
    if($handle === false) {
        $cleanup();
        you_result(201, '读取临时文件失败');
    }
    $upload = ['body' => '', 'code' => 0, 'err' => ''];
    for($index = 0; $index < $total; $index++) {
        $chunk = fread($handle, YOU_CHUNK_SIZE);
        // fread 在「已达 EOF」时返回空字符串而非 false，若不拦截会继续上传空分片，
        // 导致上游合并出损坏文件；用 feof + 空串双重判定
        if($chunk === false || $chunk === '') { break; }
        $chunkFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'youc_' . bin2hex(random_bytes(6)) . '.part';
        if(@file_put_contents($chunkFile, $chunk) === false) {
            fclose($handle);
            $cleanup();
            you_result(201, '分片写入临时文件失败，请稍后重试');
        }
        // 单片超时按剩余预算收敛，避免多片累加突破 set_time_limit
        $chunkResp = $request(YOU_SITE . '/upload/chunk', [
            'upload_id' => $uploadId,
            'index'     => (string)$index,
            'total'     => (string)$total,
            'chunk'     => new CURLFile($chunkFile, 'application/octet-stream', 'chunk'),
        ], $ajaxHeaders(), (int)max(15, min(300, $scriptDeadline - microtime(true))));
        @unlink($chunkFile);

        $chunkJson = json_decode($chunkResp['body'], true);
        if($chunkResp['code'] !== 200 || !is_array($chunkJson) || ($chunkJson['type'] ?? '') !== 'success') {
            fclose($handle);
            $cleanup();
            $reason = is_array($chunkJson) ? trim((string)($chunkJson['errors'] ?? '')) : '';
            if($reason === '' && $chunkResp['err'] !== '') { $reason = $chunkResp['err']; }
            you_result(201, 'You 图床分片上传失败（第 ' . ($index + 1) . '/' . $total . ' 片）[HTTP ' . $chunkResp['code'] . ']' . ($reason !== '' ? '：' . $reason : ''));
        }
    }
    fclose($handle);

    if($index < $total) {
        $cleanup();
        you_result(201, 'You 图床分片读取中断，请重试');
    }

    // 合并分片：字段名对齐网页（chunk_uploads[] / chunk_names[]）
    $upload = $request(YOU_SITE . '/upload', [
        'chunk_uploads' => [$uploadId],
        'chunk_names'   => [$file],
        'titles'        => [''],
        'descriptions'  => [''],
        'tags'          => [''],
        'keep_original' => '1',
        'client_ref'    => $clientRef,
    ], $ajaxHeaders(), 300);
}

$cleanup();

if($upload['body'] === '') {
    you_result(201, '连接 You 图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

$data = json_decode($upload['body'], true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags($upload['body'])), 0, 200);
    you_result(201, 'You 图床返回了无法解析的响应 [HTTP ' . $upload['code'] . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

if(($data['type'] ?? '') !== 'success') {
    $msg = trim((string)($data['errors'] ?? ($data['msg'] ?? '')));
    you_result(201, 'You 图床上传失败：' . ($msg !== '' ? $msg : '未知错误'));
}

$url = trim((string)($data['data']['path'] ?? ($data['data']['src'] ?? '')));
if($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
    you_result(201, 'You 图床上传成功，但未返回图片地址');
}

you_result(200, '上传成功！', [
    'path' => $url,
    'url'  => $url,
]);
