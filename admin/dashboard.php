<?php
/**
 * @file dashboard.php
 * @description 后台仪表盘页面，展示系统概览统计（图片数、用户数、存储用量、接口状态）
 *              及上传趋势（周/月/年）+ 图床接口分布（环形图）
 * @author AI
 * @version 1.4.0
 * @date 2026-08-09
 */
declare(strict_types=1);

ini_set("display_errors", 0);
require('../inc/core/lang.php');
require('../inc/core/common.php');
require('../inc/core/icon.php');
if(!isset($islogin) || $islogin!=1) exit('<script>parent.location.href="login.php";</script>');

// 统计API接口信息
$apiList = array(
    array('key' => '360',        'name' => '360图床',       'icon' => 'mdi-cloud-upload',        'enable' => 'api_360_enable'),
    array('key' => 'local',      'name' => '本地上传',       'icon' => 'mdi-monitor-screenshot',  'enable' => 'api_local_enable'),
    array('key' => 'picui',      'name' => 'PICUI图床',     'icon' => 'mdi-image-outline',       'enable' => 'api_picui_enable'),
    array('key' => 'dbimg',      'name' => 'DBIMG图床',     'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_dbimg_enable'),
    array('key' => 'boltp',      'name' => '闪电图床',      'icon' => 'mdi-flash-outline',        'enable' => 'api_boltp_enable'),
    array('key' => 'tuchuang',   'name' => 'tuchuang图床',  'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_tuchuang_enable'),
    array('key' => 'link',       'name' => 'LINK图床',       'icon' => 'mdi-link-variant',         'enable' => 'api_link_enable'),
    array('key' => 'frimg',      'name' => '帧屿图床',       'icon' => 'mdi-image-outline',        'enable' => 'api_frimg_enable'),
    array('key' => '8upload',    'name' => '8upload图床',   'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_8upload_enable'),
    array('key' => 'chevereto',  'name' => 'PlcGO图床',      'icon' => 'mdi-cloud-outline',       'enable' => 'api_chevereto_enable'),
    array('key' => 'zhongzhuan', 'name' => '凌云图床',       'icon' => 'mdi-server',              'enable' => 'api_zhongzhuan_enable'),
    array('key' => 'yiyunt',     'name' => '怡云图床',       'icon' => 'mdi-weather-cloudy',      'enable' => 'api_yiyunt_enable'),
    array('key' => 'cfbed',      'name' => '自建图床',       'icon' => 'mdi-cloud-braces',         'enable' => 'api_cfbed_enable'),
    array('key' => 'scdn',       'name' => 'SCDN图床',       'icon' => 'mdi-flash-outline',       'enable' => 'api_scdn_enable'),
    array('key' => 'imgbb',      'name' => 'ImgBB图床',      'icon' => 'mdi-image-area',          'enable' => 'api_imgbb_enable'),
    array('key' => 'postimage',  'name' => 'PostImage',      'icon' => 'mdi-image-outline',       'enable' => 'api_postimage_enable'),
    array('key' => 'imgurla',    'name' => 'Imgur.LA图床',   'icon' => 'mdi-link-variant',        'enable' => 'api_imgurla_enable'),
    array('key' => 'helloimg',   'name' => 'Hello图床',       'icon' => 'mdi-hand-wave-outline',   'enable' => 'api_helloimg_enable'),
    array('key' => 'stardots',   'name' => 'StarDots图床',   'icon' => 'mdi-star-circle-outline', 'enable' => 'api_stardots_enable'),
    array('key' => 'remit',      'name' => 'Remit图床',      'icon' => 'mdi-image-outline',        'enable' => 'api_remit_enable'),
    array('key' => 'beeimg',     'name' => '蜜蜂图床',       'icon' => 'mdi-bee',                 'enable' => 'api_beeimg_enable'),
    array('key' => 'meituan',    'name' => '美团创作图床',   'icon' => 'mdi-food-outline',        'enable' => 'api_meituan_enable'),
    array('key' => 'alibaba',    'name' => '阿里巴巴图床',   'icon' => 'mdi-shopping-outline',     'enable' => 'api_alibaba_enable'),
    array('key' => 'suning',     'name' => '苏宁易购图床',   'icon' => 'mdi-store-outline',       'enable' => 'api_suning_enable'),
    array('key' => 'meipai',     'name' => '美拍网图床',     'icon' => 'mdi-camera-outline',      'enable' => 'api_meipai_enable'),
    array('key' => 'alipay',     'name' => '支付宝图床',     'icon' => 'mdi-credit-card-outline',  'enable' => 'api_alipay_enable'),
    array('key' => 'phototourl', 'name' => 'PHOTO图床',     'icon' => 'mdi-camera-outline',       'enable' => 'api_phototourl_enable'),
    array('key' => 'imgloc',     'name' => 'IMGLOC图床',    'icon' => 'mdi-image-outline',        'enable' => 'api_imgloc_enable'),
    array('key' => 'locimg',     'name' => 'LOC图床',       'icon' => 'mdi-map-marker-outline',   'enable' => 'api_locimg_enable'),
    array('key' => 'jisu',       'name' => '极速图床',      'icon' => 'mdi-speedometer',          'enable' => 'api_jisu_enable'),
    array('key' => 'yopngs',     'name' => '有图床',        'icon' => 'mdi-image-outline',        'enable' => 'api_yopngs_enable'),
    array('key' => 'feria',      'name' => '风筝图床',      'icon' => 'mdi-kite-outline',         'enable' => 'api_feria_enable'),
    array('key' => 'gurl',       'name' => 'Telegraph图床', 'icon' => 'mdi-telegraph',            'enable' => 'api_gurl_enable'),
    array('key' => 'ljpic',      'name' => '云间图床',      'icon' => 'mdi-weather-cloudy',       'enable' => 'api_ljpic_enable'),
    array('key' => 'dogimg',     'name' => '狗狗图床',      'icon' => 'mdi-dog',                  'enable' => 'api_dogimg_enable'),
    array('key' => 'pnglog',     'name' => '盘络图床',      'icon' => 'mdi-image-outline',        'enable' => 'api_pnglog_enable'),
    array('key' => 'lvse',       'name' => '绿色图床',      'icon' => 'mdi-leaf',                 'enable' => 'api_lvse_enable'),
    array('key' => 'fatcat',     'name' => '肥喵图床',      'icon' => 'mdi-cat',                  'enable' => 'api_fatcat_enable'),
    array('key' => '131img',     'name' => '131图床',       'icon' => 'mdi-image-multiple-outline','enable' => 'api_131img_enable'),
    array('key' => 'feimg',      'name' => 'FE图床',        'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_feimg_enable'),
    array('key' => 'yootn',      'name' => '友藤图床',      'icon' => 'mdi-vector-triangle',      'enable' => 'api_yootn_enable'),
    array('key' => 'czl',        'name' => 'CZL图床',       'icon' => 'mdi-image-outline',        'enable' => 'api_czl_enable'),
    array('key' => 'tutu',       'name' => 'TUTU图床',      'icon' => 'mdi-image-multiple-outline','enable' => 'api_tutu_enable'),
    array('key' => 'uuimg',      'name' => '悠悠图床',      'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_uuimg_enable'),
    array('key' => 'tuwu',       'name' => '图屋图床',      'icon' => 'mdi-home-outline',         'enable' => 'api_tuwu_enable'),
    array('key' => 'urusai',     'name' => 'UR图床',        'icon' => 'mdi-image-filter-drama',   'enable' => 'api_urusai_enable'),
    array('key' => 'imgcc',      'name' => '云图床',        'icon' => 'mdi-cloud-check-outline',  'enable' => 'api_imgcc_enable'),
    array('key' => 'imgdata',    'name' => 'ImgURL图床',    'icon' => 'mdi-database-outline',     'enable' => 'api_imgdata_enable'),
    array('key' => 'you',        'name' => 'You图床',       'icon' => 'mdi-account-box-outline',  'enable' => 'api_you_enable'),
    array('key' => 'uploads',    'name' => 'uploads图床',   'icon' => 'mdi-upload-network-outline','enable' => 'api_uploads_enable'),
    array('key' => 's500',       'name' => '500图床',       'icon' => 'mdi-numeric-500-box-outline','enable' => 'api_s500_enable'),
    array('key' => 'z2m',        'name' => 'z2m图床',       'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_z2m_enable'),
    array('key' => 'heilo',      'name' => '嘿咯图床',      'icon' => 'mdi-image-multiple-outline','enable' => 'api_heilo_enable'),
    array('key' => 'pngcdn',     'name' => '云朵图床',      'icon' => 'mdi-cloud-outline',        'enable' => 'api_pngcdn_enable'),
    array('key' => 'naixiai',    'name' => '奶昔图床',      'icon' => 'mdi-cup-outline',          'enable' => 'api_naixiai_enable'),
    array('key' => 'youzan',     'name' => '有赞图床',      'icon' => 'mdi-storefront-outline',   'enable' => 'api_youzan_enable'),
    array('key' => 'imgw',       'name' => '图网图床',       'icon' => 'mdi-cloud-upload-outline', 'enable' => 'api_imgw_enable'),
    array('key' => 'xwyue',      'name' => '星跃图床',       'icon' => 'mdi-cloud-upload',         'enable' => 'api_xwyue_enable'),
    array('key' => 'keye',       'name' => '珂艺云图床',     'icon' => 'mdi-cloud-sync',           'enable' => 'api_keye_enable'),
    array('key' => 'shaitu',     'name' => '晒图图床',       'icon' => 'mdi-image-multiple',       'enable' => 'api_shaitu_enable'),
    array('key' => '521',        'name' => '521图床',        'icon' => 'mdi-numeric-5-box-multiple-outline','enable' => 'api_521_enable'),
    array('key' => '32cha',      'name' => '三二查图床',      'icon' => 'mdi-image-filter-hdr',     'enable' => 'api_32cha_enable'),
    array('key' => 'guaigua',    'name' => '乖乖图床',       'icon' => 'mdi-emoticon-happy',       'enable' => 'api_guaigua_enable'),
);

// 构造 key => name 映射（用于图床接口分布显示名）
$apiNameMap = [];
foreach ($apiList as $a) { $apiNameMap[$a['key']] = $a['name']; }

$totalCount = count($apiList);
$enabledCount = 0;
$disabledCount = 0;

foreach ($apiList as &$api) {
    $isEnabled = empty($api['enable']) ? true : api_config_enabled($conf, $api['key']);
    $api['enabled'] = $isEnabled;
    if ($isEnabled) {
        $enabledCount++;
    } else {
        $disabledCount++;
    }
}
unset($api);

$defaultApi = isset($conf['api_default']) ? $conf['api_default'] : 'local';
$defaultName = '未知';
foreach ($apiList as $api) {
    if ($api['key'] === $defaultApi) {
        $defaultName = $api['name'];
        break;
    }
}

// 系统概览统计：图片数量、用户数量、启用用户、存储用量
$totalImages  = function_exists('pkg_safe_count') ? pkg_safe_count($DB, "SELECT COUNT(*) FROM eecms_images") : (int)$DB->count("SELECT COUNT(*) FROM eecms_images");
$totalUsers   = function_exists('pkg_safe_count') ? pkg_safe_count($DB, "SELECT COUNT(*) FROM eecms_users") : (int)$DB->count("SELECT COUNT(*) FROM eecms_users");
$activeUsers  = function_exists('pkg_safe_count') ? pkg_safe_count($DB, "SELECT COUNT(*) FROM eecms_users WHERE status=1") : (int)$DB->count("SELECT COUNT(*) FROM eecms_users WHERE status=1");
$totalSizeRaw = function_exists('pkg_safe_count') ? pkg_safe_count($DB, "SELECT COALESCE(SUM(size),0) FROM eecms_images") : (int)$DB->count("SELECT COALESCE(SUM(size),0) FROM eecms_images");

// 存储用量格式化（人类可读）
$_tb = (int)$totalSizeRaw;
if ($_tb >= 1073741824)      { $totalSize = number_format($_tb / 1073741824, 2) . ' GB'; }
elseif ($_tb >= 1048576)     { $totalSize = number_format($_tb / 1048576, 2) . ' MB'; }
elseif ($_tb >= 1024)        { $totalSize = number_format($_tb / 1024, 2) . ' KB'; }
else                         { $totalSize = $_tb . ' B'; }

// ========== 上传趋势数据：从 eecms_upload_daily 表聚合（与 api/stats.php 一致） ==========
// 确保每日统计表存在
$DB->query("CREATE TABLE IF NOT EXISTS eecms_upload_daily (
    stat_date DATE PRIMARY KEY,
    upload_count INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// 本周（周一到周日，7天）
$weekLabels = ['周一','周二','周三','周四','周五','周六','周日'];
$weekData   = [0,0,0,0,0,0,0];
$dayOfWeek = (int)date('N'); // 1=Mon, 7=Sun
$monday = date('Y-m-d', strtotime("-" . ($dayOfWeek - 1) . " days"));
$rs = $DB->fetch_all_prepared("SELECT stat_date, upload_count FROM eecms_upload_daily WHERE stat_date >= ? ORDER BY stat_date", 's', [$monday]);
while($rs && ($row = $DB->fetch($rs))) {
    $idx = (int)date('N', strtotime($row['stat_date'])) - 1; // 0=Mon
    if ($idx >= 0 && $idx <= 6) {
        $weekData[$idx] = (int)$row['upload_count'];
    }
}

// 本月（按周分组，4周）
$monthLabels = ['第1周','第2周','第3周','第4周'];
$monthData   = [0,0,0,0];
$monthStart = date('Y-m-01');
$rs = $DB->fetch_all_prepared("SELECT stat_date, upload_count FROM eecms_upload_daily WHERE stat_date >= ? ORDER BY stat_date", 's', [$monthStart]);
while($rs && ($row = $DB->fetch($rs))) {
    $dayOfMonth = (int)date('j', strtotime($row['stat_date']));
    $weekIdx = min(3, (int)floor(($dayOfMonth - 1) / 7));
    $monthData[$weekIdx] += (int)$row['upload_count'];
}

// 全年（12个月）
$yearLabels = ['1月','2月','3月','4月','5月','6月','7月','8月','9月','10月','11月','12月'];
$yearData   = [0,0,0,0,0,0,0,0,0,0,0,0];
$yearStart = date('Y-01-01');
$rs = $DB->fetch_all_prepared("SELECT stat_date, upload_count FROM eecms_upload_daily WHERE stat_date >= ? ORDER BY stat_date", 's', [$yearStart]);
while($rs && ($row = $DB->fetch($rs))) {
    $monthIdx = (int)date('n', strtotime($row['stat_date'])) - 1;
    if ($monthIdx >= 0 && $monthIdx <= 11) {
        $yearData[$monthIdx] += (int)$row['upload_count'];
    }
}

$trendData = [
    'week'  => ['labels' => $weekLabels,  'data' => $weekData],
    'month' => ['labels' => $monthLabels, 'data' => $monthData],
    'year'  => ['labels' => $yearLabels,  'data' => $yearData],
];

// ========== 图床接口分布：从 eecms_images.api_type 聚合 ==========
// 取 Top 8 接口，其余合并为"其他"
$apiDistRows = $DB->fetch_all_prepared(
    "SELECT api_type, COUNT(*) AS cnt FROM eecms_images WHERE api_type <> '' GROUP BY api_type ORDER BY cnt DESC",
    '', []
);
$apiDist = [];
$apiDistTotal = 0;
if ($apiDistRows) {
    while ($row = $DB->fetch($apiDistRows)) {
        $key = $row['api_type'];
        $cnt = (int)$row['cnt'];
        $apiDistTotal += $cnt;
        $apiDist[] = [
            'key'  => $key,
            'name' => isset($apiNameMap[$key]) ? $apiNameMap[$key] : $key,
            'cnt'  => $cnt,
        ];
    }
}
// 合并 Top 8 之外为"其他"
$apiDistTop = array_slice($apiDist, 0, 8);
$apiDistOtherCnt = 0;
for ($i = 8; $i < count($apiDist); $i++) {
    $apiDistOtherCnt += $apiDist[$i]['cnt'];
}
if ($apiDistOtherCnt > 0) {
    $apiDistTop[] = ['key' => '_other', 'name' => '其他', 'cnt' => $apiDistOtherCnt];
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
<meta charset="utf-8">
<script>(function(){try{var t=localStorage.getItem('admin_theme')||'light';document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>后台首页 - <?php echo $lang->admin->title;?></title>
<link rel="stylesheet" href="../assets/css/ui3.css">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css">
<link rel="stylesheet" href="style/css/admin-page.css?v=20261214d">
</head>
<body>
<main class="main">
  <div class="page-head">
    <div>
      <span class="eyebrow">Dashboard</span>
      <h2>后台首页</h2>
    </div>
  </div>

  <!-- 系统概览 -->
  <div class="kpis">
    <div class="kpi">
      <div class="lab">图片总数 <?php echo icon('image-multiple-outline'); ?></div>
      <b><?php echo htmlspecialchars((string)$totalImages, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">全站托管图片</div>
    </div>
    <div class="kpi">
      <div class="lab">用户总数 <?php echo icon('account-group-outline'); ?></div>
      <b><?php echo htmlspecialchars((string)$totalUsers, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">已注册账号</div>
    </div>
    <div class="kpi">
      <div class="lab">启用用户 <?php echo icon('account-check-outline'); ?></div>
      <b><?php echo htmlspecialchars((string)$activeUsers, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">状态正常的账号</div>
    </div>
    <div class="kpi">
      <div class="lab">存储用量 <?php echo icon('database-outline'); ?></div>
      <b><?php echo htmlspecialchars((string)$totalSize, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">图片占用空间</div>
    </div>
  </div>

  <!-- 接口概览 -->
  <div class="kpis">
    <div class="kpi">
      <div class="lab">接口总数 <?php echo icon('power-plug-outline'); ?></div>
      <b><?php echo htmlspecialchars((string)$totalCount, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">内置图床接口</div>
    </div>
    <div class="kpi">
      <div class="lab">已启用 <?php echo icon('check-circle-outline'); ?></div>
      <b id="statEnabled"><?php echo htmlspecialchars((string)$enabledCount, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">当前可用</div>
    </div>
    <div class="kpi">
      <div class="lab">已关闭 <?php echo icon('close-circle-outline'); ?></div>
      <b id="statDisabled"><?php echo htmlspecialchars((string)$disabledCount, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">暂不可用</div>
    </div>
    <div class="kpi">
      <div class="lab">默认图床 <?php echo icon('star-outline'); ?></div>
      <b style="font-size:17px"><?php echo htmlspecialchars((string)$defaultName, ENT_QUOTES, 'UTF-8'); ?></b>
      <div class="sub">未指定接口时使用</div>
    </div>
  </div>

  <!-- 上传趋势 + 图床接口分布 -->
  <div class="grid2" style="align-items:start">
    <div class="card">
      <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:12px">
        <h3 style="flex:1;margin:0"><?php echo icon('history'); ?> 上传趋势</h3>
        <div class="seg" id="trendSegment">
          <button type="button" class="on" data-range="week">本周</button>
          <button type="button" data-range="month">本月</button>
          <button type="button" data-range="year">全年</button>
        </div>
      </div>
      <svg id="trendChart" viewBox="0 0 720 240" preserveAspectRatio="none" style="width:100%;height:240px;display:block" role="img" aria-label="上传趋势折线图">
        <defs>
          <linearGradient id="trendGrad" x1="0" x2="0" y1="0" y2="1">
            <stop offset="0" stop-color="#f0a202" stop-opacity=".22"/>
            <stop offset="1" stop-color="#f0a202" stop-opacity="0"/>
          </linearGradient>
        </defs>
        <g stroke="var(--line)" stroke-dasharray="3 5">
          <line x1="0" x2="720" y1="60" y2="60"/>
          <line x1="0" x2="720" y1="120" y2="120"/>
          <line x1="0" x2="720" y1="180" y2="180"/>
        </g>
        <path id="trendArea" fill="url(#trendGrad)" d=""/>
        <path id="trendLine" fill="none" stroke="#f0a202" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" d=""/>
        <g id="trendPoints"></g>
      </svg>
      <div id="trendAxis" style="display:flex;justify-content:space-between;font:700 10.5px var(--mono);color:var(--muted);margin-top:8px"></div>
      <div class="legend" style="margin-top:16px;padding-top:14px;border-top:1px solid var(--line)">
        <span>合计上传 <b class="mono" id="trendTotal">0</b></span>
        <span>峰值 <b class="mono" id="trendPeak">0</b></span>
        <span>日均 <b class="mono" id="trendAvg">0</b></span>
        <span>最低 <b class="mono" id="trendMin">0</b></span>
      </div>
    </div>

    <div class="card">
      <h3>图床接口分布</h3>
      <div id="distBody">
        <?php if (empty($apiDistTop) || $apiDistTotal === 0): ?>
          <div class="empty"><?php echo icon('image-off-outline'); ?><div>暂无上传记录</div></div>
        <?php else: ?>
          <?php
          $distColors = ['#f0a202','#3ecf7a','#6ea8ff','#ff6b5e','#b18cff','#2dd4bf','#f59e0b','#94a3b8','#64748b'];
          $acc = 0.0;
          $stops = [];
          foreach ($apiDistTop as $idx => $d) {
              $from = $apiDistTotal > 0 ? $acc / $apiDistTotal * 360 : 0;
              $acc += (int)$d['cnt'];
              $to = $apiDistTotal > 0 ? $acc / $apiDistTotal * 360 : 0;
              $stops[] = $distColors[$idx % count($distColors)] . ' ' . number_format($from, 1, '.', '') . 'deg ' . number_format($to, 1, '.', '') . 'deg';
          }
          $topPct = $apiDistTotal > 0 ? round($apiDistTop[0]['cnt'] / $apiDistTotal * 100) : 0;
          ?>
          <div style="display:flex;gap:20px;align-items:center;flex-wrap:wrap;margin-top:14px">
            <div style="width:150px;height:150px;border-radius:50%;background:conic-gradient(<?php echo htmlspecialchars(implode(',', $stops), ENT_QUOTES, 'UTF-8'); ?>);display:grid;place-items:center;flex:none;margin:0 auto">
              <div style="width:104px;height:104px;border-radius:50%;background:var(--surface);display:grid;place-items:center;text-align:center">
                <div>
                  <b class="mono" style="font-size:19px"><?php echo (int)$topPct; ?>%</b>
                  <div class="small muted"><?php echo htmlspecialchars((string)$apiDistTop[0]['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
              </div>
            </div>
            <div style="flex:1;min-width:190px;display:grid;gap:7px">
              <?php foreach ($apiDistTop as $idx => $d):
                  $pct = $apiDistTotal > 0 ? round($d['cnt'] / $apiDistTotal * 100) : 0;
                  $color = $distColors[$idx % count($distColors)];
              ?>
              <div style="display:flex;gap:9px;align-items:center;font-size:13.5px">
                <span class="dot" style="background:<?php echo htmlspecialchars($color, ENT_QUOTES, 'UTF-8'); ?>"></span>
                <span style="flex:1"><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                <span class="mono muted"><?php echo (int)$d['cnt']; ?></span>
                <span class="mono"><?php echo (int)$pct; ?>%</span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</main>

<script src="style/js/jquery.min.js"></script>
<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js"></script>
<script src="style/js/cmodal.js"></script>
<script>
// ===== 上传趋势图（参考 UI3 chart-area SVG 实现） =====
var TREND_DATA = <?php echo json_encode($trendData, JSON_UNESCAPED_UNICODE); ?>;
var currentRange = 'week';

function renderTrendChart() {
  var item = TREND_DATA[currentRange];
  var data = item.data;
  var labels = item.labels;
  var n = data.length;
  if (n === 0) return;

  var max = Math.max.apply(null, data);
  var scaleMax = max === 0 ? 1 : max;   // 仅用于绘图缩放，避免除零
  var min = Math.min.apply(null, data);
  var total = data.reduce(function(a, b) { return a + b; }, 0);
  var avg = n > 0 ? Math.round(total / n) : 0;

  // 汇总数字
  document.getElementById('trendTotal').textContent = total;
  document.getElementById('trendPeak').textContent = max;
  document.getElementById('trendAvg').textContent = avg;
  document.getElementById('trendMin').textContent = min;

  // SVG 坐标：viewBox 720x240，留 padding
  var W = 720, H = 240, padTop = 20, padBottom = 20, padX = 30;
  var plotH = H - padTop - padBottom;
  var stepX = (W - padX * 2) / Math.max(1, n - 1);

  // 生成折线路径（平滑曲线用三次贝塞尔）
  var pts = [];
  for (var i = 0; i < n; i++) {
    var x = padX + i * stepX;
    var y = padTop + plotH - (data[i] / scaleMax) * plotH;
    if (data[i] === 0) y = padTop + plotH; // 0 值贴底
    pts.push([x, y]);
  }
  // 折线路径
  var linePath = 'M ' + pts[0][0] + ' ' + pts[0][1];
  for (var i = 1; i < pts.length; i++) {
    var prev = pts[i - 1], cur = pts[i];
    var cpx = (prev[0] + cur[0]) / 2;
    linePath += ' C ' + cpx + ' ' + prev[1] + ', ' + cpx + ' ' + cur[1] + ', ' + cur[0] + ' ' + cur[1];
  }
  // 区域填充路径（折线 + 底边闭合）
  var areaPath = linePath + ' L ' + pts[n - 1][0] + ' ' + (H - padBottom) + ' L ' + pts[0][0] + ' ' + (H - padBottom) + ' Z';

  document.getElementById('trendLine').setAttribute('d', linePath);
  document.getElementById('trendArea').setAttribute('d', areaPath);

  // 数据点
  var pointsG = document.getElementById('trendPoints');
  pointsG.innerHTML = '';
  for (var i = 0; i < pts.length; i++) {
    var c = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
    c.setAttribute('cx', pts[i][0]);
    c.setAttribute('cy', pts[i][1]);
    c.setAttribute('r', 3.5);
    c.setAttribute('fill', '#fff');
    c.setAttribute('stroke', '#f0a202');
    c.setAttribute('stroke-width', 2);
    pointsG.appendChild(c);
  }

  // X 轴标签
  var axis = document.getElementById('trendAxis');
  axis.innerHTML = '';
  for (var i = 0; i < labels.length; i++) {
    var span = document.createElement('span');
    span.textContent = labels[i];
    axis.appendChild(span);
  }
}

// 趋势图切换（局部更新，无刷新）
document.getElementById('trendSegment').addEventListener('click', function(e) {
  var btn = e.target.closest('button');
  if (!btn) return;
  var range = btn.dataset.range;
  if (!range || range === currentRange) return;
  document.querySelectorAll('#trendSegment button').forEach(function(b) { b.classList.remove('on'); });
  btn.classList.add('on');
  currentRange = range;
  renderTrendChart();
});

// 初始化渲染
renderTrendChart();
</script>
</body>
</html>
