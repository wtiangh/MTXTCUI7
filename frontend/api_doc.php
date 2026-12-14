<?php
declare(strict_types=1);
/**
 * API 对接文档页面
 *
 * @file        api_doc.php
 * @description 提供给第三方用户的 API 上传对接文档
 *              包含鉴权方式、接口说明、请求/响应格式、错误码、代码示例
 * @author      eecms
 * @version     1.4.0
 * @date        2026-08-04
 */

require __DIR__ . '/../inc/core/common.php';

$siteName = trim((string)($conf['name'] ?? ''));
if($siteName === '') $siteName = '图床系统';
$siteUrl  = rtrim((string)$siteurl, '/');

// 图床接口配置：直接复用系统统一配置，避免文档与实际上传接口/名称/限额漂移
$apiConfig = get_api_config();

// ========== 认证检测：Session 或 Bearer Token ==========
// API 文档页面根据当前查看者的身份（Session 登录或 Bearer API 密钥），
// 动态展示其套餐允许使用的图床接口列表（非展示全部接口）
$docUserId    = 0;
$docUserName  = '';
$docAuthMethod = ''; // 'session' / 'bearer' / ''
$docPkgName   = '';
$docPkgLevel  = 0;
$docPkgExpired = false;

// 优先检查 Bearer Token（第三方 API 用户通过 Header 鉴权查看文档）
$docAuthHeader = '';
if(isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $docAuthHeader = $_SERVER['HTTP_AUTHORIZATION'];
} elseif(isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $docAuthHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
} elseif(function_exists('getallheaders')) {
    $docHdrs = getallheaders();
    foreach($docHdrs as $docK => $docV) {
        if(strcasecmp($docK, 'Authorization') === 0) { $docAuthHeader = $docV; break; }
    }
}
if($docAuthHeader !== '' && preg_match('/^Bearer\s+(sk-[0-9a-f]{32})$/i', $docAuthHeader, $docM)) {
    $docKeyInfo = api_key_verify($DB, $docM[1]);
    if($docKeyInfo) {
        $docUserRow = $DB->get_row('SELECT * FROM eecms_users WHERE id = ' . intval($docKeyInfo['user_id']));
        if($docUserRow && (int)$docUserRow['status'] === 1) {
            $docUserId   = (int)$docUserRow['id'];
            $docUserName = $docUserRow['username'];
            $docAuthMethod = 'bearer';
        }
    }
}

// 回退到 Session 认证（网站登录用户浏览文档）
if($docUserId === 0 && isset($isUserLoggedIn) && $isUserLoggedIn && isset($currentUserId) && $currentUserId > 0) {
    $docUserId   = (int)$currentUserId;
    $docUserName = isset($currentUser['username']) ? $currentUser['username'] : '';
    $docAuthMethod = 'session';
}

// 获取用户套餐信息 + 可用接口列表（套餐过期自动回退默认套餐，接口同步更新）
$docAllowedApis = ['api_keys'=>[], 's3_ids'=>[], 'group_name'=>'', 'has_group'=>false];
if($docUserId > 0) {
    $docAllowedApis = get_user_allowed_apis($DB, $docUserId);
    $docPkgInfo = get_user_effective_package($DB, $docUserId);
    if($docPkgInfo) {
        $docPkgName    = $docPkgInfo['package_name'];
        $docPkgLevel   = (int)$docPkgInfo['level'];
        $docPkgExpired = $docPkgInfo['is_expired'];
    }
}

// 构建当前用户可见的图床接口列表（仅套餐允许 + 已开启的接口）
$docVisibleApis = [];  // [key => ['name'=>.., 'max_size'=>..]]
$docVisibleS3   = [];  // [s3Idx => ['name'=>.., 'max_size'=>..]]

if($docUserId > 0) {
    if(!empty($docAllowedApis['api_keys']) || !empty($docAllowedApis['s3_ids']) || !empty($docAllowedApis['has_group'])) {
        // 已绑定分组：仅显示分组内的已启用接口
        // 注意：纯数字 key（360 / 521）在 $apiConfig 中已被 PHP 转为整数，
        //      而数据库 api_type 存的是字符串，严格比较前需统一转字符串
        foreach($apiConfig as $docKey => $docInfo) {
            if(in_array((string)$docKey, array_map('strval', $docAllowedApis['api_keys']), true)) {
                $docVisibleApis[$docKey] = $docInfo;
            }
        }
        // S3 存储配置
        if(isset($conf['s3_storage_configs']) && $conf['s3_storage_configs'] !== '') {
            $docS3Configs = json_decode($conf['s3_storage_configs'], true);
            if(is_array($docS3Configs)) {
                foreach($docAllowedApis['s3_ids'] as $docS3Id) {
                    if(isset($docS3Configs[$docS3Id])) {
                        $docVisibleS3[$docS3Id] = $docS3Configs[$docS3Id];
                    }
                }
            }
        }
    } else {
        // 未配置分组：显示所有已启用的接口（can_user_use_api 在此场景放行全部已启用接口）
        foreach($apiConfig as $docKey => $docInfo) {
            if(is_api_enabled($conf, $docKey)) {
                $docVisibleApis[$docKey] = $docInfo;
            }
        }
        if(isset($conf['s3_storage_configs']) && $conf['s3_storage_configs'] !== '') {
            $docS3Configs = json_decode($conf['s3_storage_configs'], true);
            if(is_array($docS3Configs)) {
                foreach($docS3Configs as $docS3Idx => $docS3Cfg) {
                    if(isset($docS3Cfg['enabled']) && $docS3Cfg['enabled'] === '1') {
                        $docVisibleS3[$docS3Idx] = $docS3Cfg;
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars(site_favicon_href(), ENT_QUOTES, 'UTF-8');?>">
  <title>API 对接文档 - <?php echo htmlspecialchars($siteName);?></title>
  <link href="admin/style/css/materialdesignicons.min.css" rel="stylesheet">
  <link href="assets/css/qd.css" rel="stylesheet">
  <style>
    :root{
      --bg-base:#05070b;--bg:#05070b;--panel:rgba(255,255,255,.035);--panel-strong:#07111f;
      --line:rgba(255,255,255,.09);--border-2:rgba(255,255,255,.09);
      --text:#f8fafc;--text-2:rgba(226,232,240,.68);--muted:rgba(226,232,240,.42);
      --primary:#00e0a4;--shadow:0 24px 70px rgba(0,0,0,.32);
    }
    [data-theme="dark"]{--bg:#05070b;--panel:rgba(255,255,255,.035);--panel-strong:#07111f;--line:rgba(255,255,255,.09);--text:#f8fafc;--muted:rgba(226,232,240,.42);--shadow:0 24px 70px rgba(0,0,0,.32);}
    body{margin:0;background:
      radial-gradient(circle at 10% 0%,rgba(0,208,132,.10),transparent 30%),
      radial-gradient(circle at 92% 12%,rgba(8,183,255,.08),transparent 30%),
      var(--bg-base);
      font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei","Helvetica Neue",Arial,sans-serif;color:var(--text);}
    body::before,body::after{display:none!important;}
    .doc-shell{max-width:1000px;margin:0 auto;padding:36px 24px 72px;}
    .doc-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:32px;flex-wrap:wrap;gap:12px;}
    .doc-header h1{font-size:1.7rem;font-weight:900;letter-spacing:-.03em;margin:0;color:#fff;}
    .doc-header .back-btn{display:inline-flex;align-items:center;gap:6px;padding:10px 22px;border-radius:10px;font-size:0.85rem;font-weight:700;text-decoration:none;background:#00e0a4;color:#03110c;border:none;box-shadow:0 14px 34px rgba(0,224,164,.24);transition:all .2s;}
    .doc-header .back-btn:hover{transform:translateY(-2px);box-shadow:0 18px 44px rgba(0,224,164,.34);}
    .doc-card{background:var(--panel);border:1px solid var(--border-2);border-radius:22px;padding:28px;margin-bottom:20px;box-shadow:var(--shadow);}
    .doc-card h2{font-size:1.15rem;font-weight:700;margin:0 0 16px;display:flex;align-items:center;gap:8px;color:#fff;}
    .doc-card h2 .mdi{color:var(--primary);}
    .doc-card h3{font-size:0.95rem;font-weight:600;margin:20px 0 10px;color:#fff;}
    .doc-card p{font-size:0.88rem;line-height:1.8;color:var(--text-2);margin:8px 0;}
    .doc-card ul{margin:8px 0;padding-left:20px;}
    .doc-card li{font-size:0.86rem;line-height:1.85;color:var(--text-2);}
    .doc-card code{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:0.82rem;background:rgba(0,208,132,.1);padding:2px 8px;border-radius:5px;color:#9fffdc;}
    .code-block{background:#05070b;border:1px solid rgba(255,255,255,.08);border-radius:14px;padding:18px 20px;margin:12px 0;overflow-x:auto;position:relative;}
    .code-block pre{margin:0;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:0.8rem;line-height:1.7;color:rgba(226,232,240,.8);white-space:pre;}
    .code-block .copy-code{position:absolute;top:10px;right:10px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);color:rgba(226,232,240,.6);padding:4px 10px;border-radius:6px;font-size:0.72rem;cursor:pointer;transition:all .2s;}
    .code-block .copy-code:hover{background:rgba(0,208,132,.14);border-color:rgba(0,208,132,.3);color:#b7ffe5;}
    .code-block .lang-label{position:absolute;top:10px;left:14px;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:0.68rem;color:rgba(226,232,240,.35);text-transform:uppercase;letter-spacing:1px;font-weight:600;}
    .code-block pre{padding-top:22px;}
    .method-badge{display:inline-block;padding:3px 10px;border-radius:6px;font-size:0.72rem;font-weight:700;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;margin-right:8px;}
    .method-post{background:rgba(0,208,132,.12);color:#9fffdc;border:1px solid rgba(0,208,132,.26);}
    .param-table{width:100%;border-collapse:collapse;margin:12px 0;font-size:0.84rem;}
    .param-table th{text-align:left;padding:10px 12px;background:rgba(255,255,255,.04);border-bottom:2px solid rgba(255,255,255,.09);font-weight:600;color:#fff;}
    .param-table td{padding:10px 12px;border-bottom:1px solid rgba(255,255,255,.07);color:var(--text-2);}
    .param-table td:first-child{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:0.8rem;color:var(--primary);}
    .param-table .req{color:#ff8a8a;font-weight:600;font-size:0.72rem;}
    .param-table .opt{color:var(--muted);font-size:0.72rem;}
    .error-table th{background:rgba(239,68,68,.08);}
    .note-box{background:rgba(0,208,132,.07);border-left:3px solid var(--primary);border-radius:0 10px 10px 0;padding:12px 16px;margin:12px 0;}
    .note-box p{margin:0;font-size:0.82rem;color:rgba(226,232,240,.66);}
    .warn-box{background:rgba(245,158,11,.08);border-left:3px solid #f59e0b;border-radius:0 10px 10px 0;padding:12px 16px;margin:12px 0;}
    .warn-box p{margin:0;font-size:0.82rem;color:rgba(226,232,240,.66);}
    .toc{position:sticky;top:20px;}
    .toc a{display:block;padding:7px 14px;font-size:0.82rem;color:rgba(226,232,240,.55);text-decoration:none;border-radius:999px;transition:all .15s;border-left:2px solid transparent;}
    .toc a:hover{color:var(--primary);background:rgba(0,208,132,.09);border-left-color:var(--primary);}
    .doc-layout{display:grid;grid-template-columns:180px 1fr;gap:24px;}
    @media(max-width:768px){.doc-layout{grid-template-columns:1fr;}.doc-layout>div{min-width:0;}.toc{display:none;}.doc-shell{padding:16px;}.param-table{display:block;width:100%;overflow-x:auto;}}
  </style>
</head>
<body>
  <div class="doc-shell">
    <div class="doc-header">
      <h1><i class="mdi mdi-file-document-outline" style="color:var(--primary)"></i> API 对接文档</h1>
      <a class="back-btn" href="index.php"><i class="mdi mdi-arrow-left"></i> 返回首页</a>
    </div>

    <div class="doc-layout">
      <!-- 目录 -->
      <aside class="toc">
        <a href="#overview">概览</a>
        <a href="#auth">鉴权方式</a>
        <a href="#upload">上传接口</a>
        <a href="#response">响应格式</a>
        <a href="#errors">错误码</a>
        <a href="#examples">代码示例</a>
        <a href="#notes">注意事项</a>
      </aside>

      <!-- 内容 -->
      <div>
        <!-- 概览 -->
        <section class="doc-card" id="overview">
          <h2><i class="mdi mdi-information-outline"></i> 概览</h2>
          <p><?php echo htmlspecialchars($siteName);?> 提供基于 HTTP 的图片上传 API，允许第三方应用通过编程方式上传图片到本站托管的图床。</p>
          <ul>
            <li><strong>Base URL</strong>：<code><?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php</code></li>
            <li><strong>请求方式</strong>：POST 上传图片（<code>multipart/form-data</code>）/ GET 查询可用接口</li>
            <li><strong>鉴权方式</strong>：Bearer Token（API 密钥）</li>
            <li><strong>返回格式</strong>：JSON</li>
            <li><strong>字符编码</strong>：UTF-8</li>
          </ul>
          <div class="note-box">
            <p><i class="mdi mdi-lightbulb-on-outline" style="color:var(--primary)"></i> 使用 API 前需先在「个人中心 - API 密钥管理」创建密钥，密钥格式为 <code>sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx</code>。上传时需同时提供 API 密钥和图床接口标识（<code>api</code> 参数）。可用的图床接口取决于您的套餐所绑定的接口分组，套餐到期后接口列表会自动同步更新。</p>
          </div>
        </section>

        <!-- 鉴权方式 -->
        <section class="doc-card" id="auth">
          <h2><i class="mdi mdi-shield-key-outline"></i> 鉴权方式</h2>
          <p>所有 API 请求必须携带 API 密钥，通过 HTTP Header 传递：</p>
          <div class="code-block">
            <span class="lang-label">Header</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx</pre>
          </div>
          <h3>获取 API 密钥</h3>
          <ul>
            <li>登录个人中心 → API 密钥管理 → 点击「创建密钥」</li>
            <li>密钥明文首次创建时展示一次；之后可在列表点击复制，不再回显明文</li>
            <li>数据库保存 SHA-256 哈希与加密副本，仅本人登录后可主动复制</li>
            <li>每个用户最多可创建 20 个密钥</li>
            <li>密钥可随时启用/禁用/删除/重新生成</li>
          </ul>
          <div class="warn-box">
            <p><i class="mdi mdi-alert-outline" style="color:#f59e0b"></i> 密钥泄露后请立即在个人中心重新生成或禁用，旧密钥将立即失效。</p>
          </div>
        </section>

        <!-- 上传接口 -->
        <section class="doc-card" id="upload">
          <h2><i class="mdi mdi-cloud-upload-outline"></i> 上传接口</h2>

          <h3>查询可用接口（GET）</h3>
          <p><span class="method-badge method-post" style="background:rgba(59,130,246,0.15);color:#3b82f6;border-color:rgba(59,130,246,0.3);">GET</span> <code>/api/api_upload.php</code></p>
          <p>上传前可通过 GET 请求查询当前用户可用的图床接口列表，获取每个接口的唯一标识（<code>id</code>），用于 POST 上传时传 <code>api</code> 参数。响应中每个接口的 <code>max_size</code> 统一为字节数（S3 接口同样按字节返回）。</p>
          <div class="code-block">
            <span class="lang-label">bash</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>curl <?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php \
  -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"</pre>
          </div>
          <p>响应示例：</p>
          <div class="code-block">
            <span class="lang-label">JSON</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>{
  "code": 200,
  "msg": "获取成功",
  "data": {
    "interfaces": [
      { "id": "cfbed", "name": "自建图床", "max_size": 104857600 },
      { "id": "360", "name": "360图床", "max_size": 10485760 },
      { "id": "s3_0", "name": "我的S3存储", "max_size": 52428800, "s3_id": 0 }
    ]
  }
}</pre>
          </div>

          <h3>上传图片（POST）</h3>
          <p><span class="method-badge method-post">POST</span> <code>/api/api_upload.php</code></p>
          <h3>请求头</h3>
          <table class="param-table">
            <thead><tr><th>Header</th><th>必填</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>Authorization</td><td><span class="req">是</span></td><td>Bearer Token，格式 <code>Bearer sk-xxx</code></td></tr>
              <tr><td>Content-Type</td><td>自动</td><td>使用 FormData 时浏览器自动设置</td></tr>
            </tbody>
          </table>
          <h3>请求参数（multipart/form-data）</h3>
          <table class="param-table">
            <thead><tr><th>参数</th><th>必填</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>file</td><td><span class="req">是</span></td><td>图片文件；网关支持 GIF/JPEG/PNG/WEBP/BMP，SCDN 接口另支持 TIFF 与 mp4/webm/mov/avi 视频，实际可用格式以所选接口为准</td></tr>
              <tr><td>api</td><td><span class="req">是*</span></td><td>图床接口标识（字符串），如 <code>cfbed</code>、<code>360</code>、<code>local</code>。使用 S3 时无需传此参数</td></tr>
              <tr><td>s3_id</td><td><span class="opt">否</span></td><td>S3 存储配置 ID（数字）。使用 S3 存储时传此参数代替 <code>api</code>；同时传 <code>api</code> 与 <code>s3_id</code> 时以 <code>s3_id</code> 为准</td></tr>
            </tbody>
          </table>
          <p style="font-size:0.78rem;color:var(--muted);">* <code>api</code> 和 <code>s3_id</code> 二选一，必须传其中一个。实际单文件上限取「接口单文件限制」与「服务器 PHP 上传上限（upload_max_filesize / post_max_size）」的较小值。</p>

          <h3>您的可用图床接口</h3>
          <p style="font-size:0.8rem;">以下是根据您当前套餐所绑定的接口分组、已开启的图床接口列表。套餐到期后可用接口会自动同步更新。调用 GET 接口可获取相同的列表用于程序对接。</p>
          <?php if($docUserId > 0): ?>
            <div class="note-box" style="background:rgba(34,197,94,0.08);border-left-color:#22c55e;">
              <p><i class="mdi mdi-account-check" style="color:#22c55e"></i> 当前身份：<strong><?php echo htmlspecialchars($docUserName);?></strong>
              <?php if($docPkgName !== ''):?> | 套餐：<strong><?php echo htmlspecialchars($docPkgName);?></strong><?php endif;?>
              <?php if($docPkgExpired):?> <span style="color:#ef4444;">（已过期，已回退默认套餐）</span><?php endif;?>
              | 认证方式：<code><?php echo $docAuthMethod === 'bearer' ? 'API 密钥' : 'Session 登录';?></code></p>
            </div>
            <?php if(!empty($docVisibleApis) || !empty($docVisibleS3)): ?>
            <table class="param-table">
              <thead><tr><th>标识</th><th>名称</th><th>状态</th><th>单文件限制</th></tr></thead>
              <tbody>
                <?php foreach($docVisibleApis as $key => $info): ?>
                <tr>
                  <td><?php echo htmlspecialchars((string)$key);?></td>
                  <td><?php echo htmlspecialchars((string)$info['name']);?></td>
                  <td><span style="color:#22c55e;font-weight:600;">可用</span></td>
                  <td><?php echo $info['max_size'];?>MB</td>
                </tr>
                <?php endforeach;?>
                <?php foreach($docVisibleS3 as $s3Idx => $s3Cfg): ?>
                <tr>
                  <td>s3_<?php echo (int)$s3Idx;?></td>
                  <td><?php echo isset($s3Cfg['name']) ? htmlspecialchars((string)$s3Cfg['name']) : 'S3存储#'.(int)$s3Idx;?></td>
                  <td><span style="color:#22c55e;font-weight:600;">可用</span></td>
                  <td><?php
                    $docS3MaxMb = isset($s3Cfg['max_size']) ? (float)$s3Cfg['max_size'] : 10;
                    if($docS3MaxMb <= 0) $docS3MaxMb = 10;
                    echo rtrim(rtrim(number_format($docS3MaxMb, 2, '.', ''), '0'), '.') . 'MB';
                  ?></td>
                </tr>
                <?php endforeach;?>
              </tbody>
            </table>
            <?php else: ?>
            <div class="warn-box">
              <p><i class="mdi mdi-alert-outline" style="color:#f59e0b"></i> 当前套餐未绑定任何可用图床接口。请升级套餐或联系管理员。</p>
            </div>
            <?php endif;?>
          <?php else: ?>
            <div class="warn-box">
              <p><i class="mdi mdi-lock-outline" style="color:#f59e0b"></i> 请先<a href="user/login.php" style="color:var(--primary);font-weight:600;">登录</a>或在请求头中携带 API 密钥（<code>Authorization: Bearer sk-xxx</code>）以查看您当前套餐可用的图床接口列表。</p>
            </div>
          <?php endif;?>
          <div class="note-box">
            <p><i class="mdi mdi-lightbulb-on-outline" style="color:var(--primary)"></i> 可用接口取决于您的套餐所绑定的接口分组。上传时若图床接口处于关闭状态，服务端将返回 <code>403 图床接口已关闭</code>。请通过 GET 请求确认接口可用性后再上传。</p>
          </div>
        </section>

        <!-- 响应格式 -->
        <section class="doc-card" id="response">
          <h2><i class="mdi mdi-code-json"></i> 响应格式</h2>
          <p>所有响应均为 JSON 格式，统一结构如下：</p>
          <div class="code-block">
            <span class="lang-label">JSON</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>{
  "code": 200,
  "msg": "上传成功",
  "data": {
    "url": "https://example.com/image.png",
    "filename": "photo.png",
    "size": 102400,
    "api_type": "360"
  }
}</pre>
          </div>
          <h3>字段说明</h3>
          <table class="param-table">
            <thead><tr><th>字段</th><th>类型</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>code</td><td>int</td><td>状态码，200 表示成功</td></tr>
              <tr><td>msg</td><td>string</td><td>状态描述信息</td></tr>
              <tr><td>data.url</td><td>string</td><td>上传后的图片访问地址（成功时返回）</td></tr>
              <tr><td>data.filename</td><td>string</td><td>原始文件名</td></tr>
              <tr><td>data.size</td><td>int</td><td>文件大小（字节）</td></tr>
              <tr><td>data.api_type</td><td>string</td><td>使用的图床类型标识</td></tr>
            </tbody>
          </table>
        </section>

        <!-- 错误码 -->
        <section class="doc-card" id="errors">
          <h2><i class="mdi mdi-alert-circle-outline"></i> 错误码</h2>
          <table class="param-table error-table">
            <thead><tr><th>HTTP 状态码</th><th>code</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>200</td><td>200</td><td>上传成功</td></tr>
              <tr><td>400</td><td>400</td><td>请求参数错误（缺少 file / api 接口标识 / 文件类型不支持）</td></tr>
              <tr><td>401</td><td>401</td><td>鉴权失败（未提供密钥 / 密钥格式错误 / 密钥无效或已禁用）</td></tr>
              <tr><td>403</td><td>403</td><td>禁止访问（账户被禁用 / 图床接口已关闭 / 套餐无权使用此接口）</td></tr>
              <tr><td>405</td><td>405</td><td>请求方法不允许（仅支持 POST / GET）</td></tr>
              <tr><td>413</td><td>413</td><td>存储空间不足，或文件超过服务器接收上限（upload_max_filesize / post_max_size）</td></tr>
              <tr><td>500</td><td>500</td><td>服务端错误（图床上游返回失败）</td></tr>
            </tbody>
          </table>
          <h3>错误响应示例</h3>
          <div class="code-block">
            <span class="lang-label">JSON</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>{
  "code": 401,
  "msg": "API 密钥无效或已被禁用"
}</pre>
          </div>
        </section>

        <!-- 代码示例 -->
        <section class="doc-card" id="examples">
          <h2><i class="mdi mdi-code-tags"></i> 代码示例</h2>

          <h3>cURL</h3>
          <div class="code-block">
            <span class="lang-label">bash</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>curl -X POST <?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php \
  -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" \
  -F "file=@/path/to/image.png" \
  -F "api=360"</pre>
          </div>

          <h3>PHP</h3>
          <div class="code-block">
            <span class="lang-label">php</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>&lt;?php
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, '<?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php');
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
]);
curl_setopt($ch, CURLOPT_POSTFIELDS, [
    'file' => new CURLFile('/path/to/image.png'),
    'api'  => '360',
]);
$response = curl_exec($ch);
unset($ch);

$result = json_decode($response, true);
if ($result['code'] === 200) {
    echo '图片地址：' . $result['data']['url'];
} else {
    echo '上传失败：' . $result['msg'];
}</pre>
          </div>

          <h3>Python</h3>
          <div class="code-block">
            <span class="lang-label">python</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>import requests

url = '<?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php'
headers = {'Authorization': 'Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'}
files = {'file': open('/path/to/image.png', 'rb')}
data = {'api': '360'}

resp = requests.post(url, headers=headers, files=files, data=data)
result = resp.json()

if result['code'] == 200:
    print('图片地址：', result['data']['url'])
else:
    print('上传失败：', result['msg'])</pre>
          </div>

          <h3>JavaScript (Fetch)</h3>
          <div class="code-block">
            <span class="lang-label">javascript</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>const formData = new FormData();
formData.append('file', fileInput.files[0]);
formData.append('api', '360');

const resp = await fetch('<?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php', {
  method: 'POST',
  headers: { 'Authorization': 'Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' },
  body: formData,
});

const result = await resp.json();
if (result.code === 200) {
  console.log('图片地址：', result.data.url);
} else {
  console.error('上传失败：', result.msg);
}</pre>
          </div>

          <h3>JavaScript (axios)</h3>
          <div class="code-block">
            <span class="lang-label">javascript</span>
            <button class="copy-code" onclick="copyCode(this)">复制</button>
            <pre>import axios from 'axios';

const formData = new FormData();
formData.append('file', file);
formData.append('api', '360');

const { data: result } = await axios.post(
  '<?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php',
  formData,
  { headers: { 'Authorization': 'Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' } }
);

if (result.code === 200) {
  console.log('图片地址：', result.data.url);
} else {
  console.error('上传失败：', result.msg);
}</pre>
          </div>
        </section>

        <!-- 注意事项 -->
        <section class="doc-card" id="notes">
          <h2><i class="mdi mdi-flag-outline"></i> 注意事项</h2>
          <ul>
            <li><strong>密钥安全</strong>：切勿将密钥硬编码到前端代码或公开仓库中，建议通过环境变量管理</li>
            <li><strong>接口标识</strong>：<code>api</code> 参数使用字符串标识（如 <code>cfbed</code>、<code>360</code>），非数字索引。完整列表见上方「您的可用图床接口」或调用 GET 接口查询</li>
            <li><strong>套餐绑定</strong>：可用的图床接口由您的套餐所绑定的接口分组决定，并非所有已开启的接口都可使用。套餐到期后接口列表会自动同步更新为默认套餐的接口</li>
            <li><strong>接口开关</strong>：上传前检测图床接口是否已开启，关闭状态返回 <code>403 图床接口已关闭</code>。建议先调用 GET 接口确认可用性</li>
            <li><strong>文件限制</strong>：仅支持真实图片文件（通过服务端 getimagesize 校验），禁止上传可执行文件；SCDN 接口额外允许 TIFF 图片与 mp4/webm/mov/avi 视频</li>
            <li><strong>文件重命名</strong>：服务端会强制重写文件名（随机字符 + 安全后缀），杜绝伪造扩展名</li>
            <li><strong>套餐限制</strong>：API 上传受用户套餐约束，无权使用的图床接口会返回 <code>403 当前套餐无权使用此上传接口</code></li>
            <li><strong>存储配额</strong>：上传文件大小计入用户存储配额，超额返回 413</li>
            <li><strong>CORS</strong>：API 支持跨域调用，可直接在浏览器端使用</li>
            <li><strong>并发限制</strong>：建议控制并发数在 5 以内，避免触发上游图床限流</li>
            <li><strong>密钥管理</strong>：密钥可在个人中心随时创建/查看/重新生成/禁用/删除</li>
          </ul>
          <div class="warn-box">
            <p><i class="mdi mdi-alert-outline" style="color:#f59e0b"></i> 滥用 API（大量无效请求、恶意上传等）可能导致密钥被禁用或账户被封禁。</p>
          </div>
        </section>
      </div>
    </div>
  </div>

  <script>
  function copyCode(btn) {
    var pre = btn.parentElement.querySelector('pre');
    if (!pre) return;
    var text = pre.textContent;
    navigator.clipboard.writeText(text).then(function() {
      btn.textContent = '已复制';
      setTimeout(function() { btn.textContent = '复制'; }, 1500);
    }).catch(function() {
      btn.textContent = '复制失败';
      setTimeout(function() { btn.textContent = '复制'; }, 1500);
    });
  }
  </script>
</body>
</html>
