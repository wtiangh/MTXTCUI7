# MTXTCUI7（PicNest）UI3 全量适配 独立验收报告

- 验收对象：`ui3-adaptation.patch`（相对基线 `d689225`，31 个文件）
- 验收角色：独立测试（只记录问题，未修改任何业务代码）
- 验收日期：2026-12-14
- 结论摘要：**补丁可干净应用，页面均可运行，核心业务链路冒烟通过；但存在 3 个高优先级 UI 缺陷（后台登录 Logo 不可读、图库悬停操作层不可见、上传进度块默认显示）以及多项设计稿覆盖不完整，建议修复后复验。**

---

## 1. 补丁应用结论

| 项目 | 结果 |
| --- | --- |
| 共享目录确认 | `printenv TRAE_USER_SHARED_PATH` 已确认，补丁与 `files.txt` 位于 `.../ui3-adaptation/` |
| `git apply --check` | 通过（无冲突） |
| 仓库基线 | 使用工作区现有 clone，`HEAD=d689225`（release: MTXTCUI3 v1.7.0），应用补丁前工作区仅有用户上传的设计稿附件 |
| 应用方式 | 设计稿 HTML 已由用户上传到 `.attachments/`，与补丁内新增文件 MD5 完全一致，故应用时 `--exclude='.attachments/*'`；其余 30 个文件全部应用 |
| 变更文件数 | 26 个修改 + 4 个新增资源（`assets/css/ui3.css`、`ui3-legacy.css`、`ui3-icons.css`、`assets/js/ui3.js`）+ 1 个设计稿 HTML = 31 |
| 运行时 | PHP 8.5.13、MariaDB 11.8.9、PHP 内置服务器；安装向导 6 步走通，建表 205 条 SQL / 失败 0 |
| 仓库状态 | 未提交、未改动业务代码；未处于 detached HEAD |

---

## 2. 覆盖矩阵（设计稿 vs 实现）

图例：✅ 已覆盖且基本一致；◐ 部分覆盖/有偏差；○ 未覆盖/未验证。

### 2.1 官网与账户

| # | 设计稿页面/状态 | 实现入口 | 状态 | 说明 |
| --- | --- | --- | --- | --- |
| 1 | 官网首页（Hero、图床跑马灯、特性、流程、API 示例、套餐、FAQ、页脚） | `/` | ✅ | 桌面/移动、浅/深色均正常，结构与设计高度一致；默认主题为浅色（设计稿默认深色） |
| 2 | 首页移动端菜单 | `/` 汉堡按钮 | ✅ | 展开后 7 个导航 + 登录/注册均可见可用 |
| 3 | 使用指南（目录、步骤、API 示例、FAQ） | `/guide.php` | ✅ | 结构一致；移动端代码块可横向滚动 |
| 4 | API 文档（目录、接口表、代码块） | `/api_doc.php` | ◐ | 主体完整；390px 下个别超长 URL 行内代码约 10px 被裁切 |
| 5 | 登录 | `/user/login.php` | ◐ | 表单、错误提示、主题、响应式正常；**缺设计稿顶部导航与“登录/注册”分段 Tab**，副标题文案也不同 |
| 6 | 注册 | `/user/register.php` | ◐ | 表单、注册成功跳转正常；同上缺顶部导航/Tab |
| 7 | 注册关闭状态 | `/user/register.php` | ✅ | 关闭注册后展示“注册已关闭 / 返回登录”，样式正常 |
| 8 | 404 | `/404.php` | ✅ | 导航、按钮、页脚正常，返回首页/指南链接可用 |
| 9 | 站点公告/警示 | 用户中心 | ◐ | 实现为进入后自动弹出“站内通知”模态框；设计稿为页面顶部常驻横幅，位置与形态不一致 |

### 2.2 用户中心

| # | 设计稿页面/状态 | 实现入口 | 状态 | 说明 |
| --- | --- | --- | --- | --- |
| 10 | 首页（个人信息、统计、套餐、上传） | `/user/index.php` | ◐ | 布局完整；**缺设计稿个人信息卡右侧“修改信息”按钮**；统计口径与设计稿不同（普通用户显示“图片数/状态”，设计为“总用户/今日上传”） |
| 11 | 上传区默认态 | 首页 | ◐ | 拖拽区、图床选择正常；**“正在上传…”进度块默认可见（空进度条）**，见 P1-3 |
| 12 | 上传成功态 | 首页 | ✅ | 本地上传返回 200，成功框显示，图片 URL 可访问（200），文件名/大小正常 |
| 13 | 上传失败/超限/格式错误 | 首页 | ○ | 未系统验证（脚本注入 `.txt` 的失败场景未稳定复现），无设计稿对照状态 |
| 14 | 图库（有数据） | `#gallery-section` | ◐ | 缩略图、胶片边框、搜索/分页正常；**悬停操作层不可见（P1-2）**；缺设计稿右上“上传图片”按钮与接口角标 |
| 15 | 图库（空/加载/失败） | `#gallery-section` | ◐ | 代码中存在空态/加载/失败文案；仅验证了有数据与加载态，分页（>1 页）未验证 |
| 16 | 套餐中心 | `#pricing-section` | ◐ | 数据加载、兑换、FAQ 折叠、移动端堆叠正常；**卡片未按设计稿使用大号存储数值、当前套餐摘要**；FAQ 文案与设计稿不同 |
| 17 | API 密钥列表 | `#apikeys-section` | ◐ | 列表、状态、操作可用；掩码仅显示前缀 `sk-xxxxxxxx`（无省略号），操作为纯图标，设计稿为“复制/重生成/停用/删除”文字按钮 |
| 18 | 生成密钥弹窗 | `#createKeyOverlay` | ✅ | 表单、创建接口、明文弹窗、复制提示均正常 |
| 19 | 个人资料 | `#profile-section` | ◐ | 表单与保存正常；**缺设计稿“保存 + 修改密码”并列按钮**，头像 46px（设计约 64px） |
| 20 | 修改密码弹窗 | `#pwdModalOverlay` | ✅ | 弹窗可打开，字段/按钮样式正常 |
| 21 | 图片查看器/删除确认 | `#viewerOverlay` / `#modalOverlay` | ○ | 因 P1-2 操作层不可见，未能从 UI 进入查看器/删除确认；代码存在 |
| 22 | 用户中心移动端导航 | `/user/index.php` | ◐ | 可用（汉堡按钮 + 抽屉），但设计稿为顶栏下方横向标签导航 + 顶栏文字按钮，交互形态不一致 |
| 23 | 浅色/深色主题 | 全站 | ✅ | 主题切换、跨页持久化正常；浅色下橙色小字对比度偏低（见 P3） |

### 2.3 后台管理

| # | 设计稿页面/状态 | 实现入口 | 状态 | 说明 |
| --- | --- | --- | --- | --- |
| 24 | 后台登录 | `/admin/login.php` | ◐ | 布局/表单/主题正常；**Logo 橙底橙字几乎不可读（P1-1）** |
| 25 | 后台外壳（侧栏、顶栏、iframe） | `/admin/index.php` | ◐ | 菜单、iframe 子页切换、移动端抽屉正常；缺设计稿“访问前台”文字按钮；900px 高度下侧栏需内部滚动 |
| 26 | 后台首页（统计卡/趋势/接口分布） | `dashboard.php` | ◐ | 直接打开 1440px 时 4 列+趋势+环图正常；**在 1120px iframe 内统计卡退化为 2 列**（设计为 4 列） |
| 27 | 网站设置 | `setting.php` | ✅ | 明暗主题、表单控件正常 |
| 28 | 管理员账号 | `user.php` | ✅ | 正常 |
| 29 | API 接口设置 | `api.php` | ◐ | 筛选、批量启用/禁用、表格正常；移动端表格仅显示前 3 列，其余需横向滚动 |
| 30 | S3 存储设置 | `s3.php` | ✅ | 空态、服务商快捷接入、移动端布局正常 |
| 31 | 用户管理 | `users.php` | ◐ | 列表、搜索/重置、新增弹窗正常；**iframe 1062px 内表格横向溢出 88px，操作列贴边裁切** |
| 32 | 图片管理 | `images.php` | ✅ | 空态正常 |
| 33 | API 密钥管理 | `apikeys.php` | ✅ | 空态正常 |
| 34 | 注册设置 | `regconfig.php` | ✅ | 保存二次确认、开关、明暗主题正常（已用于关闭邮箱验证） |
| 35 | 套餐管理 | `packages.php` | ✅ | 列表、新增弹窗正常 |
| 36 | 接口分组 | `apigroups.php` | ✅ | 列表、新增弹窗正常 |
| 37 | 兑换码管理 | `redeem.php` | ✅ | 列表、生成弹窗、生成结果复制正常 |
| 38 | 访问控制 | `access.php` | ✅ | 配置、空分组列表正常 |
| 39 | 在线更新 | `changelog.php` | ◐ | 版本检查/回滚空态正常；多出设计稿没有的“推广/联系方式”卡片，文字拥挤换行 |

### 2.4 安装向导与运行质量

| # | 设计稿页面/状态 | 实现入口 | 状态 | 说明 |
| --- | --- | --- | --- | --- |
| 40 | 协议说明 | `/install/` | ◐ | 流程正常；**整体仍是窄卡片换肤，未实现设计稿宽版页面、顶部导航、进度百分比/步骤说明文字** |
| 41 | 环境检测 | `?do=1` | ✅ | PHP 8.5.13 通过，扩展/函数/参数/目录检测均正常 |
| 42 | 数据库配置 | `?do=2` | ✅ | 保存配置成功，页面提示正常 |
| 43 | 创建数据表 | `?do=4` | ✅ | 205 条 SQL，失败 0 |
| 44 | 管理员设置 | `?do=5` | ✅ | 密码强度校验、完成安装正常 |
| 45 | 安装完成 | `?do=5` POST | ◐ | 内容/按钮正常；**步骤条仍高亮“管理员设置”，未推进到第 6 步（既有逻辑，非补丁引入）** |
| 46 | 桌面 1440×900 / 移动 390×844 | 全站 | ✅ | 公共页、用户中心、后台子页均截图核对；后台额外抽查 768px |
| 47 | 控制台错误/资源 404 | 全站 | ◐ | 公共页 6×2×2、用户中心 5×2×2、后台 14 页桌面均未发现 JS error / 资源 4xx（404 页自身返回 404 属预期）；后台移动端 14 页逐页截图，未逐页采集控制台 |
| 48 | PHP 告警 | 全站 | ✅ | 页面文本未出现 Warning/Notice/Fatal/Deprecated |

---

## 3. 缺陷清单（按严重级别）

### P1 高（影响可用性或核心视觉）

| # | 页面/状态 | 现象 | 预期 | 涉及文件 | 来源 |
| --- | --- | --- | --- | --- | --- |
| P1-1 | 后台登录（桌面/移动、浅/深色） | 品牌 Logo 区域被铺成整块品牌橙色，透明 Logo 图片文字与底色接近，几乎不可读 | Logo 清晰可读，或使用白/深色版 Logo、去掉色块背景 | `admin/style/css/admin.css:1618`（`.login-logo{background:var(--primary)!important...}`）、`admin/login.php:129` | 补丁引入 |
| P1-2 | 用户中心-图库 | 鼠标悬停卡片只出现橙色描边，复制/预览/删除操作层始终 `opacity:0`；触屏更无法触发 | 悬停/聚焦时显示操作按钮 | `assets/css/ui3-legacy.css:456`（`.gallery-card:hover ...`）与 `user/index.php:1366`（DOM 为 `.img-card`）选择器不匹配 | 补丁引入 |
| P1-3 | 用户中心-首页 | 进入页面即显示“正在上传… / 未选择文件”的空进度条 | 初始隐藏，开始上传后再显示 | `user/index.php:437`（`#progressWrap`）、`assets/css/ui3-legacy.css:403`（只写 margin，丢失基线的 `display:none`） | 补丁引入（基线有 `.progress-wrap{display:none}`） |

### P2 中（设计覆盖不完整或明显布局偏差）

| # | 页面/状态 | 现象 | 预期 | 涉及文件 |
| --- | --- | --- | --- | --- |
| P2-1 | 用户中心/套餐/安装 | 18 个 `mdi-*` 图标未在图标层映射，统一回退为“方框+圆点”占位 | 与设计稿语义一致的图标 | `assets/css/ui3-icons.css`；使用处：`user/index.php`（bullhorn/calendar-account/content-save/file-image）、`user/pricing.php`（apartment/domain/diamond/headphones/lock/rocket/seed/star-shooting/trophy）、`frontend/api_doc.php`（flag/lightbulb）、`install/index.php`（content-save/folder-lock/tune） |
| P2-2 | 后台首页/用户管理（iframe） | iframe 内容宽约 1120px 时，`col-xl-3` 的 1200px 断点不生效，统计卡由设计稿 4 列变 2 列 | iframe 场景仍 4 列，或断点按 iframe 宽度调整 | `admin/style/css/admin.css:998/1003`、`admin/dashboard.php:270`、`admin/users.php` |
| P2-3 | 后台用户管理（桌面 iframe） | 11 列表格宽 1150px，容器 1062px，横向溢出 88px；“操作”列贴右边缘被裁切 | 列宽收敛/减少列，操作列完整可见 | `admin/users.php:687`、`admin/style/css/admin.css` 表格样式 |
| P2-4 | 后台移动端（390px） | 筛选栏控件换行堆叠；接口表只显示序号/名称/状态，默认/操作列需横向滚动且无提示 | 移动端提供卡片化或显式横向滚动提示 | `admin/api.php`、`admin/users.php`、`admin/style/css/admin.css` |
| P2-5 | 用户中心移动端 | 实现为“汉堡 + 抽屉”，设计稿为内容区顶部横向标签导航（首页/我的图片/套餐中心/API 密钥…）+ 顶栏文字按钮 | 按设计稿移动端导航结构实现 | `user/index.php`、`assets/css/ui3-legacy.css` |
| P2-6 | 登录/注册 | 独立窄卡片页面，缺设计稿顶部导航与“登录/注册”分段 Tab；副标题不同 | 与设计稿一致的认证布局 | `user/login.php`、`user/register.php` |
| P2-7 | 套餐中心 | 卡片为紧凑版，未呈现设计稿的大号存储数值、套餐摘要条；FAQ 文案不同 | 按设计稿套餐卡结构 | `user/pricing.php`、`assets/css/ui3-legacy.css` |
| P2-8 | 安装向导 | 仅换肤为窄卡片，缺设计稿宽版布局、顶部导航、步骤进度百分比 | 按设计稿整页布局 | `install/index.php`、`assets/css/ui3-legacy.css` |

### P3 低（细节/一致性问题）

| # | 页面/状态 | 现象 | 预期 | 涉及文件 |
| --- | --- | --- | --- | --- |
| P3-1 | 安装完成页 | 步骤条仍高亮“管理员设置”，第 6 步灰色（基线既有逻辑） | 完成时高亮第 6 步 | `install/index.php:146`、`$showComplete` 分支 |
| P3-2 | 后台外壳 | 缺设计稿“访问前台”文字按钮 | 顶栏提供访问前台入口 | `admin/index.php` |
| P3-3 | 在线更新 | 多出“推广/联系方式”卡片，QQ/TG 文案拥挤换行 | 与设计稿一致或优化排版 | `admin/changelog.php` |
| P3-4 | 用户中心短页面 | 页脚跟随内容，页面下方大面积留白；侧栏/页脚未铺满 | 页脚贴底 | `assets/css/ui3-legacy.css` |
| P3-5 | 用户中心首页 | “我的上传”和“图片数”两张统计卡数值相同，信息重复 | 合并或改为不同指标 | `user/index.php:277-303` |
| P3-6 | API 密钥 | 掩码只显示 `sk-xxxxxxxx`，无设计稿的省略号/掩码；操作为纯图标 | 掩码 + 文字按钮/可读提示 | `user/index.php:1915` 附近 |
| P3-7 | API 文档移动端 | 390px 下长 URL 行内 `code` 约 10px 超出并被 `overflow-x:clip` 裁切 | 允许换行或横向滚动 | `frontend/api_doc.php` |
| P3-8 | 默认主题 | 站点默认浅色，设计稿默认深色 | 如需严格对齐则默认深色 | `index.php:216`、`assets/js/ui3.js` |
| P3-9 | 浅色主题 | 橙色小字（USER CENTER、API KEYS 等）在白色背景上对比度不足 | 使用更深的强调色文本 | `assets/css/ui3.css` / `ui3-legacy.css` |

---

## 4. 功能回归结论

### 4.1 通过项（实测）

| 流程 | 结果 |
| --- | --- |
| 安装向导 6 步 | 通过；PHP 8.5.13 检测通过，建表 205 条 SQL / 失败 0，`config.php` 与 `install.lock` 生成 |
| 后台登录 | 通过；账号密码 + CSRF 正常，进入后台外壳 |
| 后台 14 个功能页 | 全部 HTTP 200；无 JS error、无资源 4xx |
| 后台 iframe 菜单切换 | 通过（页面标签/iframe 均能加载对应子页） |
| 后台用户搜索/重置 | 通过；“qa”筛选出 1 行，重置恢复 2 行 |
| 后台新增用户/套餐/接口分组/生成兑换码弹窗 | 均能打开且布局正常 |
| 注册设置保存 | 通过（二次确认弹窗可操作，邮箱验证开关生效） |
| 用户注册/登录 | 通过（关闭邮箱验证后注册成功，登录跳转用户中心） |
| 本地上传 | 通过；返回 `code:200`，成功框显示，图片 URL 返回 200 |
| 图库 | 通过；上传后列表出现文件（文件名/大小/接口/时间） |
| API 密钥 | 通过；创建成功并展示一次明文，列表出现掩码 |
| 兑换码 | 通过；非法码返回错误提示；VIP1 兑换后套餐立即更新为 VIP1，有效期 30 天 |
| 主题持久化 | 通过；首页切换深色后指南、登录页保持深色 |

### 4.2 未验证/受环境限制

- 第三方图床适配器（无 Cookie/Token 凭据），仅验证本地上传。
- SMTP/邮箱验证码流程（未配置 SMTP，测试时关闭邮箱验证）。
- 在线升级的真实下载与回滚（无远端版本/备份点）。
- 图库多页分页、图片查看器/删除确认（受 P1-2 阻挡）。
- 支付/订单（系统采用兑换码模式，无支付流程）。
- API v1 REST 接口（不属于 UI 适配验收范围，未做接口级回归）。

---

## 5. 是否超出“只改界面层”范围

**结论：未发现接口地址、字段名、数据库结构或业务 JS 逻辑被修改。**

| 文件类型 | 改动内容 |
| --- | --- |
| 16 个 `admin/*.php` | 仅将 `admin.css?v=20261208b` 改为 `admin.css?v=20261214ui3`（每个文件 1+/1-）；`dashboard.php` 另有 7+/7- 的图表配色/主题变量调整（纯视觉） |
| `user/index.php`、`user/pricing.php`、`user/login.php`、`user/register.php` | 删除页面内联 CSS，改为引用 `ui3.css` / `ui3-legacy.css` / `ui3.js`；DOM、表单字段、`fetch` 地址、`action=` 参数未变 |
| `frontend/guide.php`、`frontend/api_doc.php`、`404.php`、`install/index.php` | 同上，仅样式层替换；安装流程 PHP 逻辑未改 |
| `index.php` | 首页按设计稿重写 HTML 结构 + 新增 `$ic()`、图标/缩略图辅助函数；所有 CTA 仍使用原变量（`$primaryCtaUrl`、`$pkgCtaUrl`、`$guideUrl` 等），无新接口/字段 |
| 新增 `assets/js/ui3.js` | 仅主题切换、Toast、复制、图标渲染等 UI 能力 |
| `api/`、`inc/`、数据库结构 | **零改动** |

静态扫描（`SELECT/INSERT/UPDATE/DELETE/ALTER`、`fetch(`、`action=`、`name=`、`csrf`）未发现业务语义变化。

---

## 6. 环境与限制说明

| 项目 | 实际环境 |
| --- | --- |
| OS | Debian 13（容器） |
| PHP | 8.5.13（Sury 源），扩展：mysqli/curl/mbstring/gd/zip/openssl |
| 数据库 | MariaDB 11.8.9 |
| Web 服务器 | PHP 内置服务器（`php -S`），使用测试路由脚本模拟 `.htaccess` 的 `guide.php` / `api_doc.php` / 目录 index 重写 |
| 视口 | 桌面 1440×900、移动 390×844；后台另测 768×1024 |
| 浏览器 | Chromium（Playwright 驱动），无 Safari/iOS/Android 真机 |
| 安装参数 | `upload_max_filesize=200M`、`post_max_size=210M`、`max_execution_time=600`、`memory_limit=512M` |

限制：

1. **未使用 Apache/Nginx**：`ErrorDocument 404`、伪静态、`.htaccess` 安全规则、真实目录索引等未验证；自定义 404 仅通过 `/404.php` 直接验证。
2. **测试数据为自建**：管理员 `admin`，普通用户 `qa_user`，测试套餐 `VIP1`（5 GB/30 天），测试图片 1 张；与生产数据无关。
3. **设计稿对照方式**：将设计稿 HTML 用同一 Chromium 在相同视口渲染后逐页比对；设计稿默认深色、使用演示数据，因此“数据条数/套餐数量/统计数值”差异不计为缺陷。
4. **邮件/第三方图床/升级**：见 4.2。

---

## 7. 证据截图

目录：`qa-acceptance/screenshots/`

| 文件 | 说明 |
| --- | --- |
| `admin-login-desktop-light.png` / `admin-login-desktop-dark.png` / `admin-login-mobile-light.png` | P1-1 后台登录 Logo 不可读（明/暗/移动） |
| `crop-gallery-hover.png` | P1-2 悬停仅描边、无操作按钮 |
| `user2-home-desktop-light.png` | P1-3 默认可见“正在上传…”空进度块；同时可见首页整体布局 |
| `admin-dashboard-desktop-light.png` | 后台首页直接打开 1440px（4 列正常） |
| `admin-shell-users-desktop.png` | iframe 1120px 下统计卡 2 列、用户表操作列裁切（P2-2/P2-3） |
| `admin-shell-390.png` | 移动端后台外壳 |
| `user2-pricing-desktop-light.png` | 套餐中心实现效果（P2-7 对照） |
| `install-step2-env.png` / `install-step6-done.png` | 安装向导环境检测/完成页（P2-8、P3-1） |
| `home-desktop-light.png` / `home-mobile-light.png` | 官网首页桌面/移动 |
| `guide-mobile-light.png` | 指南移动端 |
| `design-home-desktop.png` / `design-user-home-desktop.png` / `design-admin-login-desktop.png` / `design-install-desktop.png` | 设计稿参考截图 |
