<?php
/**
 * @file api/32cha.php
 * @description 三二查图床上传适配器（https://tuchuang.32cha.com/）
 *              免登录匿名上传，无需 API Key。
 *              采用网页端原生上传逻辑：multipart 表单直传根路径（字段名 file），
 *              服务端渲染 HTML 结果页，图片链接位于 #urlInput 的 value 中。
 *              站点不校验任何动态令牌；仍会先访问首页建立会话，并实时解析
 *              页面声明的 2MB 上限与 accept 格式白名单，站点调整后自动跟随。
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

// 全局时间预算：整个脚本（首页探测 + 最多 4 次上传重试）必须在 set_time_limit 内完成，
// 各阶段超时按此处剩余时间动态收敛，避免超限被强制中断而返回空白 JSON
$scriptDeadline = microtime(true) + 168.0;

function i32cha_result(int $code, string $msg, array $extra = []): void {
    echo json_encode(array_merge(['code' => $code, 'msg' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

const I32CHA_SITE     = 'https://tuchuang.32cha.com';
const I32CHA_MAX_SIZE = 2097152; // 2MB，页面 2 * 1024 * 1024 兜底值

$file = isset($_FILES['file']['name']) ? (string)$_FILES['file']['name'] : '';
$tmp  = isset($_FILES['file']['tmp_name']) ? (string)$_FILES['file']['tmp_name'] : '';
$size = isset($_FILES['file']['size']) ? (int)$_FILES['file']['size'] : 0;
if($file === '' || $tmp === '' || !is_uploaded_file($tmp)) {
    i32cha_result(201, '未收到上传文件');
}

$imageInfo = @getimagesize($tmp);
if($imageInfo === false) {
    i32cha_result(201, '只允许上传真实的图片文件');
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if($extension === '') {
    $extMap = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp', IMAGETYPE_BMP => 'bmp'];
    $extension = $extMap[$imageInfo[2]] ?? 'png';
}

$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
$cookieJar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'i32cha_' . bin2hex(random_bytes(8)) . '.txt';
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

// ---------- 1) 建立会话并实时解析页面声明的限制（不依赖写死值） ----------
$maxSize = I32CHA_MAX_SIZE;
$allowed = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'tiff'];

$page = $request(I32CHA_SITE . '/', null, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
    'Upgrade-Insecure-Requests: 1',
], (int)max(8, min(45, $scriptDeadline - microtime(true))));

// 首页仅用于读取站点声明的限制（本接口无需任何令牌），探测失败不应阻断上传，
// 此时沿用内置兜底值继续提交，避免因首页临时不可用导致整体不可用
$html = $page['body'];

// 大小上限：file.size > 2 * 1024 * 1024
// 直接采用页面声明值（不论放宽或收紧），确保站点调整限制后本接口自动跟随；
// 仅在页面解析不到或值非法时才沿用内置兜底值。上界用于防止误命中无关文案导致上限失控
if(preg_match('#file\.size\s*>\s*(\d+(?:\.\d+)?)\s*\*\s*1024\s*\*\s*1024#i', $html, $m)) {
    $bytes = (int)round((float)$m[1] * 1048576);
    if($bytes > 0 && $bytes <= 104857600) { $maxSize = $bytes; } // ≤100MB
} elseif(preg_match('#最大(?:支持)?\s*(\d+(?:\.\d+)?)\s*MB#iu', $html, $m)) {
    $bytes = (int)round((float)$m[1] * 1048576);
    if($bytes > 0 && $bytes <= 104857600) { $maxSize = $bytes; }
}

// 格式白名单：allowedTypes = ['image/jpeg', ...] 或 input accept 属性
$fromPage = [];
if(preg_match('#allowedTypes\s*=\s*\[([^\]]*)\]#i', $html, $m) && preg_match_all('#["\']([^"\']+)["\']#', $m[1], $mt)) {
    foreach($mt[1] as $mime) {
        $mime = strtolower(trim($mime));
        if(strpos($mime, 'image/') === 0) {
            $ext = substr($mime, 6);
            if($ext === 'jpeg' || $ext === 'jpg') {
                foreach(['jpg', 'jpeg'] as $one) {
                    if(!in_array($one, $fromPage, true)) { $fromPage[] = $one; }
                }
            } elseif($ext !== '' && !in_array($ext, $fromPage, true)) {
                $fromPage[] = $ext;
            }
        }
    }
}
if($fromPage === [] && preg_match('#accept="([^"]+)"#i', $html, $m)) {
    foreach(explode(',', $m[1]) as $type) {
        $type = strtolower(trim($type));
        if(strpos($type, 'image/') === 0) {
            $ext = substr($type, 6);
            if($ext === 'jpeg') { $ext = 'jpg'; }
            if($ext !== '' && $ext !== '*') {
                if(!in_array($ext, $fromPage, true)) { $fromPage[] = $ext; }
                if($ext === 'jpg' && !in_array('jpeg', $fromPage, true)) { $fromPage[] = 'jpeg'; }
            }
        }
    }
}
if($fromPage !== []) { $allowed = array_values(array_unique($fromPage)); }

if($size > $maxSize) {
    $cleanup();
    i32cha_result(201, '文件大小超出限制！三二查图床单文件最大 ' . round($maxSize / 1048576, 2) . 'MB');
}
if(!in_array($extension, $allowed, true)) {
    $cleanup();
    i32cha_result(201, '只允许上传 ' . implode('、', array_map('strtoupper', array_unique($allowed))) . ' 格式的图片');
}

$mime = isset($_FILES['file']['type']) ? trim((string)$_FILES['file']['type']) : '';
if($mime === '' || strpos($mime, 'image/') !== 0) {
    $mime = (string)($imageInfo['mime'] ?? 'image/png');
}

// ---------- 2) 按网页端逻辑提交：POST 根路径，字段名 file ----------
// 站点不提供 uploader 的 JSON API，某些格式（如 WEBP）偶发返回“未找到图片链接”，
// 属于上游 CDN 转存失败而非参数问题，故做有限次重试提升成功率
$parseUploadHtml = static function(string $html2): string {
    // 成功时：<input ... id="urlInput" ... value="https://ps.ssl.qhimg.com/xxx.jpg">
    $resultUrl = '';
    if(preg_match('#id="urlInput"[^>]*\bvalue="([^"]+)"#i', $html2, $m)) {
        $resultUrl = trim($m[1]);
    } elseif(preg_match('#id="urlInput"[^>]*>#i', $html2, $m)) {
        // value 位于 id 之前的情况
        if(preg_match('#\bvalue="([^"]+)"[^>]*id="urlInput"#i', $html2, $m2)) {
            $resultUrl = trim($m2[1]);
        }
    }
    // 兜底：从预览图或正文中提取图片直链
    if($resultUrl === '') {
        if(preg_match('#<img[^>]*class="preview-img"[^>]*src="([^"]+)"#i', $html2, $m)) {
            $resultUrl = trim($m[1]);
        } elseif(preg_match_all('#https?://[a-z0-9.\-]+/[a-z0-9/._\-]+\.(?:png|jpe?g|gif|webp|bmp)#i', $html2, $m)) {
            foreach($m[0] as $candidate) {
                if(stripos($candidate, '32cha.com') === false) { $resultUrl = $candidate; break; }
            }
        }
    }
    return ($resultUrl !== '' && filter_var($resultUrl, FILTER_VALIDATE_URL) !== false) ? $resultUrl : '';
};

$upload   = ['body' => '', 'code' => 0, 'err' => ''];
$html2    = '';
$resultUrl = '';
$attempts = 4; // 首次 + 3 次重试（上游 CDN 转存偶发失败，单次成功率约 50%）

for($try = 1; $try <= $attempts; $try++) {
    // 按剩余预算收敛单次超时，保证整个脚本不会超出 set_time_limit
    $remaining = $scriptDeadline - microtime(true);
    if($remaining < 8) { break; } // 剩余时间不足以再完成一次上传
    $timeout = (int)min(150, max(8, $remaining));

    $upload = $request(I32CHA_SITE . '/', [
        'file' => new CURLFile($tmp, $mime, 'image.' . $extension),
    ], [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
        'Origin: ' . I32CHA_SITE,
        'Referer: ' . I32CHA_SITE . '/',
        'Upgrade-Insecure-Requests: 1',
    ], $timeout);

    if($upload['body'] === '') {
        if($upload['err'] !== '') {
            $cleanup();
            i32cha_result(201, '连接三二查图床失败：' . $upload['err'] . ' [HTTP ' . $upload['code'] . ']');
        }
        continue;
    }

    $html2     = $upload['body'];
    $resultUrl = $parseUploadHtml($html2);
    if($resultUrl !== '') { break; }

    // 已明确是“大小/格式”类硬错误时不再重试
    // 注意：错误提示必须限定在结果区内提取，首页模板本身含“最大支持 2MB”等字样，
    //       对整页匹配会误判为硬错误，从而中断重试
    $resultBlock = '';
    if(preg_match('#id="resultArea"[^>]*>(.*?)</div>\s*</div>\s*</div>#is', $html2, $mb)) {
        $resultBlock = strip_tags($mb[1]);
    }
    if(preg_match('#(文件大小超过限制|文件格式不正确|最大支持\s*\d)#u', $resultBlock)) { break; }
    if($try < $attempts) {
        // 间隔也不宜超出剩余预算
        $remainForSleep = $scriptDeadline - microtime(true);
        if($remainForSleep > 3) { usleep((int)min(1200000, ($remainForSleep - 2) * 1000000)); }
    }
}

$cleanup();

// ---------- 3) 解析结果 ----------
if($resultUrl !== '') {
    i32cha_result(200, '上传成功！', ['path' => $resultUrl, 'url' => $resultUrl]);
}

if($html2 === '') {
    i32cha_result(201, '连接三二查图床失败：空响应');
}

// ---------- 4) 失败原因提取（严格限定在结果区，避免命中首页模板文案） ----------
$errorMsg   = '';
$resultText = '';
if(preg_match('#id="resultArea"[^>]*>(.*?)(?:<div class="info-section"|</body>)#is', $html2, $mr)) {
    $resultText = trim(preg_replace('/\s+/', ' ', strip_tags($mr[1])));
}
if($resultText !== '') {
    if(preg_match('#(文件大小超过限制[^。！\n]*|文件格式不正确[^。！\n]*|未找到图片链接[^。！\n]*|上传失败[^。！\n]*|请上传[^。！\n]*)#u', $resultText, $m)) {
        $errorMsg = trim($m[1]);
    } elseif(mb_strlen($resultText) < 100) {
        $errorMsg = $resultText;
    }
}
if($errorMsg === '' && preg_match('#class="error-box"[^>]*>(.*?)</div>#is', $html2, $m)) {
    $errorMsg = trim(strip_tags($m[1]));
}
$errorMsg = trim(str_replace(['✅', '❌'], '', $errorMsg));

// 站点已明确返回失败提示
if($errorMsg !== '' && (mb_stripos($errorMsg, '超过') !== false || mb_stripos($errorMsg, '不正确') !== false
    || mb_stripos($errorMsg, '失败') !== false || mb_stripos($errorMsg, '请上传') !== false
    || mb_stripos($errorMsg, '未找到') !== false)) {
    i32cha_result(201, '三二查图床上传失败：' . $errorMsg);
}

if($upload['code'] === 413) {
    i32cha_result(201, '文件大小超过三二查图床限制');
}
if($upload['code'] === 429) {
    i32cha_result(201, '三二查图床请求过于频繁，请稍后再试（429）');
}

i32cha_result(201, '三二查图床上传失败 [HTTP ' . $upload['code'] . ']：' . ($errorMsg !== '' ? $errorMsg : '未解析到图片链接'));
