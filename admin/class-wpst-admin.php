<?php
/**
 * Unified Simplified Chinese Admin Dashboard, Admin Bar quick actions, and AJAX handlers.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Admin {

	/**
	 * Main plugin loader.
	 *
	 * @var WPST_Loader
	 */
	private WPST_Loader $loader;

	/**
	 * Hook suffixes of the plugin's admin pages.
	 *
	 * @var array<int, string>
	 */
	private array $page_hooks = array();

	/**
	 * Constructor.
	 *
	 * @param WPST_Loader $loader Loader instance.
	 */
	public function __construct( WPST_Loader $loader ) {
		$this->loader = $loader;
	}

	/**
	 * Register admin menus, assets, admin bar, and AJAX endpoints.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_bar_menu', array( $this, 'register_admin_bar' ), 100 );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );

		// Settings & tool AJAX endpoints.
		add_action( 'wp_ajax_wpst_save_settings', array( $this, 'ajax_save_settings' ) );
		add_action( 'wp_ajax_wpst_bulk_featured', array( $this, 'ajax_bulk_featured' ) );
		add_action( 'wp_ajax_wpst_bulk_optimize_images', array( $this, 'ajax_bulk_optimize_images' ) );
		add_action( 'wp_ajax_wpst_single_optimize_image', array( $this, 'ajax_single_optimize_image' ) );
		add_action( 'wp_ajax_wpst_restore_image', array( $this, 'ajax_restore_image' ) );
		add_action( 'wp_ajax_wpst_cache_action', array( $this, 'ajax_cache_action' ) );
		add_action( 'wp_ajax_wpst_db_clean', array( $this, 'ajax_db_clean' ) );
		/* wpst-github-only:start */
		add_action( 'wp_ajax_wpst_check_github_update', array( $this, 'ajax_check_github_update' ) );
		add_action( 'wp_ajax_wpst_update_self', array( $this, 'ajax_update_self' ) );
		/* wpst-github-only:end */
		add_action( 'wp_ajax_wpst_security_action', array( $this, 'ajax_security_action' ) );
		add_action( 'wp_ajax_wpst_seo_action', array( $this, 'ajax_seo_action' ) );
	}

	/**
	 * Register top-level admin menu and submenus.
	 *
	 * @return void
	 */
	public function register_menus(): void {
		$this->page_hooks[] = (string) add_menu_page(
			__( 'WP Super Toolkit 超级工具箱', 'wp-super-toolkit' ),
			__( '超级工具箱', 'wp-super-toolkit' ),
			'manage_options',
			'wp-super-toolkit',
			array( $this, 'render_page' ),
			'dashicons-superhero-alt',
			60
		);

		$submenus = array(
			'wp-super-toolkit'             => __( '总览', 'wp-super-toolkit' ),
			/* wpst-github-only:start */
			'wp-super-toolkit-snippets'    => __( '代码片段', 'wp-super-toolkit' ),
			/* wpst-github-only:end */
			'wp-super-toolkit-redirection' => __( '重定向与 404', 'wp-super-toolkit' ),
			'wp-super-toolkit-content'     => __( '修改时间与特色图', 'wp-super-toolkit' ),
			'wp-super-toolkit-images'      => __( '图片优化', 'wp-super-toolkit' ),
			'wp-super-toolkit-performance' => __( '性能与缓存', 'wp-super-toolkit' ),
			'wp-super-toolkit-antispam'    => __( '反垃圾评论', 'wp-super-toolkit' ),
			'wp-super-toolkit-security'    => __( '安全防护', 'wp-super-toolkit' ),
			'wp-super-toolkit-seo'         => __( '基础 SEO', 'wp-super-toolkit' ),
			'wp-super-toolkit-settings'    => __( '设置与更新', 'wp-super-toolkit' ),
		);

		foreach ( $submenus as $slug => $label ) {
			$this->page_hooks[] = (string) add_submenu_page(
				'wp-super-toolkit',
				$label,
				$label,
				'manage_options',
				$slug,
				array( $this, 'render_page' )
			);
		}
	}

	/**
	 * Flag plugin screens on <body> so the stylesheet can give them a full-bleed canvas.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public function admin_body_class( $classes ): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- admin page slug, only compared.
		if ( 0 === strpos( $page, 'wp-super-toolkit' ) ) {
			$classes .= ' wpst-screen';
		}
		return (string) $classes;
	}

	/**
	 * Enqueue dashboard CSS, JS, and CodeMirror editor.
	 *
	 * @param string $hook Current admin hook.
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		// Only the plugin's own screens (the hook suffixes add_menu_page()/add_submenu_page()
		// returned) and the Media Library, which shows the image optimizer column.
		$is_media = ( 'upload.php' === $hook );
		$is_wpst  = in_array( $hook, $this->page_hooks, true );

		if ( ! $is_wpst && ! $is_media ) {
			return;
		}

		wp_enqueue_style( 'wpst-admin-css', WPST_PLUGIN_URL . 'admin/assets/css/admin.css', array(), WPST_VERSION );
		wp_enqueue_script( 'wpst-admin-js', WPST_PLUGIN_URL . 'admin/assets/js/admin.js', array(), WPST_VERSION, true );

		$cm_settings = null;
		/* wpst-github-only:start */
		if ( $is_wpst && 'snippets' === $this->resolve_active_tab() && function_exists( 'wp_enqueue_code_editor' ) ) {
			$cm_settings = wp_enqueue_code_editor( array( 'type' => 'application/x-httpd-php' ) );
		}
		/* wpst-github-only:end */

		wp_localize_script(
			'wpst-admin-js',
			'WPSTAdmin',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'restBase'     => esc_url_raw( rest_url() ),
				'restNonce'    => wp_create_nonce( 'wp_rest' ),
				'ajaxNonce'    => wp_create_nonce( 'wpst_admin_nonce' ),
				'pluginsUrl'   => admin_url( 'plugins.php' ),
				'codeMirror'   => $cm_settings,
				'conflicts'    => $this->loader->conflicts,
				'activeTab'    => $this->resolve_active_tab(),
			)
		);
	}

	/**
	 * Register Admin Bar quick actions for cache management & Safe Mode.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Admin bar object.
	 * @return void
	 */
	public function register_admin_bar( $wp_admin_bar ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => 'wpst-toolbar',
				'title' => '⚡ ' . __( '超级工具箱', 'wp-super-toolkit' ),
				'href'  => admin_url( 'admin.php?page=wp-super-toolkit' ),
			)
		);

		$wp_admin_bar->add_node(
			array(
				'id'     => 'wpst-clear-cache',
				'parent' => 'wpst-toolbar',
				'title'  => __( '清除所有页面缓存', 'wp-super-toolkit' ),
				'href'   => wp_nonce_url( admin_url( 'admin.php?page=wp-super-toolkit-performance&wpst_quick=purge_all' ), 'wpst_quick_purge_all' ),
			)
		);

		$wp_admin_bar->add_node(
			array(
				'id'     => 'wpst-preload-cache',
				'parent' => 'wpst-toolbar',
				'title'  => __( '立即预加载站点缓存', 'wp-super-toolkit' ),
				'href'   => wp_nonce_url( admin_url( 'admin.php?page=wp-super-toolkit-performance&wpst_quick=preload' ), 'wpst_quick_preload' ),
			)
		);

		$wp_admin_bar->add_node(
			array(
				'id'     => 'wpst-purge-preload-cache',
				'parent' => 'wpst-toolbar',
				'title'  => __( '清除并预加载缓存', 'wp-super-toolkit' ),
				'href'   => wp_nonce_url( admin_url( 'admin.php?page=wp-super-toolkit-performance&wpst_quick=purge_preload' ), 'wpst_quick_purge_preload' ),
			)
		);

		/* wpst-github-only:start */
		$wp_admin_bar->add_node(
			array(
				'id'     => 'wpst-safe-mode',
				'parent' => 'wpst-toolbar',
				'title'  => __( '代码片段安全模式入口', 'wp-super-toolkit' ),
				'href'   => admin_url( 'admin.php?page=wp-super-toolkit-snippets&snippets-safe-mode=1' ),
			)
		);
		/* wpst-github-only:end */
	}

	/**
	 * Resolve active UI tab from page slug or query param.
	 *
	 * @return string
	 */
	public function resolve_active_tab(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : 'wp-super-toolkit'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- admin page slug, only compared.
		$map  = array(
			'wp-super-toolkit'             => 'overview',
			/* wpst-github-only:start */
			'wp-super-toolkit-snippets'    => 'snippets',
			/* wpst-github-only:end */
			'wp-super-toolkit-redirection' => 'redirection',
			'wp-super-toolkit-content'     => 'content',
			'wp-super-toolkit-images'      => 'images',
			'wp-super-toolkit-performance' => 'performance',
			'wp-super-toolkit-antispam'    => 'antispam',
			'wp-super-toolkit-security'    => 'security',
			'wp-super-toolkit-seo'         => 'seo',
			'wp-super-toolkit-settings'    => 'settings',
		);
		return $map[ $page ] ?? 'overview';
	}

	/**
	 * Render main dashboard view.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '您没有权限访问此页面。', 'wp-super-toolkit' ) );
		}

		// The page loads these whether or not their modules are on; a half-copied update must
		// show a message instead of a fatal error.
		$missing = self::missing_files(
			array(
				'admin/views/dashboard.php',
				'includes/modules/security/class-wpst-security.php',
				'includes/modules/seo/class-wpst-seo.php',
				'includes/modules/seo/class-wpst-seo-site.php',
				'includes/modules/image-optimizer/class-wpst-image-analyzer.php',
				'includes/modules/image-optimizer/class-wpst-image-engine.php',
				'includes/modules/performance/class-wpst-cloudflare.php',
			)
		);
		if ( ! empty( $missing ) ) {
			echo '<div class="wrap"><div class="notice notice-error"><p><strong>WP Super Toolkit：</strong>' . esc_html( '插件文件不完整（缺少 ' . implode( '、', $missing ) . '），设置页暂时无法打开。请到「插件」页重新安装或更新本插件。' ) . '</p></div></div>';
			return;
		}

		// Handle admin bar quick actions safely.
		$quick = isset( $_GET['wpst_quick'] ) ? sanitize_key( wp_unslash( (string) $_GET['wpst_quick'] ) ) : '';
		if ( '' !== $quick && ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '', 'wpst_quick_' . $quick ) ) {
			$quick = '';
		}
		if ( 'purge_all' === $quick && isset( $this->loader->modules['page_cache'] ) ) {
			$this->loader->modules['page_cache']->purge_all( true );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( '已清除所有静态页面缓存与压缩静态资源。', 'wp-super-toolkit' ) . '</p></div>';
		} elseif ( 'purge_preload' === $quick && isset( $this->loader->modules['preloader'] ) ) {
			$this->loader->modules['preloader']->purge_and_preload();
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( '已清除所有页面缓存，并启动站点地图缓存预加载队列。', 'wp-super-toolkit' ) . '</p></div>';
		} elseif ( 'preload' === $quick && isset( $this->loader->modules['preloader'] ) ) {
			$this->loader->modules['preloader']->start_sitemap_preload();
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( '已启动站点地图缓存预加载队列。', 'wp-super-toolkit' ) . '</p></div>';
		}

		$loader             = $this->loader;
		$active_tab         = $this->resolve_active_tab();
		$modules_settings   = $loader->get_module_switches();
		$general_settings   = get_option( 'wpst_general_settings', array() );
		$last_mod_settings  = isset( $loader->modules['last_modified'] ) ? $loader->modules['last_modified']->get_settings() : get_option( 'wpst_last_modified_settings', array() );
		$auto_feat_settings = isset( $loader->modules['auto_featured_image'] ) ? $loader->modules['auto_featured_image']->get_settings() : get_option( 'wpst_auto_featured_settings', array() );
		$img_opt_settings   = isset( $loader->modules['image_optimizer'] ) ? $loader->modules['image_optimizer']->get_settings() : get_option( 'wpst_image_optimizer_settings', array() );
		$perf_settings      = get_option( 'wpst_performance_settings', array() );
		$antispam_settings  = isset( $loader->modules['antispam'] ) ? $loader->modules['antispam']->get_settings() : get_option( 'wpst_antispam_settings', array() );
		$antispam_stats     = isset( $loader->modules['antispam'] ) ? $loader->modules['antispam']->get_stats() : array( 'total' => 0, 'today' => 0 );
		$sec_module         = $loader->modules['security'] ?? null;
		if ( null === $sec_module ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/security/class-wpst-security.php';
		}
		$sec_settings  = null !== $sec_module ? $sec_module->get_settings() : array_merge( WPST_Security::defaults(), (array) get_option( WPST_Security::OPTION, array() ) );
		$sec_lockouts  = null !== $sec_module ? $sec_module->get_lockouts() : array();
		$sec_client_ip = null !== $sec_module ? $sec_module->get_client_ip() : WPST_Request::ip();

		if ( ! class_exists( 'WPST_SEO' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo.php';
		}
		if ( ! class_exists( 'WPST_SEO_Site' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-site.php';
		}
		$seo_module   = $loader->modules['seo'] ?? new WPST_SEO();
		$seo_settings = $seo_module->get_settings();
		$seo_conflict = (string) ( $loader->conflicts['seo'] ?? '' );

		// Each status figure is computed on its own: a disabled module or one failing query must not take
		// down every plugin page (which would also lock the site out of the module switches).
		$wpst_block_errors = array();
		$img_caps          = $this->safe_block(
			$wpst_block_errors,
			'图片引擎检测',
			static function () use ( $loader ): array {
				if ( isset( $loader->modules['image_optimizer'] ) ) {
					return $loader->modules['image_optimizer']->engine->get_capabilities();
				}
				// The image optimizer files are only loaded while that module is on.
				if ( ! class_exists( 'WPST_Image_Analyzer' ) ) {
					require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-analyzer.php';
				}
				if ( ! class_exists( 'WPST_Image_Engine' ) ) {
					require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-engine.php';
				}
				return ( new WPST_Image_Engine() )->get_capabilities();
			},
			array()
		);
		$img_stats        = $this->safe_block( $wpst_block_errors, '图片统计', static fn() => isset( $loader->modules['image_optimizer'] ) ? $loader->modules['image_optimizer']->get_library_stats() : array(), array() );
		$img_bulk_running = (bool) $this->safe_block( $wpst_block_errors, '批量优化状态', static fn() => isset( $loader->modules['image_optimizer'] ) && $loader->modules['image_optimizer']->is_bulk_running(), false );
		$missing_thumb    = (int) $this->safe_block( $wpst_block_errors, '缺少特色图统计', static fn() => isset( $loader->modules['auto_featured_image'] ) ? $loader->modules['auto_featured_image']->count_missing_thumbnails() : 0, 0 );
		$cache_stats      = $this->safe_block( $wpst_block_errors, '页面缓存统计', static fn() => isset( $loader->modules['page_cache'] ) ? $loader->modules['page_cache']->get_cache_stats() : array(), array() );
		$db_counts        = $this->safe_block( $wpst_block_errors, '数据库清理统计', static fn() => isset( $loader->modules['db_cleaner'] ) ? $loader->modules['db_cleaner']->get_counts() : array(), array() );

		// The Performance page links to the Cloudflare token template even while the module is off.
		if ( ! class_exists( 'WPST_Cloudflare_Cache' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-cloudflare.php';
		}

		foreach ( $wpst_block_errors as $label => $message ) {
			echo '<div class="notice notice-error"><p><strong>WP Super Toolkit：</strong>' . esc_html( sprintf( '「%s」读取失败，该部分数据暂不显示：%s', $label, $message ) ) . '</p></div>';
		}

		// Render into a buffer so an error inside the page shows a message instead of a blank critical-error screen.
		ob_start();
		try {
			require WPST_PLUGIN_DIR . 'admin/views/dashboard.php';
			echo ob_get_clean(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- view escapes its own output.
		} catch ( \Throwable $e ) {
			ob_end_clean();
			$this->log_throwable( 'render_page', $e );
			echo '<div class="wrap"><div class="notice notice-error"><p><strong>WP Super Toolkit：</strong>' . esc_html( sprintf( '此页面渲染出错（%s，%s:%d）。其他页面与前台不受影响；请把这条信息发给开发者。', $e->getMessage(), basename( $e->getFile() ), $e->getLine() ) ) . '</p></div></div>';
		}
	}

	/**
	 * Plugin files (relative paths) from the list that are not readable.
	 *
	 * @param array<int, string> $files Paths relative to the plugin folder.
	 * @return array<int, string>
	 */
	public static function missing_files( array $files ): array {
		return array_values(
			array_filter(
				$files,
				static function ( string $f ): bool {
					return ! is_readable( WPST_PLUGIN_DIR . $f );
				}
			)
		);
	}

	/**
	 * Run one dashboard status computation; on any error record it and return the fallback.
	 *
	 * @param array<string, string> $errors   Collected errors, keyed by block label.
	 * @param string                $label    Human-readable block name.
	 * @param callable              $fn       Computation.
	 * @param mixed                 $fallback Value used when the computation fails.
	 * @return mixed
	 */
	private function safe_block( array &$errors, string $label, callable $fn, $fallback ) {
		try {
			return $fn();
		} catch ( \Throwable $e ) {
			$this->log_throwable( $label, $e );
			$errors[ $label ] = $e->getMessage();
			return $fallback;
		}
	}

	/**
	 * Write a caught error to the PHP error log.
	 *
	 * @param string     $context Where it happened.
	 * @param \Throwable $e       The error.
	 * @return void
	 */
	private function log_throwable( string $context, \Throwable $e ): void {
		error_log( sprintf( '[WP Super Toolkit] %s: %s in %s:%d', $context, $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	/**
	 * Verify administrator capability (each handler checks the nonce itself first).
	 *
	 * @return void
	 */
	private function verify_ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足。', 'wp-super-toolkit' ) ), 403 );
		}
	}

	/**
	 * AJAX: Save settings for any settings group.
	 *
	 * @return void
	 */
	public function ajax_save_settings(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();

		$group = isset( $_POST['group'] ) ? sanitize_key( wp_unslash( (string) $_POST['group'] ) ) : '';
		$raw   = isset( $_POST['data'] ) ? wp_unslash( (string) $_POST['data'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; every field is sanitized after decoding (sanitize_settings() and the per-group sanitizers).
		$data  = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			wp_send_json_error( array( 'message' => __( '无效的配置格式。', 'wp-super-toolkit' ) ), 400 );
		}

		$option_map = array(
			'modules'       => 'wpst_modules_settings',
			'general'       => 'wpst_general_settings',
			'last_modified' => 'wpst_last_modified_settings',
			'auto_featured' => 'wpst_auto_featured_settings',
			'image_opt'     => 'wpst_image_optimizer_settings',
			'performance'   => 'wpst_performance_settings',
			'antispam'      => 'wpst_antispam_settings',
			'security'      => 'wpst_security_settings',
			'seo'           => 'wpst_seo_settings',
		);

		if ( ! isset( $option_map[ $group ] ) ) {
			wp_send_json_error( array( 'message' => __( '未知的配置分组。', 'wp-super-toolkit' ) ), 400 );
		}

		if ( 'seo' === $group && ! empty( self::missing_files( array( 'includes/modules/seo/class-wpst-seo.php', 'includes/modules/seo/class-wpst-seo-site.php' ) ) ) ) {
			wp_send_json_error( array( 'message' => '插件文件不完整，请重新安装或更新本插件。' ), 500 );
		}

		if ( 'performance' === $group ) {
			$ga_file = WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-local-analytics.php';
			if ( ! class_exists( 'WPST_Local_Analytics', false ) && is_readable( $ga_file ) ) {
				require_once $ga_file;
			}
			if ( class_exists( 'WPST_Local_Analytics', false ) ) {
				$data = WPST_Local_Analytics::sanitize( $data );
			}
		}

		if ( 'security' === $group ) {
			$data = $this->sanitize_security_settings( $data );
		} elseif ( 'seo' === $group ) {
			$data = $this->sanitize_seo_settings( $data );
		} else {
			$known = WPST_Installer::default_options()[ $option_map[ $group ] ] ?? array();
			/* wpst-github-only:start */
			if ( 'general' === $group ) {
				$known['auto_update_self'] = false;
			}
			/* wpst-github-only:end */
			$stored = get_option( $option_map[ $group ], array() );
			$data   = self::sanitize_settings( $data, $known, is_array( $stored ) ? $stored : array() );
		}

		if ( 'seo' === $group || 'modules' === $group ) {
			// Category base / WooCommerce URL options change rewrite rules: rebuild them on the next request.
			update_option( 'wpst_seo_flush_rewrite', 1, false );
		}

		/* wpst-github-only:start */
		// The auto-update switch is WordPress core's own per-plugin setting, not stored with ours.
		if ( 'general' === $group && array_key_exists( 'auto_update_self', $data ) ) {
			if ( isset( $this->loader->modules['github_updater'] ) ) {
				$this->loader->modules['github_updater']->set_auto_update( ! empty( $data['auto_update_self'] ) );
			}
			unset( $data['auto_update_self'] );
		}
		/* wpst-github-only:end */

		$opt_name = $option_map[ $group ];
		$existing = get_option( $opt_name, array() );
		$merged   = array_merge( is_array( $existing ) ? $existing : array(), $data );

		// Turning oEmbed off/on adds or removes the /embed/ rewrite rules.
		if ( 'performance' === $group && array_key_exists( 'disable_embeds', $data ) && ! empty( $data['disable_embeds'] ) !== ! empty( $existing['disable_embeds'] ?? false ) ) {
			update_option( 'wpst_seo_flush_rewrite', 1, false );
		}
		update_option( $opt_name, $merged );

		// HTML sitemap on with "create a page" picked: create it on the next admin page load.
		if ( 'seo' === $group && ! empty( $merged['html_sitemap'] ?? true ) && empty( $merged['html_sitemap_page'] ) && array_key_exists( 'html_sitemap_page', $data ) ) {
			delete_option( 'wpst_html_sitemap_page_created' );
		}

		// Sitemap settings changed: clear sitemap copies held by SiteGround / Cloudflare.
		if ( 'seo' === $group && self::sitemap_settings_changed( is_array( $existing ) ? $existing : array(), $merged ) && empty( self::missing_files( array( 'includes/modules/seo/class-wpst-seo-sitemap.php' ) ) ) ) {
			if ( ! class_exists( 'WPST_SEO_Sitemap' ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-sitemap.php';
			}
			WPST_SEO_Sitemap::purge_all_upstream();
		}

		// Static cache hits are served without WordPress, so the drop-in config carries the security headers.
		if ( in_array( $group, array( 'security', 'modules' ), true ) && isset( $this->loader->modules['page_cache'] ) ) {
			if ( 'modules' === $group && empty( $merged['security'] ) && isset( $this->loader->modules['security'] ) ) {
				remove_filter( 'wpst_cached_page_headers', array( $this->loader->modules['security'], 'filter_cached_page_headers' ) );
			}
			$this->loader->modules['page_cache']->write_config_file();
		}

		// Performance module switched off: take the static cache down now, not on the next page load.
		if ( 'modules' === $group && empty( $merged['performance'] ) ) {
			$this->loader->maybe_teardown_page_cache();
		}

		/* wpst-github-only:start */
		if ( 'general' === $group && isset( $this->loader->modules['github_updater'] ) ) {
			$this->loader->modules['github_updater']->clear_cache();
		}
		/* wpst-github-only:end */

		// Sync page cache drop-in & DB cron schedule if performance settings changed.
		if ( 'performance' === $group && isset( $this->loader->modules['page_cache'] ) ) {
			if ( ! empty( $merged['page_cache'] ) ) {
				$this->loader->modules['page_cache']->deploy_advanced_cache();
			} else {
				$this->loader->modules['page_cache']->write_config_file();
			}
			// Keep Apache .htaccess static-cache rules in sync automatically.
			$htaccess = $this->loader->modules['page_cache']->sync_htaccess();
			if ( $htaccess['ok'] ) {
				$this->loader->modules['page_cache']->maybe_sync_htaccess();
			}
			// Optimization settings change the generated HTML/CSS/JS, so stale pages must go.
			$this->loader->modules['page_cache']->purge_all( true );
			if ( isset( $this->loader->modules['db_cleaner'] ) ) {
				$this->loader->modules['db_cleaner']->sync_cron_schedule();
			}
			if ( isset( $this->loader->modules['local_analytics'] ) ) {
				$this->loader->modules['local_analytics']->sync_schedule();
			}
		}

		wp_send_json_success(
			array(
				'message'  => __( '设置已保存！', 'wp-super-toolkit' ) . ( isset( $htaccess ) && ( $htaccess['changed'] || ! $htaccess['ok'] ) ? ' ' . $htaccess['message'] : '' ),
				'settings' => $merged,
				'htaccess' => $htaccess ?? null,
			)
		);
	}

	/**
	 * Settings that hold several lines of plain text (one entry per line).
	 */
	private const MULTILINE_SETTINGS = array( 'ignored_query_args', 'excluded_urls', 'excluded_cookies', 'rucss_safelist', 'defer_js_exclude', 'delay_js_exclude', 'dns_prefetch', 'preconnect', 'preload_fonts', 'self_host_assets_exclude', 'cdn_dirs', 'blocklist_terms', 'skip_domains', 'exclude_classes' );

	/**
	 * Whitelist and type-clean a settings payload against the defaults of its option. Keys that
	 * are neither defaults nor already stored are dropped; each value is cast to the type of its
	 * default and text goes through the matching WordPress sanitizer.
	 *
	 * @param array<string, mixed> $data   Raw settings from the form (decoded JSON).
	 * @param array<string, mixed> $known  Default values (the schema).
	 * @param array<string, mixed> $stored Currently stored values.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( array $data, array $known, array $stored = array() ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			$key = (string) $key;
			if ( $key !== sanitize_key( $key ) || ( ! array_key_exists( $key, $known ) && ! array_key_exists( $key, $stored ) ) ) {
				continue;
			}
			$type = array_key_exists( $key, $known ) ? $known[ $key ] : $stored[ $key ];
			if ( is_bool( $type ) ) {
				$out[ $key ] = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			} elseif ( is_int( $type ) ) {
				$out[ $key ] = is_numeric( $value ) ? (int) $value : $type;
			} elseif ( is_float( $type ) ) {
				$out[ $key ] = is_numeric( $value ) ? (float) $value : $type;
			} elseif ( is_array( $type ) ) {
				$out[ $key ] = is_array( $value ) ? array_values( array_filter( array_map( static fn( $v ): string => sanitize_key( is_scalar( $v ) ? (string) $v : '' ), $value ) ) ) : array();
			} elseif ( ! is_scalar( $value ) ) {
				continue;
			} elseif ( 'template' === $key ) {
				$out[ $key ] = wp_kses_post( (string) $value );
			} elseif ( 'critical_css' === $key ) {
				$out[ $key ] = trim( wp_strip_all_tags( (string) $value ) );
			} elseif ( in_array( $key, self::MULTILINE_SETTINGS, true ) ) {
				$out[ $key ] = sanitize_textarea_field( (string) $value );
			} else {
				$out[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Clamp and whitelist Security settings before saving.
	 *
	 * @param array $data Raw settings from the form.
	 * @return array
	 */
	private function sanitize_security_settings( array $data ): array {
		$ranges = array(
			'login_limit_attempts'  => array( 1, 100 ),
			'login_limit_window'    => array( 1, 1440 ),
			'login_lockout_minutes' => array( 1, 10080 ),
			'hsts_max_age_days'     => array( 1, 730 ),
		);
		foreach ( $ranges as $key => $range ) {
			if ( isset( $data[ $key ] ) ) {
				$data[ $key ] = min( $range[1], max( $range[0], (int) $data[ $key ] ) );
			}
		}
		if ( isset( $data['ip_source'] ) && ! in_array( $data['ip_source'], array( 'remote_addr', 'cf', 'xff', 'x_real_ip' ), true ) ) {
			$data['ip_source'] = 'remote_addr';
		}
		if ( isset( $data['login_limit_whitelist'] ) ) {
			$lines = preg_split( '/[\s,]+/', (string) $data['login_limit_whitelist'] ) ?: array();
			$lines = array_filter( array_map( static fn( $l ) => preg_replace( '/[^0-9a-fA-F:.\/]/', '', (string) $l ), $lines ) );
			$data['login_limit_whitelist'] = implode( "\n", array_unique( $lines ) );
		}
		return $data;
	}

	/**
	 * Whether a save touched anything that decides what the sitemap lists (pure function for tests).
	 *
	 * @param array $before Saved settings before.
	 * @param array $after  Saved settings after.
	 * @return bool
	 */
	public static function sitemap_settings_changed( array $before, array $after ): bool {
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			$key = (string) $key;
			if ( 0 !== strpos( $key, 'sitemap' ) && 0 !== strpos( $key, 'noindex_' ) ) {
				continue;
			}
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whitelist and clean SEO settings before saving.
	 *
	 * @param array $data Raw settings from the form.
	 * @return array
	 */
	private function sanitize_seo_settings( array $data ): array {
		if ( ! class_exists( 'WPST_SEO' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo.php';
		}
		if ( ! class_exists( 'WPST_SEO_Site' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-site.php';
		}
		$known = array_merge( WPST_SEO::defaults(), WPST_SEO::template_defaults() );
		foreach ( array_keys( WPST_SEO::VERIFY ) as $v ) {
			$known[ 'verify_' . $v ] = '';
		}
		$out = array();
		foreach ( $data as $key => $value ) {
			$key = (string) $key;
			if ( ! array_key_exists( $key, $known ) || 'imported_at' === $key || 'import_version' === $key ) {
				continue;
			}
			if ( is_bool( $known[ $key ] ) ) {
				$out[ $key ] = (bool) $value;
			} elseif ( 'robots_txt' === $key ) {
				$out[ $key ] = trim( str_replace( "\r\n", "\n", wp_strip_all_tags( (string) $value ) ) );
			} elseif ( 'nofollow_exclude_domains' === $key ) {
				$out[ $key ] = implode( "\n", WPST_SEO_Site::domain_list( (string) $value ) );
			} elseif ( 'sitemap_exclude_ids' === $key || 'sitemap_exclude_terms' === $key ) {
				$out[ $key ] = WPST_SEO::id_list( (string) $value );
			} elseif ( 'local_branches' === $key ) {
				$out[ $key ] = WPST_SEO::branches_json( is_array( $value ) ? $value : (string) $value );
			} elseif ( 'local_contact_option' === $key ) {
				$out[ $key ] = in_array( $value, array( 'TollFree', 'HearingImpairedSupported' ), true ) ? (string) $value : '';
			} elseif ( 'local_founding_date' === $key ) {
				$date        = trim( (string) $value );
				$out[ $key ] = preg_match( '/^\d{4}(-\d{2}(-\d{2})?)?$/', $date ) ? $date : '';
			} elseif ( in_array( $key, array( 'local_hours', 'local_phones', 'local_alt_names', 'local_area_served', 'local_contact_area', 'local_contact_hours', 'local_description' ), true ) ) {
				$lines       = preg_split( '/\r\n|\r|\n/', (string) $value ) ?: array();
				$out[ $key ] = implode( "\n", array_filter( array_map( static fn( $l ) => sanitize_text_field( (string) $l ), $lines ) ) );
			} elseif ( is_int( $known[ $key ] ) ) {
				$out[ $key ] = absint( $value );
			} elseif ( 'local_email' === $key ) {
				$out[ $key ] = sanitize_email( (string) $value );
			} elseif ( in_array( $key, array( 'local_type', 'local_business_type', 'schema_article_type' ), true ) ) {
				$out[ $key ] = (string) preg_replace( '/[^A-Za-z]/', '', (string) $value );
			} elseif ( in_array( $key, array( 'local_logo', 'local_url', 'breadcrumbs_home_link' ), true ) ) {
				$out[ $key ] = esc_url_raw( trim( (string) $value ) );
			} elseif ( 'og_default_image' === $key || 'facebook_url' === $key || 'facebook_author' === $key || 'attachment_redirect_url' === $key ) {
				$out[ $key ] = esc_url_raw( trim( (string) $value ) );
			} elseif ( 'social_profiles' === $key ) {
				$lines       = preg_split( '/\r\n|\r|\n/', (string) $value ) ?: array();
				$out[ $key ] = implode( "\n", array_filter( array_map( static fn( $l ) => esc_url_raw( trim( (string) $l ) ), $lines ) ) );
			} elseif ( 'verify_custom' === $key ) {
				$out[ $key ] = implode( "\n", WPST_SEO::custom_verification_tags( (string) $value ) );
			} elseif ( 0 === strpos( $key, 'verify_' ) ) {
				$out[ $key ] = WPST_SEO::extract_verification( (string) $value );
			} elseif ( 'twitter_card_type' === $key ) {
				$out[ $key ] = 'summary' === $value ? 'summary' : 'summary_large_image';
			} elseif ( 'separator' === $key ) {
				$out[ $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 5 );
			} else {
				$out[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		if ( isset( $this->loader->modules['seo'] ) ) {
			$this->loader->modules['seo']->flush_settings();
		}
		return $out;
	}

	/**
	 * AJAX: SEO actions (import from Rank Math, title comparison).
	 *
	 * @return void
	 */
	public function ajax_seo_action(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		$missing = self::missing_files(
			array(
				'includes/modules/seo/class-wpst-seo.php',
				'includes/modules/seo/class-wpst-seo-site.php',
				'includes/modules/seo/class-wpst-seo-tools.php',
				'includes/modules/seo/class-wpst-seo-htaccess.php',
				'includes/modules/redirection/class-wpst-redirection-db.php',
			)
		);
		if ( ! empty( $missing ) ) {
			wp_send_json_error( array( 'message' => '插件文件不完整（缺少 ' . implode( '、', $missing ) . '），请重新安装或更新本插件。' ), 500 );
		}
		if ( ! class_exists( 'WPST_SEO' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo.php';
		}
		$seo = $this->loader->modules['seo'] ?? new WPST_SEO();
		$op  = sanitize_key( (string) ( $_POST['op'] ?? '' ) );

		if ( 'import' === $op ) {
			if ( ! WPST_SEO::rank_math_options_exist() ) {
				wp_send_json_error( array( 'message' => __( '数据库里没有找到 Rank Math 的设置。', 'wp-super-toolkit' ) ) );
			}
			$n = $seo->import_from_rank_math();
			wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已从 Rank Math 导入 %d 项设置。', 'wp-super-toolkit' ), $n ), 'reload' => true ) );
		}

		if ( 'compare' === $op ) {
			wp_send_json_success( $this->seo_compare( $seo ) );
		}

		if ( 'preview_sample' === $op ) {
			$key = sanitize_key( (string) ( $_POST['key'] ?? '' ) );
			if ( ! isset( WPST_SEO::template_groups()[ $key ] ) ) {
				wp_send_json_error( array( 'message' => __( '未知的页面类型。', 'wp-super-toolkit' ) ) );
			}
			wp_send_json_success( array( 'sample' => $seo->preview_sample( $key ) ) );
		}

		if ( in_array( $op, array( 'import_redirects', 'export', 'import_settings' ), true ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-tools.php';
		}
		if ( 'import_redirects' === $op ) {
			if ( ! class_exists( 'WPST_Redirection_DB' ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-db.php';
			}
			$r = WPST_SEO_Tools::import_redirects( new WPST_Redirection_DB() );
			if ( $r['found'] < 0 ) {
				wp_send_json_error( array( 'message' => __( '数据库里没有 Rank Math 的重定向表。', 'wp-super-toolkit' ) ) );
			}
			wp_send_json_success( array( 'message' => sprintf( /* translators: %1$d, %2$d: value shown in the message. */ __( '已导入 %1$d 条重定向，跳过 %2$d 条已存在的。请到「重定向与 404」查看，并确认该模块已启用。', 'wp-super-toolkit' ), $r['imported'], $r['skipped'] ) ) );
		}
		if ( 'export' === $op ) {
			wp_send_json_success( array( 'json' => WPST_SEO_Tools::export_settings(), 'filename' => 'wpst-seo-settings-' . gmdate( 'Ymd' ) . '.json' ) );
		}
		if ( 'import_settings' === $op ) {
			$parsed = WPST_SEO_Tools::parse_import( (string) wp_unslash( $_POST['json'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and sanitized per key.
			if ( is_wp_error( $parsed ) ) {
				wp_send_json_error( array( 'message' => $parsed->get_error_message() ) );
			}
			$clean    = $this->sanitize_seo_settings( $parsed );
			$existing = get_option( WPST_SEO::OPTION, array() );
			update_option( WPST_SEO::OPTION, array_merge( is_array( $existing ) ? $existing : array(), $clean ) );
			update_option( 'wpst_seo_flush_rewrite', 1, false );
			$seo->flush_settings();
			wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已导入 %d 项设置。', 'wp-super-toolkit' ), count( $clean ) ), 'reload' => true ) );
		}

		if ( in_array( $op, array( 'htaccess_get', 'htaccess_save', 'htaccess_restore' ), true ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-htaccess.php';
			if ( is_multisite() && ! is_super_admin() ) {
				wp_send_json_error( array( 'message' => __( '多站点网络中只有超级管理员可以编辑 .htaccess。', 'wp-super-toolkit' ) ), 403 );
			}
			if ( 'htaccess_get' === $op ) {
				wp_send_json_success( WPST_SEO_Htaccess::state() );
			}
			if ( ! isset( $_POST['confirm'] ) || 'true' !== sanitize_key( wp_unslash( (string) $_POST['confirm'] ) ) ) {
				wp_send_json_error( array( 'message' => __( '请先勾选「我了解修改 .htaccess 的风险」。', 'wp-super-toolkit' ) ) );
			}
			$result = 'htaccess_save' === $op
				? WPST_SEO_Htaccess::save( (string) wp_unslash( $_POST['content'] ?? '' ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- raw server config, admin only.
				: WPST_SEO_Htaccess::restore( sanitize_file_name( (string) wp_unslash( $_POST['backup'] ?? '' ) ) );
			$result['state'] = WPST_SEO_Htaccess::state();
			if ( $result['ok'] ) {
				wp_send_json_success( $result );
			}
			wp_send_json_error( $result );
		}

		wp_send_json_error( array( 'message' => __( '未知的操作。', 'wp-super-toolkit' ) ) );
	}

	/**
	 * Compare the live <title>/description of recent posts with what this module would output,
	 * and list stored titles that use variables this module does not support.
	 *
	 * @param WPST_SEO $seo Engine.
	 * @return array<string, mixed>
	 */
	private function seo_compare( WPST_SEO $seo ): array {
		$posts = get_posts(
			array(
				'post_type'      => array_keys( WPST_SEO::public_post_types() ),
				'post_status'    => 'publish',
				'posts_per_page' => 8,
				'orderby'        => 'rand',
				'has_password'   => false,
			)
		);
		$rows = array();
		foreach ( $posts as $post ) {
			$ours = $seo->resolve_post( $post );
			$url  = (string) get_permalink( $post );
			$live = array( 'title' => '', 'description' => '' );
			$res  = wp_remote_get( add_query_arg( 'wpst_nocache', (string) time(), $url ), array( 'timeout' => 10, 'redirection' => 3 ) );
			if ( ! is_wp_error( $res ) ) {
				$live = self::parse_head( (string) wp_remote_retrieve_body( $res ) );
			}
			$rows[] = array(
				'post'       => (string) $post->post_title,
				'url'        => $url,
				'live_title' => $live['title'],
				'our_title'  => (string) $ours['title'],
				'live_desc'  => $live['description'],
				'our_desc'   => (string) $ours['description'],
				'same'       => '' !== $live['title'] && self::norm( $live['title'] ) === self::norm( (string) $ours['title'] ) && self::norm( $live['description'] ) === self::norm( (string) $ours['description'] ),
				'fetched'    => '' !== $live['title'],
			);
		}

		global $wpdb;
		$unsupported = array();
		$found       = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('rank_math_title','rank_math_description') AND meta_value LIKE '%\\%%' LIMIT 2000", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $found as $row ) {
			foreach ( WPST_SEO::unsupported_vars( (string) $row['meta_value'] ) as $var ) {
				$unsupported[ $var ] = ( $unsupported[ $var ] ?? 0 ) + 1;
			}
		}
		$settings = $seo->get_settings();
		foreach ( $settings as $k => $v ) {
			if ( is_string( $v ) && ( 0 === strpos( (string) $k, 'title_' ) || 0 === strpos( (string) $k, 'desc_' ) ) ) {
				foreach ( WPST_SEO::unsupported_vars( $v ) as $var ) {
					$unsupported[ $var ] = ( $unsupported[ $var ] ?? 0 ) + 1;
				}
			}
		}

		require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-tools.php';
		return array(
			'rows'        => $rows,
			'unsupported' => $unsupported,
			'blocks'      => WPST_SEO_Tools::rank_math_blocks_report(),
		);
	}

	/**
	 * Extract <title> and meta description from an HTML document.
	 *
	 * @param string $html HTML.
	 * @return array{title: string, description: string}
	 */
	public static function parse_head( string $html ): array {
		$title = '';
		$desc  = '';
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $m ) ) {
			$title = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}
		if ( preg_match( '#<meta\s+[^>]*name=["\']description["\'][^>]*>#i', $html, $m ) && preg_match( '#content=["\']([^"\']*)["\']#i', $m[0], $c ) ) {
			$desc = trim( html_entity_decode( $c[1], ENT_QUOTES, 'UTF-8' ) );
		}
		return array( 'title' => $title, 'description' => $desc );
	}

	/**
	 * Normalize text for comparison.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function norm( string $s ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * AJAX: Security actions (unlock all locked IPs).
	 *
	 * @return void
	 */
	public function ajax_security_action(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		if ( ! isset( $this->loader->modules['security'] ) ) {
			wp_send_json_error( array( 'message' => __( '安全防护模块未启用。', 'wp-super-toolkit' ) ) );
		}
		$op = sanitize_key( (string) ( $_POST['op'] ?? '' ) );
		if ( 'unlock_all' === $op ) {
			$count = $this->loader->modules['security']->unlock_all();
			wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已解锁 %d 个 IP，并清空所有失败记录。', 'wp-super-toolkit' ), $count ) ) );
		}
		wp_send_json_error( array( 'message' => __( '未知的操作。', 'wp-super-toolkit' ) ) );
	}

	/**
	 * AJAX: Bulk backfill featured images from first image in Posts/Pages.
	 *
	 * @return void
	 */
	public function ajax_bulk_featured(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		if ( ! isset( $this->loader->modules['auto_featured_image'] ) ) {
			wp_send_json_error( array( 'message' => __( '自动特色图片模块未启用。', 'wp-super-toolkit' ) ) );
		}
		$afi = $this->loader->modules['auto_featured_image'];
		$op  = sanitize_key( wp_unslash( $_POST['op'] ?? 'step' ) );
		if ( 'start' === $op ) {
			wp_send_json_success( $afi->start_bulk() );
		}
		wp_send_json_success( 'status' === $op ? $afi->bulk_status() : $afi->bulk_step() );
	}

	/**
	 * AJAX: Bulk optimize Media Library images in chunks.
	 *
	 * @return void
	 */
	public function ajax_bulk_optimize_images(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		if ( ! isset( $this->loader->modules['image_optimizer'] ) ) {
			wp_send_json_error( array( 'message' => __( '图片优化模块未启用。', 'wp-super-toolkit' ) ) );
		}
		$opt = $this->loader->modules['image_optimizer'];
		$op  = sanitize_key( wp_unslash( $_POST['op'] ?? 'step' ) );
		if ( 'start' === $op ) {
			wp_send_json_success( $opt->start_bulk() );
		} elseif ( 'stop' === $op ) {
			wp_send_json_success( $opt->stop_bulk() );
		}
		wp_send_json_success( 'status' === $op ? $opt->bulk_status() : $opt->bulk_step() );
	}

	/**
	 * AJAX: Optimize a single attachment from Media Library.
	 *
	 * @return void
	 */
	public function ajax_single_optimize_image(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		$id = absint( $_POST['id'] ?? 0 );
		if ( $id <= 0 || ! isset( $this->loader->modules['image_optimizer'] ) ) {
			wp_send_json_error( array( 'message' => __( '参数无效。', 'wp-super-toolkit' ) ) );
		}
		$res = $this->loader->modules['image_optimizer']->optimize_attachment( $id );
		if ( ! empty( $res['success'] ) ) {
			wp_send_json_success( $res );
		}
		wp_send_json_error( $res );
	}

	/**
	 * AJAX: Restore original image from backup.
	 *
	 * @return void
	 */
	public function ajax_restore_image(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		$id = absint( $_POST['id'] ?? 0 );
		if ( $id <= 0 || ! isset( $this->loader->modules['image_optimizer'] ) ) {
			wp_send_json_error( array( 'message' => __( '参数无效。', 'wp-super-toolkit' ) ) );
		}
		$ok = $this->loader->modules['image_optimizer']->restore_attachment( $id );
		wp_send_json_success( array( 'restored' => $ok ) );
	}

	/**
	 * AJAX: Page cache purge / deploy / preload actions.
	 *
	 * @return void
	 */
	public function ajax_cache_action(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		$act = sanitize_key( (string) ( $_POST['cache_action'] ?? '' ) );

		if ( 'purge_all' === $act && isset( $this->loader->modules['page_cache'] ) ) {
			$cnt = $this->loader->modules['page_cache']->purge_all( true );
			wp_send_json_success(
				array(
					'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已清除 %d 个缓存与压缩资源文件。', 'wp-super-toolkit' ), $cnt ),
					'stats'   => $this->loader->modules['page_cache']->get_cache_stats(),
				)
			);
		}

		if ( 'sg_flush' === $act && isset( $this->loader->modules['page_cache'] ) ) {
			$sg = $this->loader->modules['page_cache']->get_siteground();
			if ( ! $sg->is_detected() ) {
				wp_send_json_error( array( 'message' => __( '未检测到 SiteGround 动态缓存（Site Tools 套接字不存在）。', 'wp-super-toolkit' ) ) );
			}
			if ( ! $sg->is_setting_on() ) {
				wp_send_json_error( array( 'message' => __( '“清除 SiteGround 动态缓存”已关闭，请先开启并保存。', 'wp-super-toolkit' ) ) );
			}
			$res = $sg->flush_all_now();
			if ( is_array( $res ) && $res['ok'] ) {
				wp_send_json_success( array( 'message' => __( '已清除 SiteGround 动态缓存（全站）。', 'wp-super-toolkit' ), 'reload' => true ) );
			}
			wp_send_json_error( array( 'message' => __( 'SiteGround 动态缓存清除失败：', 'wp-super-toolkit' ) . ( is_array( $res ) ? implode( '；', $res['errors'] ) : '' ) ) );
		}

		if ( in_array( $act, array( 'cf_connect', 'cf_disconnect', 'cf_purge' ), true ) && isset( $this->loader->modules['page_cache'] ) ) {
			$cf = $this->loader->modules['page_cache']->get_cloudflare();
			if ( 'cf_connect' === $act ) {
				$token = preg_replace( '/\s+/', '', (string) wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$res   = $cf->connect( (string) $token );
				if ( $res['ok'] ) {
					wp_send_json_success( array( 'message' => $res['message'], 'reload' => true ) );
				}
				wp_send_json_error( array( 'message' => $res['message'] ) );
			}
			if ( 'cf_disconnect' === $act ) {
				$cf->disconnect();
				wp_send_json_success( array( 'message' => __( '已断开 Cloudflare，Token 已从数据库删除。', 'wp-super-toolkit' ), 'reload' => true ) );
			}
			if ( ! $cf->is_connected() ) {
				wp_send_json_error( array( 'message' => __( '尚未连接 Cloudflare。', 'wp-super-toolkit' ) ) );
			}
			$res = $cf->purge_all_now();
			if ( is_array( $res ) && $res['ok'] ) {
				wp_send_json_success( array( 'message' => __( '已清除 Cloudflare 全部缓存。', 'wp-super-toolkit' ), 'reload' => true ) );
			}
			wp_send_json_error( array( 'message' => __( 'Cloudflare 缓存清除失败：', 'wp-super-toolkit' ) . ( is_array( $res ) ? implode( '；', $res['errors'] ) : __( '已被禁用', 'wp-super-toolkit' ) ) ) );
		}

		if ( in_array( $act, array( 'gfonts_clear', 'gfonts_regenerate' ), true ) ) {
			if ( ! isset( $this->loader->modules['google_fonts'] ) ) {
				wp_send_json_error( array( 'message' => __( '性能模块未启用。', 'wp-super-toolkit' ) ) );
			}
			$gf = $this->loader->modules['google_fonts'];
			if ( 'gfonts_clear' === $act ) {
				$n = $gf->clear();
				wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已删除 %d 个本地字体文件，页面会暂时改回 Google 地址，访客访问后自动重新下载。', 'wp-super-toolkit' ), $n ), 'reload' => true ) );
			}
			$res = $gf->regenerate();
			if ( 0 === $res['total'] ) {
				wp_send_json_success( array( 'message' => __( '还没有发现 Google Fonts。开启后访问一次网站前台，插件会自动识别并下载。', 'wp-super-toolkit' ), 'reload' => true ) );
			}
			if ( $res['failed'] > 0 ) {
				wp_send_json_error( array( 'message' => sprintf( /* translators: %1$d, %2$d: value shown in the message. */ __( '已重新生成 %1$d 项，%2$d 项下载失败（页面继续使用 Google 原地址，稍后自动重试）：', 'wp-super-toolkit' ), $res['ok'], $res['failed'] ) . implode( '；', array_slice( array_values( $res['errors'] ), 0, 2 ) ) ) );
			}
			wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已重新下载 %d 项 Google Fonts，并清除了页面缓存。', 'wp-super-toolkit' ), $res['ok'] ), 'reload' => true ) );
		}

		if ( in_array( $act, array( 'ga_refresh', 'ga_clear' ), true ) ) {
			if ( ! isset( $this->loader->modules['local_analytics'] ) ) {
				wp_send_json_error( array( 'message' => __( '性能模块未启用。', 'wp-super-toolkit' ) ) );
			}
			$ga = $this->loader->modules['local_analytics'];
			if ( 'ga_clear' === $act ) {
				$ga->clear();
				wp_send_json_success( array( 'message' => __( '已删除本地 gtag.js，页面暂时改用 Google 原地址，稍后自动重新下载。', 'wp-super-toolkit' ), 'reload' => true ) );
			}
			$res = $ga->refresh();
			if ( ! $res['ok'] ) {
				wp_send_json_error( array( 'message' => __( '下载失败（页面继续使用 Google 原地址，稍后自动重试）：', 'wp-super-toolkit' ) . $res['message'] ) );
			}
			wp_send_json_success( array( 'message' => '' !== $res['message'] ? $res['message'] : sprintf( /* translators: %s: value shown in the message. */ __( '已更新本地 gtag.js（%s）。', 'wp-super-toolkit' ), size_format( $res['bytes'] ) ), 'reload' => true ) );
		}

		if ( in_array( $act, array( 'assets_clear', 'assets_regenerate' ), true ) ) {
			if ( ! isset( $this->loader->modules['external_assets'] ) ) {
				wp_send_json_error( array( 'message' => __( '性能模块未启用。', 'wp-super-toolkit' ) ) );
			}
			$ea = $this->loader->modules['external_assets'];
			if ( 'assets_clear' === $act ) {
				$n = $ea->clear();
				wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已删除 %d 个本地文件，页面会暂时改回原地址，访客访问后自动重新下载。', 'wp-super-toolkit' ), $n ), 'reload' => true ) );
			}
			$res = $ea->regenerate();
			if ( 0 === $res['total'] ) {
				wp_send_json_success( array( 'message' => __( '还没有发现可本地化的外部文件。开启后访问一次网站前台，插件会自动识别并下载。', 'wp-super-toolkit' ), 'reload' => true ) );
			}
			if ( $res['failed'] > 0 ) {
				wp_send_json_error( array( 'message' => sprintf( /* translators: %1$d, %2$d: value shown in the message. */ __( '已重新下载 %1$d 项，%2$d 项失败（页面继续使用原地址，稍后自动重试）：', 'wp-super-toolkit' ), $res['ok'], $res['failed'] ) . implode( '；', array_slice( array_values( $res['errors'] ), 0, 2 ) ) ) );
			}
			wp_send_json_success( array( 'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已重新下载 %d 项外部文件，并清除了页面缓存。', 'wp-super-toolkit' ), $res['ok'] ), 'reload' => true ) );
		}

		if ( 'deploy_dropin' === $act && isset( $this->loader->modules['page_cache'] ) ) {
			$res = $this->loader->modules['page_cache']->deploy_advanced_cache();
			wp_send_json_success( $res );
		}

		if ( 'purge_preload' === $act && isset( $this->loader->modules['preloader'], $this->loader->modules['page_cache'] ) ) {
			$res = $this->loader->modules['preloader']->purge_and_preload();
			wp_send_json_success(
				array(
					'message' => sprintf( /* translators: %1$d, %2$d: value shown in the message. */ __( '已清除 %1$d 个缓存文件，并加入 %2$d 个页面至预加载队列。', 'wp-super-toolkit' ), (int) $res['deleted'], (int) $res['queued'] ),
					'stats'   => $this->loader->modules['page_cache']->get_cache_stats(),
					'data'    => $res,
				)
			);
		}

		if ( 'preload' === $act && isset( $this->loader->modules['preloader'] ) ) {
			$res = $this->loader->modules['preloader']->start_sitemap_preload();
			wp_send_json_success(
				array(
					'message' => sprintf( /* translators: %d: value shown in the message. */ __( '已加入 %d 个页面至预加载队列。', 'wp-super-toolkit' ), (int) $res['queued'] ),
					'data'    => $res,
				)
			);
		}

		wp_send_json_error( array( 'message' => __( '未知的缓存操作。', 'wp-super-toolkit' ) ) );
	}

	/**
	 * AJAX: Run database cleanup.
	 *
	 * @return void
	 */
	public function ajax_db_clean(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		if ( ! isset( $this->loader->modules['db_cleaner'] ) ) {
			wp_send_json_error( array( 'message' => __( '数据库清理模块未启用。', 'wp-super-toolkit' ) ) );
		}
		$raw     = isset( $_POST['targets'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['targets'] ) ) : '[]';
		$targets = json_decode( $raw, true );
		$targets = is_array( $targets ) ? array_values( array_filter( array_map( static fn( $t ): string => sanitize_key( is_scalar( $t ) ? (string) $t : '' ), $targets ) ) ) : array();
		if ( empty( $targets ) ) {
			wp_send_json_error( array( 'message' => __( '请至少选择一项要清理的数据。', 'wp-super-toolkit' ) ) );
		}
		$cleaned = $this->loader->modules['db_cleaner']->clean( $targets );
		wp_send_json_success(
			array(
				'message' => __( '数据库清理完成！', 'wp-super-toolkit' ),
				'cleaned' => $cleaned,
				'counts'  => $this->loader->modules['db_cleaner']->get_counts(),
			)
		);
	}

	/* wpst-github-only:start */
	/**
	 * AJAX: Force-check GitHub Releases for a newer version of WP Super Toolkit.
	 *
	 * @return void
	 */
	public function ajax_check_github_update(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		if ( ! isset( $this->loader->modules['github_updater'] ) ) {
			wp_send_json_error( array( 'message' => __( 'GitHub 自动更新模块未加载。', 'wp-super-toolkit' ) ) );
		}

		$updater = $this->loader->modules['github_updater'];
		$updater->clear_cache();
		$release = $updater->fetch_latest_release( true );
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'update_plugins' );
		}

		if ( null === $release ) {
			wp_send_json_error(
				array(
					'message' => __( '未能获取 GitHub Release 信息。若仓库为私有，请确认已填写具有 Contents: Read-only 权限的 GitHub Token。', 'wp-super-toolkit' ),
				)
			);
		}

		$latest     = (string) $release['version'];
		$has_update = version_compare( $latest, WPST_VERSION, '>' );

		wp_send_json_success(
			array(
				'current_version' => WPST_VERSION,
				'latest_version'  => $latest,
				'has_update'      => $has_update,
				'can_update'      => $has_update && current_user_can( 'update_plugins' ),
				'html_url'        => (string) $release['html_url'],
				'published_at'    => (string) $release['published_at'],
				'message'         => $has_update
					? sprintf( /* translators: %s: value shown in the message. */ __( '发现新版本 v%s。', 'wp-super-toolkit' ), $latest )
					: sprintf( /* translators: %s: value shown in the message. */ __( '当前已是最新版本 (v%s)。', 'wp-super-toolkit' ), WPST_VERSION ),
			)
		);
	}

	/**
	 * AJAX: install the newest GitHub release of this plugin right away, the same way core's
	 * "Update now" link on the Plugins screen does (Plugin_Upgrader with the AJAX skin).
	 *
	 * @return void
	 */
	public function ajax_update_self(): void {
		check_ajax_referer( 'wpst_admin_nonce', 'nonce' );
		$this->verify_ajax();
		$plugins_url = admin_url( 'plugins.php' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error(
				array(
					'message'     => __( '当前账号没有更新插件的权限。', 'wp-super-toolkit' ),
					'plugins_url' => $plugins_url,
				),
				403
			);
		}
		if ( ! isset( $this->loader->modules['github_updater'] ) ) {
			wp_send_json_error(
				array(
					'message'     => __( 'GitHub 自动更新模块未加载。', 'wp-super-toolkit' ),
					'plugins_url' => $plugins_url,
				)
			);
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		// Make sure WordPress's update list carries the latest GitHub release before upgrading.
		$plugins = get_site_transient( 'update_plugins' );
		if ( ! is_object( $plugins ) || empty( $plugins->response[ WPST_PLUGIN_BASENAME ] ) ) {
			$this->loader->modules['github_updater']->clear_cache();
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
			$plugins = get_site_transient( 'update_plugins' );
		}
		$item = is_object( $plugins ) && isset( $plugins->response[ WPST_PLUGIN_BASENAME ] ) ? $plugins->response[ WPST_PLUGIN_BASENAME ] : null;
		if ( ! is_object( $item ) || empty( $item->new_version ) || ! version_compare( (string) $item->new_version, WPST_VERSION, '>' ) ) {
			wp_send_json_error(
				array(
					'message'     => sprintf( /* translators: %s: value shown in the message. */ __( '没有找到比 v%s 更新的版本，请先点「检查新版本」。', 'wp-super-toolkit' ), WPST_VERSION ),
					'plugins_url' => $plugins_url,
				)
			);
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( array( WPST_PLUGIN_BASENAME ) );

		$error = '';
		if ( is_wp_error( $skin->result ) ) {
			$error = $skin->result->get_error_message();
		} elseif ( $skin->get_errors()->has_errors() ) {
			$error = $skin->get_error_messages();
		} elseif ( is_array( $result ) && ! empty( $result[ WPST_PLUGIN_BASENAME ] ) && ! is_wp_error( $result[ WPST_PLUGIN_BASENAME ] ) ) {
			wp_send_json_success(
				array(
					'new_version' => (string) $item->new_version,
					'message'     => sprintf( /* translators: %s: value shown in the message. */ __( '已更新到 v%s，正在刷新页面…', 'wp-super-toolkit' ), (string) $item->new_version ),
				)
			);
		} elseif ( false === $result ) {
			global $wp_filesystem;
			$error = __( '无法写入插件目录，WordPress 需要 FTP 凭据才能更新。', 'wp-super-toolkit' );
			if ( $wp_filesystem instanceof WP_Filesystem_Base && is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() ) {
				$error = $wp_filesystem->errors->get_error_message();
			}
		} elseif ( is_array( $result ) && is_wp_error( $result[ WPST_PLUGIN_BASENAME ] ?? null ) ) {
			$error = $result[ WPST_PLUGIN_BASENAME ]->get_error_message();
		}

		wp_send_json_error(
			array(
				'message'     => sprintf( /* translators: %s: value shown in the message. */ __( '更新失败：%s', 'wp-super-toolkit' ), '' !== $error ? wp_strip_all_tags( $error ) : __( '未知错误', 'wp-super-toolkit' ) ),
				'plugins_url' => $plugins_url,
			)
		);
	}
	/* wpst-github-only:end */
}
