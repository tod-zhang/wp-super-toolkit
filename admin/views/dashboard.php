<?php
/**
 * Unified Simplified Chinese Admin Dashboard Views.
 *
 * Layout: in-page sidebar navigation + content area, toggle-switch settings rows,
 * and a floating save bar that appears only when a settings form has unsaved changes.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This view is included from WPST_Admin::render_page(): its variables are locals of that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$tabs = array(
	'overview'    => array( 'slug' => 'wp-super-toolkit', 'label' => '总览', 'icon' => 'grid', 'modules' => array() ),
	/* wpst-github-only:start */
	'snippets'    => array( 'slug' => 'wp-super-toolkit-snippets', 'label' => '代码片段', 'icon' => 'code', 'modules' => array( 'code_snippets' ) ),
	/* wpst-github-only:end */
	'redirection' => array( 'slug' => 'wp-super-toolkit-redirection', 'label' => '重定向与 404', 'icon' => 'redirect', 'modules' => array( 'redirection' ) ),
	'seo'         => array( 'slug' => 'wp-super-toolkit-seo', 'label' => '基础 SEO', 'icon' => 'search', 'modules' => array( 'seo' ) ),
	'content'     => array( 'slug' => 'wp-super-toolkit-content', 'label' => '修改时间与特色图', 'icon' => 'file', 'modules' => array( 'last_modified', 'auto_featured_image' ) ),
	'images'      => array( 'slug' => 'wp-super-toolkit-images', 'label' => '图片优化', 'icon' => 'image', 'modules' => array( 'image_optimizer' ) ),
	'performance' => array( 'slug' => 'wp-super-toolkit-performance', 'label' => '性能与缓存', 'icon' => 'zap', 'modules' => array( 'performance' ) ),
	'antispam'    => array( 'slug' => 'wp-super-toolkit-antispam', 'label' => '反垃圾评论', 'icon' => 'message', 'modules' => array( 'antispam' ) ),
	'security'    => array( 'slug' => 'wp-super-toolkit-security', 'label' => '安全防护', 'icon' => 'shield', 'modules' => array( 'security' ) ),
	'settings'    => array( 'slug' => 'wp-super-toolkit-settings', 'label' => '设置与更新', 'icon' => 'sliders', 'modules' => array() ),
);

/**
 * Inline stroke icons (decorative; always aria-hidden).
 */
$wpst_icon = static function ( string $name, string $class = '' ): string {
	$paths = array(
		'grid'     => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
		'code'     => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>',
		'redirect' => '<polyline points="15 14 20 9 15 4"/><path d="M4 20v-7a4 4 0 0 1 4-4h12"/>',
		'file'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
		'image'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5L5 21"/>',
		'zap'      => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
		'sliders'  => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
		'alert'    => '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
		'shield'   => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
		'refresh'  => '<polyline points="23 4 23 10 17 10"/><path d="M20.5 15a9 9 0 1 1-2.1-9.4L23 10"/>',
		'trash'    => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>',
		'plus'     => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
		'upload'   => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
		'search'   => '<circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
		'arrow'    => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
		'x'        => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
		'message'  => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
		'database' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
	);
	$inner = $paths[ $name ] ?? '';
	return '<svg class="wpst-icon ' . esc_attr( $class ) . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $inner . '</svg>';
};

/**
 * Toggle switch bound to a settings field.
 */
$wpst_switch = static function ( string $name, bool $checked, string $label ): string {
	return '<label class="wpst-switch"><input type="checkbox" name="' . esc_attr( $name ) . '" ' . checked( $checked, true, false ) . ' aria-label="' . esc_attr( $label ) . '" /><span class="wpst-switch-track" aria-hidden="true"></span></label>';
};

/**
 * One "label + description | switch" settings row.
 */
$wpst_toggle_row = static function ( string $name, bool $checked, string $title, string $desc = '', string $badge = '', string $risk = '' ) use ( $wpst_switch ): void {
	$allowed = array(
		'code'   => array(),
		'strong' => array(),
		'a'      => array( 'href' => array(), 'target' => array(), 'rel' => array() ),
		'span'   => array( 'class' => array() ),
	);
	echo '<div class="wpst-row">';
	echo '<div class="wpst-row-label"><strong>' . wp_kses( $title, $allowed ) . ( $badge ? ' ' . wp_kses( $badge, $allowed ) : '' ) . '</strong>';
	if ( '' !== $desc ) {
		echo '<span>' . wp_kses( $desc, $allowed ) . '</span>';
	}
	if ( '' !== $risk ) {
		echo '<span class="wpst-risk"><span aria-hidden="true">⚠</span> ' . wp_kses( $risk, $allowed ) . '</span>';
	}
	echo '</div>';
	echo $wpst_switch( $name, $checked, wp_strip_all_tags( $title ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside closure.
	echo '</div>';
};

$wpst_badge = static function ( string $text, string $tone = 'neutral' ): string {
	return '<span class="wpst-badge is-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
};

/**
 * Module on/off card shown at the top of a module page; saves instantly like the overview switches.
 */
$wpst_module_card = static function ( string $key, string $title, string $desc, string $risk = '' ) use ( $modules_settings, $wpst_switch, $wpst_badge ): void {
	$on      = ! empty( $modules_settings[ $key ] );
	$allowed = array( 'code' => array(), 'strong' => array() );
	echo '<form class="wpst-card wpst-modules-form wpst-module-card' . ( $on ? ' is-on' : '' ) . '" data-group="modules">';
	echo '<div class="wpst-row">';
	echo '<div class="wpst-row-label"><strong>' . esc_html( $title ) . ' <span class="wpst-module-badge">' . $wpst_badge( $on ? '运行中' : '未启用', $on ? 'success' : 'neutral' ) . '</span></strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes internally.
	echo '<span>' . wp_kses( $desc, $allowed ) . '</span>';
	if ( '' !== $risk ) {
		echo '<span class="wpst-risk"><span aria-hidden="true">⚠</span> ' . wp_kses( $risk, $allowed ) . '</span>';
	}
	echo '</div>';
	echo $wpst_switch( $key, $on, $title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside closure.
	echo '</div></form>';
};

$is_module_on = static function ( array $keys ) use ( $modules_settings ): ?bool {
	if ( empty( $keys ) ) {
		return null;
	}
	foreach ( $keys as $k ) {
		if ( ! empty( $modules_settings[ $k ] ) ) {
			return true;
		}
	}
	return false;
};

$page_url = static function ( string $tab ) use ( $tabs ): string {
	return isset( $tabs[ $tab ] ) ? admin_url( 'admin.php?page=' . $tabs[ $tab ]['slug'] ) : admin_url( 'admin.php?page=wp-super-toolkit' );
};

// Shared status figures.
$perf_page_cache_on = ! empty( $perf_settings['page_cache'] );
$wp_cache_on        = ! empty( $cache_stats['wp_cache_defined'] );
$dropin_on          = ! empty( $cache_stats['advanced_cache_active'] );
$perf_flags         = array( 'page_cache', 'mobile_cache', 'minify_html', 'minify_css', 'async_css', 'rucss_enabled', 'minify_js', 'defer_js', 'delay_js', 'lazyload_images', 'lazyload_iframes', 'hero_fetchpriority', 'youtube_facade', 'add_image_dims', 'disable_emojis', 'disable_embeds', 'remove_dashicons', 'load_used_block_css', 'disable_jquery_migrate', 'preload_hover_links', 'cdn_enabled', 'self_host_google_fonts', 'local_analytics', 'self_host_assets', 'self_host_gravatars', 'font_display_swap', 'preload_fonts_auto' );
$perf_on_count      = 0;
foreach ( $perf_flags as $flag ) {
	if ( ! empty( $perf_settings[ $flag ] ) ) {
		++$perf_on_count;
	}
}
$img_total = (int) ( $img_stats['total_images'] ?? 0 );
$img_done  = (int) ( $img_stats['optimized_images'] ?? 0 );
$img_pct   = $img_total > 0 ? (int) round( $img_done / $img_total * 100 ) : 0;

$nav_sections = array(
	''     => array( 'overview' ),
	'功能模块' => array( 'snippets', 'redirection', 'seo', 'content', 'images', 'performance', 'antispam', 'security' ),
	'系统'   => array( 'settings' ),
);
?>
<div class="wrap wpst-wrap">
<div class="wpst-app">

	<aside class="wpst-sidebar">
		<div class="wpst-sidebar-inner">
		<a class="wpst-brand" href="<?php echo esc_url( $page_url( 'overview' ) ); ?>">
			<span class="wpst-brand-mark"><?php echo $wpst_icon( 'zap' ); // phpcs:ignore ?></span>
			<span class="wpst-brand-text">
				<strong>WP Super Toolkit</strong>
				<span>超级工具箱 · v<?php echo esc_html( WPST_VERSION ); ?></span>
			</span>
		</a>

		<nav class="wpst-nav" aria-label="超级工具箱导航">
			<?php foreach ( $nav_sections as $heading => $keys ) : ?>
				<?php
				$keys = array_values( array_filter( $keys, static fn( $k ) => isset( $tabs[ $k ] ) ) );
				if ( empty( $keys ) ) {
					continue;
				}
				?>
				<?php if ( '' !== $heading ) : ?>
					<div class="wpst-nav-heading"><?php echo esc_html( $heading ); ?></div>
				<?php endif; ?>
				<?php foreach ( $keys as $key ) : ?>
					<?php $state = $is_module_on( $tabs[ $key ]['modules'] ); ?>
					<a href="<?php echo esc_url( $page_url( $key ) ); ?>" class="wpst-nav-item <?php echo $active_tab === $key ? 'is-active' : ''; ?>" <?php echo $active_tab === $key ? 'aria-current="page"' : ''; ?>>
						<?php echo $wpst_icon( $tabs[ $key ]['icon'] ); // phpcs:ignore ?>
						<span><?php echo esc_html( $tabs[ $key ]['label'] ); ?></span>
						<?php if ( null !== $state ) : ?>
							<span class="wpst-nav-dot <?php echo $state ? 'is-on' : ''; ?>" data-modules="<?php echo esc_attr( implode( ',', $tabs[ $key ]['modules'] ) ); ?>" title="<?php echo $state ? '已启用' : '已停用'; ?>"></span>
							<span class="screen-reader-text"><?php echo $state ? '（已启用）' : '（已停用）'; ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</nav>

		<?php /* wpst-github-only:start */ ?>
		<?php if ( isset( $tabs['snippets'] ) ) : ?>
		<div class="wpst-side-card">
			<div class="wpst-side-card-title"><?php echo $wpst_icon( 'shield' ); // phpcs:ignore ?>代码片段安全模式</div>
			<p>片段导致白屏或报错时，用此入口临时停用所有 PHP 片段。</p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-super-toolkit-snippets&snippets-safe-mode=1' ) ); ?>">进入安全模式</a>
		</div>
		<?php endif; ?>
		<?php /* wpst-github-only:end */ ?>
		</div>
	</aside>

	<main class="wpst-main">
		<div class="wpst-container <?php echo 'performance' === $active_tab || 'content' === $active_tab || 'images' === $active_tab || 'antispam' === $active_tab || 'security' === $active_tab || 'seo' === $active_tab || 'settings' === $active_tab ? 'is-narrow' : ''; ?>">
		<hr class="wp-header-end" />

	<?php if ( 'overview' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">总览</h1>
				<p class="wpst-lead">站点运行状态一览，并按需开启或关闭各功能模块。</p>
			</div>
			<?php if ( isset( $loader->modules['page_cache'] ) ) : ?>
			<div class="wpst-head-actions">
				<button type="button" class="wpst-btn wpst-cache-btn" data-act="preload"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>预加载缓存</button>
				<?php if ( isset( $loader->modules['preloader'] ) ) : ?><button type="button" class="wpst-btn wpst-cache-btn" data-act="purge_preload"><?php echo $wpst_icon( 'zap' ); // phpcs:ignore ?>清除并预加载</button><?php endif; ?>
				<button type="button" class="wpst-btn is-primary wpst-cache-btn" data-act="purge_all"><?php echo $wpst_icon( 'trash' ); // phpcs:ignore ?>清除全部缓存</button>
			</div>
			<?php endif; ?>
		</header>

		<?php if ( $perf_page_cache_on && ! $wp_cache_on ) : ?>
			<div class="wpst-alert is-warning" role="status">
				<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
				<span><strong>页面缓存尚未生效：</strong>wp-config.php 中未开启 <code>WP_CACHE</code>，请添加 <code>define( 'WP_CACHE', true );</code></span>
				<a href="<?php echo esc_url( $page_url( 'performance' ) ); ?>">前往性能设置</a>
			</div>
		<?php endif; ?>

		<section class="wpst-stats" aria-label="站点状态">
			<div class="wpst-stat">
				<div class="wpst-stat-top">
					<span>页面缓存</span>
					<?php
					if ( $perf_page_cache_on && $wp_cache_on && $dropin_on ) {
						echo $wpst_badge( '运行中', 'success' ); // phpcs:ignore
					} elseif ( $perf_page_cache_on ) {
						echo $wpst_badge( '待生效', 'warning' ); // phpcs:ignore
					} else {
						echo $wpst_badge( '未启用', 'neutral' ); // phpcs:ignore
					}
					?>
				</div>
				<div class="wpst-stat-value"><?php echo esc_html( (string) ( $cache_stats['files'] ?? 0 ) ); ?> <small>个页面 · <?php echo esc_html( size_format( (int) ( $cache_stats['bytes'] ?? 0 ) ) ?: '0 B' ); ?></small></div>
				<div class="wpst-stat-foot">Drop-in <?php echo $dropin_on ? '已部署' : '未部署'; ?> · WP_CACHE <?php echo $wp_cache_on ? '已开启' : '未开启'; ?></div>
			</div>
			<div class="wpst-stat">
				<div class="wpst-stat-top">
					<span>图片优化</span>
					<?php echo $wpst_badge( '节省 ' . (string) ( $img_stats['percent_saved'] ?? 0 ) . '%', $img_done > 0 ? 'success' : 'neutral' ); // phpcs:ignore ?>
				</div>
				<div class="wpst-stat-value"><?php echo esc_html( (string) $img_done ); ?> <small>/ <?php echo esc_html( (string) $img_total ); ?> 张已优化</small></div>
				<div class="wpst-meter" role="img" aria-label="已优化 <?php echo esc_attr( (string) $img_pct ); ?>%"><span style="width: <?php echo esc_attr( (string) $img_pct ); ?>%"></span></div>
			</div>
			<div class="wpst-stat">
				<div class="wpst-stat-top">
					<span>缺少特色图</span>
					<?php echo $wpst_badge( '文章 + 页面', 'neutral' ); // phpcs:ignore ?>
				</div>
				<div class="wpst-stat-value"><?php echo esc_html( (string) $missing_thumb ); ?> <small>篇</small></div>
				<div class="wpst-stat-foot"><a class="wpst-link" href="<?php echo esc_url( $page_url( 'content' ) ); ?>">一键批量补全<?php echo $wpst_icon( 'arrow', 'is-sm' ); // phpcs:ignore ?></a></div>
			</div>
			<div class="wpst-stat">
				<div class="wpst-stat-top">
					<span>运行环境</span>
					<?php echo $wpst_badge( (string) ( $img_caps['preferred'] ?? 'GD' ), 'neutral' ); // phpcs:ignore ?>
				</div>
				<div class="wpst-stat-value is-sm">PHP <?php echo esc_html( PHP_VERSION ); ?></div>
				<div class="wpst-badges">
					<?php echo $wpst_badge( ! empty( $img_caps['webp'] ) ? 'WebP 可用' : 'WebP 不可用', ! empty( $img_caps['webp'] ) ? 'success' : 'danger' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( ! empty( $img_caps['avif'] ) ? 'AVIF 可用' : 'AVIF 不可用', ! empty( $img_caps['avif'] ) ? 'success' : 'neutral' ); // phpcs:ignore ?>
				</div>
			</div>
		</section>

		<section class="wpst-section" aria-labelledby="wpst-mods-h">
			<div class="wpst-section-head">
				<h2 id="wpst-mods-h">功能模块</h2>
				<span>开关即时生效，无需另外保存</span>
			</div>
			<form id="wpst-form-modules" class="wpst-modules-form" data-group="modules">
				<div class="wpst-module-grid">
					<?php
					$module_cards = array(
						/* wpst-github-only:start */
						'code_snippets'       => array( 'title' => '代码片段', 'icon' => 'code', 'tab' => 'snippets', 'desc' => '管理 PHP / HTML / CSS / JS 片段，兼容 Code Snippets 数据表与 REST API，内置安全模式。' ),
						/* wpst-github-only:end */
						'redirection'         => array( 'title' => '重定向与 404', 'icon' => 'redirect', 'tab' => 'redirection', 'desc' => '301/302 规则、正则匹配与 404 监控，兼容 Redirection 数据表与 REST API。' ),
						'seo'                 => array( 'title' => '基础 SEO', 'icon' => 'search', 'tab' => 'seo', 'desc' => '标题、描述、robots、Canonical、社交 Meta 与站长验证，读写 Rank Math 原有数据。' ),
						'last_modified'       => array( 'title' => '最后修改时间', 'icon' => 'file', 'tab' => 'content', 'desc' => '在文章中显示更新时间，兼容原版短代码与模板函数，并输出 dateModified。' ),
						'auto_featured_image' => array( 'title' => '自动特色图', 'icon' => 'image', 'tab' => 'content', 'desc' => '未设置特色图时自动提取正文第一张图片，支持一键批量补全历史文章。' ),
						'image_optimizer'     => array( 'title' => '图片优化', 'icon' => 'image', 'tab' => 'images', 'desc' => '本地智能压缩，自动生成 WebP / AVIF，可备份并一键还原原图。' ),
						'performance'         => array( 'title' => '性能与缓存', 'icon' => 'zap', 'tab' => 'performance', 'desc' => '静态页面缓存、CSS/JS 优化、延迟 JS、懒加载与数据库清理。' ),
						'antispam'            => array( 'title' => '反垃圾评论', 'icon' => 'message', 'tab' => 'antispam', 'desc' => '本机运行的蜜罐、关闭 Pingback 与可选规则，无需 API 密钥。' ),
						'security'            => array( 'title' => '安全防护', 'icon' => 'shield', 'tab' => 'security', 'desc' => '隐藏版本号、模糊登录错误、安全响应头；登录次数限制等进阶防护可按需开启。' ),
					);
					foreach ( $module_cards as $mkey => $card ) :
						if ( ! isset( $tabs[ $card['tab'] ] ) ) {
							continue;
						}
						$on = ! empty( $modules_settings[ $mkey ] );
						?>
						<div class="wpst-module <?php echo $on ? 'is-on' : ''; ?>">
							<div class="wpst-module-body">
								<span class="wpst-module-icon"><?php echo $wpst_icon( $card['icon'] ); // phpcs:ignore ?></span>
								<div class="wpst-module-text">
									<strong><?php echo esc_html( $card['title'] ); ?></strong>
									<span><?php echo esc_html( $card['desc'] ); ?></span>
								</div>
								<?php echo $wpst_switch( $mkey, $on, '启用' . $card['title'] ); // phpcs:ignore ?>
							</div>
							<div class="wpst-module-foot">
								<span class="wpst-module-state"><?php echo $on ? '已启用' : '已停用'; ?></span>
								<a class="wpst-link" href="<?php echo esc_url( $page_url( $card['tab'] ) ); ?>">设置<?php echo $wpst_icon( 'arrow', 'is-sm' ); // phpcs:ignore ?></a>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</form>
		</section>

		<div class="wpst-note">
			<?php echo $wpst_icon( 'shield' ); // phpcs:ignore ?>
			<span>数据安全：卸载本插件<strong>不会删除</strong> <?php /* wpst-github-only:start */ ?><code>wp_snippets</code>、<?php /* wpst-github-only:end */ ?><code>wp_redirection_*</code> 数据表。兼容的 REST API 地址可在「设置与更新」中查看。</span>
			<a href="<?php echo esc_url( $page_url( 'settings' ) ); ?>">查看详情</a>
		</div>

	<?php elseif ( 'settings' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">设置与更新</h1>
				<p class="wpst-lead">通用选项、插件更新与兼容接口信息。</p>
			</div>
		</header>

		<form id="wpst-form-general" class="wpst-settings-form" data-group="general">
			<section class="wpst-card">
				<div class="wpst-card-head"><h2>通用</h2></div>
				<?php $wpst_toggle_row( 'cleanup_on_uninstall', ! empty( $general_settings['cleanup_on_uninstall'] ), '卸载时清理插件配置', '删除本插件自己的选项与缓存入口；不会影响 snippets、redirection 数据表。' ); ?>
			</section>

			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>自动更新邮件通知</h2>
					<p>WordPress 自动更新后默认会给管理员发邮件，可按类型关闭；只影响自动更新通知邮件，不影响更新本身。</p>
				</div>
				<?php $wpst_toggle_row( 'disable_core_update_email', ! empty( $general_settings['disable_core_update_email'] ?? true ), '关闭 WordPress 核心更新邮件', '核心自动更新成功、或有新版本可手动更新时不再发信。' ); ?>
				<?php $wpst_toggle_row( 'disable_plugin_update_email', ! empty( $general_settings['disable_plugin_update_email'] ?? true ), '关闭插件更新邮件' ); ?>
				<?php $wpst_toggle_row( 'disable_theme_update_email', ! empty( $general_settings['disable_theme_update_email'] ?? true ), '关闭主题更新邮件' ); ?>
				<?php $wpst_toggle_row( 'update_email_on_failure', ! empty( $general_settings['update_email_on_failure'] ?? true ), '更新失败时仍然发送', '已关闭的类型若更新失败，照常发邮件提醒，方便及时处理。' ); ?>
			</section>

			<?php /* wpst-github-only:start */ ?>
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>GitHub 自动更新</h2>
					<p>绑定仓库后，「插件」页面会像官方插件一样收到新版本并支持一键升级。</p>
				</div>
				<?php $wpst_toggle_row( 'auto_update_self', isset( $loader->modules['github_updater'] ) && $loader->modules['github_updater']->is_auto_update_enabled(), '自动安装新版本', '开启后每小时检查一次 GitHub，发现新版本会在后台自动安装，无需手动点击更新。与「插件」页面的「启用自动更新」是同一个开关。' ); ?>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-gh-repo">GitHub 仓库</label><span>格式：owner/repo</span></div>
					<input type="text" id="wpst-gh-repo" class="wpst-input is-wide" name="github_repo" value="<?php echo esc_attr( (string) ( $general_settings['github_repo'] ?? 'tod-zhang/wp-super-toolkit' ) ); ?>" placeholder="tod-zhang/wp-super-toolkit" />
				</div>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-gh-token">只读 Token</label><span>私有仓库必填，仅需 Contents: Read-only 权限；公开仓库可留空。</span></div>
					<input type="password" id="wpst-gh-token" class="wpst-input is-wide" name="github_token" value="<?php echo esc_attr( (string) ( $general_settings['github_token'] ?? '' ) ); ?>" placeholder="<?php echo defined( 'WPST_GITHUB_TOKEN' ) ? '已通过 wp-config.php 常量配置' : 'github_pat_...'; ?>" autocomplete="new-password" />
				</div>
				<div class="wpst-row">
					<div class="wpst-row-label"><strong>当前版本 v<?php echo esc_html( WPST_VERSION ); ?></strong><span id="wpst-gh-update-status">点击右侧按钮立即检查是否有新版本。</span></div>
					<div class="wpst-head-actions">
						<button type="button" class="wpst-btn" id="wpst-check-gh-update"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>检查新版本</button>
						<button type="button" class="wpst-btn is-primary" id="wpst-run-gh-update" hidden>立即更新</button>
					</div>
				</div>
			</section>
			<?php /* wpst-github-only:end */ ?>
		</form>

		<section class="wpst-card">
			<div class="wpst-card-head">
				<h2>兼容接口</h2>
				<p>停用原插件后，这些 REST API 地址与数据表由本插件无缝接管。</p>
			</div>
			<dl class="wpst-kv">
				<?php /* wpst-github-only:start */ ?>
				<?php if ( isset( $tabs['snippets'] ) ) : ?>
				<div><dt>代码片段 REST API</dt><dd><code><?php echo esc_html( rest_url( 'code-snippets/v1/snippets' ) ); ?></code></dd></div>
				<?php endif; ?>
				<?php /* wpst-github-only:end */ ?>
				<div><dt>重定向 REST API</dt><dd><code><?php echo esc_html( rest_url( 'redirection/v1/redirect' ) ); ?></code></dd></div>
				<div><dt>卸载保护</dt><dd>卸载本插件时不会删除 <?php /* wpst-github-only:start */ ?><code>wp_snippets</code>、<?php /* wpst-github-only:end */ ?><code>wp_redirection_*</code> 数据表。</dd></div>
			</dl>
		</section>

	<?php /* wpst-github-only:start */ ?>
	<?php elseif ( 'snippets' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">代码片段</h1>
				<p class="wpst-lead" id="wpst-snippets-summary">管理 PHP / HTML / CSS / JS 片段。PHP 片段出错时会自动停用。</p>
			</div>
			<div class="wpst-head-actions">
				<button type="button" class="wpst-btn" id="wpst-snippet-import-btn"><?php echo $wpst_icon( 'upload' ); // phpcs:ignore ?>导入 JSON</button>
				<input type="file" id="wpst-snippet-import-file" accept="application/json,.json" hidden />
				<button type="button" class="wpst-btn is-primary" id="wpst-snippet-new"><?php echo $wpst_icon( 'plus' ); // phpcs:ignore ?>新建片段</button>
			</div>
		</header>

		<?php $wpst_module_card( 'code_snippets', '启用代码片段', '执行已启用的 PHP / HTML / CSS / JS 片段。停用后所有片段都不会运行，数据保留。' ); ?>

		<div class="wpst-toolbar">
			<label class="wpst-search">
				<?php echo $wpst_icon( 'search' ); // phpcs:ignore ?>
				<span class="screen-reader-text">搜索片段</span>
				<input type="search" id="wpst-snippet-search" placeholder="搜索名称、描述或标签" />
			</label>
			<div class="wpst-chips" id="wpst-snippet-filters" role="group" aria-label="按类型筛选">
				<button type="button" class="wpst-chip is-active" data-filter="all" aria-pressed="true">全部</button>
				<button type="button" class="wpst-chip" data-filter="php" aria-pressed="false">PHP</button>
				<button type="button" class="wpst-chip" data-filter="html" aria-pressed="false">HTML</button>
				<button type="button" class="wpst-chip" data-filter="css" aria-pressed="false">CSS</button>
				<button type="button" class="wpst-chip" data-filter="js" aria-pressed="false">JS</button>
			</div>
		</div>

		<div class="wpst-table-wrap">
			<table class="wpst-table" id="wpst-snippets-table">
				<thead>
					<tr>
						<th class="col-switch">启用</th>
						<th>名称</th>
						<th class="col-scope">运行位置</th>
						<th class="col-num">优先级</th>
						<th class="col-actions"><span class="screen-reader-text">操作</span></th>
					</tr>
				</thead>
				<tbody><tr><td colspan="5" class="wpst-empty">正在加载代码片段…</td></tr></tbody>
			</table>
		</div>

		<div class="wpst-drawer" id="wpst-snippet-editor-card" hidden>
			<div class="wpst-drawer-backdrop" data-close="1"></div>
			<div class="wpst-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="wpst-snippet-editor-title">
				<form id="wpst-snippet-form" class="wpst-drawer-form">
					<div class="wpst-drawer-head">
						<h2 id="wpst-snippet-editor-title">新建代码片段</h2>
						<button type="button" class="wpst-icon-btn" id="wpst-snippet-close" aria-label="关闭"><?php echo $wpst_icon( 'x' ); // phpcs:ignore ?></button>
					</div>
					<div class="wpst-drawer-body">
						<input type="hidden" id="wpst-snippet-id" value="0" />
						<div class="wpst-field">
							<label for="wpst-snippet-name">片段名称</label>
							<input type="text" id="wpst-snippet-name" class="wpst-input" required placeholder="例如：禁用 XML-RPC" />
						</div>
						<div class="wpst-field-grid">
							<div class="wpst-field">
								<label for="wpst-snippet-scope">运行位置</label>
								<select id="wpst-snippet-scope" class="wpst-input">
									<optgroup label="PHP">
										<option value="global">全局运行</option>
										<option value="front-end">仅前端</option>
										<option value="admin">仅后台</option>
										<option value="single-use">单次手动执行</option>
									</optgroup>
									<optgroup label="HTML">
										<option value="content">内容短代码 [code_snippet]</option>
										<option value="head-content">页头 HTML</option>
										<option value="footer-content">页脚 HTML</option>
									</optgroup>
									<optgroup label="CSS">
										<option value="site-css">前端 CSS</option>
										<option value="admin-css">后台 CSS</option>
									</optgroup>
									<optgroup label="JavaScript">
										<option value="site-head-js">页头 JS</option>
										<option value="site-footer-js">页脚 JS</option>
									</optgroup>
								</select>
							</div>
							<div class="wpst-field">
								<label for="wpst-snippet-priority">优先级</label>
								<input type="number" id="wpst-snippet-priority" class="wpst-input" value="10" />
							</div>
						</div>
						<div class="wpst-field">
							<label for="wpst-snippet-desc">描述</label>
							<input type="text" id="wpst-snippet-desc" class="wpst-input" />
						</div>
						<div class="wpst-field">
							<label for="wpst-snippet-tags">标签 <small>逗号分隔</small></label>
							<input type="text" id="wpst-snippet-tags" class="wpst-input" placeholder="seo, security" />
						</div>
						<div class="wpst-field wpst-field-code">
							<label for="wpst-snippet-code">代码</label>
							<textarea id="wpst-snippet-code" rows="14" class="wpst-textarea is-code"></textarea>
						</div>
					</div>
					<div class="wpst-drawer-foot">
						<label class="wpst-inline-switch">
							<span class="wpst-switch"><input type="checkbox" id="wpst-snippet-active" /><span class="wpst-switch-track" aria-hidden="true"></span></span>
							保存后启用
						</label>
						<div class="wpst-head-actions">
							<button type="button" class="wpst-btn" id="wpst-snippet-cancel">取消</button>
							<button type="submit" class="wpst-btn is-primary">保存片段</button>
						</div>
					</div>
				</form>
			</div>
		</div>

	<?php /* wpst-github-only:end */ ?>
	<?php elseif ( 'redirection' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">重定向与 404</h1>
				<p class="wpst-lead">管理跳转规则、查看触发日志与 404 错误。</p>
			</div>
		</header>

		<?php $wpst_module_card( 'redirection', '启用重定向与 404', '按规则跳转并记录 404。停用后规则不再生效，数据保留。' ); ?>

		<nav class="wpst-tabs" id="wpst-redir-subtabs" aria-label="重定向分区">
			<button type="button" class="wpst-tab is-active" data-sub="rules">重定向规则</button>
			<button type="button" class="wpst-tab" data-sub="groups">分组</button>
			<button type="button" class="wpst-tab" data-sub="logs">触发日志</button>
			<button type="button" class="wpst-tab" data-sub="404">404 监控</button>
			<button type="button" class="wpst-tab" data-sub="io">导入 / 导出</button>
		</nav>

		<div class="wpst-redir-pane" data-pane="rules">
			<section class="wpst-card">
				<div class="wpst-card-head"><h2 id="wpst-redir-form-title">添加重定向</h2></div>
				<form id="wpst-redir-form" class="wpst-redir-form">
					<input type="hidden" id="wpst-redir-id" value="0" />
					<div class="wpst-field">
						<label for="wpst-redir-url">源 URL</label>
						<input type="text" id="wpst-redir-url" class="wpst-input" placeholder="/old-page/ 或 ^/blog/(.*)" required />
					</div>
					<div class="wpst-field">
						<label for="wpst-redir-target">目标 URL</label>
						<input type="text" id="wpst-redir-target" class="wpst-input" placeholder="/new-page/ 或 /posts/$1" required />
					</div>
					<div class="wpst-field">
						<label for="wpst-redir-code">状态码</label>
						<select id="wpst-redir-code" class="wpst-input">
							<option value="301">301 永久</option>
							<option value="302">302 临时</option>
							<option value="307">307 临时</option>
							<option value="308">308 永久</option>
							<option value="410">410 已删除</option>
						</select>
					</div>
					<div class="wpst-field">
						<label for="wpst-redir-query">查询参数</label>
						<select id="wpst-redir-query" class="wpst-input">
							<option value="exact">精确匹配</option>
							<option value="ignore">忽略</option>
							<option value="pass">透传至目标</option>
						</select>
					</div>
					<label class="wpst-inline-switch wpst-redir-regex">
						<span class="wpst-switch"><input type="checkbox" id="wpst-redir-regex" /><span class="wpst-switch-track" aria-hidden="true"></span></span>
						正则
					</label>
					<div class="wpst-redir-submit">
						<button type="button" class="wpst-btn" id="wpst-redir-reset" hidden>取消编辑</button>
						<button type="submit" class="wpst-btn is-primary" id="wpst-redir-submit"><?php echo $wpst_icon( 'plus' ); // phpcs:ignore ?>添加</button>
					</div>
				</form>
			</section>

			<div class="wpst-table-wrap">
				<table class="wpst-table" id="wpst-redir-table">
					<thead>
						<tr>
							<th class="col-switch">启用</th>
							<th>源 URL</th>
							<th>目标 URL</th>
							<th class="col-num">状态码</th>
							<th class="col-num">命中</th>
							<th class="col-actions"><span class="screen-reader-text">操作</span></th>
						</tr>
					</thead>
					<tbody><tr><td colspan="6" class="wpst-empty">正在加载重定向规则…</td></tr></tbody>
				</table>
			</div>
		</div>

		<div class="wpst-redir-pane" data-pane="groups" hidden>
			<div class="wpst-table-wrap">
				<table class="wpst-table" id="wpst-groups-table">
					<thead><tr><th class="col-num">ID</th><th>分组名称</th><th>模块</th><th class="col-num">规则数</th><th class="col-num">状态</th></tr></thead>
					<tbody></tbody>
				</table>
			</div>
		</div>

		<div class="wpst-redir-pane" data-pane="logs" hidden>
			<div class="wpst-pane-head">
				<span>最近 50 条重定向触发记录</span>
				<button type="button" class="wpst-btn" id="wpst-clear-redir-logs"><?php echo $wpst_icon( 'trash' ); // phpcs:ignore ?>清空日志</button>
			</div>
			<div class="wpst-table-wrap">
				<table class="wpst-table" id="wpst-logs-table">
					<thead><tr><th>时间</th><th>请求 URL</th><th>跳转目标</th><th class="col-num">状态码</th><th>IP</th></tr></thead>
					<tbody></tbody>
				</table>
			</div>
		</div>

		<div class="wpst-redir-pane" data-pane="404" hidden>
			<div class="wpst-pane-head">
				<span>最近 50 条 404 记录，可一键为其添加重定向</span>
				<button type="button" class="wpst-btn" id="wpst-clear-404-logs"><?php echo $wpst_icon( 'trash' ); // phpcs:ignore ?>清空 404 日志</button>
			</div>
			<div class="wpst-table-wrap">
				<table class="wpst-table" id="wpst-404-table">
					<thead><tr><th>时间</th><th>404 URL</th><th>来源</th><th>IP</th><th class="col-actions"><span class="screen-reader-text">操作</span></th></tr></thead>
					<tbody></tbody>
				</table>
			</div>
		</div>

		<div class="wpst-redir-pane" data-pane="io" hidden>
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>导入 / 导出</h2>
					<p>导出结果显示在下方文本框；也可以粘贴 CSV 或 JSON 后导入到默认分组。</p>
				</div>
				<div class="wpst-card-body">
					<div class="wpst-head-actions">
						<button type="button" class="wpst-btn wpst-redir-export" data-format="json">导出 JSON</button>
						<button type="button" class="wpst-btn wpst-redir-export" data-format="csv">导出 CSV</button>
						<button type="button" class="wpst-btn wpst-redir-export" data-format="apache">导出 Apache</button>
						<button type="button" class="wpst-btn wpst-redir-export" data-format="nginx">导出 Nginx</button>
					</div>
					<label class="screen-reader-text" for="wpst-redir-io-text">导入导出内容</label>
					<textarea id="wpst-redir-io-text" rows="10" class="wpst-textarea is-code" placeholder="导出结果将显示在这里；也可以直接粘贴 CSV 或 JSON 内容后导入。"></textarea>
					<div><button type="button" class="wpst-btn is-primary" id="wpst-redir-import-btn"><?php echo $wpst_icon( 'upload' ); // phpcs:ignore ?>导入到默认分组</button></div>
				</div>
			</section>
		</div>

	<?php elseif ( 'content' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">修改时间与特色图</h1>
				<p class="wpst-lead">显示文章最后修改时间，并为缺图文章自动补全特色图片。</p>
			</div>
		</header>

		<form class="wpst-settings-form" data-group="last_modified">
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>最后修改时间</h2>
					<p>兼容原版 WP Last Modified Info 的短代码与模板函数。</p>
				</div>
				<?php $wpst_toggle_row( 'enabled', ! empty( $last_mod_settings['enabled'] ), '启用最后修改时间' ); ?>
				<div data-wpst-depends="enabled">
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-lm-pos">显示位置</label><span>选「仅手动」时用短代码 <code>[wpst-post-modified-info]</code><?php /* wpst-github-only:start */ ?>（或原版的 <code>[lmt-post-modified-info]</code>、模板函数）<?php /* wpst-github-only:end */ ?>输出。</span></div>
						<select id="wpst-lm-pos" name="position" class="wpst-input">
							<option value="before_content" <?php selected( $last_mod_settings['position'] ?? '', 'before_content' ); ?>>正文之前</option>
							<option value="after_content" <?php selected( $last_mod_settings['position'] ?? '', 'after_content' ); ?>>正文之后</option>
							<option value="replace_date" <?php selected( $last_mod_settings['position'] ?? '', 'replace_date' ); ?>>替换主题发布日期</option>
							<option value="manual" <?php selected( $last_mod_settings['position'] ?? '', 'manual' ); ?>>仅手动</option>
						</select>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-lm-fmt">时间格式</label></div>
						<div class="wpst-row-control">
							<select id="wpst-lm-fmt" name="time_format_mode" class="wpst-input">
								<option value="default" <?php selected( $last_mod_settings['time_format_mode'] ?? '', 'default' ); ?>>跟随站点日期格式</option>
								<option value="custom" <?php selected( $last_mod_settings['time_format_mode'] ?? '', 'custom' ); ?>>自定义 PHP 日期格式</option>
								<option value="human" <?php selected( $last_mod_settings['time_format_mode'] ?? '', 'human' ); ?>>相对时间（如：3 天前）</option>
							</select>
							<input type="text" name="custom_date_format" class="wpst-input" aria-label="自定义日期格式" data-wpst-show-when="time_format_mode=custom" value="<?php echo esc_attr( (string) ( $last_mod_settings['custom_date_format'] ?? WPST_Last_Modified::default_date_format() ) ); ?>" />
						</div>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-lm-gap">最小修改间隔</label><span>发布后在此时长内的修改不显示。</span></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-lm-gap" name="min_gap_minutes" class="wpst-input is-num" value="<?php echo esc_attr( (string) ( $last_mod_settings['min_gap_minutes'] ?? 60 ) ); ?>" /><span>分钟</span></div>
					</div>
					<div class="wpst-row is-stacked">
						<div class="wpst-row-label"><label for="wpst-lm-tpl">显示模板</label><span>可用变量：<code>%post_modified%</code>、<code>%post_published%</code>、<code>%author_name%</code></span></div>
						<input type="text" id="wpst-lm-tpl" name="template" class="wpst-input is-full" value="<?php echo esc_attr( (string) ( $last_mod_settings['template'] ?? '' ) ); ?>" />
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-lm-schema">结构化数据 dateModified</label><span>智能模式下若检测到 Yoast / AIOSEO 等会自动跳过，避免重复输出。</span></div>
						<select id="wpst-lm-schema" name="schema_mode" class="wpst-input">
							<option value="auto" <?php selected( $last_mod_settings['schema_mode'] ?? '', 'auto' ); ?>>智能防冲突</option>
							<option value="inline" <?php selected( $last_mod_settings['schema_mode'] ?? '', 'inline' ); ?>>始终输出 JSON-LD</option>
							<option value="off" <?php selected( $last_mod_settings['schema_mode'] ?? '', 'off' ); ?>>关闭</option>
						</select>
					</div>
					<?php $wpst_toggle_row( 'show_admin_column', ! empty( $last_mod_settings['show_admin_column'] ), '后台列表显示「最后修改」列', '在文章/页面列表中显示可排序的修改时间列与仪表盘小组件。' ); ?>
				</div>
			</section>
		</form>

		<form class="wpst-settings-form" data-group="auto_featured">
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>自动特色图</h2>
					<p>文章或页面未设置特色图时，自动提取正文第一张图片（支持古腾堡、经典编辑器、相册短代码与 Elementor）。</p>
				</div>
				<?php $wpst_toggle_row( 'enabled', ! empty( $auto_feat_settings['enabled'] ), '启用自动特色图' ); ?>
				<div data-wpst-depends="enabled">
					<?php $wpst_toggle_row( 'on_save', ! empty( $auto_feat_settings['on_save'] ), '保存时自动写入', '保存或发布文章时提取首图并设为特色图。' ); ?>
					<?php $wpst_toggle_row( 'runtime_fallback', ! empty( $auto_feat_settings['runtime_fallback'] ), '前端实时兜底', '尚未批量补全的历史文章，前端也会立即显示首图。' ); ?>
					<?php $wpst_toggle_row( 'sideload_external', ! empty( $auto_feat_settings['sideload_external'] ), '下载站外首图到媒体库', '会过滤低于最小尺寸的图片，避免把追踪像素当成特色图。' ); ?>
					<div data-wpst-depends="sideload_external" class="wpst-sub">
						<div class="wpst-field-grid">
							<div class="wpst-field"><label for="wpst-af-w">最小宽度 (px)</label><input type="number" id="wpst-af-w" name="min_width" class="wpst-input" value="<?php echo esc_attr( (string) ( $auto_feat_settings['min_width'] ?? 120 ) ); ?>" /></div>
							<div class="wpst-field"><label for="wpst-af-h">最小高度 (px)</label><input type="number" id="wpst-af-h" name="min_height" class="wpst-input" value="<?php echo esc_attr( (string) ( $auto_feat_settings['min_height'] ?? 120 ) ); ?>" /></div>
						</div>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-af-def">兜底默认图片</label><span>正文没有图片时使用的附件 ID，0 为不使用。</span></div>
						<input type="number" id="wpst-af-def" name="default_image_id" class="wpst-input is-num" value="<?php echo esc_attr( (string) ( $auto_feat_settings['default_image_id'] ?? 0 ) ); ?>" />
					</div>
				</div>
			</section>
		</form>

		<section class="wpst-card">
			<div class="wpst-card-head">
				<h2>批量补全历史文章</h2>
				<p>当前有 <strong><span id="wpst-missing-thumb-count"><?php echo esc_html( (string) $missing_thumb ); ?></span></strong> 篇已发布的文章/页面没有特色图片。</p>
			</div>
			<div class="wpst-card-body">
				<div class="wpst-progress" id="wpst-featured-progress" hidden><div class="wpst-progress-bar"></div></div>
				<p id="wpst-featured-log" class="wpst-log" aria-live="polite"></p>
				<div id="wpst-featured-skipped" class="wpst-log wpst-featured-skipped" hidden></div>
				<p class="wpst-log">批量任务在服务器后台运行，可以离开或刷新本页，回来后会自动显示进度。</p>
				<div><button type="button" class="wpst-btn is-primary" id="wpst-run-bulk-featured">扫描并批量补全</button></div>
			</div>
		</section>

	<?php elseif ( 'images' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">图片优化</h1>
				<div class="wpst-badges">
					<?php echo $wpst_badge( '引擎：' . (string) ( $img_caps['preferred'] ?? 'GD' ), 'neutral' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( ! empty( $img_caps['webp'] ) ? 'WebP 可用 · ' . (string) ( $img_caps['webp_engine'] ?? '' ) : 'WebP 不可用', ! empty( $img_caps['webp'] ) ? 'success' : 'danger' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( ! empty( $img_caps['avif'] ) ? 'AVIF 可用 · ' . (string) ( $img_caps['avif_engine'] ?? '' ) : 'AVIF 不可用', ! empty( $img_caps['avif'] ) ? 'success' : 'neutral' ); // phpcs:ignore ?>
				</div>
			</div>
		</header>

		<?php $wpst_module_card( 'image_optimizer', '启用图片优化', '上传时自动压缩并生成 WebP / AVIF。停用后已优化的图片保持不变。' ); ?>

		<section class="wpst-card">
			<div class="wpst-card-head">
				<h2>媒体库批量优化</h2>
			</div>
			<div class="wpst-card-body">
				<div class="wpst-mini-stats">
					<div><span>总图片</span><strong id="wpst-img-total"><?php echo esc_html( (string) $img_total ); ?></strong></div>
					<div><span>已优化</span><strong id="wpst-img-done"><?php echo esc_html( (string) $img_done ); ?></strong></div>
					<div><span>待优化</span><strong id="wpst-img-pending"><?php echo esc_html( (string) ( $img_stats['pending_images'] ?? 0 ) ); ?></strong></div>
					<div><span>已节省</span><strong id="wpst-img-saved"><?php echo esc_html( size_format( (int) ( $img_stats['saved_bytes'] ?? 0 ) ) ?: '0 B' ); ?></strong></div>
				</div>
				<div class="wpst-progress" id="wpst-img-progress" hidden><div class="wpst-progress-bar"></div></div>
				<p id="wpst-img-bulk-log" class="wpst-log" aria-live="polite"></p>
				<p class="wpst-log">批量任务在服务器后台运行，可以离开或刷新本页，回来后会自动显示进度。</p>
				<div class="wpst-head-actions">
					<button type="button" class="wpst-btn is-primary" id="wpst-run-bulk-images" data-running="<?php echo ! empty( $img_bulk_running ) ? '1' : '0'; ?>">开始批量优化</button>
					<button type="button" class="wpst-btn" id="wpst-stop-bulk-images" hidden>暂停</button>
				</div>
			</div>
		</section>

		<form class="wpst-settings-form" data-group="image_opt">
			<section class="wpst-card">
				<div class="wpst-card-head"><h2>压缩方式</h2></div>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-img-mode">压缩级别</label><span>智能模式按图片纹理、色彩和透明通道自动选择压缩率。</span></div>
					<select id="wpst-img-mode" name="mode" class="wpst-input">
						<option value="smart" <?php selected( $img_opt_settings['mode'] ?? '', 'smart' ); ?>>智能自适应（推荐）</option>
						<option value="lossless" <?php selected( $img_opt_settings['mode'] ?? '', 'lossless' ); ?>>无损高保真</option>
						<option value="ultra" <?php selected( $img_opt_settings['mode'] ?? '', 'ultra' ); ?>>极限压缩</option>
					</select>
				</div>
				<?php $wpst_toggle_row( 'auto_optimize', ! empty( $img_opt_settings['auto_optimize'] ), '上传时自动优化', '新上传的图片自动压缩并生成 WebP / AVIF。' ); ?>
				<?php $wpst_toggle_row( 'optimize_thumbs', ! empty( $img_opt_settings['optimize_thumbs'] ), '同时优化缩略图', '对 WordPress 生成的所有尺寸一并压缩。' ); ?>
				<?php $wpst_toggle_row( 'backup_originals', ! empty( $img_opt_settings['backup_originals'] ), '压缩前备份原图', '可在媒体库中随时一键还原。' ); ?>
				<?php $wpst_toggle_row( 'strip_exif', ! empty( $img_opt_settings['strip_exif'] ), '移除 EXIF 元数据' ); ?>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-img-maxw">上传自动缩放</label><span>超过此尺寸的大图会被等比缩小，0 为不限制。</span></div>
					<div class="wpst-input-unit">
						<input type="number" id="wpst-img-maxw" name="max_width" class="wpst-input is-num" aria-label="最大宽度" value="<?php echo esc_attr( (string) ( $img_opt_settings['max_width'] ?? 2560 ) ); ?>" />
						<span>×</span>
						<input type="number" name="max_height" class="wpst-input is-num" aria-label="最大高度" value="<?php echo esc_attr( (string) ( $img_opt_settings['max_height'] ?? 2560 ) ); ?>" />
						<span>px</span>
					</div>
				</div>
			</section>

			<section class="wpst-card">
				<div class="wpst-card-head"><h2>新格式与前端交付</h2></div>
				<?php $wpst_toggle_row( 'generate_webp', ! empty( $img_opt_settings['generate_webp'] ), '生成 WebP', '若转换后体积反而变大，会自动丢弃。' ); ?>
				<?php $wpst_toggle_row( 'generate_avif', ! empty( $img_opt_settings['generate_avif'] ), '生成 AVIF', '压缩比更高；同样带体积守护。' ); ?>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-img-delivery">前端交付方式</label><span>&lt;picture&gt; 改写无需配置服务器；Rewrite 方式需添加下方规则。</span></div>
					<select id="wpst-img-delivery" name="delivery_mode" class="wpst-input">
						<option value="picture" <?php selected( $img_opt_settings['delivery_mode'] ?? '', 'picture' ); ?>>&lt;picture&gt; 标签改写（推荐）</option>
						<option value="rewrite" <?php selected( $img_opt_settings['delivery_mode'] ?? '', 'rewrite' ); ?>>服务器 Rewrite 规则</option>
						<option value="off" <?php selected( $img_opt_settings['delivery_mode'] ?? '', 'off' ); ?>>仅生成文件，不改写</option>
					</select>
				</div>
			</section>
		</form>

		<?php if ( isset( $loader->modules['image_optimizer'] ) ) : ?>
		<details class="wpst-card wpst-details">
			<summary><span><strong>服务器 Rewrite 规则</strong><small>使用「服务器 Rewrite 规则」交付方式时，把对应规则加到服务器配置中。</small></span></summary>
			<div class="wpst-card-body wpst-code-grid">
				<div class="wpst-field">
					<label for="wpst-img-apache">Apache / OpenLiteSpeed (.htaccess)</label>
					<textarea id="wpst-img-apache" rows="12" class="wpst-textarea is-code" readonly><?php echo esc_textarea( $loader->modules['image_optimizer']->get_apache_rewrite_rules() ); ?></textarea>
				</div>
				<div class="wpst-field">
					<label for="wpst-img-nginx">Nginx (nginx.conf)</label>
					<textarea id="wpst-img-nginx" rows="12" class="wpst-textarea is-code" readonly><?php echo esc_textarea( $loader->modules['image_optimizer']->get_nginx_rewrite_rules() ); ?></textarea>
				</div>
			</div>
		</details>
		<?php endif; ?>

	<?php elseif ( 'security' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">安全防护</h1>
				<p class="wpst-lead">基础安全加固。可能影响访客或网站功能的选项默认关闭，并标有 ⚠ 提醒。</p>
			</div>
		</header>

		<?php $wpst_module_card( 'security', '启用安全防护', '隐藏版本号、模糊登录错误、安全响应头等。' ); ?>

		<?php if ( empty( $modules_settings['security'] ) ) : ?>
			<div class="wpst-alert is-warning" role="status">
				<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
				<span>安全防护模块目前已停用，以下设置不会生效。</span>
				<a href="<?php echo esc_url( $page_url( 'overview' ) ); ?>">前往总览开启</a>
			</div>
		<?php endif; ?>

		<form class="wpst-settings-form" data-group="security">
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>基础加固</h2>
					<p>不影响访客，建议保持开启。</p>
				</div>
				<?php $wpst_toggle_row( 'hide_wp_version', ! empty( $sec_settings['hide_wp_version'] ), '隐藏 WordPress 版本号', '移除页面中的 generator 标签，以及 CSS/JS 网址里等于 WordPress 版本的 <code>ver=</code> 参数（插件与主题自己的版本号保留，不影响缓存刷新）。' ); ?>
				<?php $wpst_toggle_row( 'generic_login_errors', ! empty( $sec_settings['generic_login_errors'] ), '模糊登录错误提示', '登录失败时统一显示“用户名或密码不正确”，不再透露账号是否存在。' ); ?>
				<?php $wpst_toggle_row( 'header_nosniff', ! empty( $sec_settings['header_nosniff'] ), '禁止浏览器猜测文件类型', '发送 <code>X-Content-Type-Options: nosniff</code>。' ); ?>
				<?php $wpst_toggle_row( 'header_referrer_policy', ! empty( $sec_settings['header_referrer_policy'] ), '来源信息保护', '发送 <code>Referrer-Policy: strict-origin-when-cross-origin</code>：跳转到其他网站时只带上域名，不带完整网址。' ); ?>
			</section>

			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>限制登录尝试次数</h2>
					<p>同一 IP 在时间窗口内登录失败达到次数后会被暂时封锁，期间即使密码正确也无法登录。同时适用于 xmlrpc.php 的登录。</p>
				</div>
				<?php $wpst_toggle_row( 'login_limit', ! empty( $sec_settings['login_limit'] ), '启用登录次数限制', '', '', '设置过严可能把真实用户或您自己锁在外面。被锁时可在下方“解锁全部”，或把自己的 IP 加入白名单。' ); ?>
				<?php if ( WPST_Security::cloudflare_source_mismatch( (string) $sec_settings['ip_source'] ) ) : ?>
					<div class="wpst-alert is-warning" role="status">
						<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
						<span>检测到网站经过 Cloudflare（请求带有 CF-Connecting-IP），但访客 IP 来源仍是 REMOTE_ADDR。此时所有访客都显示为 Cloudflare 的 IP，开启登录限制或评论频率限制会误伤正常访客，建议把下方「访客 IP 来源」改为「Cloudflare（CF-Connecting-IP）」。</span>
					</div>
				<?php endif; ?>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-sec-ipsrc">访客 IP 来源</label><span>网站在 Cloudflare 或反向代理后面时，所有访客看起来都是同一个代理 IP，需要改成对应选项，否则一人被锁会连累所有人。登录次数限制和评论频率限制都按这里识别 IP。没有使用代理时请保持默认，否则 IP 可被伪造。</span></div>
					<select id="wpst-sec-ipsrc" name="ip_source" class="wpst-input">
						<option value="remote_addr" <?php selected( $sec_settings['ip_source'], 'remote_addr' ); ?>>直连 REMOTE_ADDR（默认）</option>
						<option value="cf" <?php selected( $sec_settings['ip_source'], 'cf' ); ?>>Cloudflare（CF-Connecting-IP）</option>
						<option value="xff" <?php selected( $sec_settings['ip_source'], 'xff' ); ?>>反向代理（X-Forwarded-For）</option>
						<option value="x_real_ip" <?php selected( $sec_settings['ip_source'], 'x_real_ip' ); ?>>反向代理（X-Real-IP）</option>
					</select>
				</div>
				<div data-wpst-depends="login_limit">
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-sec-att">失败次数上限</label><span>在下面的时间窗口内累计达到此次数即封锁。</span></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-sec-att" name="login_limit_attempts" min="1" max="100" class="wpst-input is-num" value="<?php echo esc_attr( (string) $sec_settings['login_limit_attempts'] ); ?>" /><span>次</span></div>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-sec-win">时间窗口</label></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-sec-win" name="login_limit_window" min="1" max="1440" class="wpst-input is-num" value="<?php echo esc_attr( (string) $sec_settings['login_limit_window'] ); ?>" /><span>分钟</span></div>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-sec-lock">封锁时长</label></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-sec-lock" name="login_lockout_minutes" min="1" max="10080" class="wpst-input is-num" value="<?php echo esc_attr( (string) $sec_settings['login_lockout_minutes'] ); ?>" /><span>分钟</span></div>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-sec-wl">IP 白名单</label><span>每行一个 IP 或网段（如 <code>203.0.113.0/24</code>），白名单内的 IP 永不封锁。您当前的 IP：<code><?php echo esc_html( '' !== $sec_client_ip ? $sec_client_ip : '未知' ); ?></code></span></div>
						<textarea id="wpst-sec-wl" name="login_limit_whitelist" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) $sec_settings['login_limit_whitelist'] ); ?></textarea>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label">
							<strong>当前被封锁的 IP：<span id="wpst-sec-lock-count"><?php echo esc_html( (string) count( $sec_lockouts ) ); ?></span> 个</strong>
							<span id="wpst-sec-lock-list">
							<?php
							if ( empty( $sec_lockouts ) ) {
								echo '目前没有被封锁的 IP。';
							} else {
								$shown = array_slice( $sec_lockouts, 0, 20 );
								$parts = array();
								foreach ( $shown as $lk ) {
									$parts[] = '<code>' . esc_html( $lk['ip'] ) . '</code>（' . esc_html( function_exists( 'wp_date' ) ? (string) wp_date( 'm-d H:i', $lk['until'] ) : gmdate( 'm-d H:i', $lk['until'] ) ) . ' 解封）';
								}
								echo wp_kses( implode( '、', $parts ) . ( count( $sec_lockouts ) > 20 ? ' 等' : '' ), array( 'code' => array() ) );
							}
							?>
							</span>
						</div>
						<button type="button" class="wpst-btn" id="wpst-sec-unlock-all">解锁全部</button>
					</div>
				</div>
			</section>

			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>进阶防护</h2>
					<p>可能影响访客或部分功能，请确认没有用到相关功能后再开启。</p>
				</div>
				<?php $wpst_toggle_row( 'block_user_enum', ! empty( $sec_settings['block_user_enum'] ), '防止用户名被枚举', '未登录访客访问 <code>?author=1</code> 会被转到首页；REST API <code>/wp/v2/users</code> 对未登录访客关闭；移除站点地图中的用户列表与 oEmbed 中的作者信息。作者页 <code>/author/xxx/</code> 不受影响。', '', '少数主题或插件会在前台通过 REST API 读取作者列表，开启后这部分可能无法显示。' ); ?>
				<?php $wpst_toggle_row( 'disable_xmlrpc', ! empty( $sec_settings['disable_xmlrpc'] ), '停用 XML-RPC', '<code>xmlrpc.php</code> 直接返回 403，并关闭 Pingback。若已开启登录次数限制，通过 XML-RPC 的暴力破解本来就会被封锁。', '', '会导致 Jetpack、WordPress 官方手机 App 与部分远程发文工具无法连接。' ); ?>
				<?php $wpst_toggle_row( 'header_frame_options', ! empty( $sec_settings['header_frame_options'] ), '禁止被其他网站嵌入', '发送 <code>X-Frame-Options: SAMEORIGIN</code>，防止其他网站用 iframe 套用您的页面进行点击劫持。', '', '如果您在其他网站用 iframe 嵌入了本站页面，开启后会无法显示。' ); ?>
				<?php $wpst_toggle_row( 'hsts', ! empty( $sec_settings['hsts'] ), '强制 HTTPS（HSTS）', '告诉浏览器在有效期内只能通过 HTTPS 访问本站。仅在 HTTPS 访问时发送。', $wpst_badge( '高风险', 'danger' ), '浏览器会记住这个设置直到有效期结束，即使之后关闭也无法立即撤回。如果 SSL 证书过期或配置出错，访客将完全无法打开网站。请仅在全站 HTTPS 长期稳定时开启。' ); ?>
				<div data-wpst-depends="hsts" class="wpst-sub">
					<div class="wpst-input-unit">
						<label for="wpst-sec-hsts">有效期</label>
						<input type="number" id="wpst-sec-hsts" name="hsts_max_age_days" min="1" max="730" class="wpst-input is-num" value="<?php echo esc_attr( (string) $sec_settings['hsts_max_age_days'] ); ?>" />
						<span>天（第一次开启建议先设短一点，例如 1 天，确认无误后再加长）</span>
					</div>
					<?php $wpst_toggle_row( 'hsts_subdomains', ! empty( $sec_settings['hsts_subdomains'] ), '包含所有子域名', '加上 <code>includeSubDomains</code>。', '', '所有子域名都必须支持 HTTPS，否则这些子域名会打不开。' ); ?>
				</div>
				<?php $wpst_toggle_row( 'login_notify', ! empty( $sec_settings['login_notify'] ), '管理员新 IP 登录邮件通知', '管理员账号从没用过的 IP 登录时，寄信到该管理员的邮箱。开启后第一次登录只记录 IP，不会寄信。', '', '会寄出邮件；IP 经常变动的网络（如手机网络）可能收到较多通知。' ); ?>
			</section>
		</form>

	<?php elseif ( 'performance' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">性能与缓存</h1>
				<div class="wpst-badges">
					<?php echo $wpst_badge( $dropin_on ? 'Drop-in 已部署' : 'Drop-in 未部署', $dropin_on ? 'success' : 'neutral' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( $wp_cache_on ? 'WP_CACHE 已开启' : 'WP_CACHE 未开启', $wp_cache_on ? 'success' : 'warning' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( '已缓存 ' . (string) ( $cache_stats['files'] ?? 0 ) . ' 个页面 · ' . ( size_format( (int) ( $cache_stats['bytes'] ?? 0 ) ) ?: '0 B' ), 'neutral' ); // phpcs:ignore ?>
				</div>
			</div>
			<div class="wpst-head-actions">
				<button type="button" class="wpst-btn wpst-cache-btn" data-act="deploy_dropin">部署 advanced-cache.php</button>
				<button type="button" class="wpst-btn wpst-cache-btn" data-act="preload"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>预加载</button>
				<?php if ( isset( $loader->modules['preloader'] ) ) : ?><button type="button" class="wpst-btn wpst-cache-btn" data-act="purge_preload"><?php echo $wpst_icon( 'zap' ); // phpcs:ignore ?>清除并预加载</button><?php endif; ?>
				<button type="button" class="wpst-btn is-primary wpst-cache-btn" data-act="purge_all"><?php echo $wpst_icon( 'trash' ); // phpcs:ignore ?>清除全部缓存</button>
			</div>
		</header>

		<?php $wpst_module_card( 'performance', '启用性能与缓存', '静态页面缓存与 CSS / JS / 媒体优化。停用后页面缓存不再生效。' ); ?>

		<?php if ( $perf_page_cache_on && ! $wp_cache_on ) : ?>
			<div class="wpst-alert is-warning" role="status">
				<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
				<span>页面缓存需要开启 <code>WP_CACHE</code> 才会生效。点击“部署 advanced-cache.php”会自动写入 wp-config.php；若提示没有写入权限，请在 wp-config.php 的 <code>/* That's all, stop editing! */</code> 一行上方手动添加 <code>define( 'WP_CACHE', true );</code></span>
			</div>
		<?php endif; ?>

		<nav class="wpst-tabs" data-wpst-panes="perf" aria-label="性能设置分区">
			<button type="button" class="wpst-tab is-active" data-pane="cache">页面缓存</button>
			<button type="button" class="wpst-tab" data-pane="files">文件优化</button>
			<button type="button" class="wpst-tab" data-pane="media">媒体与 CWV</button>
			<button type="button" class="wpst-tab" data-pane="preload">预加载与 CDN</button>
			<button type="button" class="wpst-tab" data-pane="analytics">Google Analytics</button>
			<button type="button" class="wpst-tab" data-pane="database">数据库</button>
			<?php if ( isset( $loader->modules['page_cache'] ) ) : ?>
			<button type="button" class="wpst-tab" data-pane="server">服务器规则</button>
			<?php endif; ?>
		</nav>

		<form class="wpst-settings-form" data-group="performance">

			<div class="wpst-pane" data-pane-group="perf" data-pane="cache">
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>静态页面缓存</h2>
						<p>把页面存成静态 HTML 直接返回；已登录用户与购物车会话会自动跳过。</p>
					</div>
					<?php $wpst_toggle_row( 'page_cache', ! empty( $perf_settings['page_cache'] ), '启用页面缓存', '生成 HTML + Gzip 缓存文件。' ); ?>
					<div data-wpst-depends="page_cache">
						<?php $wpst_toggle_row( 'mobile_cache', ! empty( $perf_settings['mobile_cache'] ), '移动端独立缓存', '主题在手机上输出不同 HTML 时才需要开启。' ); ?>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-pc-life">缓存有效期</label><span>到期后自动重新生成，0 为永不过期。</span></div>
							<div class="wpst-input-unit"><input type="number" id="wpst-pc-life" name="cache_lifespan_hrs" class="wpst-input is-num" value="<?php echo esc_attr( (string) ( $perf_settings['cache_lifespan_hrs'] ?? 10 ) ); ?>" /><span>小时</span></div>
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-pc-exc">永不缓存的路径</label><span>每行一个，支持 * 通配符。</span></div>
							<textarea id="wpst-pc-exc" name="excluded_urls" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['excluded_urls'] ?? '' ) ); ?></textarea>
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-pc-qa">忽略的查询参数</label><span>带这些营销参数的访问仍命中同一份缓存，每行一个。</span></div>
							<textarea id="wpst-pc-qa" name="ignored_query_args" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['ignored_query_args'] ?? '' ) ); ?></textarea>
						</div>
					</div>
				</section>

				<?php
				$wpst_sg      = isset( $loader->modules['page_cache'] ) ? $loader->modules['page_cache']->get_siteground() : null;
				$wpst_sg_on   = null !== $wpst_sg && $wpst_sg->is_detected();
				$wpst_sg_last = null !== $wpst_sg ? $wpst_sg->get_last_flush() : null;
				?>
				<section class="wpst-card" id="wpst-siteground-box">
					<div class="wpst-card-head">
						<h2>SiteGround 动态缓存</h2>
						<p>SiteGround 主机在 WordPress 前面有一层 NGINX 缓存（响应头 <code>x-proxy-cache</code>）。开启后，每次清除页面缓存都会先通过 Site Tools 清除这层缓存，再触发 Cloudflare 等后续清除，避免 CDN 重新缓存旧页面。</p>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><strong>状态</strong><span>SiteGround Dynamic Cache: <?php echo $wpst_sg_on ? 'detected' : 'not detected'; ?></span></div>
						<div><?php echo $wpst_badge( $wpst_sg_on ? '已检测到' : '未检测到', $wpst_sg_on ? 'success' : 'neutral' ); // phpcs:ignore ?></div>
					</div>
					<?php $wpst_toggle_row( 'siteground_flush', (bool) ( $perf_settings['siteground_flush'] ?? true ), '清除页面缓存时同步清除 SiteGround 动态缓存', '默认开启；只有检测到 SiteGround 的 Site Tools 套接字时才会执行。' ); ?>
					<div class="wpst-row">
						<div class="wpst-row-label">
							<strong>上次清除</strong>
							<?php if ( is_array( $wpst_sg_last ) ) : ?>
								<span>
									<?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $wpst_sg_last['time'] ) ); ?> ·
									<?php echo ! empty( $wpst_sg_last['ok'] ) ? 'OK' : esc_html( '失败：' . implode( '；', array_map( 'strval', (array) ( $wpst_sg_last['errors'] ?? array() ) ) ) ); ?>
								</span>
								<span><code><?php echo esc_html( implode( '  ', array_map( 'strval', (array) ( $wpst_sg_last['paths'] ?? array() ) ) ) ); ?></code></span>
							<?php else : ?>
								<span>尚无记录。</span>
							<?php endif; ?>
						</div>
						<div><button type="button" class="wpst-btn wpst-cache-btn" data-act="sg_flush"<?php echo $wpst_sg_on ? '' : ' disabled'; ?>><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>清除 SiteGround 缓存</button></div>
					</div>
				</section>

				<?php
				$wpst_cf      = isset( $loader->modules['page_cache'] ) ? $loader->modules['page_cache']->get_cloudflare() : null;
				$wpst_cf_on   = null !== $wpst_cf && $wpst_cf->is_connected();
				$wpst_cf_last = null !== $wpst_cf ? $wpst_cf->get_last_purge() : null;
				$wpst_cf_const = null !== $wpst_cf && $wpst_cf->token_from_constant();
				?>
				<section class="wpst-card" id="wpst-cloudflare-box">
					<div class="wpst-card-head">
						<h2>Cloudflare 缓存</h2>
						<p>连接后，每次清除页面缓存（发布/更新文章、评论、分类、REST <code>POST /wpst/v1/cache/purge</code>、全部清除）都会在 SiteGround 之后同步清除 Cloudflare 上对应的页面。</p>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><strong>状态</strong><span><?php echo $wpst_cf_on ? esc_html( '已连接站点（Zone）：' . $wpst_cf->get_zone_name() ) : '未连接'; ?><?php echo $wpst_cf_const ? '；Token 来自 wp-config.php 的 WPST_CLOUDFLARE_API_TOKEN' : ''; ?></span></div>
						<div><?php echo $wpst_badge( $wpst_cf_on ? '已连接' : '未连接', $wpst_cf_on ? 'success' : 'neutral' ); // phpcs:ignore ?></div>
					</div>
					<?php if ( ! $wpst_cf_on ) : ?>
						<div class="wpst-row">
							<div class="wpst-row-label">
								<strong>第 1 步：创建 Token</strong>
								<span>打开 Cloudflare 已预填权限（Zone → Cache Purge、Zone → Zone → Read）的页面，点「继续以显示摘要」→「创建令牌」，复制生成的 Token。若权限没有自动带上，手动添加这两项即可。</span>
							</div>
							<div><a class="wpst-btn" href="<?php echo esc_url( WPST_Cloudflare_Cache::token_template_url() ); ?>" target="_blank" rel="noopener noreferrer">打开 Cloudflare 创建 Token</a></div>
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-cf-token"><strong>第 2 步：粘贴 Token</strong></label><span>插件会按本站域名自动找到 Zone ID。Token 加密保存，不会显示在页面或接口里。</span></div>
							<div class="wpst-input-unit">
								<input type="password" id="wpst-cf-token" class="wpst-input is-code" style="min-width:280px" autocomplete="off" spellcheck="false" placeholder="<?php echo $wpst_cf_const ? '已在 wp-config.php 中设置，直接点连接' : '粘贴 API Token'; ?>" />
								<button type="button" class="wpst-btn is-primary wpst-cache-btn" data-act="cf_connect" data-token-input="wpst-cf-token">连接</button>
							</div>
						</div>
					<?php else : ?>
						<div class="wpst-row">
							<div class="wpst-row-label">
								<strong>上次清除</strong>
								<?php if ( is_array( $wpst_cf_last ) ) : ?>
									<span>
										<?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $wpst_cf_last['time'] ) ); ?> ·
										<?php echo esc_html( 'all' === ( $wpst_cf_last['scope'] ?? '' ) ? '全部缓存' : sprintf( '%d 个 URL、%d 个前缀', (int) ( $wpst_cf_last['files'] ?? 0 ), (int) ( $wpst_cf_last['prefixes'] ?? 0 ) ) ); ?> ·
										<?php echo ! empty( $wpst_cf_last['ok'] ) ? 'OK' : esc_html( '失败：' . implode( '；', array_map( 'strval', (array) ( $wpst_cf_last['errors'] ?? array() ) ) ) ); ?>
									</span>
									<?php if ( ! empty( $wpst_cf_last['sample'] ) ) : ?>
										<span><code><?php echo esc_html( implode( '  ', array_map( 'strval', (array) $wpst_cf_last['sample'] ) ) ); ?></code></span>
									<?php endif; ?>
								<?php else : ?>
									<span>尚无记录。</span>
								<?php endif; ?>
							</div>
							<div>
								<button type="button" class="wpst-btn wpst-cache-btn" data-act="cf_purge"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>清除 Cloudflare 全部缓存</button>
								<button type="button" class="wpst-btn wpst-cache-btn" data-act="cf_disconnect" data-confirm="断开后不再自动清除 Cloudflare，并删除已保存的 Token。确定？">断开连接</button>
							</div>
						</div>
					<?php endif; ?>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="perf" data-pane="files" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>HTML 与 CSS</h2></div>
					<?php $wpst_toggle_row( 'minify_html', ! empty( $perf_settings['minify_html'] ), '压缩 HTML', '会保护 pre / script / style / code 中的内容。' ); ?>
					<?php $wpst_toggle_row( 'minify_css', ! empty( $perf_settings['minify_css'] ), '压缩本地 CSS', '自动修正相对 url() 路径。', '', '低风险：极少数写法特殊的样式表压缩后可能显示异常，出现时关闭此项即可。' ); ?>
					<?php $wpst_toggle_row( 'async_css', ! empty( $perf_settings['async_css'] ), '异步加载 CSS', '消除渲染阻塞；建议配合下方关键 CSS 防止闪烁。', '', '可能影响样式：未填关键 CSS 时，页面会先以无样式状态闪现（FOUC）并出现布局跳动。' ); ?>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-ccss">关键路径 CSS</label><span>可选，内联到页头的首屏样式。</span></div>
						<textarea id="wpst-pf-ccss" name="critical_css" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['critical_css'] ?? '' ) ); ?></textarea>
					</div>
					<?php $wpst_toggle_row( 'rucss_enabled', ! empty( $perf_settings['rucss_enabled'] ), '移除未使用的 CSS', '建议先在测试站验证，并把动态类名加入白名单。', $wpst_badge( '实验性', 'purple' ), '高风险，可能影响样式：由 JS 动态添加的类（菜单展开、弹窗、轮播、登录后才出现的元素）的样式可能被误删。' ); ?>
					<div data-wpst-depends="rucss_enabled" class="wpst-sub">
						<div class="wpst-field">
							<label for="wpst-pf-rucss">保留的选择器（正则，每行一条）</label>
							<textarea id="wpst-pf-rucss" name="rucss_safelist" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['rucss_safelist'] ?? '' ) ); ?></textarea>
						</div>
					</div>
				</section>

				<?php
				$wpst_gf          = $loader->modules['google_fonts'] ?? null;
				$wpst_gf_stats    = null !== $wpst_gf ? $wpst_gf->get_stats() : null;
				$wpst_gf_conflict = class_exists( 'WPST_Google_Fonts', false ) ? WPST_Google_Fonts::conflicting_plugin() : '';
				?>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>Google Fonts</h2>
						<p>把 Google Fonts 的 CSS 和字体文件下载到本站，不再连接 Google 服务器：更快、更利于隐私合规（GDPR）。</p>
					</div>
					<?php $wpst_toggle_row( 'self_host_google_fonts', ! empty( $perf_settings['self_host_google_fonts'] ), '本地托管 Google Fonts', '自动识别页面里的 <code>fonts.googleapis.com</code> 样式表（含 <code>@import</code> 和内联 <code>@font-face</code>），下载到 <code>uploads/wpst-fonts/</code> 后改用本地地址，统一加上 <code>font-display: swap</code>，并移除指向 Google 字体域名的 preconnect / dns-prefetch。下载在后台进行，未下载完成或下载失败时页面继续使用 Google 原地址，不会影响前台显示。' ); ?>
					<?php if ( '' !== $wpst_gf_conflict ) : ?>
						<div class="wpst-row">
							<div class="wpst-row-label"><strong>已暂停</strong><span><?php echo esc_html( sprintf( '检测到 %s 仍在启用中，它会自行处理字体，为避免重复处理，本功能暂不生效。', $wpst_gf_conflict ) ); ?></span></div>
						</div>
					<?php endif; ?>
					<?php if ( is_array( $wpst_gf_stats ) ) : ?>
						<div class="wpst-row">
							<div class="wpst-row-label">
								<strong>本地字体</strong>
								<span>
									<?php echo esc_html( sprintf( '%d 个样式表、%d 个字体文件，共 %s', $wpst_gf_stats['css'], $wpst_gf_stats['fonts'], size_format( $wpst_gf_stats['bytes'] ) ?: '0 B' ) ); ?>
									<?php echo $wpst_gf_stats['queued'] > 0 ? esc_html( sprintf( ' · %d 项等待后台下载', $wpst_gf_stats['queued'] ) ) : ''; ?>
									<?php echo $wpst_gf_stats['last_run'] > 0 ? esc_html( ' · 上次下载 ' . wp_date( 'Y-m-d H:i', $wpst_gf_stats['last_run'] ) ) : ''; ?>
								</span>
								<?php foreach ( array_slice( $wpst_gf_stats['failed'], 0, 3, true ) as $wpst_gf_url => $wpst_gf_fail ) : ?>
									<span class="wpst-risk"><span aria-hidden="true">⚠</span> <?php echo esc_html( sprintf( '下载失败（已重试 %d 次，继续使用 Google 原地址）：%s', (int) ( $wpst_gf_fail['tries'] ?? 1 ), (string) ( $wpst_gf_fail['error'] ?? '' ) ) ); ?></span>
								<?php endforeach; ?>
							</div>
							<div>
								<button type="button" class="wpst-btn wpst-cache-btn" data-act="gfonts_regenerate"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>重新下载</button>
								<button type="button" class="wpst-btn wpst-cache-btn" data-act="gfonts_clear" data-confirm="删除所有本地字体文件？页面会暂时改回 Google 地址，之后自动重新下载。">清除字体缓存</button>
							</div>
						</div>
					<?php endif; ?>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>字体加载</h2>
						<p>减少文字白屏，加快首屏字体显示。</p>
					</div>
					<?php $wpst_toggle_row( 'font_display_swap', ! empty( $perf_settings['font_display_swap'] ), '先显示系统字体', '为页面内联样式和本站 CSS 里的所有 <code>@font-face</code> 加上 <code>font-display: swap</code>：网页字体下载完成前先用系统字体显示文字，避免白屏。图标字体（Font Awesome、dashicons 等）不受影响。原 CSS 文件不会被修改，改用 <code>cache/wpst-min/css/</code> 里的副本。', '', '字体下载完成时文字会从系统字体切换成网页字体，可能有轻微跳动。' ); ?>
					<?php $wpst_toggle_row( 'preload_fonts_auto', ! empty( $perf_settings['preload_fonts_auto'] ), '自动预加载字体', '从页面 CSS 中自动找出前 2 个文字字体的常规字重 woff2 文件并预加载，浏览器不必等 CSS 解析完再下载字体。可与「预加载」里手动填写的字体同时使用。' ); ?>
				</section>

				<?php
				$wpst_ea       = $loader->modules['external_assets'] ?? null;
				$wpst_ea_stats = null !== $wpst_ea ? $wpst_ea->get_stats() : null;
				?>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>外部资源本地化</h2>
						<p>把公共 CDN 上的 CSS / JS 库和 Gravatar 头像下载到本站，减少 DNS 查询和第三方连接，更利于缓存与隐私合规。</p>
					</div>
					<?php $wpst_toggle_row( 'self_host_assets', ! empty( $perf_settings['self_host_assets'] ), '本地托管外部 CSS / JS', '自动识别来自 <code>cdn.jsdelivr.net</code>、<code>cdnjs.cloudflare.com</code>、<code>unpkg.com</code>、<code>code.jquery.com</code>、<code>ajax.googleapis.com</code>、<code>use.fontawesome.com</code>、<code>bootstrapcdn.com</code>、<code>cdn.rawgit.com</code> 的样式表和脚本（CSS 引用的字体和图片一并下载），保存到 <code>uploads/wpst-assets/</code> 后改用本地地址。下载在后台进行，完成前继续使用原地址。', '', '个别脚本会按自身地址再加载其他文件，本地化后可能找不到，把它加入下方排除列表即可。' ); ?>
					<div data-wpst-depends="self_host_assets" class="wpst-sub">
						<div class="wpst-field">
							<label for="wpst-pf-ahx">排除的文件（每行一个 URL 或关键词）</label>
							<textarea id="wpst-pf-ahx" name="self_host_assets_exclude" rows="2" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['self_host_assets_exclude'] ?? '' ) ); ?></textarea>
						</div>
					</div>
					<?php $wpst_toggle_row( 'self_host_gravatars', ! empty( $perf_settings['self_host_gravatars'] ), '本地托管 Gravatar 头像', '评论和作者头像改从本站加载，每周自动更新一次。' ); ?>
					<?php if ( is_array( $wpst_ea_stats ) && ( $wpst_ea_stats['css'] + $wpst_ea_stats['js'] + $wpst_ea_stats['avatars'] + $wpst_ea_stats['queued'] > 0 || ! empty( $wpst_ea_stats['failed'] ) ) ) : ?>
						<div class="wpst-row">
							<div class="wpst-row-label">
								<strong>本地文件</strong>
								<span>
									<?php echo esc_html( sprintf( '%d 个 CSS、%d 个 JS、%d 个头像，共 %s', $wpst_ea_stats['css'], $wpst_ea_stats['js'], $wpst_ea_stats['avatars'], size_format( $wpst_ea_stats['bytes'] ) ?: '0 B' ) ); ?>
									<?php echo $wpst_ea_stats['queued'] > 0 ? esc_html( sprintf( ' · %d 项等待后台下载', $wpst_ea_stats['queued'] ) ) : ''; ?>
									<?php echo $wpst_ea_stats['last_run'] > 0 ? esc_html( ' · 上次下载 ' . wp_date( 'Y-m-d H:i', $wpst_ea_stats['last_run'] ) ) : ''; ?>
								</span>
								<?php foreach ( array_slice( $wpst_ea_stats['failed'], 0, 3, true ) as $wpst_ea_fail ) : ?>
									<span class="wpst-risk"><span aria-hidden="true">⚠</span> <?php echo esc_html( sprintf( '下载失败（已重试 %d 次，继续使用原地址）：%s', (int) ( $wpst_ea_fail['tries'] ?? 1 ), (string) ( $wpst_ea_fail['error'] ?? '' ) ) ); ?></span>
								<?php endforeach; ?>
							</div>
							<div>
								<button type="button" class="wpst-btn wpst-cache-btn" data-act="assets_regenerate"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>重新下载</button>
								<button type="button" class="wpst-btn wpst-cache-btn" data-act="assets_clear" data-confirm="删除所有本地化的外部文件和头像？页面会暂时改回原地址，之后自动重新下载。">清除本地副本</button>
							</div>
						</div>
					<?php endif; ?>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>JavaScript</h2>
						<p>开启后若页面功能异常，把对应脚本加入排除列表即可。</p>
					</div>
					<?php $wpst_toggle_row( 'minify_js', ! empty( $perf_settings['minify_js'] ), '压缩本地 JS', '', '', '可能导致功能异常：个别写法特殊的脚本（如含引号的正则）压缩后可能报错，出现时关闭此项或改用已压缩的 .min.js。' ); ?>
					<?php $wpst_toggle_row( 'defer_js', ! empty( $perf_settings['defer_js'] ), '延迟解析外部 JS（Defer）', '为外链脚本加上 defer 属性。', '', '可能导致功能异常：依赖这些库的内联脚本可能提前执行而报错，把对应库加入下方排除列表即可。' ); ?>
					<div data-wpst-depends="defer_js" class="wpst-sub">
						<div class="wpst-field">
							<label for="wpst-pf-dfx">Defer 排除列表（每行一个关键词）</label>
							<textarea id="wpst-pf-dfx" name="defer_js_exclude" rows="2" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['defer_js_exclude'] ?? '' ) ); ?></textarea>
						</div>
					</div>
					<?php $wpst_toggle_row( 'delay_js', ! empty( $perf_settings['delay_js'] ), '延迟执行 JS 直到用户交互', '访客首次滚动、点击、触摸、按键或移动鼠标时立即执行脚本；无人交互时按兜底超时执行。对 PageSpeed 得分提升明显。', $wpst_badge( '提分明显', 'success' ), '可能导致首屏功能延后：首屏轮播、由 JS 渲染的内容、聊天挂件和统计会等到交互后才运行。首屏依赖的脚本请加入排除列表。' ); ?>
					<div data-wpst-depends="delay_js" class="wpst-sub">
						<div class="wpst-field">
							<label for="wpst-pf-dlx">排除的脚本（每行一个 URL 或关键词）</label>
							<textarea id="wpst-pf-dlx" name="delay_js_exclude" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['delay_js_exclude'] ?? '' ) ); ?></textarea>
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-pf-dls">延迟范围</label><span>「仅第三方脚本」只延迟从其他域名加载的脚本（统计、广告、像素、聊天挂件等）和已知的第三方内联代码，本站脚本照常执行，首屏更不容易出问题。</span></div>
							<select id="wpst-pf-dls" name="delay_js_scope" class="wpst-input">
								<option value="all" <?php selected( $perf_settings['delay_js_scope'] ?? 'all', 'all' ); ?>>全部脚本</option>
								<option value="third_party" <?php selected( $perf_settings['delay_js_scope'] ?? 'all', 'third_party' ); ?>>仅第三方脚本</option>
							</select>
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-pf-dlm">执行时机</label><span>「浏览器空闲时」在页面加载完、浏览器空闲时自动执行，不必等访客操作，适合首屏依赖 JS 的站点；「用户交互后」提分最多。两种模式下访客一有操作都会立即执行。</span></div>
							<select id="wpst-pf-dlm" name="delay_js_mode" class="wpst-input">
								<option value="interaction" <?php selected( $perf_settings['delay_js_mode'] ?? 'interaction', 'interaction' ); ?>>用户交互后</option>
								<option value="idle" <?php selected( $perf_settings['delay_js_mode'] ?? 'interaction', 'idle' ); ?>>浏览器空闲时</option>
							</select>
						</div>
						<div class="wpst-input-unit" data-wpst-show-when="delay_js_mode=interaction">
							<label for="wpst-pf-dlt">兜底超时</label>
							<input type="number" id="wpst-pf-dlt" name="delay_js_timeout" class="wpst-input is-num" value="<?php echo esc_attr( (string) ( $perf_settings['delay_js_timeout'] ?? 10 ) ); ?>" />
							<span>秒，0 表示仅在交互时执行</span>
						</div>
					</div>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="perf" data-pane="media" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>懒加载</h2></div>
					<?php $wpst_toggle_row( 'lazyload_images', ! empty( $perf_settings['lazyload_images'] ), '图片懒加载' ); ?>
					<?php $wpst_toggle_row( 'lazyload_iframes', ! empty( $perf_settings['lazyload_iframes'] ), 'Iframe 懒加载' ); ?>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-skip">首屏跳过懒加载</label><span>前几张图片立即加载，保护 LCP。</span></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-pf-skip" name="lazyload_skip_first" class="wpst-input is-num" value="<?php echo esc_attr( (string) ( $perf_settings['lazyload_skip_first'] ?? 2 ) ); ?>" /><span>张</span></div>
					</div>
					<?php $wpst_toggle_row( 'youtube_facade', ! empty( $perf_settings['youtube_facade'] ), 'YouTube 轻量预览', '先显示封面图，点击后才加载播放器。' ); ?>
				</section>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>Core Web Vitals</h2></div>
					<?php $wpst_toggle_row( 'hero_fetchpriority', ! empty( $perf_settings['hero_fetchpriority'] ), '首图高优先级加载', '为首屏第一张图片加上 <code>fetchpriority="high"</code>，优化 LCP。' ); ?>
					<?php $wpst_toggle_row( 'add_image_dims', ! empty( $perf_settings['add_image_dims'] ), '补齐图片宽高属性', '自动补上缺失的 <code>width</code> / <code>height</code>，减少 CLS 布局偏移。' ); ?>
				</section>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>精简 WordPress</h2></div>
					<?php $wpst_toggle_row( 'disable_emojis', ! empty( $perf_settings['disable_emojis'] ), '禁用 Emoji 脚本', '不再加载 WordPress 自带的 Emoji 检测脚本和样式，表情改由浏览器原生显示。' ); ?>
					<?php $wpst_toggle_row( 'disable_embeds', ! empty( $perf_settings['disable_embeds'] ), '禁用 oEmbed', '移除 <code>wp-embed</code> 脚本、头部 oEmbed 发现链接、<code>/oembed</code> 接口和 <code>/embed/</code> 页面，别人无法再把你的文章嵌入成卡片。YouTube、Vimeo、X 等常见平台的链接仍会正常嵌入。' ); ?>
					<?php $wpst_toggle_row( 'remove_dashicons', ! empty( $perf_settings['remove_dashicons'] ), '未登录访客不加载 Dashicons', '后台图标字体只在登录后（显示管理栏时）加载。主题样式声明依赖 Dashicons 时仍会照常加载。' ); ?>
					<?php $wpst_toggle_row( 'load_used_block_css', ! empty( $perf_settings['load_used_block_css'] ), '只加载用到的区块样式', '经典主题默认会整份加载 <code>wp-block-library</code>；开启后只输出当前页面实际用到的区块 CSS（区块主题本来就是这样）。' ); ?>
					<?php $wpst_toggle_row( 'disable_jquery_migrate', ! empty( $perf_settings['disable_jquery_migrate'] ), '禁用 jQuery Migrate', '前台不再加载 jQuery 兼容层，后台不受影响。', '', '老主题或老插件可能依赖已废弃的 jQuery 接口，开启后请检查前台功能和浏览器控制台是否报错。' ); ?>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-revs">文章修订保留数量</label><span>每篇文章最多保留的历史修订，超出的旧修订在下次保存时自动删除。</span></div>
						<?php $wpst_revs = (string) ( $perf_settings['post_revisions_limit'] ?? '' ); ?>
						<select id="wpst-pf-revs" name="post_revisions_limit" class="wpst-input">
							<option value="" <?php selected( $wpst_revs, '' ); ?>>不限制（WordPress 默认）</option>
							<?php foreach ( ( class_exists( 'WPST_Bloat', false ) ? WPST_Bloat::REVISION_CHOICES : array( 1, 3, 5, 10, 20 ) ) as $wpst_rev_n ) : ?>
								<option value="<?php echo esc_attr( (string) $wpst_rev_n ); ?>" <?php selected( $wpst_revs, (string) $wpst_rev_n ); ?>><?php echo esc_html( $wpst_rev_n . ' 个' ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="perf" data-pane="preload" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>预加载</h2></div>
					<?php $wpst_toggle_row( 'preload_hover_links', ! empty( $perf_settings['preload_hover_links'] ), '悬停预取链接', '鼠标悬停或触摸链接时提前加载，切换页面更快。' ); ?>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-dns">DNS Prefetch</label><span>每行一个域名。</span></div>
						<textarea id="wpst-pf-dns" name="dns_prefetch" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['dns_prefetch'] ?? '' ) ); ?></textarea>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-pre">Preconnect</label><span>每行一个源站。</span></div>
						<textarea id="wpst-pf-pre" name="preconnect" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['preconnect'] ?? '' ) ); ?></textarea>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-fonts">预加载字体</label><span>每行一个 woff2 地址。</span></div>
						<textarea id="wpst-pf-fonts" name="preload_fonts" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $perf_settings['preload_fonts'] ?? '' ) ); ?></textarea>
					</div>
				</section>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>CDN</h2></div>
					<?php $wpst_toggle_row( 'cdn_enabled', ! empty( $perf_settings['cdn_enabled'] ), '静态资源使用 CDN 域名' ); ?>
					<div data-wpst-depends="cdn_enabled" class="wpst-sub">
						<div class="wpst-field">
							<label for="wpst-pf-cdn">CDN 地址</label>
							<input type="text" id="wpst-pf-cdn" name="cdn_cname" class="wpst-input is-full" placeholder="https://cdn.example.com" value="<?php echo esc_attr( (string) ( $perf_settings['cdn_cname'] ?? '' ) ); ?>" />
						</div>
					</div>
				</section>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>Heartbeat</h2><p>降低 WordPress 后台心跳请求频率，减轻服务器负载。</p></div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-hbd">后台</label></div>
						<select id="wpst-pf-hbd" name="heartbeat_dashboard" class="wpst-input">
							<option value="allow" <?php selected( $perf_settings['heartbeat_dashboard'] ?? '', 'allow' ); ?>>保持默认</option>
							<option value="reduce" <?php selected( $perf_settings['heartbeat_dashboard'] ?? '', 'reduce' ); ?>>降频（120 秒）</option>
							<option value="disable" <?php selected( $perf_settings['heartbeat_dashboard'] ?? '', 'disable' ); ?>>禁用</option>
						</select>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-hbf">前端</label></div>
						<select id="wpst-pf-hbf" name="heartbeat_frontend" class="wpst-input">
							<option value="allow" <?php selected( $perf_settings['heartbeat_frontend'] ?? '', 'allow' ); ?>>保持默认</option>
							<option value="reduce" <?php selected( $perf_settings['heartbeat_frontend'] ?? '', 'reduce' ); ?>>降频（120 秒）</option>
							<option value="disable" <?php selected( $perf_settings['heartbeat_frontend'] ?? '', 'disable' ); ?>>禁用</option>
						</select>
					</div>
				</section>
			</div>

			<?php
			$wpst_ga       = $loader->modules['local_analytics'] ?? null;
			$wpst_ga_stats = null !== $wpst_ga ? $wpst_ga->get_stats() : null;
			$wpst_ga_type  = (string) ( $perf_settings['ga_script_type'] ?? 'gtag' );
			$wpst_ga_id    = (string) ( $perf_settings['ga_tracking_id'] ?? '' );
			?>
			<div class="wpst-pane" data-pane-group="perf" data-pane="analytics" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>本地托管 Google Analytics</h2>
						<p>由本插件输出 GA4 统计代码，脚本从本站加载：少一次连接 Google 的 DNS 查询，缓存时间由你的服务器 / CDN 决定，不再出现“未充分利用浏览器缓存”的提示。</p>
					</div>
					<?php $wpst_toggle_row( 'local_analytics', ! empty( $perf_settings['local_analytics'] ), '启用本地 Google Analytics', '如果主题或其他插件（如 Site Kit）已经添加了 GA 代码，请先移除，否则会重复统计。', '', '' ); ?>
					<div data-wpst-depends="local_analytics" class="wpst-sub">
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-ga-id">跟踪 ID</label><span>GA4 媒体资源的衡量 ID，格式为 <code>G-XXXXXXXXXX</code>。</span>
								<?php if ( '' !== $wpst_ga_id && ! preg_match( '/^G-[A-Z0-9]{4,20}$/', $wpst_ga_id ) ) : ?>
									<span class="wpst-risk"><span aria-hidden="true">⚠</span> 跟踪 ID 格式无效，统计代码不会输出。</span>
								<?php endif; ?>
							</div>
							<input type="text" id="wpst-ga-id" name="ga_tracking_id" class="wpst-input" placeholder="G-XXXXXXXXXX" spellcheck="false" autocomplete="off" value="<?php echo esc_attr( $wpst_ga_id ); ?>" />
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-ga-pos">代码位置</label><span>放在页脚可让统计脚本更晚加载。</span></div>
							<select id="wpst-ga-pos" name="ga_position" class="wpst-input">
								<option value="header" <?php selected( $perf_settings['ga_position'] ?? 'header', 'header' ); ?>>页头（默认）</option>
								<option value="footer" <?php selected( $perf_settings['ga_position'] ?? 'header', 'footer' ); ?>>页脚</option>
							</select>
						</div>
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-ga-type">脚本类型</label>
								<span data-wpst-show-when="ga_script_type=gtag">完整的 gtag.js（约 150 KB），支持 GA4 的全部功能（增强型衡量、事件、转化、Google Ads 关联等）。插件每天从 Google 下载一次最新版本到 <code>uploads/wpst-analytics/</code>；还没下载成功或下载失败时自动使用 Google 原地址。开启“延迟执行 JS”时它会等访客首次交互（或兜底超时）后才运行，需要立即统计可把 <code>wpst-analytics</code> 加入排除列表。</span>
								<span data-wpst-show-when="ga_script_type=minimal">插件自带的约 2 KB 轻量脚本，只统计页面浏览、访客、会话和互动时长，不支持增强型衡量、自定义事件和转化。体积很小，不参与“延迟执行 JS”，没有交互就离开的访客也能统计到。</span>
							</div>
							<select id="wpst-ga-type" name="ga_script_type" class="wpst-input">
								<option value="gtag" <?php selected( $wpst_ga_type, 'gtag' ); ?>>Google Analytics 4（gtag.js，默认）</option>
								<option value="minimal" <?php selected( $wpst_ga_type, 'minimal' ); ?>>GA4 轻量版（约 2 KB）</option>
							</select>
						</div>
						<?php $wpst_toggle_row( 'ga_track_admins', ! empty( $perf_settings['ga_track_admins'] ), '统计已登录的管理员', '默认关闭：管理员浏览前台时不输出统计代码，避免自己的访问混入数据。' ); ?>
						<div class="wpst-row">
							<div class="wpst-row-label"><strong>IP 匿名化</strong><span>GA4 默认不记录也不存储访客 IP 地址，无需额外设置。</span></div>
						</div>
						<?php if ( is_array( $wpst_ga_stats ) && 'gtag' === $wpst_ga_type && ! empty( $perf_settings['local_analytics'] ) ) : ?>
							<div class="wpst-row">
								<div class="wpst-row-label">
									<strong>本地 gtag.js</strong>
									<span>
										<?php
										if ( $wpst_ga_stats['local'] ) {
											echo esc_html( sprintf( '已下载（%s），更新于 %s，每天自动更新', size_format( $wpst_ga_stats['bytes'] ) ?: '0 B', wp_date( 'Y-m-d H:i', $wpst_ga_stats['mtime'] ) ) );
										} else {
											echo esc_html( '尚未下载，页面暂时使用 Google 原地址；保存设置后会在后台自动下载。' );
										}
										?>
									</span>
									<?php if ( '' !== $wpst_ga_stats['error'] ) : ?>
										<span class="wpst-risk"><span aria-hidden="true">⚠</span> <?php echo esc_html( sprintf( '最近一次下载失败（%s）：%s', wp_date( 'Y-m-d H:i', $wpst_ga_stats['last_try'] ), $wpst_ga_stats['error'] ) ); ?></span>
									<?php endif; ?>
								</div>
								<div>
									<button type="button" class="wpst-btn wpst-cache-btn" data-act="ga_refresh"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?>立即更新</button>
									<?php if ( $wpst_ga_stats['local'] ) : ?>
										<button type="button" class="wpst-btn wpst-cache-btn" data-act="ga_clear" data-confirm="删除本地 gtag.js？页面会暂时改回 Google 原地址，之后自动重新下载。">删除本地副本</button>
									<?php endif; ?>
								</div>
							</div>
						<?php endif; ?>
					</div>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="perf" data-pane="database" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>数据库清理</h2>
						<p>勾选要清理的数据后立即执行；清理不可撤销，建议先备份数据库。</p>
					</div>
					<div class="wpst-card-body">
						<div class="wpst-db-grid" id="wpst-db-cleaner-box">
							<?php
							$db_items = array(
								'revisions'          => '文章修订版本',
								'auto_drafts'        => '自动草稿',
								'trashed_posts'      => '回收站文章',
								'spam_comments'      => '垃圾评论',
								'trashed_comments'   => '回收站评论',
								'expired_transients' => '过期瞬态缓存',
							);
							foreach ( $db_items as $val => $label ) :
								?>
								<label class="wpst-db-item"><input type="checkbox" value="<?php echo esc_attr( $val ); ?>" checked /><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( (string) ( $db_counts[ $val ] ?? 0 ) ); ?></strong></label>
							<?php endforeach; ?>
							<label class="wpst-db-item"><input type="checkbox" value="optimize_tables" checked /><span>优化数据表 (OPTIMIZE TABLE)</span></label>
						</div>
						<div><button type="button" class="wpst-btn is-primary" id="wpst-run-db-clean"><?php echo $wpst_icon( 'database' ); // phpcs:ignore ?>立即清理</button></div>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-pf-dbauto">定时自动清理</label><span>按计划自动清理上面勾选的同类数据。</span></div>
						<select id="wpst-pf-dbauto" name="db_auto_clean" class="wpst-input">
							<option value="off" <?php selected( $perf_settings['db_auto_clean'] ?? '', 'off' ); ?>>关闭</option>
							<option value="daily" <?php selected( $perf_settings['db_auto_clean'] ?? '', 'daily' ); ?>>每天</option>
							<option value="weekly" <?php selected( $perf_settings['db_auto_clean'] ?? '', 'weekly' ); ?>>每周</option>
						</select>
					</div>
				</section>
			</div>

			<?php if ( isset( $loader->modules['page_cache'] ) ) : ?>
			<div class="wpst-pane" data-pane-group="perf" data-pane="server" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>服务器缓存规则（可选）</h2>
						<p>把规则加到服务器配置后，缓存命中时可绕过 PHP 直接返回静态文件。</p>
					</div>
					<div class="wpst-card-body wpst-code-grid">
						<div class="wpst-field">
							<label for="wpst-pf-apache">Apache (.htaccess)</label>
							<textarea id="wpst-pf-apache" rows="12" class="wpst-textarea is-code" readonly><?php echo esc_textarea( $loader->modules['page_cache']->get_apache_cache_rules() ); ?></textarea>
						</div>
						<div class="wpst-field">
							<label for="wpst-pf-nginx">Nginx (nginx.conf)</label>
							<textarea id="wpst-pf-nginx" rows="12" class="wpst-textarea is-code" readonly><?php echo esc_textarea( $loader->modules['page_cache']->get_nginx_cache_rules() ); ?></textarea>
						</div>
					</div>
				</section>
			</div>
			<?php endif; ?>

		</form>

	<?php elseif ( 'seo' === $active_tab ) : ?>

		<?php
		$seo_on        = ! empty( $modules_settings['seo'] );
		$seo_site_name = (string) get_bloginfo( 'name' );
		$seo_site_desc = (string) get_bloginfo( 'description' );
		$seo_vars      = array( '%title%', '%sitename%', '%sitedesc%', '%sep%', '%excerpt%', '%category%', '%primary_category%', '%term%', '%term_description%', '%name%', '%date%', '%modified%', '%page%', '%currentyear%', '%search_query%' );
		$seo_seps      = array( '-', '–', '—', '|', '·', '•', '»', '/', '~' );
		$seo_verify_labels = array(
			'google'    => 'Google Search Console',
			'bing'      => 'Bing 网站管理员',
			'baidu'     => '百度搜索资源平台',
			'yandex'    => 'Yandex',
			'so360'     => '360 搜索',
			'sogou'     => '搜狗',
			'shenma'    => '神马搜索',
			'naver'     => 'Naver',
			'pinterest' => 'Pinterest',
			'norton'    => 'Norton Safe Web',
		);
		$seo_verified = 0;
		foreach ( array_keys( $seo_verify_labels ) as $vkey ) {
			if ( '' !== (string) ( $seo_settings[ 'verify_' . $vkey ] ?? '' ) ) {
				++$seo_verified;
			}
		}
		?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">基础 SEO</h1>
				<p class="wpst-lead">标题、描述、robots、Canonical、社交分享与站长验证。直接读写 Rank Math 的 rank_math_* 数据，停用 Rank Math 后排名不受影响。</p>
				<div class="wpst-badges">
					<span data-wpst-module-badge="seo"><?php echo $wpst_badge( $seo_on ? '运行中' : '模块未启用', $seo_on ? 'success' : 'neutral' ); // phpcs:ignore ?></span>
					<?php echo $wpst_badge( ! empty( $seo_settings['imported_at'] ) ? '已导入 Rank Math 设置' : '尚未导入 Rank Math 设置', ! empty( $seo_settings['imported_at'] ) ? 'success' : 'neutral' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( ! empty( $seo_settings['sitemap'] ) ? 'Sitemap 已开启' : 'Sitemap 未开启', ! empty( $seo_settings['sitemap'] ) ? 'success' : 'neutral' ); // phpcs:ignore ?>
					<?php echo $wpst_badge( '站长验证 ' . $seo_verified . ' 个', $seo_verified > 0 ? 'success' : 'neutral' ); // phpcs:ignore ?>
				</div>
			</div>
		</header>

		<?php if ( '' !== $seo_conflict ) : ?>
			<div class="wpst-alert is-warning" role="status">
				<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
				<span><?php echo esc_html( $seo_conflict ); ?></span>
			</div>
		<?php endif; ?>

		<nav class="wpst-tabs" data-wpst-panes="seo" aria-label="基础 SEO 分区">
			<button type="button" class="wpst-tab is-active" data-pane="general">基础设置</button>
			<button type="button" class="wpst-tab" data-pane="titles">标题与 Meta</button>
			<button type="button" class="wpst-tab" data-pane="links">链接与图片</button>
			<button type="button" class="wpst-tab" data-pane="social">社交与验证</button>
			<button type="button" class="wpst-tab" data-pane="schema">结构化数据</button>
			<button type="button" class="wpst-tab" data-pane="sitemap">Sitemap 与 robots</button>
			<button type="button" class="wpst-tab" data-pane="tools">工具</button>
		</nav>

		<div class="wpst-pane" data-pane-group="seo" data-pane="general">
			<?php
			$wpst_module_card(
				'seo',
				'启用基础 SEO',
				'接管 &lt;title&gt;、描述、robots、Canonical、Open Graph、Twitter 卡片与 Sitemap。',
				'启用后全站标题由本模块输出。已从 Rank Math 导入模板时结果应与原来一致，建议先在「标题与 Meta」里运行对比预览。'
			);
			?>

			<section class="wpst-card">
				<div class="wpst-card-head is-split">
					<div>
						<h2>Rank Math 数据</h2>
						<p>沿用 Rank Math 的数据，不迁移、不复制。</p>
					</div>
					<?php echo $wpst_badge( ! empty( $seo_settings['imported_at'] ) ? '已导入' : '未导入', ! empty( $seo_settings['imported_at'] ) ? 'success' : 'neutral' ); // phpcs:ignore ?>
				</div>
				<div class="wpst-card-body">
					<div class="wpst-callout <?php echo ! empty( $seo_settings['imported_at'] ) ? 'is-success' : ''; ?>">
						<?php if ( ! empty( $seo_settings['imported_at'] ) ) : ?>
							已从 Rank Math 导入：分隔符、首页 / 文章 / 页面 / 分类 / 标签 / 作者模板、noindex 规则、社交 Meta 与站长验证。单篇的 <code>rank_math_title</code>、<code>rank_math_description</code> 等字段直接读取，无需导入。
						<?php else : ?>
							还没有导入 Rank Math 的设置。单篇的 <code>rank_math_title</code>、<code>rank_math_description</code> 等字段会直接读取；全站模板和规则需要导入一次。
						<?php endif; ?>
					</div>
					<div class="wpst-head-actions">
						<button type="button" class="wpst-btn" id="wpst-seo-import"><?php echo $wpst_icon( 'refresh' ); // phpcs:ignore ?><?php echo ! empty( $seo_settings['imported_at'] ) ? '从 Rank Math 重新导入设置' : '从 Rank Math 导入设置'; ?></button>
					</div>
					<p class="wpst-log">导入只读取 Rank Math 的设置，会覆盖本页设置，但不会修改或删除 Rank Math 的任何数据。卸载本插件也不会删除 <code>rank_math_*</code> 数据。</p>
				</div>
			</section>
		</div>

		<form class="wpst-settings-form" data-group="seo">

			<div class="wpst-pane" data-pane-group="seo" data-pane="general">
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>网站信息</h2></div>
					<div class="wpst-card-body">
						<div class="wpst-field">
							<label for="wpst-seo-sep">标题分隔符 <small>模板里的 %sep% 会替换为它</small></label>
							<div class="wpst-sep-picker" role="group" aria-label="常用分隔符">
								<?php foreach ( $seo_seps as $sep_opt ) : ?>
									<button type="button" class="wpst-sep-opt <?php echo (string) $seo_settings['separator'] === $sep_opt ? 'is-active' : ''; ?>" data-sep="<?php echo esc_attr( $sep_opt ); ?>" aria-pressed="<?php echo (string) $seo_settings['separator'] === $sep_opt ? 'true' : 'false'; ?>"><?php echo esc_html( $sep_opt ); ?></button>
								<?php endforeach; ?>
								<input type="text" id="wpst-seo-sep" name="separator" class="wpst-input wpst-sep-custom" maxlength="5" aria-label="自定义分隔符" value="<?php echo esc_attr( (string) $seo_settings['separator'] ); ?>" />
							</div>
							<p class="wpst-log">预览：<span class="wpst-sep-preview" data-site="<?php echo esc_attr( $seo_site_name ); ?>">示例文章标题 <?php echo esc_html( (string) $seo_settings['separator'] ); ?> <?php echo esc_html( $seo_site_name ); ?></span></p>
						</div>
						<div class="wpst-field">
							<label for="wpst-seo-ogimg">默认分享图片 <small>文章没有特色图时 og:image 使用它，建议 1200×630</small></label>
							<input type="url" id="wpst-seo-ogimg" name="og_default_image" class="wpst-input" placeholder="https://" value="<?php echo esc_attr( (string) $seo_settings['og_default_image'] ); ?>" />
						</div>
					</div>
					<?php $wpst_toggle_row( 'canonical', ! empty( $seo_settings['canonical'] ), '输出 Canonical', '每个页面输出 rel="canonical"，文章可单独指定。' ); ?>
					<?php $wpst_toggle_row( 'advanced_robots', ! empty( $seo_settings['advanced_robots'] ), '高级 robots', '输出 max-snippet:-1, max-video-preview:-1, max-image-preview:large。' ); ?>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>索引规则（noindex）</h2>
						<p>可能让页面从搜索结果中消失的规则默认关闭，并标有 ⚠ 提醒。</p>
					</div>
					<?php $wpst_toggle_row( 'noindex_search', ! empty( $seo_settings['noindex_search'] ), '搜索结果页 noindex', '', '<span class="wpst-badge is-success">推荐</span>' ); ?>
					<?php $wpst_toggle_row( 'noindex_empty_tax', ! empty( $seo_settings['noindex_empty_tax'] ), '空分类 / 空标签 noindex', '没有任何文章的分类归档不进入索引。', '<span class="wpst-badge is-success">推荐</span>' ); ?>
					<?php $wpst_toggle_row( 'noindex_date', ! empty( $seo_settings['noindex_date'] ), '日期归档 noindex' ); ?>
					<?php $wpst_toggle_row( 'noindex_password', ! empty( $seo_settings['noindex_password'] ), '密码保护的文章 noindex' ); ?>
					<?php $wpst_toggle_row( 'noindex_author', ! empty( $seo_settings['noindex_author'] ), '作者归档 noindex', '', '', '作者页已有排名时会逐渐从搜索结果中移除。' ); ?>
					<?php $wpst_toggle_row( 'noindex_paged', ! empty( $seo_settings['noindex_paged'] ), '归档分页 noindex', '第 2 页及以后的列表页不进入索引。', '', '分页上的旧文章可能更难被抓取到。' ); ?>
					<?php $wpst_toggle_row( 'disable_author_archives', ! empty( $seo_settings['disable_author_archives'] ), '关闭作者归档', '作者页 301 跳转到首页。', '', '现有作者页链接会全部跳到首页。' ); ?>
					<?php $wpst_toggle_row( 'disable_date_archives', ! empty( $seo_settings['disable_date_archives'] ), '关闭日期归档', '日期归档 301 跳转到首页。', '', '现有日期归档链接会全部跳到首页。' ); ?>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="seo" data-pane="titles" hidden>
				<section class="wpst-card wpst-tpl-card" data-sitename="<?php echo esc_attr( $seo_site_name ); ?>" data-sitedesc="<?php echo esc_attr( $seo_site_desc ); ?>" data-home="<?php echo esc_attr( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: home_url( '/' ) ); ?>">
					<div class="wpst-card-head">
						<h2>模板</h2>
						<p>按页面类型设置默认标题和描述，单篇或单个分类填写过的优先使用。变量写法与 Rank Math 相同，不认识的变量会被去掉，不会原样显示在标题里。</p>
					</div>
					<div class="wpst-card-body">
						<nav class="wpst-tabs is-sub" data-wpst-panes="seotpl" data-wpst-nohash aria-label="页面类型">
							<?php $tpl_first = true; ?>
							<?php foreach ( WPST_SEO::template_groups() as $tpl_key => $tpl_label ) : ?>
								<button type="button" class="wpst-tab <?php echo $tpl_first ? 'is-active' : ''; ?>" data-pane="<?php echo esc_attr( 'tpl-' . $tpl_key ); ?>"><?php echo esc_html( $tpl_label ); ?></button>
								<?php $tpl_first = false; ?>
							<?php endforeach; ?>
						</nav>
						<?php $tpl_first = true; ?>
						<?php foreach ( WPST_SEO::template_groups() as $tpl_key => $tpl_label ) : ?>
							<?php $tpl_sample = $seo_module->preview_sample( (string) $tpl_key ); ?>
							<div class="wpst-pane wpst-tpl-pane" data-pane-group="seotpl" data-pane="<?php echo esc_attr( 'tpl-' . $tpl_key ); ?>" data-label="<?php echo esc_attr( $tpl_label ); ?>" data-sample="<?php echo esc_attr( $tpl_sample ? (string) wp_json_encode( $tpl_sample ) : '' ); ?>" <?php echo $tpl_first ? '' : 'hidden'; ?>>
								<div class="wpst-field">
									<label for="wpst-seo-t-<?php echo esc_attr( $tpl_key ); ?>">标题模板 <small class="wpst-tpl-count"></small></label>
									<input type="text" id="wpst-seo-t-<?php echo esc_attr( $tpl_key ); ?>" name="title_<?php echo esc_attr( $tpl_key ); ?>" class="wpst-input wpst-tpl-title" value="<?php echo esc_attr( (string) ( $seo_settings[ 'title_' . $tpl_key ] ?? '' ) ); ?>" />
								</div>
								<?php if ( '404' !== $tpl_key ) : ?>
								<div class="wpst-field">
									<label for="wpst-seo-d-<?php echo esc_attr( $tpl_key ); ?>">描述模板</label>
									<textarea id="wpst-seo-d-<?php echo esc_attr( $tpl_key ); ?>" name="desc_<?php echo esc_attr( $tpl_key ); ?>" rows="2" class="wpst-textarea wpst-tpl-desc"><?php echo esc_textarea( (string) ( $seo_settings[ 'desc_' . $tpl_key ] ?? '' ) ); ?></textarea>
								</div>
								<?php endif; ?>
								<div class="wpst-var-chips" aria-label="插入变量">
									<span>插入变量</span>
									<?php foreach ( $seo_vars as $seo_var ) : ?>
										<button type="button" class="wpst-var" data-var="<?php echo esc_attr( $seo_var ); ?>"><?php echo esc_html( $seo_var ); ?></button>
									<?php endforeach; ?>
								</div>
								<?php if ( 0 === strpos( $tpl_key, 'pt_' ) || 0 === strpos( $tpl_key, 'tax_' ) || 'home' === $tpl_key ) : ?>
									<div class="wpst-tpl-noindex">
										<?php $wpst_toggle_row( 'noindex_' . $tpl_key, ! empty( $seo_settings[ 'noindex_' . $tpl_key ] ), '整类 noindex「' . esc_html( $tpl_label ) . '」', '单篇或单个分类仍可单独设置。', '', '这一类页面会全部从搜索结果中移除。' ); ?>
									</div>
								<?php endif; ?>
								<div class="wpst-field">
									<label>搜索结果预览 <small class="wpst-serp-source"></small> <?php if ( '404' !== $tpl_key && 'home' !== $tpl_key ) : ?><button type="button" class="wpst-link wpst-serp-shuffle" data-wpst-serp-shuffle>换一个</button><?php endif; ?></label>
									<div class="wpst-serp" aria-live="polite">
										<div class="wpst-serp-url"></div>
										<div class="wpst-serp-title"></div>
										<div class="wpst-serp-desc"></div>
									</div>
									<p class="wpst-log wpst-serp-hint" hidden>网站副标题是空的，模板里的 <code>%sitedesc%</code> 不会显示。可以到 <a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">设置 → 常规</a> 填写「站点副标题」，或从模板里去掉它。</p>
								</div>
							</div>
							<?php $tpl_first = false; ?>
						<?php endforeach; ?>
					</div>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="seo" data-pane="links" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>链接</h2>
						<p>改变网址的选项会让旧网址 301 跳转到新网址。从 Rank Math 切换时请保持和原来一致。</p>
					</div>
					<?php $wpst_toggle_row( 'strip_category_base', ! empty( $seo_settings['strip_category_base'] ), '去掉分类前缀', '/category/news/ 变成 /news/，旧网址自动 301。', '', '分类网址会全部改变；分类和页面同名时页面优先。' ); ?>
					<?php $wpst_toggle_row( 'attachment_redirect', ! empty( $seo_settings['attachment_redirect'] ), '附件页跳转到所属文章', '图片等附件的独立页面 301 到它所属的文章。' ); ?>
					<div data-wpst-depends="attachment_redirect" class="wpst-sub">
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-seo-orphan">无所属文章时跳转到</label><span>留空跳到首页。</span></div>
							<input type="url" id="wpst-seo-orphan" name="attachment_redirect_url" class="wpst-input is-wide" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>" value="<?php echo esc_attr( (string) $seo_settings['attachment_redirect_url'] ); ?>" />
						</div>
					</div>
					<?php $wpst_toggle_row( 'nofollow_external', ! empty( $seo_settings['nofollow_external'] ), '外部链接加 nofollow', '只改文章内容里的链接，输出时添加，不修改数据库。' ); ?>
					<?php $wpst_toggle_row( 'nofollow_image', ! empty( $seo_settings['nofollow_image'] ), '图片链接加 nofollow', '指向图片文件的链接。' ); ?>
					<?php $wpst_toggle_row( 'new_window_external', ! empty( $seo_settings['new_window_external'] ), '外部链接在新标签页打开', '同时加上 rel="noopener"。' ); ?>
					<div class="wpst-row is-stacked">
						<div class="wpst-row-label"><label for="wpst-seo-nfx">不处理的域名</label><span>上面三项都不处理这些域名。每行一个，子域名也算在内。</span></div>
						<textarea id="wpst-seo-nfx" name="nofollow_exclude_domains" rows="3" class="wpst-textarea is-code" placeholder="example.com"><?php echo esc_textarea( (string) $seo_settings['nofollow_exclude_domains'] ); ?></textarea>
					</div>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>图片</h2>
						<p>只在输出时给缺少的 alt / title 补上，已有的不会改，也不会写入数据库。可用 %filename% %title% %count(title)% 等变量。</p>
					</div>
					<?php $wpst_toggle_row( 'img_alt', ! empty( $seo_settings['img_alt'] ), '自动补 alt' ); ?>
					<div data-wpst-depends="img_alt" class="wpst-sub">
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-seo-altf">alt 格式</label></div>
							<input type="text" id="wpst-seo-altf" name="img_alt_format" class="wpst-input is-wide" value="<?php echo esc_attr( (string) $seo_settings['img_alt_format'] ); ?>" />
						</div>
					</div>
					<?php $wpst_toggle_row( 'img_title', ! empty( $seo_settings['img_title'] ), '自动补 title' ); ?>
					<div data-wpst-depends="img_title" class="wpst-sub">
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-seo-titf">title 格式</label></div>
							<input type="text" id="wpst-seo-titf" name="img_title_format" class="wpst-input is-wide" value="<?php echo esc_attr( (string) $seo_settings['img_title_format'] ); ?>" />
						</div>
					</div>
				</section>

				<?php if ( class_exists( 'WooCommerce' ) ) : ?>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>WooCommerce</h2>
						<p>去掉前缀会改变产品和产品分类的网址，旧网址自动 301。与页面或文章同名时，页面和文章优先。</p>
					</div>
					<?php if ( '' === WPST_SEO_Site::product_base() ) : ?>
						<div class="wpst-alert is-warning" role="status">
							<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
							<span>产品固定链接里包含 %product_cat%，「去掉产品前缀」不会生效。</span>
						</div>
					<?php endif; ?>
					<?php $wpst_toggle_row( 'wc_remove_product_base', ! empty( $seo_settings['wc_remove_product_base'] ), '去掉产品前缀', '/' . esc_html( WPST_SEO_Site::product_base() ?: 'product' ) . '/x/ 变成 /x/。', '', '所有产品网址会改变。' ); ?>
					<?php $wpst_toggle_row( 'wc_remove_category_base', ! empty( $seo_settings['wc_remove_category_base'] ), '去掉产品分类前缀', '/' . esc_html( WPST_SEO_Site::product_cat_base() ) . '/x/ 变成 /x/。', '', '所有产品分类网址会改变。' ); ?>
					<?php $wpst_toggle_row( 'wc_remove_parent_slugs', ! empty( $seo_settings['wc_remove_parent_slugs'] ), '产品分类网址去掉父级', '/a/b/ 变成 /b/。', '', '子分类网址会改变。' ); ?>
					<?php $wpst_toggle_row( 'wc_noindex_hidden', ! empty( $seo_settings['wc_noindex_hidden'] ), '隐藏的产品 noindex', '目录可见性设为「隐藏」的产品。' ); ?>
					<?php $wpst_toggle_row( 'wc_remove_generator', ! empty( $seo_settings['wc_remove_generator'] ), '移除 WooCommerce generator 标签' ); ?>
					<div class="wpst-card-body is-divided">
						<div class="wpst-form-grid">
							<div class="wpst-field">
								<label for="wpst-seo-brandtax">品牌分类法 <small>留空自动识别</small></label>
								<input type="text" id="wpst-seo-brandtax" name="wc_brand_taxonomy" class="wpst-input" placeholder="product_brand" value="<?php echo esc_attr( (string) $seo_settings['wc_brand_taxonomy'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-branddef">默认品牌 <small>产品没有品牌时使用</small></label>
								<input type="text" id="wpst-seo-branddef" name="wc_brand_default" class="wpst-input" value="<?php echo esc_attr( (string) $seo_settings['wc_brand_default'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-gtin">GTIN 类型 <small>与 Rank Math 共用数据</small></label>
								<select id="wpst-seo-gtin" name="wc_gtin_type" class="wpst-input">
									<?php foreach ( array( 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'isbn', 'mpn' ) as $gt ) : ?>
										<option value="<?php echo esc_attr( $gt ); ?>" <?php selected( $seo_settings['wc_gtin_type'], $gt ); ?>><?php echo esc_html( strtoupper( $gt ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<p class="wpst-log">品牌分类法自动识别 product_brand、pwb-brand、yith_product_brand、pa_brand。GTIN 字段在产品编辑页「库存」里。</p>
					</div>
				</section>
				<?php endif; ?>
			</div>

			<div class="wpst-pane" data-pane-group="seo" data-pane="social" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head"><h2>社交 Meta</h2><p>Open Graph 与 Twitter 卡片。文章可在编辑页单独设置分享标题、描述和图片。</p></div>
					<div class="wpst-card-body">
						<div class="wpst-form-grid">
							<div class="wpst-field">
								<label for="wpst-seo-fburl">Facebook 主页网址 <small>article:publisher</small></label>
								<input type="url" id="wpst-seo-fburl" name="facebook_url" class="wpst-input" placeholder="https://www.facebook.com/..." value="<?php echo esc_attr( (string) $seo_settings['facebook_url'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-fbau">Facebook 作者 <small>作者资料没填时使用</small></label>
								<input type="url" id="wpst-seo-fbau" name="facebook_author" class="wpst-input" placeholder="https://www.facebook.com/..." value="<?php echo esc_attr( (string) $seo_settings['facebook_author'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-fbad">Facebook Admin <small>fb:admins，逗号分隔</small></label>
								<input type="text" id="wpst-seo-fbad" name="facebook_admins" class="wpst-input" value="<?php echo esc_attr( (string) $seo_settings['facebook_admins'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-fbapp">Facebook App ID <small>fb:app_id</small></label>
								<input type="text" id="wpst-seo-fbapp" name="facebook_app_id" class="wpst-input" value="<?php echo esc_attr( (string) $seo_settings['facebook_app_id'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-tw">Twitter 用户名 <small>不带 @ 也可以</small></label>
								<input type="text" id="wpst-seo-tw" name="twitter_username" class="wpst-input" placeholder="@example" value="<?php echo esc_attr( (string) $seo_settings['twitter_username'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-twc">Twitter 卡片类型</label>
								<select id="wpst-seo-twc" name="twitter_card_type" class="wpst-input">
									<option value="summary_large_image" <?php selected( $seo_settings['twitter_card_type'], 'summary_large_image' ); ?>>大图摘要</option>
									<option value="summary" <?php selected( $seo_settings['twitter_card_type'], 'summary' ); ?>>摘要</option>
								</select>
							</div>
						</div>
						<div class="wpst-field">
							<label for="wpst-seo-prof">其他社交主页 <small>每行一个网址，用于结构化数据的 sameAs</small></label>
							<textarea id="wpst-seo-prof" name="social_profiles" rows="3" class="wpst-textarea is-code"><?php echo esc_textarea( (string) $seo_settings['social_profiles'] ); ?></textarea>
						</div>
					</div>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head is-split">
						<div>
							<h2>站长验证</h2>
							<p>可以粘贴验证码，也可以粘贴整段 &lt;meta&gt; 标签，保存时自动取出验证码。只在首页输出。</p>
						</div>
						<?php echo $wpst_badge( '已填写 ' . $seo_verified . ' / ' . count( $seo_verify_labels ), $seo_verified > 0 ? 'success' : 'neutral' ); // phpcs:ignore ?>
					</div>
					<div class="wpst-card-body">
						<div class="wpst-form-grid is-3">
							<?php foreach ( $seo_verify_labels as $vkey => $vlabel ) : ?>
								<div class="wpst-field">
									<label for="wpst-seo-v-<?php echo esc_attr( $vkey ); ?>"><?php echo esc_html( $vlabel ); ?></label>
									<input type="text" id="wpst-seo-v-<?php echo esc_attr( $vkey ); ?>" name="verify_<?php echo esc_attr( $vkey ); ?>" class="wpst-input" placeholder="<?php echo esc_attr( WPST_SEO::VERIFY[ $vkey ] . ' 的 content 值' ); ?>" value="<?php echo esc_attr( (string) ( $seo_settings[ 'verify_' . $vkey ] ?? '' ) ); ?>" />
								</div>
							<?php endforeach; ?>
						</div>
						<div class="wpst-field">
							<label for="wpst-seo-vc">自定义 meta 标签 <small>每行一个完整的 &lt;meta ...&gt; 标签，其他内容会被忽略</small></label>
							<textarea id="wpst-seo-vc" name="verify_custom" rows="3" class="wpst-textarea is-code" placeholder="&lt;meta name=&quot;xxx-site-verification&quot; content=&quot;...&quot; /&gt;"><?php echo esc_textarea( (string) $seo_settings['verify_custom'] ); ?></textarea>
						</div>
					</div>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="seo" data-pane="schema" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>结构化数据</h2>
						<p>首页输出 Organization（或本地商家 / 个人）和 WebSite；文章页输出 WebPage 与 Article，包含作者、图片、发布者和 sameAs。WooCommerce 的产品结构化数据由 WooCommerce 自己输出，这里只补品牌和 GTIN。</p>
					</div>
					<?php $wpst_toggle_row( 'schema', ! empty( $seo_settings['schema'] ), '输出 JSON-LD 结构化数据', '开启后「最后修改时间」模块不再单独输出 dateModified，避免重复。' ); ?>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-seo-art">文章类型</label><span>文章页 Article 节点使用的类型。</span></div>
						<select id="wpst-seo-art" name="schema_article_type" class="wpst-input">
							<?php foreach ( array( 'BlogPosting' => 'BlogPosting（博客文章）', 'Article' => 'Article（文章）', 'NewsArticle' => 'NewsArticle（新闻）' ) as $art_v => $art_l ) : ?>
								<option value="<?php echo esc_attr( $art_v ); ?>" <?php selected( $seo_settings['schema_article_type'], $art_v ); ?>><?php echo esc_html( $art_l ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>本地 SEO</h2>
						<p>网站代表的组织或个人，用于首页结构化数据和 <code>[wpst_contact_info]</code> 联系信息。</p>
					</div>
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-seo-ltype">网站代表</label></div>
						<select id="wpst-seo-ltype" name="local_type" class="wpst-input">
							<option value="Organization" <?php selected( $seo_settings['local_type'], 'Organization' ); ?>>组织 / 公司</option>
							<option value="Person" <?php selected( $seo_settings['local_type'], 'Person' ); ?>>个人</option>
						</select>
					</div>
					<?php
					$local_groups = array(
						'基本信息' => array(
							'local_name'          => array( '名称', '留空使用网站标题' ),
							'local_legal_name'    => array( '法定名称', '营业登记的全称，例如 XX 有限公司' ),
							'local_alt_name'      => array( '别名 / 简介', '例如 Mechanical seals Manufacturer' ),
							'local_business_type' => array( '商家类型', 'Organization、LocalBusiness、Store、Manufacturer 等' ),
							'local_logo'          => array( 'Logo 网址', '' ),
							'local_url'           => array( '网址', '留空使用首页网址' ),
							'local_email'         => array( '邮箱', '' ),
							'local_phone'         => array( '电话', '' ),
							'local_price_range'   => array( '价格区间', '例如 $$' ),
							'local_slogan'        => array( '标语', '' ),
							'local_founding_date' => array( '成立日期', 'YYYY-MM-DD' ),
							'local_tax_id'        => array( '税号 / 统一编号', '' ),
							'local_tax_id_label'  => array( '编号名称', '例如 統一編號，填了才输出 identifier' ),
						),
						'地址'   => array(
							'_note'                => '组织本身的地址。只有分店地址时留空，在下方「分店」里填。',
							'local_street'         => array( '街道地址', '' ),
							'local_locality'       => array( '城市', '' ),
							'local_region'         => array( '省 / 州', '' ),
							'local_postal'         => array( '邮编', '' ),
							'local_country'        => array( '国家', '' ),
							'local_geo'            => array( '坐标', '纬度,经度，例如 31.23,121.47' ),
							'local_address_format' => array( '地址格式', '{address} {locality} {region} {postalcode} {country}' ),
						),
					);
					foreach ( $local_groups as $lg_title => $lg_rows ) :
						?>
						<div class="wpst-card-body is-divided">
							<h3 class="wpst-subhead"><?php echo esc_html( $lg_title ); ?></h3>
							<?php if ( isset( $lg_rows['_note'] ) ) : ?>
								<p class="wpst-log"><?php echo esc_html( $lg_rows['_note'] ); ?></p>
								<?php unset( $lg_rows['_note'] ); ?>
							<?php endif; ?>
							<div class="wpst-form-grid">
								<?php foreach ( $lg_rows as $lk => $ll ) : ?>
									<div class="wpst-field">
										<label for="wpst-seo-<?php echo esc_attr( $lk ); ?>"><?php echo esc_html( $ll[0] ); ?><?php if ( '' !== $ll[1] ) : ?> <small><?php echo esc_html( $ll[1] ); ?></small><?php endif; ?></label>
										<input type="text" id="wpst-seo-<?php echo esc_attr( $lk ); ?>" name="<?php echo esc_attr( $lk ); ?>" class="wpst-input" value="<?php echo esc_attr( (string) $seo_settings[ $lk ] ); ?>" />
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endforeach; ?>
					<div class="wpst-card-body is-divided">
						<h3 class="wpst-subhead">介绍与服务地区</h3>
						<div class="wpst-form-grid">
							<div class="wpst-field">
								<label for="wpst-seo-local_description">简介 <small>description</small></label>
								<textarea id="wpst-seo-local_description" name="local_description" rows="4" class="wpst-textarea"><?php echo esc_textarea( (string) $seo_settings['local_description'] ); ?></textarea>
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-local_alt_names">其他别名 <small>每行一个，和上面的别名一起输出</small></label>
								<textarea id="wpst-seo-local_alt_names" name="local_alt_names" rows="4" class="wpst-textarea" placeholder="LUMINA&#10;LUMINA Investigations"><?php echo esc_textarea( (string) $seo_settings['local_alt_names'] ); ?></textarea>
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-local_area_served">服务地区 <small>每行一个，可写「类型 | 名称」</small></label>
								<textarea id="wpst-seo-local_area_served" name="local_area_served" rows="3" class="wpst-textarea is-code" placeholder="Country | 台灣"><?php echo esc_textarea( (string) $seo_settings['local_area_served'] ); ?></textarea>
							</div>
						</div>
						<p class="wpst-log">类型可用 Country、State、City、AdministrativeArea、Place；只写名称也可以。</p>
					</div>
					<div class="wpst-card-body is-divided">
						<h3 class="wpst-subhead">营业时间与电话</h3>
						<div class="wpst-form-grid">
							<div class="wpst-field">
								<label for="wpst-seo-hours">营业时间 <small>每行一天</small></label>
								<textarea id="wpst-seo-hours" name="local_hours" rows="4" class="wpst-textarea is-code" placeholder="Monday 09:00-17:00"><?php echo esc_textarea( (string) $seo_settings['local_hours'] ); ?></textarea>
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-phones">其他电话 <small>类型 | 号码</small></label>
								<textarea id="wpst-seo-phones" name="local_phones" rows="4" class="wpst-textarea is-code" placeholder="customer support | +86 21 1234 5678"><?php echo esc_textarea( (string) $seo_settings['local_phones'] ); ?></textarea>
							</div>
						</div>
						<p class="wpst-log">商家类型不是 Organization 时会输出营业时间、价格区间和坐标。营业时间也可写成 <code>Monday-Sunday 00:00-23:59</code>。在页面里插入 <code>[wpst_contact_info]</code><?php /* wpst-github-only:start */ ?>（或 <code>[rank_math_contact_info]</code>）<?php /* wpst-github-only:end */ ?> 显示联系信息，可用 show="name,address,hours,phone,email,social"。</p>
					</div>
					<div class="wpst-card-body is-divided">
						<h3 class="wpst-subhead">客服联系点</h3>
						<p class="wpst-log">填了电话才输出，会排在「其他电话」前面。</p>
						<div class="wpst-form-grid">
							<?php
							$cp_rows = array(
								'local_contact_type'      => array( '类型', '留空为 customer service' ),
								'local_contact_phone'     => array( '电话', '建议用国际格式，例如 +886-809-083-669' ),
								'local_contact_languages' => array( '语言', '逗号分隔，例如 zh-TW, en' ),
								'local_contact_area'      => array( '服务地区', '例如 TW，或 Country | 台灣' ),
							);
							foreach ( $cp_rows as $lk => $ll ) :
								?>
								<div class="wpst-field">
									<label for="wpst-seo-<?php echo esc_attr( $lk ); ?>"><?php echo esc_html( $ll[0] ); ?> <small><?php echo esc_html( $ll[1] ); ?></small></label>
									<input type="text" id="wpst-seo-<?php echo esc_attr( $lk ); ?>" name="<?php echo esc_attr( $lk ); ?>" class="wpst-input" value="<?php echo esc_attr( (string) $seo_settings[ $lk ] ); ?>" />
								</div>
							<?php endforeach; ?>
							<div class="wpst-field">
								<label for="wpst-seo-local_contact_option">联系选项</label>
								<select id="wpst-seo-local_contact_option" name="local_contact_option" class="wpst-input">
									<?php foreach ( array( '' => '不指定', 'TollFree' => '免付费电话（TollFree）', 'HearingImpairedSupported' => '支持听障人士（HearingImpairedSupported）' ) as $co_v => $co_l ) : ?>
										<option value="<?php echo esc_attr( $co_v ); ?>" <?php selected( (string) $seo_settings['local_contact_option'], $co_v ); ?>><?php echo esc_html( $co_l ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-local_contact_hours">服务时间 <small>每行一段</small></label>
								<textarea id="wpst-seo-local_contact_hours" name="local_contact_hours" rows="3" class="wpst-textarea is-code" placeholder="Monday-Sunday 00:00-23:59"><?php echo esc_textarea( (string) $seo_settings['local_contact_hours'] ); ?></textarea>
							</div>
						</div>
					</div>
					<div class="wpst-card-body is-divided">
						<h3 class="wpst-subhead">分店 / 办公室</h3>
						<p class="wpst-log">每个分店输出一个 LocalBusiness，并用 parentOrganization 连到组织，组织的 location 会列出全部分店。电话、网址留空时沿用上面的设置。锚点决定 @id，例如填 office-north 得到 首页网址#office-north。</p>
						<textarea name="local_branches" class="wpst-branches-data" hidden><?php echo esc_textarea( (string) $seo_settings['local_branches'] ); ?></textarea>
						<div class="wpst-branches" data-wpst-branches></div>
						<button type="button" class="wpst-btn" data-wpst-branch-add><?php echo $wpst_icon( 'plus' ); // phpcs:ignore ?>添加分店</button>
						<template id="wpst-branch-tpl">
							<div class="wpst-branch">
								<div class="wpst-branch-head">
									<strong class="wpst-branch-title">分店</strong>
									<button type="button" class="wpst-icon-btn is-danger" data-wpst-branch-remove aria-label="删除分店"><?php echo $wpst_icon( 'trash' ); // phpcs:ignore ?></button>
								</div>
								<div class="wpst-form-grid is-3">
									<?php
									$branch_fields = array(
										'name'     => array( '名称', '例如 XX－北部辦公室' ),
										'id'       => array( '锚点', '例如 office-north' ),
										'type'     => array( '类型', '留空为 LocalBusiness' ),
										'url'      => array( '网址', '' ),
										'phone'    => array( '电话', '' ),
										'street'   => array( '街道地址', '' ),
										'locality' => array( '城市 / 区', '' ),
										'region'   => array( '省 / 州 / 市', '' ),
										'postal'   => array( '邮编', '' ),
										'country'  => array( '国家', '例如 TW' ),
										'geo'      => array( '坐标', '纬度,经度' ),
										'area'     => array( '服务地区', '例如 AdministrativeArea | 台灣北部' ),
									);
									foreach ( $branch_fields as $bf => $bl ) :
										?>
										<div class="wpst-field">
											<label><?php echo esc_html( $bl[0] ); ?><?php if ( '' !== $bl[1] ) : ?> <small><?php echo esc_html( $bl[1] ); ?></small><?php endif; ?></label>
											<input type="text" class="wpst-input" data-branch-field="<?php echo esc_attr( $bf ); ?>" />
										</div>
									<?php endforeach; ?>
									<div class="wpst-field">
										<label>营业时间 <small>每行一段</small></label>
										<textarea rows="2" class="wpst-textarea is-code" data-branch-field="hours" placeholder="Monday-Friday 09:00-18:00"></textarea>
									</div>
								</div>
							</div>
						</template>
					</div>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>面包屑</h2>
						<p>短代码 <code>[wpst_breadcrumb]</code><?php /* wpst-github-only:start */ ?>、主题里的 <code>rank_math_the_breadcrumbs()</code> 和短代码 <code>[rank_math_breadcrumb]</code><?php /* wpst-github-only:end */ ?> 都会输出面包屑，HTML 结构与 Rank Math 相同，原来的样式照样生效。</p>
					</div>
					<?php $wpst_toggle_row( 'breadcrumbs', ! empty( $seo_settings['breadcrumbs'] ), '启用面包屑' ); ?>
					<div data-wpst-depends="breadcrumbs" class="wpst-sub">
						<div class="wpst-check-grid">
							<?php
							$crumb_checks = array(
								'breadcrumbs_schema'        => '输出 BreadcrumbList 结构化数据',
								'breadcrumbs_home'          => '显示首页链接',
								'breadcrumbs_ancestors'     => '显示上级分类',
								'breadcrumbs_hide_taxonomy' => '文章页不显示分类',
								'breadcrumbs_hide_title'    => '不显示当前文章标题',
								'breadcrumbs_blog_page'     => '文章页显示博客页',
							);
							foreach ( $crumb_checks as $cck => $ccl ) :
								?>
								<label class="wpst-check"><input type="checkbox" name="<?php echo esc_attr( $cck ); ?>" <?php checked( ! empty( $seo_settings[ $cck ] ) ); ?> /> <?php echo esc_html( $ccl ); ?></label>
							<?php endforeach; ?>
						</div>
						<div class="wpst-form-grid">
							<?php
							$crumb_rows = array(
								'breadcrumbs_separator'      => array( '分隔符', '' ),
								'breadcrumbs_home_label'     => array( '首页文字', '' ),
								'breadcrumbs_home_link'      => array( '首页链接', '留空为首页' ),
								'breadcrumbs_prefix'         => array( '前缀', '' ),
								'breadcrumbs_archive_format' => array( '归档格式', '%s 为名称' ),
								'breadcrumbs_search_format'  => array( '搜索格式', '%s 为关键词' ),
								'breadcrumbs_404_label'      => array( '404 文字', '' ),
							);
							foreach ( $crumb_rows as $ck => $cl ) :
								?>
								<div class="wpst-field">
									<label for="wpst-seo-<?php echo esc_attr( $ck ); ?>"><?php echo esc_html( $cl[0] ); ?><?php if ( '' !== $cl[1] ) : ?> <small><?php echo esc_html( $cl[1] ); ?></small><?php endif; ?></label>
									<input type="text" id="wpst-seo-<?php echo esc_attr( $ck ); ?>" name="<?php echo esc_attr( $ck ); ?>" class="wpst-input" value="<?php echo esc_attr( (string) $seo_settings[ $ck ] ); ?>" />
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				</section>
			</div>

			<div class="wpst-pane" data-pane-group="seo" data-pane="sitemap" hidden>
				<section class="wpst-card">
					<div class="wpst-card-head">
						<h2>Sitemap</h2>
						<p>网址沿用 Rank Math 的格式：<a class="wpst-link" href="<?php echo esc_url( home_url( '/sitemap_index.xml' ) ); ?>" target="_blank" rel="noopener">sitemap_index.xml</a>、post-sitemap.xml 等，从 Rank Math 切换过来时 Search Console 不用改。带 lastmod，自动去掉 noindex 和密码保护的内容；WordPress 自带的 /wp-sitemap.xml 会 301 跳到这里。勾选的类型如果整类 noindex 或还没有内容，不会出现在索引里，旁边会标出原因。</p>
					</div>
					<?php $wpst_toggle_row( 'sitemap', ! empty( $seo_settings['sitemap'] ), '启用 Sitemap' ); ?>
					<div data-wpst-depends="sitemap" class="wpst-sub">
						<div class="wpst-subhead">包含的内容</div>
						<div class="wpst-check-grid">
							<?php
							$sm_site  = $loader->modules['seo_site'] ?? null;
							$sm_items = array();
							foreach ( WPST_SEO::public_post_types() as $sm_slug => $sm_label ) {
								$sm_items[] = array( 'pt_' . $sm_slug, (string) $sm_slug, (string) $sm_label, 'pt' );
							}
							foreach ( WPST_SEO::public_taxonomies() as $sm_slug => $sm_label ) {
								$sm_items[] = array( 'tax_' . $sm_slug, (string) $sm_slug, (string) $sm_label, 'tax' );
							}
							foreach ( $sm_items as $sm_item ) :
								list( $sm_key, $sm_slug, $sm_label, $sm_kind ) = $sm_item;
								$sm_noindex = ! empty( $seo_settings[ 'noindex_' . $sm_key ] );
								try {
									$sm_status = ( ! empty( $seo_settings['sitemap'] ) && ! $sm_noindex && $sm_site instanceof WPST_SEO_Site ) ? $sm_site->sitemap_item_status( $sm_kind, $sm_slug ) : '';
								} catch ( Throwable $e ) {
									$sm_status = '';
								}
								?>
								<label class="wpst-check"><input type="checkbox" name="<?php echo esc_attr( 'sitemap_' . $sm_key ); ?>" <?php checked( ! empty( $seo_settings[ 'sitemap_' . $sm_key ] ) ); ?> /> <span class="wpst-check-text"><?php echo esc_html( $sm_label ); ?></span> <code><?php echo esc_html( $sm_slug ); ?></code>
									<span class="wpst-badge is-warning" data-wpst-depends="<?php echo esc_attr( 'noindex_' . $sm_key ); ?>" title="<?php echo esc_attr( '「标题与 Meta」里把这一类设成了整类 noindex，勾选了也不会进 Sitemap。' ); ?>" <?php echo $sm_noindex ? '' : 'hidden'; ?>>已整类 noindex，不会收录</span>
									<?php
									if ( 'terms_hidden' === $sm_status ) :
										$sm_hidden = $sm_site->sitemap_hidden_terms( $sm_slug );
										$sm_names  = implode( '、', array_map( static fn( $h ) => $h['name'], $sm_hidden ) );
										$sm_noidx  = count( array_filter( $sm_hidden, static fn( $h ) => 'noindex' === $h['reason'] ) );
										?>
										<a class="wpst-badge is-warning" href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=' . rawurlencode( $sm_slug ) ) ); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr( '有文章的「' . $sm_names . '」' . ( $sm_noidx ? '各自的 SEO 设置里勾了 noindex（前台也是 noindex）' : '都在下面的「排除的分类 ID」里' ) . '，所以不进 Sitemap。要收录：打开每个分类的编辑页，在 Robots 里取消 noindex 后保存' . ( $sm_noidx < count( $sm_hidden ) ? '，并把它从排除的分类 ID 里删掉' : '' ) . '。' ); ?>"><?php echo esc_html( $sm_noidx ? '有文章的分类都单独设了 noindex' : '有文章的分类都被排除了' ); ?></a>
									<?php endif; ?>
									<?php if ( 'empty' === $sm_status ) : ?>
										<span class="wpst-badge" title="<?php echo esc_attr( 'tax' === $sm_kind ? '没有任何分类下有已发布的文章（或都被排除 / 设为 noindex），所以 sitemap_index.xml 里暂时没有这一项，有内容后会自动出现。' : '没有可收录的已发布内容（或都被排除 / 设为 noindex），所以 sitemap_index.xml 里暂时没有这一项。' ); ?>">暂无可收录内容</span>
									<?php endif; ?>
								</label>
							<?php endforeach; ?>
							<label class="wpst-check"><input type="checkbox" name="sitemap_users" <?php checked( ! empty( $seo_settings['sitemap_users'] ) ); ?> /> <span class="wpst-check-text">作者页</span>
								<?php
								try {
									$sm_author = ( ! empty( $seo_settings['sitemap'] ) && $sm_site instanceof WPST_SEO_Site ) ? $sm_site->author_sitemap_status() : '';
								} catch ( Throwable $e ) {
									$sm_author = '';
								}
								$sm_author_badges = array(
									'disabled' => array( '已关闭作者归档，不会生成', '「基础设置」里开了「关闭作者归档」，作者页会 301 跳到首页，所以不生成作者 sitemap。要收录作者页，先关掉那个开关。' ),
									'blocked'  => array( '已开阻止用户枚举，不会生成', '「安全」里开了「阻止用户枚举」，作者 sitemap 会列出作者的登录名，所以不会生成。要收录作者页，先关掉那个开关。' ),
									'noindex'  => array( '作者归档是 noindex，不会生成', '「基础设置」里开了「作者归档 noindex」，只有单独标记为 index 的作者才会进 Sitemap，目前一个都没有。' ),
									'empty'    => array( '暂无可收录内容', '没有发表过文章的作者，或作者都单独设了 noindex。' ),
								);
								if ( isset( $sm_author_badges[ $sm_author ] ) ) :
									?>
									<span class="wpst-badge<?php echo 'empty' === $sm_author ? '' : ' is-warning'; ?>" title="<?php echo esc_attr( $sm_author_badges[ $sm_author ][1] ); ?>"><?php echo esc_html( $sm_author_badges[ $sm_author ][0] ); ?></span>
								<?php endif; ?>
							</label>
						</div>
						<div class="wpst-form-grid">
							<div class="wpst-field">
								<label for="wpst-seo-smx">排除的文章 ID <small>逗号分隔</small></label>
								<input type="text" id="wpst-seo-smx" name="sitemap_exclude_ids" class="wpst-input" placeholder="12, 34" value="<?php echo esc_attr( (string) $seo_settings['sitemap_exclude_ids'] ); ?>" />
							</div>
							<div class="wpst-field">
								<label for="wpst-seo-smt">排除的分类 ID <small>逗号分隔</small></label>
								<input type="text" id="wpst-seo-smt" name="sitemap_exclude_terms" class="wpst-input" placeholder="5, 8" value="<?php echo esc_attr( (string) $seo_settings['sitemap_exclude_terms'] ); ?>" />
							</div>
						</div>
					</div>
				</section>

				<section class="wpst-card">
					<?php
					$hs_page = (int) ( $seo_settings['html_sitemap_page'] ?? 0 );
					$hs_post = $hs_page > 0 ? get_post( $hs_page ) : null;
					$hs_live = is_object( $hs_post ) && 'page' === $hs_post->post_type && 'publish' === $hs_post->post_status;
					?>
					<div class="wpst-card-head<?php echo $hs_live ? ' is-split' : ''; ?>">
						<div>
							<h2>HTML 网站地图</h2>
							<p>给访客看的网站地图页面，按页面、文章、分类列出链接，方便访客找内容，也给搜索引擎多一条内链入口。收录范围和上面的 XML Sitemap 一致：同样的勾选类型，排除的 ID、noindex 和密码保护的内容都不显示。XML Sitemap 仍然保留，搜索引擎靠它抓取。</p>
						</div>
						<?php if ( $hs_live ) : ?>
							<a class="wpst-link" href="<?php echo esc_url( (string) get_permalink( $hs_page ) ); ?>" target="_blank" rel="noopener">查看页面<?php echo $wpst_icon( 'arrow', 'is-sm' ); // phpcs:ignore ?></a>
						<?php endif; ?>
					</div>
					<?php
					$hs_desc = '也可以在任意页面或文章里放短代码 <code>[wpst_html_sitemap]</code>';
					/* wpst-github-only:start */
					$hs_desc .= '（Rank Math 的 <code>[rank_math_html_sitemap]</code> 也能用）';
					/* wpst-github-only:end */
					$wpst_toggle_row( 'html_sitemap', ! empty( $seo_settings['html_sitemap'] ), '启用 HTML 网站地图', $hs_desc . '。' );
					?>
					<div data-wpst-depends="html_sitemap" class="wpst-sub">
						<div class="wpst-row">
							<div class="wpst-row-label"><label for="wpst-seo-hsp">显示在哪个页面</label><span>网站地图会加在这个页面正文的后面（页面里已经放了短代码就显示在短代码的位置）。选「自动创建」并保存后，会新建一个「网站地图」页面。</span></div>
							<select id="wpst-seo-hsp" name="html_sitemap_page" class="wpst-input">
								<option value="0" <?php selected( $hs_live, false ); ?>>自动创建</option>
								<?php foreach ( get_pages( array( 'post_status' => 'publish', 'sort_column' => 'menu_order,post_title' ) ) as $hs_opt ) : ?>
									<option value="<?php echo esc_attr( (string) $hs_opt->ID ); ?>" <?php selected( $hs_live && $hs_page === (int) $hs_opt->ID ); ?>><?php echo esc_html( '' !== $hs_opt->post_title ? $hs_opt->post_title : '#' . $hs_opt->ID ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>
				</section>

				<section class="wpst-card">
					<div class="wpst-card-head is-split">
						<div>
							<h2>robots.txt</h2>
							<p>留空则使用 WordPress 默认内容。没有 Sitemap 行时会自动加上；指向 wp-sitemap.xml 的行会改成 sitemap_index.xml。</p>
						</div>
						<a class="wpst-link" href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" rel="noopener">查看线上版本<?php echo $wpst_icon( 'arrow', 'is-sm' ); // phpcs:ignore ?></a>
					</div>
					<?php if ( WPST_SEO_Site::physical_robots_exists() ) : ?>
						<div class="wpst-alert is-warning" role="status">
							<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
							<span>网站根目录有一个真实的 robots.txt 文件，访客看到的是那个文件，这里的内容不会生效。</span>
						</div>
					<?php endif; ?>
					<div class="wpst-card-body">
						<textarea id="wpst-seo-robots" name="robots_txt" rows="10" class="wpst-textarea is-code" aria-label="robots.txt 内容" placeholder="User-agent: *&#10;Disallow: /wp-admin/&#10;Allow: /wp-admin/admin-ajax.php"><?php echo esc_textarea( (string) $seo_settings['robots_txt'] ); ?></textarea>
					</div>
				</section>
			</div>
		</form>

		<div class="wpst-pane" data-pane-group="seo" data-pane="titles" hidden>
			<section class="wpst-card">
				<div class="wpst-card-head is-split">
					<div>
						<h2>对比预览：启用前后标题是否一致</h2>
						<p>在 Rank Math 仍启用时运行：随机抽 8 篇已发布文章，对比网页上现在的标题与描述和本模块按当前设置输出的结果，并扫描本模块不支持的变量。</p>
					</div>
					<span id="wpst-seo-compare-badge"></span>
				</div>
				<div class="wpst-card-body">
					<div class="wpst-head-actions">
						<button type="button" class="wpst-btn is-primary" id="wpst-seo-compare"><?php echo $wpst_icon( 'search' ); // phpcs:ignore ?>运行对比预览</button>
					</div>
					<div id="wpst-seo-compare-result" aria-live="polite"></div>
				</div>
			</section>
		</div>

		<div class="wpst-pane" data-pane-group="seo" data-pane="tools" hidden>
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>迁移与备份</h2>
					<p>导入 Rank Math 的重定向规则到「重定向与 404」模块（已存在的源网址会跳过），以及导出或导入本页设置。</p>
				</div>
				<div class="wpst-card-body">
					<div class="wpst-head-actions">
						<button type="button" class="wpst-btn" id="wpst-seo-import-redirects"><?php echo $wpst_icon( 'redirect' ); // phpcs:ignore ?>导入 Rank Math 重定向</button>
						<button type="button" class="wpst-btn" id="wpst-seo-export"><?php echo $wpst_icon( 'upload' ); // phpcs:ignore ?>导出设置</button>
						<label class="wpst-btn" for="wpst-seo-import-file"><?php echo $wpst_icon( 'file' ); // phpcs:ignore ?>导入设置</label>
						<input type="file" id="wpst-seo-import-file" accept="application/json,.json" hidden />
					</div>
				</div>
			</section>

			<section class="wpst-card" id="wpst-htaccess-card">
				<div class="wpst-card-head is-split">
					<div>
						<h2>编辑 .htaccess</h2>
						<p>保存前自动备份（保留 10 份），保存后若首页返回 5xx 会自动恢复。</p>
					</div>
					<?php echo $wpst_badge( '高风险', 'danger' ); // phpcs:ignore ?>
				</div>
				<div class="wpst-card-body">
					<?php if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) : ?>
						<p class="wpst-log">wp-config.php 设置了 DISALLOW_FILE_EDIT，只能查看。</p>
					<?php endif; ?>
					<div class="wpst-alert is-warning" role="status">
						<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
						<span>.htaccess 写错会让整个网站打不开。只改你明白的部分，不要删除 # BEGIN WordPress 到 # END WordPress 之间的内容。</span>
					</div>
					<textarea id="wpst-htaccess-content" rows="16" class="wpst-textarea is-code" spellcheck="false" aria-label=".htaccess 内容" placeholder="点「载入」读取当前内容"></textarea>
					<label class="wpst-check"><input type="checkbox" id="wpst-htaccess-confirm" /> 我了解修改 .htaccess 的风险</label>
					<div class="wpst-head-actions">
						<button type="button" class="wpst-btn" id="wpst-htaccess-load">载入</button>
						<button type="button" class="wpst-btn is-primary" id="wpst-htaccess-save" disabled>保存 .htaccess</button>
					</div>
					<div id="wpst-htaccess-backups" class="wpst-log"></div>
				</div>
			</section>
		</div>

	<?php elseif ( 'antispam' === $active_tab ) : ?>

		<header class="wpst-page-head">
			<div>
				<h1 class="wpst-title">反垃圾评论</h1>
				<p class="wpst-lead">完全在本机运行的反垃圾保护，不需要 API 密钥，也不会把评论发送到第三方。</p>
			</div>
		</header>

		<?php $wpst_module_card( 'antispam', '启用反垃圾评论', '本机运行的蜜罐与可选规则，无需 API 密钥。' ); ?>

		<section class="wpst-stats" aria-label="拦截统计">
			<div class="wpst-stat">
				<div class="wpst-stat-top"><span>今日拦截</span><?php echo $wpst_badge( '今天', 'neutral' ); // phpcs:ignore ?></div>
				<div class="wpst-stat-value"><?php echo esc_html( (string) (int) ( $antispam_stats['today'] ?? 0 ) ); ?> <small>次</small></div>
			</div>
			<div class="wpst-stat">
				<div class="wpst-stat-top"><span>累计拦截</span><?php echo $wpst_badge( '全部', 'neutral' ); // phpcs:ignore ?></div>
				<div class="wpst-stat-value"><?php echo esc_html( (string) (int) ( $antispam_stats['total'] ?? 0 ) ); ?> <small>次</small></div>
				<div class="wpst-stat-foot"><a class="wpst-link" href="<?php echo esc_url( admin_url( 'edit-comments.php?comment_status=spam' ) ); ?>">查看垃圾评论<?php echo $wpst_icon( 'arrow', 'is-sm' ); // phpcs:ignore ?></a></div>
			</div>
		</section>

		<form class="wpst-settings-form" data-group="antispam">
			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>基础防护</h2>
					<p>以下选项不会影响真人访客，默认开启。已登录用户的评论始终不做检查。</p>
				</div>
				<?php $wpst_toggle_row( 'honeypot', ! empty( $antispam_settings['honeypot'] ), '隐藏蜜罐字段', '在评论表单中加入一个访客看不到的字段，机器人填写后即判定为垃圾评论。' ); ?>
				<?php $wpst_toggle_row( 'disable_pingbacks', ! empty( $antispam_settings['disable_pingbacks'] ), '关闭 Trackback / Pingback', '拒绝其他网站发来的引用通告，这是垃圾评论的主要来源之一。' ); ?>
				<div class="wpst-row">
					<div class="wpst-row-label"><label for="wpst-as-act">拦截后的处理</label><span>放入「垃圾评论」可在误判时一键恢复。</span></div>
					<select id="wpst-as-act" name="spam_action" class="wpst-input">
						<option value="spam" <?php selected( $antispam_settings['spam_action'] ?? 'spam', 'spam' ); ?>>放入垃圾评论（推荐）</option>
						<option value="discard" <?php selected( $antispam_settings['spam_action'] ?? 'spam', 'discard' ); ?>>直接拒绝，不保存</option>
					</select>
				</div>
			</section>

			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>进阶规则</h2>
					<p>拦截力更强，但在特定情况下可能误伤真人访客，默认关闭，请按需开启。</p>
				</div>
				<?php $wpst_toggle_row( 'min_time', ! empty( $antispam_settings['min_time'] ), '最短提交时间', '页面打开后过快提交的评论判定为机器人。', '', '打字极快或使用自动填充的访客可能被误判。' ); ?>
				<div data-wpst-depends="min_time" class="wpst-sub">
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-as-mt">最短时间</label></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-as-mt" name="min_time_seconds" class="wpst-input is-num" min="1" value="<?php echo esc_attr( (string) ( $antispam_settings['min_time_seconds'] ?? 3 ) ); ?>" /><span>秒</span></div>
					</div>
				</div>
				<?php $wpst_toggle_row( 'js_token', ! empty( $antispam_settings['js_token'] ), 'JavaScript 验证', '提交时由浏览器脚本附加验证码，不执行 JS 的机器人会被拦截。', '', '禁用 JavaScript 的访客将无法评论；与页面缓存兼容。' ); ?>
				<?php $wpst_toggle_row( 'max_links', ! empty( $antispam_settings['max_links'] ), '限制链接数量', '链接数超过上限的评论转入待审核，而不是直接判为垃圾。', '', '正常分享多个链接的访客需要等待审核。' ); ?>
				<div data-wpst-depends="max_links" class="wpst-sub">
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-as-ml">最多链接数</label></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-as-ml" name="max_links_count" class="wpst-input is-num" min="0" value="<?php echo esc_attr( (string) ( $antispam_settings['max_links_count'] ?? 3 ) ); ?>" /><span>个</span></div>
					</div>
				</div>
				<?php $wpst_toggle_row( 'blocklist', ! empty( $antispam_settings['blocklist'] ), '关键词 / 邮箱 / IP 黑名单', '名称、邮箱、网址、内容或 IP 包含任意一项即判为垃圾评论。', '', '过短的关键词可能匹配到正常评论。' ); ?>
				<div data-wpst-depends="blocklist" class="wpst-sub">
					<div class="wpst-row is-stacked">
						<div class="wpst-row-label"><label for="wpst-as-bl">黑名单</label><span>每行一个，不区分大小写。</span></div>
						<textarea id="wpst-as-bl" name="blocklist_terms" rows="5" class="wpst-textarea is-code"><?php echo esc_textarea( (string) ( $antispam_settings['blocklist_terms'] ?? '' ) ); ?></textarea>
					</div>
				</div>
				<?php $wpst_toggle_row( 'block_chinese', ! empty( $antispam_settings['block_chinese'] ), '拦截含中文的评论', '名称或内容含任何汉字的评论判为垃圾评论，适合英文站。', '', '用中文留言的真人访客会被拦截；中文站请勿开启。' ); ?>
				<?php $wpst_toggle_row( 'rate_limit', ! empty( $antispam_settings['rate_limit'] ), '同一 IP 评论频率限制', '同一 IP 在设定时间内只能发表一条评论。访客 IP 按「安全防护 → 访客 IP 来源」识别。', '', '共用网络（公司、学校）的访客可能被暂时限制。' ); ?>
				<?php if ( WPST_Security::cloudflare_source_mismatch( (string) $sec_settings['ip_source'] ) ) : ?>
					<div class="wpst-alert is-warning" role="status">
						<?php echo $wpst_icon( 'alert' ); // phpcs:ignore ?>
						<span>检测到网站经过 Cloudflare，但访客 IP 来源仍是 REMOTE_ADDR，评论频率限制会把所有访客当成同一批 IP。</span>
						<a href="<?php echo esc_url( $page_url( 'security' ) ); ?>">前往修改 IP 来源</a>
					</div>
				<?php endif; ?>
				<div data-wpst-depends="rate_limit" class="wpst-sub">
					<div class="wpst-row">
						<div class="wpst-row-label"><label for="wpst-as-rl">间隔时间</label></div>
						<div class="wpst-input-unit"><input type="number" id="wpst-as-rl" name="rate_limit_seconds" class="wpst-input is-num" min="5" value="<?php echo esc_attr( (string) ( $antispam_settings['rate_limit_seconds'] ?? 60 ) ); ?>" /><span>秒</span></div>
					</div>
				</div>
			</section>

			<section class="wpst-card">
				<div class="wpst-card-head">
					<h2>扩展保护</h2>
					<p>把蜜罐防护套用到评论以外的表单，默认关闭。</p>
				</div>
				<?php $wpst_toggle_row( 'protect_login', ! empty( $antispam_settings['protect_login'] ), '保护登录与注册页', '在 wp-login.php 的登录和注册表单加入蜜罐字段。', '', '少数密码管理器可能自动填写隐藏字段，导致登录被拒。' ); ?>
				<?php $wpst_toggle_row( 'protect_forms', ! empty( $antispam_settings['protect_forms'] ), '保护表单插件', '为 Contact Form 7 与 WPForms 的表单加入蜜罐字段。', '', '少数浏览器自动填充可能误填隐藏字段。' ); ?>
			</section>
		</form>

	<?php endif; ?>

		<div class="wpst-savebar" id="wpst-savebar" hidden>
			<span id="wpst-savebar-text">有未保存的更改</span>
			<div class="wpst-head-actions">
				<button type="button" class="wpst-btn is-ghost" id="wpst-savebar-discard">放弃</button>
				<button type="button" class="wpst-btn is-primary" id="wpst-savebar-save">保存更改</button>
			</div>
		</div>

		</div>
	</main>
</div>
<div id="wpst-toast" class="wpst-toast" role="status" aria-live="polite" hidden></div>
</div>
