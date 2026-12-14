<?php
/**
 * @file api/shaitu.php
 * @description 晒图图床上传适配器（https://www.img.st/），基于 Chevereto 3/4 程序
 *              免登录匿名上传，无需 API Key。采用网页端 AJAX 上传逻辑：
 *              GET /upload 建立会话并解析动态参数（auth_token / json_api / max_filesize / image_types），
 *              再 POST 到 json_api 端点提交 source + action=upload 等字段。
 *              所有关键参数（含 CSRF Token）每次请求实时解析，避免写死导致时间久了失效。
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 建立会话 + 上传 + 解析结果耗时较长，放宽脚本执行时长
@set_time_limit(300);
@ignore_user_abort(true);

function shaitu_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const SHAITU_MAX_SIZE = 10485760; // 10MB，网页端 image.max_filesize 兜底值
const SHAITU_SITE     = 'https://www.img.st';

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    shaitu_result(201, '未收到上传文件');
}
// 此处只做“明显异常”的粗筛，真正的大小校验在解析页面声明值之后进行，
// 否则站点上调上限时会被这里的硬编码 10MB 提前拦截，无法自动跟随
if($size <= 0 || $size > 104857600) {
    shaitu_result(201, '文件大小超出限制！晒图图床单文件最大 ' . round(SHAITU_MAX_SIZE / 1048576, 2) . 'MB');
}
if(@getimagesize($tmp) === false) {
    shaitu_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
// 扩展名白名单随后按页面 image_types / accept 动态覆盖（见下方）
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

// 独立 Cookie 会话：首页取 Token 与配置 → 提交上传（同一会话贯穿）
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shaitu_' . bin2hex(random_bytes(8)) . '.txt';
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

// ---------- 1) 建立会话，解析动态参数（全部实时获取，避免写死失效） ----------
$page = $request(SHAITU_SITE . '/upload', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], 45);

if($page['body'] === '') {
    $cleanup();
    shaitu_result(201, '连接晒图图床失败：' . ($page['err'] !== '' ? $page['err'] : '空响应') . ' [HTTP ' . $page['code'] . ']');
}
$html = $page['body'];

// auth_token（CSRF 防护）：PF.obj.config.auth_token = "xxxx"
$authToken = '';
if(preg_match('#auth_token\s*=\s*["\']([A-Za-z0-9]+)["\']#i', $html, $m)) {
    $authToken = $m[1];
} elseif(preg_match('#name="auth_token"\s+value="([^"]+)"#i', $html, $m)) {
    $authToken = $m[1];
}
if($authToken === '') {
    $cleanup();
    shaitu_result(201, '晒图图床未返回 auth_token（页面结构可能已变更）[HTTP ' . $page['code'] . ']');
}

// 上传端点：PF.obj.config.json_api = "https://www.img.st/json"，回退站内 /json
$endpoint = SHAITU_SITE . '/json';
if(preg_match('#json_api\s*=\s*["\']([^"\']+)["\']#i', $html, $m)) {
    $candidate = trim($m[1]);
    if(filter_var($candidate, FILTER_VALIDATE_URL) !== false) {
        $endpoint = $candidate;
    }
}

// 大小上限：image.max_filesize = "10 MB"
// 直接采用页面声明值（不论放宽或收紧），确保站点调整限制后本接口自动跟随；
// 仅在页面解析不到或值非法时才沿用内置兜底值
$maxSize = SHAITU_MAX_SIZE;
if(preg_match('#max_filesize\s*:\s*["\']([^"\']+)["\']#i', $html, $m)) {
    if(preg_match('#([\d.]+)\s*([KMG])B#i', $m[1], $ms)) {
        $num  = (float)$ms[1];
        $unit = strtoupper($ms[2]);
        $bytes = (int)round($num * ($unit === 'G' ? 1073741824 : ($unit === 'M' ? 1048576 : 1024)));
        if($bytes > 0 && $bytes <= 104857600) { $maxSize = $bytes; } // ≤100MB，防止异常值失控
    }
}
if($size > $maxSize) {
    $cleanup();
    shaitu_result(201, '文件大小超出限制！晒图图床单文件最大 ' . round($maxSize / 1048576, 2) . 'MB');
}

// 格式白名单：upload.image_types = ["jpg","png","bmp","gif","webp","jpeg"]
$fromConfig = [];
if(preg_match('#image_types\s*:\s*\[([^\]]*)\]#i', $html, $m)) {
    if(preg_match_all('#["\']([a-z0-9]{2,5})["\']#i', $m[1], $mt)) {
        foreach($mt[1] as $ext) {
            $ext = strtolower(trim($ext));
            if($ext !== '' && !in_array($ext, $fromConfig, true)) {
                $fromConfig[] = $ext;
                if($ext === 'jpg') { $fromConfig[] = 'jpeg'; }
            }
        }
    }
}
// 兜底：解析 input accept 属性
if($fromConfig === [] && preg_match('#accept="([^"]+)"#i', $html, $m)) {
    foreach(explode(',', $m[1]) as $type) {
        $type = strtolower(trim($type));
        if(strpos($type, 'image/') === 0) {
            $ext = substr($type, 6);
            if($ext === 'jpeg') { $ext = 'jpg'; }
            if($ext !== '' && $ext !== '*' && !in_array($ext, $fromConfig, true)) {
                $fromConfig[] = $ext;
                if($ext === 'jpg') { $fromConfig[] = 'jpeg'; }
            }
        } elseif(strpos($type, '.') === 0) {
            $ext = substr($type, 1);
            if(in_array($ext, $allowedExtensions, true) && !in_array($ext, $fromConfig, true)) {
                $fromConfig[] = $ext;
                if($ext === 'jpg') { $fromConfig[] = 'jpeg'; }
            }
        }
    }
}
if($fromConfig !== []) { $allowedExtensions = array_values(array_unique($fromConfig)); }

if(!in_array($extension, $allowedExtensions, true)) {
    $cleanup();
    shaitu_result(201, '只允许上传 ' . implode('、', array_map('strtoupper', array_unique($allowedExtensions))) . ' 格式的图片');
}

// ---------- 2) 提交上传（对齐网页端 AJAX：source / action / type / privacy / timestamp / auth_token / nsfw） ----------
$postFields = [
    'source'     => new CURLFile($tmp, $mime, random_name(12) . '.' . $extension),
    'type'       => 'file',
    'action'     => 'upload',
    'privacy'    => 'public',
    'timestamp'  => (string)round(microtime(true) * 1000),
    'auth_token' => $authToken,
    'nsfw'       => '0',
];

$upload = $request($endpoint, $postFields, [
    'Accept: application/json',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Origin: ' . SHAITU_SITE,
    'Referer: ' . SHAITU_SITE . '/upload',
    'X-Requested-With: XMLHttpRequest',
], 180, false);

$cleanup();

if($upload['body'] === '') {
    shaitu_result(201, '连接晒图图床失败：' . ($upload['err'] !== '' ? $upload['err'] : '空响应') . ' [HTTP ' . $upload['code'] . ']');
}

$data = json_decode($upload['body'], true);
if(!is_array($data)) {
    $snippet = mb_substr(trim(strip_tags($upload['body'])), 0, 200);
    shaitu_result(201, '晒图图床返回非 JSON 响应 [HTTP ' . $upload['code'] . ']' . ($snippet !== '' ? '：' . $snippet : ''));
}

// ---------- 3) 解析响应（Chevereto：status_code + image.url） ----------
$statusCode = isset($data['status_code']) ? (int)$data['status_code'] : 0;

$pickUrl = static function(array $data): string {
    $candidates = [
        $data['image']['url']            ?? '',
        $data['image']['image']['url']   ?? '',
        $data['image']['display_url']    ?? '',
        $data['image']['url_viewer']     ?? '',
    ];
    foreach($candidates as $candidate) {
        $candidate = trim((string)$candidate);
        if($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL) !== false) {
            return $candidate;
        }
    }
    return '';
};

if($statusCode === 200 || (isset($data['success']) && $data['success'] !== false && $pickUrl($data) !== '')) {
    $url = $pickUrl($data);
    if($url !== '') {
        shaitu_result(200, '上传成功！', ['path' => $url, 'url' => $url]);
    }
    shaitu_result(201, '晒图图床返回成功但未取到图片地址');
}

// 重复图片：Chevereto 返回 400 + Duplicated，但会附带已存在图片地址
$errorMsg = (string)($data['error']['message'] ?? ($data['status_txt'] ?? ''));
if(stripos($errorMsg, 'duplicated') !== false || stripos($errorMsg, '重复') !== false) {
    $url = $pickUrl($data);
    if($url !== '') {
        shaitu_result(200, '秒传成功！（图片已存在）', ['path' => $url, 'url' => $url]);
    }
}

if($statusCode === 401 || $statusCode === 403) {
    shaitu_result(201, '晒图图床拒绝访问（' . $statusCode . '），auth_token 已失效');
}
if($upload['code'] === 413) {
    shaitu_result(201, '文件大小超过晒图图床限制');
}
if($upload['code'] === 429) {
    shaitu_result(201, '晒图图床请求过于频繁，请稍后再试（429）');
}

shaitu_result(201, '晒图图床上传失败 [HTTP ' . $upload['code'] . ']：' . ($errorMsg !== '' ? $errorMsg : '未知错误'));
