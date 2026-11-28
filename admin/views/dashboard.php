<?php
/**
 * Unified Simplified Chinese Admin Dashboard Views.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$tabs = array(
	'overview'    => array( 'slug' => 'wp-super-toolkit', 'label' => '总览与模块开关' ),
	'snippets'    => array( 'slug' => 'wp-super-toolkit-snippets', 'label' => '代码片段 (Snippets)' ),
	'redirection' => array( 'slug' => 'wp-super-toolkit-redirection', 'label' => '重定向与 404' ),
	'content'     => array( 'slug' => 'wp-super-toolkit-content', 'label' => '修改时间与特色图' ),
	'images'      => array( 'slug' => 'wp-super-toolkit-images', 'label' => '图片智能优化' ),
	'performance' => array( 'slug' => 'wp-super-toolkit-performance', 'label' => '性能与缓存加速' ),
	'seo'         => array( 'slug' => 'wp-super-toolkit-seo', 'label' => 'SEO 优化 (Rank Math)' ),
);
?>
<div class="wrap wpst-wrap">
	<div class="wpst-header">
		<div>
			<h1>⚡ WP Super Toolkit <span class="wpst-ver">v<?php echo esc_html( WPST_VERSION ); ?></span></h1>
			<p class="wpst-subtitle">一站式集成 Code Snippets · Redirection · Rank Math SEO · 最后修改时间 · 自动首图特色图 · 智能 WebP/AVIF 压缩 · 全套缓存加速</p>
		</div>
		<div id="wpst-toast" class="wpst-toast" style="display:none;"></div>
	</div>

	<nav class="wpst-nav-tabs">
		<?php foreach ( $tabs as $key => $info ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $info['slug'] ) ); ?>"
			   class="wpst-tab <?php echo $active_tab === $key ? 'is-active' : ''; ?>">
				<?php echo esc_html( $info['label'] ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<?php if ( 'overview' === $active_tab ) : ?>
		<div class="wpst-grid-4">
			<div class="wpst-stat-card">
				<div class="wpst-stat-label">PHP 与图像引擎</div>
				<div class="wpst-stat-val">PHP <?php echo esc_html( PHP_VERSION ); ?> · <?php echo esc_html( (string) ( $img_caps['preferred'] ?? 'GD' ) ); ?></div>
				<div class="wpst-stat-sub">
					WebP: <?php echo ! empty( $img_caps['webp'] ) ? '<span class="wpst-ok">支持</span>' : '<span class="wpst-warn">不支持</span>'; ?> ·
					AVIF: <?php echo ! empty( $img_caps['avif'] ) ? '<span class="wpst-ok">支持</span>' : '<span class="wpst-warn">不支持</span>'; ?>
				</div>
			</div>
			<div class="wpst-stat-card">
				<div class="wpst-stat-label">媒体库图片优化</div>
				<div class="wpst-stat-val"><?php echo esc_html( (string) ( $img_stats['optimized_images'] ?? 0 ) ); ?> / <?php echo esc_html( (string) ( $img_stats['total_images'] ?? 0 ) ); ?></div>
				<div class="wpst-stat-sub">累计节省 <?php echo esc_html( (string) ( $img_stats['percent_saved'] ?? 0 ) ); ?>% (<?php echo esc_html( size_format( (int) ( $img_stats['saved_bytes'] ?? 0 ) ) ); ?>)</div>
			</div>
			<div class="wpst-stat-card">
				<div class="wpst-stat-label">静态页面缓存</div>
				<div class="wpst-stat-val"><?php echo esc_html( (string) ( $cache_stats['files'] ?? 0 ) ); ?> 个文件</div>
				<div class="wpst-stat-sub">
					Drop-in: <?php echo ! empty( $cache_stats['advanced_cache_active'] ) ? '<span class="wpst-ok">已就绪</span>' : '<span class="wpst-muted">未部署</span>'; ?> ·
					WP_CACHE: <?php echo ! empty( $cache_stats['wp_cache_defined'] ) ? '<span class="wpst-ok">已开启</span>' : '<span class="wpst-warn">未开启</span>'; ?>
				</div>
			</div>
			<div class="wpst-stat-card">
				<div class="wpst-stat-label">缺失特色图的文章/页面</div>
				<div class="wpst-stat-val"><?php echo esc_html( (string) $missing_thumb ); ?> 篇</div>
				<div class="wpst-stat-sub"><a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-super-toolkit-content' ) ); ?>">前往一键批量补全 →</a></div>
			</div>
		</div>

		<div class="wpst-card">
			<h2>功能模块总开关</h2>
			<p class="description">可按需独立启停以下六大核心模块。Code Snippets 与 Redirection 模块直接复用原插件数据库表与 REST API 路由，停用旧插件后可零迁移无缝接管。</p>
			<form id="wpst-form-modules" class="wpst-settings-form" data-group="modules">
				<div class="wpst-toggle-list">
					<?php
					$module_labels = array(
						'code_snippets'       => array( 'Code Snippets 代码片段管理', '兼容 /wp-json/code-snippets/v1 与 wp_snippets 表，内置安全模式与异常保护' ),
						'redirection'         => array( 'Redirection 重定向与 404 监控', '兼容 /wp-json/redirection/v1 与 wp_redirection_* 四张数据表' ),
						'last_modified'       => array( 'WP Last Modified Info 最后修改时间', '兼容原版短代码、模板函数、锁定修改时间及 dateModified Schema' ),
						'auto_featured_image' => array( '自动提取首图为特色图片', '针对未设置特色图的文章/页面自动提取首图（支持古腾堡区块、HTML 与批量补全）' ),
						'image_optimizer'     => array( '类 Imagify 本地智能图片优化', '基于图像纹理/色彩自适应压缩率，自动生成 WebP 与 AVIF，支持备份与还原' ),
						'performance'         => array( '类 WP Rocket 性能与静态缓存加速', '静态页面缓存、预加载、CSS/JS 压缩、Delay JS、RUCSS、LazyLoad 与数据库清理' ),
						'rank_math'           => array( 'Rank Math SEO 与完整兼容 API', '直接复用 rank_math_* 字段，兼容 /wp-json/rankmath/v1/*、Schema、XML 站点地图、面包屑与 SEO 评分' ),
					);
					foreach ( $module_labels as $mkey => $mlabel ) :
						?>
						<label class="wpst-toggle-row">
							<input type="checkbox" name="<?php echo esc_attr( $mkey ); ?>" <?php checked( ! empty( $modules_settings[ $mkey ] ) ); ?> />
							<span>
								<strong><?php echo esc_html( $mlabel[0] ); ?></strong>
								<small><?php echo esc_html( $mlabel[1] ); ?></small>
							</span>
						</label>
					<?php endforeach; ?>
				</div>
				<div class="wpst-actions">
					<button type="submit" class="button button-primary">保存模块开关</button>
				</div>
			</form>
		</div>

		<div class="wpst-card">
			<h2>API 兼容状态与数据保护说明</h2>
			<ul class="wpst-info-list">
				<li><strong>Code Snippets REST API：</strong><code><?php echo esc_html( rest_url( 'code-snippets/v1/snippets' ) ); ?></code></li>
				<li><strong>Redirection REST API：</strong><code><?php echo esc_html( rest_url( 'redirection/v1/redirect' ) ); ?></code></li>
				<li><strong>Rank Math REST API：</strong><code><?php echo esc_html( rest_url( 'rankmath/v1/updateMeta' ) ); ?></code> · <code><?php echo esc_html( rest_url( 'rankmath/v1/updateSchemas' ) ); ?></code> · <code><?php echo esc_html( rest_url( 'rankmath/v1/getHead' ) ); ?></code></li>
				<li><strong>安全卸载保护：</strong>卸载本插件时<strong>绝对不会删除</strong> <code>wp_snippets</code>、<code>wp_redirection_*</code> 数据表及 <code>rank_math_*</code> 文章/分类元数据。</li>
			</ul>
			<form id="wpst-form-general" class="wpst-settings-form" data-group="general">
				<label class="wpst-check">
					<input type="checkbox" name="cleanup_on_uninstall" <?php checked( ! empty( $general_settings['cleanup_on_uninstall'] ) ); ?> />
					卸载插件时清理本插件自身的选项配置与缓存入口（不会影响 snippets、redirection 数据表及 rank_math_* 元数据）
				</label>

				<!-- WPST_GH_UPDATER_UI_START -->
				<hr style="margin:18px 0;" />
				<h3>GitHub Releases 后台一键自动更新</h3>
				<p class="description">绑定 GitHub 仓库后，WordPress 后台「插件」与「更新」页面将像官方商店插件一样自动接收新版本推送并支持一键升级。</p>
				<div class="wpst-form-grid-2">
					<div class="wpst-form-row">
						<label>GitHub 仓库（格式：owner/repo）</label>
						<input type="text" name="github_repo" value="<?php echo esc_attr( (string) ( $general_settings['github_repo'] ?? 'tod-zhang/wp-super-toolkit' ) ); ?>" placeholder="tod-zhang/wp-super-toolkit" />
					</div>
					<div class="wpst-form-row">
						<label>GitHub Read-Only Token（私有仓库必填，公开仓库可留空）</label>
						<input type="password" name="github_token" value="<?php echo esc_attr( (string) ( $general_settings['github_token'] ?? '' ) ); ?>" placeholder="<?php echo defined( 'WPST_GITHUB_TOKEN' ) ? '已通过 wp-config.php WPST_GITHUB_TOKEN 常量配置' : 'github_pat_... (仅需 Contents: Read-only 权限)'; ?>" autocomplete="new-password" />
					</div>
				</div>
				<p id="wpst-gh-update-status" class="description"></p>
				<!-- WPST_GH_UPDATER_UI_END -->

				<div class="wpst-actions">
					<button type="submit" class="button button-primary">保存通用与更新设置</button>
					<!-- WPST_GH_UPDATER_BTN_START -->
					<button type="button" class="button" id="wpst-check-gh-update">立即检查 GitHub 新版本</button>
					<!-- WPST_GH_UPDATER_BTN_END -->
				</div>
			</form>
		</div>

	<?php elseif ( 'snippets' === $active_tab ) : ?>
		<div class="wpst-card">
			<div class="wpst-card-head">
				<h2>代码片段管理（兼容 <code>/wp-json/code-snippets/v1</code>）</h2>
				<div>
					<button type="button" class="button button-primary" id="wpst-snippet-new">+ 新建代码片段</button>
					<button type="button" class="button" id="wpst-snippet-import-btn">导入 JSON</button>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wp-super-toolkit-snippets&snippets-safe-mode=1' ) ); ?>">安全模式</a>
				</div>
			</div>
			<table class="wp-list-table widefat fixed striped" id="wpst-snippets-table">
				<thead>
					<tr>
						<th style="width:60px;">ID</th>
						<th>名称与描述</th>
						<th style="width:130px;">作用域</th>
						<th style="width:80px;">优先级</th>
						<th style="width:90px;">状态</th>
						<th style="width:200px;">操作</th>
					</tr>
				</thead>
				<tbody><tr><td colspan="6">正在加载代码片段...</td></tr></tbody>
			</table>
		</div>

		<div class="wpst-card" id="wpst-snippet-editor-card" style="display:none;">
			<h2 id="wpst-snippet-editor-title">新建代码片段</h2>
			<form id="wpst-snippet-form">
				<input type="hidden" id="wpst-snippet-id" value="0" />
				<div class="wpst-form-row">
					<label>片段名称</label>
					<input type="text" id="wpst-snippet-name" class="regular-text" required placeholder="例如：自定义短代码 / 禁用 XML-RPC" />
				</div>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label>运行作用域 (Scope)</label>
						<select id="wpst-snippet-scope">
							<option value="global">全局运行 (PHP - global)</option>
							<option value="front-end">仅前端运行 (PHP - front-end)</option>
							<option value="admin">仅后台运行 (PHP - admin)</option>
							<option value="single-use">单次手动执行 (PHP - single-use)</option>
							<option value="content">内容短代码 [code_snippet] (content)</option>
							<option value="head-content">页头 HTML (head-content)</option>
							<option value="footer-content">页脚 HTML (footer-content)</option>
							<option value="site-css">前端 CSS (site-css)</option>
							<option value="admin-css">后台 CSS (admin-css)</option>
							<option value="site-head-js">页头 JS (site-head-js)</option>
							<option value="site-footer-js">页脚 JS (site-footer-js)</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>执行优先级</label>
						<input type="number" id="wpst-snippet-priority" value="10" />
					</div>
					<div class="wpst-form-row">
						<label>标签（逗号分隔）</label>
						<input type="text" id="wpst-snippet-tags" placeholder="seo, security" />
					</div>
				</div>
				<div class="wpst-form-row">
					<label>描述备注</label>
					<input type="text" id="wpst-snippet-desc" class="large-text" />
				</div>
				<div class="wpst-form-row">
					<label>代码内容</label>
					<textarea id="wpst-snippet-code" rows="12" class="large-text code"></textarea>
				</div>
				<label class="wpst-check">
					<input type="checkbox" id="wpst-snippet-active" /> 保存后立即启用
				</label>
				<div class="wpst-actions">
					<button type="submit" class="button button-primary">保存代码片段</button>
					<button type="button" class="button" id="wpst-snippet-cancel">取消</button>
				</div>
			</form>
		</div>

	<?php elseif ( 'redirection' === $active_tab ) : ?>
		<div class="wpst-subtabs" id="wpst-redir-subtabs">
			<button type="button" class="button button-primary" data-sub="rules">重定向规则</button>
			<button type="button" class="button" data-sub="groups">分组管理</button>
			<button type="button" class="button" data-sub="logs">重定向日志</button>
			<button type="button" class="button" data-sub="404">404 错误监控</button>
			<button type="button" class="button" data-sub="io">导入 / 导出</button>
		</div>

		<div class="wpst-card wpst-redir-pane" data-pane="rules">
			<h2>新增 / 编辑重定向规则（兼容 <code>/wp-json/redirection/v1</code>）</h2>
			<form id="wpst-redir-form" class="wpst-form-inline-grid">
				<input type="hidden" id="wpst-redir-id" value="0" />
				<input type="text" id="wpst-redir-url" placeholder="源 URL，例如 /old-page/ 或 ^/blog/(.*)" required />
				<input type="text" id="wpst-redir-target" placeholder="目标 URL，例如 /new-page/ 或 /posts/$1" required />
				<select id="wpst-redir-code">
					<option value="301">301 永久重定向</option>
					<option value="302">302 临时重定向</option>
					<option value="307">307 临时重定向</option>
					<option value="308">308 永久重定向</option>
					<option value="410">410 已删除</option>
				</select>
				<select id="wpst-redir-query">
					<option value="exact">查询参数：精确匹配</option>
					<option value="ignore">查询参数：忽略</option>
					<option value="pass">查询参数：透传至目标</option>
				</select>
				<label class="wpst-check-inline"><input type="checkbox" id="wpst-redir-regex" /> 正则</label>
				<button type="submit" class="button button-primary" id="wpst-redir-submit">添加重定向</button>
				<button type="button" class="button" id="wpst-redir-reset" style="display:none;">取消编辑</button>
			</form>

			<table class="wp-list-table widefat fixed striped" id="wpst-redir-table" style="margin-top:16px;">
				<thead>
					<tr>
						<th style="width:55px;">ID</th>
						<th>源 URL</th>
						<th>目标 URL</th>
						<th style="width:75px;">状态码</th>
						<th style="width:80px;">命中数</th>
						<th style="width:80px;">状态</th>
						<th style="width:170px;">操作</th>
					</tr>
				</thead>
				<tbody><tr><td colspan="7">正在加载重定向规则...</td></tr></tbody>
			</table>
		</div>

		<div class="wpst-card wpst-redir-pane" data-pane="groups" style="display:none;">
			<h2>重定向分组</h2>
			<table class="wp-list-table widefat fixed striped" id="wpst-groups-table">
				<thead><tr><th>ID</th><th>分组名称</th><th>模块</th><th>规则数</th><th>状态</th></tr></thead>
				<tbody></tbody>
			</table>
		</div>

		<div class="wpst-card wpst-redir-pane" data-pane="logs" style="display:none;">
			<div class="wpst-card-head">
				<h2>重定向触发日志</h2>
				<button type="button" class="button" id="wpst-clear-redir-logs">清空日志</button>
			</div>
			<table class="wp-list-table widefat fixed striped" id="wpst-logs-table">
				<thead><tr><th>时间</th><th>请求 URL</th><th>跳转目标</th><th>状态码</th><th>IP</th></tr></thead>
				<tbody></tbody>
			</table>
		</div>

		<div class="wpst-card wpst-redir-pane" data-pane="404" style="display:none;">
			<div class="wpst-card-head">
				<h2>404 错误监控日志</h2>
				<button type="button" class="button" id="wpst-clear-404-logs">清空 404 日志</button>
			</div>
			<table class="wp-list-table widefat fixed striped" id="wpst-404-table">
				<thead><tr><th>时间</th><th>404 URL</th><th>来源 Referrer</th><th>IP</th><th>快捷操作</th></tr></thead>
				<tbody></tbody>
			</table>
		</div>

		<div class="wpst-card wpst-redir-pane" data-pane="io" style="display:none;">
			<h2>导入 / 导出规则</h2>
			<div class="wpst-actions" style="margin-bottom:16px;">
				<button type="button" class="button wpst-redir-export" data-format="json">导出 JSON</button>
				<button type="button" class="button wpst-redir-export" data-format="csv">导出 CSV</button>
				<button type="button" class="button wpst-redir-export" data-format="apache">导出 Apache (.htaccess)</button>
				<button type="button" class="button wpst-redir-export" data-format="nginx">导出 Nginx 规则</button>
			</div>
			<textarea id="wpst-redir-io-text" rows="10" class="large-text code" placeholder="导出结果将显示在这里；您也可以直接粘贴 CSV 或 JSON 内容点击下方按钮导入。"></textarea>
			<div class="wpst-actions">
				<button type="button" class="button button-primary" id="wpst-redir-import-btn">导入上方内容到默认分组</button>
			</div>
		</div>

	<?php elseif ( 'content' === $active_tab ) : ?>
		<div class="wpst-card">
			<h2>WP Last Modified Info（文章/页面最后修改时间）</h2>
			<form class="wpst-settings-form" data-group="last_modified">
				<label class="wpst-check"><input type="checkbox" name="enabled" <?php checked( ! empty( $last_mod_settings['enabled'] ) ); ?> /> 启用最后修改时间功能</label>
				<div class="wpst-form-grid-2">
					<div class="wpst-form-row">
						<label>前端显示位置</label>
						<select name="position">
							<option value="before_content" <?php selected( $last_mod_settings['position'] ?? '', 'before_content' ); ?>>正文内容之前</option>
							<option value="after_content" <?php selected( $last_mod_settings['position'] ?? '', 'after_content' ); ?>>正文内容之后</option>
							<option value="replace_date" <?php selected( $last_mod_settings['position'] ?? '', 'replace_date' ); ?>>自动替换主题发布日期</option>
							<option value="manual" <?php selected( $last_mod_settings['position'] ?? '', 'manual' ); ?>>仅手动（短代码 [lmt-post-modified-info] / 模板函数）</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>时间格式模式</label>
						<select name="time_format_mode">
							<option value="default" <?php selected( $last_mod_settings['time_format_mode'] ?? '', 'default' ); ?>>跟随 WordPress 站点日期格式</option>
							<option value="custom" <?php selected( $last_mod_settings['time_format_mode'] ?? '', 'custom' ); ?>>自定义 PHP 日期格式</option>
							<option value="human" <?php selected( $last_mod_settings['time_format_mode'] ?? '', 'human' ); ?>>相对人性化时间（例如：3 天前）</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>自定义日期格式</label>
						<input type="text" name="custom_date_format" value="<?php echo esc_attr( (string) ( $last_mod_settings['custom_date_format'] ?? 'Y年m月d日 H:i' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>最小修改间隔（分钟，发布后低于此时长不显示）</label>
						<input type="number" name="min_gap_minutes" value="<?php echo esc_attr( (string) ( $last_mod_settings['min_gap_minutes'] ?? 60 ) ); ?>" />
					</div>
				</div>
				<div class="wpst-form-row">
					<label>显示模板（支持 <code>%post_modified%</code>、<code>%post_published%</code>、<code>%author_name%</code>）</label>
					<input type="text" class="large-text" name="template" value="<?php echo esc_attr( (string) ( $last_mod_settings['template'] ?? '' ) ); ?>" />
				</div>
				<div class="wpst-form-row">
					<label>SEO Schema <code>dateModified</code> 模式</label>
					<select name="schema_mode">
						<option value="auto" <?php selected( $last_mod_settings['schema_mode'] ?? '', 'auto' ); ?>>智能防冲突模式（若检测到 Yoast/RankMath/AIOSEO 则自动跳过重复输出）</option>
						<option value="inline" <?php selected( $last_mod_settings['schema_mode'] ?? '', 'inline' ); ?>>始终输出独立 JSON-LD Schema</option>
						<option value="off" <?php selected( $last_mod_settings['schema_mode'] ?? '', 'off' ); ?>>关闭 Schema 输出</option>
					</select>
				</div>
				<label class="wpst-check"><input type="checkbox" name="show_admin_column" <?php checked( ! empty( $last_mod_settings['show_admin_column'] ) ); ?> /> 在文章/页面列表后台显示可排序的「最后修改」列与仪表盘小组件</label>
				<div class="wpst-actions"><button type="submit" class="button button-primary">保存最后修改时间设置</button></div>
			</form>
		</div>

		<div class="wpst-card">
			<h2>自动提取首图为特色图片 (Auto Featured Image)</h2>
			<p class="description">当文章 (Post) 或页面 (Page) 未手动设置特色图片时，自动解析正文中的第一张图片（支持古腾堡区块、经典 HTML、相册短代码及 Elementor）设为特色图片。</p>
			<form class="wpst-settings-form" data-group="auto_featured">
				<label class="wpst-check"><input type="checkbox" name="enabled" <?php checked( ! empty( $auto_feat_settings['enabled'] ) ); ?> /> 启用自动首图特色图片功能</label>
				<label class="wpst-check"><input type="checkbox" name="on_save" <?php checked( ! empty( $auto_feat_settings['on_save'] ) ); ?> /> 保存/发布文章或页面时自动提取并写入特色图片</label>
				<label class="wpst-check"><input type="checkbox" name="runtime_fallback" <?php checked( ! empty( $auto_feat_settings['runtime_fallback'] ) ); ?> /> 前端实时兜底回退（尚未批量补全的历史文章也立即展示首图）</label>
				<label class="wpst-check"><input type="checkbox" name="sideload_external" <?php checked( ! empty( $auto_feat_settings['sideload_external'] ) ); ?> /> 自动下载正文中的外部站外首图到本机媒体库（内置最小尺寸防追踪像素过滤）</label>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label>外部图最小宽度 (px)</label>
						<input type="number" name="min_width" value="<?php echo esc_attr( (string) ( $auto_feat_settings['min_width'] ?? 120 ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>外部图最小高度 (px)</label>
						<input type="number" name="min_height" value="<?php echo esc_attr( (string) ( $auto_feat_settings['min_height'] ?? 120 ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>全局兜底默认图片附件 ID（可选，0 为关闭）</label>
						<input type="number" name="default_image_id" value="<?php echo esc_attr( (string) ( $auto_feat_settings['default_image_id'] ?? 0 ) ); ?>" />
					</div>
				</div>
				<div class="wpst-actions"><button type="submit" class="button button-primary">保存自动特色图设置</button></div>
			</form>

			<hr />
			<h3>批量补全历史文章与页面</h3>
			<p>当前检测到 <strong><span id="wpst-missing-thumb-count"><?php echo esc_html( (string) $missing_thumb ); ?></span></strong> 篇已发布的文章/页面尚未设置特色图片。</p>
			<div class="wpst-progress" id="wpst-featured-progress" style="display:none;"><div class="wpst-progress-bar"></div></div>
			<p id="wpst-featured-log" class="description"></p>
			<button type="button" class="button button-secondary" id="wpst-run-bulk-featured">一键扫描并批量补全特色图片</button>
		</div>

	<?php elseif ( 'images' === $active_tab ) : ?>
		<div class="wpst-card">
			<h2>智能自适应图片压缩与 WebP / AVIF 转换（类 Imagify 本地引擎）</h2>
			<p class="description">
				当前主机引擎：<strong><?php echo esc_html( (string) ( $img_caps['preferred'] ?? 'GD' ) ); ?></strong> ·
				WebP 编码：<strong><?php echo ! empty( $img_caps['webp'] ) ? '可用 (' . esc_html( (string) $img_caps['webp_engine'] ) . ')' : '不可用'; ?></strong> ·
				AVIF 编码：<strong><?php echo ! empty( $img_caps['avif'] ) ? '可用 (' . esc_html( (string) $img_caps['avif_engine'] ) . ')' : '不可用'; ?></strong>
			</p>
			<form class="wpst-settings-form" data-group="image_opt">
				<div class="wpst-form-grid-2">
					<div class="wpst-form-row">
						<label>自适应压缩级别</label>
						<select name="mode">
							<option value="smart" <?php selected( $img_opt_settings['mode'] ?? '', 'smart' ); ?>>智能自适应 (Smart Auto - 推荐：按纹理/色彩/透明通道自动匹配最佳压缩率)</option>
							<option value="lossless" <?php selected( $img_opt_settings['mode'] ?? '', 'lossless' ); ?>>无损高保真 (Lossless)</option>
							<option value="ultra" <?php selected( $img_opt_settings['mode'] ?? '', 'ultra' ); ?>>极限体积压缩 (Ultra / Aggressive)</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>前端次时代图片交付模式</label>
						<select name="delivery_mode">
							<option value="picture" <?php selected( $img_opt_settings['delivery_mode'] ?? '', 'picture' ); ?>>&lt;picture&gt; 标签自动重写（推荐：兼容 Nginx/Apache/LiteSpeed/CDN 零配置）</option>
							<option value="rewrite" <?php selected( $img_opt_settings['delivery_mode'] ?? '', 'rewrite' ); ?>>服务器 Rewrite 规则透明替换（配合下方 Apache/Nginx 规则）</option>
							<option value="off" <?php selected( $img_opt_settings['delivery_mode'] ?? '', 'off' ); ?>>仅生成文件，不改写前端</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>上传自动缩放最大宽度 (px，0 为不限制)</label>
						<input type="number" name="max_width" value="<?php echo esc_attr( (string) ( $img_opt_settings['max_width'] ?? 2560 ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>上传自动缩放最大高度 (px，0 为不限制)</label>
						<input type="number" name="max_height" value="<?php echo esc_attr( (string) ( $img_opt_settings['max_height'] ?? 2560 ) ); ?>" />
					</div>
				</div>
				<label class="wpst-check"><input type="checkbox" name="auto_optimize" <?php checked( ! empty( $img_opt_settings['auto_optimize'] ) ); ?> /> 新上传图片时自动优化并生成 WebP / AVIF</label>
				<label class="wpst-check"><input type="checkbox" name="generate_webp" <?php checked( ! empty( $img_opt_settings['generate_webp'] ) ); ?> /> 生成 WebP 版本（内置体积守护：若体积反而变大则自动丢弃）</label>
				<label class="wpst-check"><input type="checkbox" name="generate_avif" <?php checked( ! empty( $img_opt_settings['generate_avif'] ) ); ?> /> 生成 AVIF 版本（更高压缩比，内置体积守护）</label>
				<label class="wpst-check"><input type="checkbox" name="optimize_thumbs" <?php checked( ! empty( $img_opt_settings['optimize_thumbs'] ) ); ?> /> 同步优化所有 WordPress 缩略图尺寸</label>
				<label class="wpst-check"><input type="checkbox" name="backup_originals" <?php checked( ! empty( $img_opt_settings['backup_originals'] ) ); ?> /> 压缩前自动备份原图（可在媒体库随时一键还原原图）</label>
				<label class="wpst-check"><input type="checkbox" name="strip_exif" <?php checked( ! empty( $img_opt_settings['strip_exif'] ) ); ?> /> 移除冗余 EXIF 元数据</label>
				<div class="wpst-actions"><button type="submit" class="button button-primary">保存图片优化设置</button></div>
			</form>
		</div>

		<div class="wpst-card">
			<h2>媒体库批量优化器</h2>
			<p>
				总图片数：<strong><span id="wpst-img-total"><?php echo esc_html( (string) ( $img_stats['total_images'] ?? 0 ) ); ?></span></strong> ·
				已优化：<strong><span id="wpst-img-done"><?php echo esc_html( (string) ( $img_stats['optimized_images'] ?? 0 ) ); ?></span></strong> ·
				待优化：<strong><span id="wpst-img-pending"><?php echo esc_html( (string) ( $img_stats['pending_images'] ?? 0 ) ); ?></span></strong> ·
				已节省空间：<strong><span id="wpst-img-saved"><?php echo esc_html( size_format( (int) ( $img_stats['saved_bytes'] ?? 0 ) ) ); ?></span></strong>
			</p>
			<div class="wpst-progress" id="wpst-img-progress" style="display:none;"><div class="wpst-progress-bar"></div></div>
			<p id="wpst-img-bulk-log" class="description"></p>
			<div class="wpst-actions">
				<button type="button" class="button button-primary" id="wpst-run-bulk-images">开始批量优化媒体库</button>
				<button type="button" class="button" id="wpst-stop-bulk-images" style="display:none;">暂停</button>
			</div>
		</div>

		<?php if ( isset( $loader->modules['image_optimizer'] ) ) : ?>
		<div class="wpst-card">
			<h2>服务器透明替换规则（Apache / Nginx）</h2>
			<div class="wpst-form-grid-2">
				<div>
					<h4>Apache / OpenLiteSpeed (.htaccess)</h4>
					<textarea rows="12" class="large-text code" readonly><?php echo esc_textarea( $loader->modules['image_optimizer']->get_apache_rewrite_rules() ); ?></textarea>
				</div>
				<div>
					<h4>Nginx (nginx.conf)</h4>
					<textarea rows="12" class="large-text code" readonly><?php echo esc_textarea( $loader->modules['image_optimizer']->get_nginx_rewrite_rules() ); ?></textarea>
				</div>
			</div>
		</div>
		<?php endif; ?>

	<?php elseif ( 'performance' === $active_tab ) : ?>
		<div class="wpst-card">
			<div class="wpst-card-head">
				<h2>⚡ 性能与缓存加速中心（WP Rocket 全套复刻）</h2>
				<div>
					<button type="button" class="button button-primary wpst-cache-btn" data-act="purge_all">清除所有缓存</button>
					<button type="button" class="button wpst-cache-btn" data-act="preload">立即预加载缓存</button>
					<button type="button" class="button wpst-cache-btn" data-act="deploy_dropin">部署 advanced-cache.php</button>
				</div>
			</div>
			<p class="description">
				当前已缓存页面文件：<strong><?php echo esc_html( (string) ( $cache_stats['files'] ?? 0 ) ); ?></strong>（<?php echo esc_html( size_format( (int) ( $cache_stats['bytes'] ?? 0 ) ) ); ?>）·
				Drop-in 状态：<strong><?php echo ! empty( $cache_stats['advanced_cache_active'] ) ? '已部署' : '未部署'; ?></strong> ·
				wp-config.php <code>WP_CACHE</code>：<strong><?php echo ! empty( $cache_stats['wp_cache_defined'] ) ? 'true' : '未开启（请在 wp-config.php 中添加 define(\'WP_CACHE\', true);）'; ?></strong>
			</p>

			<form class="wpst-settings-form" data-group="performance">
				<h3>1. 静态页面缓存 (Page Cache)</h3>
				<label class="wpst-check"><input type="checkbox" name="page_cache" <?php checked( ! empty( $perf_settings['page_cache'] ) ); ?> /> 启用静态 HTML + Gzip 页面缓存（自动跳过已登录用户与购物车会话）</label>
				<label class="wpst-check"><input type="checkbox" name="mobile_cache" <?php checked( ! empty( $perf_settings['mobile_cache'] ) ); ?> /> 为移动端生成独立缓存文件</label>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label>缓存有效期（小时，0 为永不过期）</label>
						<input type="number" name="cache_lifespan_hrs" value="<?php echo esc_attr( (string) ( $perf_settings['cache_lifespan_hrs'] ?? 10 ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>忽略的营销查询参数（每行一个）</label>
						<textarea name="ignored_query_args" rows="4"><?php echo esc_textarea( (string) ( $perf_settings['ignored_query_args'] ?? '' ) ); ?></textarea>
					</div>
					<div class="wpst-form-row">
						<label>永不缓存的 URL 路径（支持 * 通配符）</label>
						<textarea name="excluded_urls" rows="4"><?php echo esc_textarea( (string) ( $perf_settings['excluded_urls'] ?? '' ) ); ?></textarea>
					</div>
				</div>

				<h3>2. 文件优化（HTML / CSS / RUCSS / JS / Delay JS）</h3>
				<div class="wpst-form-grid-2">
					<div>
						<label class="wpst-check"><input type="checkbox" name="minify_html" <?php checked( ! empty( $perf_settings['minify_html'] ) ); ?> /> 压缩 HTML 输出（安全保护 pre/script/style/code）</label>
						<label class="wpst-check"><input type="checkbox" name="minify_css" <?php checked( ! empty( $perf_settings['minify_css'] ) ); ?> /> 压缩本地 CSS 文件（自动修正相对 url() 路径）</label>
						<label class="wpst-check"><input type="checkbox" name="async_css" <?php checked( ! empty( $perf_settings['async_css'] ) ); ?> /> 异步加载 CSS（消除渲染阻塞）</label>
						<label class="wpst-check"><input type="checkbox" name="rucss_enabled" <?php checked( ! empty( $perf_settings['rucss_enabled'] ) ); ?> /> <strong>[实验性] 本地移除未使用 CSS (RUCSS)</strong>（默认关闭，请配合白名单使用）</label>
						<div class="wpst-form-row">
							<label>RUCSS 选择器白名单正则（每行一条）</label>
							<textarea name="rucss_safelist" rows="4"><?php echo esc_textarea( (string) ( $perf_settings['rucss_safelist'] ?? '' ) ); ?></textarea>
						</div>
						<div class="wpst-form-row">
							<label>手动关键路径 CSS (Critical CSS，可选)</label>
							<textarea name="critical_css" rows="3"><?php echo esc_textarea( (string) ( $perf_settings['critical_css'] ?? '' ) ); ?></textarea>
						</div>
					</div>
					<div>
						<label class="wpst-check"><input type="checkbox" name="minify_js" <?php checked( ! empty( $perf_settings['minify_js'] ) ); ?> /> 压缩本地 JS 文件</label>
						<label class="wpst-check"><input type="checkbox" name="defer_js" <?php checked( ! empty( $perf_settings['defer_js'] ) ); ?> /> 延迟解析外部 JS (Defer JS)</label>
						<div class="wpst-form-row">
							<label>Defer JS 排除列表（每行一个关键词）</label>
							<textarea name="defer_js_exclude" rows="2"><?php echo esc_textarea( (string) ( $perf_settings['defer_js_exclude'] ?? '' ) ); ?></textarea>
						</div>
						<label class="wpst-check"><input type="checkbox" name="delay_js" <?php checked( ! empty( $perf_settings['delay_js'] ) ); ?> /> <strong>延迟 JS 执行直到用户交互 (Delay JS Execution)</strong> — PageSpeed 核心提分项</label>
						<div class="wpst-form-row">
							<label>Delay JS 兜底超时（秒，0 表示仅交互时触发）</label>
							<input type="number" name="delay_js_timeout" value="<?php echo esc_attr( (string) ( $perf_settings['delay_js_timeout'] ?? 10 ) ); ?>" />
						</div>
						<div class="wpst-form-row">
							<label>Delay JS 排除列表（每行一个 URL 或关键词）</label>
							<textarea name="delay_js_exclude" rows="3"><?php echo esc_textarea( (string) ( $perf_settings['delay_js_exclude'] ?? '' ) ); ?></textarea>
						</div>
					</div>
				</div>

				<h3>3. 媒体与 Core Web Vitals 优化</h3>
				<div class="wpst-form-grid-2">
					<div>
						<label class="wpst-check"><input type="checkbox" name="lazyload_images" <?php checked( ! empty( $perf_settings['lazyload_images'] ) ); ?> /> 图片原生懒加载 (LazyLoad)</label>
						<label class="wpst-check"><input type="checkbox" name="lazyload_iframes" <?php checked( ! empty( $perf_settings['lazyload_iframes'] ) ); ?> /> Iframe 懒加载</label>
						<label class="wpst-check"><input type="checkbox" name="hero_fetchpriority" <?php checked( ! empty( $perf_settings['hero_fetchpriority'] ) ); ?> /> 为首屏首图自动注入 <code>fetchpriority="high"</code> 优化 LCP</label>
						<label class="wpst-check"><input type="checkbox" name="youtube_facade" <?php checked( ! empty( $perf_settings['youtube_facade'] ) ); ?> /> YouTube Iframe 替换为轻量预览图（点击后再加载播放器）</label>
					</div>
					<div>
						<label class="wpst-check"><input type="checkbox" name="add_image_dims" <?php checked( ! empty( $perf_settings['add_image_dims'] ) ); ?> /> 自动补齐缺失的 <code>width</code> 与 <code>height</code> 属性（消除 CLS 偏移）</label>
						<label class="wpst-check"><input type="checkbox" name="disable_emojis" <?php checked( ! empty( $perf_settings['disable_emojis'] ) ); ?> /> 禁用 WordPress 内置 Emoji 脚本</label>
						<label class="wpst-check"><input type="checkbox" name="disable_embeds" <?php checked( ! empty( $perf_settings['disable_embeds'] ) ); ?> /> 禁用 wp-embed 脚本</label>
						<div class="wpst-form-row">
							<label>首屏跳过懒加载的图片数量（保护 LCP）</label>
							<input type="number" name="lazyload_skip_first" value="<?php echo esc_attr( (string) ( $perf_settings['lazyload_skip_first'] ?? 2 ) ); ?>" />
						</div>
					</div>
				</div>

				<h3>4. 预加载、CDN 与 Heartbeat 控制</h3>
				<label class="wpst-check"><input type="checkbox" name="preload_hover_links" <?php checked( ! empty( $perf_settings['preload_hover_links'] ) ); ?> /> 启用鼠标悬停/触摸链接预取（页面切换秒开体验）</label>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label>DNS Prefetch 域名（每行一个）</label>
						<textarea name="dns_prefetch" rows="3"><?php echo esc_textarea( (string) ( $perf_settings['dns_prefetch'] ?? '' ) ); ?></textarea>
					</div>
					<div class="wpst-form-row">
						<label>Preconnect 源站（每行一个）</label>
						<textarea name="preconnect" rows="3"><?php echo esc_textarea( (string) ( $perf_settings['preconnect'] ?? '' ) ); ?></textarea>
					</div>
					<div class="wpst-form-row">
						<label>预加载字体 URL (woff2，每行一个)</label>
						<textarea name="preload_fonts" rows="3"><?php echo esc_textarea( (string) ( $perf_settings['preload_fonts'] ?? '' ) ); ?></textarea>
					</div>
				</div>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label><input type="checkbox" name="cdn_enabled" <?php checked( ! empty( $perf_settings['cdn_enabled'] ) ); ?> /> 启用 CDN 静态域名替换</label>
						<input type="text" name="cdn_cname" placeholder="https://cdn.example.com" value="<?php echo esc_attr( (string) ( $perf_settings['cdn_cname'] ?? '' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>后台仪表盘 Heartbeat</label>
						<select name="heartbeat_dashboard">
							<option value="allow" <?php selected( $perf_settings['heartbeat_dashboard'] ?? '', 'allow' ); ?>>保持默认</option>
							<option value="reduce" <?php selected( $perf_settings['heartbeat_dashboard'] ?? '', 'reduce' ); ?>>降频（120秒）</option>
							<option value="disable" <?php selected( $perf_settings['heartbeat_dashboard'] ?? '', 'disable' ); ?>>禁用</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>前端页面 Heartbeat</label>
						<select name="heartbeat_frontend">
							<option value="allow" <?php selected( $perf_settings['heartbeat_frontend'] ?? '', 'allow' ); ?>>保持默认</option>
							<option value="reduce" <?php selected( $perf_settings['heartbeat_frontend'] ?? '', 'reduce' ); ?>>降频（120秒）</option>
							<option value="disable" <?php selected( $perf_settings['heartbeat_frontend'] ?? '', 'disable' ); ?>>禁用</option>
						</select>
					</div>
				</div>
				<div class="wpst-form-row">
					<label>数据库定时自动清理</label>
					<select name="db_auto_clean">
						<option value="off" <?php selected( $perf_settings['db_auto_clean'] ?? '', 'off' ); ?>>关闭</option>
						<option value="daily" <?php selected( $perf_settings['db_auto_clean'] ?? '', 'daily' ); ?>>每天自动清理</option>
						<option value="weekly" <?php selected( $perf_settings['db_auto_clean'] ?? '', 'weekly' ); ?>>每周自动清理</option>
					</select>
				</div>
				<div class="wpst-actions"><button type="submit" class="button button-primary">保存全部性能加速设置</button></div>
			</form>
		</div>

		<div class="wpst-card">
			<h2>数据库一键清理与优化</h2>
			<div class="wpst-db-grid" id="wpst-db-cleaner-box">
				<label><input type="checkbox" value="revisions" checked /> 文章修订版本 (<strong><?php echo esc_html( (string) ( $db_counts['revisions'] ?? 0 ) ); ?></strong>)</label>
				<label><input type="checkbox" value="auto_drafts" checked /> 自动草稿 (<strong><?php echo esc_html( (string) ( $db_counts['auto_drafts'] ?? 0 ) ); ?></strong>)</label>
				<label><input type="checkbox" value="trashed_posts" checked /> 回收站文章 (<strong><?php echo esc_html( (string) ( $db_counts['trashed_posts'] ?? 0 ) ); ?></strong>)</label>
				<label><input type="checkbox" value="spam_comments" checked /> 垃圾评论 (<strong><?php echo esc_html( (string) ( $db_counts['spam_comments'] ?? 0 ) ); ?></strong>)</label>
				<label><input type="checkbox" value="trashed_comments" checked /> 回收站评论 (<strong><?php echo esc_html( (string) ( $db_counts['trashed_comments'] ?? 0 ) ); ?></strong>)</label>
				<label><input type="checkbox" value="expired_transients" checked /> 过期瞬态缓存 (<strong><?php echo esc_html( (string) ( $db_counts['expired_transients'] ?? 0 ) ); ?></strong>)</label>
				<label><input type="checkbox" value="optimize_tables" checked /> 执行 OPTIMIZE TABLE 优化数据表</label>
			</div>
			<div class="wpst-actions">
				<button type="button" class="button button-primary" id="wpst-run-db-clean">立即执行数据库清理</button>
			</div>
		</div>

		<?php if ( isset( $loader->modules['page_cache'] ) ) : ?>
		<div class="wpst-card">
			<h2>服务器缓存加速规则（可选进阶）</h2>
			<div class="wpst-form-grid-2">
				<div>
					<h4>Apache (.htaccess)</h4>
					<textarea rows="12" class="large-text code" readonly><?php echo esc_textarea( $loader->modules['page_cache']->get_apache_cache_rules() ); ?></textarea>
				</div>
				<div>
					<h4>Nginx (nginx.conf)</h4>
					<textarea rows="12" class="large-text code" readonly><?php echo esc_textarea( $loader->modules['page_cache']->get_nginx_cache_rules() ); ?></textarea>
				</div>
			</div>
		</div>
		<?php endif; ?>

	<?php elseif ( 'seo' === $active_tab ) : ?>
		<div class="wpst-card">
			<h2>SEO 优化中心（Rank Math 全套功能 + <code>/wp-json/rankmath/v1</code> 兼容 API）</h2>
			<p class="description">
				直接复用原有 <code>rank_math_*</code> 元数据与全局配置；所有字段同时通过 <code>/wp-json/rankmath/v1/updateMeta</code>、<code>/updateSchemas</code>、<code>/updateRedirection</code>、<code>/getHead</code> 以及原生 <code>/wp-json/wp/v2/posts</code> 暴露。
			</p>

			<form class="wpst-settings-form" data-group="seo">
				<h3>1. 全局标题模板与元数据</h3>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label>标题分隔符 (<code>%sep%</code>)</label>
						<input type="text" name="title_separator" value="<?php echo esc_attr( (string) ( $seo_settings['title_separator'] ?? '-' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>首页 SEO 标题模板</label>
						<input type="text" name="homepage_title" value="<?php echo esc_attr( (string) ( $seo_settings['homepage_title'] ?? '%sitename% %sep% %sitedesc%' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>首页 SEO 描述模板</label>
						<input type="text" name="homepage_description" value="<?php echo esc_attr( (string) ( $seo_settings['homepage_description'] ?? '%sitedesc%' ) ); ?>" />
					</div>
				</div>
				<div class="wpst-form-grid-2">
					<div class="wpst-form-row">
						<label>文章 (Post) 默认标题模板</label>
						<input type="text" name="post_title_tpl" value="<?php echo esc_attr( (string) ( $seo_settings['post_title_tpl'] ?? '%title% %sep% %sitename%' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>页面 (Page) 默认标题模板</label>
						<input type="text" name="page_title_tpl" value="<?php echo esc_attr( (string) ( $seo_settings['page_title_tpl'] ?? '%title% %sep% %sitename%' ) ); ?>" />
					</div>
				</div>

				<h3>2. Schema 图谱与社交卡片 (OpenGraph / Twitter)</h3>
				<div class="wpst-form-grid-3">
					<div class="wpst-form-row">
						<label>站点主体类型</label>
						<select name="schema_org_type">
							<option value="Organization" <?php selected( $seo_settings['schema_org_type'] ?? '', 'Organization' ); ?>>Organization (组织/企业)</option>
							<option value="Person" <?php selected( $seo_settings['schema_org_type'] ?? '', 'Person' ); ?>>Person (个人博客)</option>
						</select>
					</div>
					<div class="wpst-form-row">
						<label>组织 / 品牌名称（留空则使用站点名称）</label>
						<input type="text" name="schema_org_name" value="<?php echo esc_attr( (string) ( $seo_settings['schema_org_name'] ?? '' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>品牌 Logo URL / 默认 OG 兜底图片 URL</label>
						<input type="text" name="default_og_image" placeholder="https://example.com/og-default.jpg" value="<?php echo esc_attr( (string) ( $seo_settings['default_og_image'] ?? '' ) ); ?>" />
					</div>
				</div>

				<h3>3. XML 站点地图、Headless API、面包屑与 IndexNow</h3>
				<label class="wpst-check"><input type="checkbox" name="headless_support" <?php checked( ! empty( $seo_settings['headless_support'] ) ); ?> /> 启用 Headless CMS 接口 <code>GET /wp-json/rankmath/v1/getHead?url=...</code></label>
				<label class="wpst-check"><input type="checkbox" name="sitemap_enabled" <?php checked( ! empty( $seo_settings['sitemap_enabled'] ) ); ?> /> 启用 Rank Math 兼容 XML 站点地图（<a href="<?php echo esc_url( home_url( '/sitemap_index.xml' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/sitemap_index.xml' ) ); ?></a>，自动过滤 noindex 并含图片地图）</label>
				<label class="wpst-check"><input type="checkbox" name="breadcrumbs_enabled" <?php checked( ! empty( $seo_settings['breadcrumbs_enabled'] ) ); ?> /> 启用面包屑导航（支持短代码 <code>[rank_math_breadcrumb]</code> 与函数 <code>rank_math_the_breadcrumbs()</code>）</label>
				<div class="wpst-form-grid-2">
					<div class="wpst-form-row">
						<label>面包屑分隔符</label>
						<input type="text" name="breadcrumb_sep" value="<?php echo esc_attr( (string) ( $seo_settings['breadcrumb_sep'] ?? '»' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>面包屑首页文字</label>
						<input type="text" name="breadcrumb_home" value="<?php echo esc_attr( (string) ( $seo_settings['breadcrumb_home'] ?? '首页' ) ); ?>" />
					</div>
				</div>

				<h3>4. 图片 SEO、外链控制与即时推送 (IndexNow)</h3>
				<label class="wpst-check"><input type="checkbox" name="image_auto_alt" <?php checked( ! empty( $seo_settings['image_auto_alt'] ) ); ?> /> 自动为正文缺少 <code>alt</code> 的图片补充描述属性</label>
				<label class="wpst-check"><input type="checkbox" name="image_auto_title" <?php checked( ! empty( $seo_settings['image_auto_title'] ) ); ?> /> 自动为正文图片补充 <code>title</code> 属性</label>
				<label class="wpst-check"><input type="checkbox" name="ext_links_nofollow" <?php checked( ! empty( $seo_settings['ext_links_nofollow'] ) ); ?> /> 自动为正文站外链接添加 <code>rel="nofollow noopener"</code></label>
				<label class="wpst-check"><input type="checkbox" name="ext_links_new_tab" <?php checked( ! empty( $seo_settings['ext_links_new_tab'] ) ); ?> /> 自动为正文站外链接添加 <code>target="_blank"</code></label>
				<label class="wpst-check"><input type="checkbox" name="indexnow_enabled" <?php checked( ! empty( $seo_settings['indexnow_enabled'] ) ); ?> /> 启用 IndexNow（发布或更新文章时自动即时推送至 Bing / Yandex 等搜索引擎）</label>
				<div class="wpst-form-grid-2">
					<div class="wpst-form-row">
						<label>IndexNow API Key（留空将自动生成）</label>
						<input type="text" name="indexnow_key" value="<?php echo esc_attr( (string) ( $seo_settings['indexnow_key'] ?? '' ) ); ?>" />
					</div>
					<div class="wpst-form-row">
						<label>站外链接白名单域名（不加 nofollow，逗号或换行分隔）</label>
						<input type="text" name="ext_links_whitelist" value="<?php echo esc_attr( (string) ( $seo_settings['ext_links_whitelist'] ?? '' ) ); ?>" />
					</div>
				</div>
				<div class="wpst-form-row">
					<label>自定义虚拟 <code>robots.txt</code> 内容（留空则保持 WordPress 默认并自动附加 Sitemap）</label>
					<textarea name="custom_robots_txt" rows="4" class="large-text code"><?php echo esc_textarea( (string) ( $seo_settings['custom_robots_txt'] ?? '' ) ); ?></textarea>
				</div>
				<div class="wpst-actions">
					<button type="submit" class="button button-primary">保存全部 SEO 设置</button>
					<button type="button" class="button" id="wpst-import-rm-redirects">从旧 Rank Math 重定向表一键导入规则</button>
				</div>
			</form>
		</div>
	<?php endif; ?>
</div>
