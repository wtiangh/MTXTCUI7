<?php
/**
 * @file inc/core/remote_update.php
 * @description 远程更新客户端：安装密钥管理、心跳上报、更新检测（对接 MTYCGX 更新管理系统）
 * @author AI
 * @version 1.6.3
 * @date 2026-11-19
 */
declare(strict_types=1);

// 远程更新服务地址（不带末尾斜杠）
if (!defined('REMOTE_UPDATE_BASE')) {
    define('REMOTE_UPDATE_BASE', 'https://wtgh.dpdns.org');
}

// 心跳上报间隔（秒），1 小时
if (!defined('REMOTE_HEARTBEAT_INTERVAL')) {
    define('REMOTE_HEARTBEAT_INTERVAL', 3600);
}

/**
 * 生成 32 位大写字母 + 数字的安装密钥
 *
 * 密钥是实例的唯一身份标识，生成后永久固定：任何升级、重装、配置重置都不得重新生成，
 * 否则远端会把它当作全新安装，历史记录与授权状态全部失效。
 */
function remote_generate_install_key(): string
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $key = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < 32; $i++) {
        $key .= $chars[random_int(0, $max)];
    }
    return $key;
}

/**
 * 获取安装密钥，不存在则生成并持久化到 eecms_config
 *
 * 不变性保证（三层）：
 *   1) 先读后写，已有非空值一律原样返回，绝不覆盖；
 *   2) 写入使用 ON DUPLICATE KEY UPDATE + IF(main='' OR NULL) 条件，并发请求下只有首个
 *      请求的值生效，其余请求读到的一定是同一个值；
 *   3) 写入后回读数据库，以库中实际值为准，避免返回与库中不一致的临时值。
 *
 * 因此「首次安装生成」与「后续升级读取」拿到的是同一个密钥。
 */
function remote_get_install_key($DB): string
{
    $row = $DB->get_row_prepared("SELECT `main` FROM eecms_config WHERE `name` = ?", 's', ['install_key']);
    if ($row && !empty($row['main'])) {
        return (string)$row['main'];
    }

    $key = remote_generate_install_key();
    // 原子写入：并发请求下只保留先写入的值
    $DB->query_prepared(
        "INSERT INTO eecms_config (`name`, `main`) VALUES ('install_key', ?)
         ON DUPLICATE KEY UPDATE `main` = IF(`main` = '' OR `main` IS NULL, VALUES(`main`), `main`)",
        's',
        [$key]
    );
    $row = $DB->get_row_prepared("SELECT `main` FROM eecms_config WHERE `name` = ?", 's', ['install_key']);
    return ($row && !empty($row['main'])) ? (string)$row['main'] : $key;
}

/**
 * 读取或写入单个配置项
 */
function remote_conf_get($DB, string $name): string
{
    $row = $DB->get_row_prepared("SELECT `main` FROM eecms_config WHERE `name` = ?", 's', [$name]);
    return ($row && isset($row['main'])) ? (string)$row['main'] : '';
}

function remote_conf_set($DB, string $name, string $value): void
{
    $DB->query_prepared(
        "INSERT INTO eecms_config (`name`, `main`) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE `main` = VALUES(`main`)",
        'ss',
        [$name, $value]
    );
}

/**
 * 归一化站点域名：去掉协议、端口、路径，保留主机名
 */
function remote_site_domain(): string
{
    $host = '';
    if (!empty($_SERVER['HTTP_HOST'])) {
        $host = (string)$_SERVER['HTTP_HOST'];
    } elseif (!empty($_SERVER['SERVER_NAME'])) {
        $host = (string)$_SERVER['SERVER_NAME'];
    }
    $host = preg_replace('#^[a-z]+://#i', '', $host);
    $host = preg_replace('#[:/?\#].*$#', '', (string)$host);
    return strtolower(trim((string)$host));
}

/**
 * 发起 HTTP 请求（优先 cURL，回退 file_get_contents）
 *
 * @return array{code:int, body:string}
 */
function remote_http(string $url, string $method = 'GET', ?string $body = null, int $timeout = 8): array
{
    // 主机未安装系统 CA 时 cURL 会因无法验证链而失败，优先使用项目内置根证书
    $caFile = __DIR__ . '/cacert.pem';
    $hasCa = is_file($caFile);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_SSL_VERIFYPEER => $hasCa,
            CURLOPT_SSL_VERIFYHOST => $hasCa ? 2 : 0,
            CURLOPT_USERAGENT      => 'MTXTCUI3-Remote/' . (defined('APP_VERSION') ? APP_VERSION : '1.0.0'),
        ];
        if ($hasCa) {
            $opts[CURLOPT_CAINFO] = $caFile;
        }
        curl_setopt_array($ch, $opts);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80500) {
            @curl_close($ch);
        }
        if ($raw === false) {
            return ['code' => 0, 'body' => ''];
        }
        return ['code' => $code, 'body' => (string)$raw];
    }

    $ctx = stream_context_create(['http' => [
        'method'        => $method,
        'header'        => $method === 'POST' ? "Content-Type: application/json\r\n" : '',
        'content'       => $body ?? '',
        'timeout'       => $timeout,
        'ignore_errors' => true,
    ], 'ssl' => [
        'verify_peer'      => $hasCa,
        'verify_peer_name' => $hasCa,
        'cafile'           => $hasCa ? $caFile : '',
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $code = 0;
    $headers = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?: [])
        : [];
    foreach ($headers as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string)$line, $m)) {
            $code = (int)$m[1];
            break;
        }
    }
    return ['code' => $code, 'body' => $raw === false ? '' : (string)$raw];
}

/**
 * 上报心跳（安装上报 / 周期心跳）
 *
 * 触发时机：
 *   - 周期上报：距上次成功上报满 REMOTE_HEARTBEAT_INTERVAL（1 小时）才真正发请求
 *   - 强制上报：$force=true，用于升级/回滚完成后立即同步最新版本，跳过间隔判断
 *
 * 失败静默返回 false，不影响站点业务；下次心跳自动重试。
 *
 * @param bool $force 是否跳过间隔限制
 * @return array{ok:bool, is_new?:bool, total?:int, active_24h?:int, msg?:string}
 */
function remote_report_heartbeat($DB, bool $force = false): array
{
    $now = time();
    $lastReport = (int)remote_conf_get($DB, 'remote_last_report');
    if (!$force && $lastReport > 0 && ($now - $lastReport) < REMOTE_HEARTBEAT_INTERVAL) {
        $remain = REMOTE_HEARTBEAT_INTERVAL - ($now - $lastReport);
        return ['ok' => false, 'msg' => '距离上次上报不足 ' . ceil($remain / 60) . ' 分钟，跳过'];
    }

    $installKey = remote_get_install_key($DB);
    $domain     = remote_site_domain();
    if ($domain === '') {
        return ['ok' => false, 'msg' => '无法识别站点域名'];
    }

    // 安装时间与安装版本：仅在首次上报时写入配置，之后固定不变
    $installedAt = remote_conf_get($DB, 'remote_installed_at');
    if ($installedAt === '') {
        $installedAt = date('Y-m-d H:i:s');
        remote_conf_set($DB, 'remote_installed_at', $installedAt);
    }
    $installVersion = remote_conf_get($DB, 'remote_install_version');
    if ($installVersion === '') {
        $installVersion = defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0';
        remote_conf_set($DB, 'remote_install_version', $installVersion);
    }

    $currentVersion = defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0';
    $updatedAt = remote_conf_get($DB, 'remote_updated_at');

    $payload = [
        'install_key'     => $installKey,
        'domain'          => $domain,
        'install_version' => $installVersion,
        'installed_at'    => $installedAt,
        'last_seen'       => date('Y-m-d H:i:s', $now),
        'current_version' => $currentVersion,
        'updated_at'      => $updatedAt !== '' ? $updatedAt : null,
    ];

    $resp = remote_http(
        REMOTE_UPDATE_BASE . '/api/report.php',
        'POST',
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    $res = json_decode($resp['body'], true);
    if (!is_array($res) || !isset($res['code']) || (int)$res['code'] !== 0) {
        return ['ok' => false, 'msg' => is_array($res) && isset($res['msg']) ? (string)$res['msg'] : '上报请求失败'];
    }

    // 上报成功只记录时间戳，避免失败也把上报窗口耗掉
    remote_conf_set($DB, 'remote_last_report', (string)$now);

    return [
        'ok'         => true,
        'is_new'     => !empty($res['data']['is_new']),
        'total'      => isset($res['data']['total']) ? (int)$res['data']['total'] : 0,
        'active_24h' => isset($res['data']['active_24h']) ? (int)$res['data']['active_24h'] : 0,
        'msg'        => isset($res['msg']) ? (string)$res['msg'] : 'ok',
    ];
}

/**
 * 检查更新：先走带 install_key 的动态接口（支持远端按实例暂停），失败回退 version.json
 *
 * @return array{ok:bool, data?:array, error?:string, via?:string}
 */
function remote_check_update($DB, ?string $currentVersion = null, int $timeout = 10): array
{
    $currentVersion = $currentVersion ?: (defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0');
    $installKey = remote_get_install_key($DB);

    // 主通道：动态接口，可被远端按 install_key 单独暂停
    $url = REMOTE_UPDATE_BASE . '/api/check_update.php'
         . '?install_key=' . rawurlencode($installKey)
         . '&current_version=' . rawurlencode($currentVersion);
    $resp = remote_http($url, 'GET', null, $timeout);
    $data = json_decode($resp['body'], true);
    if (is_array($data) && !empty($data['latest_version'])) {
        return ['ok' => true, 'data' => $data, 'via' => 'check_update'];
    }

    // 回退通道：静态 version.json，主站接口异常时仍可检测
    $resp = remote_http(REMOTE_UPDATE_BASE . '/version.json', 'GET', null, $timeout);
    $data = json_decode($resp['body'], true);
    if (is_array($data) && !empty($data['latest_version'])) {
        return ['ok' => true, 'data' => $data, 'via' => 'version.json'];
    }

    return ['ok' => false, 'error' => '远程更新服务不可达或返回数据异常'];
}

/**
 * 拉取版本日志
 *
 * @return array<int, array{version:string, date:string, items:array}>
 */
function remote_fetch_changelog(int $timeout = 8): array
{
    $resp = remote_http(REMOTE_UPDATE_BASE . '/api/api.php', 'GET', null, $timeout);
    $res = json_decode($resp['body'], true);
    if (!is_array($res) || !isset($res['code']) || (int)$res['code'] !== 0) {
        return [];
    }
    return is_array($res['data'] ?? null) ? $res['data'] : [];
}

/**
 * 记录升级时间，供心跳上报的 updated_at 使用
 */
function remote_mark_updated($DB, string $newVersion): void
{
    remote_conf_set($DB, 'remote_updated_at', date('Y-m-d H:i:s'));
    remote_conf_set($DB, 'remote_current_version', $newVersion);
}
