<?php
/**
 * @file member.php
 * @description 管理员登录态校验，解析 admin_token cookie 并验证会话
 * @author AI
 * @version 1.4.0
 * @date 2026-08-04
 */
declare(strict_types=1);

if(!defined('IN_CRONLITE'))exit();

$clientip=isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

// 兼容PHP8：确保 $password_hash 已定义
if(!isset($password_hash)) $password_hash = '';

// 历史版本曾用不同 path 写过 admin_token（如 /admin/），浏览器会同时保留多份同名 Cookie。
// 只读 $_COOKIE 时 PHP 只取最后一份，若那份是旧值就会一直校验失败——表现为"登录后刷新仍停在登录页"。
// 因此这里遍历原始 Cookie 头，逐个校验，任一有效即视为已登录。
$adminTokenCandidates = [];
if(isset($_COOKIE["admin_token"])) {
	$adminTokenCandidates[] = (string)$_COOKIE['admin_token'];
}
if(!empty($_SERVER['HTTP_COOKIE'])) {
	foreach(explode(';', (string)$_SERVER['HTTP_COOKIE']) as $__ck) {
		$__pos = strpos($__ck, '=');
		if($__pos === false) continue;
		if(trim(substr($__ck, 0, $__pos)) !== 'admin_token') continue;
		$__val = trim(substr($__ck, $__pos + 1));
		if($__val !== '' && !in_array($__val, $adminTokenCandidates, true)) {
			$adminTokenCandidates[] = $__val;
		}
	}
}
unset($__ck, $__pos, $__val);

foreach($adminTokenCandidates as $__token) {
	$token = authcode(daddslashes($__token), 'DECODE', SYS_KEY);
	$parts = explode("\t", $token);
	$user = isset($parts[0]) ? $parts[0] : '';
	$sid  = isset($parts[1]) ? $parts[1] : '';
	// 会话令牌使用 hash_hmac('sha256')，禁止 MD5/SHA1
	$session = hash_hmac('sha256', $conf['admin_user'].$conf['admin_pwd'], SYS_KEY);
	if($user === $conf['admin_user'] && hash_equals($session, $sid)) {
		$islogin = 1;
		break;
	}
}
unset($__token, $token, $parts, $user, $sid, $session);
?>