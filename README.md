# WP Super Toolkit (WordPress 超级多合一工具箱)

一款轻量、模块化、零云端依赖的 WordPress 多合一插件，专为替代多款常用重型插件而设计，并且对 **Code Snippets** 与 **Redirection** 实现了**原数据表直连 + REST API 路由与 JSON 格式完全兼容**，停用原插件即可实现零数据迁移无缝接管。

## 九大核心模块

1. **Code Snippets 代码片段引擎（100% 接口与数据表兼容）**
   - 直接读写原版 `wp_snippets`（及多站点 `ms_snippets`）数据表。
   - 完整保留 `/wp-json/code-snippets/v1/snippets` 系列 REST API（GET/POST/PUT/DELETE/activate/deactivate/execute/export/import）及 `[code_snippet]` 短代码、`Code_Snippets\*` PHP 辅助函数。
   - 内置安全模式（`CODE_SNIPPETS_SAFE_MODE` 或 `?snippets-safe-mode=1`）、静态语法校验与运行时 `Throwable` 异常隔离保护。

2. **Redirection 重定向与 404 监控（100% 接口与数据表兼容）**
   - 直接读写 `wp_redirection_items`、`wp_redirection_groups`、`wp_redirection_logs`、`wp_redirection_404` 及 `redirection_options`。
   - 完整保留 `/wp-json/redirection/v1` 路由（`/redirect`、`/bulk/redirect/*`、`/group`、`/log`、`/404`、`/setting`、`/export/*`、`/import/file/*`）与 `{ items, total }` 响应结构。
   - 支持索引加速匹配、正则捕获替换（`$1`）、查询参数精确/忽略/透传、条件匹配（登录态/Referrer/UA/Cookie/IP）、别名变更自动建 301、404 追踪及 CSV/JSON/Apache/Nginx 导出。

3. **WP Last Modified Info（文章与页面最后修改时间）**
   - 支持正文前/正文后自动插入、替换主题发布时间、自定义模板与相对时间、最小更新间隔。
   - 兼容 `[lmt-post-modified-info]`、`[lmt-page-modified-info]`、`[lmt-site-modified-info]` 短代码及 `get_the_last_modified_info()` / `the_last_modified_info()` 模板函数。
   - 编辑器内支持锁定修改时间（`_lmt_disableupdate`）与单篇隐藏（`_lmt_disable`），输出防冲突 JSON-LD `dateModified` Schema。

4. **自动提取首图为特色图片 (Auto Featured Image)**
   - 针对未设置特色图片的 Post / Page 自动提取第一张图片（依次解析古腾堡区块、经典 HTML `<img>`、`[gallery]`、Elementor 数据）。
   - 支持自动剥离 `-1024x768` 尺寸后缀与 `.webp`/`.avif` 匹配本机附件 ID、可选外部图片自动下载（带最小尺寸防追踪像素过滤）、实时前端兜底以及历史文章一键批量补全工具。

5. **类 Imagify 本机智能图片优化（自适应 WebP / AVIF 压缩）**
   - 自动检测并调用本机 PHP `Imagick` 或 `GD` 引擎，零外部 API 费用。
   - **内容感知自适应压缩算法 (`WPST_Image_Analyzer`)**：采样 64×64 像素网格分析色彩复杂度、透明通道、邻域亮度纹理熵与像素分辨率，自动区分扁平图标/文字截图、平滑渐变人像与高纹理自然照片，按图动态分配最佳压缩率。
   - 内置**严格体积守护**（绝不保留体积变大的结果）、自动备份原图与一键还原、媒体库状态列与批量优化队列、`<picture>` 标签重写及 Apache/Nginx 服务器规则生成。

6. **类 WP Rocket 性能与静态缓存加速套件**
   - 静态 HTML + Gzip 页面缓存（`wp-content/advanced-cache.php` drop-in，毫秒级响应）、移动端独立缓存、营销参数忽略（UTM/fbclid/gclid）、智能文章/首页联动刷新。
   - 站点地图缓存预加载 + 鼠标悬停/触摸链接预取 + DNS Prefetch / Preconnect / 字体预加载。
   - HTML 压缩、CSS 压缩（修正相对 `url()`）、异步 CSS、关键 CSS、实验性本地 **Unused CSS (RUCSS)** 选择器分析器（带白名单）。
   - JS 压缩、Defer JS、**Delay JS Execution**（延迟执行 JS 直到用户首次交互）。
   - 媒体优化（首屏 LCP 保护懒加载、`fetchpriority="high"`、YouTube 预览图替换、自动补齐图片 `width`/`height` 防 CLS、禁用 Emoji/Embed）。
   - 数据库一键与定时清理、CDN CNAME 静态域名重写、Heartbeat 频率控制。
   - **SiteGround 动态缓存联动清除**：检测到 Site Tools 套接字时，清除页面缓存（含 REST `POST /wpst/v1/cache/purge`）会先清除 SiteGround 的 NGINX 缓存，再触发 `wpst_cache_purged_*`，避免 Cloudflare 回源拿到旧页面；后台显示检测状态、上次清除结果，并提供手动清除按钮。
   - **Cloudflare 缓存清除**：在「性能与缓存」页点一下打开 Cloudflare 已预填权限（Zone → Cache Purge、Zone → Zone → Read）的建 Token 页面，把 Token 贴回来即可，Zone ID 按站点域名自动查找。Token 加密存在不自动加载的选项里，不出现在页面或 REST 响应中（也可在 `wp-config.php` 定义 `WPST_CLOUDFLARE_API_TOKEN`）。清除时机与页面缓存/SiteGround 相同，在 SiteGround 之后执行：单个 URL 用 `files`（每次最多 100 个，分批发送），分类/分页等目录用 `prefixes`，全部清除用 `purge_everything`；后台显示连接状态、上次结果，提供手动清除与断开。其它代码可用 `wpst_cloudflare_is_active()` 判断插件是否已在清除 Cloudflare，避免重复清除。

7. **本机反垃圾评论（类 Akismet，无需 API 密钥）**
   - 完全在本机运行，不向第三方发送任何评论数据；已登录用户的评论始终不做检查。
   - 默认开启（不影响真人访客）：隐藏蜜罐字段、关闭 Trackback / Pingback；拦截的评论放入「垃圾评论」，误判可一键恢复。
   - 可选规则（默认关闭）：最短提交时间、JavaScript 验证（兼容页面缓存）、链接数上限转待审、关键词 / 邮箱 / IP 黑名单、拦截含中文的评论（适合英文站）、同一 IP 频率限制、登录注册页与 Contact Form 7 / WPForms 蜜罐保护。

8. **基础安全防护（Security）**
   - 默认开启（不影响访客）：隐藏 WordPress 版本号、模糊登录错误提示、`X-Content-Type-Options: nosniff`、`Referrer-Policy: strict-origin-when-cross-origin`。
   - 默认关闭（按需开启，后台带风险提示）：限制登录尝试次数（默认同一 IP 30 分钟内失败 10 次封锁 30 分钟，支持 IP/网段白名单、Cloudflare/反向代理 IP 来源与一键解锁）、防止用户名枚举（`?author=N`、REST `/wp/v2/users`、用户站点地图、oEmbed 作者）、停用 XML-RPC、`X-Frame-Options: SAMEORIGIN`、HSTS、管理员新 IP 登录邮件通知。
   - 安全响应头同样作用于静态缓存命中的页面。

9. **基础 SEO（读写 Rank Math 原有数据，默认关闭）**
   - 直接读写 `rank_math_title`、`rank_math_description`、`rank_math_robots`、`rank_math_canonical_url`、`rank_math_facebook_*`、`rank_math_twitter_*`、`rank_math_primary_category` 等文章与分类 meta，停用 Rank Math 后标题、描述与排名不受影响；卸载本插件也不会删除这些数据。
   - 首次启用时自动导入 Rank Math 的设置（分隔符、各文章类型与分类的标题/描述模板、noindex 规则、社交 Meta、站长验证），导入只读不写。
   - 输出 `<title>`、meta description、robots（走 `wp_robots`，不重复）、Canonical、Open Graph、Twitter Card、10 个搜索引擎的站长验证（Google、Bing、百度、Yandex、360、搜狗、神马、Naver、Pinterest、Norton）与自定义 meta 标签。
   - 文章编辑页「SEO」框（SERP 预览、主分类、robots、Canonical、社交分享），分类与标签编辑页同样可填写；主分类用于固定链接中的 `%category%`。
   - 兼容 `POST /wp-json/rankmath/v1/updateMeta`（`objectID`、`objectType`、`meta`），发布脚本无需修改；只接受 rank_math_* 白名单字段，空值表示删除并回到模板。另提供只读 REST 字段 `wpst_seo`。
   - Sitemap：沿用 Rank Math 的网址格式（`/sitemap_index.xml`、`/post-sitemap.xml`、`/post-sitemap2.xml`、`/product_cat-sitemap.xml`、`/author-sitemap.xml`，样式表 `/main-sitemap.xsl`），从 Rank Math 切换过来时 Search Console 不用改。内容由 WordPress 自带的 sitemap 产生，带 lastmod，自动去掉 noindex、密码保护和排除的内容，包含所有公开分类法（含 `product_cat`、`product_tag`）；`/wp-sitemap.xml` 等核心网址 301 到对应的 Rank Math 网址。
   - HTML 网站地图（默认开启）：给访客看的页面，按页面、文章、分类列出链接，收录范围和 XML Sitemap 相同。启用后第一次进后台会自动建一个「网站地图」页面（`/sitemap/`），也可以在设置里改成别的页面，或在任意位置放短代码 `[wpst_html_sitemap]`（Rank Math 的 `[rank_math_html_sitemap]` 同样可用）。
   - 虚拟 robots.txt（可从 Rank Math 导入，自动补 Sitemap 行）、去掉分类前缀（旧网址 301）、附件页跳转、外链 nofollow / 新标签页、图片自动补 alt / title（只在输出时添加）。
   - WooCommerce：去掉产品前缀、产品分类前缀与父级（旧网址 301）、隐藏产品 noindex、移除 generator 标签。
   - .htaccess 编辑器：仅管理员可用，需勾选风险确认；保存前自动备份（保留 10 份），保存后首页返回 5xx 自动恢复；设置 `DISALLOW_FILE_EDIT` 时只读。
   - 结构化数据：一个 JSON-LD `@graph`，首页输出 Organization / 本地商家 / 个人（地址、营业时间、电话、坐标、sameAs）和带 SearchAction 的 WebSite，文章输出 WebPage 与 Article（作者、图片、发布者）；开启后「最后修改时间」模块不再重复输出。`[rank_math_contact_info]` 短代码照常可用。
   - 面包屑：`rank_math_the_breadcrumbs()`、`rank_math_get_breadcrumbs()`、`[rank_math_breadcrumb]`、`[wpst_breadcrumb]`，HTML 与 Rank Math 相同，可输出 BreadcrumbList。
   - WooCommerce 产品结构化数据补品牌与 GTIN（与 Rank Math 共用 `_rank_math_gtin_code`）。
   - 工具：导入 Rank Math 重定向到「重定向与 404」模块、设置导出 / 导入、文章列表 SEO 列与快速编辑、切换前扫描用了 Rank Math 区块的文章。
   - 检测到 Rank Math、Yoast、AIOSEO、SEOPress 或 The SEO Framework 启用时自动暂停；后台「切换前检查」可在 Rank Math 仍启用时对比现有网页与本模块的输出，并扫描本模块不支持的变量。

## 旧站平滑切换指南（零迁移）

1. 上传并启用 `dist/wp-super-toolkit.zip`。
2. 启用初期若原版 `Code Snippets`、`Redirection` 或 `WP Last Modified Info` 仍处于启用状态，本插件会自动检测冲突并暂停重复接管，同时在后台提示。
3. 直接停用旧版独立插件后，本插件将在下一次请求自动接管所有原有数据表和 REST API 路由，无需修改任何外部调用接口。
4. 若需开启最高性能的 `advanced-cache.php` 静态缓存，请在 `wp-config.php` 中确认包含：
   ```php
   define( 'WP_CACHE', true );
   ```

## GitHub Releases 后台一键自动更新（v1.1.0+）

本插件内置 WordPress 原生 `Update URI` 自动更新引擎（`WPST_GitHub_Updater`），以后只要把升了版本号（插件头部 `Version:`）的改动合并到 `main`，GitHub Actions 就会自动测试、创建对应的 `v<版本号>` 标签与 Release，并打包 `wp-super-toolkit.zip` 附加上去（手动推送 `v*` 标签也仍然有效），您的所有 WordPress 站点后台「插件」页都会自动弹出更新提示并支持一键升级：

- **公开仓库**：零配置，安装后直接自动检测与升级。
- **私有仓库**：在后台 **超级工具箱 → 总览与模块开关 → GitHub Releases 后台一键自动更新** 中填入仅授予 `Contents: Read-only` 权限的 GitHub Fine-Grained Token，或在 `wp-config.php` 中定义：
  ```php
  define( 'WPST_GITHUB_TOKEN', 'github_pat_xxxxxxxxxxxx' );
  ```
  内置 S3 预签名重定向处理，确保私有仓库 Release 安装包在 WordPress 后台稳定一键下载更新。

## 关闭自动更新邮件通知

在 **超级工具箱 → 设置与更新 → 自动更新邮件通知** 中可分别关闭 WordPress 核心、插件、主题的自动更新邮件（对应 `auto_core_update_send_email`、`auto_plugin_update_send_email`、`auto_theme_update_send_email` 过滤器）。默认开启「更新失败时仍然发送」，成功的更新不再打扰，失败时照常收到提醒。
