MTXTCUI3 图床系统 — 安装说明

一、环境要求
    PHP 8.5 及以上（必须）
    扩展：mysqli、curl、json、mbstring（必须）；openssl、fileinfo、gd（建议）
    数据库：MySQL 5.7+ / MariaDB（InnoDB + utf8mb4）
    Web 服务器：Apache（自带 .htaccess）或 Nginx（伪静态规则见下）

二、安装步骤
    1. 将全部文件上传至 Web 根目录
    2. 浏览器访问 http://你的域名/install/
    3. 按向导完成：协议说明 → 环境检测 → 数据库配置 → 创建数据表 → 管理员设置 → 安装完成
    4. 安装完成后自动生成：
         - config.php     数据库连接配置（含明文密码，禁止提交到代码仓库）
         - install.lock   安装锁，重装需先删除此文件
    5. 后台入口：http://你的域名/admin/

三、Nginx 伪静态
    在站点配置的 server 块中加入：

        rewrite ^/index\.html$ /index.php last;

    安全规则请参照根目录 .htaccess，在 Nginx 中用 location 拦截：

        location ~ ^/(inc|logs|backup|api/v1/data)/ { deny all; }
        location ~ ^/config\.php$ { deny all; }

四、上传相关配置
    各图床适配器声明的单文件上限最高约 200MB，而 PHP 默认
    upload_max_filesize=2M、post_max_size=8M，超过该值的文件会在脚本
    执行前被丢弃（表现为「未收到上传文件」）。请按需调整：

        upload_max_filesize >= 200M
        post_max_size       >= 210M
        max_execution_time  >= 600
        memory_limit        >= 512M

    Apache + mod_php 可写在 .htaccess 中；
    PHP-FPM 环境（宝塔 / cPanel 常见）需改 php.ini 或站点 .user.ini。

五、安全提示
    1. 生产环境请删除本 install/ 目录
    2. 严禁将 backup/、logs/、api/v1/data/store.json 暴露到公网
    3. 定期更换管理员密码及各图床接口的 Cookie / Token / Key
