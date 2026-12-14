<?php
/**
 * @file apigroups.php
 * @description 接口分组管理页面，支持创建/编辑/删除分组并绑定图床接口与S3存储，供套餐关联使用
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

// ========== 接口配置（统一配置源，与前端 index.php / api/upload.php 共用 get_api_config()） ==========
$apiConfig = get_api_config();

// ========== S3 存储配置（仅取 enabled==1 的，用于在分组中可选）==========
$s3Configs = array();
if(isset($conf['s3_storage_configs']) && !empty($conf['s3_storage_configs'])) {
    $decoded = json_decode($conf['s3_storage_configs'], true);
    if(is_array($decoded)) {
        foreach($decoded as &$s3cfg) {
            if(isset($s3cfg['secret_key'])) {
                $s3cfg['secret_key'] = ct_decrypt($s3cfg['secret_key']);
            }
        }
        unset($s3cfg);
        foreach($decoded as $i => $s3) {
            if(isset($s3['enabled']) && $s3['enabled'] === '1') {
                $s3Configs[$i] = $s3;
            }
        }
    }
}

/**
 * 保存分组与接口的绑定关系（先清空旧绑定，再写入新绑定）
 * @param DB    $DB       数据库对象
 * @param int   $groupId  分组ID
 * @param array $post     $_POST 数据
 */
function saveGroupItems($DB, $groupId, $post) {
    $groupId = (int)$groupId;
    // $apiConfig / $conf / $s3Configs 在全局作用域定义，函数内须 global 引入
    global $apiConfig, $conf, $s3Configs;
    // 纯数字 key（如 360 / 521）作为数组键会被 PHP 转为整数，而表单提交的是字符串，
    // 必须统一转成字符串，否则下方 in_array(..., true) 严格比较会静默丢弃这些接口的绑定
    $validKeys = is_array($apiConfig) ? array_map('strval', array_keys($apiConfig)) : array();

    // 保存前先取出原有绑定，识别「已禁用但需保留」的接口与 S3：
    // 前端只提交仍处于启用状态的项，已禁用项不在提交列表中，若直接「先删后插」
    // 会把它们静默清除。这里把已禁用项补回，使接口/S3 重新启用后绑定自动恢复。
    $keepApis = array();
    $keepS3ids = array();
    $oldItems = pkg_safe_get_all_prepared($DB, "SELECT * FROM eecms_api_group_items WHERE group_id=?", 'i', [$groupId]);
    foreach($oldItems as $old) {
        if((int)$old['is_s3'] === 1) {
            $s3Id = (int)$old['s3_id'];
            if(!isset($s3Configs[$s3Id])) $keepS3ids[$s3Id] = true;   // 已禁用/不存在的 S3 索引，保留
        } else {
            $apiKey = (string)$old['api_type'];
            if(in_array($apiKey, $validKeys, true) && !api_config_enabled($conf, $apiKey)) {
                $keepApis[$apiKey] = true;                             // 已禁用的图床接口，保留
            }
        }
    }

    // 事务保护「先删后插」原子性，任一 INSERT 失败则回滚，避免数据丢失
    $txOk = @$DB->begin_transaction();
    try {
        $delOk = pkg_safe_query_prepared($DB, "DELETE FROM eecms_api_group_items WHERE group_id=?", 'i', [$groupId]);
        if($delOk === false) {
            if($txOk) @$DB->rollback();
            error_log('[apigroups] saveGroupItems DELETE failed: group=' . $groupId . ' err=' . $DB->error());
            return false;
        }

        // 图床接口绑定
        $apis = isset($post['apis']) && is_array($post['apis']) ? $post['apis'] : array();
        // 合并本次勾选 + 需保留的已禁用接口（去重）
        $apisToInsert = array_unique(array_merge($apis, array_keys($keepApis)));
        // 从 $apiConfig 动态提取合法 key，避免硬编码白名单与配置不同步
        foreach($apisToInsert as $api) {
            if(!in_array($api, $validKeys, true)) continue;
            $insOk = $DB->query_prepared("INSERT INTO eecms_api_group_items (group_id, api_type, is_s3, s3_id) VALUES (?, ?, 0, 0)", 'is', [$groupId, $api]);
            if($insOk === false) {
                if($txOk) @$DB->rollback();
                error_log('[apigroups] saveGroupItems INSERT api failed: group=' . $groupId . ' api=' . $api . ' err=' . $DB->error());
                return false;
            }
        }

        // S3 存储绑定（s3_id 即为 S3 配置在 JSON 数组中的索引）
        $s3ids = isset($post['s3_ids']) && is_array($post['s3_ids']) ? $post['s3_ids'] : array();
        // 合并本次勾选 + 需保留的已禁用 S3（去重），并仅允许已启用的 S3 索引通过
        $s3idsToInsert = array_unique(array_merge($s3ids, array_keys($keepS3ids)));
        foreach($s3idsToInsert as $sid) {
            $sid = (int)$sid;
            if($sid < 0) continue;
            // 仅允许「已启用且存在」的 S3 配置，或「需保留的已禁用」索引，其余拒绝
            if(!isset($s3Configs[$sid]) && !isset($keepS3ids[$sid])) continue;
            $apiType = 's3:'.$sid;
            $insOk = $DB->query_prepared("INSERT INTO eecms_api_group_items (group_id, api_type, is_s3, s3_id) VALUES (?, ?, 1, ?)", 'isi', [$groupId, $apiType, $sid]);
            if($insOk === false) {
                if($txOk) @$DB->rollback();
                error_log('[apigroups] saveGroupItems INSERT s3 failed: group=' . $groupId . ' s3_id=' . $sid . ' err=' . $DB->error());
                return false;
            }
        }

        if($txOk) @$DB->commit();
        return true;
    } catch(Throwable $e) {
        if($txOk) @$DB->rollback();
        error_log('[apigroups] saveGroupItems failed: group=' . $groupId . ' err=' . $e->getMessage());
        return false;
    }
}

/**
 * 统计分组中"当前有效（已启用）"与"全部绑定"的接口数量
 * - 图床接口：检查 eecms_config 中 api_<key>_enable 是否为 1
 * - S3 存储：检查 s3_storage_configs 中对应索引的 enabled 是否为 1
 * 当接口在「接口管理」中被关闭后，虽仍存在于 eecms_api_group_items，
 * 但不再计入有效数量，确保分组列表显示的数量与实际可用接口同步
 *
 * @param DB    $DB         数据库对象
 * @param int   $groupId    分组ID
 * @param array $conf       全局配置
 * @param array $s3Configs   仅含已启用 S3 配置的数组（键为索引）
 * @return array ['enabled'=>int, 'total'=>int]
 */
function count_group_items_by_status($DB, $groupId, $conf, $s3Configs) {
    $groupId = (int)$groupId;
    $items = pkg_safe_get_all_prepared($DB, "SELECT * FROM eecms_api_group_items WHERE group_id=?", 'i', [$groupId]);
    $enabled = 0;
    $total = count($items);
    foreach($items as $item) {
        if((int)$item['is_s3'] === 1) {
            $s3Id = (int)$item['s3_id'];
            // $s3Configs 已过滤为仅 enabled==1 的条目
            if(isset($s3Configs[$s3Id])) $enabled++;
        } else {
            if(api_config_enabled($conf, (string)$item['api_type'])) $enabled++;
        }
    }
    return array('enabled' => $enabled, 'total' => $total);
}

// ========== AJAX 接口（统一返回 JSON）==========
if(isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    if(!csrf_verify()) {
        echo json_encode(array('code'=>1, 'msg'=>'安全校验失败，请刷新页面后重试！'));
        exit;
    }
    $action = $_POST['action'];

    // ---- list：返回所有分组列表 ----
    if($action === 'list') {
        $listRows = pkg_safe_get_all($DB, "SELECT * FROM eecms_api_groups ORDER BY id DESC");
        $list = array();
        foreach($listRows as $row) {
            $cnt = count_group_items_by_status($DB, $row['id'], $conf, $s3Configs);
            $list[] = array(
                'id'          => (int)$row['id'],
                'name'        => $row['name'],
                'description' => $row['description'],
                'items_count' => $cnt['enabled'],
                'items_total' => $cnt['total'],
                'created_at'  => $row['created_at'],
            );
        }
        echo json_encode(array('code'=>0, 'data'=>$list));
        exit;
    }

    // ---- create：创建分组（name, description），可选同时保存接口绑定 ----
    if($action === 'create') {
        $name = isset($_POST['name']) ? trim($_POST['name']) : '';
        $description = isset($_POST['description']) ? trim($_POST['description']) : '';
        if($name === '') {
            echo json_encode(array('code'=>1, 'msg'=>'分组名称不能为空'));
            exit;
        }
        if(function_exists('mb_strlen') && mb_strlen($name, 'UTF-8') > 64) {
            echo json_encode(array('code'=>1, 'msg'=>'分组名称不能超过 64 个字符'));
            exit;
        }
        $newId = $DB->insert_prepared("INSERT INTO eecms_api_groups (name, description) VALUES (?, ?)", 'ss', [$name, $description]);
        if(!$newId) {
            // 不向前端暴露数据库错误细节，仅记录到服务端日志
            error_log('apigroups create failed: ' . $DB->error());
            echo json_encode(array('code'=>1, 'msg'=>'分组创建失败，请重试'));
            exit;
        }
        // 若提交了接口绑定关系，一并保存
        if(isset($_POST['apis']) || isset($_POST['s3_ids'])) {
            if(saveGroupItems($DB, $newId, $_POST) === false) {
                echo json_encode(array('code'=>1, 'msg'=>'接口绑定保存失败，请重试'));
                exit;
            }
        }
        $cnt = count_group_items_by_status($DB, $newId, $conf, $s3Configs);
        echo json_encode(array('code'=>0, 'msg'=>'分组创建成功', 'id'=>(int)$newId, 'items_count'=>$cnt['enabled'], 'items_total'=>$cnt['total']));
        exit;
    }

    // ---- update：编辑分组名称和描述，可选同时更新接口绑定 ----
    if($action === 'update') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $name = isset($_POST['name']) ? trim($_POST['name']) : '';
        $description = isset($_POST['description']) ? trim($_POST['description']) : '';
        if($id <= 0) {
            echo json_encode(array('code'=>1, 'msg'=>'参数错误'));
            exit;
        }
        if($name === '') {
            echo json_encode(array('code'=>1, 'msg'=>'分组名称不能为空'));
            exit;
        }
        if($DB->query_prepared("UPDATE eecms_api_groups SET name=?, description=? WHERE id=?", 'ssi', [$name, $description, $id]) === false) {
            echo json_encode(array('code'=>1, 'msg'=>'分组更新失败，请重试！')); exit;
        }
        if(isset($_POST['apis']) || isset($_POST['s3_ids'])) {
            if(saveGroupItems($DB, $id, $_POST) === false) {
                echo json_encode(array('code'=>1, 'msg'=>'接口绑定保存失败，请重试'));
                exit;
            }
        }
        $cnt = count_group_items_by_status($DB, $id, $conf, $s3Configs);
        echo json_encode(array('code'=>0, 'msg'=>'分组更新成功', 'items_count'=>$cnt['enabled'], 'items_total'=>$cnt['total']));
        exit;
    }

    // ---- delete：删除分组（需检查是否有套餐正在绑定此分组）----
    if($action === 'delete') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        if($id <= 0) {
            echo json_encode(array('code'=>1, 'msg'=>'参数错误'));
            exit;
        }
        // 存在性校验：避免删除不存在的分组也返回成功
        $grpExists = pkg_safe_get_row_prepared($DB, "SELECT id FROM eecms_api_groups WHERE id=?", 'i', [$id]);
        if(!$grpExists) {
            echo json_encode(array('code'=>1, 'msg'=>'分组不存在或已被删除，请刷新后重试'));
            exit;
        }
        // 被「访问控制」选为访客可用分组时禁止删除，否则访客可用接口会全部失效
        $guestGroupId = isset($conf['guest_group_id']) ? (int)$conf['guest_group_id'] : 0;
        if($guestGroupId === $id) {
            echo json_encode(array('code'=>1, 'msg'=>'该分组正被「访问控制」用作访客可用分组，请先在访问控制中更换后再删除'));
            exit;
        }
        // 检查是否有启用的套餐正在使用此分组
        $pkgRow = pkg_safe_get_row_prepared($DB, "SELECT COUNT(*) AS c FROM eecms_packages WHERE group_id=? AND status=1", 'i', [$id]);
        $pkgCount = $pkgRow ? (int)$pkgRow['c'] : 0;
        if($pkgCount > 0) {
            echo json_encode(array('code'=>1, 'msg'=>'有 '.$pkgCount.' 个启用的套餐正在使用此分组，无法删除。请先修改相关套餐的分组绑定。'));
            exit;
        }
        pkg_safe_query_prepared($DB, "DELETE FROM eecms_api_group_items WHERE group_id=?", 'i', [$id]);
        pkg_safe_query_prepared($DB, "DELETE FROM eecms_api_groups WHERE id=?", 'i', [$id]);
        echo json_encode(array('code'=>0, 'msg'=>'分组已删除'));
        exit;
    }

    // ---- save_items：保存分组的接口绑定（group_id, apis[], s3_ids[]）----
    if($action === 'save_items') {
        $id = isset($_POST['group_id']) ? (int)$_POST['group_id'] : 0;
        if($id <= 0) {
            echo json_encode(array('code'=>1, 'msg'=>'参数错误'));
            exit;
        }
        $exists = pkg_safe_get_row_prepared($DB, "SELECT id FROM eecms_api_groups WHERE id=?", 'i', [$id]);
        if(!$exists) {
            echo json_encode(array('code'=>1, 'msg'=>'分组不存在'));
            exit;
        }
        // 始终执行保存：jQuery 对空数组不生成任何参数，若用 isset 判断，
        // 管理员取消全部勾选后 isset($_POST['apis']) 为 false，旧绑定不会被清空。
        if(saveGroupItems($DB, $id, $_POST) === false) {
            echo json_encode(array('code'=>1, 'msg'=>'接口绑定保存失败，请重试'));
            exit;
        }
        $cnt = count_group_items_by_status($DB, $id, $conf, $s3Configs);
        echo json_encode(array('code'=>0, 'msg'=>'接口绑定已保存', 'items_count'=>$cnt['enabled'], 'items_total'=>$cnt['total']));
        exit;
    }

    // ---- get_items_with_status：实时获取接口启用状态 + 分组绑定关系（单次请求）----
    if($action === 'get_items_with_status') {
        $id = isset($_POST['group_id']) ? (int)$_POST['group_id'] : 0;

        // 图床接口实时状态
        $apiStatuses = array();
        foreach($apiConfig as $key => $cfg) {
            $enableKey = 'api_'.$key.'_enable';
            $apiStatuses[] = array(
                'key'     => (string)$key,
                'name'    => $cfg['name'],
                'enabled' => api_config_enabled($conf, (string)$key),
            );
        }

        // S3 存储列表（仅已启用的）
        $s3List = array();
        if(isset($conf['s3_storage_configs']) && !empty($conf['s3_storage_configs'])) {
            $decoded = json_decode($conf['s3_storage_configs'], true);
            if(is_array($decoded)) {
                foreach($decoded as $i => $s3) {
                    if(isset($s3['enabled']) && $s3['enabled'] === '1') {
                        $s3List[] = array(
                            'id'     => (int)$i,
                            'name'   => isset($s3['name']) ? $s3['name'] : ('S3-'.$i),
                            'bucket' => isset($s3['bucket']) ? $s3['bucket'] : '',
                        );
                    }
                }
            }
        }

        // 当前分组已绑定的接口
        $boundApis = array();
        $boundS3ids = array();
        if($id > 0) {
            $itemRows = pkg_safe_get_all_prepared($DB, "SELECT * FROM eecms_api_group_items WHERE group_id=?", 'i', [$id]);
            foreach($itemRows as $row) {
                if($row['is_s3']) {
                    $boundS3ids[] = (int)$row['s3_id'];
                } else {
                    $boundApis[] = $row['api_type'];
                }
            }
        }

        echo json_encode(array(
            'code'         => 0,
            'apis'         => $apiStatuses,
            's3_list'      => $s3List,
            'bound_apis'   => $boundApis,
            'bound_s3_ids' => $boundS3ids,
        ));
        exit;
    }

    echo json_encode(array('code'=>1, 'msg'=>'未知操作'));
    exit;
}

// 接口绑定弹窗 HTML 改为前端 JS 动态构建（buildItemsHtml），确保每次打开弹窗时
// 通过 AJAX 获取最新的接口启用状态，而非使用页面加载时的静态快照
?>
<!DOCTYPE html>
<html lang="zh" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>接口分组管理 - <?php echo $lang->admin->title;?></title>
<link rel="stylesheet" href="style/css/admin.css?v=20261214ui3">
<style>
html,body{height:100%;margin:0}body{overflow:auto}.admin-content{padding:16px 28px!important}

/* 顶部工具条 */
.group-toolbar{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px;flex-wrap:wrap}
.group-toolbar .group-stat{font-size:13px;color:var(--color-text-muted)}
.group-toolbar .group-stat strong{color:var(--color-primary);font-size:15px}

/* 分组卡片网格 */
.group-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px}
.group-card{background:var(--color-surface);border:1px solid var(--color-border);border-radius:var(--radius-lg);padding:16px;display:flex;flex-direction:column;box-shadow:var(--shadow-lg);transition:box-shadow .2s,transform .2s}
.group-card:hover{box-shadow:var(--shadow-lg);transform:translateY(-2px)}
.group-card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:8px}
.group-card-name{font-size:16px;font-weight:600;color:var(--color-text-primary);word-break:break-all;line-height:1.4}
.group-card-badge{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:20px;font-size:12px;font-weight:600;white-space:nowrap;background:rgba(99,102,241,0.08);color:var(--color-primary)}
.group-card-desc{font-size:13px;color:var(--color-text-muted);min-height:20px;flex:1;margin-bottom:10px;word-break:break-all;line-height:1.6}
.group-card-meta{font-size:12px;color:var(--color-text-secondary);margin-bottom:12px;display:flex;align-items:center;gap:4px}
.group-card-actions{display:flex;gap:6px;flex-wrap:wrap}

/* 接口绑定弹窗 */
.items-modal-wrap{max-height:62vh;overflow-y:auto;padding-right:6px;text-align:left}
.items-section{margin-bottom:20px}
.items-section:last-child{margin-bottom:0}
.items-section-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;border-bottom:1px solid var(--color-border);padding-bottom:8px}
.items-section-title{font-weight:600;font-size:14px;color:var(--color-text-primary);display:flex;align-items:center;gap:6px}
.items-section-title svg{color:var(--color-primary);font-size:18px}
.items-toolbar{display:flex;gap:2px}
.items-toolbar .btn{padding:2px 8px;font-size:12px}
.items-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px}
.items-grid-s3{grid-template-columns:repeat(auto-fill,minmax(220px,1fr))}
.item-check{display:flex;align-items:center;gap:8px;padding:8px 10px;border:1px solid var(--color-border);border-radius:var(--radius-sm);cursor:pointer;font-size:13px;transition:all .15s;background:var(--color-surface);user-select:none}
.item-check:hover{border-color:var(--color-primary);background:rgba(99,102,241,0.06)}
.item-check input{margin:0;cursor:pointer;accent-color:var(--color-primary);width:15px;height:15px;flex-shrink:0}
.item-check span{flex:1;word-break:break-all}
.item-check-disabled{opacity:.55;cursor:not-allowed;background:var(--color-bg-tertiary)}
.item-check-disabled:hover{border-color:var(--color-border);background:var(--color-bg-tertiary)}
.item-check-disabled input{cursor:not-allowed}
.item-tag{font-size:11px;color:var(--color-text-muted);background:var(--color-surface);padding:1px 6px;border-radius:4px;white-space:nowrap}
.items-stat{font-size:12px;color:var(--color-text-muted);margin-top:10px;text-align:right}
.items-empty{text-align:center;padding:24px 12px;color:var(--color-text-muted);font-size:13px;border:1px dashed var(--color-border);border-radius:var(--radius-sm)}
.items-empty svg{font-size:28px;display:block;margin-bottom:8px;color:var(--color-text-muted)}
</style>
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css">
</head>
<body>
<?php echo icon_sprite(); ?>
<span id="iconAlertCircleOutline" style="display:none"><?php echo icon('alert-circle-outline'); ?></span>
<div class="admin-content">

  <div class="page-title">
    <?php echo icon('folder-multiple-outline'); ?> 接口分组
  </div>

  <div class="card">
    <div class="card-header">
      <div class="card-title"><?php echo icon('format-list-group'); ?> 接口分组列表</div>
      <button type="button" class="btn btn-primary btn-sm" onclick="openGroupModal(0)"><?php echo icon('plus'); ?> 新增分组</button>
    </div>
    <div class="card-body" style="padding:20px;">
      <div class="group-toolbar">
        <div class="group-stat">共 <strong id="groupTotal">0</strong> 个分组 · 套餐通过分组决定用户可用的图床接口</div>
      </div>
      <div id="groupsContainer">
        <div class="empty-state">
          <?php echo icon('loading', 'icon-spin'); ?>
          <p>加载中...</p>
        </div>
      </div>
    </div>
  </div>

</div>

<!-- 新增/编辑分组 Modal（与其他页面保持一致的 Bootstrap Modal） -->
<div class="modal fade" id="groupModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="groupModalTitle"><?php echo icon('folder-plus-outline'); ?> 新增分组</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <form id="groupForm">
          <input type="hidden" id="groupId">
          <div class="mb-3">
            <label class="form-label">分组名称</label>
            <input type="text" class="form-control" id="groupName" placeholder="如：免费用户可用接口" maxlength="64" required>
          </div>
          <div class="mb-0">
            <label class="form-label">分组描述（可选）</label>
            <textarea class="form-control" id="groupDesc" placeholder="描述该分组的用途，便于区分" maxlength="255" rows="3"></textarea>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" onclick="saveGroup()"><?php echo icon('content-save'); ?> 保存</button>
      </div>
    </div>
  </div>
</div>

<!-- 管理接口弹窗（绑定图床接口 + S3 存储，改为 Bootstrap Modal 避免依赖 SweetAlert2 高级 API） -->
<div class="modal fade" id="itemsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="itemsModalTitle"><?php echo icon('format-list-bulleted'); ?> 管理接口</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <div id="itemsBody">
          <div style="text-align:center;padding:32px 12px;">
            <span style="font-size:28px;color:#3b82f6;"><?php echo icon('loading', 'icon-spin'); ?></span>
            <p style="margin-top:10px;color:#94a3b8;font-size:13px;">正在获取接口状态...</p>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" onclick="saveItems()"><?php echo icon('content-save'); ?> 保存绑定</button>
      </div>
    </div>
  </div>
</div>

<script src="style/js/jquery.min.js"></script>
<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js"></script>
<script src="style/js/cmodal.js"></script>
<script>
var CSRF_TOKEN = '<?php echo csrf_token();?>';
// CSRF Token 统一通过 Header 传递
$.ajaxSetup({ beforeSend: function(xhr){ xhr.setRequestHeader('X-CSRF-Token', CSRF_TOKEN); } });
var groupsData = [];

// HTML 转义（用于安全渲染用户输入内容）
function escapeHtml(s){
    if(s === null || s === undefined) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// 根据 AJAX 返回的实时接口状态数据，动态构建接口绑定弹窗 HTML
function buildItemsHtml(data){
    var apis = data.apis || [];
    var s3List = data.s3_list || [];
    var enabledCount = 0;
    apis.forEach(function(a){ if(a.enabled) enabledCount++; });

    var html = '<div class="items-modal-wrap">';
    // 图床接口区
    html += '<div class="items-section">';
    html += '<div class="items-section-head">';
    html += '<span class="items-section-title">'+eeIcon('power-plug-outline')+' 图床接口（共 '+apis.length+' 个，仅已启用的可选）</span>';
    html += '<span class="items-toolbar">';
    html += '<button type="button" class="btn btn-link btn-sm" onclick="itemsToggleAll(true)">全选已启用</button>';
    html += '<button type="button" class="btn btn-link btn-sm" onclick="itemsToggleAll(false)">取消全选</button>';
    html += '</span>';
    html += '</div>';
    html += '<div class="items-grid">';
    apis.forEach(function(a){
        html += '<label class="item-check'+(a.enabled ? '' : ' item-check-disabled')+'" title="'+escapeHtml(a.key)+'">';
        html += '<input type="checkbox" class="api-check" value="'+escapeHtml(a.key)+'"'+(a.enabled ? '' : ' disabled')+'>';
        html += '<span>'+escapeHtml(a.name)+'</span>';
        if(!a.enabled){
            html += '<small class="item-tag">未启用</small>';
        }
        html += '</label>';
    });
    html += '</div>';
    html += '<div class="items-stat">已启用 <strong>'+enabledCount+'</strong> / '+apis.length+' 个图床接口</div>';
    html += '</div>';
    // S3 存储区
    html += '<div class="items-section">';
    html += '<div class="items-section-head">';
    html += '<span class="items-section-title">'+eeIcon('cloud-outline')+' S3 存储配置</span>';
    html += '</div>';
    if(s3List.length === 0){
        html += '<div class="items-empty">'+eeIcon('cloud-off-outline')+' 暂无可用的 S3 存储配置（可在「S3 存储设置」中添加并启用）</div>';
    } else {
        html += '<div class="items-grid items-grid-s3">';
        s3List.forEach(function(s){
            html += '<label class="item-check">';
            html += '<input type="checkbox" class="s3-check" value="'+s.id+'">';
            html += '<span>'+escapeHtml(s.name)+'</span>';
            html += '<small class="item-tag">'+escapeHtml(s.bucket)+'</small>';
            html += '</label>';
        });
        html += '</div>';
    }
    html += '</div>';
    html += '</div>';
    return html;
}

// 轻提示（toast）
function toast(type, msg, timer){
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

// 加载分组列表
function loadGroups(){
    $.ajax({
        url:'', type:'POST',
        data:{action:'list'},
        dataType:'json',
        success:function(resp){
            if(resp.code === 0){
                groupsData = resp.data || [];
                $('#groupTotal').text(groupsData.length);
                renderGroups(groupsData);
            } else {
                $('#groupsContainer').html('<div class="empty-state">'+document.getElementById('iconAlertCircleOutline').innerHTML+'<p>'+escapeHtml(resp.msg)+'</p></div>');
            }
        },
        error:function(){
            $('#groupsContainer').html('<div class="empty-state">'+document.getElementById('iconAlertCircleOutline').innerHTML+'<p>加载失败，请刷新页面重试</p></div>');
        }
    });
}

// 渲染分组卡片
function renderGroups(list){
    if(!list.length){
        $('#groupsContainer').html(
            '<div class="empty-state">'+
            eeIcon('folder-off-outline')+
            '<p>暂无接口分组</p>'+
            '<p style="font-size:13px;">点击右上角「新增分组」创建第一个接口分组</p>'+
            '</div>'
        );
        return;
    }
    var html = '<div class="group-grid">';
    list.forEach(function(g){
        var desc = g.description ? escapeHtml(g.description) : '<span class="text-muted">暂无描述</span>';
        html += '<div class="group-card">'+
            '<div class="group-card-head">'+
                '<div class="group-card-name">'+escapeHtml(g.name)+'</div>'+
                '<span class="group-card-badge">'+eeIcon('power-plug')+' '+(g.items_count||0)+' 个接口</span>'+
            '</div>'+
            '<div class="group-card-desc">'+desc+'</div>'+
            '<div class="group-card-meta">'+eeIcon('clock-outline')+' 创建于 '+escapeHtml(g.created_at)+'</div>'+
            '<div class="group-card-actions">'+
                '<button type="button" class="btn btn-primary btn-sm" onclick="openItemsModal('+g.id+')">'+eeIcon('format-list-bulleted')+' 管理接口</button>'+
                '<button type="button" class="btn btn-info btn-sm" onclick="openGroupModal('+g.id+')" title="编辑">'+eeIcon('pencil')+'</button>'+
                '<button type="button" class="btn btn-danger btn-sm" onclick="deleteGroup('+g.id+')" title="删除">'+eeIcon('delete')+'</button>'+
            '</div>'+
        '</div>';
    });
    html += '</div>';
    $('#groupsContainer').html(html);
}

// 根据ID查找分组
function findGroup(id){
    for(var i=0;i<groupsData.length;i++){
        if(groupsData[i].id == id) return groupsData[i];
    }
    return null;
}

// 新增 / 编辑分组（id=0 表示新增）
function openGroupModal(id){
    var g = id ? findGroup(id) : null;
    var isEdit = !!g;
    // 回填表单
    $('#groupId').val(isEdit ? id : '');
    $('#groupName').val(g ? g.name : '');
    $('#groupDesc').val(g ? g.description : '');
    // 标题与图标
    $('#groupModalTitle').html(isEdit
        ? eeIcon('folder-edit-outline')+' 编辑分组'
        : eeIcon('folder-plus-outline')+' 新增分组');
    groupModal.show();
    // 自动聚焦名称输入框
    setTimeout(function(){ $('#groupName').trigger('focus'); }, 200);
}

// 保存分组（新增/编辑）
function saveGroup(){
    var id = $('#groupId').val();
    var name = $('#groupName').val().trim();
    var desc = $('#groupDesc').val().trim();
    var isEdit = !!id;
    if(!name){
        toast('warning', '请输入分组名称');
        $('#groupName').trigger('focus');
        return;
    }
    var data = {action: isEdit ? 'update' : 'create', name:name, description:desc};
    if(isEdit) data.id = id;
    $.ajax({
        url:'', type:'POST', data:data, dataType:'json',
        success:function(resp){
            if(resp.code === 0){
                groupModal.hide();
                toast('success', resp.msg);
                loadGroups();
            } else {
                toast('error', resp.msg);
            }
        },
        error:function(){ toast('error', '网络错误，请重试'); }
    });
}

// 管理接口（弹窗：勾选图床接口 + S3 存储）
// 使用 Bootstrap Modal（cmodal.js 兼容），每次打开通过 AJAX 实时获取接口启用状态
function openItemsModal(id){
    var g = findGroup(id);
    if(!g){ toast('error', '分组不存在'); return; }
    if(!itemsModal){ toast('error', '弹窗未初始化，请刷新页面'); return; }

    _itemsGroupId = id; // 记录当前管理的分组ID，供保存时使用
    $('#itemsModalTitle').html(eeIcon('format-list-bulleted')+' 管理接口 - '+escapeHtml(g.name));
    // 重置为加载态
    $('#itemsBody').html(
        '<div style="text-align:center;padding:32px 12px;">'+
        '<span style="font-size:28px;color:#3b82f6;">'+eeIcon('loading','icon-spin')+'</span>'+
        '<p style="margin-top:10px;color:#94a3b8;font-size:13px;">正在获取接口状态...</p></div>'
    );
    itemsModal.show();

    // 单次 AJAX 请求同时获取：接口实时启用状态 + 当前分组的绑定关系
    $.ajax({
        url:'', type:'POST',
        data:{action:'get_items_with_status', group_id:id},
        dataType:'json',
        success:function(resp){
            if(resp.code !== 0){
                $('#itemsBody').html(
                    '<div style="text-align:center;padding:32px 12px;color:#ef4444;">'+
                    '<span style="font-size:28px;">'+eeIcon('alert-circle-outline')+'</span>'+
                    '<p style="margin-top:8px;font-size:13px;">'+escapeHtml(resp.msg || '加载接口失败')+'</p></div>'
                );
                return;
            }
            // 用实时数据构建弹窗内容
            $('#itemsBody').html(buildItemsHtml(resp));

            // 回显当前分组已绑定的接口（仅勾选仍处于启用状态的）
            (resp.bound_apis || []).forEach(function(k){
                var cb = $('#itemsBody').find('input.api-check[value="'+k+'"]');
                if(!cb.prop('disabled')) cb.prop('checked', true);
            });
            (resp.bound_s3_ids || []).forEach(function(s){
                $('#itemsBody').find('input.s3-check[value="'+s+'"]').prop('checked', true);
            });
        },
        error:function(){
            $('#itemsBody').html(
                '<div style="text-align:center;padding:32px 12px;color:#ef4444;">'+
                '<span style="font-size:28px;">'+eeIcon('alert-circle-outline')+'</span>'+
                '<p style="margin-top:8px;font-size:13px;">网络错误，请关闭后重试</p></div>'
            );
        }
    });
}

// 保存接口绑定（收集勾选 → AJAX → 成功关闭弹窗）
function saveItems(){
    var gid = _itemsGroupId;
    if(gid === null || gid === undefined){
        toast('error', '参数错误，请重新打开弹窗');
        return;
    }
    var apis = [];
    $('#itemsBody input.api-check:checked').each(function(){ apis.push($(this).val()); });
    var s3ids = [];
    $('#itemsBody input.s3-check:checked').each(function(){ s3ids.push($(this).val()); });

    $.ajax({
        url:'', type:'POST',
        data:{action:'save_items', group_id:gid, apis:apis, s3_ids:s3ids},
        dataType:'json',
        success:function(resp){
            if(resp.code === 0){
                itemsModal.hide();
                toast('success', resp.msg || '接口绑定已保存');
                loadGroups();
            } else {
                toast('error', resp.msg || '保存失败', 4000);
            }
        },
        error:function(){ toast('error', '网络错误，请重试'); }
    });
}

// 接口弹窗内：全选已启用 / 取消全选
// check=true  → 仅勾选未被 disabled 的图床接口（即"已启用"的）
// check=false → 取消所有勾选（图床接口 + S3 存储）
function itemsToggleAll(check){
    var c = document.getElementById('itemsBody');
    if(!c) return;
    var $c = $(c);
    if(check){
        // 全选已启用：仅勾选未禁用的 api-check
        $c.find('input.api-check').each(function(){
            if(!$(this).prop('disabled')){
                this.checked = true;
            }
        });
    } else {
        // 取消全选：清除所有勾选
        $c.find('input.api-check, input.s3-check').prop('checked', false);
    }
}

// 删除分组
function deleteGroup(id){
    var g = findGroup(id);
    var name = g ? g.name : '';
    Swal.fire({
        title:'确认删除',
        text:'确定要删除分组「'+name+'」吗？该分组下的接口绑定关系将一并清除，此操作不可恢复！',
        icon:'warning',
        showCancelButton:true,
        confirmButtonText:'确认删除',
        cancelButtonText:'取消',
        confirmButtonColor:'#ef4444',
        cancelButtonColor:'#94a3b8',
        reverseButtons:true
    }).then(function(result){
        if(!result.isConfirmed) return;
        $.ajax({
            url:'', type:'POST',
            data:{action:'delete', id:id},
            dataType:'json',
            success:function(resp){
                if(resp.code === 0){
                    toast('success', resp.msg);
                    loadGroups();
                } else {
                    toast('error', resp.msg, 4000);
                }
            },
            error:function(){ toast('error', '网络错误，请重试'); }
        });
    });
}

// 页面就绪后加载列表（defer 脚本在 DOMContentLoaded 前已执行，此时 $ 与 Swal 均可用）
var groupModal;
var itemsModal;
var _itemsGroupId = null; // 当前打开的管理接口弹窗对应的分组ID
document.addEventListener('DOMContentLoaded', function(){
    groupModal = new bootstrap.Modal(document.getElementById('groupModal'));
    itemsModal = new bootstrap.Modal(document.getElementById('itemsModal'));
    loadGroups();
});
</script>
</body>
</html>
