<?php
/**
 * Plugin installer & safe database table provisioning.
 *
 * Leaves existing tables and their data untouched, creating any missing tables or
 * columns via dbDelta().
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// SQL here interpolates only table names ($wpdb tables and this plugin's own), integer IDs that went
// through absint()/intval(), and fixed conditions; every other value is passed through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

class WPST_Installer {

	/**
	 * Run on plugin activation.
	 *
	 * @param bool $network_wide Whether activated network-wide on multisite.
	 * @return void
	 */
	public static function activate( bool $network_wide = false ): void {
		self::create_tables( $network_wide );
		self::seed_default_options();
		/* wpst-github-only:start */
		self::seed_default_snippets();
		/* wpst-github-only:end */
		self::ensure_directories();

		update_option( 'wpst_version', WPST_VERSION );
	}

	/**
	 * Run on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		$cron_hooks = array(
			'wpst_redirection_log_expire',
			'wpst_cache_lifespan_purge',
			'wpst_cache_preload_batch',
			'wpst_db_scheduled_cleanup',
			'wpst_cache_rewarm_sitemap',
			'wpst_image_opt_queue_run',
			'wpst_image_bulk_run',
			'wpst_af_bulk_run',
			'wpst_hourly_update_check',
		);

		foreach ( $cron_hooks as $hook ) {
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( $hook );
			}
		}

		// Remove our static-cache block from the site .htaccess.
		if ( defined( 'ABSPATH' ) ) {
			$htaccess = ( function_exists( 'get_home_path' ) ? rtrim( (string) get_home_path(), '/\\' ) : rtrim( ABSPATH, '/\\' ) ) . '/.htaccess';
			if ( file_exists( $htaccess ) && is_writable( $htaccess ) && is_readable( WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-page-cache.php' ) ) {
				require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-page-cache.php';
				$c = (string) file_get_contents( $htaccess );
				if ( strpos( $c, '# BEGIN WP Super Toolkit Performance & Cache' ) !== false ) {
					@file_put_contents( $htaccess, WPST_Page_Cache::replace_htaccess_block( $c, null ) );
				}
			}
			delete_option( 'wpst_htaccess_rules_hash' );
		}

		// Clean up generated advanced-cache.php drop-in if it belongs to us.
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
			if ( file_exists( $dropin ) && is_writable( $dropin ) ) {
				$content = (string) file_get_contents( $dropin );
				if ( self::is_own_dropin( $content ) ) {
					wp_delete_file( $dropin );
				}
			}
		}

		// Remove the WP_CACHE line we added to wp-config.php (user-written defines stay untouched).
		if ( defined( 'ABSPATH' ) && is_readable( WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-wp-config.php' ) ) {
			require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-wp-config.php';
			WPST_WP_Config::disable();
		}
	}

	/**
	 * Ensure required compatible tables exist without wiping existing rows.
	 *
	 * @param bool $network_wide Multisite network activation flag.
	 * @return void
	 */
	public static function create_tables( bool $network_wide = false ): void {
		global $wpdb;

		if ( ! isset( $wpdb ) ) {
			return;
		}

		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset_collate = $wpdb->get_charset_collate();

		/* wpst-github-only:start */
		// 1. Code Snippets compatible table: {$wpdb->prefix}snippets.
		$snippets_table = $wpdb->prefix . 'snippets';
		$sql_snippets   = "CREATE TABLE {$snippets_table} (
			id BIGINT(20) NOT NULL AUTO_INCREMENT,
			name TINYTEXT NOT NULL,
			description TEXT NOT NULL,
			code LONGTEXT NOT NULL,
			tags LONGTEXT NOT NULL,
			scope VARCHAR(15) NOT NULL DEFAULT 'global',
			priority SMALLINT NOT NULL DEFAULT 10,
			active TINYINT(1) NOT NULL DEFAULT 0,
			modified DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			revision BIGINT(20) NOT NULL DEFAULT 1,
			cloud_id VARCHAR(255) NULL,
			PRIMARY KEY  (id),
			KEY scope (scope),
			KEY active (active)
		) {$charset_collate};";

		/* wpst-github-only:end */
		// 2. Redirection compatible tables.
		$redir_items  = $wpdb->prefix . 'redirection_items';
		$redir_groups = $wpdb->prefix . 'redirection_groups';
		$redir_logs   = $wpdb->prefix . 'redirection_logs';
		$redir_404    = $wpdb->prefix . 'redirection_404';

		$sql_redir_items = "CREATE TABLE {$redir_items} (
			id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
			url MEDIUMTEXT NOT NULL,
			match_url VARCHAR(2000) DEFAULT NULL,
			match_data TEXT,
			regex INT(11) UNSIGNED NOT NULL DEFAULT 0,
			position INT(11) UNSIGNED NOT NULL DEFAULT 0,
			last_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
			last_access DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			group_id INT(11) NOT NULL DEFAULT 1,
			status ENUM('enabled','disabled') NOT NULL DEFAULT 'enabled',
			action_type VARCHAR(20) NOT NULL DEFAULT 'url',
			action_code INT(11) UNSIGNED NOT NULL DEFAULT 301,
			action_data MEDIUMTEXT,
			match_type VARCHAR(20) NOT NULL DEFAULT 'url',
			title TEXT,
			PRIMARY KEY  (id),
			KEY url (url(191)),
			KEY status (status),
			KEY regex (regex),
			KEY group_idpos (group_id, position),
			KEY group_id (group_id),
			KEY match_url (match_url(191))
		) {$charset_collate};";

		$sql_redir_groups = "CREATE TABLE {$redir_groups} (
			id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(50) NOT NULL,
			tracking INT(11) NOT NULL DEFAULT 1,
			module_id INT(11) UNSIGNED NOT NULL DEFAULT 1,
			status ENUM('enabled','disabled') NOT NULL DEFAULT 'enabled',
			position INT(11) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY module_id (module_id),
			KEY status (status)
		) {$charset_collate};";

		$sql_redir_logs = "CREATE TABLE {$redir_logs} (
			id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
			created DATETIME NOT NULL,
			url MEDIUMTEXT NOT NULL,
			domain VARCHAR(255) DEFAULT NULL,
			sent_to MEDIUMTEXT,
			agent MEDIUMTEXT,
			referrer MEDIUMTEXT,
			http_code INT(11) UNSIGNED NOT NULL DEFAULT 0,
			request_method VARCHAR(10) DEFAULT NULL,
			request_data MEDIUMTEXT,
			redirect_by VARCHAR(50) DEFAULT NULL,
			redirection_id INT(11) UNSIGNED DEFAULT NULL,
			ip VARCHAR(45) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY created (created),
			KEY redirection_id (redirection_id),
			KEY ip (ip)
		) {$charset_collate};";

		$sql_redir_404 = "CREATE TABLE {$redir_404} (
			id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
			created DATETIME NOT NULL,
			url MEDIUMTEXT NOT NULL,
			domain VARCHAR(255) DEFAULT NULL,
			agent VARCHAR(255) DEFAULT NULL,
			referrer VARCHAR(255) DEFAULT NULL,
			http_code INT(11) UNSIGNED NOT NULL DEFAULT 404,
			request_method VARCHAR(10) DEFAULT NULL,
			request_data MEDIUMTEXT,
			ip VARCHAR(45) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY created (created),
			KEY ip (ip)
		) {$charset_collate};";

		$tables_sql = array(
			/* wpst-github-only:start */
			$snippets_table => $sql_snippets,
			/* wpst-github-only:end */
			$redir_items    => $sql_redir_items,
			$redir_groups   => $sql_redir_groups,
			$redir_logs     => $sql_redir_logs,
			$redir_404      => $sql_redir_404,
		);

		/* wpst-github-only:start */
		if ( is_multisite() && $network_wide ) {
			$ms_snippets = $wpdb->base_prefix . 'ms_snippets';
			$tables_sql[ $ms_snippets ] = str_replace( $snippets_table, $ms_snippets, $sql_snippets );
		}
		/* wpst-github-only:end */

		foreach ( $tables_sql as $table_name => $sql ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
			if ( $exists !== $table_name ) {
				if ( function_exists( 'dbDelta' ) ) {
					dbDelta( $sql );
				} else {
					$wpdb->query( $sql );
				}
			}
		}

		// Seed default redirection groups ONLY if the table is completely empty.
		$group_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$redir_groups}" );
		if ( 0 === $group_count ) {
			$wpdb->insert(
				$redir_groups,
				array(
					'name'      => 'Redirections',
					'tracking'  => 1,
					'module_id' => 1,
					'status'    => 'enabled',
					'position'  => 0,
				)
			);
			$wpdb->insert(
				$redir_groups,
				array(
					'name'      => 'Modified Posts',
					'tracking'  => 1,
					'module_id' => 1,
					'status'    => 'enabled',
					'position'  => 1,
				)
			);
		}
	}

	/**
	 * Default value of every plugin setting, by option name. Also the schema the settings
	 * screen sanitizes against (WPST_Admin::sanitize_settings()).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function default_options(): array {
		foreach ( array( 'WPST_Last_Modified' => 'includes/modules/last-modified/class-wpst-last-modified.php', 'WPST_Antispam' => 'includes/modules/antispam/class-wpst-antispam.php' ) as $class => $file ) {
			if ( ! class_exists( $class ) && is_readable( WPST_PLUGIN_DIR . $file ) ) {
				require_once WPST_PLUGIN_DIR . $file;
			}
		}
		$defaults = array(
			'wpst_modules_settings'         => array(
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
			),
			'wpst_general_settings'         => array(
				'cleanup_on_uninstall'        => false,
				/* wpst-github-only:start */
				'github_repo'                 => 'tod-zhang/wp-super-toolkit',
				'github_token'                => '',
				/* wpst-github-only:end */
				'disable_core_update_email'   => true,
				'disable_plugin_update_email' => true,
				'disable_theme_update_email'  => true,
				'update_email_on_failure'     => true,
			),
			'wpst_last_modified_settings'   => array(
				'enabled'            => true,
				'position'           => 'manual', // before_content, after_content, replace_date, manual
				'post_types'         => array( 'post', 'page' ),
				'template'           => WPST_Last_Modified::default_template(),
				'time_format_mode'   => 'default', // default, custom, human
				'custom_date_format' => WPST_Last_Modified::default_date_format(),
				'min_gap_minutes'    => 60,
				'schema_mode'        => 'auto', // auto, inline, off
				'show_admin_column'  => true,
				'show_author_link'   => false,
			),
			'wpst_auto_featured_settings'   => array(
				'enabled'            => true,
				'post_types'         => array( 'post', 'page' ),
				'on_save'            => true,
				'runtime_fallback'   => true,
				'sideload_external'  => false,
				'min_width'          => 120,
				'min_height'         => 120,
				'default_image_id'   => 0,
				'skip_domains'       => '',
			),
			'wpst_image_optimizer_settings' => array(
				'auto_optimize'      => true,
				'mode'               => 'smart', // smart, lossless, ultra
				'generate_webp'      => true,
				'generate_avif'      => true,
				'backup_originals'   => true,
				'strip_exif'         => true,
				'max_width'          => 2560,
				'max_height'         => 2560,
				'delivery_mode'      => 'picture', // picture, rewrite, off
				'optimize_thumbs'    => true,
				'exclude_classes'    => 'no-webp,skip-lazy',
			),
			'wpst_performance_settings'     => array(
				// On by default for new installs (existing sites keep their saved choice),
				// unless another cache plugin already owns advanced-cache.php.
				'page_cache'          => ! self::foreign_advanced_cache_present(),
				'mobile_cache'        => false,
				'cache_lifespan_hrs'  => 10,
				// Only acts when SiteGround's Site Tools socket exists.
				'siteground_flush'    => true,
				'ignored_query_args'  => "utm_source\nutm_medium\nutm_campaign\nutm_term\nutm_content\nfbclid\ngclid\nmsclkid",
				'excluded_urls'       => "/cart/*\n/checkout/*\n/my-account/*",
				'excluded_cookies'    => "woocommerce_items_in_cart\nwp_woocommerce_session_",
				'minify_html'         => true,
				// Options flagged with a risk note in the admin UI ship off by default.
				'minify_css'          => false,
				'combine_css'         => false,
				'async_css'           => false,
				'critical_css'        => '',
				'rucss_enabled'       => false,
				'rucss_safelist'      => "active\nopen\nshow\nhide\nis-.*\nhas-.*\nswiper-.*\nelementor-.*\nwp-block-.*\nmodal.*\nmenu.*\nsub-menu.*",
				'minify_js'           => false,
				// Defer is on by default for new installs (existing sites keep their saved
				// choice); jQuery core + migrate stay blocking because inline scripts rely on them.
				'defer_js'            => true,
				'defer_js_exclude'    => "jquery.min.js\njquery.js\njquery-migrate",
				// On by default for new installs (existing sites keep their saved choice).
				// Interaction runs scripts immediately; the timeout is only a fallback for
				// visitors who never interact, so analytics and JS-rendered content still load.
				'delay_js'            => true,
				'delay_js_timeout'    => 10,
				'delay_js_exclude'    => self::default_delay_js_exclusions(),
				'delay_js_scope'      => 'all',
				'delay_js_mode'       => 'interaction',
				'lazyload_images'     => true,
				'lazyload_iframes'    => true,
				'lazyload_skip_first' => 2,
				'hero_fetchpriority'  => true,
				'youtube_facade'      => true,
				'add_image_dims'      => true,
				'disable_emojis'      => true,
				'disable_embeds'      => false,
				'remove_dashicons'    => true,
				'load_used_block_css' => true,
				// Old themes/plugins may still call removed jQuery APIs: opt-in only.
				'disable_jquery_migrate' => false,
				'post_revisions_limit'   => '',
				'preload_sitemap'     => true,
				'preload_hover_links' => true,
				'dns_prefetch'        => '',
				'preconnect'          => '',
				'preload_fonts'       => '',
				'self_host_google_fonts' => false,
				'local_analytics'     => false,
				'ga_tracking_id'      => '',
				'ga_position'         => 'header',
				'ga_script_type'      => 'gtag',
				'ga_track_admins'     => false,
				'self_host_assets'    => false,
				'self_host_assets_exclude' => '',
				'self_host_gravatars' => false,
				'font_display_swap'   => false,
				'preload_fonts_auto'  => false,
				'cdn_enabled'         => false,
				'cdn_cname'           => '',
				'cdn_dirs'            => 'wp-content,wp-includes',
				'heartbeat_dashboard' => 'reduce',
				'heartbeat_editor'    => 'reduce',
				'heartbeat_frontend'  => 'disable',
				'db_auto_clean'       => 'off',
			),
		);

		$defaults['wpst_antispam_settings'] = WPST_Antispam::defaults();
		return $defaults;
	}

	/**
	 * Initialize default plugin options if they do not exist yet.
	 *
	 * @return void
	 */
	public static function maybe_seed_default_options(): void {
		// The defaults only need adding once per plugin version (each request used to build them,
		// reading advanced-cache.php and loading two module files every time).
		if ( WPST_VERSION === get_option( 'wpst_defaults_seeded', '' ) ) {
			return;
		}
		if ( self::seed_default_options() ) {
			update_option( 'wpst_defaults_seeded', WPST_VERSION );
		}
	}

	/**
	 * Initialize default plugin options if they do not exist yet.
	 *
	 * @return bool False when module files it needs are missing (a half-copied update); nothing is written then.
	 */
	public static function seed_default_options(): bool {
		foreach ( array( 'WPST_Last_Modified' => 'includes/modules/last-modified/class-wpst-last-modified.php', 'WPST_Antispam' => 'includes/modules/antispam/class-wpst-antispam.php' ) as $class => $file ) {
			if ( ! class_exists( $class ) ) {
				if ( ! is_readable( WPST_PLUGIN_DIR . $file ) ) {
					return false;
				}
				require_once WPST_PLUGIN_DIR . $file;
			}
		}
		$defaults = self::default_options();

		// Fresh install with page cache on: deploy advanced-cache.php + WP_CACHE once on
		// the next admin request (see WPST_Page_Cache::maybe_autodeploy_advanced_cache()).
		if ( false === get_option( 'wpst_performance_settings', false ) && ! empty( $defaults['wpst_performance_settings']['page_cache'] ) ) {
			add_option( 'wpst_cache_autodeploy', 1, '', false );
		}

		foreach ( $defaults as $key => $value ) {
			if ( false === get_option( $key, false ) ) {
				add_option( $key, $value );
			}
		}

		// Existing sites keep their Delay JS on/off choice, but an untouched exclusion
		// list from an older version is upgraded so the current default exclusions
		// (consent banners, analytics, conversion scripts) are in place whenever Delay JS
		// is (or later gets) switched on.
		$perf = get_option( 'wpst_performance_settings', array() );
		if ( is_array( $perf ) && isset( $perf['delay_js_exclude'] ) && self::is_untouched_old_delay_js_default( (string) $perf['delay_js_exclude'] ) ) {
			$perf['delay_js_exclude'] = self::default_delay_js_exclusions();
			update_option( 'wpst_performance_settings', $perf );
		}
		return true;
	}

	/**
	 * Markers that identify an advanced-cache.php drop-in written by this plugin.
	 */
	public const DROPIN_MARKERS = array(
		'WPST_ADVANCED_CACHE',
		/* wpst-github-only:start */
		'WP_SUPER_TOOLKIT_ADVANCED_CACHE', // Drop-ins written before 1.4.28.
		/* wpst-github-only:end */
	);

	/**
	 * Whether advanced-cache.php contents were written by this plugin (so it may be replaced or
	 * removed). A drop-in of any other cache plugin is never touched.
	 *
	 * @param string $contents File contents.
	 * @return bool
	 */
	public static function is_own_dropin( string $contents ): bool {
		foreach ( self::DROPIN_MARKERS as $marker ) {
			if ( false !== strpos( $contents, "'" . $marker . "'" ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether wp-content/advanced-cache.php exists and belongs to another plugin
	 * (WP Rocket, W3TC, LiteSpeed Cache, ...). Page cache then stays off by default
	 * so two page caches never run at once.
	 *
	 * @param string $content_dir Optional custom wp-content dir (for testing).
	 * @return bool
	 */
	public static function foreign_advanced_cache_present( string $content_dir = '' ): bool {
		if ( '' === $content_dir ) {
			if ( ! defined( 'WP_CONTENT_DIR' ) ) {
				return false;
			}
			$content_dir = WP_CONTENT_DIR;
		}
		$dropin = rtrim( $content_dir, '/\\' ) . '/advanced-cache.php';
		if ( ! file_exists( $dropin ) ) {
			return false;
		}
		$c = (string) @file_get_contents( $dropin );
		return ! self::is_own_dropin( $c );
	}

	/**
	 * Default Delay JS exclusion keywords (one per line), matched against a
	 * script's src, inline body and id.
	 *
	 * Kept conservative so Delay JS can be on by default without breaking sites:
	 * jQuery core (inline scripts everywhere depend on it), WordPress core
	 * packages, cookie-consent / CMP banners (which must show and block trackers
	 * before any interaction for GDPR compliance), GA4 / Site Kit analytics so
	 * visits and first-click events are recorded, and conversion-critical scripts
	 * (consult popup, ad pixel) that a call-to-action needs on the first click.
	 *
	 * @return string
	 */
	public static function default_delay_js_exclusions(): string {
		return implode(
			"\n",
			array_merge(
				self::DELAY_JS_DEFAULTS_1_4_28,
				array(
					// Analytics: GA4 / gtag.js (Google's URL or the locally hosted copy) and
					// Google Site Kit's tag and event-tracking scripts. Delaying them loses
					// visitors who leave before interacting and events fired on first click.
					'googletagmanager.com',
					'gtag',
					'wpst-analytics',
					'google-site-kit',
					'google-analytics.com',
					// Ad conversion pixels / tags (Google Ads, Meta, LINE, TikTok, Microsoft
					// Ads) and Microsoft Clarity, whose inline snippets name these hosts.
					'googleadservices.com',
					'connect.facebook.net',
					'line-scdn.net/n/line_tag',
					'analytics.tiktok.com',
					'bat.bing.com',
					'clarity.ms',
					// Conversion scripts: consult popup and ad pixel, which must be ready
					// before the first click on a call-to-action.
					'site-ask',
					'oaiq',
				)
			)
		);
	}

	/**
	 * Whether a saved Delay JS exclusion list is exactly a default from an older version
	 * (whitespace and blank lines ignored), so it can be replaced by the current default
	 * without losing anything the site owner typed.
	 *
	 * @param string $list Saved exclusion list.
	 * @return bool
	 */
	public static function is_untouched_old_delay_js_default( string $list ): bool {
		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $list ) ) ) );
		foreach ( array( array( 'jquery.min.js', 'jquery.js', 'wp-includes/js/dist' ), self::DELAY_JS_DEFAULTS_1_4_28 ) as $old ) {
			if ( $lines === $old ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Default Delay JS exclusions up to 1.4.28 (jQuery, WordPress core packages and
	 * cookie-consent banners). Kept so an untouched list from those versions is recognised.
	 */
	private const DELAY_JS_DEFAULTS_1_4_28 = array(
		// jQuery core + migrate.
		'jquery.min.js',
		'jquery.js',
		'jquery-migrate',
		// WordPress core packages (wp.i18n, wp.hooks, ...).
		'wp-includes/js/dist',
		// Cookie consent / CMP banners.
		'cookie-law-info',
		'cookieyes',
		'cookie-notice',
		'complianz',
		'cmplz',
		'cookiebot',
		'consent.cookiebot.com',
		'iubenda',
		'borlabs-cookie',
		'otSDKStub',
		'cookielaw.org',
		'usercentrics',
		'termly',
		'gdpr-cookie-compliance',
		'real-cookie-banner',
	);

	/* wpst-github-only:start */
	/**
	 * Seed the built-in default snippets (see code-snippets/default-snippets.php).
	 *
	 * Each default is inserted at most once: its key is remembered in the
	 * `wpst_default_snippets_seeded` option, so a snippet the user deletes is
	 * never re-created. A snippet whose name already exists in the table is
	 * marked as seeded without inserting a duplicate.
	 *
	 * Cheap to call on every request: returns early once every key is seeded.
	 *
	 * @return void
	 */
	public static function seed_default_snippets(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) ) {
			return;
		}

		$defaults = require WPST_PLUGIN_DIR . 'includes/modules/code-snippets/default-snippets.php';
		if ( ! is_array( $defaults ) || empty( $defaults ) ) {
			return;
		}

		$seeded = get_option( 'wpst_default_snippets_seeded', array() );
		if ( ! is_array( $seeded ) ) {
			$seeded = array();
		}

		$pending = array();
		foreach ( $defaults as $snippet ) {
			if ( ! in_array( $snippet['key'], $seeded, true ) ) {
				$pending[] = $snippet;
			}
		}
		if ( empty( $pending ) ) {
			return;
		}

		$table = $wpdb->prefix . 'snippets';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return; // Table not provisioned yet; try again on a later request.
		}

		$now = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		foreach ( $pending as $snippet ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE name = %s", $snippet['name'] ) );
			if ( 0 === $exists ) {
				$inserted = $wpdb->insert(
					$table,
					array(
						'name'        => $snippet['name'],
						'description' => $snippet['description'],
						'code'        => $snippet['code'],
						'tags'        => 'wpst-default',
						'scope'       => $snippet['scope'],
						'priority'    => (int) $snippet['priority'],
						'active'      => (int) $snippet['active'],
						'modified'    => $now,
					)
				);
				if ( false === $inserted ) {
					continue; // Leave unseeded so it is retried.
				}
			}
			$seeded[] = $snippet['key'];
		}

		update_option( 'wpst_default_snippets_seeded', array_values( array_unique( $seeded ) ) );
	}
	/* wpst-github-only:end */

	/**
	 * Ensure cache and backup directories exist and are writable.
	 *
	 * @return void
	 */
	public static function ensure_directories(): void {
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			return;
		}

		$dirs = array(
			WP_CONTENT_DIR . '/cache/wpst-cache',
			WP_CONTENT_DIR . '/cache/wpst-min',
			WP_CONTENT_DIR . '/cache/wpst-min/css',
			WP_CONTENT_DIR . '/cache/wpst-min/js',
		);

		// The image backup folder is created (with a random name and deny rules) on first use.

		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				if ( function_exists( 'wp_mkdir_p' ) ) {
					wp_mkdir_p( $dir );
				} else {
					@mkdir( $dir, 0755, true );
				}
			}
		}
	}
}
