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
		if ( function_exists( 'load_plugin_textdomain' ) ) {
			load_plugin_textdomain( 'wp-super-toolkit', false, dirname( WPST_PLUGIN_BASENAME ) . '/languages' );
		}

		WPST_Installer::seed_default_options();
		$this->detect_conflicts();

		$enabled = $this->get_module_switches();

		// 1. Code Snippets module (always load DB class for admin inspection; pause execution & REST if old plugin active).
		if ( ! empty( $enabled['code_snippets'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/class-wpst-snippets-db.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/class-wpst-snippets-executor.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/class-wpst-snippets-rest.php';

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

		// 2. Redirection module.
		if ( ! empty( $enabled['redirection'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-db.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-engine.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-rest.php';

			$redir_db = new WPST_Redirection_DB();
			$this->modules['redirection_db'] = $redir_db;

			if ( empty( $this->conflicts['redirection'] ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/compat-classes.php';
				$engine = new WPST_Redirection_Engine( $redir_db );
				$engine->init();
				$rest = new WPST_Redirection_REST( $redir_db, $engine );
				$rest->init();
				$this->modules['redirection_engine'] = $engine;
				$this->modules['redirection_rest']   = $rest;
			}
		}

		// 3. WP Last Modified Info module.
		if ( ! empty( $enabled['last_modified'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/last-modified/class-wpst-last-modified.php';
			if ( empty( $this->conflicts['last_modified'] ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/last-modified/compat-functions.php';
				$last_mod = new WPST_Last_Modified();
				$last_mod->init();
				$this->modules['last_modified'] = $last_mod;
			}
		}

		// 4. Auto Featured Image module.
		if ( ! empty( $enabled['auto_featured_image'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/auto-featured-image/class-wpst-auto-featured-image.php';
			$auto_thumb = new WPST_Auto_Featured_Image();
			$auto_thumb->init();
			$this->modules['auto_featured_image'] = $auto_thumb;
		}

		// 5. Smart Image Optimizer module.
		if ( ! empty( $enabled['image_optimizer'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-analyzer.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-engine.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-optimizer.php';
			$img_opt = new WPST_Image_Optimizer();
			$img_opt->init();
			$this->modules['image_optimizer'] = $img_opt;
		}

		// 6. Performance & Cache Suite (WP Rocket Replica).
		if ( ! empty( $enabled['performance'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-page-cache.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-html-optimizer.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-preloader.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-db-cleaner.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-heartbeat.php';

			$page_cache = new WPST_Page_Cache();
			$page_cache->init();

			$preloader = new WPST_Preloader( $page_cache );
			$preloader->init();

			$html_opt = new WPST_HTML_Optimizer( $page_cache, $this->modules['image_optimizer'] ?? null, $preloader );
			$html_opt->init();

			$db_cleaner = new WPST_DB_Cleaner();
			$db_cleaner->init();

			$heartbeat = new WPST_Heartbeat();
			$heartbeat->init();

			$this->modules['page_cache']     = $page_cache;
			$this->modules['html_optimizer'] = $html_opt;
			$this->modules['preloader']      = $preloader;
			$this->modules['db_cleaner']     = $db_cleaner;
			$this->modules['heartbeat']      = $heartbeat;
		}

		// 7. Rank Math SEO & Compatible API module.
		if ( ! empty( $enabled['rank_math'] ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/rank-math/class-wpst-rankmath-meta.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/rank-math/class-wpst-rankmath-frontend.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/rank-math/class-wpst-rankmath-sitemap.php';
			require_once WPST_PLUGIN_DIR . 'includes/modules/rank-math/class-wpst-rankmath-rest.php';

			$rm_meta = new WPST_RankMath_Meta();
			$this->modules['rank_math_meta'] = $rm_meta;

			if ( empty( $this->conflicts['rank_math'] ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/rank-math/compat-functions.php';
				$rm_meta->init();

				$rm_frontend = new WPST_RankMath_Frontend( $rm_meta );
				$rm_frontend->init();

				$rm_sitemap = new WPST_RankMath_Sitemap( $rm_meta );
				$rm_sitemap->init();

				$rm_rest = new WPST_RankMath_REST( $rm_meta, $rm_frontend, $this->modules['redirection_db'] ?? null );
				$rm_rest->init();

				$this->modules['rank_math_frontend'] = $rm_frontend;
				$this->modules['rank_math_sitemap']  = $rm_sitemap;
				$this->modules['rank_math_rest']     = $rm_rest;
			}
		}

		// Native GitHub Releases One-Click Auto-Updater.
		if ( class_exists( 'WPST_GitHub_Updater' ) ) {
			$updater = new WPST_GitHub_Updater();
			$updater->init();
			$this->modules['github_updater'] = $updater;
		}

		// Admin Dashboard & Notices.
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			require_once WPST_PLUGIN_DIR . 'admin/class-wpst-admin.php';
			$admin = new WPST_Admin( $this );
			$admin->init();
			$this->modules['admin'] = $admin;
		}

		add_action( 'admin_notices', array( $this, 'render_conflict_notices' ) );
	}

	/**
	 * Detect active legacy standalone plugins to prevent duplicate execution or route collisions.
	 *
	 * @return void
	 */
	public function detect_conflicts(): void {
		$this->conflicts = array();

		if ( defined( 'CODE_SNIPPETS_VERSION' ) || function_exists( 'Code_Snippets\\code_snippets' ) ) {
			$this->conflicts['code_snippets'] = __( '检测到原版 Code Snippets 插件仍在启用中，本插件已自动暂停代码片段执行与 REST API 接管以避免重复运行或路由冲突；停用原版插件后将自动零迁移无缝接管所有数据与接口。', 'wp-super-toolkit' );
		}

		if ( defined( 'REDIRECTION_VERSION' ) || ( class_exists( 'Red_Item', false ) && ! defined( 'WPST_RED_ITEM_COMPAT' ) ) ) {
			$this->conflicts['redirection'] = __( '检测到原版 Redirection 插件仍在启用中，本插件已自动暂停重定向拦截与 REST API 接管；停用原版插件后将自动零迁移无缝接管所有规则、日志与接口。', 'wp-super-toolkit' );
		}

		if ( defined( 'WPLMI_VERSION' ) ) {
			$this->conflicts['last_modified'] = __( '检测到原版 WP Last Modified Info 插件仍在启用中，本插件已自动暂停最后修改时间模块以避免重复输出；停用原版插件后即可自动接管。', 'wp-super-toolkit' );
		}

		if ( defined( 'RANK_MATH_VERSION' ) || ( class_exists( 'RankMath', false ) && ! defined( 'WPST_RANK_MATH_COMPAT' ) ) ) {
			$this->conflicts['rank_math'] = __( '检测到原版 Rank Math SEO 插件仍在启用中，本插件已自动暂停 SEO 模块与 REST API 接管以避免重复输出 Meta/Schema 或路由冲突；停用原版插件后将自动零迁移无缝接管所有 rank_math_* 数据与接口。', 'wp-super-toolkit' );
		}
	}

	/**
	 * Render admin notices for any detected plugin conflicts.
	 *
	 * @return void
	 */
	public function render_conflict_notices(): void {
		if ( empty( $this->conflicts ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		foreach ( $this->conflicts as $message ) {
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
			'code_snippets'       => true,
			'redirection'         => true,
			'last_modified'       => true,
			'auto_featured_image' => true,
			'image_optimizer'     => true,
			'performance'         => true,
			'rank_math'           => true,
		);
		$saved = get_option( 'wpst_modules_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, $defaults );
	}
}
