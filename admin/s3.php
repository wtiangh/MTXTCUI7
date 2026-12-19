<?php
/**
 * @file s3.php
 * @description S3兼容存储配置页面，采用UI3卡片网格布局管理S3存储节点，支持新增/编辑/删除/启用切换
 * @author AI
 * @version 1.4.0
 * @date 2026-08-15
 */
declare(strict_types=1);

ini_set("display_errors", 0);
require('../inc/core/lang.php');
require('../inc/core/common.php');
require('../inc/core/icon.php');
if(!isset($islogin) || $islogin!=1) exit('<script>parent.location.href="login.php";</script>');

// 从数据库加载 S3 存储配置（解密 secret_key）
$s3Configs = array();
if(isset($conf['s3_storage_configs']) && !empty($conf['s3_storage_configs'])) {
    $decoded = json_decode($conf['s3_storage_configs'], true);
    if(is_array($decoded)) {
        foreach($decoded as &$cfg) {
            if(isset($cfg['secret_key'])) {
                $cfg['secret_key'] = ct_decrypt($cfg['secret_key']);
            }
        }
        unset($cfg);
        $s3Configs = $decoded;
    }
}

/**
 * 持久化 S3 配置到数据库（加密 secret_key 后写入）
 */
function persistS3Configs(array $configs, $db): bool {
    $toSave = array_map(function($cfg) {
        if(isset($cfg['secret_key'])) {
            $cfg['secret_key'] = ct_encrypt($cfg['secret_key']);
        }
        return $cfg;
    }, array_values($configs));
    $json = json_encode($toSave, JSON_UNESCAPED_UNICODE);
    return $db->query_prepared(
        "INSERT INTO eecms_config SET `name`=?, `main`=? ON DUPLICATE KEY UPDATE `main`=?",
        'sss', ['s3_storage_configs', $json, $json]
    ) !== false;
}

// 处理 AJAX 操作
if(isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    if(!csrf_verify()) {
        echo json_encode(['code' => 1, 'msg' => '安全校验失败，请刷新页面后重试！']);
        exit;
    }

    $act = $_POST['action'];

    // ---- list ----
    if($act === 'list') {
        $out = array();
        foreach($s3Configs as $i => $cfg) {
            if(isset($cfg['deleted']) && $cfg['deleted'] === '1') continue;
            $out[] = array(
                'id'          => (int)$i,
                'name'        => isset($cfg['name']) ? $cfg['name'] : '',
                'bucket'      => isset($cfg['bucket']) ? $cfg['bucket'] : '',
                'endpoint'    => isset($cfg['endpoint']) ? $cfg['endpoint'] : '',
                'region'      => isset($cfg['region']) ? $cfg['region'] : '',
                'domain'      => isset($cfg['domain']) ? $cfg['domain'] : '',
                'path_style'  => isset($cfg['path_style']) ? $cfg['path_style'] : '0',
                'verify_ssl'  => isset($cfg['verify_ssl']) ? $cfg['verify_ssl'] : '0',
                'path_prefix' => isset($cfg['path_prefix']) ? $cfg['path_prefix'] : '',
                'enabled'     => isset($cfg['enabled']) ? $cfg['enabled'] : '0',
                'max_size'    => isset($cfg['max_size']) ? $cfg['max_size'] : '10',
            );
        }
        echo json_encode(['code' => 0, 'data' => $out]);
        exit;
    }

    // ---- get ----
    if($act === 'get' && isset($_POST['id'])) {
        $id = (int)$_POST['id'];
        if(!isset($s3Configs[$id]) || (isset($s3Configs[$id]['deleted']) && $s3Configs[$id]['deleted'] === '1')) {
            echo json_encode(['code' => 1, 'msg' => '配置不存在！']);
            exit;
        }
        $cfg = $s3Configs[$id];
        $cfg['secret_key'] = '__KEEP_EXISTING__';
        $ak = isset($cfg['access_key']) ? $cfg['access_key'] : '';
        $cfg['access_key'] = strlen($ak) > 4 ? str_repeat('•', strlen($ak) - 4) . substr($ak, -4) : '••••';
        $cfg['id'] = (int)$id;
        echo json_encode(['code' => 0, 'data' => $cfg]);
        exit;
    }

    // ---- toggle_enable ----
    if($act === 'toggle_enable' && isset($_POST['id'])) {
        $id = (int)$_POST['id'];
        if(!isset($s3Configs[$id]) || (isset($s3Configs[$id]['deleted']) && $s3Configs[$id]['deleted'] === '1')) {
            echo json_encode(['code' => 1, 'msg' => '配置不存在！']);
            exit;
        }
        $cur = isset($s3Configs[$id]['enabled']) ? $s3Configs[$id]['enabled'] : '0';
        $new = ($cur === '1') ? '0' : '1';
        $s3Configs[$id]['enabled'] = $new;
        if(!persistS3Configs($s3Configs, $DB)) {
            echo json_encode(['code' => 1, 'msg' => '状态切换失败，请重试！']);
            exit;
        }
        echo json_encode(['code' => 0, 'msg' => ($new==='1'?'S3 存储已启用':'S3 存储已禁用'), 'enabled' => $new]);
        exit;
    }

    // ---- delete ----
    if($act === 'delete' && isset($_POST['id'])) {
        $id = (int)$_POST['id'];
        if(!isset($s3Configs[$id]) || (isset($s3Configs[$id]['deleted']) && $s3Configs[$id]['deleted'] === '1')) {
            echo json_encode(['code' => 1, 'msg' => '配置不存在！']);
            exit;
        }
        $s3Configs[$id]['deleted'] = '1';
        $s3Configs[$id]['enabled'] = '0';
        if(!persistS3Configs($s3Configs, $DB)) {
            echo json_encode(['code' => 1, 'msg' => '配置删除失败，请重试！']);
            exit;
        }
        echo json_encode(['code' => 0, 'msg' => 'S3 存储配置已删除！']);
        exit;
    }

    // ---- save ----
    if($act === 'save') {
        $editId = isset($_POST['edit_id']) ? $_POST['edit_id'] : '';
        $entry = array(
            'name'       => isset($_POST['s3_name']) ? trim($_POST['s3_name']) : '',
            'endpoint'   => isset($_POST['s3_endpoint']) ? trim($_POST['s3_endpoint']) : '',
            'access_key' => isset($_POST['s3_access_key']) ? trim($_POST['s3_access_key']) : '',
            'secret_key' => isset($_POST['s3_secret_key']) ? trim($_POST['s3_secret_key']) : '',
            'bucket'     => isset($_POST['s3_bucket']) ? trim($_POST['s3_bucket']) : '',
            'region'     => isset($_POST['s3_region']) ? trim($_POST['s3_region']) : '',
            'path_style' => isset($_POST['s3_path_style']) ? '1' : '0',
            'verify_ssl' => isset($_POST['s3_verify_ssl']) ? '1' : '0',
            'path_prefix'=> isset($_POST['s3_path_prefix']) ? trim($_POST['s3_path_prefix']) : '',
            'domain'     => isset($_POST['s3_domain']) ? trim($_POST['s3_domain']) : '',
            'max_size'   => isset($_POST['s3_max_size']) ? trim($_POST['s3_max_size']) : '10',
            'enabled'    => isset($_POST['s3_enabled']) ? '1' : '0',
        );

        $isEditConfig = ($editId !== '' && isset($s3Configs[(int)$editId]));

        $errors = array();
        if(empty($entry['name'])) $errors[] = '显示名称不能为空';
        if(empty($entry['endpoint'])) $errors[] = 'Endpoint 不能为空';
        if(empty($entry['access_key'])) $errors[] = 'Access Key 不能为空';
        // 编辑时留空表示保持原值；仅新增配置时要求填写
        if(empty($entry['secret_key']) && !$isEditConfig) $errors[] = 'Secret Key 不能为空';
        if(empty($entry['bucket'])) $errors[] = 'Bucket 不能为空';
        if(empty($entry['region'])) $errors[] = 'Region 不能为空';

        if(!empty($errors)) {
            echo json_encode(['code' => 1, 'msg' => implode('；', $errors)]);
            exit;
        }

        if($isEditConfig && ($entry['secret_key'] === '__KEEP_EXISTING__' || $entry['secret_key'] === '')) {
            $entry['secret_key'] = $s3Configs[(int)$editId]['secret_key'];
        }
        if($editId !== '' && isset($s3Configs[(int)$editId]) && strpos($entry['access_key'], '•') !== false) {
            $entry['access_key'] = $s3Configs[(int)$editId]['access_key'];
        }

        if($editId !== '' && isset($s3Configs[(int)$editId]) && !(isset($s3Configs[(int)$editId]['deleted']) && $s3Configs[(int)$editId]['deleted'] === '1')) {
            $s3Configs[(int)$editId] = $entry;
        } else {
            $s3Configs[] = $entry;
        }

        if(!persistS3Configs($s3Configs, $DB)) {
            echo json_encode(['code' => 1, 'msg' => '配置保存失败，请重试！']);
            exit;
        }
        echo json_encode(['code' => 0, 'msg' => 'S3 存储配置已保存！']);
        exit;
    }

    echo json_encode(['code' => 1, 'msg' => '未知操作！']);
    exit;
}

// 渐变色轮播
$gradColors = array('grad-violet', 'grad-sky', 'grad-amber', 'grad-rose', 'grad-emerald');
?>
<!DOCTYPE html>
<html lang="zh" data-theme="light">
<head>
<meta charset="utf-8">
<script>(function(){try{var t=localStorage.getItem('admin_theme')||'light';document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>S3 存储设置 - <?php echo $lang->admin->title;?></title>
<link rel="stylesheet" href="../assets/css/ui3.css?v=20261219a">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css?v=20261215b">
<link rel="stylesheet" href="style/css/admin-page.css?v=20261215d">
</head>
<body>
<?php echo icon_sprite(); ?>
<main class="main">

  <!-- ===== 页面头部 ===== -->
  <div class="page-head">
    <div>
      <h2>S3 存储设置</h2>
    </div>
    <span class="sp"></span>
    <button type="button" class="btn primary" onclick="openS3Modal()"><?php echo icon('plus-circle'); ?> 接入新存储</button>
  </div>

  <!-- ===== 存储概览统计 ===== -->
  <div class="kpis">
    <div class="kpi">
      <div class="lab">存储节点 <?php echo icon('cloud-outline'); ?></div>
      <b id="statS3Total">0</b>
    </div>
    <div class="kpi">
      <div class="lab">已启用 <?php echo icon('check-circle-outline'); ?></div>
      <b id="statS3Enabled">0</b>
    </div>
    <div class="kpi">
      <div class="lab">已禁用 <?php echo icon('power-plug-off-outline'); ?></div>
      <b id="statS3Disabled">0</b>
    </div>
    <div class="kpi">
      <div class="lab">自定义域名 <?php echo icon('link-variant'); ?></div>
      <b id="statS3Cdn">0</b>
    </div>
  </div>

  <!-- ===== 服务商快捷接入 ===== -->
  <div class="card" id="providerCard" style="margin-bottom:16px">
    <h3><?php echo icon('cloud-upload-outline'); ?> 服务商快捷接入</h3>
    <div class="chiprow" id="s3ProviderGrid"></div>
  </div>

  <!-- ===== S3 存储卡片网格 ===== -->
  <div class="grid3" id="s3CardGrid">
    <div class="empty" style="grid-column:1/-1">加载中…</div>
  </div>

</main>

<!-- ========== 新增/编辑 S3 配置弹窗 ========== -->
<div class="modal-bg" id="s3EditModal">
  <div class="modal wide" role="dialog" aria-modal="true" aria-labelledby="s3ModalTitle">
    <h3 id="s3ModalTitle">新增 S3 配置</h3>
    <div id="s3EditAlert" class="note" style="display:none;"><?php echo icon('information-outline'); ?> <span id="s3EditText"></span></div>
    <form id="s3Form">
      <div class="formgrid">
        <div class="field">
          <label class="fl"><span style="color:var(--bad);font-weight:800">*</span> 显示名称</label>
          <input type="text" name="s3_name" id="f_name" placeholder="例如：阿里云 OSS、腾讯云 COS、Cloudflare R2" required>
        </div>

        <div class="field">
          <label class="fl"><span style="color:var(--bad);font-weight:800">*</span> Endpoint</label>
          <input type="text" name="s3_endpoint" id="f_endpoint" placeholder="例如：https://s3.amazonaws.com 或 https://oss-cn-hangzhou.aliyuncs.com" required>
        </div>

        <div class="field">
          <label class="fl"><span style="color:var(--bad);font-weight:800">*</span> Access Key</label>
          <input type="text" name="s3_access_key" id="f_access_key" placeholder="Access Key" required>
        </div>
        <div class="field">
          <label class="fl"><span style="color:var(--bad);font-weight:800">*</span> Secret Key</label>
          <input type="password" name="s3_secret_key" id="f_secret_key" placeholder="Secret Key" required>
          <div class="hint" id="f_secret_hint" style="display:none">密码字段，留空则保持原值不变</div>
        </div>

        <div class="field">
          <label class="fl"><span style="color:var(--bad);font-weight:800">*</span> Bucket</label>
          <input type="text" name="s3_bucket" id="f_bucket" placeholder="Bucket 名称" required>
        </div>
        <div class="field">
          <label class="fl"><span style="color:var(--bad);font-weight:800">*</span> Region</label>
          <input type="text" name="s3_region" id="f_region" placeholder="例如：us-east-1、oss-cn-hangzhou" required>
        </div>

        <div class="field">
          <label class="fl">自定义域名（可选）</label>
          <input type="text" name="s3_domain" id="f_domain" placeholder="例如：https://cdn.example.com（留空则使用默认 S3 域名）">
        </div>

        <div class="field">
          <label class="fl">存储路径前缀（可选）</label>
          <input type="text" name="s3_path_prefix" id="f_path_prefix" placeholder="例如：images（留空则上传到 Bucket 根目录）">
        </div>

        <div class="field">
          <label class="fl">单文件大小限制 (MB)</label>
          <input type="number" step="0.1" min="0.1" name="s3_max_size" id="f_max_size" placeholder="10" style="max-width:200px">
        </div>
        <div class="field"></div>
      </div>

      <div class="setrow">
        <div class="grow"><h4>Path-Style 访问</h4><p>开启后使用 <code>{endpoint}/{bucket}/{key}</code> 直链</p></div>
        <label class="switch"><input type="checkbox" name="s3_path_style" id="f_path_style" value="1"><i></i></label>
      </div>
      <div class="setrow">
        <div class="grow"><h4>校验 SSL 证书</h4><p>自建 S3 使用自签名证书时可关闭</p></div>
        <label class="switch"><input type="checkbox" name="s3_verify_ssl" id="f_verify_ssl" value="1" checked><i></i></label>
      </div>
      <div class="setrow">
        <div class="grow"><h4>启用该存储</h4><p>开启后该存储可被前端上传接口调度</p></div>
        <label class="switch"><input type="checkbox" name="s3_enabled" id="f_enabled" value="1"><i></i></label>
      </div>


      <input type="hidden" name="action" value="save">
      <input type="hidden" name="edit_id" id="f_edit_id" value="">
    </form>
    <div class="mfoot">
      <button type="button" class="btn" data-bs-dismiss="modal"><?php echo icon('close'); ?> 取消</button>
      <button type="button" class="btn primary" onclick="doSave()"><?php echo icon('content-save'); ?> <span id="s3SaveBtnText">新增配置</span></button>
    </div>
  </div>
</div>

<script src="style/js/jquery.min.js"></script>
<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js?v=20261215b"></script>
<script src="style/js/cmodal.js"></script>
<script>
var CSRF_TOKEN = '<?php echo csrf_token();?>';
$.ajaxSetup({ beforeSend: function(xhr){ xhr.setRequestHeader('X-CSRF-Token', CSRF_TOKEN); } });
var s3Modal;
var _s3List = []; // 当前列表缓存
var GRADS = <?php echo json_encode($gradColors);?>;

// 服务商快捷模板：点击后自动填充 Endpoint 与 Region 到新增弹窗
var S3_PROVIDERS = [
    {name:'AWS S3',        endpoint:'https://s3.amazonaws.com',                       region:'us-east-1',        grad:'grad-amber'},
    {name:'Cloudflare R2', endpoint:'https://<account_id>.r2.cloudflarestorage.com', region:'auto',            grad:'grad-sky'},
    {name:'阿里云 OSS',     endpoint:'https://oss-cn-hangzhou.aliyuncs.com',          region:'oss-cn-hangzhou', grad:'grad-emerald'},
    {name:'腾讯云 COS',     endpoint:'https://cos.ap-guangzhou.myqcloud.com',         region:'ap-guangzhou',     grad:'grad-sky'},
    {name:'七牛云 Kodo',    endpoint:'https://s3.cn-north-1.qiniucs.com',             region:'cn-north-1',       grad:'grad-rose'},
    {name:'华为云 OBS',     endpoint:'https://obs.cn-north-4.myhuaweicloud.com',      region:'cn-north-4',       grad:'grad-rose'},
    {name:'Backblaze B2',  endpoint:'https://s3.us-west-004.backblazeb2.com',        region:'us-west-004',      grad:'grad-violet'},
    {name:'MinIO（自建）',  endpoint:'https://minio.example.com',                     region:'us-east-1',        grad:'grad-violet'}
];

function escHtml(s){
    if(s === null || s === undefined) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

function toast(type, msg){
    if(type === 'success'){
        Swal.fire({title:msg, icon:'success', timer:1200, showConfirmButton:false});
    } else if(type === 'error'){
        Swal.fire('错误', msg, 'error');
    } else if(type === 'warning'){
        Swal.fire('提示', msg, 'warning');
    } else {
        Swal.fire('提示', msg, 'info');
    }
}

// 同步顶部概览统计
function updateStats(list){
    var total = list.length;
    var enabled = list.filter(function(c){ return c.enabled === '1'; }).length;
    var cdn = list.filter(function(c){ return c.domain; }).length;
    $('#statS3Total').text(total);
    $('#statS3Enabled').text(enabled);
    $('#statS3Disabled').text(total - enabled);
    $('#statS3Cdn').text(cdn);
}

// 渲染服务商快捷接入模板
function renderProviders(){
    var grid = $('#s3ProviderGrid');
    if(!grid.length) return;
    grid.empty();
    S3_PROVIDERS.forEach(function(p, i){
        grid.append(
            '<button type="button" class="btn sm" data-provider="'+i+'" onclick="useProvider('+i+')">'+escHtml(p.name)+'</button>'
        );
    });
}

// 点击服务商模板：填充 Endpoint 与 Region 后打开新增弹窗
function useProvider(i){
    var p = S3_PROVIDERS[i];
    if(!p) return;
    openS3Modal();
    $('#f_endpoint').val(p.endpoint);
    $('#f_region').val(p.region);
    $('#f_name').val(p.name).trigger('focus');
}

// 滚动到服务商快捷接入区块
function scrollToProvider(){
    var el = document.getElementById('providerCard');
    if(el) el.scrollIntoView({ behavior:'smooth', block:'start' });
}

// 渲染卡片网格
function renderCards(list){
    var grid = $('#s3CardGrid');
    grid.empty();
    _s3List = list || [];

    updateStats(_s3List);

    if(!_s3List.length){
        // 空状态：居中引导卡片，提供「立即接入」主按钮 + 服务商模板次入口
        grid.append(
            '<div class="card empty" style="grid-column:1/-1">' +
                eeIcon('cloud-outline') +
                '<h3 style="margin:10px 0 6px">接入你的第一个 S3 存储</h3>' +
                '<p class="muted small" style="max-width:560px;margin:0 auto">支持 AWS S3、阿里云 OSS、腾讯云 COS、Cloudflare R2 等 S3 兼容协议存储，快速将图片托管到云端。</p>' +
                '<div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:16px">' +
                    '<button type="button" class="btn primary" onclick="openS3Modal()">'+eeIcon('plus-circle')+' 立即接入</button>' +
                    '<button type="button" class="btn" onclick="scrollToProvider()">'+eeIcon('lightbulb-outline')+' 选择服务商模板</button>' +
                '</div>' +
            '</div>'
        );
        return;
    }

    _s3List.forEach(function(cfg, idx){
        var enabled = cfg.enabled === '1';
        var name = escHtml(cfg.name);
        var bucket = escHtml(cfg.bucket);
        var region = escHtml(cfg.region || '');
        var endpoint = escHtml(cfg.endpoint);
        var initChar = name.charAt(0).toUpperCase();
        var grad = GRADS[idx % GRADS.length];

        // 构建标签
        var tags = '';
        if(cfg.path_style === '1') tags += '<span>Path-Style</span>';
        if(cfg.verify_ssl === '1') tags += '<span>SSL</span>';
        else tags += '<span>无 SSL</span>';
        if(cfg.domain) tags += '<span>CDN</span>';
        if(cfg.max_size && cfg.max_size !== '10') tags += '<span>'+escHtml(cfg.max_size)+'MB</span>';

        var card = '<div class="card api-card" data-id="'+cfg.id+'">' +
            '<div style="display:flex;gap:12px;align-items:center">' +
                '<span class="avatar '+grad+'">'+initChar+'</span>' +
                '<div style="flex:1;min-width:0">' +
                    '<b class="card-name" title="'+name+'">'+name+'</b>' +
                    '<div class="mono muted" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+region+' · '+bucket+'</div>' +
                '</div>' +
                '<span class="tag '+(enabled?'ok':'bad')+'">'+(enabled?'运行中':'已禁用')+'</span>' +
            '</div>' +
            '<div class="grid3" style="gap:8px;margin:16px 0;text-align:center">' +
                '<div><div class="small muted">存储桶</div><b class="mono" style="font-size:13px">'+bucket+'</b></div>' +
                '<div><div class="small muted">区域</div><b class="mono" style="font-size:13px">'+region+'</b></div>' +
                '<div><div class="small muted">大小限制</div><b class="mono">'+(cfg.max_size||'10')+' MB</b></div>' +
            '</div>' +
            '<div class="chiprow" style="margin:0 0 14px">' +
                tags +
            '</div>' +
            '<div style="display:flex;gap:8px;align-items:center">' +
                '<span class="small muted" style="flex:1">启用</span>' +
                '<label class="switch">' +
                    '<input type="checkbox" class="s3-toggle"'+(enabled?' checked':'')+' data-id="'+cfg.id+'">' +
                    '<i></i>' +
                '</label>' +
                '<button type="button" class="btn sm act-edit" data-id="'+cfg.id+'" title="编辑">'+eeIcon('pencil')+'</button>' +
                '<button type="button" class="btn sm danger act-delete" data-id="'+cfg.id+'" data-name="'+name+'" title="删除">'+eeIcon('delete')+'</button>' +
            '</div>' +
            '</div>';

        grid.append(card);
    });

    // 新增卡片
    grid.append(
        '<div class="card api-card-add" style="display:grid;place-items:center;text-align:center;border-style:dashed;cursor:pointer;min-height:200px" onclick="openS3Modal()">' +
            '<div>' +
                eeIcon('plus') +
                '<h3 style="margin-top:10px">接入新存储</h3>' +
            '</div>' +
        '</div>'
    );

    syncAddCardSize();
}

// 同步新增卡片高度：宽度由网格自动拉伸（与同列存储卡片天然等宽），无需 JS 干预；
// 高度与第一张存储卡片保持一致，避免单独成行时高度不匹配
function syncAddCardSize(){
    var firstCard = $('#s3CardGrid .api-card:not(.api-card-add)').first();
    var addCard = $('#s3CardGrid .api-card-add');
    if(!addCard.length) return;
    if(firstCard.length){
        addCard.css('min-height', firstCard.outerHeight() + 'px');
    } else {
        // 无存储卡片时，新增卡片恢复默认高度
        addCard.css('min-height', '');
    }
}

// 加载列表
function loadS3Configs(){
    $.ajax({
        url:'', type:'POST', data:{action:'list'}, dataType:'json',
        success:function(resp){
            if(resp.code !== 0){
                $('#s3CardGrid').html('<div class="card empty" style="grid-column:1/-1">'+eeIcon('alert-circle-outline')+'<div>'+escHtml(resp.msg||'加载失败')+'</div></div>');
                return;
            }
            renderCards(resp.data || []);
        },
        error:function(){
            $('#s3CardGrid').html('<div class="card empty" style="grid-column:1/-1">'+eeIcon('alert-circle-outline')+'<div>网络错误，请刷新页面重试</div></div>');
        }
    });
}

// 切换启用/禁用：确认后只原位更新该卡片的状态行（开关/标签），不重建整个网格，避免视觉闪动
function toggleEnable(id){
    var cfg = _s3List.find(function(c){ return c.id == id; });
    var cur = cfg ? cfg.enabled === '1' : false;
    var name = cfg ? cfg.name : '';
    var verb = cur ? '禁用' : '启用';

    Swal.fire({
        title:'确认操作',
        text:'确定要'+verb+'「'+name+'」吗？',
        icon:'question',
        showCancelButton:true,
        confirmButtonText:'确认'+verb,
        cancelButtonText:'取消',
        confirmButtonColor: cur ? '#ef4444' : '#10b981',
        cancelButtonColor:'#94a3b8',
        reverseButtons:true
    }).then(function(result){
        if(!result.isConfirmed) return;
        $.ajax({
            url:'', type:'POST',
            data:{action:'toggle_enable', id:id},
            dataType:'json',
            success:function(resp){
                if(resp.code === 0){
                    if(cfg) cfg.enabled = resp.enabled;
                    toast('success', resp.msg);
                    patchCardState(id, resp.enabled);
                    updateStats(_s3List);
                } else {
                    toast('error', resp.msg);
                }
            },
            error:function(){ toast('error', '操作失败，请重试'); }
        });
    });
}

// 原位更新指定卡片的开关与运行状态标签（§ 2.4 无刷新局部更新）
function patchCardState(id, enabled){
    var on = enabled === '1' || enabled === 1;
    var card = $('#s3CardGrid .api-card[data-id="'+id+'"]');
    if(!card.length) return;
    var toggle = card.find('.s3-toggle');
    if(toggle.length) toggle.prop('checked', on);
    var tag = card.find('.tag').filter(function(){ return /运行中|已禁用/.test($(this).text()); }).first();
    if(tag.length){
        tag.attr('class', 'tag ' + (on ? 'ok' : 'bad'));
        tag.text(on ? '运行中' : '已禁用');
    }
}

// 打开弹窗
function openS3Modal(id){
    var form = document.getElementById('s3Form');
    form.reset();
    $('#f_edit_id').val('');
    $('#f_secret_key').val('');
    $('#f_path_style').prop('checked', false);
    $('#f_verify_ssl').prop('checked', true);
    $('#f_enabled').prop('checked', false);
    $('#f_secret_hint').hide();
    $('#s3EditAlert').hide();

    if(typeof id !== 'undefined' && id !== null && id !== ''){
        $('#s3ModalTitle').html(eeIcon('pencil')+' 编辑 S3 配置');
        $('#s3SaveBtnText').text('保存修改');
        $.ajax({
            url:'', type:'POST', data:{action:'get', id:id}, dataType:'json',
            success:function(resp){
                if(resp.code !== 0){ toast('error', resp.msg || '配置不存在'); return; }
                var d = resp.data;
                $('#f_edit_id').val(d.id);
                $('#f_name').val(d.name || '');
                $('#f_endpoint').val(d.endpoint || '');
                $('#f_access_key').val(d.access_key || '');
                $('#f_secret_key').val('__KEEP_EXISTING__');
                $('#f_bucket').val(d.bucket || '');
                $('#f_region').val(d.region || '');
                $('#f_domain').val(d.domain || '');
                $('#f_path_prefix').val(d.path_prefix || '');
                $('#f_max_size').val(d.max_size || '10');
                $('#f_path_style').prop('checked', d.path_style === '1');
                $('#f_verify_ssl').prop('checked', d.verify_ssl === '1');
                $('#f_enabled').prop('checked', d.enabled === '1');
                $('#f_secret_hint').show();
                $('#s3EditText').html('正在编辑：<strong>'+escHtml(d.name)+'</strong> —— 密码留空则保持原值不变。');
                $('#s3EditAlert').show();
            },
            error:function(){ toast('error', '加载配置失败，请重试'); }
        });
    } else {
        $('#s3ModalTitle').html(eeIcon('plus-circle')+' 新增 S3 配置');
        $('#s3SaveBtnText').text('新增配置');
    }
    s3Modal.show();
}

// 保存
function doSave(){
    var form = document.getElementById('s3Form');
    var name = form.s3_name.value.trim();
    var endpoint = form.s3_endpoint.value.trim();
    var accessKey = form.s3_access_key.value.trim();
    var secretKey = form.s3_secret_key.value.trim();
    var bucket = form.s3_bucket.value.trim();
    var region = form.s3_region.value.trim();

    if(!name){ toast('warning', '请输入显示名称'); return; }
    if(!endpoint){ toast('warning', '请输入 Endpoint'); return; }
    if(!accessKey){ toast('warning', '请输入 Access Key'); return; }
    if(!secretKey){ toast('warning', '请输入 Secret Key'); return; }
    if(!bucket){ toast('warning', '请输入 Bucket 名称'); return; }
    if(!region){ toast('warning', '请输入 Region'); return; }

    Swal.fire({
        title:'确认保存', text:'确定要保存当前 S3 存储配置吗？',
        icon:'question', showCancelButton:true,
        confirmButtonText:'确认保存', cancelButtonText:'取消',
        confirmButtonColor:'#6366f1', cancelButtonColor:'#94a3b8', reverseButtons:true
    }).then(function(result){
        if(!result.isConfirmed) return;
        var formData = new FormData(form);
        $.ajax({
            url:'', type:'POST', data:formData, processData:false, contentType:false, dataType:'json',
            success:function(resp){
                if(resp.code === 0){
                    s3Modal.hide();
                    toast('success', resp.msg || '保存成功！');
                    loadS3Configs();
                } else {
                    toast('error', resp.msg || '保存失败');
                }
            },
            error:function(){ toast('error', '保存失败，请重试！'); }
        });
    });
}

// 删除：确认后移除对应卡片节点（淡出），同步统计与缓存，不整网格重建
function deleteConfig(id, name){
    Swal.fire({
        title:'确认删除',
        text:'确定要删除 S3 存储配置「' + name + '」吗？此操作不可恢复！',
        icon:'warning', showCancelButton:true,
        confirmButtonText:'确认删除', cancelButtonText:'取消',
        confirmButtonColor:'#ef4444', cancelButtonColor:'#94a3b8', reverseButtons:true
    }).then(function(result){
        if(!result.isConfirmed) return;
        $.ajax({
            url:'', type:'POST', data:{action:'delete', id:id}, dataType:'json',
            success:function(resp){
                if(resp.code === 0){
                    toast('success', resp.msg || '删除成功！');
                    _s3List = _s3List.filter(function(c){ return c.id != id; });
                    var card = $('#s3CardGrid .api-card[data-id="'+id+'"]');
                    card.css({transition:'opacity .3s', opacity:0});
                    setTimeout(function(){
                        card.remove();
                        updateStats(_s3List);
                        // 全部删完后渲染空态引导
                        if(!_s3List.length) renderCards(_s3List);
                        else syncAddCardSize();
                    }, 300);
                } else {
                    toast('error', resp.msg || '删除失败！');
                }
            },
            error:function(){ toast('error', '删除失败，请重试！'); }
        });
    });
}

// 页面就绪
document.addEventListener('DOMContentLoaded', function(){
    var modalEl = document.getElementById('s3EditModal');
    s3Modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);

    // 事件委托：启用/禁用开关
    $(document).on('change', '.s3-toggle', function(){
        var id = $(this).data('id');
        if(typeof id !== 'undefined') toggleEnable(id);
    });

    // 事件委托：编辑
    $(document).on('click', '.act-edit', function(e){
        e.stopPropagation();
        var id = $(this).data('id');
        if(typeof id !== 'undefined') openS3Modal(id);
    });

    // 事件委托：删除
    $(document).on('click', '.act-delete', function(e){
        e.stopPropagation();
        var id = $(this).data('id');
        var name = $(this).data('name') || '';
        if(typeof id !== 'undefined') deleteConfig(id, name);
    });

    // 窗口缩放时同步新增卡片高度
    var resizeTimer;
    $(window).on('resize', function(){
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function(){
            requestAnimationFrame(syncAddCardSize);
        }, 100);
    });

    // 侧栏折叠等容器尺寸变化不触发 window resize，用 ResizeObserver 兜底同步
    var s3GridEl = document.getElementById('s3CardGrid');
    if(window.ResizeObserver && s3GridEl){
        new ResizeObserver(function(){ syncAddCardSize(); }).observe(s3GridEl);
    }

    loadS3Configs();
    renderProviders();
});
</script>
</body>
</html>
