<?php
/**
 * @file api/s500.php
 * @description 500图床上传适配器（tu.500mm.cn，网页匿名上传聚合网关，免登录、无需 API Key）
 * @author AI
 * @version 1.4.0
 * @date 2026-11-17
 */
declare(strict_types=1);

if(!defined('UPLOAD_GATE')){header('HTTP/1.1 403 Forbidden');exit('Forbidden');}
require_once ('../inc/core/lang.php');
require_once ('../inc/core/common.php');
header('Content-Type: application/json; charset=utf-8');

// 网关转发耗时较长，放宽脚本执行时长
@set_time_limit(300);
@ignore_user_abort(true);

// 全局时间预算：首页 + 内置 2 通道 + 最多 3 个动态通道，各通道超时按剩余预算收敛。
// 若按静态值叠加（40+120+180+120×3=700s）会突破 set_time_limit 而被强制中断
$scriptDeadline = microtime(true) + 285.0;

function s500_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const S500_MAX_SIZE = 10485760; // 10MB，与网页端 data-max-size 一致
const S500_SITE     = 'https://tu.500mm.cn';

/* 网页端可选上传通道（tu.500mm.cn 为聚合页，全部转发至 api.xinyew.cn）
 * 网页默认通道为 qihoo（360图床，selectedApi='qihoo'），返回 https://ps.ssl.qhimg.com/xxx
 * 实测：
 *   - 360 通道返回 ps.ssl.qhimg.com 直链（与网页端一致），但文件过小/纯色图会被上游判为
 *     "未找到图片链接"，正常照片与丰富内容图片稳定成功
 *   - sogou 通道返回 img0x.sogoucdn.com/a/100520146/xxx（无扩展名），支持大文件但格式与网页端不同
 *   - jd / 网易（yanxuantc）通道已下架，返回"接口已下架或不存在"
 * 因此 360 通道置首以对齐网页端返回格式，其余通道按可用性兜底
 */
const S500_CHANNELS = [
    ['name' => '360图床',  'url' => 'https://api.xinyew.cn/api/360tc',  'timeout' => 120],
    ['name' => '搜狗图床', 'url' => 'https://api.xinyew.cn/api/sogotc', 'timeout' => 180],
];

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    s500_result(201, '未收到上传文件');
}
if($size <= 0 || $size > S500_MAX_SIZE) {
    s500_result(201, '文件大小超出限制！500图床单文件最大 10MB');
}
if(@getimagesize($tmp) === false) {
    s500_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
if(!in_array($extension, $allowedExtensions, true)) {
    s500_result(201, '只允许上传 JPG、PNG、GIF、WebP、BMP 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = 'image/' . (($extension === 'jpg' || $extension === 'jpeg') ? 'jpeg' : $extension);
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

/**
 * 提交到单个 xinyew 通道（网页端即 fetch(apiUrl, {POST, FormData(file)})，无 Token）
 * @return array{ok: bool, url: string, reason: string}
 */
$submit = static function(string $endpoint, int $timeout) use ($tmp, $mime, $file, $userAgent): array {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => ['file' => new CURLFile($tmp, $mime, $file)],
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
            'Origin: ' . S500_SITE,
            'Referer: ' . S500_SITE . '/',
        ],
    ]);
    curl_setup_ssl($ch);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    unset($ch);

    if($body === false || $body === '') {
        return ['ok' => false, 'url' => '', 'reason' => $err !== '' ? $err : '空响应 [HTTP ' . $code . ']'];
    }

    $data = json_decode((string)$body, true);
    if(!is_array($data)) {
        // 通道异常时返回纯文本（如「接口已下架或不存在」）
        $snippet = mb_substr(trim(strip_tags((string)$body)), 0, 100);
        return ['ok' => false, 'url' => '', 'reason' => $snippet !== '' ? $snippet : '无法解析的响应'];
    }

    // 网页端判定：result.errno === 0 && result.data
    if(($data['errno'] ?? -1) !== 0 || empty($data['data']) || !is_array($data['data'])) {
        $msg = trim((string)($data['error'] ?? ''));
        return ['ok' => false, 'url' => '', 'reason' => $msg !== '' ? $msg : '未知错误'];
    }

    $url = '';
    foreach(['url', 'imgFile', 'path'] as $field) {
        $candidate = trim((string)($data['data'][$field] ?? ''));
        if($candidate !== '') { $url = $candidate; break; }
    }
    if($url === '') {
        return ['ok' => false, 'url' => '', 'reason' => '未返回图片地址'];
    }
    // 协议相对地址补全
    if(strpos($url, '//') === 0) { $url = 'https:' . $url; }
    if(filter_var($url, FILTER_VALIDATE_URL) === false) {
        return ['ok' => false, 'url' => '', 'reason' => '返回的图片地址无效'];
    }
    return ['ok' => true, 'url' => $url, 'reason' => ''];
};

/* ---------- 1) 抓取聚合页，动态补全可用通道 ----------
 * 页面内以通道名 + API 地址的形式声明全部通道，运行时解析后与内置清单合并
 * （上游增删通道时无需改代码，优先顺序仍保持内置清单）
 */
$channels = S500_CHANNELS;
$known = array_column($channels, 'url');

$home = curl_init();
curl_setopt_array($home, [
    CURLOPT_URL            => S500_SITE . '/',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT        => (int)max(8, min(40, $scriptDeadline - microtime(true))),
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => $userAgent,
    CURLOPT_HTTPHEADER     => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    ],
]);
curl_setup_ssl($home);
$homeBody = (string)curl_exec($home);
$homeCode = (int)curl_getinfo($home, CURLINFO_HTTP_CODE);
unset($home);

// 动态通道上限：页面可能命中大量接口，无限制追加会让总耗时失控
$maxDynamic = 3;
if($homeBody !== '' && preg_match_all('#(api\.[a-z0-9\.\-]+\.[a-z]+/api/[a-zA-Z0-9_\-]+)#i', $homeBody, $m)) {
    // 提取通道名：形如 name:'搜狗图床' 与对应 url 顺序配对
    $names = [];
    if(preg_match_all('#name\s*:\s*[\'"]([^\'"]{2,20})[\'"]#u', $homeBody, $mn)) {
        $names = $mn[1];
    }
    $dynamic = array_values(array_unique($m[1]));
    $added = 0;
    foreach($dynamic as $index => $endpoint) {
        if($added >= $maxDynamic) { break; }
        $url = 'https://' . $endpoint;
        if(in_array($url, $known, true)) { continue; }
        $label = isset($names[$index]) ? (string)$names[$index] : ('通道' . ($index + 1));
        $channels[] = ['name' => $label, 'url' => $url, 'timeout' => 120];
        $known[]    = $url;
        $added++;
    }
}

// ---------- 2) 按优先级尝试各通道 ----------
$reasons = [];
$tried = 0;
foreach($channels as $channel) {
    // 剩余预算不足时停止尝试，避免被 PHP 强制中断而返回空白
    $remain = $scriptDeadline - microtime(true);
    if($remain < 12) {
        $reasons[] = '剩余执行时间不足，已跳过后续通道';
        break;
    }
    $tried++;
    $result = $submit($channel['url'], (int)max(12, min((int)$channel['timeout'], $remain)));
    if($result['ok']) {
        s500_result(200, '上传成功！', [
            'path' => $result['url'],
            'url'  => $result['url'],
        ]);
    }
    $reasons[] = $channel['name'] . '：' . $result['reason'];
}

if($reasons === []) {
    s500_result(201, '500图床无可用上传通道 [HTTP ' . $homeCode . ']');
}
s500_result(201, '500图床上传失败（' . implode('；', $reasons) . '）');
