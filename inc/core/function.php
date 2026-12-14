<?php
/**
 * @file function.php
 * @description 核心函数库：加密密钥回退、curl SSL 证书校验等通用工具函数
 * @author AI
 * @version 1.4.0
 * @date 2026-08-04
 */
declare(strict_types=1);

// 加密密钥：正常流程由 common.php 从数据库读取并定义，此处仅为安全回退（生成随机密钥而非硬编码值）
if(!defined('ENCRYPT_KEY')) {
    try { define('ENCRYPT_KEY', bin2hex(random_bytes(24))); }
    catch (Throwable $e) { define('ENCRYPT_KEY', md5(uniqid((string)mt_rand(), true) . microtime(true))); }
}

/**
 * 站点 favicon 地址：按 favicon.ico 的更新时间生成版本号，
 * 保证后台上传/替换图标后，浏览器不会继续使用旧缓存
 * @param string $prefix 相对路径前缀（根目录留空，子目录用 '../'）
 * @return string
 */
function site_favicon_href($prefix = '') {
    $favicon = dirname(__DIR__, 2) . '/favicon.ico';
    $version = is_file($favicon) ? (int)filemtime($favicon) : 0;
    return $prefix . 'favicon.ico' . ($version > 0 ? '?v=' . $version : '');
}

// 统一配置 curl 的 SSL 证书校验：使用项目内置 Mozilla CA 包（inc/core/cacert.pem）
// 防止出站请求被中间人攻击。CA 包缺失时回退系统 CA（curl 默认行为），
// 只有系统 CA 也不可用时才关闭校验并记日志，避免静默降级为不安全连接
function curl_setup_ssl($ch) {
	$ca = defined('SYSTEM_ROOT') ? SYSTEM_ROOT.'cacert.pem' : dirname(__FILE__).'/cacert.pem';
	if(is_file($ca)) {
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_CAINFO, $ca);
		return;
	}
	// 内置 CA 缺失：交给系统 CA 校验（不设置 CAINFO，curl 使用编译时默认路径）
	$sysCa = ini_get('curl.cainfo');
	if($sysCa === '' && defined('CURL_CA_BUNDLE')) $sysCa = CURL_CA_BUNDLE;
	if($sysCa !== '' && is_file($sysCa)) {
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_CAINFO, $sysCa);
		return;
	}
	// 系统 CA 也不可用：关闭校验但留下痕迹，便于排查为何证书校验被绕过
	@error_log('[security] curl_setup_ssl: no CA bundle available, TLS verification disabled');
	curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
	curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
}

function real_ip(){
	global $conf;
	$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
	// 默认只信任 REMOTE_ADDR，防止 XFF/Client-IP 伪造。
	// 仅当后台显式开启「信任反向代理」(trust_proxy=1) 时才采信代理头。
	$trustProxy = isset($conf['trust_proxy']) && $conf['trust_proxy'] == '1';
	if(!$trustProxy){
		return $ip;
	}
	if (isset($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
		$ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
	} elseif (isset($_SERVER['HTTP_X_REAL_IP']) && filter_var($_SERVER['HTTP_X_REAL_IP'], FILTER_VALIDATE_IP)) {
		$ip = $_SERVER['HTTP_X_REAL_IP'];
	} elseif (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
		$parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
		$candidate = trim($parts[0]);
		if(filter_var($candidate, FILTER_VALIDATE_IP)){
			$ip = $candidate;
		}
	}
	return $ip;
}
// 邮件发送统一使用 inc/core/smtp_mailer.php（user_auth.php 中的 send_verification_email）。
function daddslashes($string, $force = 1, $strip = FALSE) {
	// PHP 8.0 移除了 get_magic_quotes_gpc()，魔术引号在 PHP 5.4+ 已移除
	// 所以默认 $force=1，总是做转义处理
	if($force) {
		if(is_array($string)) {
			foreach($string as $key => $val) {
				$string[$key] = daddslashes($val, $force, $strip);
			}
		} else {
			$string = addslashes($strip ? stripslashes($string) : $string);
		}
	}
	return $string;
}

function authcode($string, $operation = 'DECODE', $key = '', $expiry = 0) {
	// 使用 AES-256-CBC + HMAC-SHA256；解码时优先尝试新格式（v2:），失败回退旧 RC4 实现
	$useKey = $key ? $key : ENCRYPT_KEY;

	if($operation == 'DECODE') {
		// 新格式：v2:{base64(iv+ciphertext+hmac)}
		if(strpos($string, 'v2:') === 0) {
			$payload = substr($string, 3);
			$raw = base64_decode($payload, true);
			if($raw === false || strlen($raw) < 48) return '';
			$iv = substr($raw, 0, 16);
			$hmac = substr($raw, -32);
			$ciphertext = substr($raw, 16, strlen($raw) - 48);
			$expectedHmac = hash_hmac('sha256', $iv . $ciphertext, $useKey, true);
			if(!hash_equals($expectedHmac, $hmac)) return '';
			$decrypted = openssl_decrypt($ciphertext, 'AES-256-CBC', hash('sha256', $useKey, true), OPENSSL_RAW_DATA, $iv);
			if($decrypted === false) return '';
			// 检查过期时间（前10位时间戳）
			$__ts = (int)substr($decrypted, 0, 10);
			if($__ts > 0 && $__ts <= time()) return '';
			return substr($decrypted, 10);
		}
		// 旧格式回退：RC4+MD5（向后兼容已存在的 Cookie）
		return authcode_legacy($string, 'DECODE', $useKey, $expiry);
	} else {
		// ENCODE：使用新格式 v2:
		$iv = random_bytes(16);
		$expire = sprintf('%010d', $expiry ? $expiry + time() : 0);
		$plaintext = $expire . $string;
		$ciphertext = openssl_encrypt($plaintext, 'AES-256-CBC', hash('sha256', $useKey, true), OPENSSL_RAW_DATA, $iv);
		if($ciphertext === false) return '';
		$hmac = hash_hmac('sha256', $iv . $ciphertext, $useKey, true);
		return 'v2:' . base64_encode($iv . $ciphertext . $hmac);
	}
}

/**
 * 旧版 authcode 实现（RC4+MD5），仅用于向后兼容解码旧 Cookie
 * @deprecated 已被 authcode 的 AES-256-CBC 实现取代，新数据不再使用此函数
 */
function authcode_legacy($string, $operation = 'DECODE', $key = '', $expiry = 0) {
	$ckey_length = 4;
	$key = md5($key);
	$keya = md5(substr($key, 0, 16));
	$keyb = md5(substr($key, 16, 16));
	$keyc = $ckey_length ? ($operation == 'DECODE' ? substr($string, 0, $ckey_length): substr(md5(microtime()), -$ckey_length)) : '';
	$cryptkey = $keya.md5($keya.$keyc);
	$key_length = strlen($cryptkey);
	$string = $operation == 'DECODE' ? base64_decode(substr($string, $ckey_length)) : sprintf('%010d', $expiry ? $expiry + time() : 0).substr(md5($string.$keyb), 0, 16).$string;
	$string_length = strlen($string);
	$result = '';
	$box = range(0, 255);
	$rndkey = array();
	for($i = 0; $i <= 255; $i++) {
		$rndkey[$i] = ord($cryptkey[$i % $key_length]);
	}
	for($j = $i = 0; $i < 256; $i++) {
		$j = ($j + $box[$i] + $rndkey[$i]) % 256;
		$tmp = $box[$i];
		$box[$i] = $box[$j];
		$box[$j] = $tmp;
	}
	for($a = $j = $i = 0; $i < $string_length; $i++) {
		$a = ($a + 1) % 256;
		$j = ($j + $box[$a]) % 256;
		$tmp = $box[$a];
		$box[$a] = $box[$j];
		$box[$j] = $tmp;
		$result .= chr(ord($string[$i]) ^ ($box[($box[$a] + $box[$j]) % 256]));
	}
	if($operation == 'DECODE') {
		$__ts = (int)substr($result, 0, 10);
		if(($__ts == 0 || $__ts - time() > 0) && substr($result, 10, 16) == substr(md5(substr($result, 26).$keyb), 0, 16)) {
			return substr($result, 26);
		} else {
			return '';
		}
	} else {
		return $keyc.str_replace('=', '', base64_encode($result));
	}
}

// 使用 random_int 生成密码学安全的随机字节
function random_name($length = 12) {
	$chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
	$str = '';
	$max = strlen($chars) - 1;
	for($i = 0; $i < $length; $i++) {
		// 使用 random_int 替代 mt_rand，密码学安全
		try {
			$str .= $chars[random_int(0, $max)];
		} catch (Throwable $e) {
			$str .= $chars[mt_rand(0, $max)];
		}
	}
	return $str;
}
// ========== CSRF 防护 ==========
// 设计说明：令牌不再存放于 $_SESSION，改用「绑定 SYS_KEY 的 HMAC + 时间轮」派生，原因有二：
//   ① 本系统登录态由 admin_token / user_token Cookie 承载，与 session 无关。
//     session 过期（默认 gc_maxlifetime=1440s）后用户仍可正常访问后台，
//     此时旧实现 csrf_token() 会在新建的空会话里生成新令牌，
//     页面里的旧令牌随即失配 —— 表现为「长时间停留后点在线升级必报 CSRF 校验失败」。
//   ② 1.3.11 及更早版本后台与用户中心共用 PHPSESSID，user_login() 的
//     session_regenerate_id(true) 会删除旧 session id 文件；浏览器若仍发旧 id，
//     同样落到空会话而失配。
// HMAC 方案不依赖 session 存储，只依赖配置密钥，因此不会过期、也不受会话轮换影响；
// 仍保留时间窗滚动与密钥绑定，具备防伪造与有限期特性（跨站攻击者拿不到 SYS_KEY）。
/**
 * 参与 HMAC 的当前时间轮（默认 2 小时一换，容忍前后各一轮）
 *
 * @return int
 */
function csrf_epoch() {
	return (int)floor(time() / 7200);
}

/**
 * 派生指定时间轮的 CSRF 令牌
 *
 * @param int $epoch 时间轮序号
 * @return string
 */
function csrf_token_for_epoch($epoch) {
	$key = defined('SYS_KEY') ? (string)SYS_KEY : '';
	if($key === '') {
		// 极端兜底：密钥缺失时退化为会话令牌，保证功能不中断
		if(session_status() !== PHP_SESSION_ACTIVE) @session_start();
		if(empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
		return (string)$_SESSION['csrf_token'];
	}
	return hash_hmac('sha256', 'csrf|' . $epoch, $key);
}

// 获取当前 CSRF 令牌（同一时间轮内稳定，便于页面渲染与后续校验一致）
function csrf_token() {
	return csrf_token_for_epoch(csrf_epoch());
}

// 校验请求携带的 CSRF 令牌（POST 字段 csrf_token 或请求头 X-CSRF-Token）
// 允许前后各一个时间轮，避免用户跨轮提交时被误判
function csrf_verify() {
	$sent = '';
	if(isset($_POST['csrf_token'])) {
		$sent = (string)$_POST['csrf_token'];
	} elseif(isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
		$sent = (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
	}
	if($sent === '') return false;
	$now = csrf_epoch();
	foreach(array($now, $now - 1, $now + 1) as $ep) {
		$expect = csrf_token_for_epoch($ep);
		if($expect !== '' && hash_equals($expect, $sent)) return true;
	}
	return false;
}

// ========== 服务端失败计数（防爆破，文件存储，清 Cookie/换会话无法绕过）==========
function f2b_dir() {
	$dir = sys_get_temp_dir() . '/eecms_f2b';
	if(!is_dir($dir)) @mkdir($dir, 0700, true);
	return $dir;
}
function f2b_file($key) {
	return f2b_dir() . '/' . md5($key) . '.json';
}
function f2b_read($key) {
	$f = f2b_file($key);
	if(!is_file($f)) return ['count'=>0,'lock'=>0,'first'=>0];
	$d = json_decode((string)@file_get_contents($f), true);
	return is_array($d) ? array_merge(['count'=>0,'lock'=>0,'first'=>0], $d) : ['count'=>0,'lock'=>0,'first'=>0];
}
function f2b_write($key, $data) {
	@file_put_contents(f2b_file($key), json_encode($data), LOCK_EX);
}
/** 检查 key 是否处于锁定期，返回剩余秒数（0=未锁定） */
function f2b_locked_seconds($key) {
	$d = f2b_read($key);
	return $d['lock'] > time() ? ($d['lock'] - time()) : 0;
}
/**
 * 记录一次失败：$window 秒内累计 $max 次即锁定 $lockSeconds 秒
 * @return bool 本次是否触发锁定
 */
function f2b_hit($key, $max=5, $window=600, $lockSeconds=600) {
	$d = f2b_read($key);
	$now = time();
	if($d['first'] === 0 || ($now - $d['first']) > $window) {
		$d = ['count'=>0,'lock'=>0,'first'=>$now];
	}
	$d['count']++;
	$locked = false;
	if($d['count'] >= $max) {
		$d['lock'] = $now + $lockSeconds;
		$d['count'] = 0;
		$locked = true;
	}
	f2b_write($key, $d);
	return $locked;
}
/** 验证成功后清零计数 */
function f2b_reset($key) {
	@unlink(f2b_file($key));
}

/**
 * 删除本地存储的图片文件（仅匹配 api/upload/ 下的安全文件名，防路径穿越）
 * 用于删除图片记录时联动清理磁盘文件，避免孤儿文件堆积
 * @param string $url 图片完整 URL
 * @return bool 是否删除了文件
 */
function try_delete_local_image($url) {
	$path = (string)parse_url($url, PHP_URL_PATH);
	if($path === '' || strpos($path, '/api/upload/') === false) return false;
	$base = basename($path);
	// 文件名白名单：十六进制/随机字符 + 图片后缀（与 local.php 命名规则一致）
	if(!preg_match('/^[a-zA-Z0-9]+\.(gif|jpg|jpeg|png|webp|bmp)$/', $base)) return false;
	$fs = rtrim(ROOT, '/') . '/api/upload/' . $base;
	if(is_file($fs)) return @unlink($fs);
	return false;
}

// ========== 敏感数据加密/解密 ==========
// 使用 AES-256-CBC 加密，密钥从 ENCRYPT_KEY 派生
// 用于加密存储 SMTP 密码、S3 Secret Key 等敏感配置

/**
 * 加密敏感数据（enc2 格式：AES-256-CBC + HMAC-SHA256 完整性校验）
 * @param string $plaintext 明文
 * @return string 加密后的 base64 字符串（带 enc2: 前缀标识）
 */
function ct_encrypt($plaintext) {
	if($plaintext === '' || $plaintext === null) return '';
	// 已经加密的不重复加密
	if(strpos($plaintext, 'enc2:') === 0 || strpos($plaintext, 'enc:') === 0) return $plaintext;
	$key = hash('sha256', ENCRYPT_KEY, true);
	$macKey = hash('sha256', 'mac:' . ENCRYPT_KEY, true);
	$iv = openssl_random_pseudo_bytes(16);
	$encrypted = openssl_encrypt($plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
	if($encrypted === false) return $plaintext; // 加密失败时回退为明文
	$mac = hash_hmac('sha256', $iv . $encrypted, $macKey, true);
	return 'enc2:' . base64_encode($iv . $mac . $encrypted);
}

/**
 * 解密敏感数据（兼容 enc2 新格式与 enc 旧格式）
 * enc2 格式校验 HMAC，篡改会导致解密拒绝；enc 旧格式仅做解密（无完整性）
 * @param string $ciphertext 加密后的字符串
 * @return string 解密后的明文
 */
function ct_decrypt($ciphertext) {
	if($ciphertext === '' || $ciphertext === null) return '';
	$key = hash('sha256', ENCRYPT_KEY, true);

	// enc2 新格式：IV(16) + HMAC(32) + 密文
	if(strpos($ciphertext, 'enc2:') === 0) {
		$data = base64_decode(substr($ciphertext, 5), true);
		if($data === false || strlen($data) < 48) return $ciphertext;
		$macKey = hash('sha256', 'mac:' . ENCRYPT_KEY, true);
		$iv = substr($data, 0, 16);
		$mac = substr($data, 16, 32);
		$encrypted = substr($data, 48);
		$expected = hash_hmac('sha256', $iv . $encrypted, $macKey, true);
		if(!hash_equals($expected, $mac)) return $ciphertext; // 完整性校验失败，拒绝解密
		$decrypted = openssl_decrypt($encrypted, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
		if($decrypted === false) return $ciphertext;
		return $decrypted;
	}

	// enc 旧格式（向后兼容）：IV(16) + 密文
	if(strpos($ciphertext, 'enc:') !== 0) return $ciphertext; // 非加密数据，直接返回
	$data = base64_decode(substr($ciphertext, 4));
	if($data === false || strlen($data) < 16) return $ciphertext;
	$iv = substr($data, 0, 16);
	$encrypted = substr($data, 16);
	$decrypted = openssl_decrypt($encrypted, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
	if($decrypted === false) return $ciphertext; // 解密失败时返回原值
	return $decrypted;
}

/**
 * 重新读取全站配置（与 common.php 的加载口径保持一致）
 *
 * 页面保存配置后往往需要刷新内存中的 $conf。直接逐行 SELECT 会绕过
 * common.php 对图床凭据的解密逻辑，导致后续代码拿到 enc2: 密文。
 * 统一走本函数，保证「首次加载」与「保存后重新加载」结果一致。
 *
 * @param object $DB 数据库对象（需支持 query/fetch）
 * @return array<string,string>
 */
function conf_reload($DB) {
    $out = [];
    if(!is_object($DB)) return $out;
    $rs = $DB->query("SELECT `name`, `main` FROM eecms_config");
    while($rs && ($row = $DB->fetch($rs))) {
        $out[$row['name']] = $row['main'];
    }
    foreach($out as $k => $v) {
        if(is_string($v) && preg_match('/^api_.+_(cookie|token|key|secret|authid|sid|pwd|pass|password)$/i', (string)$k)) {
            $out[$k] = ct_decrypt($v);
        }
    }
    return $out;
}

/**
 * 获取图床接口配置（统一配置源，消除 index.php / api/upload.php / api/api_upload.php 三处硬编码）
 *
 * 每个接口的唯一标识即数组的 key（如 cfbed / 360 / local），value 包含：
 *   - name:     接口显示名称
 *   - max_size: 单文件大小上限（MB），0.5 表示 512KB
 *
 * 新增图床接口时只需在此处添加一行，三处调用方自动同步。
 *
 * @return array<string, array{name: string, max_size: float}>
 */
/**
 * 图床接口默认启用状态
 *
 * 原则：只有 local（本地上传）默认开启，其余一律关闭。
 *
 * local 是站点自带的落盘上传，不依赖第三方服务、不涉及外部凭据，
 * 关掉它会让新装站点完全无法上传（连自检都过不了），因此保留开启；
 * 而所有第三方图床都需要管理员自行了解并授权，绝不能在用户没点过的情况下
 * 就对外可用。
 *
 * 历史实现维护过一份更大的「默认启用」白名单，导致两个真实事故：
 *   ① 升级后新增的接口在 eecms_config 里没有记录，走 fallback 命中白名单即被
 *      判定为「开启」——用户看到新接口未配置就对外可用，属静默扩权；
 *   ② 白名单与 install.sql、admin/api.php 的 default_enable 三处手工维护，
 *      已出现 remit / shaitu 两边取值相反（新装关闭、老库升级却是开启）。
 *
 * 现在新装与升级都会为全部接口写入显式记录（见 ensure_api_config_rows），
 * 本函数只在记录缺失时兜底，取值必须与 install.sql 保持一致。
 *
 * @param string $key 接口标识
 * @return string '1'=默认启用 '0'=默认禁用
 */
function api_default_enable($key) {
	// 纯数字 key（360 / 521）作为数组键会被 PHP 转为整数，统一转字符串后再比较
	return (string)$key === 'local' ? '1' : '0';
}

/**
 * 判断图床接口当前是否启用
 *
 * 记录缺失时回退到 api_default_enable()，保证「库里有记录」与「库里没记录」
 * 两种情形对同一接口给出同样的结论；默认值只有 api_default_enable() 一处定义。
 * 供后台仪表盘、接口分组、权限校验等统一使用，避免各处判定口径不一致。
 *
 * @param array  $conf 全局配置
 * @param string $key  接口标识
 * @return bool
 */
function api_config_enabled($conf, $key) {
	$key    = (string)$key;
	$cfgKey = 'api_' . $key . '_enable';
	$val    = isset($conf[$cfgKey]) ? (string)$conf[$cfgKey] : api_default_enable($key);
	return $val === '1';
}

function get_api_config() {
	return [
		'cfbed'      => ['name' => '自建图床',       'max_size' => 100],
		'360'        => ['name' => '360图床',        'max_size' => 10],
		'local'      => ['name' => '本地上传',       'max_size' => 10],
		'picui'      => ['name' => 'PICUI图床',      'max_size' => 20],
		'dbimg'      => ['name' => 'DBIMG图床',      'max_size' => 75],
		'boltp'      => ['name' => '闪电图床',       'max_size' => 7],
		'tuchuang'   => ['name' => 'tuchuang图床',   'max_size' => 10],
		'link'       => ['name' => 'LINK图床',       'max_size' => 5],
		'frimg'      => ['name' => '帧屿图床',       'max_size' => 5],
		'8upload'    => ['name' => '8upload图床',    'max_size' => 12],
		'chevereto'  => ['name' => 'PlcGO图床',      'max_size' => 10],
		'zhongzhuan' => ['name' => '凌云图床',       'max_size' => 10],
		'phototourl' => ['name' => 'PHOTO图床',      'max_size' => 10],
		'imgloc'     => ['name' => 'IMGLOC图床',     'max_size' => 10],
		'locimg'     => ['name' => 'LOC图床',        'max_size' => 10],
		'jisu'       => ['name' => '极速图床',       'max_size' => 3],
		'yopngs'     => ['name' => '有图床',         'max_size' => 10],
		'feria'      => ['name' => '风筝图床',       'max_size' => 10],
		'gurl'       => ['name' => 'Telegraph图床',  'max_size' => 5],
		'ljpic'      => ['name' => '云间图床',       'max_size' => 3],
		'dogimg'     => ['name' => '狗狗图床',       'max_size' => 10],
		'pnglog'     => ['name' => '盘络图床',       'max_size' => 5],
		'lvse'       => ['name' => '绿色图床',       'max_size' => 5],
		'fatcat'     => ['name' => '肥喵图床',       'max_size' => 10],
		'131img'     => ['name' => '131图床',        'max_size' => 20],
		'feimg'      => ['name' => 'FE图床',         'max_size' => 64],
		'yootn'      => ['name' => '友藤图床',       'max_size' => 20],
		'czl'        => ['name' => 'CZL图床',        'max_size' => 0.5],
		'tutu'       => ['name' => 'TUTU图床',       'max_size' => 5],
		'uuimg'      => ['name' => '悠悠图床',       'max_size' => 4997],
		'tuwu'       => ['name' => '图屋图床',       'max_size' => 20],
		'urusai'     => ['name' => 'UR图床',         'max_size' => 64],
		'imgcc'      => ['name' => '云图床',         'max_size' => 10],
		'imgdata'    => ['name' => 'ImgURL图床',     'max_size' => 5],
		'you'        => ['name' => 'You图床',        'max_size' => 200],
		'uploads'    => ['name' => 'uploads图床',    'max_size' => 50],
		's500'       => ['name' => '500图床',        'max_size' => 10],
		'z2m'        => ['name' => 'z2m图床',        'max_size' => 5],
		'heilo'      => ['name' => '嘿咯图床',       'max_size' => 10],
		'pngcdn'     => ['name' => '云朵图床',       'max_size' => 10],
		'naixiai'    => ['name' => '奶昔图床',       'max_size' => 10],
		'yiyunt'     => ['name' => '怡云图床',       'max_size' => 10],
		'scdn'       => ['name' => 'SCDN图床',       'max_size' => 20],
		'imgbb'      => ['name' => 'ImgBB图床',      'max_size' => 32],
		'postimage'  => ['name' => 'PostImage',     'max_size' => 32],
		'imgurla'    => ['name' => 'Imgur.LA图床',   'max_size' => 10],
		'helloimg'   => ['name' => 'Hello图床',      'max_size' => 10],
		'stardots'   => ['name' => 'StarDots图床',   'max_size' => 10],
		'remit'      => ['name' => 'Remit图床',      'max_size' => 20],
		'alibaba'    => ['name' => '阿里巴巴图床',    'max_size' => 10],
		'beeimg'     => ['name' => '蜜蜂图床',       'max_size' => 10],
		'meituan'    => ['name' => '美团创作图床',    'max_size' => 10],
		'suning'     => ['name' => '苏宁易购图床',    'max_size' => 10],
		'meipai'     => ['name' => '美拍网图床',      'max_size' => 10],
		'alipay'     => ['name' => '支付宝图床',      'max_size' => 10],
		'youzan'     => ['name' => '有赞图床',       'max_size' => 10],
		'imgw'       => ['name' => '图网图床',       'max_size' => 30],
		'xwyue'      => ['name' => '星跃图床',       'max_size' => 20],
		'keye'       => ['name' => '珂艺云图床',      'max_size' => 100],
		'shaitu'     => ['name' => '晒图图床',       'max_size' => 10],
		'521'        => ['name' => '521图床',        'max_size' => 10],
		'32cha'      => ['name' => '三二查图床',      'max_size' => 2],
		'guaigua'    => ['name' => '乖乖图床',       'max_size' => 10],
	];
}

/**
 * 为接口清单中「缺少开关记录」的接口补一条默认关闭的记录（幂等）
 *
 * 只做补齐，绝不修改任何已存在的记录——已存在就代表那是管理员的设置。
 * upgrade 时调用它，效果就是：新增接口默认关闭，原有接口开关原样保留。
 *
 * 写入值取自 api_default_enable()：只有 local 为 '1'，其余一律 '0'。
 * 新增的第三方接口必须由管理员显式开启，绝不能在升级后凭空对外可用。
 *
 * 性能：优先用调用方已加载的 $conf 在内存里算出缺失项，只对真正缺失的
 * 记录发 INSERT。全部记录齐备时零查询——本函数会在每个请求中执行。
 *
 * @param object     $DB   数据库对象（需支持 query_prepared）
 * @param array|null $conf 已加载的配置（传入可避免逐条查库）
 * @param array      $keys 接口标识列表；为空时取 get_api_config()
 * @return int 实际新增的记录数
 */
function ensure_api_config_rows($DB, ?array $conf = null, array $keys = []) {
	if(!is_object($DB) || !method_exists($DB, 'query_prepared')) return 0;
	if(empty($keys)) {
		$keys = array_keys(get_api_config());
	}

	// 先筛出确实没有记录的接口，避免对已有记录做无谓的写操作
	$missing = [];
	foreach($keys as $key) {
		$key = (string)$key;
		if($key === '') continue;
		$cfgKey = 'api_' . $key . '_enable';
		if(is_array($conf)) {
			if(isset($conf[$cfgKey])) continue;   // 内存已知存在
		} else {
			// 未提供 $conf 时退回逐条查库
			$row = $DB->get_row_prepared("SELECT `main` FROM eecms_config WHERE `name` = ?", 's', [$cfgKey]);
			if($row) continue;
		}
		$missing[$cfgKey] = api_default_enable($key);
	}
	if(empty($missing)) return 0;

	$added = 0;
	foreach($missing as $cfgKey => $defaultVal) {
		// INSERT IGNORE：并发请求同时补齐时不会报错，也不会覆盖已有值
		$ok = $DB->query_prepared(
			"INSERT IGNORE INTO eecms_config (`name`, `main`) VALUES (?, ?)",
			'ss',
			[$cfgKey, $defaultVal]
		);
		if($ok !== false) $added++;
	}
	return $added;
}

/**
 * 列出接口清单中「相对某个基线」新增的接口标识
 *
 * 用于升级场景：新版本多出来的接口需要补一条关闭状态的记录，
 * 而旧接口的开关是管理员的资产，绝不能因为一次升级被重置。
 *
 * 基线取站点自己记录的「已知接口快照」（见 record_known_api_keys），
 * 因此这里不需要手工维护任何版本号与接口的对应关系。
 *
 * @param array $known 已知接口快照（老站点升级前就在清单里的接口）
 * @param array $all   当前版本的全部接口；为空时取 get_api_config()
 * @return array 相对基线新增的接口标识
 */
function api_new_keys_since(array $known, array $all = []): array {
	if(empty($all)) $all = array_keys(get_api_config());
	$knownMap = [];
	foreach($known as $k) $knownMap[(string)$k] = true;

	$new = [];
	foreach($all as $k) {
		$k = (string)$k;
		if($k === '') continue;
		if(!isset($knownMap[$k])) $new[] = $k;
	}
	return $new;
}

/**
 * 记住当前版本的接口清单（快照），供下次升级判断「哪些是新增的」
 *
 * 只在快照缺失或不一致时写一次，正常请求零写入。
 * 不能拿 install.sql 或代码里的版本号做基线——站点可能跨多个版本升级，
 * 只有它自己见过的清单才是可靠的「旧接口」边界。
 *
 * @param object     $DB
 * @param array|null $conf 已加载配置
 * @return bool 是否发生了写入
 */
function record_known_api_keys($DB, ?array $conf = null): bool {
	if(!is_object($DB) || !method_exists($DB, 'query_prepared')) return false;

	$keys = array_map('strval', array_keys(get_api_config()));
	sort($keys);
	$snapshot = implode(',', $keys);
	$name     = 'api_known_keys';

	if(is_array($conf) && isset($conf[$name]) && (string)$conf[$name] === $snapshot) {
		return false;   // 快照已是最新，零写入
	}
	if(!is_array($conf)) {
		$row = $DB->get_row_prepared("SELECT `main` FROM eecms_config WHERE `name` = ?", 's', [$name]);
		if($row && (string)$row['main'] === $snapshot) return false;
	}

	$DB->query_prepared(
		"INSERT INTO eecms_config (`name`, `main`) VALUES (?, ?)
		 ON DUPLICATE KEY UPDATE `main` = VALUES(`main`)",
		'ss',
		[$name, $snapshot]
	);
	return true;
}
