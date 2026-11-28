# WP Super Toolkit (WordPress 超级多合一工具箱)

一款轻量、模块化、零云端依赖的 WordPress 多合一插件，专为替代多款常用重型插件而设计，并且对 **Code Snippets**、**Redirection** 与 **Rank Math SEO** 实现了**原数据表/元数据直连 + REST API 路由与 JSON 格式完全兼容**，停用原插件即可实现零数据迁移无缝接管。

## 七大核心模块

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

7. **Rank Math SEO 全套本地功能与兼容 API（100% 元数据与 REST API 兼容）**
   - 直接读写原版全部 `rank_math_*` 文章/分类/用户元数据（`rank_math_title`、`rank_math_description`、`rank_math_focus_keyword`、`rank_math_canonical_url`、`rank_math_robots`、`rank_math_facebook_*`、`rank_math_twitter_*`、`rank_math_schema_*`、`rank_math_seo_score` 等），并自动继承 `rank-math-options-*` 全局默认配置。
   - 完整保留 `/wp-json/rankmath/v1/updateMeta`、`/wp-json/rankmath/v1/updateSchemas`、`/wp-json/rankmath/v1/updateRedirection` 与 `/wp-json/rankmath/v1/getHead?url=...`（Headless CMS 支持），同时通过 `register_post_meta(show_in_rest => true)` 在 `/wp-json/wp/v2/posts` 中直接暴露 `meta.rank_math_*`。
   - 内置变量模板引擎（`%title%`、`%sep%`、`%sitename%` 等）、OpenGraph & Twitter 卡片、JSON-LD `@graph` 结构化数据图谱、`/sitemap_index.xml` 图片与文章 XML 站点地图、虚拟 `robots.txt`、IndexNow 即时推送、面包屑（`[rank_math_breadcrumb]` / `rank_math_the_breadcrumbs()`）、图片自动补 Alt、外链控制、编辑器 0-100 分本地 SEO 评分及旧 `wp_rank_math_redirections` 一键导入。

## 旧站平滑切换指南（零迁移）

1. 上传并启用 `dist/wp-super-toolkit.zip`。
2. 启用初期若原版 `Code Snippets`、`Redirection`、`Rank Math SEO` 或 `WP Last Modified Info` 仍处于启用状态，本插件会自动检测冲突并暂停重复接管，同时在后台提示。
3. 直接停用旧版独立插件后，本插件将在下一次请求自动接管所有原有数据表和 REST API 路由，无需修改任何外部调用接口。
4. 若需开启最高性能的 `advanced-cache.php` 静态缓存，请在 `wp-config.php` 中确认包含：
   ```php
   define( 'WP_CACHE', true );
   ```

## GitHub Releases 后台一键自动更新（v1.1.0+）

本插件内置 WordPress 原生 `Update URI` 自动更新引擎（`WPST_GitHub_Updater`），以后只要向 GitHub 推送新版本标签（如 `v1.2.0`），GitHub Actions 会自动测试并打包 `wp-super-toolkit.zip` 附加到 Release，您的所有 WordPress 站点后台「插件」页都会自动弹出更新提示并支持一键升级：

- **公开仓库**：零配置，安装后直接自动检测与升级。
- **私有仓库**：在后台 **超级工具箱 → 总览与模块开关 → GitHub Releases 后台一键自动更新** 中填入仅授予 `Contents: Read-only` 权限的 GitHub Fine-Grained Token，或在 `wp-config.php` 中定义：
  ```php
  define( 'WPST_GITHUB_TOKEN', 'github_pat_xxxxxxxxxxxx' );
  ```
  内置 S3 预签名重定向处理，确保私有仓库 Release 安装包在 WordPress 后台稳定一键下载更新。
