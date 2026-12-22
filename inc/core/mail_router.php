<?php
/**
 * @file mail_router.php
 * @description 多通道发信路由：CyberPersons / Resend / Sendflare 三个 API 通道 + SMTP 兜底
 *              支持验证码 / 系统通知两条路由链、自动故障转移、每日额度统计与跳过、域名验证检测
 * @author AI
 * @version 1.0.0
 * @date 2026-12-22
 */
declare(strict_types=1);

if(!defined('IN_CRONLITE'))exit();

/**
 * 三个 API 发信通道的固定定义（名称 / 角色 / 说明 / 模式 / 接口地址 / 默认每日额度）
 * 接口地址来自各服务商官方文档：
 *  - CyberPersons: https://cyberpanel.net/KnowledgeBase/sending-email-rest-api/
 *  - Resend:       https://resend.com/docs/api-reference/introduction
 *  - Sendflare:    https://docs.sendflare.com/docs/api/integration/
 */
function mail_provider_defs(): array {
    return [
        'cyberpersons' => [
            'name'    => 'CyberPersons',
            'role'    => '主通道',
            'desc'    => '系统通知默认走此通道，免费额度最高',
            'mode'    => 'API / SMTP',
            'api'     => 'https://platform.cyberpersons.com/email/v1/send',
            'stats'   => 'https://platform.cyberpersons.com/email/v1/account/stats',
            'quota'   => 500,
        ],
        'resend' => [
            'name'    => 'Resend',
            'role'    => '验证码优先',
            'desc'    => '注册 / 找回验证码优先走此通道',
            'mode'    => 'API / SMTP',
            'api'     => 'https://api.resend.com/emails',
            'domains' => 'https://api.resend.com/domains',
            'quota'   => 100,
        ],
        'sendflare' => [
            'name'    => 'Sendflare',
            'role'    => '备用通道',
            'desc'    => '主通道失败或额度用尽时自动接管',
            'mode'    => '仅 API',
            'api'     => 'https://api.sendflare.com/v1/send',
            'quota'   => 100,
        ],
    ];
}

/**
 * 读取某个通道的完整配置（API Key 已解密，仅后端使用，不回显到前端）
 */
function mail_provider_conf(string $key): array {
    global $conf;
    $defs = mail_provider_defs();
    if(!isset($defs[$key])) return [];
    $d = $defs[$key];
    $enabled = !isset($conf['mail_'.$key.'_enable']) || (string)$conf['mail_'.$key.'_enable'] === '1';
    $keyRaw  = isset($conf['mail_'.$key.'_key']) ? (string)$conf['mail_'.$key.'_key'] : '';
    $keyPlain = $keyRaw !== '' ? (string)ct_decrypt($keyRaw) : '';
    $quota = isset($conf['mail_'.$key.'_quota']) && $conf['mail_'.$key.'_quota'] !== ''
        ? (int)$conf['mail_'.$key.'_quota'] : (int)$d['quota'];
    return [
        'key'            => $key,
        'name'           => $d['name'],
        'role'           => $d['role'],
        'desc'           => $d['desc'],
        'mode'           => $d['mode'],
        'enabled'        => $enabled,
        'api_key'        => $keyPlain,
        'api_key_set'    => $keyPlain !== '',
        'from'           => isset($conf['mail_'.$key.'_from']) ? (string)$conf['mail_'.$key.'_from'] : '',
        'reply'          => isset($conf['mail_'.$key.'_reply']) ? (string)$conf['mail_'.$key.'_reply'] : '',
        'quota'          => max(0, $quota),
        'domain'         => isset($conf['mail_'.$key.'_domain']) ? (string)$conf['mail_'.$key.'_domain'] : '',
        'domain_ok'      => isset($conf['mail_'.$key.'_domain_ok']) && (string)$conf['mail_'.$key.'_domain_ok'] === '1',
        'domain_checked' => isset($conf['mail_'.$key.'_domain_checked']) ? (string)$conf['mail_'.$key.'_domain_checked'] : '',
        'used'           => mail_usage_today($key),
    ];
}

/**
 * 读取某通道今日已发送数量（按自然日自动归零）
 */
function mail_usage_today(string $key): int {
    global $conf;
    $raw = isset($conf['mail_usage_'.$key]) ? (string)$conf['mail_usage_'.$key] : '';
    if($raw === '') return 0;
    $parts = explode('|', $raw, 2);
    if(count($parts) !== 2) return 0;
    if($parts[0] !== date('Y-m-d')) return 0;
    return max(0, (int)$parts[1]);
}

/**
 * 今日发送成功后计数 +1
 */
function mail_bump_usage(string $key): void {
    global $DB, $conf;
    $today = date('Y-m-d');
    $count = mail_usage_today($key) + 1;
    $val = $today . '|' . $count;
    if(is_object($DB)) {
        $DB->query_prepared(
            "INSERT INTO eecms_config SET `name`=?, `main`=? ON DUPLICATE KEY UPDATE `main`=?",
            'sss',
            ['mail_usage_'.$key, $val, $val]
        );
    }
    $conf['mail_usage_'.$key] = $val;
}

/**
 * 通道是否可参与发送：已启用 + 已填 API Key + 未超出每日额度（quota=0 表示不限）
 */
function mail_channel_ready(string $key): bool {
    $p = mail_provider_conf($key);
    if(empty($p) || empty($p['enabled']) || empty($p['api_key_set'])) return false;
    if($p['quota'] > 0 && $p['used'] >= $p['quota']) return false;
    return true;
}

/**
 * 是否存在任一可用发信通道（含 SMTP 兜底）
 */
function is_mail_ready(): bool {
    global $conf;
    if(!empty($conf['smtp_host']) && !empty($conf['smtp_user'])) return true;
    foreach(array_keys(mail_provider_defs()) as $k) {
        if(mail_channel_ready($k)) return true;
    }
    return false;
}

/**
 * 路由链（验证码 / 系统通知），末尾固定 SMTP 兜底
 */
function mail_route_chain(string $type = 'notice'): array {
    global $conf;
    $defaults = [
        'code'   => 'resend,cyberpersons,sendflare,smtp',
        'notice' => 'cyberpersons,sendflare,resend,smtp',
    ];
    $raw = isset($conf['mail_route_'.$type]) && $conf['mail_route_'.$type] !== ''
        ? (string)$conf['mail_route_'.$type] : ($defaults[$type] ?? $defaults['notice']);
    $valid = array_merge(array_keys(mail_provider_defs()), ['smtp']);
    $chain = [];
    foreach(explode(',', $raw) as $k) {
        $k = trim($k);
        if($k !== '' && in_array($k, $valid, true) && !in_array($k, $chain, true)) $chain[] = $k;
    }
    if(!in_array('smtp', $chain, true)) $chain[] = 'smtp';
    return $chain;
}

/**
 * 通道展示名称
 */
function mail_channel_name(string $key): string {
    if($key === 'smtp') return 'SMTP 兜底';
    $defs = mail_provider_defs();
    return $defs[$key]['name'] ?? $key;
}

/**
 * 通道是否就绪（用于路由链可视化）
 */
function mail_channel_display_ready(string $key): bool {
    if($key === 'smtp') {
        global $conf;
        return !empty($conf['smtp_host']) && !empty($conf['smtp_user']);
    }
    return mail_channel_ready($key);
}

/**
 * 基础 JSON POST 请求（curl，失败回退 file_get_contents）
 * @return array{status:int, body:string, error:string}
 */
function mail_http_request(string $method, string $url, array $headers, ?string $body = null, int $timeout = 20): array {
    if(function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];
        if($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($ch, $opts);
        // 使用项目内置 CA 包校验 HTTPS，避免 Windows / 精简环境缺少系统 CA 时报
        // "unable to get local issuer certificate (20)"
        if(function_exists('curl_setup_ssl')) {
            curl_setup_ssl($ch);
        } else {
            $ca = __DIR__ . '/cacert.pem';
            if(is_file($ca)) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                curl_setopt($ch, CURLOPT_CAINFO, $ca);
            }
        }
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if($resp === false) return ['status' => 0, 'body' => '', 'error' => $err ?: '请求失败'];
        return ['status' => $status, 'body' => (string)$resp, 'error' => ''];
    }
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
    $ca = defined('SYSTEM_ROOT') ? SYSTEM_ROOT . 'cacert.pem' : __DIR__ . '/cacert.pem';
    if(is_file($ca)) $ssl['cafile'] = $ca;
    $ctx = stream_context_create([
        'http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $body ?? '',
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ],
        'ssl' => $ssl,
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    if($resp === false) return ['status' => 0, 'body' => '', 'error' => '请求失败（无法连接发信接口）'];
    $status = 0;
    if(function_exists('http_get_last_response_headers')) {
        $respHeaders = http_get_last_response_headers();
        if(is_array($respHeaders)) {
            foreach($respHeaders as $h) {
                if(preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$h, $m)) $status = (int)$m[1];
            }
        }
    }
    return ['status' => $status, 'body' => (string)$resp, 'error' => ''];
}

/**
 * 通过指定 API 通道发送邮件（使用传入的通道配置，便于先测试后保存）
 * @param string $key     通道 key
 * @param array  $p       通道配置（api_key/from/reply 等）
 * @param string $to      收件人
 * @param string $subject 主题
 * @param string $html    HTML 正文
 * @return array{success:bool, error:string, id:string}
 */
function mail_send_via_provider(string $key, array $p, string $to, string $subject, string $html): array {
    $defs = mail_provider_defs();
    if(!isset($defs[$key])) return ['success' => false, 'error' => '未知发信通道', 'id' => ''];
    $def = $defs[$key];
    $apiKey = trim((string)($p['api_key'] ?? ''));
    $from   = trim((string)($p['from'] ?? ''));
    $reply  = trim((string)($p['reply'] ?? ''));
    if($apiKey === '') return ['success' => false, 'error' => $def['name'].' 未填写 API Key', 'id' => ''];
    if($from === '') return ['success' => false, 'error' => $def['name'].' 未配置发件人邮箱', 'id' => ''];
    if(!filter_var($from, FILTER_VALIDATE_EMAIL)) return ['success' => false, 'error' => $def['name'].' 发件人邮箱格式不正确', 'id' => ''];

    $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json; charset=utf-8',
        'Accept: application/json',
    ];

    if($key === 'cyberpersons') {
        $payload = [
            'from'    => $from,
            'to'      => $to,
            'subject' => $subject,
            'html'    => $html,
            'text'    => $text,
        ];
        if($reply !== '') $payload['reply_to'] = $reply;
        $url = $def['api'];
    } elseif($key === 'resend') {
        $headers[] = 'User-Agent: MTXTCUI3/' . (defined('APP_VERSION') ? APP_VERSION : '1.0');
        $payload = [
            'from'    => $from,
            'to'      => [$to],
            'subject' => $subject,
            'html'    => $html,
            'text'    => $text,
        ];
        if($reply !== '') $payload['reply_to'] = $reply;
        $url = $def['api'];
    } else {
        // Sendflare：正文使用 body 字段，replyTo 为数组
        $payload = [
            'from'    => $from,
            'to'      => $to,
            'subject' => $subject,
            'body'    => $html,
            'text'    => $text,
        ];
        if($reply !== '') $payload['replyTo'] = [$reply];
        $url = $def['api'];
    }

    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if($jsonBody === false) return ['success' => false, 'error' => $def['name'].' 邮件内容编码失败', 'id' => ''];
    $resp = mail_http_request('POST', $url, $headers, $jsonBody);
    if($resp['error'] !== '') {
        return ['success' => false, 'error' => $def['name'].' 请求失败：' . $resp['error'], 'id' => ''];
    }
    $data = json_decode($resp['body'], true);
    $status = $resp['status'];

    // 各服务商成功判定
    $ok = false;
    $errMsg = '';
    $id = '';
    if($key === 'cyberpersons') {
        $ok = $status >= 200 && $status < 300 && is_array($data) && (!isset($data['success']) || $data['success'] === true);
        if(is_array($data)) {
            $id = (string)($data['data']['message_id'] ?? ($data['message_id'] ?? ''));
            if(!$ok) {
                if(isset($data['error']) && is_array($data['error'])) {
                    $errMsg = (string)($data['error']['message'] ?? ($data['error']['type'] ?? ''));
                } elseif(isset($data['error']) && is_string($data['error'])) {
                    $errMsg = $data['error'];
                } elseif(isset($data['message'])) {
                    $errMsg = (string)$data['message'];
                }
            }
        }
    } elseif($key === 'resend') {
        $ok = $status >= 200 && $status < 300 && is_array($data) && !empty($data['id']);
        if(is_array($data)) {
            $id = (string)($data['id'] ?? '');
            if(!$ok) $errMsg = (string)($data['message'] ?? ($data['name'] ?? ''));
        }
    } else {
        $ok = $status >= 200 && $status < 300 && is_array($data) && isset($data['success']) && $data['success'] === true && isset($data['code']) && (int)$data['code'] === 0;
        if(is_array($data)) {
            $id = (string)($data['data']['emailId'] ?? ($data['data']['emilId'] ?? ''));
            if(!$ok) $errMsg = (string)($data['message'] ?? '');
        }
    }
    if(!$ok) {
        if($errMsg === '') {
            $snippet = (string)mb_substr($resp['body'], 0, 160);
            if(function_exists('mb_check_encoding') && !mb_check_encoding($snippet, 'UTF-8')) {
                $snippet = (string)mb_convert_encoding($snippet, 'UTF-8', 'UTF-8');
            }
            $errMsg = 'HTTP ' . $status . ($snippet !== '' ? '：' . $snippet : '');
        }
        return ['success' => false, 'error' => $def['name'].' 发送失败：' . $errMsg, 'id' => ''];
    }
    return ['success' => true, 'error' => '', 'id' => $id];
}

/**
 * 通过 SMTP 兜底通道发送
 */
function mail_send_via_smtp(string $to, string $subject, string $html, array $smtpOverride = []): array {
    global $conf;
    $cfg = [
        'smtp_host'   => $smtpOverride['smtp_host'] ?? ($conf['smtp_host'] ?? ''),
        'smtp_port'   => $smtpOverride['smtp_port'] ?? ($conf['smtp_port'] ?? '465'),
        'smtp_user'   => $smtpOverride['smtp_user'] ?? ($conf['smtp_user'] ?? ''),
        'smtp_pass'   => $smtpOverride['smtp_pass'] ?? (isset($conf['smtp_pass']) ? ct_decrypt((string)$conf['smtp_pass']) : ''),
        'smtp_secure' => $smtpOverride['smtp_secure'] ?? ($conf['smtp_secure'] ?? 'ssl'),
    ];
    if(empty($cfg['smtp_host']) || empty($cfg['smtp_user'])) {
        return ['success' => false, 'error' => 'SMTP 未配置', 'id' => ''];
    }
    if(!class_exists('SmtpMailer')) return ['success' => false, 'error' => 'SMTP 组件未加载', 'id' => ''];
    $fromEmail = $smtpOverride['smtp_from_email'] ?? ($conf['smtp_from_email'] ?? '');
    $fromName  = $smtpOverride['smtp_from_name'] ?? ($conf['smtp_from_name'] ?? '');
    if($fromEmail === '') $fromEmail = $cfg['smtp_user'];
    if($fromName === '') $fromName = isset($conf['name']) ? (string)$conf['name'] : '图床';
    $mailer = new SmtpMailer($cfg);
    $r = $mailer->send($to, $subject, $html, $fromEmail, $fromName);
    return ['success' => !empty($r['success']), 'error' => (string)($r['error'] ?? ''), 'id' => ''];
}

/**
 * 统一发信入口：按路由链依次尝试，支持故障转移与额度跳过
 * @param string $to      收件人
 * @param string $subject 主题
 * @param string $html    HTML 正文
 * @param string $type    code（验证码）| notice（系统通知）
 * @return array{success:bool, error:string, channel:string}
 */
function mail_dispatch(string $to, string $subject, string $html, string $type = 'notice'): array {
    global $conf;
    $chain = mail_route_chain($type);
    $failover = !isset($conf['mail_failover']) || (string)$conf['mail_failover'] === '1';
    $skipExhausted = !isset($conf['mail_skip_exhausted']) || (string)$conf['mail_skip_exhausted'] === '1';
    $errors = [];
    $tried = 0;

    foreach($chain as $ch) {
        if($ch === 'smtp') {
            if(empty($conf['smtp_host']) || empty($conf['smtp_user'])) {
                $errors[] = 'SMTP 未配置';
                if($failover) continue;
                break;
            }
            $r = mail_send_via_smtp($to, $subject, $html);
            if(!empty($r['success'])) return ['success' => true, 'error' => '', 'channel' => 'smtp'];
            $errors[] = 'SMTP：' . ($r['error'] ?: '发送失败');
            $tried++;
            if(!$failover) break;
            continue;
        }
        $p = mail_provider_conf($ch);
        if(empty($p)) continue;
        if(empty($p['enabled']) || empty($p['api_key_set'])) {
            $errors[] = $p['name'] . ' 未就绪（未启用或未填 API Key）';
            if($failover) continue;
            break;
        }
        if($skipExhausted && $p['quota'] > 0 && $p['used'] >= $p['quota']) {
            $errors[] = $p['name'] . ' 今日额度已用尽';
            if($failover) continue;
            break;
        }
        $r = mail_send_via_provider($ch, $p, $to, $subject, $html);
        $tried++;
        if(!empty($r['success'])) {
            mail_bump_usage($ch);
            return ['success' => true, 'error' => '', 'channel' => $ch];
        }
        $errors[] = $r['error'];
        if(!$failover) break;
    }
    if($tried === 0) {
        return ['success' => false, 'error' => '没有可用的发信通道，请先在后台「注册与邮件」配置：' . implode('；', array_unique($errors)), 'channel' => ''];
    }
    return ['success' => false, 'error' => implode('；', array_unique($errors)), 'channel' => ''];
}

/**
 * 域名验证检测（按各服务商真实接口）
 *  - Resend：GET /domains 查询域名状态是否为 verified
 *  - CyberPersons：GET /email/v1/account/stats 查看 domains_verified 数量
 *  - Sendflare：官方仅提供发信与联系人接口，退化为 DNS 检查 SPF 记录
 * @return array{ok:bool, msg:string}
 */
function mail_domain_check(string $key, string $apiKey, string $domain): array {
    $domain = strtolower(trim($domain));
    if($domain === '') return ['ok' => false, 'msg' => '请先填写发信域名'];
    if($apiKey === '') return ['ok' => false, 'msg' => '请先填写 API Key 再检测'];
    $defs = mail_provider_defs();
    if(!isset($defs[$key])) return ['ok' => false, 'msg' => '未知通道'];
    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Accept: application/json',
        'User-Agent: MTXTCUI3/' . (defined('APP_VERSION') ? APP_VERSION : '1.0'),
    ];

    if($key === 'resend') {
        $r = mail_http_request('GET', $defs[$key]['domains'], $headers);
        if($r['error'] !== '') return ['ok' => false, 'msg' => 'Resend 接口请求失败：' . $r['error']];
        $data = json_decode($r['body'], true);
        if($r['status'] < 200 || $r['status'] >= 300 || !is_array($data)) {
            $msg = is_array($data) ? (string)($data['message'] ?? '') : '';
            return ['ok' => false, 'msg' => 'Resend 返回错误（HTTP ' . $r['status'] . '）' . ($msg !== '' ? '：' . $msg : '')];
        }
        $list = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];
        foreach($list as $d) {
            $name = strtolower((string)($d['name'] ?? ''));
            if($name === $domain) {
                $st = strtolower((string)($d['status'] ?? ''));
                if($st === 'verified') return ['ok' => true, 'msg' => $domain . ' 在 Resend 已验证'];
                return ['ok' => false, 'msg' => $domain . ' 在 Resend 状态：' . ($st !== '' ? $st : '待验证')];
            }
        }
        return ['ok' => false, 'msg' => 'Resend 账号中未找到域名 ' . $domain];
    }

    if($key === 'cyberpersons') {
        $r = mail_http_request('GET', $defs[$key]['stats'], $headers);
        if($r['error'] !== '') return ['ok' => false, 'msg' => 'CyberPersons 接口请求失败：' . $r['error']];
        $data = json_decode($r['body'], true);
        if($r['status'] < 200 || $r['status'] >= 300 || !is_array($data)) {
            $msg = '';
            if(is_array($data)) {
                if(isset($data['error']) && is_array($data['error'])) $msg = (string)($data['error']['message'] ?? '');
                elseif(isset($data['error']) && is_string($data['error'])) $msg = $data['error'];
                elseif(isset($data['message'])) $msg = (string)$data['message'];
            }
            return ['ok' => false, 'msg' => 'CyberPersons 返回错误（HTTP ' . $r['status'] . '）' . ($msg !== '' ? '：' . $msg : '')];
        }
        $verified = (int)($data['data']['domains_verified'] ?? 0);
        if($verified > 0) return ['ok' => true, 'msg' => 'CyberPersons 账号已验证域名数：' . $verified];
        return ['ok' => false, 'msg' => 'CyberPersons 账号暂无已验证域名，请先在服务商后台添加 DNS 记录'];
    }

    // Sendflare：无域名查询接口，做真实 DNS SPF 检查
    $records = @dns_get_record($domain, DNS_TXT);
    $hasSpf = false;
    if(is_array($records)) {
        foreach($records as $rec) {
            $txt = isset($rec['txt']) ? (string)$rec['txt'] : '';
            if(stripos($txt, 'v=spf1') !== false) { $hasSpf = true; break; }
        }
    }
    if($hasSpf) return ['ok' => true, 'msg' => $domain . ' 已检测到 SPF 记录（Sendflare 无域名查询接口，按 DNS 记录判定）'];
    return ['ok' => false, 'msg' => $domain . ' 未检测到 SPF 记录，请在 DNS 添加 SPF / DKIM / DMARC 后重试'];
}
