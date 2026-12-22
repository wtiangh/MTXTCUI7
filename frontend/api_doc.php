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
<script>try{var t=localStorage.getItem('theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
<link href="assets/css/ui3.css?v=20261222a" rel="stylesheet">
</head>
<body>
<header class="site">
  <div class="wrap nav" id="siteNav">
    <a class="logo" href="index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
    <button class="btn sm burger" type="button" aria-label="展开菜单" data-nav-toggle></button>
    <nav>
      <a href="index.php">首页</a>
      <a href="index.php#features">产品功能</a>
      <a href="index.php#providers">图床接口</a>
      <a href="api_doc.php" aria-current="page">API 文档</a>
      <a href="guide.php">使用指南</a>
      <a href="index.php#pricing">套餐配额</a>
    </nav>
    <span class="sp"></span>
    <button class="btn sm" type="button" data-theme-toggle aria-label="切换深色模式" title="深色 / 浅色"></button>
    <?php if (!empty($isUserLoggedIn)): ?>
    <a class="btn sm" href="user/">进入个人中心</a>
    <?php else: ?>
    <a class="btn sm" href="user/login.php">登录</a>
    <a class="btn sm primary" href="user/register.php">免费注册</a>
    <?php endif; ?>
  </div>
</header>

<main>
  <div class="wrap" style="padding-top:34px">
    <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
      <h1 style="font-size:32px;margin:8px 0;flex:1">API 对接文档</h1>
    </div>
    <p class="muted">Bearer 密钥鉴权，GET 查询可用接口，POST 上传图片；错误使用 HTTP 语义状态码。</p>
  </div>
  <div class="wrap doc" style="padding-top:14px">
    <aside class="toc" aria-label="文档目录">
      <h5>目录</h5>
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
          <h2>概览</h2>
          <p><?php echo htmlspecialchars($siteName);?> 提供基于 HTTP 的图片上传 API，允许第三方应用通过编程方式上传图片到本站托管的图床。</p>
          <ul>
            <li><strong>Base URL</strong>：<code><?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php</code></li>
            <li><strong>请求方式</strong>：POST 上传图片（<code>multipart/form-data</code>）/ GET 查询可用接口</li>
            <li><strong>鉴权方式</strong>：Bearer Token（API 密钥）</li>
            <li><strong>返回格式</strong>：JSON</li>
            <li><strong>字符编码</strong>：UTF-8</li>
          </ul>
          <div class="note">
            <p>使用 API 前需先在「个人中心 - API 密钥管理」创建密钥，密钥格式为 <code>sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx</code>。上传时需同时提供 API 密钥和图床接口标识（<code>api</code> 参数）。可用的图床接口取决于您的套餐所绑定的接口分组，套餐到期后接口列表会自动同步更新。</p>
          </div>
        </section>

        <!-- 鉴权方式 -->
        <section class="doc-card" id="auth">
          <h2>鉴权方式</h2>
          <p>所有 API 请求必须携带 API 密钥，通过 HTTP Header 传递：</p>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx</code></div>
          <h3>获取 API 密钥</h3>
          <ul>
            <li>登录个人中心 → API 密钥管理 → 点击「创建密钥」</li>
            <li>密钥明文首次创建时展示一次；之后可在列表点击复制，不再回显明文</li>
            <li>数据库保存 SHA-256 哈希与加密副本，仅本人登录后可主动复制</li>
            <li>每个用户最多可创建 <?php echo (int)API_KEY_MAX_PER_USER;?> 个密钥</li>
            <li>密钥可随时启用/禁用/删除/重新生成</li>
          </ul>
          <div class="warnbox">
            <p>密钥泄露后请立即在个人中心重新生成或禁用，旧密钥将立即失效。</p>
          </div>
        </section>

        <!-- 上传接口 -->
        <section class="doc-card" id="upload">
          <h2>上传接口</h2>

          <h3>查询可用接口（GET）</h3>
          <p><span class="tag blue">GET</span> <code>/api/api_upload.php</code></p>
          <p>上传前可通过 GET 请求查询当前用户可用的图床接口列表，获取每个接口的唯一标识（<code>id</code>），用于 POST 上传时传 <code>api</code> 参数。响应中每个接口的 <code>max_size</code> 统一为字节数（S3 接口同样按字节返回）。</p>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">curl <?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php \
  -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"</code></div>
          <p>响应示例：</p>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">{
  "code": 200,
  "msg": "获取成功",
  "data": {
    "interfaces": [
      { "id": "cfbed", "name": "自建图床", "max_size": 104857600 },
      { "id": "360", "name": "360图床", "max_size": 10485760 },
      { "id": "s3_0", "name": "我的S3存储", "max_size": 52428800, "s3_id": 0 }
    ]
  }
}</code></div>

          <h3>上传图片（POST）</h3>
          <p><span class="tag blue">POST</span> <code>/api/api_upload.php</code></p>
          <h3>请求头</h3>
          <div class="table-scroll"><table class="tbl">
            <thead><tr><th>Header</th><th>必填</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>Authorization</td><td><span class="tag ok">是</span></td><td>Bearer Token，格式 <code>Bearer sk-xxx</code></td></tr>
              <tr><td>Content-Type</td><td>自动</td><td>使用 FormData 时浏览器自动设置</td></tr>
            </tbody>
          </table></div>
          <h3>请求参数（multipart/form-data）</h3>
          <div class="table-scroll"><table class="tbl">
            <thead><tr><th>参数</th><th>必填</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>file</td><td><span class="tag ok">是</span></td><td>图片文件；网关支持 GIF/JPEG/PNG/WEBP/BMP，SCDN 接口另支持 TIFF 与 mp4/webm/mov/avi 视频，实际可用格式以所选接口为准</td></tr>
              <tr><td>api</td><td><span class="tag ok">是*</span></td><td>图床接口标识（字符串），如 <code>cfbed</code>、<code>360</code>、<code>local</code>。使用 S3 时无需传此参数</td></tr>
              <tr><td>s3_id</td><td><span class="tag">否</span></td><td>S3 存储配置 ID（数字）。使用 S3 存储时传此参数代替 <code>api</code>；同时传 <code>api</code> 与 <code>s3_id</code> 时以 <code>s3_id</code> 为准</td></tr>
            </tbody>
          </table></div>
          <p style="font-size:0.78rem;color:var(--muted);">* <code>api</code> 和 <code>s3_id</code> 二选一，必须传其中一个。实际单文件上限取「接口单文件限制」与「服务器 PHP 上传上限（upload_max_filesize / post_max_size）」的较小值。</p>

          <h3>您的可用图床接口</h3>
          <p style="font-size:0.8rem;">以下是根据您当前套餐所绑定的接口分组、已开启的图床接口列表。套餐到期后可用接口会自动同步更新。调用 GET 接口可获取相同的列表用于程序对接。</p>
          <?php if($docUserId > 0): ?>
            <div class="note" style="background:rgba(34,197,94,0.08);border-left-color:#22c55e;">
              <p>当前身份：<strong><?php echo htmlspecialchars($docUserName);?></strong>
              <?php if($docPkgName !== ''):?> | 套餐：<strong><?php echo htmlspecialchars($docPkgName);?></strong><?php endif;?>
              <?php if($docPkgExpired):?> <span style="color:#ef4444;">（已过期，已回退默认套餐）</span><?php endif;?>
              | 认证方式：<code><?php echo $docAuthMethod === 'bearer' ? 'API 密钥' : 'Session 登录';?></code></p>
            </div>
            <?php if(!empty($docVisibleApis) || !empty($docVisibleS3)): ?>
            <div class="table-scroll"><table class="tbl">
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
            </table></div>
            <?php else: ?>
            <div class="warnbox">
              <p>当前套餐未绑定任何可用图床接口。请升级套餐或联系管理员。</p>
            </div>
            <?php endif;?>
          <?php else: ?>
            <div class="warnbox">
              <p>请先<a href="user/login.php" style="color:var(--primary);font-weight:600;">登录</a>或在请求头中携带 API 密钥（<code>Authorization: Bearer sk-xxx</code>）以查看您当前套餐可用的图床接口列表。</p>
            </div>
          <?php endif;?>
          <div class="note">
            <p>可用接口取决于您的套餐所绑定的接口分组。上传时若图床接口处于关闭状态，服务端将返回 <code>403 图床接口已关闭</code>。请通过 GET 请求确认接口可用性后再上传。</p>
          </div>
        </section>

        <!-- 响应格式 -->
        <section class="doc-card" id="response">
          <h2>响应格式</h2>
          <p>所有响应均为 JSON 格式，统一结构如下：</p>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">{
  "code": 200,
  "msg": "上传成功",
  "data": {
    "url": "https://example.com/image.png",
    "filename": "photo.png",
    "size": 102400,
    "api_type": "360"
  }
}</code></div>
          <h3>字段说明</h3>
          <div class="table-scroll"><table class="tbl">
            <thead><tr><th>字段</th><th>类型</th><th>说明</th></tr></thead>
            <tbody>
              <tr><td>code</td><td>int</td><td>状态码，200 表示成功</td></tr>
              <tr><td>msg</td><td>string</td><td>状态描述信息</td></tr>
              <tr><td>data.url</td><td>string</td><td>上传后的图片访问地址（成功时返回）</td></tr>
              <tr><td>data.filename</td><td>string</td><td>原始文件名</td></tr>
              <tr><td>data.size</td><td>int</td><td>文件大小（字节）</td></tr>
              <tr><td>data.api_type</td><td>string</td><td>使用的图床类型标识</td></tr>
            </tbody>
          </table></div>
        </section>

        <!-- 错误码 -->
        <section class="doc-card" id="errors">
          <h2>错误码</h2>
          <div class="table-scroll"><table class="tbl">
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
          </table></div>
          <h3>错误响应示例</h3>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">{
  "code": 401,
  "msg": "API 密钥无效或已被禁用"
}</code></div>
        </section>

        <!-- 代码示例 -->
        <section class="doc-card" id="examples">
          <h2>代码示例</h2>

          <h3>cURL</h3>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">curl -X POST <?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php \
  -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" \
  -F "file=@/path/to/image.png" \
  -F "api=360"</code></div>

          <h3>PHP</h3>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">&lt;?php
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
}</code></div>

          <h3>Python</h3>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">import requests

url = '<?php echo htmlspecialchars($siteUrl);?>/api/api_upload.php'
headers = {'Authorization': 'Bearer sk-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'}
files = {'file': open('/path/to/image.png', 'rb')}
data = {'api': '360'}

resp = requests.post(url, headers=headers, files=files, data=data)
result = resp.json()

if result['code'] == 200:
    print('图片地址：', result['data']['url'])
else:
    print('上传失败：', result['msg'])</code></div>

          <h3>JavaScript (Fetch)</h3>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">const formData = new FormData();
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
}</code></div>

          <h3>JavaScript (axios)</h3>
          <div class="codebox"><button class="btn sm copybtn" type="button" onclick="copyFrom(this)">复制</button><code class="blk">import axios from 'axios';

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
}</code></div>
        </section>

        <!-- 注意事项 -->
        <section class="doc-card" id="notes">
          <h2>注意事项</h2>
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
          <div class="warnbox">
            <p>滥用 API（大量无效请求、恶意上传等）可能导致密钥被禁用或账户被封禁。</p>
          </div>
        </section>
    </div>
  </div>
</main>

<footer class="site">
  <div class="wrap">
    <?php
      $docDesc = trim((string)($conf['description'] ?? ''));
      $docEmail = trim((string)($conf['email'] ?? ''));
    ?>
    <div class="foot<?php echo $docEmail === '' ? ' cols3' : ''; ?>">
      <div>
        <a class="logo" href="index.php"><span class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/></svg></span><span><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?><em>聚合图床</em></span></a>
        <?php if ($docDesc !== ''): ?><p class="muted small" style="max-width:300px"><?php echo htmlspecialchars($docDesc, ENT_QUOTES, 'UTF-8');?></p><?php endif; ?>
      </div>
      <div><h5>产品</h5><a href="index.php">首页</a><a href="index.php#features">产品功能</a><a href="index.php#pricing">套餐配额</a></div>
      <div><h5>开发者</h5><a href="api_doc.php">API 文档</a><a href="guide.php">使用指南</a></div>
      <?php if ($docEmail !== ''): ?>
      <div><h5>联系</h5><a href="mailto:<?php echo htmlspecialchars($docEmail, ENT_QUOTES, 'UTF-8');?>"><?php echo htmlspecialchars($docEmail, ENT_QUOTES, 'UTF-8');?></a></div>
      <?php endif; ?>
    </div>
    <div style="border-top:1px solid var(--film-line);margin-top:28px;padding-top:18px" class="small muted">
      <span>© <?php echo date('Y');?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');?></span>
    </div>
  </div>
</footer>

  <script>
  function copyFrom(btn) {
    var box = btn.closest('.codebox');
    var code = box ? box.querySelector('code') : null;
    if (!code) return;
    if (window.UI3) { UI3.copy(code.textContent, '已复制'); }
  }
  document.querySelectorAll('[data-nav-toggle]').forEach(function(b){
    b.addEventListener('click', function(){ var n=document.getElementById('siteNav'); if(n) n.classList.toggle('open'); });
  });
  </script>
<script src="assets/js/ui3.js?v=20261222a"></script>
</body>
</html>
