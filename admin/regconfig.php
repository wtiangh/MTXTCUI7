<?php
/**
 * @file regconfig.php
 * @description 注册与邮件设置：注册开关、CyberPersons / Resend / Sendflare 三个 API 发信通道、
 *              发送路由与故障转移、SMTP 兜底通道（对齐设计稿「注册与邮件」布局）
 * @author AI
 * @version 2.0.0
 * @date 2026-12-22
 */
declare(strict_types=1);

ini_set("display_errors", 0);
require('../inc/core/lang.php');
require('../inc/core/common.php');
require('../inc/core/icon.php');
if(!isset($islogin) || $islogin!=1) exit('<script>parent.location.href="login.php";</script>');

// ========== 配置写入辅助 ==========
if(!function_exists('reg_set_conf')) {
    function reg_set_conf(string $key, string $val): bool {
        global $DB;
        return $DB->query_prepared("INSERT INTO eecms_config SET `name`=?,`main`=? ON DUPLICATE KEY UPDATE `main`=?", 'sss', [$key, $val, $val]) !== false;
    }
}

// ========== AJAX 处理 ==========
$__action = isset($_POST['action']) ? (string)$_POST['action'] : '';
if($__action !== '') {
    header('Content-Type: application/json; charset=utf-8');
    if(!csrf_verify()) {
        echo json_encode(['code' => 1, 'msg' => '安全校验失败，请刷新页面后重试！']);
        exit;
    }
    $__siteName = isset($conf['name']) && $conf['name'] !== '' ? (string)$conf['name'] : '图床';
    $__pwdMask = '••••••••••••••••';

    // ---------- 注册 / 邮箱验证 / 上传需登录 开关 ----------
    if($__action === 'toggle_reg') {
        $key = isset($_POST['key']) ? (string)$_POST['key'] : '';
        $val = (isset($_POST['value']) && (string)$_POST['value'] === '1') ? '1' : '0';
        $allowed = ['reg_enable', 'reg_email_verify', 'upload_require_login'];
        if(!in_array($key, $allowed, true)) { echo json_encode(['code' => 1, 'msg' => '未知的注册设置项']); exit; }
        if(!reg_set_conf($key, $val)) { echo json_encode(['code' => 1, 'msg' => '配置保存失败，请重试！']); exit; }
        $conf = conf_reload($DB);
        echo json_encode(['code' => 0, 'msg' => '设置已保存，注册页同步生效', 'mail_ready' => is_mail_ready()]);
        exit;
    }

    // ---------- 发送路由开关 ----------
    if($__action === 'save_route') {
        $key = isset($_POST['key']) ? (string)$_POST['key'] : '';
        $val = (isset($_POST['value']) && (string)$_POST['value'] === '1') ? '1' : '0';
        $map = ['failover' => 'mail_failover', 'skip_exhausted' => 'mail_skip_exhausted'];
        if(!isset($map[$key])) { echo json_encode(['code' => 1, 'msg' => '未知的路由设置项']); exit; }
        if(!reg_set_conf($map[$key], $val)) { echo json_encode(['code' => 1, 'msg' => '配置保存失败，请重试！']); exit; }
        $conf = conf_reload($DB);
        echo json_encode(['code' => 0, 'msg' => '设置已保存']);
        exit;
    }

    // ---------- 通道启停 ----------
    if($__action === 'toggle_provider') {
        $key = isset($_POST['key']) ? (string)$_POST['key'] : '';
        $val = (isset($_POST['value']) && (string)$_POST['value'] === '1') ? '1' : '0';
        if(!isset(mail_provider_defs()[$key])) { echo json_encode(['code' => 1, 'msg' => '未知的发信通道']); exit; }
        if(!reg_set_conf('mail_' . $key . '_enable', $val)) { echo json_encode(['code' => 1, 'msg' => '配置保存失败，请重试！']); exit; }
        $conf = conf_reload($DB);
        echo json_encode(['code' => 0, 'msg' => mail_provider_defs()[$key]['name'] . ' 通道已' . ($val === '1' ? '启用' : '停用'), 'data' => mail_provider_conf($key)]);
        exit;
    }

    // ---------- 保存某个通道 ----------
    if($__action === 'save_provider') {
        $key = isset($_POST['key']) ? (string)$_POST['key'] : '';
        if(!isset(mail_provider_defs()[$key])) { echo json_encode(['code' => 1, 'msg' => '未知的发信通道']); exit; }
        $from  = trim((string)($_POST['from'] ?? ''));
        $reply = trim((string)($_POST['reply'] ?? ''));
        $quota = isset($_POST['quota']) ? (int)$_POST['quota'] : 0;
        $domain = strtolower(trim((string)($_POST['domain'] ?? '')));
        $apiKey = trim((string)($_POST['api_key'] ?? ''));
        if($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) { echo json_encode(['code' => 1, 'msg' => '发件人邮箱格式不正确']); exit; }
        if($reply !== '' && !filter_var($reply, FILTER_VALIDATE_EMAIL)) { echo json_encode(['code' => 1, 'msg' => '回复邮箱格式不正确']); exit; }
        if($quota < 0) $quota = 0;
        if($domain !== '' && !preg_match('/^[a-z0-9.-]+$/', $domain)) { echo json_encode(['code' => 1, 'msg' => '发信域名格式不正确']); exit; }
        reg_set_conf('mail_' . $key . '_from', $from);
        reg_set_conf('mail_' . $key . '_reply', $reply);
        reg_set_conf('mail_' . $key . '_quota', (string)$quota);
        reg_set_conf('mail_' . $key . '_domain', $domain);
        if($apiKey !== '' && $apiKey !== $__pwdMask) {
            reg_set_conf('mail_' . $key . '_key', ct_encrypt($apiKey));
        }
        // 域名变化后需要重新检测
        if($domain === '') reg_set_conf('mail_' . $key . '_domain_ok', '0');
        $conf = conf_reload($DB);
        $p = mail_provider_conf($key);
        echo json_encode(['code' => 0, 'msg' => $p['name'] . ' 通道已保存' . ($p['api_key_set'] ? '' : '（尚未填 API Key）'), 'data' => $p]);
        exit;
    }

    // ---------- 通道发送测试邮件 ----------
    if($__action === 'test_provider') {
        $key = isset($_POST['key']) ? (string)$_POST['key'] : '';
        if(!isset(mail_provider_defs()[$key])) { echo json_encode(['code' => 1, 'msg' => '未知的发信通道']); exit; }
        $to = trim((string)($_POST['test_to'] ?? ''));
        if(!filter_var($to, FILTER_VALIDATE_EMAIL)) { echo json_encode(['code' => 1, 'msg' => '请先填写有效的测试收件邮箱']); exit; }
        $p = mail_provider_conf($key);
        // 使用当前表单值（方便先测试再保存）；API Key 为空或占位符时回退到已保存的密钥
        $apiKey = trim((string)($_POST['api_key'] ?? ''));
        if($apiKey !== '' && $apiKey !== $__pwdMask) $p['api_key'] = $apiKey;
        $from = trim((string)($_POST['from'] ?? ''));
        if($from !== '') $p['from'] = $from;
        $reply = trim((string)($_POST['reply'] ?? ''));
        if($reply !== '') $p['reply'] = $reply;

        $subject = "【{$__siteName}】{$p['name']} 通道测试邮件";
        $html = '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:20px;">'
              . '<h2 style="color:#a35c00;">' . htmlspecialchars($p['name']) . ' 发信通道测试</h2>'
              . '<p>这是一封来自 ' . htmlspecialchars($__siteName) . ' 的测试邮件。</p>'
              . '<p>如果您收到了这封邮件，说明该通道配置正确。</p>'
              . '<p style="color:#999;font-size:12px;">发送时间：' . date('Y-m-d H:i:s') . '</p>'
              . '</body></html>';
        $r = mail_send_via_provider($key, $p, $to, $subject, $html);
        if(!empty($r['success'])) {
            mail_bump_usage($key);
            $conf = conf_reload($DB);
            echo json_encode(['code' => 0, 'msg' => '测试邮件已通过 ' . $p['name'] . ' 发送至 ' . $to . '，请查收', 'data' => mail_provider_conf($key)]);
        } else {
            echo json_encode(['code' => 1, 'msg' => $r['error'] ?: '发送失败'], JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }

    // ---------- 域名验证检测 ----------
    if($__action === 'check_domain') {
        $key = isset($_POST['key']) ? (string)$_POST['key'] : '';
        if(!isset(mail_provider_defs()[$key])) { echo json_encode(['code' => 1, 'msg' => '未知的发信通道']); exit; }
        $p = mail_provider_conf($key);
        $apiKey = trim((string)($_POST['api_key'] ?? ''));
        if($apiKey === '' || $apiKey === $__pwdMask) $apiKey = $p['api_key'];
        $domain = strtolower(trim((string)($_POST['domain'] ?? '')));
        if($domain === '') $domain = $p['domain'];
        $r = mail_domain_check($key, $apiKey, $domain);
        reg_set_conf('mail_' . $key . '_domain', $domain);
        reg_set_conf('mail_' . $key . '_domain_ok', $r['ok'] ? '1' : '0');
        reg_set_conf('mail_' . $key . '_domain_checked', date('Y-m-d H:i:s'));
        $conf = conf_reload($DB);
        echo json_encode(['code' => $r['ok'] ? 0 : 1, 'ok' => $r['ok'], 'msg' => $r['msg'], 'data' => mail_provider_conf($key)]);
        exit;
    }

    // ---------- 保存 SMTP 兜底 ----------
    if($__action === 'save_smtp') {
        $smtpFields = ['smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_secure', 'smtp_from_email', 'smtp_from_name'];
        foreach($smtpFields as $key) {
            $val = isset($_POST[$key]) ? trim((string)$_POST[$key]) : '';
            if($key === 'smtp_pass' && $val === $__pwdMask) continue; // 占位符不写回，保留原密文
            if($key === 'smtp_pass' && $val !== '') $val = ct_encrypt($val);
            if(!reg_set_conf($key, $val)) { echo json_encode(['code' => 1, 'msg' => '配置保存失败，请重试！']); exit; }
        }
        $conf = conf_reload($DB);
        $configured = !empty($conf['smtp_host']) && !empty($conf['smtp_user']);
        echo json_encode(['code' => 0, 'msg' => 'SMTP 设置已保存', 'configured' => $configured]);
        exit;
    }

    // ---------- SMTP 发送测试 ----------
    if($__action === 'test_smtp') {
        $testTo = trim((string)($_POST['test_to'] ?? ''));
        if(!filter_var($testTo, FILTER_VALIDATE_EMAIL)) { echo json_encode(['code' => 1, 'msg' => '请输入有效的测试收件邮箱']); exit; }
        $pass = isset($_POST['smtp_pass']) ? (string)$_POST['smtp_pass'] : '';
        if($pass === $__pwdMask) $pass = isset($conf['smtp_pass']) ? ct_decrypt((string)$conf['smtp_pass']) : '';
        $cfg = [
            'smtp_host'   => trim((string)($_POST['smtp_host'] ?? '')),
            'smtp_port'   => trim((string)($_POST['smtp_port'] ?? '465')),
            'smtp_user'   => trim((string)($_POST['smtp_user'] ?? '')),
            'smtp_pass'   => $pass,
            'smtp_secure' => trim((string)($_POST['smtp_secure'] ?? 'ssl')),
        ];
        $fromEmail = trim((string)($_POST['smtp_from_email'] ?? ''));
        $fromName  = trim((string)($_POST['smtp_from_name'] ?? ''));
        if(empty($cfg['smtp_host']) || empty($cfg['smtp_user'])) {
            echo json_encode(['code' => 1, 'msg' => 'SMTP 主机和用户名不能为空']);
            exit;
        }
        $safeSiteName = str_replace(["\r", "\n", "%0a", "%0d"], '', $__siteName);
        $subject = "【{$safeSiteName}】SMTP 测试邮件";
        $body = '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:20px;">'
              . '<h2 style="color:#a35c00;">SMTP 配置测试成功</h2>'
              . '<p>这是一封来自 ' . htmlspecialchars($__siteName) . ' 的测试邮件。</p>'
              . '<p>如果您收到了这封邮件，说明 SMTP 邮箱配置正确。</p>'
              . '<p style="color:#999;font-size:12px;">发送时间：' . date('Y-m-d H:i:s') . '</p>'
              . '</body></html>';
        $r = mail_send_via_smtp($testTo, $subject, $body, array_merge($cfg, [
            'smtp_from_email' => $fromEmail,
            'smtp_from_name'  => $fromName,
        ]));
        if(!empty($r['success'])) {
            echo json_encode(['code' => 0, 'msg' => '测试邮件已发送至 ' . $testTo . '，请查收']);
        } else {
            echo json_encode(['code' => 1, 'msg' => '发送失败：' . ($r['error'] ?: '未知错误')]);
        }
        exit;
    }

    echo json_encode(['code' => 1, 'msg' => '未知操作']);
    exit;
}

// ========== 当前配置值 ==========
$conf = conf_reload($DB);
$regEnable          = !isset($conf['reg_enable']) || $conf['reg_enable'] == '1';
$regEmailVerify     = isset($conf['reg_email_verify']) && $conf['reg_email_verify'] == '1';
$uploadRequireLogin = isset($conf['upload_require_login']) && $conf['upload_require_login'] == '1';
$smtpHost           = isset($conf['smtp_host']) ? $conf['smtp_host'] : '';
$smtpPort           = isset($conf['smtp_port']) ? $conf['smtp_port'] : '465';
$smtpUser           = isset($conf['smtp_user']) ? $conf['smtp_user'] : '';
$smtpPass           = (!isset($conf['smtp_pass']) || $conf['smtp_pass'] === '') ? '' : '••••••••••••••••';
$smtpSecure         = isset($conf['smtp_secure']) ? $conf['smtp_secure'] : 'ssl';
$smtpFromEmail      = isset($conf['smtp_from_email']) ? $conf['smtp_from_email'] : '';
$smtpFromName       = isset($conf['smtp_from_name']) ? $conf['smtp_from_name'] : '';
$smtpConfigured     = !empty($smtpHost) && !empty($smtpUser);

$failover      = !isset($conf['mail_failover']) || (string)$conf['mail_failover'] === '1';
$skipExhausted = !isset($conf['mail_skip_exhausted']) || (string)$conf['mail_skip_exhausted'] === '1';
$mailReady     = is_mail_ready();

$providers = [];
foreach(array_keys(mail_provider_defs()) as $__k) {
    $providers[$__k] = mail_provider_conf($__k);
}
$chainCode   = mail_route_chain('code');
$chainNotice = mail_route_chain('notice');

$chainHtml = function(array $chain): string {
    $out = '';
    foreach($chain as $i => $k) {
        $ok = mail_channel_display_ready($k);
        $name = mail_channel_name($k);
        if($i > 0) $out .= icon('arrow-right');
        $out .= '<span class="hop' . ($ok ? '' : ' off') . '"><span class="dot' . ($ok ? '' : ' off') . '"></span>' . htmlspecialchars($name) . '</span>';
    }
    return $out;
};

$onCount = 0; $readyCount = 0; $quotaSum = 0;
foreach($providers as $p) {
    if($p['enabled']) {
        $onCount++;
        $quotaSum += (int)$p['quota'];
        if($p['api_key_set']) $readyCount++;
    }
}

$mailState = [
    'providers' => [],
    'smtpConfigured' => $smtpConfigured,
    'failover' => $failover,
    'skipExhausted' => $skipExhausted,
    'reg' => ['reg_enable' => $regEnable, 'reg_email_verify' => $regEmailVerify, 'upload_require_login' => $uploadRequireLogin],
    'chains' => ['code' => $chainCode, 'notice' => $chainNotice],
];
foreach($providers as $k => $p) {
    $mailState['providers'][$k] = [
        'name' => $p['name'],
        'enabled' => $p['enabled'],
        'keySet' => $p['api_key_set'],
        'used' => (int)$p['used'],
        'quota' => (int)$p['quota'],
        'domainOk' => $p['domain_ok'],
        'domain' => $p['domain'],
    ];
}
?>
<!DOCTYPE html>
<html lang="zh" data-theme="light">
<head>
<meta charset="utf-8">
<script>(function(){try{var t=localStorage.getItem('admin_theme')||'light';document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>注册与邮件 - <?php echo $lang->admin->title;?></title>
<link rel="stylesheet" href="../assets/css/ui3.css?v=20261222a">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css?v=20261215b">
<link rel="stylesheet" href="style/css/admin-page.css?v=20261222a">
</head>
<body>
<?php echo icon_sprite(); ?>
<main class="main">

  <div class="page-head">
    <div>
      <h2>注册与邮件设置</h2>
    </div>
  </div>

  <div class="reggrid">
    <!-- 注册与上传设置 -->
    <div class="card reg-card">
      <h3><?php echo icon('account-plus-outline'); ?> 用户注册与上传设置</h3>
      <div class="setrow">
        <div class="grow">
          <h4>开启用户注册</h4>
          <p>关闭后注册页显示「注册已关闭」</p>
        </div>
        <label class="switch"><input type="checkbox" id="regEnable" data-reg-key="reg_enable" <?php echo $regEnable ? 'checked' : ''; ?>><i></i></label>
      </div>
      <div class="setrow">
        <div class="grow">
          <h4>注册需邮箱验证</h4>
          <p>通过下方发信通道发送验证码<span id="emailVerifySuffix"<?php echo $mailReady ? ' style="display:none"' : ''; ?>>（尚无可用通道，开启将无法发送）</span><b id="emailVerifyWarn" style="color:var(--bad)<?php echo ($regEmailVerify && !$mailReady) ? '' : ';display:none'; ?>"> 无可用发信通道</b></p>
        </div>
        <label class="switch"><input type="checkbox" id="regEmailVerify" data-reg-key="reg_email_verify" <?php echo $regEmailVerify ? 'checked' : ''; ?>><i></i></label>
      </div>
      <div class="setrow">
        <div class="grow">
          <h4>上传需登录</h4>
          <p>关闭后访客按访问控制的访客分组上传</p>
        </div>
        <label class="switch"><input type="checkbox" id="uploadRequireLogin" data-reg-key="upload_require_login" <?php echo $uploadRequireLogin ? 'checked' : ''; ?>><i></i></label>
      </div>
    </div>

    <!-- 发信总览 -->
    <div class="card">
      <h3><?php echo icon('shield-check-outline'); ?> 发信总览</h3>
      <dl class="kv" style="grid-template-columns:118px 1fr;margin-top:12px">
        <dt>发信通道</dt><dd>CyberPersons / Resend / Sendflare + SMTP 兜底</dd>
        <dt>已启用</dt><dd id="sumEnabled"><?php echo $onCount;?> / 3 个 API 通道（已就绪 <?php echo $readyCount;?> 个）</dd>
        <dt>每日额度合计</dt><dd id="sumQuota"><b><?php echo $quotaSum;?> 封/天</b>（已启用通道）</dd>
        <dt>自动故障转移</dt><dd id="sumFailover"><?php echo $failover ? '<span class="tag ok">已开启</span>' : '<span class="tag bad">已关闭</span>';?></dd>
        <dt>SMTP 兜底</dt><dd id="sumSmtp"><?php echo $smtpConfigured ? '<span class="tag ok">已配置</span>' : '<span class="tag bad">未配置</span>';?></dd>
      </dl>
      <p class="small muted" style="margin:12px 0 0">三个通道可同时启用：验证码优先 Resend，系统通知走 CyberPersons，Sendflare 备用，全部失败才落 SMTP。</p>
    </div>
  </div>

  <!-- 发信通道标题 + 测试收件邮箱 -->
  <div class="toolbar" style="margin-top:22px">
    <div class="grow">
      <h3 style="margin:0;font-size:18px">发信通道</h3>
      <div class="small muted">每个通道单独保存启用状态、API Key、发件 / 回复邮箱与每日额度</div>
    </div>
    <div class="mail-test">
      <div class="field">
        <label class="fl">测试收件邮箱</label>
        <input id="mail-test-to" type="email" placeholder="test@example.com">
      </div>
    </div>
  </div>

  <!-- 三个 API 发信通道 -->
  <div class="mailgrid">
    <?php foreach($providers as $key => $p):
        $pct = $p['quota'] > 0 ? min(100, (int)round($p['used'] / $p['quota'] * 100)) : 0;
        $barCls = $pct >= 90 ? 'bad' : ($pct >= 70 ? 'warn' : '');
        if(!$p['enabled']) { $stCls = 'bad'; $stTxt = '已停用'; }
        elseif($p['api_key_set']) { $stCls = 'ok'; $stTxt = '已就绪'; }
        else { $stCls = 'warn'; $stTxt = '待填 API Key'; }
    ?>
    <div class="card prov-card<?php echo $p['enabled'] ? '' : ' off'; ?>" data-provider="<?php echo htmlspecialchars($key); ?>">
      <div class="prov-head">
        <div style="flex:1;min-width:0">
          <h3><?php echo icon('email-check-outline'); ?> <?php echo htmlspecialchars($p['name']); ?> <span class="tag blue"><?php echo htmlspecialchars($p['role']); ?></span></h3>
          <p class="small muted" style="margin:6px 0 0"><?php echo htmlspecialchars($p['desc']); ?> · <?php echo htmlspecialchars($p['mode']); ?></p>
        </div>
        <label class="switch"><input type="checkbox" class="prov-toggle" data-key="<?php echo htmlspecialchars($key); ?>" <?php echo $p['enabled'] ? 'checked' : ''; ?>><i></i></label>
      </div>
      <div class="quota-line"><span>今日已用 / 每日额度</span><b><span class="prov-used"><?php echo (int)$p['used'];?></span> / <span class="prov-quota"><?php echo (int)$p['quota'];?></span> 封</b></div>
      <div class="bar"><i class="prov-bar <?php echo $barCls;?>" style="width:<?php echo $pct;?>%"></i></div>
      <form class="prov-form" onsubmit="return saveProvider(this, '<?php echo htmlspecialchars($key); ?>')" style="margin-top:16px">
        <div class="field">
          <label class="fl">API Key</label>
          <input name="api_key" type="password" autocomplete="off" aria-label="<?php echo htmlspecialchars($p['name']); ?> API Key" placeholder="<?php echo $p['api_key_set'] ? '已保存，留空不修改' : '填入 ' . htmlspecialchars($p['name']) . ' API Key'; ?>">
          <div class="hint">只存后端加密保存，前端不回显明文</div>
        </div>
        <div class="field">
          <label class="fl">发件人邮箱</label>
          <input name="from" type="email" aria-label="<?php echo htmlspecialchars($p['name']); ?> 发件人邮箱" value="<?php echo htmlspecialchars($p['from']); ?>" placeholder="noreply@example.com">
        </div>
        <div class="field">
          <label class="fl">回复邮箱</label>
          <input name="reply" type="email" aria-label="<?php echo htmlspecialchars($p['name']); ?> 回复邮箱" value="<?php echo htmlspecialchars($p['reply']); ?>" placeholder="support@example.com">
        </div>
        <div class="field">
          <label class="fl">每日额度（封）</label>
          <input name="quota" type="number" min="0" aria-label="<?php echo htmlspecialchars($p['name']); ?> 每日额度" value="<?php echo (int)$p['quota']; ?>">
        </div>
        <div class="field">
          <label class="fl">发信域名</label>
          <input name="domain" type="text" aria-label="<?php echo htmlspecialchars($p['name']); ?> 发信域名" value="<?php echo htmlspecialchars($p['domain']); ?>" placeholder="mail.example.com">
        </div>
        <div class="setrow" style="padding:12px 0">
          <div class="grow">
            <h4 style="font-size:14px">域名验证</h4>
            <p><span class="mono prov-domain"><?php echo htmlspecialchars($p['domain'] !== '' ? $p['domain'] : '未填写发信域名'); ?></span> · <span class="tag <?php echo $p['domain_ok'] ? 'ok' : 'warn'; ?> prov-domain-tag"><?php echo $p['domain_ok'] ? '已验证' : '待验证'; ?></span></p>
            <p class="small muted">在服务商后台添加 SPF / DKIM / DMARC 记录后重新检测</p>
          </div>
          <button type="button" class="btn sm" onclick="checkDomain('<?php echo htmlspecialchars($key); ?>', this)"><?php echo icon('refresh'); ?>重新检测</button>
        </div>
        <div style="display:flex;gap:9px;flex-wrap:wrap;align-items:center;margin-top:14px">
          <span class="tag <?php echo $stCls; ?> prov-status"><?php echo $stTxt; ?></span>
          <span style="flex:1"></span>
          <button type="button" class="btn" onclick="testProvider('<?php echo htmlspecialchars($key); ?>', this)">发送测试</button>
          <button type="submit" class="btn primary">保存通道</button>
        </div>
      </form>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- 发送路由与故障转移 -->
  <div class="card" style="margin-bottom:16px">
    <h3><?php echo icon('swap-horizontal'); ?> 发送路由与故障转移</h3>
    <div class="route-row">
      <h4>验证码邮件 <span class="small muted">注册 / 找回密码，优先保额度</span></h4>
      <div class="chain" id="chainCode"><?php echo $chainHtml($chainCode); ?></div>
    </div>
    <div class="route-row">
      <h4>系统通知 <span class="small muted">套餐到期 / 审核结果 / 安全提醒</span></h4>
      <div class="chain" id="chainNotice"><?php echo $chainHtml($chainNotice); ?></div>
    </div>
    <div class="setrow">
      <div class="grow">
        <h4>自动故障转移</h4>
        <p>当前通道发送失败时自动改走链上下一个可用通道；关闭后只用链首通道，失败不重试</p>
      </div>
      <label class="switch"><input type="checkbox" id="routeFailover" <?php echo $failover ? 'checked' : ''; ?>><i></i></label>
    </div>
    <div class="setrow">
      <div class="grow">
        <h4>额度用尽自动跳过</h4>
        <p>通道当日额度用尽、未填 API Key 或已停用时，发送时自动跳过并顺延下一通道</p>
      </div>
      <label class="switch"><input type="checkbox" id="routeSkipExhausted" <?php echo $skipExhausted ? 'checked' : ''; ?>><i></i></label>
    </div>
  </div>

  <!-- SMTP 兜底 + 常见 SMTP 配置 -->
  <div class="reggrid smtp-reg">
    <div class="card smtp-card">
      <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <h3 style="flex:1;margin:0"><?php echo icon('email-edit-outline'); ?> SMTP 兜底通道</h3>
        <span id="smtpStatusBadge" class="tag <?php echo $smtpConfigured ? 'ok' : 'bad'; ?>">SMTP <?php echo $smtpConfigured ? '已配置' : '未配置'; ?></span>
      </div>
      <p class="small muted" style="margin:8px 0 0">三个 API 通道全部不可用时才走 SMTP 发送。</p>
      <form id="smtpConfigForm" style="margin-top:16px">
        <div class="formgrid">
          <div class="field">
            <label class="fl">服务器地址</label>
            <input type="text" name="smtp_host" value="<?php echo htmlspecialchars($smtpHost);?>" placeholder="如 smtp.qq.com">
          </div>
          <div class="field">
            <label class="fl">端口</label>
            <input type="text" name="smtp_port" value="<?php echo htmlspecialchars($smtpPort);?>" placeholder="465">
          </div>
          <div class="field">
            <label class="fl">加密方式</label>
            <select name="smtp_secure">
              <option value="ssl" <?php echo $smtpSecure==='ssl'?'selected':'';?>>SSL</option>
              <option value="tls" <?php echo $smtpSecure==='tls'?'selected':'';?>>TLS</option>
              <option value="" <?php echo $smtpSecure===''?'selected':'';?>>无</option>
            </select>
          </div>
          <div class="field">
            <label class="fl">用户名</label>
            <input type="text" name="smtp_user" value="<?php echo htmlspecialchars($smtpUser);?>" placeholder="如 user@qq.com">
          </div>
          <div class="field">
            <label class="fl">密码 / 授权码</label>
            <input type="password" name="smtp_pass" value="<?php echo htmlspecialchars($smtpPass);?>" placeholder="QQ邮箱需填授权码，非登录密码">
            <div class="hint">加密保存；占位值不写入。</div>
          </div>
          <div class="field">
            <label class="fl">发件人邮箱</label>
            <input type="email" name="smtp_from_email" value="<?php echo htmlspecialchars($smtpFromEmail);?>" placeholder="留空则使用 SMTP 用户名">
          </div>
          <div class="field">
            <label class="fl">发件人名称</label>
            <input type="text" name="smtp_from_name" value="<?php echo htmlspecialchars($smtpFromName);?>" placeholder="如 <?php echo htmlspecialchars(isset($conf['name'])?$conf['name']:'图床');?>">
          </div>
          <div class="field">
            <label class="fl">测试收件邮箱</label>
            <input type="email" name="test_to" id="smtpTestTo" placeholder="test@example.com">
          </div>
        </div>
        <div class="smtp-actions">
          <button type="button" class="btn" id="btnTestSmtp" onclick="testSmtp(this)">发送测试</button>
          <button type="button" class="btn primary" onclick="saveSmtp(this)">保存 SMTP</button>
        </div>
      </form>
    </div>

    <div class="card mail-card mail-common">
      <h3><?php echo icon('lightbulb-outline'); ?> 常见 SMTP 配置</h3>
      <div class="listcard">
        <table class="tbl">
          <colgroup>
            <col style="width:62%"><col style="width:38%">
          </colgroup>
          <thead>
            <tr>
              <th>服务商</th>
              <th>端口</th>
            </tr>
          </thead>
          <tbody>
            <tr><td data-l="服务商"><b>QQ 邮箱</b><span class="mono host">smtp.qq.com</span></td><td data-l="端口">465 SSL</td></tr>
            <tr><td data-l="服务商"><b>163 邮箱</b><span class="mono host">smtp.163.com</span></td><td data-l="端口">465 SSL</td></tr>
            <tr><td data-l="服务商"><b>Gmail</b><span class="mono host">smtp.gmail.com</span></td><td data-l="端口">465 SSL</td></tr>
            <tr><td data-l="服务商"><b>阿里云邮箱</b><span class="mono host">smtp.qiye.aliyun.com</span></td><td data-l="端口">465 SSL</td></tr>
            <tr><td data-l="服务商"><b>CyberPersons</b><span class="mono host">mail.cyberpersons.com</span></td><td data-l="端口">587 TLS</td></tr>
            <tr><td data-l="服务商"><b>Resend</b><span class="mono host">smtp.resend.com</span></td><td data-l="端口">465 SSL</td></tr>
          </tbody>
        </table>
      </div>
      <p class="small muted">SMTP 密码栏填写授权码而非登录密码；Resend 的 SMTP 用户名为 resend、密码填 API Key；Sendflare 仅支持 API，无 SMTP。测试邮件防头注入。</p>
    </div>
  </div>

</main>

<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js?v=20261215b"></script>
<script src="style/js/cmodal.js"></script>
<script>
var CSRF = '<?php echo csrf_token();?>';
var MAIL = <?php echo json_encode($mailState, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function toast(type, msg, timer){
    if(type === 'success'){
        Swal.fire({title:msg, icon:'success', timer: timer || 1500, showConfirmButton:false});
    } else if(type === 'error'){
        Swal.fire('错误', msg, 'error');
    } else if(type === 'warning'){
        Swal.fire('提示', msg, 'warning');
    } else {
        Swal.fire('提示', msg, 'info');
    }
}

function escHtml(s){
    return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){
        return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
}

function confirmBox(title, html, confirmText, danger){
    return Swal.fire({
        title: title,
        html: html,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: confirmText || '确认',
        cancelButtonText: '取消',
        confirmButtonColor: danger ? '#d92d20' : '#f0a202',
        cancelButtonColor: '#94a3b8',
        reverseButtons: true
    }).then(function(r){ return !!(r && r.isConfirmed); });
}

function postAction(action, data){
    var fd = new FormData();
    fd.append('action', action);
    Object.keys(data || {}).forEach(function(k){ fd.append(k, data[k]); });
    return fetch('regconfig.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': CSRF },
        body: fd
    }).then(function(res){ return res.json(); });
}

/* ---------- 状态渲染 ---------- */
function mailChannelReady(k){
    if(k === 'smtp') return !!MAIL.smtpConfigured;
    var p = MAIL.providers[k];
    if(!p) return false;
    return !!(p.enabled && p.keySet && (p.quota <= 0 || p.used < p.quota));
}
function mailReady(){
    if(MAIL.smtpConfigured) return true;
    return Object.keys(MAIL.providers).some(function(k){ return mailChannelReady(k); });
}
var ARROW_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>';

function renderChains(){
    ['code','notice'].forEach(function(t){
        var el = document.getElementById(t === 'code' ? 'chainCode' : 'chainNotice');
        if(!el) return;
        el.innerHTML = (MAIL.chains[t] || []).map(function(k, i){
            var ok = mailChannelReady(k);
            var name = k === 'smtp' ? 'SMTP 兜底' : ((MAIL.providers[k] && MAIL.providers[k].name) || k);
            return (i ? ARROW_SVG : '') + '<span class="hop' + (ok ? '' : ' off') + '"><span class="dot' + (ok ? '' : ' off') + '"></span>' + escHtml(name) + '</span>';
        }).join('');
    });
}

function renderSummary(){
    var onCount = 0, readyCount = 0, quotaSum = 0;
    Object.keys(MAIL.providers).forEach(function(k){
        var p = MAIL.providers[k];
        if(p.enabled){ onCount++; quotaSum += (p.quota || 0); if(p.keySet) readyCount++; }
    });
    var en = document.getElementById('sumEnabled');
    if(en) en.textContent = onCount + ' / 3 个 API 通道（已就绪 ' + readyCount + ' 个）';
    var qu = document.getElementById('sumQuota');
    if(qu) qu.innerHTML = '<b>' + quotaSum + ' 封/天</b>（已启用通道）';
    var fo = document.getElementById('sumFailover');
    if(fo) fo.innerHTML = MAIL.failover ? '<span class="tag ok">已开启</span>' : '<span class="tag bad">已关闭</span>';
    var sm = document.getElementById('sumSmtp');
    if(sm) sm.innerHTML = MAIL.smtpConfigured ? '<span class="tag ok">已配置</span>' : '<span class="tag bad">未配置</span>';

    var badge = document.getElementById('smtpStatusBadge');
    if(badge){
        badge.className = 'tag ' + (MAIL.smtpConfigured ? 'ok' : 'bad');
        badge.textContent = 'SMTP ' + (MAIL.smtpConfigured ? '已配置' : '未配置');
    }
    var suffix = document.getElementById('emailVerifySuffix');
    if(suffix) suffix.style.display = mailReady() ? 'none' : '';
    var warn = document.getElementById('emailVerifyWarn');
    if(warn) warn.style.display = (MAIL.reg.reg_email_verify && !mailReady()) ? '' : 'none';
}

function renderProvider(key){
    var p = MAIL.providers[key];
    if(!p) return;
    var card = document.querySelector('.prov-card[data-provider="' + key + '"]');
    if(!card) return;
    card.classList.toggle('off', !p.enabled);
    var sw = card.querySelector('.prov-toggle');
    if(sw) sw.checked = !!p.enabled;
    var used = card.querySelector('.prov-used'); if(used) used.textContent = p.used;
    var quota = card.querySelector('.prov-quota'); if(quota) quota.textContent = p.quota;
    var pct = p.quota > 0 ? Math.min(100, Math.round(p.used / p.quota * 100)) : 0;
    var bar = card.querySelector('.prov-bar');
    if(bar){ bar.style.width = pct + '%'; bar.className = 'prov-bar ' + (pct >= 90 ? 'bad' : (pct >= 70 ? 'warn' : '')); }
    var st = card.querySelector('.prov-status');
    if(st){
        if(!p.enabled){ st.className = 'tag bad prov-status'; st.textContent = '已停用'; }
        else if(p.keySet){ st.className = 'tag ok prov-status'; st.textContent = '已就绪'; }
        else { st.className = 'tag warn prov-status'; st.textContent = '待填 API Key'; }
    }
    var keyInput = card.querySelector('input[name="api_key"]');
    if(keyInput){
        keyInput.value = '';
        keyInput.placeholder = p.keySet ? '已保存，留空不修改' : ('填入 ' + p.name + ' API Key');
    }
    var dom = card.querySelector('.prov-domain');
    if(dom) dom.textContent = p.domain ? p.domain : '未填写发信域名';
    var domTag = card.querySelector('.prov-domain-tag');
    if(domTag){
        domTag.className = 'tag ' + (p.domainOk ? 'ok' : 'warn') + ' prov-domain-tag';
        domTag.textContent = p.domainOk ? '已验证' : '待验证';
    }
}

function renderAll(){
    Object.keys(MAIL.providers).forEach(renderProvider);
    renderSummary();
    renderChains();
}

function syncProviderFromResp(resp){
    if(resp && resp.data){
        var k = resp.data.key;
        MAIL.providers[k] = {
            name: resp.data.name,
            enabled: !!resp.data.enabled,
            keySet: !!resp.data.api_key_set,
            used: parseInt(resp.data.used, 10) || 0,
            quota: parseInt(resp.data.quota, 10) || 0,
            domainOk: !!resp.data.domain_ok,
            domain: resp.data.domain || ''
        };
        renderProvider(k);
    }
    renderAll();
}

/* ---------- 注册开关 ---------- */
document.querySelectorAll('[data-reg-key]').forEach(function(sw){
    sw.addEventListener('change', function(){
        var key = sw.getAttribute('data-reg-key');
        var on = sw.checked;
        var labels = {
            reg_enable: '开启用户注册',
            reg_email_verify: '注册需邮箱验证',
            upload_require_login: '上传需登录'
        };
        var desc = {
            reg_enable: on ? '关闭后注册页显示「注册已关闭」' : '关闭后新用户无法自助注册。',
            reg_email_verify: on ? '请确保至少一个发信通道已就绪，否则用户收不到验证码。' : '关闭后注册不再校验邮箱，存在批量注册风险。',
            upload_require_login: on ? '未登录访客不能上传，上传只在用户中心进行。' : '关闭后访客按访问控制的访客分组上传。'
        }[key];
        confirmBox((on ? '开启' : '关闭') + '「' + labels[key] + '」',
            '确定' + (on ? '开启' : '关闭') + '<b>' + escHtml(labels[key]) + '</b> 吗？' + escHtml(desc),
            on ? '确认开启' : '确认关闭', !on
        ).then(function(ok){
            if(!ok){ sw.checked = !on; return; }
            postAction('toggle_reg', { key: key, value: on ? 1 : 0 }).then(function(res){
                if(res.code === 0){
                    MAIL.reg[key] = on;
                    renderSummary();
                    toast('success', res.msg || '设置已保存');
                } else {
                    sw.checked = !on;
                    toast('error', res.msg || '保存失败');
                }
            }).catch(function(){ sw.checked = !on; toast('error', '网络错误，请重试'); });
        });
    });
});

/* ---------- 通道启停 ---------- */
document.querySelectorAll('.prov-toggle').forEach(function(sw){
    sw.addEventListener('change', function(){
        var key = sw.getAttribute('data-key');
        var p = MAIL.providers[key];
        var on = sw.checked;
        var html = on
            ? '确定启用 <b>' + escHtml(p.name) + '</b> 吗？' + (p.keySet ? '启用后即参与发送路由。' : '该通道尚未填 API Key，启用后仍需填 Key 才会真正发送。')
            : '确定停用 <b>' + escHtml(p.name) + '</b> 吗？停用后发送路由将跳过此通道，顺延下一个可用通道。';
        confirmBox((on ? '启用 ' : '停用 ') + p.name + ' 通道', html, on ? '确认启用' : '确认停用', !on).then(function(ok){
            if(!ok){ sw.checked = !on; return; }
            postAction('toggle_provider', { key: key, value: on ? 1 : 0 }).then(function(res){
                if(res.code === 0){
                    if(res.data) MAIL.providers[key].enabled = !!res.data.enabled;
                    else MAIL.providers[key].enabled = on;
                    syncProviderFromResp(res);
                    toast('success', res.msg || '已保存');
                } else {
                    sw.checked = !on;
                    toast('error', res.msg || '保存失败');
                }
            }).catch(function(){ sw.checked = !on; toast('error', '网络错误，请重试'); });
        });
    });
});

/* ---------- 保存通道 ---------- */
function saveProvider(form, key){
    var p = MAIL.providers[key];
    var fd = new FormData(form);
    var payload = {
        key: key,
        api_key: (fd.get('api_key') || '').trim(),
        from: (fd.get('from') || '').trim(),
        reply: (fd.get('reply') || '').trim(),
        quota: (fd.get('quota') || '0').trim(),
        domain: (fd.get('domain') || '').trim()
    };
    confirmBox('确认保存 ' + p.name + ' 通道',
        '确定保存 <b>' + escHtml(p.name) + '</b> 的发信配置吗？保存后该通道将按新配置参与发送路由。',
        '确认保存', false
    ).then(function(ok){
        if(!ok) return;
        postAction('save_provider', payload).then(function(res){
            if(res.code === 0){
                syncProviderFromResp(res);
                toast('success', res.msg || '已保存');
            } else {
                toast('error', res.msg || '保存失败');
            }
        }).catch(function(){ toast('error', '网络错误，请重试'); });
    });
    return false;
}

/* ---------- 通道发送测试 ---------- */
function testProvider(key, btn){
    var p = MAIL.providers[key];
    var toEl = document.getElementById('mail-test-to');
    var to = toEl ? toEl.value.trim() : '';
    if(!to){ toast('warning', '请先填写上方测试收件邮箱'); if(toEl) toEl.focus(); return; }
    if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(to)){ toast('warning', '测试收件邮箱格式不正确'); return; }
    var card = document.querySelector('.prov-card[data-provider="' + key + '"]');
    var getVal = function(n){ var el = card ? card.querySelector('[name="' + n + '"]') : null; return el ? el.value.trim() : ''; };
    confirmBox('发送测试邮件',
        '确定通过 <b>' + escHtml(p.name) + '</b> 通道向 <b>' + escHtml(to) + '</b> 发送一封测试邮件吗？' + (p.keySet || getVal('api_key') ? '' : '该通道尚未填 API Key，发送将失败。'),
        '确认发送', false
    ).then(function(ok){
        if(!ok) return;
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '发送中…';
        postAction('test_provider', {
            key: key, test_to: to,
            api_key: getVal('api_key'),
            from: getVal('from'),
            reply: getVal('reply')
        }).then(function(res){
            if(res.code === 0){
                syncProviderFromResp(res);
                toast('success', res.msg || '测试邮件已发送', 4000);
            } else {
                toast('error', res.msg || '发送失败');
            }
        }).catch(function(){ toast('error', '网络错误，请重试'); })
        .finally(function(){ btn.disabled = false; btn.innerHTML = orig; });
    });
}

/* ---------- 域名重新检测 ---------- */
function checkDomain(key, btn){
    var p = MAIL.providers[key];
    var card = document.querySelector('.prov-card[data-provider="' + key + '"]');
    var getVal = function(n){ var el = card ? card.querySelector('[name="' + n + '"]') : null; return el ? el.value.trim() : ''; };
    var domain = getVal('domain') || p.domain || '';
    confirmBox('重新检测域名验证',
        '确定重新检测 <b>' + escHtml(domain || '（未填写域名）') + '</b> 在 ' + escHtml(p.name) + ' 的验证状态吗？',
        '确认检测', false
    ).then(function(ok){
        if(!ok) return;
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '检测中…';
        postAction('check_domain', { key: key, domain: domain, api_key: getVal('api_key') }).then(function(res){
            if(res.data) syncProviderFromResp(res);
            toast(res.code === 0 ? 'success' : 'warning', res.msg || (res.ok ? '域名已验证' : '域名尚未验证'), 4000);
        }).catch(function(){ toast('error', '网络错误，请重试'); })
        .finally(function(){ btn.disabled = false; btn.innerHTML = orig; });
    });
}

/* ---------- 路由开关 ---------- */
function bindRouteSwitch(id, key, label){
    var sw = document.getElementById(id);
    if(!sw) return;
    sw.addEventListener('change', function(){
        var on = sw.checked;
        var desc = key === 'failover'
            ? (on ? '通道发送失败时将自动改走下一个可用通道。' : '关闭后每封邮件只尝试链首通道，失败即报错，不再顺延。')
            : (on ? '额度用尽或未就绪的通道将被自动跳过。' : '关闭后额度用尽的通道仍会被尝试发送，可能直接失败。');
        confirmBox((on ? '开启' : '关闭') + '「' + label + '」',
            '确定' + (on ? '开启' : '关闭') + '<b>' + escHtml(label) + '</b> 吗？' + escHtml(desc),
            on ? '确认开启' : '确认关闭', !on
        ).then(function(ok){
            if(!ok){ sw.checked = !on; return; }
            postAction('save_route', { key: key, value: on ? 1 : 0 }).then(function(res){
                if(res.code === 0){
                    if(key === 'failover') MAIL.failover = on; else MAIL.skipExhausted = on;
                    renderSummary();
                    toast('success', res.msg || '已保存');
                } else {
                    sw.checked = !on;
                    toast('error', res.msg || '保存失败');
                }
            }).catch(function(){ sw.checked = !on; toast('error', '网络错误，请重试'); });
        });
    });
}
bindRouteSwitch('routeFailover', 'failover', '自动故障转移');
bindRouteSwitch('routeSkipExhausted', 'skip_exhausted', '额度用尽自动跳过');

/* ---------- 保存 SMTP ---------- */
function saveSmtp(btn){
    confirmBox('确认保存 SMTP 设置', '确定保存 SMTP 兜底通道配置吗？三个 API 通道全部不可用时，系统邮件将按此配置发送。', '确认保存', false).then(function(ok){
        if(!ok) return;
        var form = document.getElementById('smtpConfigForm');
        var fd = new FormData(form);
        var data = {};
        fd.forEach(function(v, k){ data[k] = v; });
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '保存中…';
        postAction('save_smtp', data).then(function(res){
            if(res.code === 0){
                MAIL.smtpConfigured = !!res.configured;
                renderSummary();
                renderChains();
                var pass = form.querySelector('input[name="smtp_pass"]');
                if(pass && pass.value.trim() !== ''){ pass.value = '••••••••••••••••'; }
                toast('success', res.msg || 'SMTP 设置已保存', 3000);
            } else {
                toast('error', res.msg || '保存失败');
            }
        }).catch(function(){ toast('error', '网络错误，请重试'); })
        .finally(function(){ btn.disabled = false; btn.innerHTML = orig; });
    });
}

/* ---------- SMTP 发送测试 ---------- */
function testSmtp(btn){
    var form = document.getElementById('smtpConfigForm');
    var toEl = document.getElementById('smtpTestTo');
    var to = toEl ? toEl.value.trim() : '';
    if(!to){ toast('warning', '请填写测试收件邮箱'); if(toEl) toEl.focus(); return; }
    if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(to)){ toast('warning', '测试收件邮箱格式不正确'); return; }
    var fd = new FormData(form);
    var data = {};
    fd.forEach(function(v, k){ data[k] = v; });
    data.test_to = to;
    confirmBox('发送测试邮件', '确定使用当前表单的 SMTP 配置向 <b>' + escHtml(to) + '</b> 发送一封测试邮件吗？', '确认发送', false).then(function(ok){
        if(!ok) return;
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '发送中…';
        postAction('test_smtp', data).then(function(res){
            toast(res.code === 0 ? 'success' : 'error', res.msg || (res.code === 0 ? '测试邮件已发送' : '发送失败'), res.code === 0 ? 4000 : 6000);
        }).catch(function(){ toast('error', '网络错误，请重试'); })
        .finally(function(){ btn.disabled = false; btn.innerHTML = orig; });
    });
}
</script>
</body>
</html>
