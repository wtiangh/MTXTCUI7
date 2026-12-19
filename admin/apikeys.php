<?php
/**
 * 后台 - API 密钥管理
 *
 * @file        admin/apikeys.php
 * @description 展示全站所有用户的 API 密钥，支持按用户名/状态搜索
 *              操作：重新生成（明文仅返回一次）、删除、启用/禁用
 *              安全：DB 只存 SHA-256 哈希，管理员无法查看历史明文（与 GitHub Token 一致）
 * @author      eecms
 * @version     1.4.0
 * @date        2026-08-04
 */
declare(strict_types=1);
ini_set("display_errors", 0);
require('../inc/core/lang.php');
require('../inc/core/common.php');
require('../inc/core/icon.php');
if(!isset($islogin) || $islogin!=1) exit('<script>parent.location.href="login.php";</script>');

// 统一 JSON 响应
function ak_json(int $code, string $msg, $data = null): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

// ========== AJAX 接口 ==========
if(isset($_POST['action'])) {
    $action = $_POST['action'];
    // CSRF 校验：仅写操作（list/detail/user_keys 为查询，不需 CSRF）
    $writeActions = ['regen', 'delete', 'toggle'];
    if(in_array($action, $writeActions, true) && !csrf_verify()) {
        ak_json(1, '安全校验失败，请刷新页面后重试！');
    }

    // ----- 密钥列表（支持 username/status 过滤） -----
    if($action === 'list') {
        $username = trim($_POST['username'] ?? '');
        $status   = $_POST['status'] ?? ''; // ''=全部, '1'=启用, '0'=禁用
        $filters = [];
        if($username !== '') $filters['username'] = $username;
        if($status !== '' && $status !== null) $filters['status'] = (int)$status;

        // 分页：先统计总数，再按 limit/offset 取当前页（原先一次性返回全表）
        $page     = max(1, (int)($_POST['page'] ?? 1));
        $perPage  = 20;
        $total    = api_key_count_all($DB, $filters);
        $totalPages = max(1, (int)ceil($total / $perPage));
        if($page > $totalPages) $page = $totalPages;
        $filters['limit']  = $perPage;
        $filters['offset'] = ($page - 1) * $perPage;

        $rows = api_key_list_all($DB, $filters);
        $list = [];
        foreach($rows as $r) {
            $list[] = [
                'id'           => (int)$r['id'],
                'user_id'      => (int)$r['user_id'],
                'username'     => $r['username'] ? $r['username'] : '(已删除用户)',
                'name'         => $r['name'],
                'key_prefix'   => $r['key_prefix'],
                'status'       => (int)$r['status'],
                'last_used_at' => $r['last_used_at'],
                'created_at'   => $r['created_at'],
            ];
        }
        ak_json(0, 'ok', [
            'list'       => $list,
            'total'      => $total,
            'page'       => $page,
            'totalPages' => $totalPages,
            'perPage'    => $perPage,
        ]);
    }

    // 重新生成（明文仅返回一次）
    if($action === 'regen') {
        $id = (int)($_POST['id'] ?? 0);
        if($id <= 0) ak_json(1, '参数错误');
        $existing = api_key_get_by_id_admin($DB, $id);
        if(!$existing) ak_json(1, '密钥不存在');
        $ret = api_key_regen_admin($DB, $id);
        if(empty($ret)) ak_json(1, '重新生成失败');
        log_admin_action($DB, 'regen', 'api_key', $id, ['name' => $existing['name'], 'user_id' => (int)$existing['user_id']]);
        // 明文仅返回一次，前端弹窗展示并提示立即保存
        ak_json(0, '密钥已重新生成，请立即复制保存（明文仅展示一次）', [
            'api_key'    => $ret['api_key'],
            'key_prefix' => $ret['key_prefix'],
        ]);
    }

    // ----- 删除 -----
    if($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if($id <= 0) ak_json(1, '参数错误');
        $existing = api_key_get_by_id_admin($DB, $id);
        if(!$existing) ak_json(1, '密钥不存在');
        $ok = api_key_delete_admin($DB, $id);
        if(!$ok) ak_json(1, '删除失败');
        log_admin_action($DB, 'delete', 'api_key', $id, ['name' => $existing['name'], 'user_id' => (int)$existing['user_id']]);
        ak_json(0, '已删除');
    }

    // ----- 启用/禁用 -----
    if($action === 'toggle') {
        $id     = (int)($_POST['id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        if($id <= 0) ak_json(1, '参数错误');
        // status 必须是 0 或 1，防止写入非法值
        if(!in_array($status, [0, 1], true)) ak_json(1, '状态参数错误');
        $existing = api_key_get_by_id_admin($DB, $id);
        if(!$existing) ak_json(1, '密钥不存在');
        $ok = api_key_set_status_admin($DB, $id, $status);
        if(!$ok) ak_json(1, '操作失败');
        log_admin_action($DB, 'toggle', 'api_key', $id, ['name' => $existing['name'], 'status' => $status]);
        ak_json(0, $status ? '已启用' : '已禁用');
    }

    // ----- 指定用户的密钥列表（用户管理详情 tab 用） -----
    if($action === 'user_keys') {
        $userId = (int)($_POST['user_id'] ?? 0);
        if($userId <= 0) ak_json(1, '参数错误');
        $rows = api_key_list_by_user($DB, $userId);
        $list = [];
        foreach($rows as $r) {
            $list[] = [
                'id'           => (int)$r['id'],
                'name'         => $r['name'],
                'key_prefix'   => $r['key_prefix'],
                'status'       => (int)$r['status'],
                'last_used_at' => $r['last_used_at'],
                'created_at'   => $r['created_at'],
            ];
        }
        $cnt = api_key_count_by_user($DB, $userId);
        ak_json(0, 'ok', ['list' => $list, 'count' => $cnt]);
    }

    ak_json(1, '未知操作');
}

$csrfToken = csrf_token();
?>
<!DOCTYPE html>
<html lang="zh" data-theme="light">
<head>
<meta charset="utf-8">
<script>(function(){try{var t=localStorage.getItem('admin_theme')||'light';document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>API密钥管理 - <?php echo $lang->admin->title;?></title>
<link rel="stylesheet" href="../assets/css/ui3.css?v=20261219a">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css?v=20261215b">
<link rel="stylesheet" href="style/css/admin-page.css?v=20261215d">
</head>
<body>
<?php echo icon_sprite(); ?>
<main class="main">

  <div class="page-head">
    <div>
      <h2>API 密钥管理</h2>
    </div>
    <span class="sp"></span>
    <span class="small muted">全站密钥共 <b id="totalCount">0</b> 条</span>
  </div>

  <!-- 搜索栏：与服务商密钥管理示例一致，输入即筛选 -->
  <div class="toolbar">
    <div class="grow">
      <input type="search" id="fUsername" placeholder="用户名…" aria-label="用户名">
    </div>
    <select id="fStatus" aria-label="状态">
      <option value="">全部状态</option>
      <option value="1">启用</option>
      <option value="0">停用</option>
    </select>
    <button type="button" class="btn" onclick="resetFilter()">重置</button>
  </div>

  <!-- 密钥列表 -->
  <div class="listcard">
    <div class="table-scroll">
      <table class="tbl">
        <thead>
          <tr>
            <th>ID</th>
            <th>所属用户</th>
            <th>密钥名称</th>
            <th>前缀</th>
            <th>状态</th>
            <th>创建时间</th>
            <th>最后使用</th>
            <th>操作</th>
          </tr>
        </thead>
        <tbody id="akTableBody">
          <tr><td colspan="8"><div class="empty"><?php echo icon('loading'); ?><div>加载中…</div></div></td></tr>
        </tbody>
      </table>
    </div>
  </div>
  <div class="pager" id="akPagination"></div>

  <!-- 安全提示 -->
  <div class="warnbox">
    安全提示：密钥明文仅创建 / 重置时返回一次，库中仅存 SHA-256 哈希，后台无法查看明文。
  </div>

</main>

<!-- 重新生成结果 Modal（明文仅展示一次） -->
<div class="modal-bg" id="plainModal" data-bs-backdrop="static" data-bs-keyboard="false">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="plainModalTitle">
    <h3 id="plainModalTitle"><?php echo icon('alert'); ?> 新密钥已生成（仅展示一次）</h3>
    <div class="warnbox"><b style="color:var(--bad)"><?php echo icon('alert-circle'); ?> 请立即复制保存，关闭后将无法再次查看！</b></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <div class="mono" id="plainKeyBox" style="flex:1;min-width:220px;font-weight:700;border:1px solid var(--line);border-radius:6px;padding:11px 12px;background:var(--surface2);word-break:break-all"></div>
      <button type="button" class="btn primary" onclick="copyPlain()"><?php echo icon('content-copy'); ?> 复制密钥</button>
    </div>
    <p class="small muted">前缀：<span class="mono" id="plainPrefix"></span></p>
    <div class="mfoot">
      <button type="button" class="btn primary" onclick="closePlainModal()">我已保存</button>
    </div>
  </div>
</div>

<input type="hidden" id="csrfToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');?>">

<script src="style/js/jquery.min.js"></script>
<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js?v=20261215b"></script>
<script src="style/js/cmodal.js"></script>
<script>
// CSRF Token 统一注入请求头
$.ajaxSetup({
    beforeSend: function(xhr){ xhr.setRequestHeader('X-CSRF-Token', $('#csrfToken').val()); }
});

var currentPlainKey = '';
var _akPage = 1;

// 加载密钥列表（page 省略时保持当前页）
function loadList(page){
    if(typeof page === 'number' && page > 0) _akPage = page;
    var pageNo = _akPage;
    var u = $.trim($('#fUsername').val());
    var s = $('#fStatus').val();
    $('#akTableBody').html('<tr><td colspan="8"><div class="empty">'+eeIcon('loading')+'<div>加载中…</div></div></td></tr>');
    $.post('apikeys.php', {action:'list', username:u, status:s, page:pageNo}, function(res){
        if(res.code !== 0){ Swal.fire('错误', res.msg, 'error'); return; }
        var list = res.data.list || [];
        _akPage = res.data.page || 1;
        $('#totalCount').text(res.data.total || 0);
        renderAkPagination(res.data);
        if(list.length === 0){
            $('#akTableBody').html('<tr><td colspan="8"><div class="empty">'+eeIcon('key-remove')+'<div>暂无密钥</div></div></td></tr>');
            return;
        }
        var html = '';
        for(var i=0;i<list.length;i++){
            var r = list[i];
            var st = r.status === 1
                ? '<span class="tag ok">'+eeIcon('check-circle')+' 启用</span>'
                : '<span class="tag bad">'+eeIcon('close-circle')+' 停用</span>';
            var ownerCell = (r.username === '(已删除用户)')
                ? '<span class="muted">(已删除用户)</span>'
                : escapeHtml(r.username);
            html += '<tr>'
                + '<td data-l="ID" class="mono muted">'+r.id+'</td>'
                + '<td data-l="所属用户">'+ownerCell+'</td>'
                + '<td data-l="密钥名称">'+escapeHtml(r.name)+'</td>'
                + '<td data-l="前缀"><span class="tag mono">'+escapeHtml(r.key_prefix)+'••••</span></td>'
                + '<td data-l="状态">'+st+'</td>'
                + '<td data-l="创建时间" class="mono muted">'+(r.created_at||'-')+'</td>'
                + '<td data-l="最后使用" class="mono muted">'+(r.last_used_at||'<span class="muted">未使用</span>')+'</td>'
                + '<td data-l="操作">'
                + '  <div class="ops">'
                + '    <button type="button" class="btn sm" onclick="regen('+r.id+')">重置</button>'
                + '    <button type="button" class="btn sm" onclick="toggle('+r.id+','+(r.status===1?0:1)+')">'+(r.status===1?'停用':'启用')+'</button>'
                + '    <button type="button" class="btn sm danger" onclick="del('+r.id+')">删除</button>'
                + '  </div>'
                + '</td>'
                + '</tr>';
        }
        $('#akTableBody').html(html);
    }, 'json').fail(function(){ Swal.fire('错误','网络错误','error'); });
}

function resetFilter(){
    $('#fUsername').val(''); $('#fStatus').val(''); loadList(1);
}

// 渲染分页（点击通过事件委托绑定）
function renderAkPagination(data){
    var box = $('#akPagination');
    box.empty();
    var totalPages = data.totalPages || 1;
    var page = data.page || 1;
    if(totalPages <= 1) return;
    var html = '';
    html += '<a class="btn sm page-link" href="javascript:void(0)" data-page="'+(page-1)+'"'+(page<=1?' style="opacity:.55;pointer-events:none"':'')+'>上一页</a>';
    var start = Math.max(1, page - 2);
    var end = Math.min(totalPages, page + 2);
    if(start > 1){
        html += '<a class="btn sm page-link" href="javascript:void(0)" data-page="1">1</a>';
        if(start > 2) html += '<span class="muted small">…</span>';
    }
    for(var p = start; p <= end; p++){
        html += p === page
            ? '<a class="btn sm primary page-link" href="javascript:void(0)" data-page="'+p+'" aria-current="page">'+p+'</a>'
            : '<a class="btn sm page-link" href="javascript:void(0)" data-page="'+p+'">'+p+'</a>';
    }
    if(end < totalPages){
        if(end < totalPages - 1) html += '<span class="muted small">…</span>';
        html += '<a class="btn sm page-link" href="javascript:void(0)" data-page="'+totalPages+'">'+totalPages+'</a>';
    }
    html += '<a class="btn sm page-link" href="javascript:void(0)" data-page="'+(page+1)+'"'+(page>=totalPages?' style="opacity:.55;pointer-events:none"':'')+'>下一页</a>';
    box.html(html);
}

// 重新生成（二次确认 → 全局通知 → 明文仅展示一次 → 局部刷新）
function regen(id){
    Swal.fire({
        title:'确认重新生成？',
        text:'旧密钥明文将立即失效，所有使用旧密钥的客户端需更新。新明文仅展示一次。',
        icon:'warning', showCancelButton:true,
        confirmButtonText:'确认重置', cancelButtonText:'取消', reverseButtons:true,
        confirmButtonColor:'#f59e0b'
    }).then(function(r){
        if(!r.isConfirmed) return;
        $.post('apikeys.php', {action:'regen', id:id}, function(res){
            if(res.code !== 0){ Swal.fire('失败', res.msg, 'error'); return; }
            currentPlainKey = res.data.api_key;
            $('#plainKeyBox').text(currentPlainKey);
            $('#plainPrefix').text(res.data.key_prefix);
            // 全局通知（与删除操作一致）→ 通知结束后先刷新列表 → 再展示明文
            Swal.fire({title:'已重置', icon:'success', timer:1200, showConfirmButton:false})
                .then(function(){
                    loadList();
                    // 确保 SweetAlert2 遮罩已清除，再弹出 Bootstrap Modal
                    var swalContainer = document.querySelector('.swal2-container');
                    if(swalContainer){ swalContainer.remove(); }
                    var plainModalEl = document.getElementById('plainModal');
                    var plainModal = bootstrap.Modal.getInstance(plainModalEl) || new bootstrap.Modal(plainModalEl);
                    plainModal.show();
                });
        }, 'json').fail(function(){ Swal.fire('错误','网络错误','error'); });
    });
}

// 删除（二次确认）
function del(id){
    Swal.fire({
        title:'确认删除？',
        text:'删除后该密钥立即失效，且无法恢复。',
        icon:'warning', showCancelButton:true,
        confirmButtonText:'确认删除', cancelButtonText:'取消', reverseButtons:true,
        confirmButtonColor:'#ef4444'
    }).then(function(r){
        if(!r.isConfirmed) return;
        $.post('apikeys.php', {action:'delete', id:id}, function(res){
            if(res.code !== 0){ Swal.fire('失败', res.msg, 'error'); return; }
            Swal.fire({title:'已删除', icon:'success', timer:1200, showConfirmButton:false});
            loadList();
        }, 'json').fail(function(){ Swal.fire('错误','网络错误','error'); });
    });
}

// 启用/禁用（二次确认）
function toggle(id, status){
    var act = status===1?'启用':'禁用';
    Swal.fire({
        title:'确认'+act+'？',
        icon:'warning', showCancelButton:true,
        confirmButtonText:'确认', cancelButtonText:'取消', reverseButtons:true
    }).then(function(r){
        if(!r.isConfirmed) return;
        $.post('apikeys.php', {action:'toggle', id:id, status:status}, function(res){
            if(res.code !== 0){ Swal.fire('失败', res.msg, 'error'); return; }
            Swal.fire({title:res.msg, icon:'success', timer:1200, showConfirmButton:false});
            loadList();
        }, 'json').fail(function(){ Swal.fire('错误','网络错误','error'); });
    });
}

// 复制明文
function copyPlain(){
    if(!currentPlainKey) return;
    var ta = document.createElement('textarea');
    ta.value = currentPlainKey;
    document.body.appendChild(ta); ta.select();
    try{ document.execCommand('copy'); Swal.fire({title:'已复制', icon:'success', timer:1200, showConfirmButton:false}); }
    catch(e){ Swal.fire('提示','请手动选择密钥复制','info'); }
    document.body.removeChild(ta);
}
function closePlainModal(){
    currentPlainKey = '';
    bootstrap.Modal.getInstance(document.getElementById('plainModal')).hide();
}

function escapeHtml(s){
    if(s===null||s===undefined) return '';
    return String(s).replace(/[&<>"']/g, function(c){
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
}

$(function(){
    // 分页点击（事件委托）
    $('#akPagination').on('click', 'a.page-link', function(){
        var p = parseInt($(this).attr('data-page'), 10);
        if(!isNaN(p) && p > 0) loadList(p);
    });
    // 实时筛选：输入/切换即刷新，无需手动点搜索
    var _searchTimer = null;
    $('#fUsername').on('input', function(){
        clearTimeout(_searchTimer);
        _searchTimer = setTimeout(function(){ loadList(1); }, 250);
    });
    $('#fStatus').on('change', function(){ loadList(1); });
    loadList(1);
});
</script>
</body>
</html>
