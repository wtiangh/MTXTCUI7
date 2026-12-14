# MTXTCUI3 — 多图床图片托管系统

基于 **PHP + MySQL** 开发的多图床 / 图片托管系统。前台采用 **Vue 2 + Element UI** 渲染上传界面，后台采用自研 **UI3 布局**（侧边栏 + 顶栏 + iframe 视图），内置 66 个图床接口（含本地上传）、S3 兼容存储、用户中心、套餐与兑换码、接口分组、API 密钥鉴权等完整运营能力，安装即用。

---

## 功能特性

### 多图床接入

- 集成 66 个图床适配器：本地上传、360 图床、CFBed 自建、Chevereto、ImgBB、Imgur.LA、Hello 图床、星跃、奶昔、蜜蜂、晒图、LINK、PICUI、DBIMG、闪电、帧屿、8upload、You、Z2M、PostImage 等
- 每个接口支持独立开关、别名、大小限制，后台可视化配置
- **S3 兼容存储**：支持多套 S3 配置，Access Key / Secret Key 加密入库

### 用户中心与商业化

- 注册 / 登录，可选邮箱验证码（SMTP）、上传需登录开关
- **套餐系统**：多等级套餐（存储上限 / 有效天数 / 绑定接口分组 / 默认套餐），到期自动回退
- **兑换码**：后台批量生成、批次管理、自定义有效期与天数，前台一键兑换
- **接口分组**：把图床接口分组后绑定套餐，实现「不同套餐 → 不同可用接口」

### 对外 API

- Bearer Token（`sk-xxx`）鉴权上传接口，GET 返回可用接口列表，POST 上传图片；密钥仅展示一次，数据库只存 SHA-256 哈希
- 在线对接文档，动态展示当前账号可用接口
- 类 S3 风格的图片库 REST API（profile / strategies / upload / images / albums）

### 后台管理

仪表盘统计（上传趋势图）、图床接口管理、S3 存储、接口分组、套餐管理、兑换码、用户管理、图片管理、API 密钥、访问控制（访客分组 / 强制隐藏本地上传）、注册配置、系统设置、管理员操作日志，支持明暗主题切换。

### 在线更新

- 后台可视化检查新版本并一键升级，自动完成备份、换入与失败回滚
- 更新检测与下载由受控更新服务提供，支持远端按实例暂停/恢复更新
- 升级前自动建立数据库与源码回退点，升级异常可一键还原
- 也支持手动上传更新包，适用于服务器网络受限的场景

### 安全设计

- 全部 SQL 使用预处理语句（防注入），输出统一转义（防 XSS）
- 安装向导与后台表单均带 CSRF 防护；Cookie 设置 `HttpOnly + SameSite=Lax`，HTTPS 下强制 `Secure`
- 安全密钥随机生成并持久化到数据库，S3 / 图床凭据加密存储
- 敏感文件与内部目录禁止直接访问，上传目录禁用脚本执行
- 生产环境隐藏错误输出

---

## 环境要求

| 项目 | 要求 |
| --- | --- |
| PHP | **≥ 8.5** |
| 必须扩展 | `mysqli`、`curl`、`json`、`mbstring` |
| 建议扩展 | `openssl`（凭据加密）、`fileinfo`（文件类型检测）、`gd`（图片处理） |
| 数据库 | MySQL 5.7+ / MariaDB（InnoDB + utf8mb4） |
| Web 服务器 | Nginx（宝塔面板使用伪静态）或 Apache（内置 `.htaccess`） |

上传相关建议：`upload_max_filesize ≥ 200M`、`post_max_size ≥ 210M`、`max_execution_time ≥ 600`、`memory_limit ≥ 512M`。

> 环境是否达标以安装向导「环境检测」步骤为准。

---

## 安装部署

1. 将代码上传至 Web 根目录（如 `/www/wwwroot/你的域名/`）
2. 浏览器访问 `http://你的域名/install/`，按 6 步向导操作：
   **协议说明 → 环境检测 → 数据库配置 → 创建数据表 → 管理员设置 → 安装完成**
3. 安装完成后自动生成 `install.lock`；如需重装请删除该文件（生产环境建议直接删除 `install/` 目录）
4. 数据库连接参数由安装向导自动写入根目录 `config.php`（含明文密码，**严禁提交到代码仓库**）
5. 后台入口：`http://你的域名/admin/`

### Nginx / 宝塔面板

宝塔面板：网站 → 设置 → 伪静态 → 粘贴以下规则 → 保存 → 重载 Nginx。

```nginx
# 禁止直连系统与归档目录
if ($request_uri ~ ^/(inc|frontend|logs|backup|temp_update|api/v1/data)(?:/|\?|$)) {
    return 403;
}
if ($request_uri ~ ^/config\.php(?:\?|$)) {
    return 403;
}

# API 目录仅放行公开入口，内部适配器禁止直连
if ($request_uri ~ "^/api/(?!api_upload\.php(?:[?]|$)|upload\.php(?:[?]|$)|api_keys\.php(?:[?]|$)|user_api\.php(?:[?]|$)|stats\.php(?:[?]|$)|v1/).+\.php(?:[?]|$)") {
    return 403;
}
if ($request_uri ~ "^/api/v1/(_bootstrap\.php|uploads/.+\.php)(?:[?]|$)") {
    return 403;
}

# 公开入口重写，对外 URL 保持不变
rewrite ^/guide\.php$    /frontend/guide.php    last;
rewrite ^/api_doc\.php$  /frontend/api_doc.php  last;
rewrite ^/robots\.txt$   /frontend/robots.php   last;
rewrite ^/sitemap\.xml$  /frontend/sitemap.php  last;
```

> 根目录 `.htaccess` 仅用于 Apache 兼容；使用 Nginx / 宝塔时无需启用它。

---

## 目录结构

```
├── index.php          # 官网首页（读取站点配置 / 套餐 / 接口数量）
├── config.php         # 数据库配置（安装时自动生成，含密码，不入库）
├── header.php         # 公共引导（加载核心类库 inc/core/common.php）
├── footer.php         # 公共页脚
├── 404.php            # 404 页面
├── favicon.ico        # 站点图标
├── .htaccess          # Apache 安全规则与公开入口重写
├── frontend/          # 前台公开页面（guide / api_doc / robots / sitemap）
├── inc/               # 内部目录（禁止外部访问）
│   └── core/          # 核心类库：db / function / security / user_auth / api_keys / package / smtp_mailer 等
├── api/               # 图床适配器 + 对外上传接口 + v1 图片库 API
├── admin/             # 后台管理（UI3 布局，含 style/ 与功能页）
├── assets/            # 静态资源：css / js / images / fonts
├── user/              # 用户中心（注册 / 登录 / 套餐购买）
├── install/           # 安装向导（6 步）
├── backup/            # 运行时自动创建：备份目录（禁止公网访问）
└── temp_update/       # 运行时自动创建：升级暂存区（禁止公网访问）
```

---

## 对外 API 使用示例

```bash
# 1. 在后台「API 密钥」创建密钥，得到 sk-xxxx 前缀密钥（仅显示一次）

# 2. 查询当前账号可用图床接口
curl -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxx" \
     https://你的域名/api/api_upload.php

# 3. 上传图片
curl -X POST \
     -H "Authorization: Bearer sk-xxxxxxxxxxxxxxxx" \
     -F "api=local" \
     -F "file=@./demo.png" \
     https://你的域名/api/api_upload.php
```

完整请求 / 响应格式与错误码见站内 API 文档页。

---

## 数据表

`eecms_config`（系统配置与图床凭据）、`eecms_users` / `eecms_images` / `eecms_email_codes`、`eecms_packages` / `eecms_user_subs` / `eecms_redeem_codes`、`eecms_api_groups` / `eecms_api_group_items`、`api_keys`（对外 API 密钥）、`eecms_admin_logs` 等。

---

## 安全注意事项

- **严禁**将 `backup/`、`logs/`、`api/v1/data/store.json` 暴露公网
- `backup/` 与 `temp_update/` 已从发行包移除，系统在备份 / 升级时会自动创建
- 生产环境请删除 `install/` 目录，并关闭 PHP 错误显示（系统已默认关闭）
- 定期修改管理员密码与各图床接口的 Cookie / Token / Key
- 部署 HTTPS 后，会话 Cookie 将自动标记 `Secure`

---

## 版本与更新

当前版本以 `inc/core/common.php` 中的 `APP_VERSION` 为唯一来源，页面与接口均动态读取，不再单独维护副本。新版本通过后台「在线更新」检查并升级，升级前会自动备份数据库与源码，失败可回退。

---

## 许可

本项目仅供学习与自用，请遵守所在地法律法规及各图床服务的使用条款。
