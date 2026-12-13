<?php
/**
 * Central plugin loader, conflict detector, and module registry.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Loader {

	/**
	 * Singleton instance.
	 *
	 * @var WPST_Loader|null
	 */
	private static ?WPST_Loader $instance = null;

	/**
	 * Loaded module instances.
	 *
	 * @var array<string, mixed>
	 */
	public array $modules = array();

	/**
	 * Detected active conflicts with standalone plugins.
	 *
	 * @var array<string, string>
	 */
	public array $conflicts = array();

	/**
	 * Plugin files that were missing when a module tried to load them (module => files).
	 *
	 * @var array<string, array<int, string>>
	 */
	public array $missing_files = array();

	/**
	 * Get singleton instance.
	 *
	 * @return WPST_Loader
	 */
	public static function instance(): WPST_Loader {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Bootstrap entry point called on plugins_loaded.
	 *
	 * @return void
	 */
	public static function bootstrap(): void {
		self::instance()->init();
	}

	/**
	 * Initialize modules, conflict detection, and admin interface.
	 *
	 * @return void
	 */
	public function init(): void {
		/* wpst-github-only:start */
		// WordPress.org loads translations itself; the GitHub build ships its own languages folder.
		if ( function_exists( 'load_plugin_textdomain' ) ) {
			load_plugin_textdomain( 'wp-super-toolkit', false, dirname( WPST_PLUGIN_BASENAME ) . '/languages' );
		}
		/* wpst-github-only:end */

		WPST_Installer::maybe_seed_default_options();
		$this->detect_conflicts();

		$enabled = $this->get_module_switches();

		/* wpst-github-only:start */
		// 1. Code Snippets module (always load DB class for admin inspection; pause execution & REST if old plugin active).
		if ( ! empty( $enabled['code_snippets'] ) && $this->require_files(
				'code_snippets',
				array(
					'includes/modules/code-snippets/class-wpst-snippets-db.php',
					'includes/modules/code-snippets/class-wpst-snippets-executor.php',
					'includes/modules/code-snippets/class-wpst-snippets-rest.php',
				),
				array( 'includes/modules/code-snippets/compat-functions.php' )
			) ) {

			WPST_Installer::seed_default_snippets();

			$snippets_db = new WPST_Snippets_DB();
			$this->modules['snippets_db'] = $snippets_db;

			if ( empty( $this->conflicts['code_snippets'] ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/compat-functions.php';
				$executor = new WPST_Snippets_Executor( $snippets_db );
				$executor->init();
				$rest = new WPST_Snippets_REST( $snippets_db, $executor );
				$rest->init();
				$this->modules['snippets_executor'] = $executor;
				$this->modules['snippets_rest']     = $rest;
			}
		}

		/* wpst-github-only:end */
		// 2. Redirection module.
		if ( ! empty( $enabled['redirection'] ) && $this->require_files(
				'redirection',
				array(
					'includes/modules/redirection/class-wpst-redirection-db.php',
					'includes/modules/redirection/class-wpst-redirection-engine.php',
					'includes/modules/redirection/class-wpst-redirection-rest.php',
				),
				/* wpst-github-only:start */
				array( 'includes/modules/redirection/compat-classes.php' )
				/* wpst-github-only:end */
			) ) {

			$redir_db = new WPST_Redirection_DB();
			$this->modules['redirection_db'] = $redir_db;

			if ( empty( $this->conflicts['redirection'] ) ) {
				/* wpst-github-only:start */
				require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/compat-classes.php';
				/* wpst-github-only:end */
				$engine = new WPST_Redirection_Engine( $redir_db );
				$engine->init();
				$rest = new WPST_Redirection_REST( $redir_db, $engine );
				$rest->init();
				$this->modules['redirection_engine'] = $engine;
				$this->modules['redirection_rest']   = $rest;
			}
		}

		// 3. WP Last Modified Info module.
		if ( ! empty( $enabled['last_modified'] ) && $this->require_files(
				'last_modified',
				array(
					'includes/modules/last-modified/class-wpst-last-modified.php',
				),
				/* wpst-github-only:start */
				array( 'includes/modules/last-modified/compat-functions.php' )
				/* wpst-github-only:end */
			) ) {
			if ( empty( $this->conflicts['last_modified'] ) ) {
				/* wpst-github-only:start */
				require_once WPST_PLUGIN_DIR . 'includes/modules/last-modified/compat-functions.php';
				/* wpst-github-only:end */
				$last_mod = new WPST_Last_Modified();
				$last_mod->init();
				$this->modules['last_modified'] = $last_mod;
			}
		}

		// 4. Auto Featured Image module.
		if ( ! empty( $enabled['auto_featured_image'] ) && $this->require_files(
				'auto_featured_image',
				array(
					'includes/modules/auto-featured-image/class-wpst-auto-featured-image.php',
				)
			) ) {
			$auto_thumb = new WPST_Auto_Featured_Image();
			$auto_thumb->init();
			$this->modules['auto_featured_image'] = $auto_thumb;
		}

		// 5. Smart Image Optimizer module.
		if ( ! empty( $enabled['image_optimizer'] ) && $this->require_files(
				'image_optimizer',
				array(
					'includes/modules/image-optimizer/class-wpst-image-analyzer.php',
					'includes/modules/image-optimizer/class-wpst-image-engine.php',
					'includes/modules/image-optimizer/class-wpst-image-optimizer.php',
				)
			) ) {
			$img_opt = new WPST_Image_Optimizer();
			$img_opt->init();
			$this->modules['image_optimizer'] = $img_opt;
		}

		// 6. Performance & Cache Suite (WP Rocket Replica).
		if ( ! empty( $enabled['performance'] ) && $this->require_files(
				'performance',
				array(
					'includes/modules/performance/class-wpst-wp-config.php',
					'includes/modules/performance/class-wpst-siteground.php',
					'includes/modules/performance/class-wpst-cloudflare.php',
					'includes/modules/performance/class-wpst-page-cache.php',
					'includes/modules/performance/class-wpst-html-optimizer.php',
					'includes/modules/performance/class-wpst-preloader.php',
					'includes/modules/performance/class-wpst-google-fonts.php',
					'includes/modules/performance/class-wpst-local-analytics.php',
					'includes/modules/performance/class-wpst-external-assets.php',
					'includes/modules/performance/class-wpst-font-optimizer.php',
					'includes/modules/performance/class-wpst-db-cleaner.php',
					'includes/modules/performance/class-wpst-heartbeat.php',
					'includes/modules/performance/class-wpst-bloat.php',
				)
			) ) {

			$page_cache = new WPST_Page_Cache();
			$page_cache->init();

			$preloader = new WPST_Preloader( $page_cache );
			$preloader->init();

			$google_fonts = new WPST_Google_Fonts( $page_cache );
			$google_fonts->init();

			$local_analytics = new WPST_Local_Analytics( $page_cache );
			$local_analytics->init();
			$external_assets = new WPST_External_Assets( $page_cache );
			$external_assets->init();

			$html_opt = new WPST_HTML_Optimizer( $page_cache, $this->modules['image_optimizer'] ?? null, $preloader );
			$html_opt->set_google_fonts( $google_fonts );
			$html_opt->set_external_assets( $external_assets );
			$html_opt->init();

			$db_cleaner = new WPST_DB_Cleaner();
			$db_cleaner->init();

			$heartbeat = new WPST_Heartbeat();
			$heartbeat->init();

			$bloat = new WPST_Bloat();
			$bloat->init();

			$this->modules['page_cache']     = $page_cache;
			$this->modules['html_optimizer'] = $html_opt;
			$this->modules['preloader']      = $preloader;
			$this->modules['google_fonts']   = $google_fonts;
			$this->modules['local_analytics'] = $local_analytics;
			$this->modules['external_assets'] = $external_assets;
			$this->modules['db_cleaner']     = $db_cleaner;
			$this->modules['heartbeat']      = $heartbeat;
			$this->modules['bloat']          = $bloat;
		}

		// Performance module off: a static cache left behind would keep serving pages nobody purges.
		if ( empty( $enabled['performance'] ) ) {
			add_action( 'admin_init', array( $this, 'maybe_teardown_page_cache' ) );
		}

		// Auto-update email notification switches (core / plugins / themes).
		if ( class_exists( 'WPST_Update_Emails' ) ) {
			$update_emails = new WPST_Update_Emails();
			$update_emails->init();
			$this->modules['update_emails'] = $update_emails;
		}

		// 7. Anti-spam (self-hosted, no cloud API).
		if ( ! empty( $enabled['antispam'] ) && $this->require_files(
				'antispam',
				array(
					'includes/modules/antispam/class-wpst-antispam.php',
				)
			) ) {
			$antispam = new WPST_Antispam();
			$antispam->init();
			$this->modules['antispam'] = $antispam;
		}

		// 8. Basic Security hardening (risky options ship off by default).
		if ( ! empty( $enabled['security'] ) && $this->require_files(
				'security',
				array(
					'includes/modules/security/class-wpst-security.php',
				)
			) ) {
			$security = new WPST_Security();
			$security->init();
			$this->modules['security'] = $security;
		}

		// 9. Basic SEO (shares Rank Math's rank_math_* data; paused while another SEO plugin is active).
		// Rewrite rules are flushed after SEO URL settings or the module switch change, on or off.
		add_action(
			'init',
			static function (): void {
				if ( get_option( 'wpst_seo_flush_rewrite' ) ) {
					delete_option( 'wpst_seo_flush_rewrite' );
					if ( function_exists( 'flush_rewrite_rules' ) ) {
						flush_rewrite_rules( false );
					}
				}
			},
			999
		);
		if ( ! empty( $enabled['seo'] ) && $this->require_files(
				'seo',
				array(
					'includes/modules/seo/class-wpst-seo.php',
				),
				array(
					'includes/modules/seo/class-wpst-seo-meta.php',
					'includes/modules/seo/class-wpst-seo-rest.php',
					'includes/modules/seo/class-wpst-seo-site.php',
					'includes/modules/seo/class-wpst-seo-sitemap.php',
					'includes/modules/seo/class-wpst-seo-html-sitemap.php',
					'includes/modules/seo/class-wpst-seo-breadcrumbs.php',
					'includes/modules/seo/class-wpst-seo-schema.php',
					'includes/modules/seo/class-wpst-seo-admin-list.php',
					/* wpst-github-only:start */
					'includes/modules/seo/compat-functions.php',
					/* wpst-github-only:end */
				)
			) ) {
			$seo = new WPST_SEO();
			$this->modules['seo'] = $seo;
			if ( empty( $this->conflicts['seo'] ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-meta.php';
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-rest.php';
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-site.php';
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-sitemap.php';
				$settings = $seo->get_settings();
				if ( WPST_SEO::rank_math_options_exist() ) {
					if ( empty( $settings['imported_at'] ) ) {
						$seo->import_from_rank_math();
					} elseif ( (int) $settings['import_version'] < WPST_SEO::IMPORT_VERSION ) {
						$seo->import_from_rank_math( true );
					}
				}
				$seo->init();
				$seo_meta = new WPST_SEO_Meta( $seo );
				$seo_meta->init();
				$seo_rest = new WPST_SEO_REST( $seo );
				$seo_rest->init();
				$this->modules['seo_meta'] = $seo_meta;
				$this->modules['seo_rest'] = $seo_rest;
				$seo_site = new WPST_SEO_Site( $seo );
				$seo_site->init();
				$this->modules['seo_site'] = $seo_site;
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-html-sitemap.php';
				$seo_html_map = new WPST_SEO_HTML_Sitemap( $seo, $seo_site );
				$seo_html_map->init();
				$this->modules['seo_html_sitemap'] = $seo_html_map;
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-breadcrumbs.php';
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-schema.php';
				require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-admin-list.php';
				$seo_crumbs = new WPST_SEO_Breadcrumbs( $seo );
				$seo_crumbs->init();
				$seo_schema = new WPST_SEO_Schema( $seo, $seo_crumbs );
				$seo_schema->init();
				$seo_list = new WPST_SEO_Admin_List( $seo );
				$seo_list->init();
				$this->modules['seo_breadcrumbs'] = $seo_crumbs;
				$this->modules['seo_schema']      = $seo_schema;
				$this->modules['seo_list']        = $seo_list;
			}
		}

		/* wpst-github-only:start */
		// Native GitHub Releases One-Click Auto-Updater.
		if ( class_exists( 'WPST_GitHub_Updater' ) ) {
			$updater = new WPST_GitHub_Updater();
			$updater->init();
			$this->modules['github_updater'] = $updater;
		}
		/* wpst-github-only:end */

		// Admin Dashboard & Notices.
		if ( ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) && $this->require_files( 'admin', array( 'admin/class-wpst-admin.php' ), array( 'admin/views/dashboard.php' ) ) ) {
			$admin = new WPST_Admin( $this );
			$admin->init();
			$this->modules['admin'] = $admin;
		}

		add_action( 'admin_notices', array( $this, 'render_conflict_notices' ) );
	}

	/**
	 * With the Performance module off, remove a static cache it left behind (drop-in config,
	 * .htaccess rules, cached pages). The config file only exists while the cache is set up,
	 * so this is a single file check on most admin requests.
	 *
	 * @return void
	 */
	public function maybe_teardown_page_cache(): void {
		$cache_root = defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/\\' ) . '/cache/wpst-cache/' : '';
		if ( '' === $cache_root || ( ! file_exists( $cache_root . 'config.json' ) && ! file_exists( $cache_root . 'config.php' ) ) ) {
			return;
		}
		$files = array(
			'includes/modules/performance/class-wpst-wp-config.php',
			'includes/modules/performance/class-wpst-siteground.php',
			'includes/modules/performance/class-wpst-cloudflare.php',
			'includes/modules/performance/class-wpst-page-cache.php',
		);
		if ( ! $this->require_files( 'performance', $files ) ) {
			return;
		}
		( new WPST_Page_Cache() )->teardown();
		// Turning the module back on redeploys the drop-in on the next admin request.
		$perf = get_option( 'wpst_performance_settings', array() );
		if ( is_array( $perf ) && ! empty( $perf['page_cache'] ) ) {
			update_option( 'wpst_cache_autodeploy', 1, false );
		}
	}

	/**
	 * Load a module's files only when all of them are present. A half-copied plugin folder
	 * (an update that was interrupted or is still being written) then skips that module
	 * instead of turning every request into a fatal error.
	 *
	 * @param string             $module Module key, for the admin notice.
	 * @param array<int, string> $files  Paths relative to the plugin folder, loaded now.
	 * @param array<int, string> $later  Files the module loads later or only in some cases
	 *                                   (compat shims, sub-classes): checked, not loaded.
	 * @return bool Whether every file was present (and $files loaded).
	 */
	public function require_files( string $module, array $files, array $later = array() ): bool {
		$missing = array();
		foreach ( array_merge( $files, $later ) as $file ) {
			if ( ! is_readable( WPST_PLUGIN_DIR . $file ) ) {
				$missing[] = $file;
			}
		}
		if ( ! empty( $missing ) ) {
			$this->missing_files[ $module ] = $missing;
			return false;
		}
		foreach ( $files as $file ) {
			require_once WPST_PLUGIN_DIR . $file;
		}
		return true;
	}

	/**
	 * Detect active legacy standalone plugins to prevent duplicate execution or route collisions.
	 *
	 * @return void
	 */
	public function detect_conflicts(): void {
		$this->conflicts = array();

		/* wpst-github-only:start */
		if ( defined( 'CODE_SNIPPETS_VERSION' ) || function_exists( 'Code_Snippets\\code_snippets' ) ) {
			$this->conflicts['code_snippets'] = __( '检测到原版 Code Snippets 插件仍在启用中，本插件已自动暂停代码片段执行与 REST API 接管以避免重复运行或路由冲突；停用原版插件后将自动零迁移无缝接管所有数据与接口。', 'wp-super-toolkit' );
		}
		/* wpst-github-only:end */

		if ( defined( 'REDIRECTION_VERSION' ) || ( class_exists( 'Red_Item', false ) && ! defined( 'WPST_RED_ITEM_COMPAT' ) ) ) {
			$this->conflicts['redirection'] = __( '检测到原版 Redirection 插件仍在启用中，本插件已自动暂停重定向拦截与 REST API 接管；停用原版插件后将自动零迁移无缝接管所有规则、日志与接口。', 'wp-super-toolkit' );
		}

		$seo_plugin = self::active_seo_plugin();
		if ( '' !== $seo_plugin ) {
			/* translators: %s: plugin name */
			$this->conflicts['seo'] = sprintf( __( '检测到 %s 仍在启用中，本插件已自动暂停基础 SEO 模块（标题、Meta、REST 接口）以避免重复输出；停用该插件后即可自动接管，Rank Math 的 rank_math_* 数据会原样使用。注意请只「停用」不要「删除」Rank Math，删除可能会清掉它的数据。', 'wp-super-toolkit' ), $seo_plugin );
		}

		$optimizer = self::active_optimizer_plugin();
		if ( '' !== $optimizer ) {
			/* translators: %s: plugin name */
			$this->conflicts['performance'] = sprintf( __( '检测到 %s 仍在启用中，它自己会做 JS 延迟/推迟、CSS/JS 压缩和 HTML 压缩。为避免两边重复处理把页面弄坏，本插件已自动暂停这几项前端优化（页面缓存、图片懒加载等其他功能照常）。停用该插件后会自动恢复。', 'wp-super-toolkit' ), $optimizer );
		}

		if ( defined( 'WPLMI_VERSION' ) ) {
			$this->conflicts['last_modified'] = __( '检测到原版 WP Last Modified Info 插件仍在启用中，本插件已自动暂停最后修改时间模块以避免重复输出；停用原版插件后即可自动接管。', 'wp-super-toolkit' );
		}
	}

	/**
	 * Name of an active plugin that rewrites the page's scripts and styles itself (so our
	 * Defer / Delay JS / minify would run twice), or '' when none. Filterable for sites that
	 * deliberately run both.
	 *
	 * @return string
	 */
	public static function active_optimizer_plugin(): string {
		$name = '';
		if ( defined( 'NITROPACK_VERSION' ) || defined( 'NITROPACK_HOME_URL' ) || class_exists( 'NitroPack\\WordPress\\NitroPack', false ) ) {
			$name = 'NitroPack';
		} elseif ( defined( 'WP_ROCKET_VERSION' ) ) {
			$name = 'WP Rocket';
		} elseif ( defined( 'PERFMATTERS_VERSION' ) ) {
			$name = 'Perfmatters';
		}
		return function_exists( 'apply_filters' ) ? (string) apply_filters( 'wpst_conflicting_optimizer', $name ) : $name;
	}

	/**
	 * Name of another active SEO plugin, or '' when none.
	 *
	 * @return string
	 */
	public static function active_seo_plugin(): string {
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ) ) {
			return 'Rank Math SEO';
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'Yoast SEO';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'All in One SEO';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'SEOPress';
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			return 'The SEO Framework';
		}
		return '';
	}

	/**
	 * Render admin notices for any detected plugin conflicts.
	 *
	 * @return void
	 */
	public function render_conflict_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! empty( $this->missing_files ) ) {
			$list = array();
			foreach ( $this->missing_files as $module => $files ) {
				$list[] = $module . '（' . implode( '、', $files ) . '）';
			}
			echo '<div class="notice notice-error"><p><strong>WP Super Toolkit：</strong>' . esc_html( '插件文件不完整，以下模块已暂停加载：' . implode( '；', $list ) . '。通常是一次更新没有写完，请到「插件」页重新安装或更新本插件。' ) . '</p></div>';
		}
		if ( empty( $this->conflicts ) ) {
			return;
		}

		$switches = $this->get_module_switches();
		foreach ( $this->conflicts as $key => $message ) {
			if ( in_array( $key, array( 'seo', 'performance' ), true ) && empty( $switches[ $key ] ) ) {
				continue;
			}
			echo '<div class="notice notice-warning is-dismissible"><p><strong>WP Super Toolkit：</strong>' . esc_html( $message ) . '</p></div>';
		}
	}

	/**
	 * Return module on/off switches with safe defaults.
	 *
	 * @return array<string, bool>
	 */
	public function get_module_switches(): array {
		$defaults = array(
			/* wpst-github-only:start */
			'code_snippets'       => true,
			/* wpst-github-only:end */
			'redirection'         => true,
			'last_modified'       => true,
			'auto_featured_image' => true,
			'image_optimizer'     => true,
			'performance'         => true,
			'antispam'            => true,
			'security'            => true,
			'seo'                 => false,
		);
		$saved = get_option( 'wpst_modules_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, $defaults );
	}
}
