<?php
/**
 * @file changelog.php
 * @description 后台在线更新页面：版本检查 + 更新日志 + 一键在线升级，
 *              版本与更新包由受控更新服务下发，并提供手动上传更新包作为兜底通道。
 * @author AI
 * @version 1.6.3
 * @date 2026-11-19
 */
declare(strict_types=1);

ini_set("display_errors", 0);
require __DIR__ . '/../inc/core/lang.php';
require __DIR__ . '/../inc/core/common.php';
require __DIR__ . '/../inc/core/icon.php';
if(!isset($islogin) || $islogin!=1) exit('<script>parent.location.href="login.php";</script>');

require_once __DIR__ . '/../inc/core/remote_update.php';

// 首次进入时确保安装密钥已生成（32 位大写字母+数字），并作为实例标识上报
remote_get_install_key($DB);
// 心跳：距上次上报满 24 小时才真正发请求，失败不影响页面
remote_report_heartbeat($DB);

// 更新检测结果缓存有效期
define('UPDATE_CACHE_TTL', 1800);          // 会话缓存 30 分钟

// 下载请求 UA
define('UPDATE_UA', 'MTXTCUI3-Updater/' . (defined('APP_VERSION') ? APP_VERSION : '1.0'));



/**
 * 读会话级缓存
 *
 * 缓存的是最近一次探测/详情结果，命中即跳过全部网络请求。
 * 落在 temp_update/：该目录已被 Web 层拦截且不入版本库，不新增暴露面。
 *
 * @return array|null 命中返回缓存数据，未命中/过期/损坏返回 null
 */
function update_cache_read(): ?array
{
    $path = ROOT . 'temp_update/update_session.json';
    if(!is_file($path)) return null;
    $raw = @file_get_contents($path);
    if($raw === false) return null;
    $data = json_decode($raw, true);
    if(!is_array($data) || !isset($data['ts']) || !isset($data['remote'])) return null;
    if(time() - (int)$data['ts'] > UPDATE_CACHE_TTL) return null;
    return $data;
}

/**
 * 写会话级缓存（先写临时文件再 rename，避免并发读到半个 JSON）
 */
function update_cache_write(array $remote): void
{
    $dir = ROOT . 'temp_update';
    if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return;

    $payload = json_encode(
        ['ts' => time(), 'remote' => $remote],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if($payload === false) return;

    $tmp = $dir . '/.update_session.' . bin2hex(random_bytes(4)) . '.tmp';
    if(@file_put_contents($tmp, $payload) === false) return;
    @rename($tmp, $dir . '/update_session.json');
}

/**
 * 清空缓存（点「重新检查」时强制刷新）
 */
function update_cache_clear(): void
{
    @unlink(ROOT . 'temp_update/update_session.json');
}


/**
 * 远程内容字段值净化
 *
 * 只做类型收敛与长度截断，HTML 转义交给渲染层（PHP htmlspecialchars / JS escapeHtml）。
 *
 * @param mixed $value 原始值
 * @param int   $max   最大字符数，0 表示不限制
 */
function remote_str($value, int $max = 0): string
{
    if($value === null || is_array($value) || is_object($value)) return '';
    if(is_bool($value)) return $value ? '1' : '';
    $s = trim((string)$value);
    if($max > 0 && mb_strlen($s, 'UTF-8') > $max) {
        $s = mb_substr($s, 0, $max, 'UTF-8');
    }
    return $s;
}

// ============================================================
// 版本检测
// ============================================================













// ============================================================
// 下载与校验
// ============================================================

/**
 * 构造下载候选列表
 *
 * 更新包地址由受控更新服务下发，直接使用即可，不再做多源镜像替换。
 */
function update_download_candidates(array $rv): array
{
    $url = trim((string)($rv['download_url'] ?? ''));
    if($url === '') {
        return [];
    }
    return [['key' => 'primary', 'url' => $url]];
}

/**
 * 候选去重
 */
function update_dedup_candidates(array $cands): array
{
    $seen = [];
    $out  = [];
    foreach($cands as $c) {
        if(isset($seen[$c['url']])) continue;
        $seen[$c['url']] = true;
        $out[] = $c;
    }
    return $out;
}

/**
 * 探测可用下载地址
 *
 * 使用分段请求（仅取文件开头 1KB）判断可用性，比完整请求更轻量。
 *
 * 各候选按优先级错开启动，避免多个地址同时下载抢占带宽；
 * 首个通过校验的地址即作为下载来源。
 *
 * @param array $cands      候选（update_download_candidates 的返回值）
 * @param int   $expectSize 期望总大小，0 表示不校验
 * @return array 按完成先后排序的可用候选
 */
function update_probe_download(array $cands, int $expectSize): array
{
    if(empty($cands)) return [];

    $mh = curl_multi_init();
    if($mh === false) return $cands;

    $handles = [];   // spl_object_id => ['cand'=>..., 'size'=>int]
    $active  = [];
    $passed  = [];
    $pending = $cands;
    $started = 0;
    $t0      = microtime(true);
    $running = null;

    $STAGGER  = 0.6;   // 每个候选的启动间隔（秒）
    $HARD_CAP = 20.0;  // 整体上限，避免慢源把页面拖住

    while(true) {
        // 按错开的时间启动候选
        while(!empty($pending)) {
            $delay = $started * $STAGGER;
            if(microtime(true) - $t0 < $delay) break;

            $cand = array_shift($pending);
            $ch = curl_init($cand['url']);
            if($ch === false) { $started++; continue; }

            $meta = ['cand' => $cand, 'size' => 0];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER    => true,
                CURLOPT_RANGE             => '0-1023',
                CURLOPT_FOLLOWLOCATION    => true,
                CURLOPT_MAXREDIRS         => 5,
                CURLOPT_TIMEOUT_MS        => 15000,
                CURLOPT_CONNECTTIMEOUT_MS => 5000,
                CURLOPT_USERAGENT         => UPDATE_UA,
                CURLOPT_HEADERFUNCTION    => function($c, $line) use (&$meta) {
                    // 从 Content-Range / Content-Length 推出文件总大小
                    if(preg_match('#^content-range:\s*bytes\s+\d+-\d+/(\d+)#i', trim($line), $m)) {
                        $meta['size'] = (int)$m[1];
                    } elseif(preg_match('#^content-length:\s*(\d+)#i', trim($line), $m)) {
                        if($meta['size'] === 0) $meta['size'] = (int)$m[1];
                    }
                    return strlen($line);
                },
            ]);
            curl_setup_ssl($ch);
            curl_multi_add_handle($mh, $ch);

            $id = spl_object_id($ch);
            $handles[$id] = ['cand' => $cand, 'ch' => $ch];
            $active[$id]  = $meta;
            $started++;
        }

        curl_multi_exec($mh, $running);

        while(($info = curl_multi_info_read($mh)) !== false) {
            if(($info['msg'] ?? 0) !== CURLMSG_DONE) continue;

            $ch = $info['handle'];
            $id = spl_object_id($ch);
            if(!isset($handles[$id])) continue;

            $http  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $bytes = (int)curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
            $meta  = $active[$id] ?? ['cand' => $handles[$id]['cand'], 'size' => 0];

            $ok = in_array($http, [200, 206], true) && $bytes > 0;
            if($ok && $expectSize > 0 && $meta['size'] > 0 && $meta['size'] !== $expectSize) {
                $ok = false; // 大小不符，多半是错误页或旧包
            }
            if($ok) $passed[] = $handles[$id]['cand'];

            curl_multi_remove_handle($mh, $ch);
            unset($handles[$id], $active[$id]);
        }

        if(!empty($passed)) break;                                  // 已有可用源，立即停止探测
        if(empty($handles) && empty($pending)) break;               // 全部失败
        if(microtime(true) - $t0 > $HARD_CAP) break;                 // 兜底

        if($running > 0) curl_multi_select($mh, 0.1);
    }

    // 清理仍在进行的请求
    foreach($handles as $h) {
        curl_multi_remove_handle($mh, $h['ch']);
    }
    curl_multi_close($mh);

    return $passed;
}

/**
 * 从候选列表下载更新包并校验
 *
 * @param array  $cands      候选（按优先级）
 * @param string $dest       落盘路径
 * @param int    $expectSize 期望大小，0 表示不校验
 * @param string $expectSha  期望 SHA-256，空表示不校验
 * @return array{ok:bool, msg:string, source:string}
 */
function update_download_package(array $cands, string $dest, int $expectSize, string $expectSha): array
{
    if(empty($cands)) {
        return ['ok' => false, 'msg' => '没有可用的下载源', 'source' => ''];
    }

    $lastErr = '';
    foreach($cands as $cand) {
        $fp = @fopen($dest, 'wb');
        if($fp === false) {
            return ['ok' => false, 'msg' => '无法写入临时文件，请检查目录权限', 'source' => ''];
        }

        $ch = curl_init($cand['url']);
        if($ch === false) {
            fclose($fp);
            continue;
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE              => $fp,   // 边下边写，不在内存中保留整个安装包
            CURLOPT_FOLLOWLOCATION    => true,
            CURLOPT_MAXREDIRS         => 5,
            CURLOPT_TIMEOUT           => 300,
            CURLOPT_CONNECTTIMEOUT    => 10,
            CURLOPT_USERAGENT         => UPDATE_UA,
            // 速度过慢时自动放弃当前地址，改试下一个
            CURLOPT_LOW_SPEED_LIMIT   => 10240,
            CURLOPT_LOW_SPEED_TIME    => 15,
        ]);
        curl_setup_ssl($ch);
        $ok   = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = (string)curl_error($ch);
        fclose($fp);

        if($ok === false || !in_array($http, [200, 206], true)) {
            $lastErr = $cand['key'] . ' 下载失败' . ($err !== '' ? '：' . $err : '（HTTP ' . $http . '）');
            @unlink($dest);
            continue;
        }

        clearstatcache(true, $dest);
        $size = (int)@filesize($dest);

        if($expectSize > 0 && $size !== $expectSize) {
            $lastErr = $cand['key'] . ' 包体大小不符（' . $size . ' ≠ ' . $expectSize . '）';
            @unlink($dest);
            continue;
        }
        if($size < 1024) {
            $lastErr = $cand['key'] . ' 返回内容不是有效压缩包';
            @unlink($dest);
            continue;
        }

        // 探测通过不等于包体完整，落盘后必须再算一次 SHA-256
        if($expectSha !== '') {
            $hash = @hash_file('sha256', $dest);
            if($hash === false || !hash_equals(strtolower($expectSha), strtolower($hash))) {
                $lastErr = $cand['key'] . ' 校验失败（SHA-256 不匹配）';
                @unlink($dest);
                continue;
            }
        }

        return ['ok' => true, 'msg' => '', 'source' => $cand['key']];
    }

    return ['ok' => false, 'msg' => $lastErr !== '' ? $lastErr : '所有下载源均不可用', 'source' => ''];
}

/**
 * 获取远程更新信息（版本 + 附件 + 更新日志）
 *
 * 走受控更新服务：check_update.php 失败时回退 version.json。
 *
 * @param bool $withChangelog 是否抓取更新日志。升级流程传 false 省一次请求。
 * @return array{ok:bool, version:?array, changelog:?array, remote_content:?array, error?:string, source?:string}
 */
function fetch_remote_update_info(bool $withChangelog = true): array
{
    global $DB;

    $result = [
        'ok'             => false,
        'version'        => null,
        'changelog'      => null,
        'remote_content' => null,
        'source'         => 'remote',
    ];

    require_once __DIR__ . '/../inc/core/remote_update.php';

    $check = remote_check_update($DB, get_local_version());
    if(empty($check['ok'])) {
        $result['error'] = '远程更新服务不可达，请检查服务器网络后重试';
        return $result;
    }

    $info = $check['data'];
    $latest = (string)($info['latest_version'] ?? '');
    if($latest === '') {
        $result['error'] = '远程更新服务返回的版本信息不完整';
        return $result;
    }

    // 远端对已暂停实例会把 latest_version 冻结为实例自身版本、download_url 置空，
    // 因此这里拿到空下载地址即代表「无需更新」，不是错误
    $downloadUrl = (string)($info['download_url'] ?? '');
    $result['version'] = [
        'latest_version'  => $latest,
        'release_date'    => (string)($info['release_date'] ?? ''),
        'release_name'    => (string)($info['latest_version'] ?? ''),
        'download_url'    => $downloadUrl,
        'signature'       => (string)($info['signature'] ?? ''),
        'package_size'    => (int)($info['package_size'] ?? $info['size'] ?? 0),
        'package_name'    => (string)($info['package_name'] ?? ''),
        'tag'             => $latest,
        'min_php_version' => (string)($info['min_php_version'] ?? ''),
        'is_major'        => !empty($info['is_major']),
        'previous'        => $info['previous'] ?? null,
        'package_type'    => (string)($info['package_type'] ?? 'update'),
        '_body'           => '',
    ];
    $result['remote_content'] = $info['remote'] ?? null;
    $result['ok'] = true;

    if($withChangelog) {
        // 下发完整版本数组（含 version/date/items），前端按版本翻页展示全部历史，
        // 只给单版 items 会让「最新版无条目」时看不到任何历史记录
        $logs = remote_fetch_changelog();
        if(!empty($logs)) {
            $result['changelog'] = $logs;
        }
    }

    return $result;
}




/**
 * 获取本地版本号
 *
 * 唯一来源是 inc/core/common.php 里的 APP_VERSION，不再读站点根目录的 version.json。
 *
 * 为什么从文件读而不是直接用常量：
 * 常量在请求开始时已由 inc/core/common.php 定义。升级请求正是「先加载旧常量 →
 * 换入新源码 → 再读版本号」，此刻内存里的 APP_VERSION 还是旧的，
 * 直接取常量会让升级结果显示成升级前的版本号。改读磁盘上的 common.php，
 * 拿到的永远是当前真实代码的版本，升级前后都正确。
 *
 * @return string
 */
function get_local_version(): string
{
    static $cache = [];   // 'mtime:size' => version，避免同一次请求重复解析

    $file = ROOT . 'inc/core/common.php';
    $stat = @stat($file);
    if($stat !== false) {
        $key = $stat['mtime'] . ':' . $stat['size'];
        if(isset($cache[$key])) return $cache[$key];
        $src = @file_get_contents($file);
        if($src !== false
           && preg_match("/define\\(\\s*'APP_VERSION'\\s*,\\s*'([0-9A-Za-z.\\-_]+)'\\s*\\)/", $src, $m)) {
            return $cache[$key] = $m[1];
        }
    }
    // 文件缺失或格式异常时回退常量，保证页面不会因读不到版本号而报错
    return defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0';
}

/**
 * 规范化版本号：去除预发布后缀（-dev/-alpha/-beta/-rc 等）
 * 用于版本比较时忽略开发版/预发布版标识，避免 1.3.10-dev 与 1.3.10 误判为不同版本
 *
 * @param string $ver 原始版本号（如 1.3.10-dev）
 * @return string 规范化后的版本号（如 1.3.10）
 */
function normalize_version(string $ver): string
{
    return preg_replace('/-([a-zA-Z]+).*$/', '', $ver);
}

/**
 * 全量备份应用根目录
 *
 * 只产出一份带时间戳的归档 backup/files_<时间戳>.zip，它构成可精确定位的「回退点」。
 *
 * 不再额外复制一份 backup/bf.zip：那只是同一内容的第二份副本，白白占掉一倍空间
 * （本项目内无任何代码读取它），共享主机配额紧张时足以压垮站点。
 * 旧版本遗留的 bf.zip 会在 prune_old_backups() 中清掉。
 *
 * 排除目录：backup/、logs/、.git/、temp_update/、node_modules/、.env/
 * 排除文件：config.php（数据库配置）、.user.ini（宝塔防跨站）、
 *           .well-known（ACME 验证）、*.bak 等备份/临时文件
 * 目的：备份用于更新失败回退，但不得包含数据库凭据/Cookie 等敏感数据，
 *      也不包含面板/服务器生成、与项目无关的文件（避免回退覆盖失败）
 *      （backup/ 虽已被 Web 层拦截，仍应纵深防御）
 *
 * @param string $stamp  时间戳（Ymd_His），空则取当前时间
 * @param string $prefix 文件名前缀，回退前快照用 pre_rollback_files
 * @return array{ok:bool, path:?string, name?:string, size?:int, error?:string}
 */
function create_backup_zip(string $stamp = '', string $prefix = 'files'): array
{
    $backupDir = ROOT . 'backup';
    if(!is_dir($backupDir) && !@mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
        return ['ok' => false, 'path' => null, 'error' => '无法创建 backup 目录'];
    }

    $stamp       = $stamp !== '' ? $stamp : date('Ymd_His');
    $archiveName = $prefix . '_' . $stamp . '.zip';
    $archivePath = $backupDir . '/' . $archiveName;

    $zip = new ZipArchive();
    if($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'path' => null, 'error' => '无法创建备份压缩包'];
    }

    // 排除目录
    $excludeDir = ['backup', 'logs', '.git', 'temp_update', 'node_modules', '.env'];
    // 排除敏感/临时文件（正则，匹配相对路径）
    // 注意：.manifest.json 必须进备份——它是「哪些文件由升级包写入」的唯一依据，
    // 缺少它就无法在回退时判断并清理回退点之后新增的文件，会留下新旧混杂的站点。
    $excludeFile = [
        '#^config\.php$#i',            // 数据库配置（凭据）
        '#(^|/)\.user\.ini$#i',        // 宝塔/服务器防跨站文件，不属于项目源码
        '#(^|/)\.well-known(/|$)#i',   // ACME 验证目录，由服务器/证书工具管理
        '#(^|/)\.(DS_Store|ftpquota)$#i',
        '#(^|/)Thumbs\.db$#i',
        '#(^|/)error_log$#i',
        '#\.upd_[0-9a-f]+\.(new|old)$#i', // 原子升级中间文件
        '#\.(bak|backup|old|orig|tmp|swp|save|~)$#i', // 备份/临时文件
        '#\.(log|jsonl)$#i',           // 运行/开发日志
        '#\.sql$#i',                   // 数据库转储（体积大，且已单独备份）
    ];

    $iter = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator(ROOT, RecursiveDirectoryIterator::SKIP_DOTS),
            function($file, $key, $iter) use ($excludeDir, $excludeFile) {
                $relPath = substr((string)$file->getPathname(), strlen(ROOT));
                $relPath = ltrim($relPath, '/\\');
                $topDir  = explode('/', str_replace('\\', '/', $relPath))[0];
                if(in_array($topDir, $excludeDir, true)) {
                    return false;
                }
                // 目录自身放行（递归遍历需要），文件做精确匹配
                if($file->isFile()) {
                    $normPath = str_replace('\\', '/', $relPath);
                    foreach($excludeFile as $rule) {
                        if(preg_match($rule, $normPath)) {
                            return false;
                        }
                    }
                }
                return true;
            }
        ),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach($iter as $file) {
        if(!$file->isFile()) continue;
        $relPath = substr((string)$file->getPathname(), strlen(ROOT));
        // 统一为 ZIP 标准的正斜杠分隔符
        $relPath = str_replace('\\', '/', $relPath);
        $relPath = ltrim($relPath, '/');
        $zip->addFile((string)$file->getPathname(), $relPath);
    }

    $zip->close();

    clearstatcache(true, $archivePath);
    return [
        'ok'   => true,
        'path' => $archivePath,
        'name' => $archiveName,
        'size' => (int)@filesize($archivePath),
    ];
}

// ============================================================
// 数据库备份与回退
// ============================================================

/**
 * 执行长耗时更新任务前放宽执行时限
 *
 * 全量备份 + 解压 + 逐文件换入在慢磁盘或大站点上可能超过 PHP 默认 30s，
 * 被强制中断会留下半新半旧状态，比直接失败更糟。开启 ignore_user_abort
 * 保证浏览器断开（用户关页/网络抖动）时任务仍能跑完。
 */
function update_relax_limits(): void
{
    @set_time_limit(300);
    @ignore_user_abort(true);
}

/**
 * 获取更新任务互斥锁（非阻塞）
 *
 * 两次点击「一键更新」或两个管理员同时操作会互相踩：A 正在换入时 B 开始备份并删文件。
 * 用 temp_update/update.lock 上的排他锁串行化，拿不到锁立即返回而不是排队等待。
 *
 * @return resource|null 成功返回锁句柄（需在结束时调用 update_unlock），失败返回 null
 */
function update_try_lock()
{
    $dir = ROOT . 'temp_update';
    if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return null;
    }
    $fp = @fopen($dir . '/update.lock', 'c');
    if(!$fp) return null;
    if(!@flock($fp, LOCK_EX | LOCK_NB)) {
        @fclose($fp);
        return null;
    }
    return $fp;
}

/**
 * 释放更新任务互斥锁
 *
 * @param resource|null $fp update_try_lock() 的返回值
 */
function update_unlock($fp): void
{
    if(is_resource($fp)) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

/**
 * 刷新 OPcache，让换入/回滚后的新文件立即生效
 *
 * 生产环境常开启 opcache（宝塔默认开启）。文件虽已替换，但 PHP 仍会执行缓存里的
 * 旧字节码，表现为「提示更新成功，页面还是旧代码」，回滚后同样不生效。
 * 优先按文件精确失效（影响面最小），失败时回退整站 reset。
 *
 * @param string[] $relPaths 相对站点根目录的路径，为空时执行整站 reset
 * @return string 供步骤展示的结果说明
 */
function update_flush_opcache(array $relPaths = []): string
{
    if(!function_exists('opcache_invalidate') && !function_exists('opcache_reset')) {
        return '';
    }
    $root = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR;
    $done = 0;
    if(function_exists('opcache_invalidate')) {
        foreach($relPaths as $rel) {
            $abs = $root . str_replace('/', DIRECTORY_SEPARATOR, ltrim((string)$rel, '/'));
            if(is_file($abs) && @opcache_invalidate($abs, true)) $done++;
        }
    }
    if($done === 0 && function_exists('opcache_reset')) {
        @opcache_reset();
        return 'OPcache 已整站刷新';
    }
    return $done > 0 ? 'OPcache 已刷新 ' . $done . ' 个文件' : '';
}

/**
 * 取出 DB 类内部持有的原始连接
 *
 * 不新建连接：新连接可能落到不同的库或权限，导出的内容会与站点实际读写的不一致。
 *
 * @return mysqli|PDO|null
 */
function db_link()
{
    global $DB;
    if(!is_object($DB) || !isset($DB->link) || !is_object($DB->link)) return null;
    $link = $DB->link;
    if($link instanceof mysqli || $link instanceof PDO) return $link;
    return null;
}

/**
 * 把单个字段值渲染为 SQL 字面量
 *
 * 数值列直接输出（避免 '0123' 这类前导零被当成字符串再转回时丢零），
 * 二进制列输出十六进制字面量，其余统一用 real_escape_string 转义。
 *
 * @param mysqli $link
 * @param mixed  $value
 * @param object $field mysqli_fetch_fields() 的元素
 */
function db_literal(mysqli $link, $value, $field): string
{
    if($value === null) return 'NULL';

    $numeric = [
        MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_LONGLONG,
        MYSQLI_TYPE_INT24, MYSQLI_TYPE_YEAR, MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE,
        MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL,
    ];
    if(in_array((int)$field->type, $numeric, true)) {
        return (string)$value;
    }

    // 仅真正的二进制列（charsetnr=63）用十六进制，TEXT 也属 BLOB 类型但需按文本转义
    $blob = [MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_BLOB];
    if(in_array((int)$field->type, $blob, true) && (int)$field->charsetnr === 63) {
        $bin = (string)$value;
        return $bin === '' ? "''" : '0x' . bin2hex($bin);
    }

    return "'" . mysqli_real_escape_string($link, (string)$value) . "'";
}

/**
 * 导出当前数据库到 backup/db_<时间戳>.sql
 *
 * 采用纯 PHP 逐表导出而非调用 mysqldump：后者在共享主机上普遍被 disable_functions，
 * 一旦不可用就等于没有数据库回退能力。
 *
 * 产物格式约定（回退解析器依赖）：
 *   ① 表结构语句压成单行，避免换行参与语句切分；
 *   ② 字符串值全部经 real_escape_string 转义，换行变为字面 \n，值内不会出现真实换行；
 *   ③ 每条语句以 ";\n" 结尾。
 * 因此可按 ";\n" 安全切分，不会把值里的分号误当语句边界。
 *
 * @return array{ok:bool, path:?string, name?:string, size?:int, tables?:int, rows?:int, error?:string}
 */
function create_db_backup(string $stamp = '', string $prefix = 'db'): array
{
    $link = db_link();
    if($link === null) {
        return ['ok' => false, 'path' => null, 'error' => '未取得数据库连接，无法备份数据库'];
    }
    if(!($link instanceof mysqli)) {
        return ['ok' => false, 'path' => null, 'error' => '当前数据库驱动不支持自动导出（仅支持 MySQL）'];
    }

    $backupDir = ROOT . 'backup';
    if(!is_dir($backupDir) && !@mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
        return ['ok' => false, 'path' => null, 'error' => '无法创建 backup 目录'];
    }

    $stamp = $stamp !== '' ? $stamp : date('Ymd_His');
    $name  = $prefix . '_' . $stamp . '.sql';
    $path  = $backupDir . '/' . $name;

    $fp = @fopen($path, 'wb');
    if($fp === false) {
        return ['ok' => false, 'path' => null, 'error' => '无法写入数据库备份文件，请检查 backup 目录权限'];
    }

    $tableCount = 0;
    $rowCount   = 0;
    $error      = '';

    fwrite($fp, "-- MTXTCUI3 数据库备份\n-- 生成时间: " . date('c') . "\n");
    fwrite($fp, "SET NAMES utf8mb4;\n");
    fwrite($fp, "SET FOREIGN_KEY_CHECKS=0;\n");

    $tablesRes = mysqli_query($link, 'SHOW TABLES');
    if($tablesRes === false) {
        fclose($fp);
        @unlink($path);
        return ['ok' => false, 'path' => null, 'error' => '读取数据表列表失败：' . mysqli_error($link)];
    }
    $tableList = [];
    while($row = mysqli_fetch_array($tablesRes, MYSQLI_NUM)) {
        $tableList[] = (string)$row[0];
    }
    mysqli_free_result($tablesRes);

    foreach($tableList as $table) {
        $quoted = '`' . str_replace('`', '``', $table) . '`';

        $createRes = mysqli_query($link, 'SHOW CREATE TABLE ' . $quoted);
        if($createRes === false) {
            $error = '读取表结构失败（' . $table . '）';
            break;
        }
        $createRow = mysqli_fetch_array($createRes, MYSQLI_NUM);
        mysqli_free_result($createRes);
        if(!$createRow || !isset($createRow[1])) {
            $error = '表结构为空（' . $table . '）';
            break;
        }

        // 压成单行：多行 DDL 会让 ";\n" 切分把建表语句截断
        $createSql = preg_replace('/\s+/', ' ', (string)$createRow[1]);

        fwrite($fp, "\n-- 表结构: {$table}\n");
        fwrite($fp, 'DROP TABLE IF EXISTS ' . $quoted . ";\n");
        fwrite($fp, $createSql . ";\n");
        $tableCount++;

        $dataRes = mysqli_query($link, 'SELECT * FROM ' . $quoted);
        if($dataRes === false) {
            $error = '读取表数据失败（' . $table . '）';
            break;
        }
        $fields = mysqli_fetch_fields($dataRes);

        // 分批写入，单条 INSERT 控制在 100 行，既省内存也避免超 max_allowed_packet
        $batch = [];
        while($dataRow = mysqli_fetch_row($dataRes)) {
            $values = [];
            foreach($dataRow as $idx => $val) {
                $values[] = db_literal($link, $val, $fields[$idx]);
            }
            $batch[] = '(' . implode(',', $values) . ')';
            $rowCount++;

            if(count($batch) >= 100) {
                fwrite($fp, 'INSERT INTO ' . $quoted . ' VALUES ' . implode(',', $batch) . ";\n");
                $batch = [];
            }
        }
        if(!empty($batch)) {
            fwrite($fp, 'INSERT INTO ' . $quoted . ' VALUES ' . implode(',', $batch) . ";\n");
            $batch = [];
        }
        mysqli_free_result($dataRes);
    }

    fclose($fp);

    if($error !== '') {
        @unlink($path);
        return ['ok' => false, 'path' => null, 'error' => $error];
    }

    clearstatcache(true, $path);
    return [
        'ok'     => true,
        'path'   => $path,
        'name'   => $name,
        'size'   => (int)@filesize($path),
        'tables' => $tableCount,
        'rows'   => $rowCount,
    ];
}

/**
 * 把 SQL 备份切分为可逐条执行的语句
 *
 * @param string $sql
 * @return string[]
 */
function split_sql_statements(string $sql): array
{
    $sql = str_replace("\r\n", "\n", $sql);

    // 丢弃整行注释：注释里若含分号会干扰切分
    $kept = [];
    foreach(explode("\n", $sql) as $line) {
        if(strpos(ltrim($line), '--') === 0) continue;
        $kept[] = $line;
    }

    $out = [];
    foreach(preg_split('/;\s*\n/', implode("\n", $kept)) as $part) {
        $part = trim($part);
        if($part !== '') $out[] = $part;
    }
    return $out;
}

/**
 * 用 SQL 备份覆盖当前数据库
 *
 * 目标状态是「与备份时刻完全一致」，所以先 DROP 现有全部表再按备份重建：
 * 若只覆盖同名的表，备份之后新增的表会残留，旧代码可能读到它并报错。
 *
 * DDL 在 MySQL 中会隐式提交，事务无法兜底，因此调用方必须先做一份当前库的安全转储。
 *
 * @param string $sqlPath 备份文件绝对路径
 * @param array  $steps   步骤记录（按引用追加）
 * @return array{ok:bool, msg:string}
 */
function restore_db_from_sql(string $sqlPath, array &$steps): array
{
    $link = db_link();
    if($link === null || !($link instanceof mysqli)) {
        return ['ok' => false, 'msg' => '数据库连接不可用，无法回退数据库'];
    }
    if(!is_file($sqlPath)) {
        return ['ok' => false, 'msg' => '数据库备份文件不存在'];
    }
    $raw = @file_get_contents($sqlPath);
    if($raw === false || trim($raw) === '') {
        return ['ok' => false, 'msg' => '数据库备份文件为空或不可读'];
    }

    $statements = split_sql_statements($raw);
    if(empty($statements)) {
        return ['ok' => false, 'msg' => '数据库备份内容无法解析'];
    }

    mysqli_query($link, 'SET FOREIGN_KEY_CHECKS=0');

    $dropped = 0;
    $tablesRes = mysqli_query($link, 'SHOW TABLES');
    if($tablesRes !== false) {
        $current = [];
        while($row = mysqli_fetch_array($tablesRes, MYSQLI_NUM)) $current[] = (string)$row[0];
        mysqli_free_result($tablesRes);
        foreach($current as $t) {
            $quoted = '`' . str_replace('`', '``', $t) . '`';
            if(mysqli_query($link, 'DROP TABLE IF EXISTS ' . $quoted)) $dropped++;
        }
    }

    $done    = 0;
    $failure = '';
    foreach($statements as $statement) {
        if(mysqli_query($link, $statement) === false) {
            $failure = mysqli_error($link) . '（语句开头：' . mb_substr($statement, 0, 80) . '）';
            break;
        }
        $done++;
    }
    mysqli_query($link, 'SET FOREIGN_KEY_CHECKS=1');

    if($failure !== '') {
        return ['ok' => false, 'msg' => '数据库回退中断：' . $failure];
    }

    $steps[] = '清理现有表 ' . $dropped . ' 个 ✓';
    $steps[] = '执行数据库语句 ' . $done . ' 条 ✓';
    return ['ok' => true, 'msg' => '数据库已回退'];
}

/**
 * 用备份 ZIP 覆盖源码目录
 *
 * 与升级的换入逻辑同构：先全量落到暂存区，再逐文件 rename 换入，失败倒序还原。
 * 额外一步是按清单删除「回退点之后由升级包新增」的文件——只覆盖不删除会留下
 * 新版本文件与旧版本代码共存的混杂站点。
 *
 * @param string $zipPath 备份 ZIP 绝对路径
 * @param array  $steps   步骤记录（按引用追加）
 * @return array{ok:bool, msg:string, steps:string[]}
 */
function restore_files_from_zip(string $zipPath, array &$steps): array
{
    if(!is_file($zipPath)) {
        return ['ok' => false, 'msg' => '源码备份包不存在', 'steps' => $steps];
    }

    $rootReal  = realpath(ROOT) ?: rtrim(ROOT, '/\\');
    $stageRoot = ROOT . 'temp_update' . DIRECTORY_SEPARATOR . 'rollback_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));

    $zip = new ZipArchive();
    if($zip->open($zipPath) !== true) {
        return ['ok' => false, 'msg' => '无法打开源码备份包', 'steps' => $steps];
    }

    $entryNames = [];
    for($i = 0; $i < $zip->numFiles; $i++) {
        $entryNames[] = (string)$zip->getNameIndex($i);
    }
    $zipPrefix = update_zip_prefix($entryNames)['prefix'];

    $staged = [];
    $skipped = 0;
    for($i = 0; $i < $zip->numFiles; $i++) {
        $rel = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        if($zipPrefix !== '' && strpos($rel, $zipPrefix) === 0) {
            $rel = substr($rel, strlen($zipPrefix));
        }
        $rel = ltrim($rel, '/');
        if($rel === '' || substr($rel, -1) === '/') continue;

        if(strpos($rel, '..') !== false || strpos($rel, "\0") !== false || preg_match('#^[A-Za-z]:#', $rel)) {
            $skipped++;
            continue;
        }
        // 备份里本就没有 config.php；受保护路径一律不覆盖，避免回退动作本身弄掉安装或凭据。
        // .manifest.json 例外：它记录"哪些文件由升级包写入"，必须随回退点还原才能判断增量文件。
        if(update_is_protected($rel) && $rel !== '.manifest.json') {
            $skipped++;
            continue;
        }

        $content = $zip->getFromIndex($i);
        if($content === false) { $skipped++; continue; }

        $stagePath = $stageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $stageDir  = dirname($stagePath);
        if(!is_dir($stageDir) && !@mkdir($stageDir, 0755, true) && !is_dir($stageDir)) { $skipped++; continue; }
        if(@file_put_contents($stagePath, $content) === false) { $skipped++; continue; }

        $staged[$rel] = $stagePath;
    }

    // 备份内的安装清单：判断"回退点之后新增了哪些文件"的依据
    $backupManifest = null;
    $manifestEntry  = $zipPrefix . '.manifest.json';
    $manifestRaw    = $zip->getFromName($manifestEntry);
    if($manifestRaw !== false) {
        $decoded = json_decode((string)$manifestRaw, true);
        if(is_array($decoded) && isset($decoded['files']) && is_array($decoded['files'])) {
            $backupManifest = $decoded;
        }
    }
    $zip->close();

    // 当前（回退前）的安装清单必须在覆盖之前读出来。
    // 换入 .manifest.json 之后读到的就是备份里的旧清单了，届时已无法区分
    // 「升级时新增的文件」与「备份时本来就有」，「回退后清理残留」会彻底失效。
    $currentManifestBefore = read_manifest();

    if(empty($staged)) {
        update_rmtree($stageRoot);
        return ['ok' => false, 'msg' => '源码备份包内容为空，已中止（站点未改动）', 'steps' => $steps];
    }
    $steps[] = '解压备份 ' . count($staged) . ' 个文件 ✓';

    // 提交：原子换入
    //
    // 单个文件换不进去不再中止整次回退。典型场景：宝塔「防跨站」生成的 .user.ini
    // 常被 chattr +i 锁定，连 rename 都会被内核拒绝；它本来就不属于项目源码、
    // 也不该被回退覆盖，为它一个文件把整次回退判失败，只会让用户反复重试、
    // 每次又多出一份安全转储，备份越堆越多。
    // 因此：锁定/只读文件原样保留并跳过，其余文件照常回退，最终在步骤里如实列出。
    $committed = [];
    $skippedLocked = [];
    foreach($staged as $rel => $stagePath) {
        $targetPath = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $targetDir  = dirname($targetPath);
        if(!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            $skippedLocked[] = $rel;
            continue;
        }
        $dirReal = realpath($targetDir);
        if($dirReal === false || strpos($dirReal, $rootReal) !== 0) {
            $skippedLocked[] = $rel;
            continue;
        }

        $oldPath = null;
        if(is_file($targetPath)) {
            $oldPath = $targetPath . '.upd_' . bin2hex(random_bytes(3)) . '.old';
            if(!@rename($targetPath, $oldPath)) {
                // 只读位是最常见、也最容易挽救的一种：去掉后重试一次
                @chmod($targetPath, 0644);
                if(!@rename($targetPath, $oldPath)) {
                    $oldPath = null;
                    $skippedLocked[] = $rel;
                    continue;
                }
            }
        }
        if(!@rename($stagePath, $targetPath)) {
            if($oldPath !== null) @rename($oldPath, $targetPath);
            $skippedLocked[] = $rel;
            continue;
        }
        $committed[] = ['target' => $targetPath, 'old' => $oldPath];
    }

    // 一个文件都没换成：说明不是个别文件被锁，而是整体不可写（目录权限/磁盘满），
    // 此时站点尚未被改动，按失败处理更诚实
    if(empty($committed) && !empty($skippedLocked)) {
        update_rmtree($stageRoot);
        return [
            'ok'    => false,
            'msg'   => '源码目录不可写，未替换任何文件（站点未改动）：'
                     . implode('、', array_slice($skippedLocked, 0, 3)),
            'steps' => $steps,
        ];
    }

    // 入口/核心文件没换成功就不是「个别文件被锁」，而是新旧代码混杂的半回退状态
    // （例如 index.php 仍是新代码、数据库已是旧结构），必须判失败以触发自动恢复
    $criticalMissed = array_values(array_intersect(
        $skippedLocked,
        ['index.php', 'header.php', 'footer.php', 'inc/core/common.php', 'admin/changelog.php']
    ));
    if(!empty($criticalMissed)) {
        foreach(array_reverse($committed) as $c) {
            if($c['old'] !== null) {
                if(is_file($c['old'])) {
                    // 先移走已换入的新文件（Windows 下 rename 不允许覆盖已存在目标），再还原旧文件
                    if(is_file($c['target'])) @unlink($c['target']);
                    @rename($c['old'], $c['target']);
                }
            } else {
                @unlink($c['target']);
            }
        }
        update_rmtree($stageRoot);
        return [
            'ok'    => false,
            'msg'   => '核心文件无法写入，已还原本次改动：' . implode('、', $criticalMissed),
            'steps' => $steps,
        ];
    }

    foreach($committed as $c) {
        if($c['old'] !== null) @unlink($c['old']);
    }
    update_rmtree($stageRoot);
    $steps[] = '还原源码文件 ' . count($committed) . ' 个 ✓';
    if(!empty($skippedLocked)) {
        $steps[] = '已跳过 ' . count($skippedLocked) . ' 个被锁定/不可写文件（保持原状）：'
                 . implode('、', array_slice($skippedLocked, 0, 5))
                 . (count($skippedLocked) > 5 ? ' 等' : '');
    }

    // 清理回退点之后新增的文件
    //
    // 必须用「还原前」的那份清单作基线：还原动作已经把 .manifest.json 换成了备份里的旧版，
    // 此刻再 read_manifest() 读到的就是备份清单本身，任何文件都会被判成「备份里本来就有」，
    // 清理逻辑会静默失效、把新版新增文件遗留在站点里。
    if($backupManifest === null) {
        $steps[] = '备份缺少安装清单，跳过增量文件清理（若有新版新增文件需手工删除）';
    } else {
        $removed = 0;
        $kept    = 0;
        if($currentManifestBefore !== null) {
            $backupFiles = $backupManifest['files'];
            foreach($currentManifestBefore['files'] as $rel => $prevHash) {
                if(isset($backupFiles[$rel])) continue;      // 备份里本来就有，已被还原覆盖
                if(update_is_protected($rel)) continue;      // 受保护路径不碰
                $abs = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if(!is_file($abs)) continue;
                $hash = @hash_file('sha256', $abs);
                if($hash === false || !hash_equals((string)$prevHash, (string)$hash)) {
                    $kept++;                                  // 用户改过，保留
                    continue;
                }
                if(@unlink($abs)) {
                    $removed++;
                    $dir = dirname($abs);
                    while(strlen($dir) > strlen($rootReal) && @rmdir($dir)) $dir = dirname($dir);
                }
            }
        }
        if($removed > 0) $steps[] = '删除回退点之后新增的文件 ' . $removed . ' 个 ✓';
        if($kept > 0)    $steps[] = '保留 ' . $kept . ' 个被手工修改的新增文件（未删除）';
        if($removed === 0 && $kept === 0) $steps[] = '无新增文件需清理 ✓';
    }
    if($skipped > 0) {
        $steps[] = '跳过 ' . $skipped . ' 个受保护/非法条目';
    }

    return ['ok' => true, 'msg' => '源码已回退到备份点', 'steps' => $steps];
}

/**
 * 列出可用回退点
 *
 * 一次更新会以同一时间戳产出 db_*.sql 与 files_*.zip，配对后即为「完整回退点」。
 * 只有其中一半时仍然列出，但由前端提示该回退点只能执行单边回退。
 *
 * @return array<int, array{stamp:string, time:string, db:?array, files:?array}>
 */
function list_backup_points(): array
{
    $dir = ROOT . 'backup';
    if(!is_dir($dir)) return [];

    $points = [];
    foreach((array)@scandir($dir) as $name) {
        if(!is_string($name) || $name === '' || $name[0] === '.') continue;
        $abs = $dir . '/' . $name;
        if(!is_file($abs)) continue;

        if(preg_match('/^db_(\d{8}_\d{6})\.sql$/', $name, $m)) {
            $points[$m[1]]['db'] = ['name' => $name, 'size' => (int)@filesize($abs)];
        } elseif(preg_match('/^files_(\d{8}_\d{6})\.zip$/', $name, $m)) {
            $points[$m[1]]['files'] = ['name' => $name, 'size' => (int)@filesize($abs)];
        }
    }

    $out = [];
    foreach($points as $stamp => $item) {
        $ts = \DateTime::createFromFormat('Ymd_His', $stamp);
        $out[] = [
            'stamp' => (string)$stamp,
            'time'  => $ts ? $ts->format('Y-m-d H:i:s') : (string)$stamp,
            'db'    => $item['db'] ?? null,
            'files' => $item['files'] ?? null,
        ];
    }
    usort($out, function($a, $b) { return strcmp($b['stamp'], $a['stamp']); });
    return $out;
}

/**
 * 清理过旧的备份，避免反复更新把磁盘占满
 *
 * 备份含全站数据与源码，单份可能达数十 MB，而共享主机配额普遍很小；
 * 磁盘写满会让站点直接不可写（会话、上传、缓存全部失败），比"备份少"更危险。
 *
 * 保留策略：最新的 KEEP 个完整回退点（db_ + files_ 同戳），以及最近 SAFETY_KEEP 组
 * pre_rollback_* 安全转储。
 *
 * @param int    $keep         保留的回退点个数（下限 2，低于 2 就失去回退意义）
 * @param int    $safetyKeep   保留的安全转储组数（下限 1）
 * @param string $protectStamp 本次刚用过的回退点，永不清理（否则回退完就把它删了）
 * @return int 删除的文件数
 */
function prune_old_backups(int $keep = 3, int $safetyKeep = 3, string $protectStamp = ''): int
{
    $keep = max(2, $keep);
    $safetyKeep = max(1, $safetyKeep);
    $dir  = ROOT . 'backup';
    if(!is_dir($dir)) return 0;

    $points = list_backup_points();          // 已按时间倒序
    $removed = 0;

    // 超出保留数的回退点整对删除，避免留下只有一半的孤儿备份
    // 本次刚用过的回退点必须保留，且先为它预留一个名额，
    // 否则它排在后面被跳过，实际会留下 keep+1 个。
    $protected = null;
    if($protectStamp !== '') {
        foreach($points as $p) {
            if($p['stamp'] === $protectStamp) { $protected = $p['stamp']; break; }
        }
    }
    $slots = max(1, $keep - ($protected !== null ? 1 : 0));
    $kept = 0;
    foreach($points as $p) {
        if($p['stamp'] === $protected) continue;
        if($kept < $slots) {
            $kept++;
            continue;
        }
        foreach(['db' => $p['db'], 'files' => $p['files']] as $item) {
            if($item === null) continue;
            if(@unlink($dir . '/' . $item['name'])) $removed++;
        }
    }

    // 安全转储同样限数
    $safety = [];
    foreach((array)@scandir($dir) as $name) {
        if(is_string($name) && preg_match('/^pre_rollback_(db|files)_(\d{8}_\d{6})\.(sql|zip)$/', $name, $m)) {
            $safety[$m[2]][] = $name;
        }
    }
    krsort($safety);
    $idx = 0;
    foreach($safety as $names) {
        $idx++;
        if($idx <= $safetyKeep) continue;
        foreach($names as $n) {
            if(@unlink($dir . '/' . $n)) $removed++;
        }
    }

    // 旧版本在每次更新时还会额外复制一份 bf.zip（== files_*.zip 的完整副本），
    // 等于每备份一次多占一倍空间，而项目内没有任何代码读取它，直接清掉。
    $legacy = $dir . '/bf.zip';
    if(is_file($legacy) && @unlink($legacy)) $removed++;

    return $removed;
}

/**
 * 建立一次更新的完整回退点（数据库 + 源码，同一时间戳配对）
 *
 * 顺序上先库后码：数据库备份体量小、失败概率高（权限、超时），
 * 先做能尽早失败，不至于白白压完几十 MB 源码才报错。
 *
 * 必须成对：只回退源码时旧代码可能缺新字段，只回退数据库时新代码可能读到
 * 已被还原掉的结构，任一边单独回退都会留下不一致状态。
 *
 * 数据库备份失败即中止更新——这正是「源码与数据库双双损坏」的高危场景，
 * 宁可不升级，也不能在没有数据库回退点的情况下继续。
 *
 * @param array $rv    远程/包内版本信息（当前未使用，保留以便后续按库版本判断）
 * @param array $steps 步骤记录（按引用追加）
 * @return array{ok:bool, msg:string, stamp?:string}
 */
function create_update_backup_point(array $rv, array &$steps): array
{
    $stamp = date('Ymd_His');

    $db = create_db_backup($stamp, 'db');
    if(!$db['ok']) {
        return [
            'ok'  => false,
            'msg' => '数据库备份失败：' . ($db['error'] ?? '未知错误')
                   . '。为避免升级后源码与数据库同时损坏却无回退点，已中止本次更新',
        ];
    }
    $steps[] = '数据库备份 → backup/' . $db['name']
             . '（' . $db['tables'] . ' 表 / ' . $db['rows'] . ' 行 / '
             . round($db['size'] / 1024, 1) . ' KB）✓';

    $files = create_backup_zip($stamp, 'files');
    if(!$files['ok']) {
        // 源码备份失败时本次更新不会继续，数据库备份成了孤立文件，顺手清掉
        @unlink($db['path']);
        return ['ok' => false, 'msg' => $files['error'] ?? '源码全量备份失败，已中止本次更新'];
    }
    $steps[] = '源码全量备份 → backup/' . $files['name']
             . '（' . round($files['size'] / 1048576, 2) . ' MB）✓';

    $pruned = prune_old_backups(3, 3, $stamp);
    if($pruned > 0) $steps[] = '清理过期备份 ' . $pruned . ' 个（保留最近 3 个回退点）';

    return ['ok' => true, 'msg' => '回退点已建立', 'stamp' => $stamp];
}


/**
 * 受保护路径（相对站点根目录）
 *
 * 语义统一为：既不允许升级包覆盖，也不允许"清理已移除文件"逻辑删除。
 * 这些路径要么含凭据、要么是运行时数据、要么是升级器自身，
 * 误动会导致掉安装 / 令牌丢失 / 丢失回滚点。
 *
 * @return string[] 路径前缀列表，以 / 结尾表示目录
 */
function update_protected_paths(): array
{
    // 注意：version.json 已列入保护。
    // 版本号的唯一来源是 inc/core/common.php 的 APP_VERSION，随源码一起更新，
    // 根目录 version.json 不再是版本来源，也不该被任何更新包写入。
    // 保护它还带来一个好处：老站点升级时不会被顺带塞进一个无用的 json 文件，
    // 已有的也会被「清理已移除文件」逻辑按清单删除。
    return [
        'config.php',      // 数据库凭据，覆盖即掉安装
        'version.json',    // 旧版的版本号产物，已废弃，不允许再写入
        '.manifest.json',  // 安装清单自身（由本程序维护，包内不可覆盖）
        '.htaccess',       // 站点安全规则
        '.git/',           // 版本库
        'backup/',         // 全量备份（回滚点）
        'temp_update/',    // 升级暂存区
        'client/',         // 更新器自身
        'config/',         // 敏感配置目录
        'logs/',           // 运行日志
        'api/v1/data/',    // v1 API 令牌库
        'api/upload/',     // 用户上传
        'api/v1/uploads/', // v1 用户上传
    ];
}

/**
 * 判断相对路径是否受保护（既不覆盖也不删除）
 *
 * 目录按前缀匹配，单文件按精确匹配——精确匹配可避免误伤
 * admin/regconfig.php 这类名称相近但完全无关的业务文件。
 *
 * @param string $relPath 相对站点根目录的路径
 * @return bool
 */
function update_is_protected(string $relPath): bool
{
    $relPath = ltrim(str_replace('\\', '/', $relPath), '/');
    if($relPath === '') return true;

    // 面板/服务器生成的文件不属于项目源码，任何层级都不允许覆盖、删除或回退
    // 典型：宝塔「防跨站」生成的 .user.ini、ACME 验证目录 .well-known
    $baseName = basename($relPath);
    if($baseName === '.user.ini') return true;
    if($relPath === '.well-known' || strpos($relPath, '.well-known/') === 0) return true;

    foreach(update_protected_paths() as $p) {
        if(substr($p, -1) === '/') {
            if(strpos($relPath, $p) === 0) return true;
        } elseif($relPath === $p) {
            return true;
        }
    }
    return false;
}

/**
 * 递归删除目录（仅用于清理升级暂存区）
 *
 * @param string $path 绝对路径
 * @return bool
 */
function update_rmtree(string $path): bool
{
    if(!is_dir($path)) return @unlink($path);
    $items = @scandir($path);
    if($items === false) return false;
    foreach($items as $item) {
        if($item === '.' || $item === '..') continue;
        $child = $path . DIRECTORY_SEPARATOR . $item;
        if(is_dir($child) && !is_link($child)) {
            update_rmtree($child);
        } else {
            @unlink($child);
        }
    }
    return @rmdir($path);
}

/**
 * 读取安装清单（记录上一次安装/升级写入了哪些文件）
 *
 * 清单是"已删除文件清理"的唯一依据：只有确认某个文件是上一次由升级包写入的，
 * 后续版本不再包含它时才敢删除，避免误删用户自行上传的图片、插件等。
 *
 * @return array{files:array<string,string>}|null 读取失败返回 null
 */
function read_manifest(): ?array
{
    $path = ROOT . '.manifest.json';
    if(!is_file($path)) return ['files' => []];
    $raw = @file_get_contents($path);
    if($raw === false) return null;
    $data = json_decode($raw, true);
    if(!is_array($data) || !isset($data['files']) || !is_array($data['files'])) {
        return ['files' => []];
    }
    return $data;
}

/**
 * 写入安装清单（原子写：先写临时文件再 rename）
 *
 * @param array<string,string> $files 相对路径 => sha256
 * @param string $version 清单对应版本号
 * @return bool
 */
function write_manifest(array $files, string $version): bool
{
    $path = ROOT . '.manifest.json';
    $tmp  = $path . '.upd_' . bin2hex(random_bytes(4)) . '.new';
    $payload = json_encode([
        'version'     => $version,
        'generated_at'=> date('c'),
        'files'       => $files,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if($payload === false) return false;
    if(@file_put_contents($tmp, $payload) === false) return false;
    if(!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * 规范化 ZIP 内条目名：去掉可能的顶层包装目录，统一为正斜杠
 *
 * 升级包可能打成 MTXTCUI3/xxx 的带前缀结构，也可能是裸目录结构，
 * 这里统一剥离唯一的顶层目录，保证落盘路径相对站点根目录。
 *
 * @param string[] $names ZIP 内全部条目名
 * @return array{prefix:string,wrapped:bool}
 */
function update_zip_prefix(array $names): array
{
    $top = null;
    foreach($names as $n) {
        $n = ltrim(str_replace('\\', '/', $n), '/');
        if($n === '') continue;
        $seg = explode('/', $n)[0];
        if(strpos($n, '/') === false) {
            // 存在根级文件，说明没有包装目录
            return ['prefix' => '', 'wrapped' => false];
        }
        if($top === null) $top = $seg;
        elseif($top !== $seg) return ['prefix' => '', 'wrapped' => false];
    }
    if($top === null) return ['prefix' => '', 'wrapped' => false];
    return ['prefix' => $top . '/', 'wrapped' => true];
}



// AJAX 端点：GET ?action=check_update，只读查询无需 CSRF
//
// ?force=1 绕过会话缓存（对应界面上的「重新检查」按钮）。
// 不加 force 时优先读 30 分钟内的缓存，避免每次开页都打外部接口。
if(isset($_GET['action']) && $_GET['action'] === 'check_update') {
    header('Content-Type: application/json; charset=utf-8');

    $force = !empty($_GET['force']);
    $localVer = get_local_version();

    if(!$force) {
        $cached = update_cache_read();
        if($cached !== null) {
            $remote = $cached['remote'];
            $remote['cached'] = true;
            $latest = (string)($remote['version']['latest_version'] ?? '');
            echo json_encode([
                'code'           => 0,
                'local_version'  => $localVer,
                'has_update'     => ($remote['ok'] && $latest !== '')
                                        ? version_compare(normalize_version($localVer), $latest) < 0
                                        : false,
                'remote'         => $remote,
                'remote_content' => $remote['remote_content'] ?? null,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    } else {
        update_cache_clear();
    }

    $remote = fetch_remote_update_info(true);
    $hasUpdate = ($remote['ok'] && isset($remote['version']['latest_version']))
        ? (version_compare(normalize_version($localVer), (string)$remote['version']['latest_version']) < 0)
        : false;

    // 只缓存成功结果：失败多半是临时网络问题，缓存住会让人以为真的连不上
    if($remote['ok']) {
        update_cache_write($remote);
    }

    // _body 只用于解析更新日志，属于内部字段，不下发给浏览器
    unset($remote['version']['_body']);

    echo json_encode([
        'code'           => 0,
        'local_version'  => $localVer,
        'has_update'     => $hasUpdate,
        'remote'         => $remote,
        'remote_content' => $remote['remote_content'] ?? null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 执行更新包换入（在线下载与手动上传共用同一套逻辑）
 *
 * 无论更新包来自远程下载还是浏览器上传，落盘后的处理完全一致：
 * 备份 → 预演暂存 → 原子换入（失败回滚）→ 按清单清理已移除文件 → 识别版本号。
 * 抽出函数是为了避免两份实现各自演化，导致手动更新路径缺失回滚或清理能力。
 *
 * @param string $zipPath     已就绪的更新包绝对路径
 * @param string $targetVer   更新包对应版本号（用于写入安装清单）
 * @param array  $rv          附加信息（migration_script / migration_sha256，可为空）
 * @param array  $steps       已有步骤记录（按引用传入，追加换入过程）
 * @return array{ok:bool, msg:string, steps:string[], version?:string}
 */
function apply_update_package(string $zipPath, string $targetVer, array $rv, array &$steps): array
{
    // 暂存区必须与站点同一文件系统，否则 rename() 会退化为「复制+删除」，失去原子性
    $rootReal  = realpath(ROOT) ?: rtrim(ROOT, '/\\');
    $stageRoot = ROOT . 'temp_update' . DIRECTORY_SEPARATOR . 'stage_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));

    // 原子换入（更新包内含完整目录结构）
    $zip = new ZipArchive();
    if($zip->open($zipPath) !== true) {
        return ['ok' => false, 'msg' => '无法打开 ZIP 文件', 'steps' => $steps];
    }
    // 三阶段换入保证要么整套换入、要么回滚到升级前：
    //   5.1 预演：全部条目先落到站点内暂存区 temp_update/（与目标同一文件系统，rename 才是原子的）
    //   5.2 提交：逐文件 rename 换入，任一失败立即回滚已换入的文件
    //   5.3 清理：依据 .manifest.json 删除「上一版写入、本版已移除」的文件

    $entryNames = [];
    for($i = 0; $i < $zip->numFiles; $i++) {
        $entryNames[] = (string)$zip->getNameIndex($i);
    }
    // 兼容带顶层包装目录（如 MTXTCUI3/）的包结构
    $prefixInfo = update_zip_prefix($entryNames);
    $zipPrefix  = $prefixInfo['prefix'];

    // 包结构体检：手动上传通道允许任意 zip，必须确认是本系统源码包再换入，
    // 否则误传其他项目的包会把站点整包覆盖坏，且这些文件不在清单里、回滚也对不齐
    $hasCommon = $zip->locateName($zipPrefix . 'inc/core/common.php') !== false;
    $hasIndex  = $zip->locateName($zipPrefix . 'index.php') !== false;
    if(!$hasCommon || !$hasIndex) {
        $zip->close();
        return ['ok' => false, 'msg' => '该压缩包不是本系统源码包（缺少 inc/core/common.php 或 index.php），已拒绝更新', 'steps' => $steps];
    }

    $staged  = []; // 相对路径 => 暂存区绝对路径
    $skipped = []; // 相对路径 => 跳过原因
    $totalBytes = 0; // 累计解压字节数，用于体积上限判断
    for($i = 0; $i < $zip->numFiles; $i++) {
        $entryName = (string)$zip->getNameIndex($i);
        $rel = str_replace('\\', '/', $entryName);
        if($zipPrefix !== '' && strpos($rel, $zipPrefix) === 0) {
            $rel = substr($rel, strlen($zipPrefix));
        }
        $rel = ltrim($rel, '/');
        if($rel === '' || substr($rel, -1) === '/') continue; // 目录项由 mkdir 按需创建

        // 路径安全：禁止穿越、禁止绝对路径、禁止空字节
        if(strpos($rel, '..') !== false || strpos($rel, "\0") !== false
            || preg_match('#^[A-Za-z]:#', $rel)) {
            $skipped[$rel] = '非法路径';
            continue;
        }
        // 受保护路径不参与覆盖（config.php 等会让站点「掉安装」，用户上传与备份目录不可动）
        if(update_is_protected($rel)) {
            $skipped[$rel] = '受保护路径';
            continue;
        }

        // 解压体积约束：getFromIndex 会把条目整份读进内存，压缩炸弹或超大文件
        // 会直接耗尽 PHP 内存导致白屏（此时站点尚未被改动，但过程已不可控）
        $stat = $zip->statIndex($i);
        $entrySize = is_array($stat) && isset($stat['size']) ? (int)$stat['size'] : 0;
        if($entrySize > 50 * 1024 * 1024) {
            $skipped[$rel] = '单文件超过 50MB';
            continue;
        }
        if($totalBytes + $entrySize > 500 * 1024 * 1024) {
            $zip->close();
            update_rmtree($stageRoot);
            return ['ok' => false, 'msg' => '更新包解压后超过 500MB，已中止（站点未改动）', 'steps' => $steps];
        }
        $content = $zip->getFromIndex($i);
        if($content === false) {
            $skipped[$rel] = '读取失败';
            continue;
        }
        $totalBytes += $entrySize > 0 ? $entrySize : strlen($content);
        $stagePath = $stageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $stageDir  = dirname($stagePath);
        if(!is_dir($stageDir) && !@mkdir($stageDir, 0755, true) && !is_dir($stageDir)) {
            $skipped[$rel] = '暂存目录创建失败';
            continue;
        }
        if(@file_put_contents($stagePath, $content) === false) {
            $skipped[$rel] = '暂存写入失败';
            continue;
        }
        $staged[$rel] = $stagePath;
    }
    $zip->close();

    // 5.1 完成校验：一个文件都没暂存成功，说明包结构或权限有问题，直接中止（此时站点尚未被改动）
    if(empty($staged)) {
        update_rmtree($stageRoot);
        return ['ok' => false, 'msg' => '更新包内容为空或全部无法写入，已中止（站点未改动）', 'steps' => $steps];
    }
    $steps[] = '预演暂存 ' . count($staged) . ' 个文件 ✓';

    // 5.2 提交：原子换入。先备份旧文件为同目录 .upd_*.old，失败可原样回滚
    //
    // 单个文件换不进去不再中止整次升级：宝塔「防跨站」把 .user.ini 之类文件
    // chattr +i 锁死后，rename 必然失败，为此判整次升级失败毫无意义——
    // 它既不属于本项目、升级包也不该包含它。锁定文件原样保留，其余文件照常升级。
    $committed   = []; // [['target'=>..., 'old'=>...|null], ...]
    $commitSkip  = []; // 相对路径 => 跳过原因
    foreach($staged as $rel => $stagePath) {
        $targetPath = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $targetDir  = dirname($targetPath);
        if(!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            $commitSkip[$rel] = '无法创建目录';
            continue;
        }
        // 目标目录必须落在站点根目录内，防止符号链接逃逸
        $dirReal = realpath($targetDir);
        if($dirReal === false || strpos($dirReal, $rootReal) !== 0) {
            $commitSkip[$rel] = '目标目录越界';
            continue;
        }

        $oldPath = null;
        if(is_file($targetPath)) {
            $oldPath = $targetPath . '.upd_' . bin2hex(random_bytes(3)) . '.old';
            if(!@rename($targetPath, $oldPath)) {
                // 只读位是最常见、也最容易挽救的一种：去掉后重试一次
                @chmod($targetPath, 0644);
                if(!@rename($targetPath, $oldPath)) {
                    $oldPath = null;
                    $commitSkip[$rel] = '原文件被锁定';
                    continue;
                }
            }
        }
        if(!@rename($stagePath, $targetPath)) {
            // 换入失败，把原文件还原
            if($oldPath !== null) @rename($oldPath, $targetPath);
            $commitSkip[$rel] = '换入失败';
            continue;
        }
        $committed[] = ['target' => $targetPath, 'old' => $oldPath];
    }

    // 核心入口文件没换成功 → 新旧代码混杂（页面可能直接白屏），必须整体回滚
    $criticalMissed = array_values(array_intersect(
        array_keys($commitSkip),
        ['index.php', 'header.php', 'footer.php', 'inc/core/common.php', 'admin/changelog.php']
    ));
    if(empty($committed) && !empty($commitSkip) || !empty($criticalMissed)) {
        // 回滚：倒序还原已换入的文件，站点恢复到升级前状态
        // 注意：原文件必须"先移走新文件、再移回旧文件"，且移回失败时绝不能删旧文件，
        // 否则用户数据会随 .old 一起丢失
        $rollbackFailed = [];
        foreach(array_reverse($committed) as $c) {
            if($c['old'] !== null) {
                if(is_file($c['old'])) {
                    // 先移走已换入的新文件（Windows 下 rename 不允许覆盖已存在目标），再还原旧文件
                    if(is_file($c['target'])) @unlink($c['target']);
                    if(!@rename($c['old'], $c['target'])) {
                        $rollbackFailed[] = basename($c['target']);
                    }
                }
            } else {
                // 本次新增的文件，回滚时删掉即可
                @unlink($c['target']);
            }
        }
        update_rmtree($stageRoot);
        $reason = !empty($criticalMissed)
            ? '核心文件无法写入：' . implode('、', $criticalMissed)
            : '源码目录不可写，未替换任何文件';
        $msg = '升级失败已回滚：' . $reason;
        if(!empty($rollbackFailed)) {
            // 回滚也失败时明确告知，原文件保留在 .upd_*.old，不会被删除
            $msg .= '。以下文件回滚未完成，原文件已保留为 *.upd_*.old：' . implode('、', array_slice($rollbackFailed, 0, 5));
            if(count($rollbackFailed) > 5) $msg .= ' 等 ' . count($rollbackFailed) . ' 个';
        }
        return ['ok' => false, 'msg' => $msg, 'steps' => $steps];
    }
    // 提交成功，清理旧文件副本
    foreach($committed as $c) {
        if($c['old'] !== null) @unlink($c['old']);
    }
    update_rmtree($stageRoot);
    $steps[] = '原子换入 ' . count($committed) . ' 个文件 ✓';
    if(!empty($commitSkip)) {
        $steps[] = '跳过 ' . count($commitSkip) . ' 个被锁定/不可写文件（保持原状）：'
                 . implode('、', array_slice(array_keys($commitSkip), 0, 5))
                 . (count($commitSkip) > 5 ? ' 等' : '');
    }

    // 5.3 清理：删除上一版由升级包写入、本版已移除的文件
    // 依据 .manifest.json + 哈希比对：仅当文件内容仍与上次写入时完全一致才删除，
    // 用户自行修改过的文件一律保留，避免误删
    $oldManifest = read_manifest();
    $newManifest = [];
    foreach($staged as $rel => $ignored) {
        $abs = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $hash = @hash_file('sha256', $abs);
        if($hash !== false) $newManifest[$rel] = $hash;
    }
    // 未被本次包覆盖、但此前存在的文件（受保护路径 / 跳过项）保留在清单中，避免下次误判为"已移除"
    if($oldManifest !== null) {
        foreach($oldManifest['files'] as $rel => $hash) {
            if(isset($newManifest[$rel])) continue;
            $abs = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if(is_file($abs)) $newManifest[$rel] = (string)@hash_file('sha256', $abs);
        }
    }

    $removed = [];
    $keptModified = [];
    if($oldManifest !== null && !empty($oldManifest['files'])) {
        foreach($oldManifest['files'] as $rel => $oldHash) {
            if(isset($staged[$rel])) continue;                 // 本版仍包含，保留
            if(update_is_protected($rel)) continue;            // 受保护路径永不删除
            $abs = rtrim(ROOT, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if(!is_file($abs)) continue;
            $nowHash = @hash_file('sha256', $abs);
            if($nowHash === false || !hash_equals((string)$oldHash, (string)$nowHash)) {
                // 内容被改过（用户手工修改），不删除也不留在清单里，交由用户自行处置
                $keptModified[] = $rel;
                continue;
            }
            if(@unlink($abs)) {
                $removed[] = $rel;
                unset($newManifest[$rel]);
                // 清理因此变空的上级目录（不越过站点根）
                $dir = dirname($abs);
                while(strlen($dir) > strlen($rootReal) && @rmdir($dir)) {
                    $dir = dirname($dir);
                }
            }
        }
    }
    if(!empty($removed)) {
        $steps[] = '清理已移除文件 ' . count($removed) . ' 个 ✓';
    } elseif($oldManifest !== null && !empty($oldManifest['files'])) {
        $steps[] = '无已移除文件需清理 ✓';
    } elseif($oldManifest !== null && empty($oldManifest['files'])) {
        // 首次升级（此前无清单）：无法判定哪些旧文件属于"已移除"，
        // 本次不做删除以免误伤用户文件，已写入清单供下次升级生效
        $steps[] = '首次升级，已建立安装清单（下次升级起可自动清理已移除文件）';
    }
    if(!empty($keptModified)) {
        $steps[] = '保留 ' . count($keptModified) . ' 个被手工修改的文件（未删除）';
    }
    if(!empty($skipped)) {
        $steps[] = '跳过 ' . count($skipped) . ' 个受保护/非法条目';
    }

    // 写入新清单，供下一次升级判断"哪些文件是我们装的"
    if(!write_manifest($newManifest, (string)$targetVer)) {
        $steps[] = '安装清单写入失败（不影响本次升级，但下次无法清理已删除文件）';
    } else {
        $steps[] = '安装清单已更新（' . count($newManifest) . ' 条）✓';
    }

    // Step 6: 执行迁移脚本（如有）
    // 安全：签名只覆盖 zip，version.json 本身无签名，禁止直接 include 远程指定的任意文件。
    // 仅允许白名单目录下的相对路径，且文件 SHA-256 必须与 version.json 中的 migration_sha256 一致
    $migrationScript = isset($rv['migration_script']) ? (string)$rv['migration_script'] : '';
    $migrationHash   = isset($rv['migration_sha256']) ? (string)$rv['migration_sha256'] : '';
    if($migrationScript !== '') {
        $migrationScript = str_replace('\\', '/', $migrationScript);
        $pathAllowed = (bool)preg_match('#^(install|migrate|migration)/[A-Za-z0-9_\-/\.]+\.php$#', $migrationScript)
            && strpos($migrationScript, '..') === false;
        if(!$pathAllowed) {
            $steps[] = '跳过迁移脚本（路径不在白名单）';
        } elseif($migrationHash === '') {
            $steps[] = '跳过迁移脚本（未提供校验值）';
        } else {
            $migrateFile = ROOT . $migrationScript;
            if(is_file($migrateFile) && hash_equals($migrationHash, (string)hash_file('sha256', $migrateFile))) {
                @include($migrateFile);
                @unlink($migrateFile);
                $steps[] = '执行迁移 ✓';
            } else {
                $steps[] = '跳过迁移脚本（校验失败或文件不存在）';
            }
        }
    }

    // Step 7: 为新版新增的接口补齐状态记录（默认关闭，local 除外）
    //
    // 源码换入后 get_api_config() 已是新清单，但 eecms_config 里没有新接口的
    // api_<key>_enable 记录。若不在这里补齐，新接口的可用状态就取决于运行期兜底，
    // 历史上正是这条路径让升级后新增的接口默认处于开启状态。
    //
    // 关键：只补缺失项，绝不覆盖已有记录。
    // 老接口的开关是管理员一个个配出来的，升级必须原样保留——
    // 一律置 0 会让用户升级后全部接口失效，需要重新逐个开启。
    //
    // function_exists 保护：更新过程中 inc/core/function.php 可能恰好是旧版，
    // 此时缺这个函数不应让「更新已完成」的结果变成致命错误。
    global $DB, $conf;
    $__conf = is_array($conf ?? null) ? $conf : null;
    if(function_exists('ensure_api_config_rows')) {
        // 先按快照算出「相对升级前新增的接口」，仅用于给出准确的提示文案
        $newKeys = [];
        if(function_exists('api_new_keys_since') && $__conf !== null && isset($__conf['api_known_keys'])) {
            $known = array_filter(array_map('trim', explode(',', (string)$__conf['api_known_keys'])));
            $newKeys = api_new_keys_since($known);
        }
        $newApiRows = ensure_api_config_rows($DB ?? null, $__conf);
        if($newApiRows > 0) {
            $detail = $newKeys ? '（' . implode('、', array_slice($newKeys, 0, 6))
                                . (count($newKeys) > 6 ? ' 等' : '') . '）' : '';
            $steps[] = '新增接口 ' . $newApiRows . ' 个' . $detail . '，已默认关闭';
        } else {
            $steps[] = '已有接口开关保持原样 ✓';
        }
    }
    // 记录本次升级后的接口清单，作为下次判断新增接口的基线
    if(function_exists('record_known_api_keys')) {
        record_known_api_keys($DB ?? null, $__conf);
        if(is_array($conf)) {
            $conf['api_known_keys'] = implode(',', array_map('strval', array_keys(get_api_config())));
        }
    }
    unset($__conf, $newKeys);

    // 清理历史遗留标记：曾经用于「一次性把所有接口强制置 0」的归一逻辑已被移除，
    // 那个标记不再被任何代码读取。留着不影响功能，但会让人误以为还存在批量重置行为，
    // 顺手删掉。删除失败（权限/只读）不影响升级结果，因此不检查返回值。
    if(is_object($DB ?? null) && method_exists($DB, 'query_prepared')) {
        $DB->query_prepared("DELETE FROM eecms_config WHERE `name` = ?", 's', ['api_defaults_off_migrated']);
    }

    // Step 8: 识别版本号
    // 源码已换入，inc/core/common.php 的 APP_VERSION 就是新版本；get_local_version 从常量读取。
    // 这里不再写任何 version.json（该文件已废弃，且列入受保护路径）。
    $detectedVersion = get_local_version();
    $steps[] = '版本号识别 → ' . $detectedVersion . ' ✓';

    // 刷新 OPcache：否则生产环境会继续执行旧字节码，页面看起来「更新了但没变」
    $opcacheMsg = update_flush_opcache(array_keys($staged));
    if($opcacheMsg !== '') $steps[] = $opcacheMsg . ' ✓';

    // summary 只是给用户的精简提示，缺它也不该让「更新已成功」变成致命错误
    return [
        'ok'      => true,
        'msg'     => '更新成功，当前版本 ' . $detectedVersion,
        'steps'   => $steps,
        'summary' => function_exists('summarize_update_steps')
            ? summarize_update_steps($steps, $detectedVersion)
            : ['已更新到版本 ' . $detectedVersion],
        'version' => $detectedVersion,
    ];
}

/**
 * 从完整步骤中提炼给用户看的成功摘要
 *
 * $steps 是给排障用的技术流水（暂存、换入、清单写入、迁移……），十几条堆在
 * 成功弹窗里对普通用户没有意义，反而淹没「成功」这个结论。成功时只呈现
 * 用户在意的几件事：版本号、备份是否做好、有没有需要他留意的地方。
 * 完整 $steps 仍然照常返回，失败与部分完成时依旧全部展示。
 *
 * @param array  $steps    完整步骤
 * @param string $version  更新后版本号
 * @return string[] 精简后的提示行
 */
function summarize_update_steps(array $steps, string $version): array
{
    $lines = ['已更新到版本 ' . $version];

    $joined = implode("\n", $steps);

    // 备份情况：这是用户最需要确认的事（万一要回退，回退点在不在）
    if(preg_match('/源码全量备份/', $joined) && preg_match('/数据库备份/', $joined)) {
        $lines[] = '数据库与源码已备份';
    } elseif(preg_match('/源码全量备份/', $joined)) {
        $lines[] = '源码已备份（数据库备份未执行）';
    } elseif(preg_match('/数据库备份/', $joined)) {
        $lines[] = '数据库已备份（源码备份未执行）';
    }

    // 只在确有事发生时才提，正常情况下不打扰
    if(preg_match('/新增接口 (\d+) 个/', $joined, $m)) {
        $lines[] = '新增 ' . $m[1] . ' 个接口，默认关闭';
    }
    if(preg_match('/保留 (\d+) 个被手工修改的文件/', $joined, $m)) {
        $lines[] = '保留 ' . $m[1] . ' 个你修改过的文件';
    }

    // 这些是需要用户留意的异常情况，不能静默吞掉
    if(preg_match('/安装清单写入失败/', $joined)) {
        $lines[] = '安装清单写入失败，下次升级无法自动清理旧文件';
    }
    if(preg_match('/跳过迁移脚本/', $joined)) {
        $lines[] = '迁移脚本未执行，请确认数据库结构是否需要手工调整';
    }

    return $lines;
}

/**
 * 检查运行环境是否具备升级条件
 *
 * @return string 空串表示通过，否则为错误提示
 */
function update_env_error(): string
{
    if(!class_exists('ZipArchive')) {
        return 'PHP 缺少 ZipArchive 扩展，无法解压更新包';
    }
    // 更新需要写入站点目录并创建暂存区，提前探测可避免用户上传完才发现失败
    $probe = ROOT . 'temp_update';
    if(!is_dir($probe) && !@mkdir($probe, 0755, true) && !is_dir($probe)) {
        return '站点根目录不可写，无法创建升级暂存区，请检查目录权限';
    }
    return '';
}

// AJAX 端点：POST ?action=do_update，执行在线更新（写操作，必须验证 CSRF）
if(isset($_GET['action']) && $_GET['action'] === 'do_update') {
    header('Content-Type: application/json; charset=utf-8');

    if($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['code' => 405, 'msg' => '仅允许 POST 请求'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // CSRF 校验：统一走 inc/core/function.php 的 csrf_verify()，
    // 不再自行比对 $_SESSION，避免会话过期导致合法请求被拒
    if(!function_exists('csrf_verify') || !csrf_verify()) {
        echo json_encode([
            'code' => 403,
            'msg'  => 'CSRF 校验失败，请刷新页面后重试',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 长耗时任务：放宽执行时限 + 断连不中断；同一时刻只允许一个更新任务
    update_relax_limits();
    $updateLock = update_try_lock();
    if($updateLock === null) {
        echo json_encode(['code' => 1, 'msg' => '已有更新任务正在执行，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // 进程退出时自动释放，避免任何提前 exit 的分支漏掉解锁
    register_shutdown_function('update_unlock', $updateLock);

    $localVer = get_local_version();
    $steps = [];

    // Step 1: 检查更新（升级链路不取更新日志，省一次请求）
    $remote = fetch_remote_update_info(false);
    if(!$remote['ok'] || !isset($remote['version']['latest_version'])) {
        echo json_encode(['code' => 1, 'msg' => $remote['error'] ?? '无法获取远程版本信息'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $rv = $remote['version'];
    $remoteVer = (string)$rv['latest_version'];
    if(version_compare(normalize_version($localVer), $remoteVer) >= 0) {
        echo json_encode(['code' => 1, 'msg' => '当前已是最新版本，无需更新'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $steps[] = '检查更新 ✓';

    // 检查运行环境
    $envError = update_env_error();
    if($envError !== '') {
        echo json_encode(['code' => 1, 'msg' => $envError], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $signature = (string)($rv['signature'] ?? '');
    if(empty($rv['download_url'])) {
        echo json_encode(['code' => 1, 'msg' => '远程版本信息缺少下载地址'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if($signature === '') {
        echo json_encode(['code' => 1, 'msg' => '远程版本信息缺少校验值，无法保证包体完整，已中止'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 环境要求检查：PHP 版本必须满足远程声明的最低要求
    $minPhp = (string)($rv['min_php_version'] ?? '');
    if($minPhp !== '' && version_compare(PHP_VERSION, $minPhp, '<')) {
        echo json_encode(['code' => 1, 'msg' => 'PHP 版本过低：需 ' . $minPhp . '+，当前 ' . PHP_VERSION], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Step 2: 探测下载地址可用性，再正式下载
    // 探测用 1KB Range 请求，确认可下载后才拉取整包
    $tempDir = sys_get_temp_dir() . '/eecms_update_' . date('Ymd_His');
    if(!is_dir($tempDir)) {
        @mkdir($tempDir, 0755, true);
    }
    $zipPath = $tempDir . '/update_' . $remoteVer . '.zip';

    // 下载候选与检测源保持一致
    $candidates = update_download_candidates($rv);
    $probed     = update_probe_download($candidates, (int)($rv['package_size'] ?? 0));
    if(empty($probed)) {
        @rmdir($tempDir);
        echo json_encode([
            'code' => 1,
            'msg'  => '所有下载源均不可达，请改用「手动上传更新包」完成更新',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Step 3: 下载 + 大小/SHA-256 双重校验
    $dl = update_download_package(
        $probed,
        $zipPath,
        (int)($rv['package_size'] ?? 0),
        $signature
    );
    if(!$dl['ok']) {
        @unlink($zipPath);
        @rmdir($tempDir);
        echo json_encode([
            'code' => 1,
            'msg'  => '下载失败：' . $dl['msg'] . '。可改用「手动上传更新包」完成更新',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $steps[] = '下载更新包 ✓' . ($dl['source'] !== '' ? '（' . $dl['source'] . '）' : '');
    $steps[] = '签名校验 ✓';

    // Step 4: 建立回退点（数据库 + 源码，同一时间戳配对）
    // 数据库必须一起备份：升级失败时源码可回退，但数据库若已被迁移脚本改坏，
    // 没有库备份就只能靠用户自己找服务商的快照，实际等于无法恢复。
    $backupPoint = create_update_backup_point($rv, $steps);
    if(!$backupPoint['ok']) {
        @unlink($zipPath);
        @rmdir($tempDir);
        echo json_encode(['code' => 1, 'msg' => $backupPoint['msg']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Step 5~7: 换入 / 清理 / 识别版本（与手动上传共用）
    $result = apply_update_package($zipPath, (string)$remoteVer, $rv, $steps);

    // 清理临时下载文件
    @unlink($zipPath);
    @rmdir($tempDir);

    if(!$result['ok']) {
        echo json_encode(['code' => 1, 'msg' => $result['msg']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 记录升级时间与版本，供心跳上报的 updated_at / current_version 使用
    require_once __DIR__ . '/../inc/core/remote_update.php';
    remote_mark_updated($DB, (string)$result['version']);
    // 升级成功后立即上报一次，让远端尽快看到新版本
    remote_report_heartbeat($DB, true);

    echo json_encode([
        'code' => 0,
        'msg'  => $result['msg'],
        'data' => [
            'success'         => true,
            'steps'           => $result['steps'],
            'summary'         => $result['summary'] ?? [],
            'current_version' => $result['version'],
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX 端点：POST ?action=upload_update，手动上传更新包
//
// 用途：在线更新在任一环节失败时（远程不可达 / 下载中断 / 签名缺失 / 扩展受限等）
// 的兜底通道。与在线更新的差别仅在「更新包从哪来」：
//   - 在线：curl 下载 → 比对远程签名 → 落盘
//   - 手动：浏览器上传 → 校验 ZIP 结构完整性 → 落盘
// 落盘之后完全走 apply_update_package()，备份/暂存/原子换入/回滚/清单清理一律相同，
// 避免两条更新路径行为不一致。
if(isset($_GET['action']) && $_GET['action'] === 'upload_update') {
    header('Content-Type: application/json; charset=utf-8');

    if($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['code' => 405, 'msg' => '仅允许 POST 请求'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if(!function_exists('csrf_verify') || !csrf_verify()) {
        echo json_encode(['code' => 403, 'msg' => 'CSRF 校验失败，请刷新页面后重试'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    update_relax_limits();
    $updateLock = update_try_lock();
    if($updateLock === null) {
        echo json_encode(['code' => 1, 'msg' => '已有更新任务正在执行，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    register_shutdown_function('update_unlock', $updateLock);

    $steps = [];

    // 检查运行环境（ZipArchive + 目录可写）
    $envError = update_env_error();
    if($envError !== '') {
        echo json_encode(['code' => 1, 'msg' => $envError], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 上传本身失败（超出 upload_max_filesize / post_max_size 时 $_FILES 为空）
    if(!isset($_FILES['package'])) {
        $limit = ini_get('upload_max_filesize');
        $post  = ini_get('post_max_size');
        echo json_encode([
            'code' => 1,
            'msg'  => '未接收到上传文件。若更新包较大，请确认服务器 upload_max_filesize（当前 ' . $limit
                    . '）与 post_max_size（当前 ' . $post . '）均大于文件体积',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $file = $_FILES['package'];
    if(!empty($file['error'])) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE   => '文件超过 upload_max_filesize 限制（当前 ' . ini_get('upload_max_filesize') . '）',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单允许的最大体积',
            UPLOAD_ERR_PARTIAL    => '文件仅部分上传，请重试',
            UPLOAD_ERR_NO_FILE    => '未选择文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '服务器无法写入临时文件',
            UPLOAD_ERR_EXTENSION  => '上传被 PHP 扩展中断',
        ];
        $msg = $errMap[(int)$file['error']] ?? ('上传失败（错误码 ' . (int)$file['error'] . '）');
        echo json_encode(['code' => 1, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 必须是经由 HTTP POST 上传的临时文件，避免被诱导读取服务器任意路径
    if(empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        echo json_encode(['code' => 1, 'msg' => '上传文件校验失败，请重试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if(empty($file['size']) || (int)$file['size'] <= 0) {
        echo json_encode(['code' => 1, 'msg' => '上传文件为空'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $tempDir = ROOT . 'temp_update' . DIRECTORY_SEPARATOR . 'upload_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    if(!is_dir($tempDir) && !@mkdir($tempDir, 0755, true) && !is_dir($tempDir)) {
        echo json_encode(['code' => 1, 'msg' => '无法创建临时目录，请检查目录权限'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $zipPath = $tempDir . '/package.zip';
    if(!@move_uploaded_file($file['tmp_name'], $zipPath)) {
        update_rmtree($tempDir);
        echo json_encode(['code' => 1, 'msg' => '无法保存上传的更新包'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $steps[] = '接收更新包（' . round((int)$file['size'] / 1048576, 2) . ' MB）✓';

    // 校验 ZIP 结构：能打开且条目数非零，才算结构可用
    $probe = new ZipArchive();
    if($probe->open($zipPath) !== true) {
        update_rmtree($tempDir);
        echo json_encode(['code' => 1, 'msg' => '文件不是有效的 ZIP 更新包，或已损坏'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $entryCount = $probe->numFiles;
    $pkgNames = [];
    for($i = 0; $i < $entryCount; $i++) {
        $pkgNames[] = (string)$probe->getNameIndex($i);
    }
    // 版本号从包内 inc/core/common.php 的 APP_VERSION 读取——与运行期同一来源，
    // 不再依赖包内 version.json（该文件已废弃）。仅用于写入安装清单记录。
    $pkgPrefix  = update_zip_prefix($pkgNames)['prefix'];
    $pkgVersion = '';
    $verEntry   = $pkgPrefix . 'inc/core/common.php';
    if(in_array($verEntry, $pkgNames, true)) {
        $commonSrc = $probe->getFromName($verEntry);
        if($commonSrc !== false
           && preg_match("/define\\(\\s*'APP_VERSION'\\s*,\\s*'([0-9A-Za-z.\\-_]+)'\\s*\\)/", (string)$commonSrc, $vm)) {
            $pkgVersion = $vm[1];
        }
    }
    // 迁移脚本信息（若包内仍带 version.json，则沿用其中的声明；
    // 交由 apply_update_package 做白名单 + 哈希双重校验）
    $pkgRv = [];
    $rvEntry = $pkgPrefix . 'version.json';
    if(in_array($rvEntry, $pkgNames, true)) {
        $rvRaw = $probe->getFromName($rvEntry);
        if($rvRaw !== false) {
            $rvData = json_decode((string)$rvRaw, true);
            if(is_array($rvData)) {
                if(isset($rvData['migration_script'])) $pkgRv['migration_script'] = (string)$rvData['migration_script'];
                if(isset($rvData['migration_sha256'])) $pkgRv['migration_sha256'] = (string)$rvData['migration_sha256'];
            }
        }
    }
    $probe->close();

    if($entryCount <= 0) {
        update_rmtree($tempDir);
        echo json_encode(['code' => 1, 'msg' => '更新包内容为空'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if($pkgVersion === '') {
        // 包内没有可识别的 APP_VERSION：以当前版本占位，仅影响清单记录，不影响换入
        $pkgVersion = get_local_version();
        $steps[] = '包内未找到版本号，清单沿用 ' . $pkgVersion;
    } else {
        $steps[] = '识别包内版本 ' . $pkgVersion . ' ✓';
    }
    $steps[] = '更新包结构校验 ✓';

    // 建立回退点（数据库 + 源码），与在线更新完全一致
    $backupPoint = create_update_backup_point($pkgRv, $steps);
    if(!$backupPoint['ok']) {
        update_rmtree($tempDir);
        echo json_encode(['code' => 1, 'msg' => $backupPoint['msg']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 换入 / 清理 / 识别版本：与在线更新共用同一实现
    $result = apply_update_package($zipPath, $pkgVersion, $pkgRv, $steps);

    update_rmtree($tempDir);

    if(!$result['ok']) {
        echo json_encode(['code' => 1, 'msg' => $result['msg']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 记录升级时间与版本，供心跳上报的 updated_at / current_version 使用
    require_once __DIR__ . '/../inc/core/remote_update.php';
    remote_mark_updated($DB, (string)$result['version']);
    remote_report_heartbeat($DB, true);

    echo json_encode([
        'code' => 0,
        'msg'  => $result['msg'],
        'data' => [
            'success'         => true,
            'steps'           => $result['steps'],
            'summary'         => $result['summary'] ?? [],
            'current_version' => $result['version'],
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX 端点：GET ?action=list_backups，列出可用回退点
//
// 只读查询（仅 scandir backup/），不需要 CSRF。
if(isset($_GET['action']) && $_GET['action'] === 'list_backups') {
    header('Content-Type: application/json; charset=utf-8');

    $points = list_backup_points();
    $list = [];
    foreach($points as $p) {
        $list[] = [
            'stamp'    => $p['stamp'],
            'time'     => $p['time'],
            'has_db'   => $p['db'] !== null,
            'has_files'=> $p['files'] !== null,
            'db_size'  => $p['db']['size'] ?? 0,
            'files_size' => $p['files']['size'] ?? 0,
        ];
    }

    echo json_encode([
        'code'          => 0,
        'points'        => $list,
        'current_version' => get_local_version(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX 端点：POST ?action=rollback，执行回退（写操作，必须验证 CSRF）
//
// 三种模式：
//   files  → 只回退源码
//   db     → 只回退数据库
//   both   → 两者一起回退（推荐；先库后码，理由见下）
//
// 无论哪种模式，执行前都先为「当前状态」建立一份安全转储。
// 回退本身也是一次破坏性写入，若用户选错了回退点，没有安全转储就再也回不来了。
if(isset($_GET['action']) && $_GET['action'] === 'rollback') {
    header('Content-Type: application/json; charset=utf-8');

    if($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['code' => 405, 'msg' => '仅允许 POST 请求'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if(!function_exists('csrf_verify') || !csrf_verify()) {
        echo json_encode(['code' => 403, 'msg' => 'CSRF 校验失败，请刷新页面后重试'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $mode  = isset($_POST['mode']) ? (string)$_POST['mode'] : '';
    $stamp = isset($_POST['stamp']) ? (string)$_POST['stamp'] : '';

    if(!in_array($mode, ['files', 'db', 'both'], true)) {
        echo json_encode(['code' => 1, 'msg' => '回退方式不正确'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // 时间戳同时用作文件路径拼装，必须严格限定格式，杜绝路径穿越
    if(!preg_match('/^\d{8}_\d{6}$/', $stamp)) {
        echo json_encode(['code' => 1, 'msg' => '回退点标识不合法'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $envError = update_env_error();
    if($envError !== '') {
        echo json_encode(['code' => 1, 'msg' => $envError], JSON_UNESCAPED_UNICODE);
        exit;
    }

    update_relax_limits();
    $updateLock = update_try_lock();
    if($updateLock === null) {
        echo json_encode(['code' => 1, 'msg' => '已有更新或回退任务正在执行，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    register_shutdown_function('update_unlock', $updateLock);

    $backupDir = ROOT . 'backup';
    $dbPath    = $backupDir . '/db_' . $stamp . '.sql';
    $filesPath = $backupDir . '/files_' . $stamp . '.zip';

    $needDb    = ($mode === 'db' || $mode === 'both');
    $needFiles = ($mode === 'files' || $mode === 'both');

    if($needDb && !is_file($dbPath)) {
        echo json_encode(['code' => 1, 'msg' => '该回退点没有数据库备份，无法回退数据库'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if($needFiles && !is_file($filesPath)) {
        echo json_encode(['code' => 1, 'msg' => '该回退点没有源码备份，无法回退源码'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $steps = [];
    $safeDbPath = '';
    $safeFilesPath = '';

    // 安全转储：把「回退前的当前状态」留一份，选错回退点时可再退回来
    $safetyStamp = date('Ymd_His');
    if($needDb) {
        $safeDb = create_db_backup($safetyStamp, 'pre_rollback_db');
        if(!$safeDb['ok']) {
            echo json_encode([
                'code' => 1,
                'msg'  => '无法为当前数据库建立安全转储：' . ($safeDb['error'] ?? '未知错误')
                        . '。为避免回退后无法撤销，已中止',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $safeDbPath = (string)($safeDb['path'] ?? '');
        $steps[] = '当前数据库安全转储 → backup/' . $safeDb['name'] . ' ✓';
    }
    if($needFiles) {
        $safeFiles = create_backup_zip($safetyStamp, 'pre_rollback_files');
        if(!$safeFiles['ok']) {
            echo json_encode([
                'code' => 1,
                'msg'  => '无法为当前源码建立安全转储：' . ($safeFiles['error'] ?? '未知错误') . '，已中止',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $safeFilesPath = (string)($safeFiles['path'] ?? '');
        $steps[] = '当前源码安全转储 → backup/' . $safeFiles['name'] . ' ✓';
    }

    // 顺序：先回退数据库，再回退源码。
    // 反过来的话，旧源码会先上线并可能立即访问到尚未回退的新结构；而先回退库时，
    // 新代码面对旧结构通常只是个别页面报错，属可控的短暂窗口。
    $error = '';
    if($needDb) {
        try {
            $dbResult = restore_db_from_sql($dbPath, $steps);
        } catch(Throwable $e) {
            $dbResult = ['ok' => false, 'msg' => '数据库回退异常：' . $e->getMessage()];
        }
        if(!$dbResult['ok']) {
            $error = $dbResult['msg'];
        } else {
            $steps[] = '数据库已回退到 ' . $stamp . ' ✓';
        }
    }
    if($error === '' && $needFiles) {
        try {
            $filesResult = restore_files_from_zip($filesPath, $steps);
        } catch(Throwable $e) {
            $filesResult = ['ok' => false, 'msg' => '源码回退异常：' . $e->getMessage()];
        }
        if(!$filesResult['ok']) {
            $error = $filesResult['msg'];
        } else {
            $steps[] = '源码已回退到 ' . $stamp . ' ✓';
        }
    }

    if($error !== '') {
        // 回退失败：优先利用回退前安全转储，把站点恢复到「执行回退前」的状态。
        // 这是用户可见的最后一道保险，避免数据库已回退、源码却停在中途的混杂状态。
        $recoverySteps  = [];
        $recoveryErrors = [];
        if($safeDbPath !== '' && is_file($safeDbPath)) {
            try {
                $r = restore_db_from_sql($safeDbPath, $recoverySteps);
            } catch(Throwable $e) {
                $r = ['ok' => false, 'msg' => '数据库恢复异常：' . $e->getMessage()];
            }
            if($r['ok']) {
                $recoverySteps[] = '已恢复回退前数据库 ✓';
            } else {
                $recoveryErrors[] = '数据库恢复失败：' . $r['msg'];
            }
        }
        if($safeFilesPath !== '' && is_file($safeFilesPath)) {
            try {
                $r = restore_files_from_zip($safeFilesPath, $recoverySteps);
            } catch(Throwable $e) {
                $r = ['ok' => false, 'msg' => '源码恢复异常：' . $e->getMessage()];
            }
            if($r['ok']) {
                $recoverySteps[] = '已恢复回退前源码 ✓';
            } else {
                $recoveryErrors[] = '源码恢复失败：' . $r['msg'];
            }
        }
        $recovered = empty($recoveryErrors);
        // 无论恢复成败，本次回退都已经留下了安全转储；顺手清理过旧备份，
        // 否则每失败重试一次就多一组 pre_rollback_*，备份目录会无限膨胀
        $pruned = prune_old_backups(3, 3, $stamp);
        if($pruned > 0) $recoverySteps[] = '清理过期备份 ' . $pruned . ' 个（保留最近 3 个回退点）';
        $msg = '回退失败：' . $error;
        $msg .= $recovered
            ? '；已自动恢复到回退前状态'
            : '；自动恢复未完全成功：' . implode('；', $recoveryErrors);
        echo json_encode([
            'code' => 1,
            'msg'  => $msg,
            'data' => [
                'steps'     => array_merge($steps, $recoverySteps),
                'partial'   => !$recovered,
                'recovered' => $recovered,
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $steps[] = '当前版本 → ' . get_local_version();
    // 回滚改动了源码文件，同样需要刷新 OPcache
    $opcacheMsg = update_flush_opcache();
    if($opcacheMsg !== '') $steps[] = $opcacheMsg . ' ✓';
    // 回滚同样改变了运行版本，立即上报让远端同步，不等下一次周期心跳
    require_once __DIR__ . '/../inc/core/remote_update.php';
    remote_mark_updated($DB, get_local_version());
    remote_report_heartbeat($DB, true);
    $pruned = prune_old_backups(3, 3, $stamp);
    if($pruned > 0) $steps[] = '清理过期备份 ' . $pruned . ' 个（保留最近 3 个回退点）';
    echo json_encode([
        'code' => 0,
        'msg'  => '回退完成',
        'data' => [
            'success' => true,
            'steps'   => $steps,
            'version' => get_local_version(),
            'mode'    => $mode,
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX 端点：POST ?action=delete_backup，删除选定的回退点（写操作，必须验证 CSRF）
//
// 为什么需要：回退点含全站源码与数据库，单份可达数十 MB，而共享主机配额普遍很小。
// prune_old_backups() 只能按份数自动淘汰最旧的，管理员无法主动清掉某一个「确定不要」
// 的坏备份（例如某次失败更新留下的半成品），它还会一直占着配额挤掉真正有用的备份。
//
// 高危：删除后该时刻的源码与数据再无凭据，无法恢复，因此：
//   - 只接受 POST 且校验 CSRF（避免被诱导点击/跨站请求触发）；
//   - stamp 严格限定 8 位日期 + 6 位时间，杜绝路径穿越删到站点其它文件；
//   - 只删 db_<stamp>.sql 与 files_<stamp>.zip 这两个确切文件名，
//     绝不按前缀通配删除，避免误伤 pre_rollback_* 安全转储。
// 前端在发起前有二次确认弹窗，并会明确列出将被删除的文件。
if(isset($_GET['action']) && $_GET['action'] === 'delete_backup') {
    header('Content-Type: application/json; charset=utf-8');

    if($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['code' => 405, 'msg' => '仅允许 POST 请求'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if(!function_exists('csrf_verify') || !csrf_verify()) {
        echo json_encode(['code' => 403, 'msg' => 'CSRF 校验失败，请刷新页面后重试'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stamp = isset($_POST['stamp']) ? (string)$_POST['stamp'] : '';
    if(!preg_match('/^\d{8}_\d{6}$/', $stamp)) {
        echo json_encode(['code' => 1, 'msg' => '备份点标识不合法'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $backupDir = ROOT . 'backup';
    // 白名单式枚举：此处列出什么，就只可能删掉什么
    $targets = [
        $backupDir . '/db_' . $stamp . '.sql',
        $backupDir . '/files_' . $stamp . '.zip',
    ];

    $deleted = [];
    $failed  = [];
    $freed   = 0;
    foreach($targets as $path) {
        if(!is_file($path)) continue;           // 该回退点可能只有单边备份
        $size = (int)@filesize($path);
        if(@unlink($path)) {
            $deleted[] = basename($path);
            $freed    += $size;
        } else {
            $failed[] = basename($path);
        }
    }

    if(empty($deleted) && empty($failed)) {
        echo json_encode(['code' => 1, 'msg' => '该备份点已不存在，请刷新列表'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if(!empty($failed)) {
        // 部分删除失败必须如实回报：用户以为删完了，实际还占着配额
        echo json_encode([
            'code' => 1,
            'msg'  => '以下文件删除失败，请检查 backup/ 目录权限：' . implode('、', $failed),
            'data' => ['deleted' => $deleted, 'freed' => $freed, 'partial' => true],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 审计：删除备份是不可逆操作，留下操作人与时间
    if(function_exists('log_admin_action') && is_object($DB ?? null)) {
        log_admin_action($DB, 'delete', 'backup_point', 0, ['stamp' => $stamp, 'files' => $deleted]);
    }

    // 按点删除只针对带时间戳的回退点；同目录的 pre_rollback_* 安全转储不在此列，
    // 它们由 prune_old_backups() 统一限数清理。
    echo json_encode([
        'code' => 0,
        'msg'  => '备份点已删除',
        'data' => [
            'stamp'   => $stamp,
            'deleted' => $deleted,
            'freed'   => $freed,
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 不在页面渲染阶段同步请求远程（2 次 curl 最坏会阻塞 20 秒），
// 页面先渲染「正在检测」占位，再由前端异步调用 ?action=check_update 填充。
$localVersion = get_local_version();
?>
<!DOCTYPE html>
<html lang="zh" data-theme="light">
<head>
<meta charset="utf-8">
<script>(function(){try{var t=localStorage.getItem('admin_theme')||'light';document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>在线更新 - <?php echo $lang->admin->title;?></title>
<link rel="stylesheet" href="style/css/admin.css?v=20261214ui3">
<link rel="stylesheet" href="style/css/sweetalert2.min.css">
<link rel="stylesheet" href="style/css/ui3-dialog.css">
<style>
html,body{height:100%;margin:0}body{overflow:auto}.admin-content{padding:16px 28px!important}
/* ============================================================
   在线更新页
   布局沿用系统 .card：宽度、留白、卡片头都保持全站一致，不另外改容器尺寸。
   这里只做两件事：内容居中（文字与按钮），以及少量自有元素（版本徽章、备份点行）的样式。
   按钮一律复用系统 .btn 变体，不自绘颜色与圆角。
   ============================================================ */
/* 内容居中：文字与按钮 */
.ou-center{text-align:center}
.ou-tip{margin:0 0 16px;text-align:center;font-size:13px;color:var(--muted);line-height:1.8}
.ou-tip strong{color:var(--text-2);font-weight:600}
.ou-center-row{display:flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap}
/* ---------- 版本检查与更新 ---------- */
.ou-body{display:flex;flex-direction:column;justify-content:center;min-height:104px}
.ou-checking{display:flex;align-items:center;justify-content:center;gap:10px;padding:24px 0;color:var(--text-2);font-size:13px}
.ou-checking .ou-checking-spin{display:inline-flex;align-items:center}
.ou-checking .ou-checking-spin svg{width:20px;height:20px;color:var(--primary);animation:icon-spin 1.5s linear infinite}
.ou-status-row{display:flex;align-items:flex-start;justify-content:center;gap:24px;flex-wrap:wrap;text-align:center}
.ou-status-item{display:flex;flex-direction:column;gap:4px;text-align:center}
.ou-status-item .label{font-size:12px;color:var(--muted)}
.ou-status-item .value{font-size:16px;font-weight:700;color:var(--text);font-family:var(--mono)}
.ou-status-item .value.plain{font-size:13px;font-weight:600;font-family:inherit;line-height:1.6;padding-top:2px}
.ou-version-compare{display:flex;align-items:center;align-self:flex-end;margin-bottom:2px;color:var(--primary)}
.ou-version-compare svg{width:16px;height:16px}
.ou-status-actions{display:flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap;margin-top:14px}
.ou-status-badge{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:var(--radius-full);font-size:12px;font-weight:600;white-space:nowrap;line-height:1.7}
.ou-badge-update{background:rgba(245,158,11,.12);color:var(--amber);border:1px solid rgba(245,158,11,.3)}
.ou-badge-latest{background:rgba(34,197,94,.12);color:var(--emerald);border:1px solid rgba(34,197,94,.3)}
.ou-badge-error{background:rgba(239,68,119,.1);color:var(--rose);border:1px solid rgba(239,68,119,.28)}
.ou-empty{text-align:center;padding:14px 8px;color:var(--muted);font-size:13px}
/* ---------- 更新日志（数字翻页） ---------- */
/* 只展示当前页的一个版本，避免长列表把页面拉得很长；翻页器在下方 */
.ou-changelog{margin-top:16px;padding-top:14px;border-top:1px solid var(--border)}
.ou-log-pager{display:flex;align-items:center;justify-content:center;gap:10px;margin-top:12px}
.ou-pager-btn{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;padding:0;border:1px solid var(--border);border-radius:var(--radius-s);background:var(--surface);color:var(--text-2);cursor:pointer;transition:color .18s var(--ease),border-color .18s var(--ease),background .18s var(--ease)}
.ou-pager-btn svg{width:15px;height:15px}
/* 复用 chevron-down 图标并旋转成左右箭头，避免为一个方向另加图标资源 */
#ouPagerPrev svg{transform:rotate(90deg)}
#ouPagerNext svg{transform:rotate(-90deg)}
.ou-pager-btn:hover:not(:disabled){color:var(--primary);border-color:var(--primary);background:var(--primary-soft)}
.ou-pager-btn:disabled{opacity:.4;cursor:not-allowed}
/* 数字按钮：每页一个，当前页高亮；页数多时横向滚动而不换行撑破卡片 */
.ou-pager-nums{display:flex;align-items:center;gap:6px;max-width:min(100%,420px);overflow-x:auto;scrollbar-width:none;padding:2px}
.ou-pager-nums::-webkit-scrollbar{display:none}
.ou-pager-num{flex-shrink:0;min-width:30px;height:30px;padding:0 8px;border:1px solid var(--border);border-radius:var(--radius-s);background:var(--surface);color:var(--text-2);font-size:12.5px;font-weight:600;font-family:var(--mono);cursor:pointer;line-height:1;transition:color .18s var(--ease),border-color .18s var(--ease),background .18s var(--ease)}
.ou-pager-num:hover{border-color:var(--primary);color:var(--primary)}
.ou-pager-num.active{background:var(--primary);border-color:var(--primary);color:#fff}
.ou-pager-meta{margin-left:2px;font-size:12px;color:var(--muted);white-space:nowrap}
/* 单版本卡片：标题行左对齐版本号+日期，右侧当前页标记 */
.ou-ver-card{border:1px solid var(--border);border-radius:var(--radius-s);overflow:hidden;background:var(--surface);text-align:left}
.ou-ver-card .ou-ver-head{display:flex;align-items:center;gap:10px;padding:9px 14px;background:var(--surface-2);border-bottom:1px solid var(--border)}
.ou-ver-card .ou-ver-num{font-size:13px;font-weight:700;color:var(--text);font-family:var(--mono)}
.ou-ver-card .ou-ver-date{font-size:12px;color:var(--muted)}
.ou-ver-card .ou-ver-head .ou-ver-latest{margin-left:auto;flex-shrink:0;padding:2px 8px;border-radius:var(--radius-full);background:var(--primary-soft);color:var(--primary);font-size:11px;font-weight:600;line-height:1.7}
.ou-ver-card .ou-ver-body{padding:8px 16px}
.ou-changelog-list{list-style:none;padding:0;margin:0}
.ou-changelog-list li{display:flex;align-items:flex-start;gap:10px;padding:8px 0;border-bottom:1px dashed var(--border);font-size:13px}
.ou-changelog-list li:last-child{border-bottom:none;padding-bottom:2px}
.ou-changelog-list .ou-item-badge{flex-shrink:0;font-size:11px;font-weight:600;padding:2px 8px;border-radius:6px;color:#fff;white-space:nowrap;line-height:1.7}
.ou-changelog-list .ou-item-desc{color:var(--text-2);line-height:1.65}
.ou-info-line{margin:0 0 12px;font-size:12px;color:var(--muted);text-align:center;line-height:1.8}
.ou-info-line code{background:var(--primary-soft);padding:1px 6px;border-radius:4px;color:var(--primary);font-size:12px}
/* ---------- 手动上传更新包 ---------- */
.ou-file-input{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.ou-file-name{display:block;margin-top:10px;text-align:center;font-size:12px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#packageFileLabel{cursor:pointer}
.ou-file-picked{border-color:var(--primary);color:var(--primary);background:var(--primary-soft)}
/* 失败/警告提示条 */
.ou-fallback{margin-top:14px;padding:10px 14px;border-radius:var(--radius-s);background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.28);font-size:12px;color:var(--text-2);line-height:1.75;display:flex;gap:8px;align-items:flex-start;text-align:left}
.ou-fallback svg{flex-shrink:0;width:16px;height:16px;color:var(--amber);margin-top:2px}
.ou-fallback a{color:var(--primary);font-weight:600;text-decoration:none;cursor:pointer}
.ou-fallback a:hover{text-decoration:underline}
/* ---------- 回退到备份点 ---------- */
.ou-mode-row{display:flex;align-items:center;justify-content:center;gap:16px;flex-wrap:wrap;margin-bottom:14px;font-size:13px}
.ou-mode-row>span{color:var(--muted)}
.ou-mode-row label{display:inline-flex;align-items:center;gap:6px;cursor:pointer;color:var(--text-2)}
.ou-mode-row input[type="radio"]{accent-color:var(--primary);cursor:pointer;margin:0}
.ou-backup-list{display:flex;flex-direction:column;gap:8px;margin-bottom:14px;max-height:280px;overflow-y:auto}
.ou-backup-item{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:9px 12px;border:1px solid var(--border);border-radius:var(--radius-s);background:var(--surface);font-size:13px;cursor:pointer;transition:border-color .18s var(--ease),background .18s var(--ease)}
.ou-backup-item:hover{border-color:var(--primary)}
.ou-backup-item.selected{border-color:var(--primary);background:var(--primary-soft)}
.ou-backup-radio{flex-shrink:0;width:15px;height:15px;accent-color:var(--primary);cursor:pointer;margin:0}
.ou-backup-time{font-weight:600;color:var(--text);font-family:var(--mono);font-size:12.5px}
.ou-backup-tags{display:flex;gap:6px;flex-wrap:wrap}
.ou-backup-tag{font-size:11px;padding:2px 8px;border-radius:var(--radius-full);font-weight:600;white-space:nowrap;display:inline-flex;align-items:center;gap:4px}
.ou-tag-db{background:rgba(34,197,94,.12);color:var(--emerald)}
.ou-tag-files{background:var(--primary-soft);color:var(--primary)}
.ou-tag-missing{background:rgba(138,137,163,.16);color:var(--muted)}
/* 删除单个备份点：靠右的图标按钮，避免与「选中该行」的点击冲突 */
.ou-backup-del{flex-shrink:0;margin-left:auto;display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;padding:0;border:1px solid transparent;border-radius:var(--radius-s);background:transparent;color:var(--muted);cursor:pointer;transition:color .18s var(--ease),background .18s var(--ease),border-color .18s var(--ease)}
.ou-backup-del svg{width:15px;height:15px}
.ou-backup-del:hover{color:var(--rose);background:rgba(239,68,119,.1);border-color:rgba(239,68,119,.3)}
.ou-backup-del:disabled{opacity:.45;cursor:not-allowed}
/* ===== 远程公告 / 推广 / 联系方式 ===== */
/* 三者均复用系统既有视觉语言：卡片圆角、chip 标签、icon-btn 按钮、surface 配色 */

/* --- 公告 --- */
.ou-ann-list{display:flex;flex-direction:column;gap:10px}
.ou-ann-item{display:flex;align-items:flex-start;gap:12px;padding:14px 16px;border-radius:var(--radius);border:1px solid var(--border);background:var(--surface);transition:border-color .18s var(--ease)}
.ou-ann-item:hover{border-color:var(--border-strong)}
.ou-ann-icon{flex:none;width:34px;height:34px;border-radius:10px;display:grid;place-items:center}
.ou-ann-icon svg{width:17px;height:17px}
.ou-ann-info .ou-ann-icon{background:rgba(14,165,233,.12);color:var(--sky)}
.ou-ann-success .ou-ann-icon{background:rgba(34,197,94,.12);color:var(--emerald)}
.ou-ann-warning .ou-ann-icon{background:rgba(245,158,11,.15);color:var(--amber)}
.ou-ann-danger .ou-ann-icon{background:rgba(239,68,119,.12);color:var(--rose)}
.ou-ann-main{flex:1;min-width:0}
.ou-ann-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px}
.ou-ann-title{font-size:13.5px;font-weight:600;color:var(--text);line-height:1.5}
.ou-ann-text{font-size:13px;color:var(--text-2);line-height:1.7;word-break:break-word}
.ou-ann-link{flex:none;align-self:center}
.ou-ann-link svg{width:14px;height:14px}

/* --- 推广：紧凑小卡片，圆形图标在左、文字在右 --- */
.ou-ad-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,200px),1fr));gap:10px}
.ou-ad-card{display:flex;align-items:center;gap:10px;padding:10px 12px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-s);text-decoration:none;transition:border-color .18s var(--ease),box-shadow .18s var(--ease)}
a.ou-ad-card:hover{border-color:var(--border-strong);box-shadow:var(--shadow-sm)}
.ou-ad-thumb{flex:none;width:36px;height:36px;border-radius:50%;overflow:hidden;background:var(--surface-2)}
.ou-ad-thumb img{width:100%;height:100%;object-fit:cover;display:block}
.ou-ad-body{flex:1;min-width:0}
.ou-ad-title{font-size:13px;font-weight:600;color:var(--text);line-height:1.4;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ou-ad-desc{font-size:12px;color:var(--muted);line-height:1.5;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ou-ad-go{display:none}

/* --- 联系方式 --- */
.ou-contact-grid{display:flex;flex-wrap:wrap;gap:10px}
.ou-contact-item{display:inline-flex;align-items:center;gap:9px;padding:9px 10px 9px 14px;border:1px solid var(--border);border-radius:var(--radius);background:var(--surface);transition:border-color .18s var(--ease)}
.ou-contact-item:hover{border-color:var(--border-strong)}
.ou-contact-label{font-size:12px;color:var(--muted);font-weight:600}
.ou-contact-value{font-size:13px;color:var(--text);font-weight:500;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ou-contact-value.is-link{color:var(--primary);text-decoration:none}
.ou-contact-value.is-link:hover{text-decoration:underline}
.ou-contact-copy{flex:none;display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;padding:0;border:1px solid var(--border);border-radius:9px;background:var(--surface);color:var(--muted);cursor:pointer;transition:color .18s var(--ease),background .18s var(--ease),border-color .18s var(--ease)}
.ou-contact-copy svg{width:14px;height:14px}
.ou-contact-copy:hover{color:var(--primary);background:var(--primary-soft);border-color:rgba(240,162,2,.35)}
.ou-contact-copy.copied{color:var(--emerald);border-color:rgba(34,197,94,.4);background:rgba(34,197,94,.1)}
.ou-contact-note{width:100%;font-size:12.5px;color:var(--muted);line-height:1.6}
</style>
</head>
<body>
<?php echo icon_sprite(); ?>
<div class="admin-content">

  <div class="page-title">
    <?php echo icon('cloud-download'); ?> 在线更新
  </div>

  <!-- 远程公告：由更新服务下发，关闭时整卡隐藏 -->
  <div class="card" id="remoteAnnCard" style="display:none;">
    <div class="card-header">
      <div class="card-title"><?php echo icon('bullhorn-outline'); ?> 公告</div>
    </div>
    <div class="card-body" id="remoteAnnBody"></div>
  </div>

  <!-- 远程推广：由更新服务下发，关闭时整卡隐藏 -->
  <div class="card" id="remoteAdsCard" style="display:none;">
    <div class="card-header">
      <div class="card-title"><?php echo icon('image-multiple-outline'); ?> 推广</div>
    </div>
    <div class="card-body" id="remoteAdsBody"></div>
  </div>

  <!-- 远程联系方式：由更新服务下发，关闭时整卡隐藏 -->
  <div class="card" id="remoteContactCard" style="display:none;">
    <div class="card-header">
      <div class="card-title"><?php echo icon('card-account-mail-outline'); ?> 联系方式</div>
    </div>
    <div class="card-body" id="remoteContactBody"></div>
  </div>

  <!-- 卡片一：版本检查与更新 -->
  <div class="card">
    <div class="card-header">
      <div class="card-title" style="display:flex;justify-content:space-between;align-items:center;width:100%;gap:10px;flex-wrap:wrap;">
        <span><?php echo icon('cloud-download'); ?> 版本检查与更新</span>
        <button type="button" class="btn btn-ghost btn-sm" id="btnRefreshUpdate" onclick="refreshRemoteUpdate(true)">
          <?php echo icon('refresh'); ?> 重新检查
        </button>
      </div>
    </div>
    <div class="card-body">
      <!--
        版本结果区：初始只渲染一行「正在检测」。
        结果返回前不输出任何版本号/徽章骨架，避免与异步结果叠加造成新旧两块并存、
        高度来回跳动的错乱感。完整信息由 renderRemoteUpdate() 一次性渲染。
      -->
      <div class="ou-body" id="ouBody">
        <div class="ou-checking">
          <span class="ou-checking-spin"><?php echo icon('loading'); ?></span>
          <span>正在检测…</span>
        </div>
      </div>
    </div>
  </div>

  <!-- 卡片二：手动上传更新包（在线更新任一环节失败时的兜底通道） -->
  <div class="card">
    <div class="card-header">
      <div class="card-title"><?php echo icon('upload'); ?> 手动上传更新包</div>
    </div>
    <div class="card-body">
      <p class="ou-tip">
        在线更新失败时（服务器无法访问更新服务、下载中断、签名缺失等），可下载更新包后在此上传安装。
        上传后走与在线更新完全相同的流程：<strong>全量备份 → 暂存校验 → 原子换入 → 失败回滚</strong>。
      </p>
      <form id="uploadUpdateForm" onsubmit="return false;">
        <input type="file" id="packageFile" name="package" accept=".zip" class="ou-file-input">
        <div class="ou-center-row">
          <label for="packageFile" class="btn btn-ghost" id="packageFileLabel">
            <?php echo icon('upload'); ?> 选择 ZIP 更新包
          </label>
          <button type="button" class="btn btn-primary" id="btnUploadPackage" onclick="submitUploadPackage()" disabled>
            <?php echo icon('cloud-upload-outline'); ?> 上传并更新
          </button>
        </div>
      </form>
      <span class="ou-file-name" id="packageFileName">未选择文件</span>
      <div id="uploadFallbackTip" class="ou-fallback" style="display:none;">
        <?php echo icon('alert'); ?>
        <span>
          在线更新未成功。<a onclick="document.getElementById('packageFile').click();return false;">选择更新包手动上传</a>，
          或前往官网下载对应版本的 ZIP 包后在本页安装。
        </span>
      </div>
    </div>
  </div>

  <!-- 卡片三：回退到备份点 -->
  <div class="card">
    <div class="card-header">
      <div class="card-title"><?php echo icon('history'); ?> 回退到备份点</div>
    </div>
    <div class="card-body">
      <p class="ou-tip">
        更新失败或系统出现异常时，可回退到某次更新前的状态。
        每次更新都会自动建立配套的<strong>数据库备份 + 源码备份</strong>回退点，
        回退前还会为当前状态再做一次安全转储，选错回退点也能再退回来。
        <br>系统自动保留最近 3 个回退点、3 组安全转储，更早的会在更新或回退后清理；
        不再需要的回退点可点右侧 <strong>删除</strong> 立即释放空间，删除前需二次确认。
      </p>

      <div class="ou-mode-row">
        <span>回退范围：</span>
        <label><input type="radio" name="rollbackMode" value="both" checked> 源码 + 数据库</label>
        <label><input type="radio" name="rollbackMode" value="files"> 仅源码</label>
        <label><input type="radio" name="rollbackMode" value="db"> 仅数据库</label>
      </div>

      <div class="ou-backup-list" id="backupList">
        <div class="ou-empty">正在读取备份点…</div>
      </div>

      <div class="ou-center-row">
        <button type="button" class="btn btn-ghost" onclick="loadBackupPoints()">
          <?php echo icon('refresh'); ?> 刷新列表
        </button>
        <button type="button" class="btn btn-danger" id="btnRollback" onclick="doRollback()" disabled>
          <?php echo icon('history'); ?> 执行回退
        </button>
      </div>

      <div id="rollbackTip" class="ou-fallback" style="display:none;background:rgba(239,68,119,.07);border-color:rgba(239,68,119,.28)">
        <?php echo icon('alert'); ?>
        <span id="rollbackTipText"></span>
      </div>
    </div>
  </div>

</div>

<script>
// 重新检查更新（AJAX，GET 只读查询无需 CSRF）
// 检测期间仅显示占位，结果返回后整体渲染一次，避免新旧内容叠加。
function renderChecking() {
    var body = document.getElementById('ouBody');
    if(!body) return;
    body.innerHTML = '<div class="ou-checking">' +
        '<span class="ou-checking-spin">' + eeIcon('loading') + '</span>' +
        '<span>正在检测…</span>' +
        '</div>';
}

function refreshRemoteUpdate(force) {
    var btn = document.getElementById('btnRefreshUpdate');
    var body = document.getElementById('ouBody');
    if(!btn || !body) return;
    btn.disabled = true;
    btn.innerHTML = ''+eeIcon('loading','icon-spin')+' 检查中...';
    // 先清空旧结果，只留「正在检测」，结果回来后再整体渲染一次
    renderChecking();
    // force=1 绕过服务端 30 分钟缓存（用户主动点「重新检查」时用）
    var url = 'changelog.php?action=check_update' + (force ? '&force=1' : '');
    fetch(url, {credentials: 'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(res){
          renderRemoteUpdate(res);
          renderRemoteContent(res.remote_content);
          btn.disabled = false;
          btn.innerHTML = ''+eeIcon('refresh')+' 重新检查';
      })
      .catch(function(err){
          renderCheckingFailed('请求失败：' + String(err));
          btn.disabled = false;
          btn.innerHTML = ''+eeIcon('refresh')+' 重新检查';
      });
}

// 远程公告 / 推广 / 联系方式：三个独立卡片，各自按 enabled 决定显示
// 服务端保证三段结构固定：关闭时 enabled=false 且内容已清空，因此只看 enabled
function renderRemoteContent(rc) {
    renderRemoteAnnouncements(rc && rc.announcements);
    renderRemoteAds(rc && rc.ads);
    renderRemoteContact(rc && rc.contact);
}

var OU_ANN_LEVELS = {
    info:    { cls: 'ou-ann-info',    icon: 'information-outline',  label: '通知' },
    success: { cls: 'ou-ann-success', icon: 'check-circle',         label: '完成' },
    warning: { cls: 'ou-ann-warning', icon: 'alert-outline',        label: '注意' },
    danger:  { cls: 'ou-ann-danger',  icon: 'alert-circle-outline', label: '重要' }
};

function renderRemoteAnnouncements(ann) {
    var card = document.getElementById('remoteAnnCard');
    var body = document.getElementById('remoteAnnBody');
    if(!card || !body) return;

    if(!ann || !ann.enabled || !Array.isArray(ann.items) || ann.items.length === 0) {
        card.style.display = 'none';
        body.innerHTML = '';
        return;
    }

    var html = '<div class="ou-ann-list">';
    ann.items.forEach(function(a){
        if(!a) return;
        var meta = OU_ANN_LEVELS[a.level] || OU_ANN_LEVELS.info;
        var title = escapeHtml(a.title || '');
        var content = escapeHtml(a.content || '');
        var link = (typeof a.link === 'string' && /^https?:\/\//i.test(a.link)) ? a.link : '';
        html += '<div class="ou-ann-item ' + meta.cls + '">'
             +    '<div class="ou-ann-icon">' + eeIcon(meta.icon) + '</div>'
             +    '<div class="ou-ann-main">'
             +      '<div class="ou-ann-head">'
             +        (title ? '<span class="ou-ann-title">' + title + '</span>' : '')
             +        '<span class="chip">' + meta.label + '</span>'
             +      '</div>'
             +      (content ? '<div class="ou-ann-text">' + content + '</div>' : '')
             +    '</div>'
             +    (link ? '<a class="btn btn-ghost btn-sm ou-ann-link" href="' + escapeHtml(link) + '" target="_blank" rel="noopener noreferrer">'
                        + escapeHtml(a.link_text || '查看详情') + eeIcon('open-in-new') + '</a>' : '')
             +  '</div>';
    });
    html += '</div>';

    body.innerHTML = html;
    card.style.display = '';
}

function renderRemoteAds(ads) {
    var card = document.getElementById('remoteAdsCard');
    var body = document.getElementById('remoteAdsBody');
    if(!card || !body) return;

    if(!ads || !ads.enabled || !Array.isArray(ads.items) || ads.items.length === 0) {
        card.style.display = 'none';
        body.innerHTML = '';
        return;
    }

    var html = '<div class="ou-ad-grid">';
    ads.items.forEach(function(ad){
        if(!ad) return;
        var title = escapeHtml(ad.title || '');
        var desc = escapeHtml(ad.desc || '');
        var img = (typeof ad.image === 'string' && (/^https?:\/\//i.test(ad.image) || ad.image.charAt(0) === '/')) ? ad.image : '';
        var link = (typeof ad.link === 'string' && /^https?:\/\//i.test(ad.link)) ? ad.link : '';

        var inner = (img ? '<div class="ou-ad-thumb"><img src="' + escapeHtml(img) + '" alt="' + title + '" loading="lazy"></div>' : '')
                  + '<div class="ou-ad-body">'
                  +   (title ? '<div class="ou-ad-title">' + title + '</div>' : '')
                  +   (desc ? '<div class="ou-ad-desc">' + desc + '</div>' : '')
                  + '</div>';

        html += link
            ? '<a class="ou-ad-card" href="' + escapeHtml(link) + '" target="_blank" rel="noopener noreferrer">' + inner + '</a>'
            : '<div class="ou-ad-card">' + inner + '</div>';
    });
    html += '</div>';

    body.innerHTML = html;
    card.style.display = '';
}

function renderRemoteContact(contact) {
    var card = document.getElementById('remoteContactCard');
    var body = document.getElementById('remoteContactBody');
    if(!card || !body) return;

    if(!contact || !contact.enabled) {
        card.style.display = 'none';
        body.innerHTML = '';
        return;
    }

    var rows = [];
    if(contact.email)  rows.push(['邮箱', contact.email, 'mailto:' + contact.email]);
    if(contact.qq)     rows.push(['QQ', contact.qq, '']);
    if(contact.wechat) rows.push(['微信', contact.wechat, '']);
    if(contact.phone)  rows.push(['电话', contact.phone, '']);
    if(contact.url)    rows.push(['网站', contact.url, /^https?:\/\//i.test(contact.url) ? contact.url : '']);

    if(rows.length === 0 && !contact.text) {
        card.style.display = 'none';
        body.innerHTML = '';
        return;
    }

    var html = '<div class="ou-contact-grid">';
    rows.forEach(function(r){
        var label = escapeHtml(r[0]);
        var val = escapeHtml(r[1]);
        // 复制按钮携带真实值：data 属性会被浏览器解码，因此按 HTML 属性规则转义
        var raw = String(r[1]).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        html += '<div class="ou-contact-item">'
             +    '<span class="ou-contact-label">' + label + '</span>'
             +    (r[2]
                    ? '<a class="ou-contact-value is-link" href="' + escapeHtml(r[2]) + '" target="_blank" rel="noopener noreferrer">' + val + '</a>'
                    : '<span class="ou-contact-value">' + val + '</span>')
             +    '<button type="button" class="ou-contact-copy" data-copy="' + raw + '" title="复制" aria-label="复制' + label + '">'
             +      eeIcon('content-copy')
             +    '</button>'
             +  '</div>';
    });
    if(contact.text) {
        html += '<div class="ou-contact-note">' + escapeHtml(contact.text) + '</div>';
    }
    html += '</div>';

    body.innerHTML = html;
    card.style.display = '';

    // 复制按钮：事件委托只绑定一次，避免重复渲染时叠加监听
    if(!body.dataset.copyBound) {
        body.dataset.copyBound = '1';
        body.addEventListener('click', function(e){
            var btn = e.target.closest('.ou-contact-copy');
            if(!btn) return;
            var text = btn.getAttribute('data-copy') || '';

            var done = function(){
                btn.classList.add('copied');
                btn.innerHTML = eeIcon('check');
                setTimeout(function(){
                    btn.classList.remove('copied');
                    btn.innerHTML = eeIcon('content-copy');
                }, 1600);
            };
            var fallbackCopy = function(){
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); done(); }
                catch(err) { Swal.fire('提示', '复制失败，请手动选择文本', 'warning'); }
                document.body.removeChild(ta);
            };

            if(navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done).catch(fallbackCopy);
            } else {
                fallbackCopy();
            }
        });
    }
}

// 检测失败：同样一次性替换整个区块，不残留「正在检测」
function renderCheckingFailed(reason) {
    var body = document.getElementById('ouBody');
    if(!body) return;
    body.innerHTML =
        '<div class="ou-status-row">' +
          '<div class="ou-status-item"><span class="label">本地版本</span>' +
          '<span class="value">v' + escapeHtml('<?php echo htmlspecialchars($localVersion, ENT_QUOTES, 'UTF-8'); ?>') + '</span></div>' +
        '</div>' +
        '<div class="ou-status-actions">' +
          '<span class="ou-status-badge ou-badge-error">' + eeIcon('alert-circle-outline') + ' 检查失败</span>' +
        '</div>' +
        '<div class="ou-empty">' + escapeHtml(reason) + '</div>';
}

// 版本信息统一由这里渲染：数字一排居中，徽章与升级按钮单独一行居中，
// 更新日志放在分隔线下方，避免各元素挤在同一条侧向排列的行里。
function renderRemoteUpdate(res) {
    var body = document.getElementById('ouBody');
    if(!body) return;
    var local = res.local_version || '?';
    var remote = res.remote || {};
    if(!remote.ok) {
        // 取不到版本信息：若日志可取则降级展示，否则显示错误
        var cl = remote.changelog;
        if(cl && Array.isArray(cl) && cl.length > 0) {
            body.innerHTML =
                '<div class="ou-status-row">' +
                  '<div class="ou-status-item"><span class="label">本地版本</span><span class="value">v' + escapeHtml(local) + '</span></div>' +
                '</div>' +
                '<div class="ou-status-actions">' +
                  '<span class="ou-status-badge ou-badge-error">'+eeIcon('alert-circle-outline')+' 未取到版本信息</span>' +
                '</div>' +
                '<div class="ou-info-line">'+eeIcon('information-outline')+' ' + escapeHtml(remote.error || '无法连接更新服务') + '，仅展示更新日志。</div>' +
                '<div class="ou-changelog">' + renderChangelogHtml(cl) + '</div>';
        } else {
            body.innerHTML =
                '<div class="ou-status-row">' +
                  '<div class="ou-status-item"><span class="label">本地版本</span><span class="value">v' + escapeHtml(local) + '</span></div>' +
                '</div>' +
                '<div class="ou-status-actions">' +
                  '<span class="ou-status-badge ou-badge-error">'+eeIcon('alert-circle-outline')+' 检查失败</span>' +
                '</div>' +
                '<div class="ou-empty">' + escapeHtml(remote.error || '无法连接更新服务') + '</div>';
        }
        return;
    }
    var v = remote.version || {};
    var remoteVer = v.latest_version || '-';
    var releaseDate = v.release_date || '-';
    var hasUpdate = res.has_update;

    // 来源标识：让管理员知道这次结果来自哪个源
    var srcLine = remote.cached
        ? '<div class="ou-info-line">' + eeIcon('information-outline')
          + ' 缓存结果，点右上角「重新检查」可刷新</div>'
        : '';

    var badgeHtml = hasUpdate
        ? '<span class="ou-status-badge ou-badge-update">'+eeIcon('arrow-up-bold-circle-outline')+' 发现新版本</span>' +
          '<button class="btn btn-primary" id="btnDoUpdate" onclick="doUpdate()">'+eeIcon('cloud-upload-outline')+' 在线升级</button>'
        : '<span class="ou-status-badge ou-badge-latest">'+eeIcon('check-circle-outline')+' 已是最新版本</span>';
    body.innerHTML =
        '<div class="ou-status-row">' +
          '<div class="ou-status-item"><span class="label">本地版本</span><span class="value">v' + escapeHtml(local) + '</span></div>' +
          '<div class="ou-version-compare">'+eeIcon('arrow-right')+'</div>' +
          '<div class="ou-status-item"><span class="label">远程最新</span><span class="value">v' + escapeHtml(remoteVer) + '</span></div>' +
          '<div class="ou-status-item"><span class="label">发布日期</span><span class="value plain">' + escapeHtml(releaseDate) + '</span></div>' +
        '</div>' +
        srcLine +
        '<div class="ou-status-actions">' + badgeHtml + '</div>' +
        '<div class="ou-changelog">' + renderChangelogHtml(remote.changelog) + '</div>';
}

// ============================================================
// 更新日志：数字翻页
// 一次只渲染一个版本的卡片，下方用数字按钮切换。
// 为什么不全部平铺：版本累积后（每条少则数条多则十几条）会把页面拉得很长，
// 而管理员通常只关心最新一两版，旧版本按需翻看即可。
// ============================================================
var ouLogData = [];   // 已按版本号降序排好的日志数组
var ouLogPage = 1;    // 当前页（从 1 开始，即版本序号）

// 版本号降序比较：'1.3.10' 必须排在 '1.3.9' 之前，因此逐段按数值比而非字符串比
function ouCompareVersionDesc(a, b) {
    var pa = String(a.version || '0').split('.');
    var pb = String(b.version || '0').split('.');
    var len = Math.max(pa.length, pb.length);
    for(var i = 0; i < len; i++) {
        var na = parseInt(pa[i] || '0', 10);
        var nb = parseInt(pb[i] || '0', 10);
        if(na !== nb) return nb - na;
    }
    return 0;
}

// 单个版本卡片
function ouBuildLogCard(entry, isLatest) {
    if(!entry) return '';
    var ev = escapeHtml(entry.version || '');
    var ed = escapeHtml(entry.date || '');
    var html = '<div class="ou-ver-card"><div class="ou-ver-head">'
             +   '<span class="ou-ver-num">v' + ev + '</span>'
             +   '<span class="ou-ver-date">' + ed + '</span>'
             +   (isLatest ? '<span class="ou-ver-latest">最新</span>' : '')
             + '</div><div class="ou-ver-body"><ul class="ou-changelog-list">';
    var items = Array.isArray(entry.items) ? entry.items : [];
    if(items.length === 0) {
        html += '<li><span class="ou-item-desc">该版本无详细条目</span></li>';
    } else {
        items.forEach(function(item){
            if(!item) return;
            var badge = getRemoteTypeBadge(item.type || '');
            html += '<li><span class="ou-item-badge ' + badge[0] + '">' + badge[1] + '</span>'
                 +  '<span class="ou-item-desc">' + escapeHtml(item.description || '') + '</span></li>';
        });
    }
    html += '</ul></div></div>';
    return html;
}

// 数字按钮组：当前页高亮，其余可点
function ouBuildPagerNums() {
    var html = '';
    for(var i = 1; i <= ouLogData.length; i++) {
        var ver = escapeHtml(ouLogData[i - 1].version || '');
        html += '<button type="button" class="ou-pager-num' + (i === ouLogPage ? ' active' : '') + '"'
             +  ' onclick="ouGoLogPage(' + i + ')"'
             +  ' title="v' + ver + '"'
             +  ' aria-label="第 ' + i + ' 页，v' + ver + '"'
             +  (i === ouLogPage ? ' aria-current="page"' : '')
             +  '>' + i + '</button>';
    }
    return html;
}

function renderChangelogHtml(cl) {
    ouLogData = [];
    ouLogPage = 1;

    if(cl && Array.isArray(cl) && cl.length > 0) {
        ouLogData = cl.slice().sort(ouCompareVersionDesc);
    }
    if(ouLogData.length === 0) {
        return '<div class="ou-empty">远程暂无更新日志</div>';
    }

    var total = ouLogData.length;
    var html = '<div class="ou-log-view" id="ouLogView">'
             +   ouBuildLogCard(ouLogData[0], true)
             + '</div>';

    // 只有一个版本时没有必要显示翻页器，纯噪音
    if(total > 1) {
        html += '<div class="ou-log-pager">'
             +    '<button type="button" class="ou-pager-btn" id="ouPagerPrev" onclick="ouGoLogPage(ouLogPage - 1)"'
             +    ' disabled aria-label="上一版本">' + eeIcon('chevron-down') + '</button>'
             +    '<div class="ou-pager-nums" id="ouPagerNums">' + ouBuildPagerNums() + '</div>'
             +    '<button type="button" class="ou-pager-btn" id="ouPagerNext" onclick="ouGoLogPage(ouLogPage + 1)"'
             +    ' aria-label="下一版本">' + eeIcon('chevron-down') + '</button>'
             +    '<span class="ou-pager-meta">共 ' + total + ' 个版本</span>'
             +  '</div>';
    }
    return html;
}

// 翻页：只重绘视口与按钮状态，不重建整个区块，避免闪烁
function ouGoLogPage(page) {
    var total = ouLogData.length;
    if(total === 0) return;

    var p = parseInt(page, 10);
    if(isNaN(p)) p = 1;
    if(p < 1) p = 1;
    if(p > total) p = total;

    var changed = (p !== ouLogPage);
    ouLogPage = p;

    var view = document.getElementById('ouLogView');
    if(view) view.innerHTML = ouBuildLogCard(ouLogData[p - 1], p === 1);

    var nums = document.getElementById('ouPagerNums');
    if(nums) nums.innerHTML = ouBuildPagerNums();

    var prev = document.getElementById('ouPagerPrev');
    var next = document.getElementById('ouPagerNext');
    if(prev) prev.disabled = (p === 1);
    if(next) next.disabled = (p === total);

    // 翻页后把视口滚回卡片顶部：上一页高度可能更高，不滚会导致标题被切在视口外
    if(changed && view && view.scrollIntoView) {
        view.scrollIntoView({block: 'nearest'});
    }
}

function getRemoteTypeBadge(type) {
    var map = {
        'feature': ['bg-primary', '新功能'],
        'fix': ['bg-danger', '修复'],
        'improvement': ['bg-success', '优化'],
        'security': ['bg-warning text-dark', '安全'],
        'breaking': ['bg-purple', '破坏性'],
        'deprecation': ['bg-secondary', '废弃']
    };
    var key = (type || '').toLowerCase().trim();
    return map[key] || ['bg-secondary', escapeHtml(type)];
}

function escapeHtml(str) {
    if(str === null || str === undefined) return '';
    return String(str).replace(/[&<>"']/g, function(c){
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
}
</script>
<script src="style/js/sweetalert2.min.js"></script>
<script src="style/js/ui3-dialog.js"></script>
<script src="style/js/cmodal.js"></script>
<meta name="csrf-token" content="<?php echo function_exists('csrf_token') ? csrf_token() : ''; ?>">
<script>
// 在线升级（POST + CSRF，危险操作需二次确认）
function doUpdate() {
    var csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    var btn = document.getElementById('btnDoUpdate');

    if(typeof Swal === 'undefined') {
        alert2('SweetAlert2 未加载，无法显示确认弹窗');
        return;
    }

    Swal.fire({
        title: '确认在线升级？',
        html: '<div style="text-align:left;line-height:1.8">系统将自动执行以下步骤：<br>'
            + '1. 下载远程更新包<br>'
            + '2. SHA-256 签名校验<br>'
            + '3. 建立回退点：备份数据库 + 全量备份源码<br>'
            + '4. 暂存校验后原子换入（失败自动回滚）<br>'
            + '5. 清理新版本已移除的旧文件<br>'
            + '6. 被动识别新版本号<br><br>'
            + '<span style="color:var(--color-text-muted);font-size:0.82rem">备份存于 backup/，失败后可在本页「回退到备份点」还原</span><br>'
            + '<span style="color:var(--color-danger);font-size:0.84rem">更新期间请勿关闭页面，更新完成后页面将自动刷新</span>'
            + '</div>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '确认升级',
        cancelButtonText: '取消',
        confirmButtonColor: '#6366f1',
        cancelButtonColor: '#94a3b8',
        reverseButtons: true
    }).then(function(result) {
        if(!result.isConfirmed) return;

        // 禁用按钮，显示进度
        if(btn) {
            btn.disabled = true;
            btn.innerHTML = ''+eeIcon('loading','icon-spin')+' 升级中...';
        }

        Swal.fire({
            title: '正在升级',
            html: '<div id="updateProgress" style="text-align:left;line-height:2;font-size:0.88rem">'
                + ''+eeIcon('loading','icon-spin')+' 下载更新包中...<br>'
                + '<span style="color:var(--color-text-muted)">请耐心等待，勿关闭页面</span>'
                + '</div>',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false
        });

        var formData = new FormData();
        formData.append('csrf_token', csrfToken);

        fetch('changelog.php?action=do_update', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrfToken }
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if(res.code === 0 && res.data && res.data.success) {
                // 成功时只展示结论性摘要：完整步骤有十几条技术细节，堆在这里反而淹没结论。
                // 完整 steps 仍保留在响应里，供失败与部分完成时展示。
                var summaryHtml = (res.data.summary || []).map(function(s) {
                    return '<div style="color:var(--color-success)">'+eeIcon('check-circle')+' ' + escapeHtml(s) + '</div>';
                }).join('');
                Swal.fire({
                    title: '升级成功',
                    html: '<div style="text-align:left;line-height:2;font-size:0.88rem">' + summaryHtml + '</div>',
                    icon: 'success',
                    confirmButtonText: '确定',
                    confirmButtonColor: '#6366f1',
                    timer: 3000,
                    timerProgressBar: true
                }).then(function() {
                    // 局部刷新更新区块
                    refreshRemoteUpdate();
                    if(btn) {
                        btn.disabled = false;
                        btn.innerHTML = ''+eeIcon('cloud-upload-outline')+' 在线升级';
                    }
                });
            } else {
                // 在线更新失败 → 明确引导改用手动上传，避免用户卡在这一步无路可走
                showUploadFallback();
                Swal.fire({
                    title: '在线升级失败',
                    html: '<div style="text-align:left;line-height:1.8;font-size:0.88rem">'
                        + escapeHtml(res.msg || '未知错误')
                        + '<br><br><span style="color:var(--color-text-muted)">可下载更新包后使用下方的「手动上传更新包」完成更新。</span>'
                        + '</div>',
                    icon: 'error',
                    confirmButtonText: '去手动上传',
                    showCancelButton: true,
                    cancelButtonText: '关闭',
                    confirmButtonColor: '#6366f1',
                    cancelButtonColor: '#94a3b8',
                    reverseButtons: true
                }).then(function(r){
                    if(r.isConfirmed) {
                        var f = document.getElementById('packageFile');
                        if(f) f.click();
                    }
                });
                if(btn) {
                    btn.disabled = false;
                    btn.innerHTML = ''+eeIcon('cloud-upload-outline')+' 在线升级';
                }
            }
        })
        .catch(function(err) {
            showUploadFallback();
            Swal.fire({
                title: '网络错误',
                html: '<div style="text-align:left;line-height:1.8;font-size:0.88rem">'
                    + escapeHtml(String(err))
                    + '<br><br><span style="color:var(--color-text-muted)">可下载更新包后使用下方的「手动上传更新包」完成更新。</span>'
                    + '</div>',
                icon: 'error',
                confirmButtonText: '去手动上传',
                showCancelButton: true,
                cancelButtonText: '关闭',
                confirmButtonColor: '#6366f1',
                cancelButtonColor: '#94a3b8',
                reverseButtons: true
            }).then(function(r){
                if(r.isConfirmed) {
                    var f = document.getElementById('packageFile');
                    if(f) f.click();
                }
            });
            if(btn) {
                btn.disabled = false;
                btn.innerHTML = ''+eeIcon('cloud-upload-outline')+' 在线升级';
            }
        });
    });
}

// 显示手动上传兜底提示条
function showUploadFallback() {
    var tip = document.getElementById('uploadFallbackTip');
    if(tip) tip.style.display = 'flex';
}

// 手动上传更新包：与在线更新共用后端换入逻辑，仅"包从哪来"不同
function submitUploadPackage() {
    var input = document.getElementById('packageFile');
    var btn = document.getElementById('btnUploadPackage');
    if(!input || !input.files || !input.files.length) {
        Swal.fire({title:'请先选择更新包', text:'请点击「选择 ZIP 更新包」挑选本地文件', icon:'warning', confirmButtonColor:'#6366f1'});
        return;
    }
    var file = input.files[0];
    // 前端先挡一层，避免把明显不对的文件传上去浪费一次全量备份
    if(!/\.zip$/i.test(file.name)) {
        Swal.fire({title:'文件格式不正确', text:'更新包必须是 .zip 格式', icon:'error', confirmButtonColor:'#6366f1'});
        return;
    }

    var csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    Swal.fire({
        title: '确认上传并更新？',
        html: '<div style="text-align:left;line-height:1.8;font-size:0.88rem">'
            + '即将安装：<b>' + escapeHtml(file.name) + '</b><br>'
            + '文件体积：' + (file.size / 1048576).toFixed(2) + ' MB<br><br>'
            + '执行步骤：<br>'
            + '1. 校验更新包结构<br>'
            + '2. 建立回退点：备份数据库 + 全量备份源码<br>'
            + '3. 暂存校验后原子换入（失败自动回滚）<br>'
            + '4. 清理新版本已移除的旧文件<br>'
            + '5. 识别新版本号<br><br>'
            + '<span style="color:var(--color-text-muted);font-size:0.82rem">备份存于 backup/，失败后可在本页「回退到备份点」还原</span><br>'
            + '<span style="color:var(--color-danger);font-size:0.84rem">更新期间请勿关闭页面，完成后页面将自动刷新</span>'
            + '</div>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '确认更新',
        cancelButtonText: '取消',
        confirmButtonColor: '#6366f1',
        cancelButtonColor: '#94a3b8',
        reverseButtons: true
    }).then(function(result) {
        if(!result.isConfirmed) return;

        if(btn) {
            btn.disabled = true;
            btn.innerHTML = ''+eeIcon('loading','icon-spin')+' 更新中...';
        }

        Swal.fire({
            title: '正在更新',
            html: '<div style="text-align:left;line-height:2;font-size:0.88rem">'
                + ''+eeIcon('loading','icon-spin')+' 上传并安装更新包中...<br>'
                + '<span style="color:var(--color-text-muted)">请耐心等待，勿关闭页面</span>'
                + '</div>',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false
        });

        var formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('package', file);

        fetch('changelog.php?action=upload_update', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrfToken }
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if(res.code === 0 && res.data && res.data.success) {
                // 同在线升级：只展示结论性摘要
                var summaryHtml = (res.data.summary || []).map(function(s) {
                    return '<div style="color:var(--color-success)">'+eeIcon('check-circle')+' ' + escapeHtml(s) + '</div>';
                }).join('');
                Swal.fire({
                    title: '更新成功',
                    html: '<div style="text-align:left;line-height:2;font-size:0.88rem">' + summaryHtml + '</div>',
                    icon: 'success',
                    confirmButtonText: '确定',
                    confirmButtonColor: '#6366f1',
                    timer: 3000,
                    timerProgressBar: true
                }).then(function() {
                    resetUploadForm();
                    refreshRemoteUpdate();
                });
            } else {
                Swal.fire({
                    title: '更新失败',
                    text: res.msg || '未知错误',
                    icon: 'error',
                    confirmButtonText: '确定',
                    confirmButtonColor: '#6366f1'
                });
                resetUploadButton();
            }
        })
        .catch(function(err) {
            Swal.fire({
                title: '上传失败',
                text: String(err),
                icon: 'error',
                confirmButtonText: '确定',
                confirmButtonColor: '#6366f1'
            });
            resetUploadButton();
        });
    });
}

function resetUploadButton() {
    var btn = document.getElementById('btnUploadPackage');
    if(btn) {
        btn.disabled = false;
        btn.innerHTML = ''+eeIcon('cloud-upload-outline')+' 上传并更新';
    }
}

function resetUploadForm() {
    var input = document.getElementById('packageFile');
    var nameEl = document.getElementById('packageFileName');
    if(input) input.value = '';
    if(nameEl) nameEl.textContent = '未选择文件';
    var btn = document.getElementById('btnUploadPackage');
    if(btn) {
        btn.disabled = true;
        btn.innerHTML = ''+eeIcon('cloud-upload-outline')+' 上传并更新';
    }
}

// 绑定文件选择：更新文件名显示并启用上传按钮
document.addEventListener('DOMContentLoaded', function(){
    var input = document.getElementById('packageFile');
    var nameEl = document.getElementById('packageFileName');
    var btn = document.getElementById('btnUploadPackage');
    if(!input) return;
    input.addEventListener('change', function(){
        var label = document.getElementById('packageFileLabel');
        if(input.files && input.files.length) {
            var f = input.files[0];
            if(nameEl) nameEl.textContent = f.name + '（' + (f.size / 1048576).toFixed(2) + ' MB）';
            if(/\.zip$/i.test(f.name)) {
                if(btn) btn.disabled = false;
                if(label) label.classList.add('ou-file-picked');
            } else {
                if(btn) btn.disabled = true;
                if(nameEl) nameEl.textContent = '仅支持 .zip 格式';
                if(label) label.classList.remove('ou-file-picked');
            }
        } else {
            if(nameEl) nameEl.textContent = '未选择文件';
            if(btn) btn.disabled = true;
            if(label) label.classList.remove('ou-file-picked');
        }
    });

    // 切换回退范围时重新校验：选中的备份点可能不支持该范围
    document.querySelectorAll('input[name="rollbackMode"]').forEach(function(el){
        el.addEventListener('change', function(){
            var idx = 0;
            for(var i = 0; i < backupPoints.length; i++) {
                if(backupPoints[i].stamp === selectedStamp) { idx = i; break; }
            }
            selectBackupPoint(idx);
        });
    });

    loadBackupPoints();
});

// ============================================================
// 回退：列出备份点 + 执行回退
// ============================================================
var backupPoints = [];
var selectedStamp = '';

function formatSize(bytes) {
    if(!bytes) return '0 B';
    if(bytes < 1024) return bytes + ' B';
    if(bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / 1048576).toFixed(2) + ' MB';
}

function loadBackupPoints() {
    var list = document.getElementById('backupList');
    var btn = document.getElementById('btnRollback');
    if(!list) return;

    list.innerHTML = '<div class="ou-empty" style="padding:12px">'+eeIcon('loading','icon-spin')+' 正在读取备份点…</div>';
    if(btn) btn.disabled = true;

    fetch('changelog.php?action=list_backups', {credentials: 'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(res){
          backupPoints = res.points || [];
          selectedStamp = '';
          renderBackupPoints();
      })
      .catch(function(err){
          list.innerHTML = '<div class="ou-empty" style="padding:12px;color:var(--color-danger)">读取备份点失败：' + escapeHtml(String(err)) + '</div>';
      });
}

function renderBackupPoints() {
    var list = document.getElementById('backupList');
    var btn = document.getElementById('btnRollback');
    if(!list) return;

    if(backupPoints.length === 0) {
        list.innerHTML = '<div class="ou-empty" style="padding:12px">暂无备份点。执行一次在线更新或手动上传后会自动生成。</div>';
        if(btn) btn.disabled = true;
        return;
    }

    var html = '';
    backupPoints.forEach(function(p, idx){
        var tags = '';
        tags += p.has_db
            ? '<span class="ou-backup-tag ou-tag-db">'+eeIcon('database')+' 数据库 ' + formatSize(p.db_size) + '</span>'
            : '<span class="ou-backup-tag ou-tag-missing">无数据库备份</span>';
        tags += p.has_files
            ? '<span class="ou-backup-tag ou-tag-files">'+eeIcon('package-variant-closed')+' 源码 ' + formatSize(p.files_size) + '</span>'
            : '<span class="ou-backup-tag ou-tag-missing">无源码备份</span>';

        html += '<div class="ou-backup-item" id="bp_' + idx + '" onclick="selectBackupPoint(' + idx + ')">'
              +   '<input type="radio" class="ou-backup-radio" name="backupPoint" ' + (idx === 0 ? 'checked' : '') + '>'
              +   '<span class="ou-backup-time">' + escapeHtml(p.time) + '</span>'
              +   '<span class="ou-backup-tags">' + tags + '</span>'
              +   '<button type="button" class="ou-backup-del" title="删除此备份点"'
              +     ' onclick="event.stopPropagation();deleteBackupPoint(' + idx + ')"'
              +     ' aria-label="删除此备份点">' + eeIcon('delete') + '</button>'
              + '</div>';
    });
    list.innerHTML = html;

    // 默认选中最新一条
    selectBackupPoint(0);
}

function selectBackupPoint(idx) {
    var p = backupPoints[idx];
    if(!p) return;
    selectedStamp = p.stamp;

    document.querySelectorAll('.ou-backup-item').forEach(function(el){
        el.classList.remove('selected');
    });
    var el = document.getElementById('bp_' + idx);
    if(el) el.classList.add('selected');

    // 按备份点实际内容校正可选范围，避免用户选到不存在的备份
    var mode = getRollbackMode();
    var tip = document.getElementById('rollbackTip');
    var tipText = document.getElementById('rollbackTipText');
    var btn = document.getElementById('btnRollback');

    var problem = '';
    if((mode === 'db' || mode === 'both') && !p.has_db) {
        problem = '该备份点缺少数据库备份，无法执行「' + (mode === 'both' ? '源码 + 数据库' : '仅数据库') + '」回退。';
    }
    if((mode === 'files' || mode === 'both') && !p.has_files) {
        problem = '该备份点缺少源码备份，无法执行「' + (mode === 'both' ? '源码 + 数据库' : '仅源码') + '」回退。';
    }

    if(tip && tipText) {
        if(problem) {
            tipText.textContent = problem;
            tip.style.display = 'flex';
        } else {
            tip.style.display = 'none';
            tipText.textContent = '';
        }
    }
    if(btn) btn.disabled = (problem !== '');
}

function getRollbackMode() {
    var checked = document.querySelector('input[name="rollbackMode"]:checked');
    return checked ? checked.value : 'both';
}

// 删除单个备份点（不可撤销）
//
// 二次确认：删除后该时刻的源码与数据再无凭据，所以不能一次点选就执行。
// 第一步列出「将删掉哪些文件、释放多少空间」，第二步要求手动输入时间戳，
// 避免连锁点击或误按回车就把回退资格抹掉。
function deleteBackupPoint(idx) {
    var p = backupPoints[idx];
    if(!p) return;

    var willDel = [];
    if(p.has_db)    willDel.push('db_' + p.stamp + '.sql（数据库 ' + formatSize(p.db_size) + '）');
    if(p.has_files) willDel.push('files_' + p.stamp + '.zip（源码 ' + formatSize(p.files_size) + '）');
    var total = (p.db_size || 0) + (p.files_size || 0);

    Swal.fire({
        title: '删除该备份点？',
        html: '<div style="text-align:left;line-height:1.9;font-size:0.88rem">'
            + '备份时间：<b>' + escapeHtml(p.time) + '</b><br>'
            + '将删除以下文件：<br>'
            + willDel.map(function(s){
                  return '<div style="color:var(--color-danger);font-size:0.84rem">· ' + escapeHtml(s) + '</div>';
              }).join('')
            + '<div style="margin-top:8px">可释放约 <b>' + formatSize(total) + '</b> 空间</div>'
            + '<div style="margin-top:10px;color:var(--color-danger);font-size:0.84rem;line-height:1.7">'
            + '删除后该时刻的源码与数据将无法再回退，此操作不可撤销。</div>'
            + '</div>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '继续',
        cancelButtonText: '取消',
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#94a3b8',
        reverseButtons: true
    }).then(function(step1){
        if(!step1.isConfirmed) return;

        // 第二步：输入时间戳确认。刻意不复用「确认」按钮，防止手快连点。
        Swal.fire({
            title: '再次确认删除',
            html: '<div style="text-align:left;line-height:1.9;font-size:0.88rem">'
                + '请手动输入备份时间 <b style="color:var(--color-danger)">' + escapeHtml(p.time) + '</b> 以确认删除：'
                + '</div>',
            input: 'text',
            inputPlaceholder: p.time,
            inputAttributes: {'autocomplete': 'off', 'autocapitalize': 'off', 'spellcheck': 'false'},
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: '确认删除',
            cancelButtonText: '取消',
            confirmButtonColor: '#dc2626',
            cancelButtonColor: '#94a3b8',
            reverseButtons: true,
            inputValidator: function(val){
                if(String(val || '').trim() !== p.time) return '输入与备份时间不一致';
                return null;
            }
        }).then(function(step2){
            if(!step2.isConfirmed) return;
            doDeleteBackupPoint(p);
        });
    });
}

function doDeleteBackupPoint(p) {
    var csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    Swal.fire({
        title: '正在删除',
        html: '<div style="text-align:left;line-height:2;font-size:0.88rem">'
            + eeIcon('loading','icon-spin') + ' 正在删除 ' + escapeHtml(p.time) + ' 的备份…</div>',
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false
    });

    var formData = new FormData();
    formData.append('csrf_token', csrfToken);
    formData.append('stamp', p.stamp);

    fetch('changelog.php?action=delete_backup', {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrfToken }
    })
    .then(function(r){ return r.json(); })
    .then(function(res){
        if(res.code === 0) {
            var d = res.data || {};
            Swal.fire({
                title: '已删除',
                html: '<div style="text-align:left;line-height:1.9;font-size:0.86rem">'
                    + (d.deleted || []).map(function(f){
                          return '<div>' + eeIcon('check') + ' ' + escapeHtml(f) + '</div>';
                      }).join('')
                    + (d.freed ? '<div style="margin-top:6px;color:var(--color-text-muted)">释放空间 '
                                 + formatSize(d.freed) + '</div>' : '')
                    + '</div>',
                icon: 'success',
                confirmButtonText: '确定',
                confirmButtonColor: '#6366f1',
                timer: 1800
            });
            // 重新拉取而不是本地 splice：以磁盘真实状态为准
            loadBackupPoints();
        } else {
            Swal.fire({
                title: '删除失败',
                text: res.msg || '未知错误',
                icon: 'error',
                confirmButtonText: '确定',
                confirmButtonColor: '#6366f1'
            });
            loadBackupPoints();
        }
    })
    .catch(function(err){
        Swal.fire({
            title: '请求失败',
            text: String(err),
            icon: 'error',
            confirmButtonText: '确定',
            confirmButtonColor: '#6366f1'
        });
    });
}

function getModeLabel(mode) {
    if(mode === 'db') return '仅数据库';
    if(mode === 'files') return '仅源码';
    return '源码 + 数据库';
}

function doRollback() {
    if(!selectedStamp) {
        Swal.fire({title:'请先选择备份点', icon:'warning', confirmButtonColor:'#6366f1'});
        return;
    }
    var point = null;
    for(var i = 0; i < backupPoints.length; i++) {
        if(backupPoints[i].stamp === selectedStamp) { point = backupPoints[i]; break; }
    }
    if(!point) {
        Swal.fire({title:'备份点已失效', text:'请刷新列表后重试', icon:'error', confirmButtonColor:'#6366f1'});
        return;
    }

    var mode = getRollbackMode();
    var modeLabel = getModeLabel(mode);
    var csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    var scopeHtml = '';
    if(mode === 'db' || mode === 'both') {
        scopeHtml += '<div>· 数据库：先转储当前库，再用 <b>' + escapeHtml(point.time) + '</b> 的备份覆盖</div>';
    }
    if(mode === 'files' || mode === 'both') {
        scopeHtml += '<div>· 源码：先转储当前文件，再用 ' + escapeHtml(point.time) + ' 的备份还原</div>';
    }
    if(mode === 'both') {
        scopeHtml += '<div style="margin-top:6px;color:var(--color-text-muted);font-size:0.82rem">'
                   + '执行顺序为「先数据库、后源码」，两者会回到同一时刻的状态</div>';
    }

    Swal.fire({
        title: '确认回退？',
        html: '<div style="text-align:left;line-height:1.8;font-size:0.88rem">'
            + '回退范围：<b style="color:var(--color-danger)">' + modeLabel + '</b><br>'
            + '目标备份点：<b>' + escapeHtml(point.time) + '</b><br><br>'
            + scopeHtml
            + '<br><span style="color:var(--color-danger);font-size:0.84rem">'
            + '回退会覆盖当前数据，请确认已完成必要的数据导出。期间请勿关闭页面</span>'
            + '</div>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '确认回退',
        cancelButtonText: '取消',
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#94a3b8',
        reverseButtons: true
    }).then(function(result){
        if(!result.isConfirmed) return;

        var btn = document.getElementById('btnRollback');
        if(btn) {
            btn.disabled = true;
            btn.innerHTML = ''+eeIcon('loading','icon-spin')+' 回退中...';
        }

        Swal.fire({
            title: '正在回退',
            html: '<div style="text-align:left;line-height:2;font-size:0.88rem">'
                + ''+eeIcon('loading','icon-spin')+' 正在恢复' + modeLabel + '...<br>'
                + '<span style="color:var(--color-text-muted)">数据量较大时可能需要数十秒，请耐心等待</span>'
                + '</div>',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false
        });

        var formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('mode', mode);
        formData.append('stamp', selectedStamp);

        fetch('changelog.php?action=rollback', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrfToken }
        })
        .then(function(r){ return r.json(); })
        .then(function(res){
            if(res.code === 0 && res.data && res.data.success) {
                var stepsHtml = (res.data.steps || []).map(function(s){
                    return '<div style="color:var(--color-success)">'+eeIcon('check-circle')+' ' + escapeHtml(s) + '</div>';
                }).join('');
                Swal.fire({
                    title: '回退完成',
                    html: '<div style="text-align:left;line-height:2;font-size:0.86rem">' + stepsHtml + '</div>',
                    icon: 'success',
                    confirmButtonText: '确定',
                    confirmButtonColor: '#6366f1',
                    allowOutsideClick: false
                });
                if(btn) {
                    btn.disabled = false;
                    btn.innerHTML = ''+eeIcon('history')+' 执行回退';
                }
                loadBackupPoints();
                refreshRemoteUpdate(true);
            } else {
                // 部分完成时必须把已完成步骤展示出来，用户才知道当前落在什么状态
                var partialSteps = (res.data && res.data.steps) ? res.data.steps : [];
                var stepsPart = partialSteps.length
                    ? '<div style="text-align:left;margin-top:10px;font-size:0.82rem;line-height:1.9">'
                      + partialSteps.map(function(s){ return '<div>'+eeIcon('check')+' ' + escapeHtml(s) + '</div>'; }).join('')
                      + '</div>'
                    : '';
                Swal.fire({
                    title: '回退未完成',
                    html: '<div style="text-align:left;line-height:1.8;font-size:0.88rem">'
                        + escapeHtml(res.msg || '未知错误') + stepsPart + '</div>',
                    icon: 'error',
                    confirmButtonText: '确定',
                    confirmButtonColor: '#6366f1'
                });
                if(btn) {
                    btn.disabled = false;
                    btn.innerHTML = ''+eeIcon('history')+' 执行回退';
                }
                loadBackupPoints();
            }
        })
        .catch(function(err){
            Swal.fire({
                title: '请求失败',
                text: String(err),
                icon: 'error',
                confirmButtonText: '确定',
                confirmButtonColor: '#6366f1'
            });
            if(btn) {
                btn.disabled = false;
                btn.innerHTML = ''+eeIcon('history')+' 执行回退';
            }
        });
    });
}

function alert2(msg) {
    var d = document.createElement('div');
    d.style.cssText = 'position:fixed;top:20px;right:20px;padding:12px 20px;background:var(--color-danger);color:#fff;border-radius:8px;z-index:99999;font-size:0.88rem';
    d.textContent = msg;
    document.body.appendChild(d);
    setTimeout(function(){ d.remove(); }, 3000);
}

// 页面渲染完成后再异步检查更新，避免同步 curl 阻塞页面
refreshRemoteUpdate();
</script>
</body>
</html>
