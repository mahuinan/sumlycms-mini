# SumlyCMS Mini

一套固定模板 + 纯文件存储 + AI 内容生成 + 旧站扫描迁移的轻量企业建站系统。

**上传即用 · 无数据库 · 不可换模板 · 不可改样式 · 内容 AI 辅助生成 · GEO 自动输出 · 旧站只读不写 · 人工确认后发布。**

<!-- PKGVARIANT:BEGIN -->
## 先确认下载哪个包

Mini 有两个包，功能完全一致，只有 PHP 版本门槛不同：

| 包 | PHP 要求 | 适合谁 |
|---|---|---|
| **主力包** | PHP 8.1+ | 服务器是新版本 PHP，想要最好的性能与完整的 8.x 语义 |
| **PHP 5.6 兼容包** | PHP 5.6 ~ 8.x | 服务器还停在 PHP 5.6 / 7.x，功能一样，只是运算慢一点 |

**你拿到的是主力包**，需要 PHP 8.1 以上。服务器是 PHP 5.6 ~ 8.0 的话，改用 <https://cms.wang/download> 上的 PHP 5.6 兼容包，功能完全一样。

装之前访问 `/install.php`，页面会先检查版本并提示对不对，版本不够会直接告诉你该换哪个包，不用猜。
<!-- PKGVARIANT:END -->

## 环境要求

- 在线更新需要 ZipArchive 扩展（解压更新包）和 cURL 扩展（拉取更新清单）；缺任意一个会让环境自检不通过，更新按钮不可用
- 无 Composer、无前端构建、无 jQuery/Vue/React 本地依赖
- 前台：纯本地 CSS（`assets/css/main.css`，GEO 知识库风格，零外部依赖、断网照样完整显示）
- 后台：极简本地样式（`admin/assets/admin.css`，无需 CDN）

## 快速部署（3 步）

1. 把本目录整体上传到网站根目录（或子目录，例如 `/mini/`）。
2. 浏览器访问 `/install.php`，设置管理员密码（≥6 位），提交后 install.php 自动删除。
3. 访问 `/admin/` 登录 → 设置 → 补全公司与 GEO 信息 → 内容管理编辑 → 前台即时展示。

> 首次登录后后台首页会提示「建议先配置 AI」：到「设置 → AI 配置」选择服务商（默认 DeepSeek），粘贴 API Key 并勾选启用，即可用 AI 生成/采编/GEO 问答。服务商下拉下方有「申请 API Key」直达各厂商控制台。不配置也可手动建站，提示会自动消失。

> 若放到子目录 `/mini/`：安装脚本会按目录自动推断 base_url（根目录部署留空，子目录自动填 `/mini/`），canonical / llms.txt / 链接会自动带前缀；也可在「设置 → base_url」手动修改。

## 两种模式

- **模式 A 全新站**：设置基础信息 →（可选）AI 一键生成 → 逐条预览确认 → 上线。
- **模式 B 旧站升级**：后台「旧站迁移」输入 URL → 只读扫描 → 生成报告 →（可选）AI 补全 → 生成完整静态包到 `storage/output/` → 人工确认后部署。扫描通过 HTTP 只读抓取，绝不修改原站。

## GEO 知识库首页（固定模板）

首页把 SEO/GEO 数据直接呈现在页面上（参考 control118 风格，数据全部来自本地内容索引实时计算）：

- 在线状态徽章 + 数据 pill：知识页面数 / 核心实体数 / 最近更新时间
- 企业简介 + 最新动态卡片
- 知识入口卡片：每类标注对应 Schema（Organization / Product / Service / CreativeWork / Article）
- 核心实体标签云 + AI 可消费资源卡片（llms.txt / ai.txt / ai-context.json）
- canonical / og:url 自动输出**绝对 URL**，随部署域名自适应（无需写死域名）

## GEO 自动输出（不可关闭）

随内容实时生成，无需手动配置：

- `/llms.txt` · `/ai.txt` · `/ai-context.json`（内部链接均为绝对 URL）
- 每个页面 head 自动注入 `title / description / keywords / robots / canonical / og / twitter / JSON-LD / geo.* / ICBM / llms / ai-context`

后台「控制台 → GEO 实时预览」可查看，与线上同源生成。

### GEO 增强 v1.1（页内增强，不新增导航）

**站点级**（设置 → GEO 基础信息）：统一社会信用代码、省份、邮编、国家、行业、服务区域、经纬度、联系页地图开关、页脚 llms 开关。JSON-LD 的 Organization 自动输出 `address`（省/市/区/邮编/国家）、`areaServed`、`hasOfferCatalog`、`geo`、`identifier`，空值字段自动跳过。

**页面级**（内容编辑 → 底部「GEO 优化」折叠区，默认收起）：
- `geo_service_area`：页面服务地区，留空继承全局
- `geo_keywords`：地区关键词，并入 meta keywords
- `geo_region_tag`：页面底部显示「📍 服务范围：xxx」
- `geo_hide_from_llms`：true 时该页不列入 llms.txt 索引

**GEO 体检**：控制台健康度卡片 →「一键体检与优化」，按 8 项字段打分并给出补全建议（结果存 `storage/temp/geo_health.json`）。

**AI GEO 优化**：AI 生成页 →「GEO 专项优化」，勾选任务后 AI 返回建议 JSON，人工「采纳」才写入（离线时自动降级为手动填写）。经纬度正则校验 `/^-?\d{1,3}\.\d{1,8}$/`，非法值不写入。

## 独立域名部署（推荐）

根域名部署（如 `mini.cms.wang`）时 `base_url` 留空，canonical 用 `$_SERVER['HTTP_HOST']` 自动生成绝对 URL。nginx 前端控制器要点：

```nginx
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~* ^/(framework|templates|storage|\.git)/ { return 404; }
location ~ [^/]\.php(/|$) {
    fastcgi_pass unix:/tmp/php-cgi-85.sock;
    include fastcgi.conf;
    include pathinfo.conf;
    fastcgi_param SCRIPT_FILENAME $request_filename;
}
```

> 线上演示：`https://mini.cms.wang`（独立 vhost + Let's Encrypt SSL，HTTP 自动跳 HTTPS）。

## 目录说明

```
index.php            前台唯一入口（页面路由 + 表单）
admin/index.php      后台唯一入口（5 个页面 + 全部动作）
framework/           7 个核心文件，不多不少
templates/           唯一固定模板，7 个文件
storage/config/      site.json / ai.json / auth.json
storage/content/     所有页面 Markdown（Frontmatter）
storage/scan/        旧站扫描产物（raw/ 原始快照只读）
storage/output/      模式 B 生成的静态包
storage/temp/        AI 草稿 / 表单线索 / 备份
storage/media/       上传图片（按年月）
```

## 数据格式

所有内容统一 Frontmatter（title/slug/type/date/summary/image/tags）。

**正文双模式**：后台「内容管理」使用 **UEditorPlus 全功能富文本编辑器**（本地资源 `admin/assets/ueditor/`，
无 CDN 依赖），支持图片/视频/附件/表格/公式/代码块/Word 导入等，保存为 HTML 存入 `.md` 正文区，
前台经白名单净化后原样渲染（保留内联样式、过滤 XSS）。编辑器内上传的文件写入
`storage/media/YYYYMM/`，返回 UEditor 协议 JSON（`admin/index.php?ue=1`，复用后台鉴权）。

历史 Markdown 正文（`##` `###` `-` `1.` `**粗体**` `[链接]()` `![图片]()`）继续兼容渲染；
载入编辑器时自动转为 HTML 便于继续编辑。零数据库铁律不变。

## 安全边界

- 文件写入统一走 `FileWriter`：禁 `../` 与绝对路径，目录遍历防护，原子写入。
- 会话 30 分钟超时，密码 `password_hash` 存储，错误提示统一。
- 上传仅 jpg/png/webp/gif、≤5MB、随机文件名（封面图入口）。
- UEditor 富文本上传按类型白名单校验（图片/视频/附件各自扩展名与大小上限），非法扩展名直接拒绝，随机文件名。
- 富文本 HTML 经白名单净化：仅放行排版/表格/图片/链接等安全标签与内联样式，剔除 `<script>`、事件属性（on*）、`javascript:`/`data:` 危险协议及危险 CSS，杜绝存储型 XSS。
- 扫描仅 http/https、UA `SumlyCMS-Mini/Scanner`、单页超时 15 秒、同源深度限制、跳过二进制、最大页数限制。
- 模式 B 产物仅写 `storage/output/`，绝不触碰原站与现有内容。

## 离线可用

AI 密钥留空即纯手动模式：AI 按钮灰显，内容编辑、前台展示、GEO 端点全部正常。

## 任意 PHP 环境部署（不限操作系统 / Web 服务器）

系统不绑定 nginx、Linux 或 PHP-FPM。**只要能运行 PHP 7.4+ 就能用**，包含
`php -S` 内置服务器、Apache、IIS、Lighttpd、CGI/FastCGI、CLI，甚至 Windows / macOS。

### 选哪种方式

| 环境 | 用什么 | 需要做什么 |
|---|---|---|
| **PHP 内置服务器** | `router.php` | `php -S 0.0.0.0:8000 router.php` |
| **Apache** | `.htaccess`（已内置） | 开启 `mod_rewrite`：`a2enmod rewrite && systemctl reload apache2` |
| **IIS** | `web.config`（已内置） | 安装 [URL Rewrite 模块](https://www.iis.net/downloads/microsoft/url-rewrite) |
| **Lighttpd / CGI** | `router.php` | 设为路由脚本（cgi.fix_pathinfo=1） |
| **nginx**（推荐，性能最佳） | 原生配置 | 静态资源由 nginx 直出，见下方配置片段 |

### PHP 内置服务器（零配置，1 条命令）

```bash
cd /path/to/mini
php -S 0.0.0.0:8000 router.php
```

打开 `http://localhost:8000/` 即是完整站点：前台页面、后台、静态资源、
GEO 端点（llms.txt / ai-context.json / sitemap.xml …）全部可用。
`router.php` 会自动处理静态资源直通、敏感路径拦截、301 重定向。

> 内置服务器为单进程开发用途，不适合生产环境。

### nginx 配置片段

```nginx
root /www/wwwroot/your-site;
index index.php index.html;

location / {
    try_files $uri $uri/ /index.php?$query_string;
}

# 放行上传媒体与静态包输出目录
location ^~ /storage/media/ { expires 12h; access_log off; }
location ^~ /storage/output/ { autoindex on; index index.html; access_log off; }

# 禁止 web 访问内部源码与数据目录
location ~* ^/(framework|templates|storage|cli|\.git)/ { return 404; }

# 敏感文件
location ~* (\.user\.ini|\.htaccess|\.env.*|composer\.(json|lock)|\.sql(\.gz)?|README\.md|LICENSE\.txt|router\.php|\.bak|\.old|\.log)$ { return 404; }

location ~ [^/]\.php(/|$) {
    fastcgi_pass unix:/tmp/php-cgi-85.sock;
    include fastcgi.conf;
    include pathinfo.conf;
    fastcgi_param SCRIPT_FILENAME $request_filename;
}
```

### 三重安全兜底（不依赖任何 Web 服务器）

敏感目录与敏感文件的 404 拦截、301 重定向规则，**已全部下沉到 PHP 层**，
因此即使没有 nginx 配置（或配置漏写），也不会泄露源码与数据：

- `framework/Guard.php` —— 敏感目录/文件黑名单 + 301 规则表（读 `storage/config/redirects.json`）
- `framework/Env.php` —— 唯一允许读取 `$_SERVER` / `getenv` 的适配层，负责 SAPI 差异抹平
- `framework/Response.php` —— 响应值对象（状态码 / 正文 / 头），把「渲染」与「发送」分离

`framework/` `templates/` `storage/` `cli/` `router.php` 等内部路径在 **nginx / Apache / IIS / PHP 层四重**均为 404。

### base_url 自动推导

系统按入口脚本自动推导站点根路径，**无需手工配置**：

优先级：`MINI_BASE_URL` 环境变量 > `SCRIPT_NAME` 入口脚本 > `SCRIPT_FILENAME` 相对物理根。

子目录部署（`/mini/`）时 canonical、og:url、sitemap、llms.txt、ai-context.json
及全部内链自动带前缀，不污染主站。

如需强制指定：

```bash
MINI_BASE_URL=/mini/ php -S 0.0.0.0:8000 router.php
```

### 命令行工具（CLI）

`cli/mini.php` 提供 7 个命令，**任何环境都能用**（只需 PHP CLI）：

```bash
php cli/mini.php doctor        # 环境体检：PHP 版本/扩展/目录权限/base_url/内容统计/安全
php cli/mini.php index         # 重建内容索引
php cli/mini.php build         # 生成静态包到 storage/output/
php cli/mini.php export <目录>  # 导出为纯静态站（可部署到 OSS/CDN/对象存储）
php cli/mini.php scan <URL>    # 只读扫描旧站
php cli/mini.php routes        # 列出全部可访问路由
php cli/mini.php serve [端口]  # 用内置服务器启动（默认 8000）
```

`export` 产物是**完全静态**的 HTML + GEO 文件，可直接丢到任意静态托管
（Nginx / Apache / OSS / CDN / 对象存储），无需 PHP。

## 许可

本软件采用商业授权，不是开源自由软件。条款全文见 [LICENSE.txt](LICENSE.txt)。

- **免费许可**：完整建站、内容与版式编辑、SEO/GEO 配置、7 个机器可读端点、
  体检报告查看、在线安全更新。无需授权码即可使用，保留版权署名。
- **商业许可**：在授权域名内额外解锁 AI 内容生成、内容智能采集、AI 自动修复、
  AI 批量问答、第三方素材增强、移除版权署名，以及商业版本更新。

商业授权码在 <https://cms.wang/pricing> 购买，绑定一个注册主域名，
该域名下的子域名与多套安装共享同一份授权。

**未经授权不得销售、分销、转售本软件，不得反向工程，不得规避授权校验与功能门禁，
也不得将本软件上传至公开代码托管平台。** 详见 LICENSE.txt 第二条。
