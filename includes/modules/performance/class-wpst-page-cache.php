<?php
/**
 * WP Rocket-like Static Page Cache manager & advanced-cache.php drop-in controller.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wpst-wp-config.php';
require_once __DIR__ . '/class-wpst-siteground.php';
require_once __DIR__ . '/class-wpst-cloudflare.php';

class WPST_Page_Cache {

	/**
	 * Drop-in template revision; bump when templates/advanced-cache.tpl.php changes.
	 */
	public const DROPIN_VERSION = '4';

	/**
	 * Settings file read by the drop-in (plain JSON data, never PHP).
	 */
	public const CONFIG_FILE = 'config.json';

	/**
	 * Settings file written by versions before 1.4.28 (removed on upgrade).
	 */
	public const LEGACY_CONFIG_FILE = 'config.php';

	/**
	 * Cookie names (prefix match) that always bypass the static cache, for reading and writing.
	 * Must match the list in templates/advanced-cache.tpl.php.
	 */
	public const ALWAYS_BYPASS_COOKIES = array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'wordpress_no_cache', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_', 'PHPSESSID' );

	/**
	 * Transient key holding cached directory stats.
	 */
	private const STATS_TRANSIENT = 'wpst_cache_stats';

	/**
	 * Mobile user-agent regex shared by PHP storage, drop-in, and server rules.
	 */
	public const MOBILE_UA_REGEX = 'Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi|iPhone|iPod';

	/**
	 * Optional custom cache root directory (primarily for automated tests).
	 *
	 * @var string
	 */
	private string $cache_root_override = '';

	/**
	 * SiteGround Dynamic Cache flusher (created on first use).
	 *
	 * @var WPST_SiteGround_Cache|null
	 */
	private ?WPST_SiteGround_Cache $siteground = null;

	/**
	 * Cloudflare purger (created on first use).
	 *
	 * @var WPST_Cloudflare_Cache|null
	 */
	private ?WPST_Cloudflare_Cache $cloudflare = null;

	/**
	 * Whether a regex redirect already purged everything in this request.
	 *
	 * @var bool
	 */
	private bool $redirect_purged_all = false;

	/**
	 * Products already purged in this request.
	 *
	 * @var array<int, bool>
	 */
	private array $wc_purged = array();

	/**
	 * Whether the end-of-request upstream flush is registered.
	 *
	 * @var bool
	 */
	private bool $upstream_flush_scheduled = false;

	/**
	 * Constructor.
	 *
	 * @param string $cache_root_override Optional custom cache directory.
	 */
	public function __construct( string $cache_root_override = '' ) {
		$this->cache_root_override = $cache_root_override;
	}

	/**
	 * SiteGround Dynamic Cache flusher used by every purge.
	 *
	 * @return WPST_SiteGround_Cache
	 */
	public function get_siteground(): WPST_SiteGround_Cache {
		if ( null === $this->siteground ) {
			$this->siteground = new WPST_SiteGround_Cache();
		}
		return $this->siteground;
	}

	/**
	 * Replace the SiteGround flusher (tests).
	 *
	 * @param WPST_SiteGround_Cache $siteground Flusher.
	 * @return void
	 */
	public function set_siteground( WPST_SiteGround_Cache $siteground ): void {
		$this->siteground = $siteground;
	}

	/**
	 * Cloudflare purger used by every purge.
	 *
	 * @return WPST_Cloudflare_Cache
	 */
	public function get_cloudflare(): WPST_Cloudflare_Cache {
		if ( null === $this->cloudflare ) {
			$this->cloudflare = new WPST_Cloudflare_Cache();
		}
		return $this->cloudflare;
	}

	/**
	 * Replace the Cloudflare purger (tests).
	 *
	 * @param WPST_Cloudflare_Cache $cloudflare Purger.
	 * @return void
	 */
	public function set_cloudflare( WPST_Cloudflare_Cache $cloudflare ): void {
		$this->cloudflare = $cloudflare;
	}

	/**
	 * Send queued upstream cache flushes: SiteGround first, then Cloudflare, so Cloudflare
	 * never refills from a stale SiteGround copy. Called before `wpst_cache_purged_*` fire.
	 *
	 * @return void
	 */
	public function flush_upstream(): void {
		$this->get_siteground()->flush();
		$this->get_cloudflare()->flush();
	}

	/**
	 * Register automatic cache purge hooks & expiration cron.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'save_post', array( $this, 'on_save_post_purge' ), 30 );
		add_action( 'before_delete_post', array( $this, 'on_save_post_purge' ), 30 );
		add_action( 'wp_trash_post', array( $this, 'on_save_post_purge' ), 30 );
		// The URL a post had before this save (unpublished, made private, slug changed) must go too.
		add_action( 'post_updated', array( $this, 'on_post_updated_purge_old_url' ), 30, 3 );
		// A new or changed redirect only works once the cached copy of its source URL is gone.
		add_action( 'wpst_redirection_item_saved', array( $this, 'on_redirect_saved' ) );
		// WooCommerce stock and scheduled-sale changes do not fire save_post.
		foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock' ) as $wc_hook ) {
			add_action( $wc_hook, array( $this, 'on_wc_product_changed' ), 30 );
		}
		foreach ( array( 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status' ) as $wc_hook ) {
			add_action( $wc_hook, array( $this, 'on_wc_product_changed' ), 30, 1 );
		}
		foreach ( array( 'wc_after_products_starting_sales', 'wc_after_products_ending_sales' ) as $wc_hook ) {
			add_action( $wc_hook, array( $this, 'on_wc_products_changed' ), 30 );
		}
		add_action( 'comment_post', array( $this, 'on_comment_purge' ), 30, 2 );
		add_action( 'wp_set_comment_status', array( $this, 'on_comment_status_purge' ), 30 );
		add_action( 'edited_term', array( $this, 'on_term_purge' ), 30, 3 );
		add_action( 'delete_term', array( $this, 'on_term_purge' ), 30, 3 );
		add_action( 'switch_theme', array( $this, 'purge_all_hook' ) );
		add_action( 'wp_update_nav_menu', array( $this, 'purge_all_hook' ) );
		add_action( 'customize_save_after', array( $this, 'purge_all_hook' ) );
		add_action( 'update_option_sidebars_widgets', array( $this, 'purge_all_hook' ) );
		add_action( 'wpst_cache_lifespan_purge', array( $this, 'purge_expired' ) );
		add_action( 'admin_init', array( $this, 'maybe_upgrade_advanced_cache' ) );
		add_action( 'admin_init', array( $this, 'maybe_autodeploy_advanced_cache' ), 5 );
		add_action( 'admin_init', array( $this, 'maybe_sync_htaccess' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'wpst_cache_lifespan_purge' ) ) {
			wp_schedule_event( time() + 3600, 'hourly', 'wpst_cache_lifespan_purge' );
		}
	}

	/**
	 * REST API for cache actions (works with application passwords; replaces WP Rocket's
	 * `wp-rocket/clear-website-cache`):
	 *
	 * - `POST /wpst/v1/cache/purge`                    purge all pages + minified CSS/JS
	 * - `POST /wpst/v1/cache/purge {"urls": [...]}`    purge only these URLs
	 *
	 * Both flush SiteGround's Dynamic Cache (when present) and then fire the usual
	 * `wpst_cache_purged_all` / `wpst_cache_purged_urls` actions.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'wpst/v1',
			'/cache/purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_purge' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'urls' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'required' => false,
					),
				),
			)
		);
	}

	/**
	 * REST callback: purge everything, or only the given URLs on this site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_purge( $request ) {
		$urls = $request->get_param( 'urls' );
		if ( null === $urls || array() === $urls ) {
			$deleted = $this->purge_all( true );
			return new WP_REST_Response(
				array(
					'success' => true,
					'scope'      => 'all',
					'deleted'    => $deleted,
					'siteground' => $this->get_siteground_rest_status(),
					'cloudflare' => $this->get_cloudflare()->get_rest_status(),
				),
				200
			);
		}

		if ( ! is_array( $urls ) ) {
			return new WP_Error( 'wpst_cache_bad_urls', 'urls must be an array of URLs.', array( 'status' => 400 ) );
		}

		$site_host = strtolower( (string) ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: '' ) );
		$purged    = array();
		$skipped   = array();
		foreach ( $urls as $url ) {
			$url  = trim( (string) $url );
			$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
			if ( '' === $url || ( '' !== $host && $host !== $site_host ) ) {
				$skipped[] = $url;
				continue;
			}
			$this->purge_url( $url );
			$purged[] = $url;
		}
		$this->clear_stats_cache();
		$this->flush_upstream();
		if ( ! empty( $purged ) && function_exists( 'do_action' ) ) {
			do_action( 'wpst_cache_purged_urls', $purged );
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'scope'   => 'urls',
				'purged'     => $purged,
				'skipped'    => $skipped,
				'siteground' => $this->get_siteground_rest_status(),
				'cloudflare' => $this->get_cloudflare()->get_rest_status(),
			),
			200
		);
	}

	/**
	 * SiteGround part of the REST purge response.
	 *
	 * @return array{detected: bool, enabled: bool, flush: array|null}
	 */
	private function get_siteground_rest_status(): array {
		$sg = $this->get_siteground();
		return array(
			'detected' => $sg->is_detected(),
			'enabled'  => $sg->is_enabled(),
			'flush'    => $sg->get_request_result(),
		);
	}

	/**
	 * Hook-safe wrapper for purge_all (hooks pass unrelated args such as theme names / menu IDs).
	 *
	 * @return void
	 */
	public function purge_all_hook(): void {
		$this->purge_all( true );
	}

	/**
	 * Re-deploy an outdated drop-in written by an earlier plugin version.
	 *
	 * @param string $content_dir Optional custom wp-content dir (for testing).
	 * @return bool True when the drop-in was upgraded.
	 */
	public function maybe_upgrade_advanced_cache( string $content_dir = '' ): bool {
		$dir    = '' !== $content_dir ? rtrim( $content_dir, '/\\' ) : rtrim( WP_CONTENT_DIR, '/\\' );
		$target = $dir . '/advanced-cache.php';
		if ( ! is_readable( $target ) ) {
			return false;
		}
		$c = (string) file_get_contents( $target );
		if ( ! WPST_Installer::is_own_dropin( $c ) || strpos( $c, 'WPST_DROPIN_VERSION ' . self::DROPIN_VERSION ) !== false ) {
			return false;
		}
		$res = $this->deploy_advanced_cache( $content_dir );
		return $res['ok'];
	}

	/**
	 * One-time deploy of advanced-cache.php + WP_CACHE after a fresh install, where
	 * page cache ships on by default. Runs a single attempt: on hosts where
	 * wp-content or wp-config.php is not writable it fails quietly and the admin
	 * shows the usual "page cache not active yet" notice. Never overwrites a
	 * drop-in that belongs to another cache plugin.
	 *
	 * @param string $content_dir Optional custom wp-content dir (for testing).
	 * @return bool True when the drop-in was deployed.
	 */
	public function maybe_autodeploy_advanced_cache( string $content_dir = '' ): bool {
		if ( ! get_option( 'wpst_cache_autodeploy', false ) ) {
			return false;
		}
		delete_option( 'wpst_cache_autodeploy' );

		$settings = $this->get_settings();
		if ( empty( $settings['page_cache'] ) ) {
			return false;
		}
		$dir    = '' !== $content_dir ? rtrim( $content_dir, '/\\' ) : rtrim( WP_CONTENT_DIR, '/\\' );
		$target = $dir . '/advanced-cache.php';
		if ( file_exists( $target ) && ! WPST_Installer::is_own_dropin( (string) @file_get_contents( $target ) ) ) {
			return false;
		}
		$res = $this->deploy_advanced_cache( $content_dir );
		return $res['ok'];
	}

	/**
	 * Return performance settings with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( 'wpst_performance_settings', array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Return static page cache root directory.
	 *
	 * @return string
	 */
	public function get_cache_root(): string {
		if ( '' !== $this->cache_root_override ) {
			return rtrim( $this->cache_root_override, '/\\' );
		}
		return rtrim( WP_CONTENT_DIR, '/\\' ) . '/cache/wpst-cache';
	}

	/**
	 * Deploy `wp-content/advanced-cache.php` drop-in and sync config file.
	 *
	 * @param string $content_dir Optional custom wp-content dir (for testing).
	 * @return array{ok: bool, message: string, wp_cache_defined: bool}
	 */
	public function deploy_advanced_cache( string $content_dir = '' ): array {
		$dir    = '' !== $content_dir ? rtrim( $content_dir, '/\\' ) : rtrim( WP_CONTENT_DIR, '/\\' );
		$target = $dir . '/advanced-cache.php';
		$tpl    = WPST_PLUGIN_DIR . 'includes/modules/performance/templates/advanced-cache.tpl.php';

		if ( WPST_Installer::foreign_advanced_cache_present( $dir ) ) {
			return array(
				'ok'               => false,
				'message'          => __( 'wp-content/advanced-cache.php 属于另一个缓存插件（如 NitroPack、WP Rocket），本插件不会覆盖它。请先停用那个缓存插件，或关闭本插件的页面缓存。', 'wp-super-toolkit' ),
				'wp_cache_defined' => self::wp_cache_enabled(),
			);
		}

		$this->write_config_file();

		if ( ! is_readable( $tpl ) ) {
			return array(
				'ok'               => false,
				'message'          => __( '未找到 advanced-cache.php 模板文件。', 'wp-super-toolkit' ),
				'wp_cache_defined' => self::wp_cache_enabled(),
			);
		}

		$contents = (string) file_get_contents( $tpl );
		// Every front-end request includes this file: write it atomically so no request ever
		// loads a half-written drop-in (a parse error there is a site-wide 500).
		$written = '' !== $contents && WPST_Installer::is_own_dropin( $contents ) && $this->atomic_write( $target, $contents );

		if ( ! $written ) {
			return array(
				'ok'               => false,
				'message'          => __( '无法写入 wp-content/advanced-cache.php，请检查目录写权限。', 'wp-super-toolkit' ),
				'wp_cache_defined' => self::wp_cache_enabled(),
			);
		}

		// The drop-in only runs when WP_CACHE is true, so switch it on in wp-config.php too.
		$cfg = '' === $content_dir ? WPST_WP_Config::enable() : array( 'ok' => self::wp_cache_enabled(), 'changed' => false, 'message' => '' );
		$on  = ( defined( 'WP_CACHE' ) && WP_CACHE ) || $cfg['ok'];

		$message = __( '已成功写入 advanced-cache.php 静态缓存加速入口。', 'wp-super-toolkit' );
		if ( $cfg['changed'] ) {
			$message .= ' ' . $cfg['message'];
		} elseif ( ! $on ) {
			$message .= ' ' . $cfg['message'] . ' ' . __( '请手动在 wp-config.php 的 “That\'s all, stop editing” 一行上方添加 define( \'WP_CACHE\', true );', 'wp-super-toolkit' );
		}

		return array(
			'ok'               => true,
			'message'          => $message,
			'wp_cache_defined' => $on,
			'reload'           => true,
		);
	}

	/**
	 * Whether WP_CACHE is on for this request or has just been written to wp-config.php.
	 *
	 * @return bool
	 */
	public static function wp_cache_enabled(): bool {
		return ( defined( 'WP_CACHE' ) && WP_CACHE ) || WPST_WP_Config::file_has_wp_cache();
	}

	/**
	 * Remove generated `advanced-cache.php` if owned by WP Super Toolkit.
	 *
	 * @param string $content_dir Optional custom wp-content dir.
	 * @return bool
	 */
	public function remove_advanced_cache( string $content_dir = '' ): bool {
		$dir    = '' !== $content_dir ? rtrim( $content_dir, '/\\' ) : rtrim( WP_CONTENT_DIR, '/\\' );
		$target = $dir . '/advanced-cache.php';
		if ( file_exists( $target ) ) {
			$c = (string) file_get_contents( $target );
			if ( WPST_Installer::is_own_dropin( $c ) ) {
				if ( '' === $content_dir ) {
					WPST_WP_Config::disable();
				}
				wp_delete_file( $target );
				return ! file_exists( $target );
			}
		}
		return false;
	}

	/**
	 * Switch the static cache off completely: used when the Performance module is turned off,
	 * so no cached page keeps being served (by the drop-in or by `.htaccess`) while nothing
	 * purges it any more. Keeps wp-config.php untouched (WP_CACHE without a drop-in is harmless).
	 *
	 * @param string $content_dir   Optional custom wp-content dir (testing).
	 * @param string $htaccess_path Optional `.htaccess` path (testing).
	 * @return void
	 */
	public function teardown( string $content_dir = '', string $htaccess_path = '' ): void {
		$root = $this->get_cache_root();
		foreach ( array( self::CONFIG_FILE, self::LEGACY_CONFIG_FILE ) as $cfg_file ) {
			if ( file_exists( $root . '/' . $cfg_file ) ) {
				wp_delete_file( $root . '/' . $cfg_file );
			}
		}
		$dir    = '' !== $content_dir ? rtrim( $content_dir, '/\\' ) : rtrim( WP_CONTENT_DIR, '/\\' );
		$dropin = $dir . '/advanced-cache.php';
		if ( file_exists( $dropin ) && WPST_Installer::is_own_dropin( (string) @file_get_contents( $dropin ) ) ) {
			wp_delete_file( $dropin );
		}
		$path = '' !== $htaccess_path ? $htaccess_path : ( $this->is_apache_like() ? $this->get_htaccess_path() : '' );
		if ( '' !== $path && is_file( $path ) && is_writable( $path ) ) {
			$current = (string) @file_get_contents( $path );
			if ( strpos( $current, '# BEGIN WP Super Toolkit Performance & Cache' ) !== false ) {
				@copy( $path, $path . '.wpst-backup' );
				$this->atomic_write( $path, self::replace_htaccess_block( $current, null ) );
			}
		}
		if ( function_exists( 'delete_option' ) ) {
			delete_option( 'wpst_htaccess_rules_hash' );
		}
		$this->purge_all( true );
	}

	/**
	 * Persist lightweight PHP config file read by `advanced-cache.php` before WordPress boots.
	 *
	 * @return bool
	 */
	public function write_config_file(): bool {
		$settings = $this->get_settings();
		$root     = $this->get_cache_root();
		if ( ! is_dir( $root ) ) {
			@mkdir( $root, 0755, true );
		}

		$split_lines = static function ( string $raw ): array {
			$lines = preg_split( '/\r\n|\r|\n/', $raw ) ?: array();
			return array_values( array_filter( array_map( 'trim', $lines ) ) );
		};

		$cfg = array(
			'page_cache'         => ! empty( $settings['page_cache'] ),
			'mobile_cache'       => ! empty( $settings['mobile_cache'] ),
			'cache_lifespan_hrs' => max( 0, (int) ( $settings['cache_lifespan_hrs'] ?? 10 ) ),
			'ignored_query_args' => $split_lines( (string) ( $settings['ignored_query_args'] ?? '' ) ),
			'excluded_urls'      => $split_lines( (string) ( $settings['excluded_urls'] ?? '' ) ),
			'excluded_cookies'   => $split_lines( (string) ( $settings['excluded_cookies'] ?? '' ) ),
		);

		$cfg['excluded_cookies'] = $this->get_bypass_cookies();
		// Headers the drop-in adds on a cache HIT (security headers; WordPress is not loaded then).
		$extra_headers        = apply_filters( 'wpst_cached_page_headers', array() );
		$cfg['extra_headers'] = is_array( $extra_headers ) ? $extra_headers : array();

		@file_put_contents( $root . '/.htaccess', $this->get_cache_dir_htaccess( $cfg['extra_headers'] ) );

		// Stored as data: the drop-in reads it with json_decode(), nothing is ever executed.
		$json = wp_json_encode( $cfg, JSON_PRETTY_PRINT );
		if ( ! is_string( $json ) ) {
			return false;
		}
		if ( file_exists( $root . '/' . self::LEGACY_CONFIG_FILE ) ) {
			wp_delete_file( $root . '/' . self::LEGACY_CONFIG_FILE );
		}
		return $this->atomic_write( $root . '/' . self::CONFIG_FILE, $json );
	}

	/**
	 * Determine whether the current request is eligible to be cached.
	 *
	 * @param string|null $request_uri Optional URI override.
	 * @return bool
	 */
	public function is_cacheable_request( ?string $request_uri = null ): bool {
		$settings = $this->get_settings();
		if ( empty( $settings['page_cache'] ) ) {
			return false;
		}
		if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			return false;
		}
		if ( function_exists( 'is_404' ) && is_404() ) {
			return false;
		}
		if ( function_exists( 'is_search' ) && is_search() ) {
			return false;
		}
		if ( 'GET' !== WPST_Request::method() ) {
			return false;
		}
		// Same cookies the drop-in bypasses on: never store a page rendered for a logged-in user,
		// a visitor who unlocked a password-protected post, a commenter, a cart/session holder or
		// any cookie excluded in the settings (it would be served to everybody afterwards).
		if ( null === $request_uri && WPST_Request::has_cookie_like( $this->get_bypass_cookies() ) ) {
			return false;
		}
		// Respect the de-facto standard opt-out used by WooCommerce, form & membership plugins.
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return false;
		}
		// Never cache password-protected content.
		if ( function_exists( 'post_password_required' ) && function_exists( 'is_singular' ) && is_singular() && post_password_required() ) {
			return false;
		}
		if ( ! $this->is_cacheable_response() ) {
			return false;
		}

		if ( null === $request_uri && ! WPST_Request::uri_is_plain() ) {
			return false;
		}
		$uri  = $request_uri ?? WPST_Request::uri();
		$path = (string) ( wp_parse_url( $uri, PHP_URL_PATH ) ?? '/' );
		if ( null === self::safe_cache_path( $path ) ) {
			return false;
		}

		$excluded = preg_split( '/\r\n|\r|\n/', (string) ( $settings['excluded_urls'] ?? '' ) ) ?: array();
		foreach ( $excluded as $pat ) {
			$pat = trim( $pat );
			if ( '' === $pat ) {
				continue;
			}
			$regex = '#^' . str_replace( '\*', '.*', preg_quote( $pat, '#' ) ) . '#i';
			if ( preg_match( $regex, $path ) ) {
				return false;
			}
		}

		$query_str = (string) ( wp_parse_url( $uri, PHP_URL_QUERY ) ?? '' );
		if ( '' !== $query_str ) {
			$params  = array();
			parse_str( $query_str, $params );
			$ignored = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['ignored_query_args'] ?? '' ) ) ?: array() ) );
			foreach ( $ignored as $ig ) {
				unset( $params[ $ig ] );
			}
			if ( ! empty( $params ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check the outgoing response: only cache `200 OK` HTML without a private/no-store directive.
	 *
	 * @param int|null           $status  Optional status override (testing).
	 * @param array<int, string> $headers Optional header list override (testing).
	 * @return bool
	 */
	public function is_cacheable_response( ?int $status = null, ?array $headers = null ): bool {
		if ( null === $status ) {
			$code   = function_exists( 'http_response_code' ) ? http_response_code() : false;
			$status = false === $code ? 200 : (int) $code;
		}
		if ( 200 !== $status ) {
			return false;
		}

		$headers = $headers ?? ( function_exists( 'headers_list' ) ? headers_list() : array() );
		foreach ( $headers as $h ) {
			$h = strtolower( (string) $h );
			if ( str_starts_with( $h, 'content-type:' ) && strpos( $h, 'text/html' ) === false ) {
				return false;
			}
			if ( str_starts_with( $h, 'cache-control:' ) && preg_match( '/no-store|private/', $h ) ) {
				return false;
			}
			if ( str_starts_with( $h, 'set-cookie:' ) && preg_match( '/^set-cookie:\s*(wordpress_logged_in_|wp-postpass_|woocommerce_|wp_woocommerce_session_)/', $h ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Compute static HTML cache file path for a given host & URI.
	 *
	 * @param string $uri    Request URI.
	 * @param string $host   Host header.
	 * @param bool   $https  HTTPS flag.
	 * @param bool   $mobile Mobile cache flag.
	 * @return string
	 */
	public function get_cache_file_path( string $uri = '/', string $host = '', bool $https = true, bool $mobile = false ): string {
		if ( '' === $host ) {
			$host = WPST_Request::host();
			if ( '' === $host ) {
				$host = (string) ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'localhost' );
			}
		}
		$host      = (string) preg_replace( '/[^a-z0-9.\-:]/', '', strtolower( $host ) );
		$path      = (string) ( wp_parse_url( $uri, PHP_URL_PATH ) ?? '/' );
		$safe_path = self::safe_cache_path( $path );
		if ( null === $safe_path || '' === $host ) {
			return '';
		}
		$suffix    = ( $https ? '-https' : '' ) . ( $mobile ? '-mobile' : '' );

		return $this->get_cache_root() . '/' . $host . $safe_path . '/index' . $suffix . '.html';
	}

	/**
	 * Store rendered HTML and pre-compressed `.html.gz` file atomically.
	 *
	 * @param string      $html   Full HTML document.
	 * @param string|null $uri    Optional URI override.
	 * @param string      $host   Optional host override.
	 * @param bool|null   $https  Optional HTTPS override.
	 * @return string|false Path to stored HTML cache file or false on failure.
	 */
	public function store( string $html, ?string $uri = null, string $host = '', ?bool $https = null ) {
		if ( '' === trim( $html ) || stripos( $html, '</html>' ) === false ) {
			return false;
		}

		// Only this site's own host name gets a cache folder: a forged Host header must not fill
		// the disk with copies nobody purges (the drop-in and .htaccess look up by Host too).
		if ( '' === $host && ! self::is_own_host( WPST_Request::host() ) ) {
			return false;
		}

		$settings = $this->get_settings();
		$uri      = $uri ?? WPST_Request::uri();
		$is_https = null !== $https
			? $https
			: ( WPST_Request::is_https() || str_starts_with( home_url(), 'https://' ) );

		$is_mobile = false;
		if ( ! empty( $settings['mobile_cache'] ) ) {
			$ua        = WPST_Request::user_agent();
			$is_mobile = (bool) preg_match( '#' . self::MOBILE_UA_REGEX . '#i', $ua );
		}

		$target = $this->get_cache_file_path( $uri, $host, $is_https, $is_mobile );
		if ( '' === $target ) {
			return false;
		}
		$dir    = dirname( $target );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
			return false;
		}

		$stamp  = "\n<!-- Cached by WP Super Toolkit at " . gmdate( 'Y-m-d H:i:s' ) . " UTC -->";
		$output = $html . $stamp;

		// Write compressed siblings first so the drop-in never pairs a fresh .html with a stale .gz/.br.
		if ( function_exists( 'gzencode' ) ) {
			$gz = gzencode( $output, 6 );
			if ( is_string( $gz ) ) {
				$this->atomic_write( $target . '.gz', $gz );
			}
		}
		if ( function_exists( 'brotli_compress' ) ) {
			$br = brotli_compress( $output, 9 );
			if ( is_string( $br ) ) {
				$this->atomic_write( $target . '.br', $br );
			}
		}

		if ( ! $this->atomic_write( $target, $output ) ) {
			return false;
		}

		return $target;
	}

	/**
	 * Cache sub-folder for a URL path ('' for the home page), or null when the path cannot be
	 * cached safely: every segment must be a plain URL path segment (RFC 3986 characters,
	 * percent-encoded otherwise), and '.' / '..' segments are refused, so a cache file can
	 * never be written or looked up outside the cache folder.
	 *
	 * @param string $path URL path.
	 * @return string|null
	 */
	public static function safe_cache_path( string $path ): ?string {
		$segments = array();
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			if ( '.' === $segment || '..' === $segment || ! preg_match( "/^[A-Za-z0-9\\-._~%!$&'()*+,;=:@]+$/", $segment ) ) {
				return null;
			}
			$segments[] = $segment;
		}
		return empty( $segments ) ? '' : '/' . implode( '/', $segments );
	}

	/**
	 * Whether a Host header names this site (home or site URL host; the port is ignored).
	 *
	 * @param string $host Host header.
	 * @return bool
	 */
	public static function is_own_host( string $host ): bool {
		$host = strtolower( trim( $host ) );
		if ( '' === $host ) {
			return true; // No Host header (CLI, preload): the path falls back to the home host.
		}
		$host = (string) preg_replace( '/:\d+$/', '', $host );
		$own  = array();
		foreach ( array( 'home_url', 'site_url' ) as $fn ) {
			if ( function_exists( $fn ) ) {
				$h = wp_parse_url( (string) $fn(), PHP_URL_HOST );
				if ( is_string( $h ) && '' !== $h ) {
					$own[] = strtolower( $h );
				}
			}
		}
		return empty( $own ) || in_array( $host, $own, true );
	}

	/**
	 * `post_updated`: purge the URL the post had before this save when that URL stops showing it
	 * (published post unpublished, made private or trashed, or its permalink changed). Without
	 * this the old static copy keeps being served, private content included, and the slug-change
	 * 301 of the Redirection module never runs.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after the update.
	 * @param WP_Post $before  Post before the update.
	 * @return void
	 */
	public function on_post_updated_purge_old_url( $post_id, $after = null, $before = null ): void {
		if ( ! is_object( $before ) || ! is_object( $after ) || 'publish' !== ( $before->post_status ?? '' ) || ! function_exists( 'get_permalink' ) ) {
			return;
		}
		$old = get_permalink( $before );
		if ( ! is_string( $old ) || '' === $old ) {
			return;
		}
		$new = 'publish' === ( $after->post_status ?? '' ) ? get_permalink( $after ) : '';
		if ( $old === $new ) {
			return;
		}
		$this->purge_tree( $old );
		$this->flush_upstream();
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_cache_purged_urls', array( $old ) );
		}
	}

	/**
	 * Redirect rule created or changed: drop the cached copy of its source URL (every cached
	 * page for a regex rule, since any of them may match).
	 *
	 * @param array<string, mixed> $item Saved rule.
	 * @return void
	 */
	public function on_redirect_saved( $item ): void {
		if ( ! is_array( $item ) ) {
			return;
		}
		if ( ! empty( $item['regex'] ) ) {
			if ( ! $this->redirect_purged_all ) {
				$this->redirect_purged_all = true;
				$this->purge_all();
			}
			return;
		}
		$url = trim( (string) ( $item['url'] ?? '' ) );
		if ( '' === $url || $this->redirect_purged_all ) {
			return;
		}
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '' );
		if ( '' === $path ) {
			return;
		}
		$this->purge_url( home_url( '/' . ltrim( $path, '/' ) ) );
		$this->schedule_upstream_flush();
	}

	/**
	 * WooCommerce stock / stock status hook: purge the product (the parent of a variation).
	 *
	 * @param mixed $product Product object or ID.
	 * @return void
	 */
	public function on_wc_product_changed( $product ): void {
		$id = 0;
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			$parent = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
			$id     = $parent > 0 ? $parent : (int) $product->get_id();
		} elseif ( is_numeric( $product ) ) {
			$id     = (int) $product;
			$parent = function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( $id ) : 0;
			$id     = $parent > 0 ? $parent : $id;
		}
		$this->on_wc_products_changed( array( $id ) );
	}

	/**
	 * Purge products (scheduled sales starting/ending, stock changes), once per product per request.
	 *
	 * @param mixed $ids Product IDs.
	 * @return void
	 */
	public function on_wc_products_changed( $ids ): void {
		foreach ( (array) $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || isset( $this->wc_purged[ $id ] ) ) {
				continue;
			}
			$this->wc_purged[ $id ] = true;
			$this->on_save_post_purge( $id );
		}
	}

	/**
	 * Send queued SiteGround / Cloudflare purges once, at the end of the request.
	 *
	 * @return void
	 */
	private function schedule_upstream_flush(): void {
		if ( $this->upstream_flush_scheduled ) {
			return;
		}
		$this->upstream_flush_scheduled = true;
		if ( function_exists( 'add_action' ) && function_exists( 'did_action' ) && ! did_action( 'shutdown' ) ) {
			add_action( 'shutdown', array( $this, 'flush_upstream' ) );
		} else {
			$this->flush_upstream();
		}
	}

	/**
	 * Write a file via temp file + rename so readers never see a partial file.
	 *
	 * @param string $target   Destination path.
	 * @param string $contents File contents.
	 * @return bool
	 */
	private function atomic_write( string $target, string $contents ): bool {
		// Unguessable temp name; it is renamed into place right away.
		$tmp = dirname( $target ) . '/.wpst-tmp-' . bin2hex( random_bytes( 12 ) );
		if ( false === @file_put_contents( $tmp, $contents ) ) {
			return false;
		}
		if ( ! @rename( $tmp, $target ) ) {
			$ok = @copy( $tmp, $target );
			wp_delete_file( $tmp );
			return $ok;
		}
		return true;
	}

	/**
	 * Purge cached files (all protocol/device/encoding variants) for a single URL.
	 *
	 * @param string $url Full or relative URL.
	 * @return void
	 */
	public function purge_url( string $url ): void {
		$host = (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'localhost' ) );
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' );
		$this->get_siteground()->queue_url( $url );
		$this->get_cloudflare()->queue_url( $url );

		foreach ( array( true, false ) as $https ) {
			foreach ( array( true, false ) as $mobile ) {
				$file = $this->get_cache_file_path( $path, $host, $https, $mobile );
				if ( '' === $file ) {
					continue;
				}
				foreach ( array( '', '.gz', '.br' ) as $ext ) {
					if ( file_exists( $file . $ext ) ) {
						wp_delete_file( $file . $ext );
					}
				}
			}
		}
	}

	/**
	 * Purge a URL and every cached page below it (pagination such as `/category/news/page/2/`).
	 *
	 * The site root is never purged recursively; use purge_all() for that.
	 *
	 * @param string $url Full or relative URL.
	 * @return int Deleted file count.
	 */
	public function purge_tree( string $url ): int {
		$host = (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'localhost' ) );
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' );
		if ( '' === trim( str_replace( '..', '', $path ), '/' ) ) {
			$this->purge_url( $url );
			return 0;
		}
		$this->get_siteground()->queue_tree( $url );
		$this->get_cloudflare()->queue_tree( $url );

		$file = $this->get_cache_file_path( $path, $host, true, false );
		if ( '' === $file ) {
			return 0;
		}
		$dir     = dirname( $file );
		$deleted = $this->delete_dir_files( $dir );
		if ( is_dir( $dir ) ) {
			@rmdir( $dir );
		}
		return $deleted;
	}

	/**
	 * Collect the URLs affected by a change to a post.
	 *
	 * `exact` URLs are purged individually; `tree` URLs are purged together with their pagination.
	 *
	 * @param int $post_id Post ID.
	 * @return array{exact: array<int, string>, tree: array<int, string>}
	 */
	public function get_post_purge_urls( int $post_id ): array {
		$exact = array( home_url( '/' ) );
		$tree  = array( home_url( '/page/' ) );

		if ( function_exists( 'get_permalink' ) ) {
			$permalink = get_permalink( $post_id );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				$exact[] = $permalink;
			}
		}

		$post      = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$post_type = is_object( $post ) && ! empty( $post->post_type ) ? (string) $post->post_type : 'post';

		// Blog page when a static front page is used.
		$blog_page = (int) get_option( 'page_for_posts', 0 );
		if ( $blog_page > 0 && function_exists( 'get_permalink' ) ) {
			$blog_url = get_permalink( $blog_page );
			if ( is_string( $blog_url ) && '' !== $blog_url ) {
				$tree[] = $blog_url;
			}
		}

		if ( function_exists( 'get_post_type_archive_link' ) ) {
			$archive = get_post_type_archive_link( $post_type );
			if ( is_string( $archive ) && '' !== $archive ) {
				$tree[] = $archive;
			}
		}

		if ( is_object( $post ) && ! empty( $post->post_author ) && function_exists( 'get_author_posts_url' ) ) {
			$author_url = get_author_posts_url( (int) $post->post_author );
			if ( is_string( $author_url ) && '' !== $author_url ) {
				$tree[] = $author_url;
			}
		}

		if ( function_exists( 'get_object_taxonomies' ) && function_exists( 'get_the_terms' ) && function_exists( 'get_term_link' ) ) {
			foreach ( (array) get_object_taxonomies( $post_type, 'objects' ) as $tax ) {
				if ( ! is_object( $tax ) || empty( $tax->public ) ) {
					continue;
				}
				$terms = get_the_terms( $post_id, (string) $tax->name );
				if ( ! is_array( $terms ) ) {
					continue;
				}
				foreach ( $terms as $term ) {
					$link = get_term_link( $term );
					if ( is_string( $link ) && '' !== $link ) {
						$tree[] = $link;
					}
				}
			}
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Extra URLs to purge with a post (the SEO module adds its sitemaps).
			 *
			 * @param array<int, string> $exact   URLs purged individually.
			 * @param int                $post_id Post ID.
			 */
			$exact = (array) apply_filters( 'wpst_post_purge_urls', $exact, $post_id );
			/**
			 * Extra URLs to purge with a post as a prefix (the URL and anything after it). The SEO
			 * module puts its sitemaps here: SiteGround did not drop sitemap copies on an exact flush.
			 *
			 * @param array<int, string> $tree    URLs purged with everything below / after them.
			 * @param int                $post_id Post ID.
			 */
			$tree = (array) apply_filters( 'wpst_post_purge_tree_urls', $tree, $post_id );
		}

		return array(
			'exact' => array_values( array_unique( array_map( 'strval', $exact ) ) ),
			'tree'  => array_values( array_unique( array_map( 'strval', $tree ) ) ),
		);
	}

	/**
	 * Smart purge when a post is created/updated/trashed/deleted.
	 *
	 * Purges the post, homepage (+ pagination), blog page, post type archive, author archive
	 * and all public term archives the post belongs to, then asks the preloader to re-warm them.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_save_post_purge( int $post_id ): void {
		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( is_object( $post ) ) {
			if ( isset( $post->post_status ) && 'auto-draft' === $post->post_status ) {
				return;
			}
			if ( ! empty( $post->post_type ) && function_exists( 'is_post_type_viewable' ) && ! is_post_type_viewable( (string) $post->post_type ) ) {
				return;
			}
		}

		$urls = $this->get_post_purge_urls( $post_id );
		foreach ( $urls['exact'] as $u ) {
			$this->purge_url( $u );
		}
		foreach ( $urls['tree'] as $u ) {
			$this->purge_tree( $u );
		}
		$this->clear_stats_cache();
		$this->flush_upstream();

		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_cache_purged_urls', array_merge( $urls['exact'], $urls['tree'] ) );
		}
	}

	/**
	 * Purge post cache when an approved comment is posted.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param int|string $approved   Approval status.
	 * @return void
	 */
	public function on_comment_purge( int $comment_id, $approved ): void {
		if ( 1 === (int) $approved ) {
			$this->on_comment_status_purge( $comment_id );
		}
	}

	/**
	 * Purge post cache when a comment is approved/unapproved/spammed/trashed.
	 *
	 * @param int|string $comment_id Comment ID.
	 * @return void
	 */
	public function on_comment_status_purge( $comment_id ): void {
		if ( ! function_exists( 'get_comment' ) ) {
			return;
		}
		$c = get_comment( (int) $comment_id );
		if ( $c && ! empty( $c->comment_post_ID ) ) {
			$this->purge_url( (string) get_permalink( (int) $c->comment_post_ID ) );
			$this->clear_stats_cache();
			$this->flush_upstream();
		}
	}

	/**
	 * Purge a term archive (with pagination) and the homepage when a term is edited or deleted.
	 *
	 * @param int|object $term     Term ID (or term object on some hooks).
	 * @param int        $tt_id    Term taxonomy ID.
	 * @param string     $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function on_term_purge( $term, $tt_id = 0, $taxonomy = '' ): void {
		$term_id = is_object( $term ) ? (int) ( $term->term_id ?? 0 ) : (int) $term;
		if ( $term_id > 0 && function_exists( 'get_term_link' ) ) {
			$link = get_term_link( $term_id, (string) $taxonomy );
			if ( is_string( $link ) && '' !== $link ) {
				$this->purge_tree( $link );
			}
		}
		$this->purge_url( home_url( '/' ) );
		$this->clear_stats_cache();
		$this->flush_upstream();
	}

	/**
	 * Purge all cached HTML pages and minified CSS/JS assets.
	 *
	 * @param bool $include_min Also clear minified CSS/JS cache.
	 * @return int Number of files deleted.
	 */
	public function purge_all( bool $include_min = false ): int {
		$deleted = $this->delete_dir_files( $this->get_cache_root(), array( self::CONFIG_FILE, self::LEGACY_CONFIG_FILE, '.htaccess' ) );
		if ( $include_min && defined( 'WP_CONTENT_DIR' ) ) {
			$deleted += $this->delete_dir_files( WP_CONTENT_DIR . '/cache/wpst-min' );
		}
		$this->clear_stats_cache();
		$this->get_siteground()->queue_all();
		$this->get_cloudflare()->queue_all();
		$this->flush_upstream();
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_cache_purged_all' );
		}
		return $deleted;
	}

	/**
	 * Most expired pages re-warmed per hourly run, so a huge cache does not flood the preloader.
	 */
	const EXPIRED_REWARM_MAX = 500;

	/**
	 * Purge only expired static HTML files based on cache lifespan setting.
	 *
	 * The URLs of the expired pages are passed to `wpst_cache_purged_urls`, so the preloader
	 * fetches them again (desktop and, when enabled, mobile) instead of leaving the next
	 * visitor with an uncached page.
	 *
	 * @return int Deleted file count.
	 */
	public function purge_expired(): int {
		$settings = $this->get_settings();
		$ttl      = max( 0, (int) ( $settings['cache_lifespan_hrs'] ?? 10 ) ) * 3600;
		if ( 0 === $ttl ) {
			return 0;
		}

		$root = $this->get_cache_root();
		if ( ! is_dir( $root ) ) {
			return 0;
		}

		$deleted = 0;
		$urls    = array();
		$now     = time();
		$iter    = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iter as $file ) {
			/** @var \SplFileInfo $file */
			if ( $file->isFile() && ! in_array( $file->getFilename(), array( self::CONFIG_FILE, self::LEGACY_CONFIG_FILE, '.htaccess' ), true ) ) {
				if ( ( $now - $file->getMTime() ) > $ttl ) {
					if ( ( wp_delete_file( $file->getPathname() ) || ! file_exists( $file->getPathname() ) ) ) {
						++$deleted;
						$url = $this->cache_file_to_url( $file->getPathname() );
						if ( null !== $url && count( $urls ) < self::EXPIRED_REWARM_MAX ) {
							$urls[ $url ] = true;
						}
					}
				}
			}
		}

		if ( $deleted > 0 ) {
			$this->clear_stats_cache();
		}
		if ( ! empty( $urls ) && function_exists( 'do_action' ) ) {
			do_action( 'wpst_cache_purged_urls', array_keys( $urls ) );
		}
		return $deleted;
	}

	/**
	 * Map a static cache file back to the page URL it was stored for.
	 *
	 * All variants of one page (http/https, desktop/mobile, .gz/.br) map to the same URL,
	 * built with the scheme of the home URL and the site's trailing-slash setting. Files of other hosts or that are not page
	 * copies give null.
	 *
	 * @param string $pathname Absolute cache file path.
	 * @return string|null
	 */
	public function cache_file_to_url( string $pathname ): ?string {
		$root = rtrim( str_replace( '\\', '/', $this->get_cache_root() ), '/' ) . '/';
		$path = str_replace( '\\', '/', $pathname );
		if ( ! str_starts_with( $path, $root ) ) {
			return null;
		}
		$rel = substr( $path, strlen( $root ) );
		if ( ! preg_match( '#^([a-z0-9.\-:]+)((?:/[^/]+)*)/index(?:-https)?(?:-mobile)?\.html(?:\.gz|\.br)?$#', $rel, $m ) ) {
			return null;
		}
		if ( ! self::is_own_host( $m[1] ) ) {
			return null;
		}
		$scheme = 'https';
		if ( function_exists( 'home_url' ) ) {
			$scheme = (string) ( wp_parse_url( home_url(), PHP_URL_SCHEME ) ?: 'https' );
		}
		$page = '' === $m[2] ? '/' : ( function_exists( 'user_trailingslashit' ) ? user_trailingslashit( $m[2] ) : $m[2] . '/' );
		return $scheme . '://' . $m[1] . $page;
	}

	/**
	 * Forget cached dashboard stats so the next read rescans the cache directory.
	 *
	 * @return void
	 */
	public function clear_stats_cache(): void {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::STATS_TRANSIENT );
		}
	}

	/**
	 * Collect static cache page count and total size in bytes.
	 *
	 * The directory scan is cached for 5 minutes (and reset on every purge) so large caches
	 * do not slow down the dashboard.
	 *
	 * @param bool $fresh Skip the cached result.
	 * @return array{files: int, bytes: int, advanced_cache_active: bool, wp_cache_defined: bool}
	 */
	public function get_cache_stats( bool $fresh = false ): array {
		$scan = ( ! $fresh && function_exists( 'get_transient' ) ) ? get_transient( self::STATS_TRANSIENT ) : false;

		if ( ! is_array( $scan ) ) {
			$root  = $this->get_cache_root();
			$files = 0;
			$bytes = 0;

			if ( is_dir( $root ) ) {
				$iter = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $iter as $f ) {
					/** @var \SplFileInfo $f */
					if ( $f->isFile() && str_ends_with( $f->getFilename(), '.html' ) ) {
						++$files;
					}
					if ( $f->isFile() && ! in_array( $f->getFilename(), array( self::CONFIG_FILE, self::LEGACY_CONFIG_FILE, '.htaccess' ), true ) ) {
						$bytes += $f->getSize();
					}
				}
			}

			$scan = array(
				'files' => $files,
				'bytes' => $bytes,
			);
			if ( function_exists( 'set_transient' ) ) {
				set_transient( self::STATS_TRANSIENT, $scan, 300 );
			}
		}

		$dropin_exists = defined( 'WP_CONTENT_DIR' )
			&& file_exists( WP_CONTENT_DIR . '/advanced-cache.php' )
			&& WPST_Installer::is_own_dropin( (string) @file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' ) );

		return array(
			'files'                 => (int) $scan['files'],
			'bytes'                 => (int) $scan['bytes'],
			'advanced_cache_active' => $dropin_exists,
			'wp_cache_defined'      => self::wp_cache_enabled(),
		);
	}

	/**
	 * Cookie name prefixes that always bypass the static cache.
	 *
	 * @return array<int, string>
	 */
	public function get_bypass_cookies(): array {
		$settings = $this->get_settings();
		$custom   = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['excluded_cookies'] ?? '' ) ) ?: array() ) );
		return array_values( array_unique( array_merge(
			self::ALWAYS_BYPASS_COOKIES,
			$custom
		) ) );
	}

	/**
	 * Convert the "excluded URLs" wildcard list into anchored regex fragments for server rules.
	 *
	 * @return array<int, string>
	 */
	private function get_excluded_url_regexes(): array {
		$settings = $this->get_settings();
		$out      = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $settings['excluded_urls'] ?? '' ) ) ?: array() as $pat ) {
			$pat = trim( $pat );
			if ( '' === $pat ) {
				continue;
			}
			// Keep only path-safe characters to avoid breaking the generated config.
			$pat   = (string) preg_replace( '#[^A-Za-z0-9/_.\-*]#', '', $pat );
			$out[] = '^' . str_replace( '\*', '.*', preg_quote( $pat, '#' ) );
		}
		return $out;
	}

	/**
	 * Regex alternation of bypass cookies, safe for server config files.
	 *
	 * @return string
	 */
	private function get_cookie_regex(): string {
		$parts = array();
		foreach ( $this->get_bypass_cookies() as $c ) {
			$c = (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $c );
			if ( '' !== $c ) {
				$parts[] = preg_quote( $c, '#' );
			}
		}
		return '(' . implode( '|', $parts ) . ')';
	}

	/**
	 * Contents of `wpst-cache/.htaccess`: lets Apache serve pre-compressed .gz/.br files correctly.
	 *
	 * @return string
	 */
	public function get_cache_dir_htaccess( array $extra_headers = array() ): string {
		// Apache only serves the HTTPS copies directly, so both header sets apply.
		$lines = array();
		foreach ( array( 'always', 'https' ) as $set ) {
			foreach ( (array) ( $extra_headers[ $set ] ?? array() ) as $h_name => $h_value ) {
				$h_name  = (string) preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $h_name );
				$h_value = str_replace( array( "\r", "\n", '\\', '"' ), array( '', '', '', '\\"' ), (string) $h_value );
				if ( '' !== $h_name ) {
					$lines[ strtolower( $h_name ) ] = 'Header set ' . $h_name . ' "' . $h_value . '"';
				}
			}
		}
		$security = empty( $lines ) ? '' : "\n# Security headers from the Security module (WordPress is not loaded on these hits).\n<IfModule mod_headers.c>\n" . implode( "\n", $lines ) . "\n</IfModule>";
		return $this->cache_dir_htaccess_base() . $security . "\n";
	}

	/**
	 * Fixed part of `wpst-cache/.htaccess`.
	 *
	 * @return string
	 */
	private function cache_dir_htaccess_base(): string {
		return <<<'APACHE'
# Auto-generated by WP Super Toolkit: serve pre-compressed static cache files.
<IfModule mod_mime.c>
RemoveType .gz .br
AddEncoding gzip .gz
AddEncoding br .br
<FilesMatch "\.html(\.gz|\.br)?$">
ForceType "text/html; charset=UTF-8"
</FilesMatch>
</IfModule>
<IfModule mod_setenvif.c>
# Already compressed: stop mod_deflate / mod_brotli from compressing twice.
SetEnvIfNoCase Request_URI "\.(gz|br)$" no-gzip no-brotli
</IfModule>
<IfModule mod_headers.c>
Header append Vary Accept-Encoding
Header set X-WPST-Cache "HIT-APACHE"
Header set Cache-Control "no-cache"
</IfModule>
<FilesMatch "^(config\.json|config\.php|\.wpst-tmp-.*)$">
<IfModule mod_authz_core.c>
Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
Order allow,deny
Deny from all
</IfModule>
</FilesMatch>
APACHE;
	}

	/**
	 * Generate Apache `.htaccess` static cache + compression + browser cache rules.
	 *
	 * Serves Brotli/Gzip pre-compressed files directly when the browser supports them,
	 * honours excluded URLs/cookies, and leaves mobile visitors to PHP when separate
	 * mobile cache is enabled.
	 *
	 * @return string
	 */
	public function get_apache_cache_rules(): string {
		$settings = $this->get_settings();
		$skip     = array(
			'RewriteCond %{REQUEST_METHOD} !^GET$',
			'RewriteCond %{QUERY_STRING} !^$',
			'RewriteCond %{HTTPS} !=on',
			'RewriteCond %{HTTP_COOKIE} ' . $this->get_cookie_regex() . ' [NC',
		);
		if ( ! empty( $settings['mobile_cache'] ) ) {
			$skip[] = 'RewriteCond %{HTTP_USER_AGENT} (' . str_replace( ' ', '\\ ', self::MOBILE_UA_REGEX ) . ') [NC';
		}
		foreach ( $this->get_excluded_url_regexes() as $re ) {
			$skip[] = 'RewriteCond %{REQUEST_URI} ' . $re . ' [NC';
		}

		$last = count( $skip ) - 1;
		foreach ( $skip as $i => $cond ) {
			$has_flags  = str_ends_with( $cond, ' [NC' );
			$base       = $has_flags ? substr( $cond, 0, -4 ) : $cond;
			$flags      = array();
			if ( $has_flags ) {
				$flags[] = 'NC';
			}
			if ( $i < $last ) {
				$flags[] = 'OR';
			}
			$skip[ $i ] = $base . ( $flags ? ' [' . implode( ',', $flags ) . ']' : '' );
		}
		$skip_block = implode( "\n", $skip );

		// Real cache folder on disk and its public URL path, from WP_CONTENT_DIR / content_url().
		$file = $this->get_cache_root() . '/%{HTTP_HOST}%{REQUEST_URI}/index-https.html';
		$url  = $this->cache_url_path() . '/%{HTTP_HOST}%{REQUEST_URI}/index-https.html';

		return <<<APACHE
# BEGIN WP Super Toolkit Performance & Cache
<IfModule mod_deflate.c>
<IfModule mod_filter.c>
AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml text/javascript application/javascript application/x-javascript application/json application/ld+json application/xml application/xhtml+xml application/rss+xml application/atom+xml application/vnd.ms-fontobject application/x-font-ttf font/ttf font/otf font/opentype image/svg+xml image/x-icon image/vnd.microsoft.icon
</IfModule>
<IfModule mod_headers.c>
Header append Vary Accept-Encoding
</IfModule>
</IfModule>

<IfModule mod_expires.c>
ExpiresActive On
ExpiresByType image/avif "access plus 1 year"
ExpiresByType image/webp "access plus 1 year"
ExpiresByType image/jpeg "access plus 1 year"
ExpiresByType image/png "access plus 1 year"
ExpiresByType image/gif "access plus 1 year"
ExpiresByType image/svg+xml "access plus 1 year"
ExpiresByType image/x-icon "access plus 1 year"
ExpiresByType text/css "access plus 1 month"
ExpiresByType application/javascript "access plus 1 month"
ExpiresByType text/javascript "access plus 1 month"
ExpiresByType font/woff2 "access plus 1 year"
ExpiresByType font/woff "access plus 1 year"
ExpiresByType font/ttf "access plus 1 year"
</IfModule>

<IfModule mod_rewrite.c>
RewriteEngine On
RewriteBase /
# Requests that must reach WordPress (non-GET, query string, HTTP, logged-in/cart cookies, excluded URLs, mobile when separate mobile cache is on).
{$skip_block}
RewriteRule .* - [E=WPST_SKIP:1]

# Brotli pre-compressed page.
RewriteCond %{ENV:WPST_SKIP} !=1
RewriteCond %{HTTP:Accept-Encoding} br
RewriteCond {$file}.br -f
RewriteRule .* {$url}.br [L]

# Gzip pre-compressed page.
RewriteCond %{ENV:WPST_SKIP} !=1
RewriteCond %{HTTP:Accept-Encoding} gzip
RewriteCond {$file}.gz -f
RewriteRule .* {$url}.gz [L]

# Uncompressed page.
RewriteCond %{ENV:WPST_SKIP} !=1
RewriteCond {$file} -f
RewriteRule .* {$url} [L]
</IfModule>
# END WP Super Toolkit Performance & Cache
APACHE;
	}

	/**
	 * URL path of the cache folder (e.g. `/wp-content/cache/wpst-cache`), for server rules.
	 *
	 * @return string
	 */
	public function cache_url_path(): string {
		return rtrim( (string) wp_parse_url( content_url( 'cache/wpst-cache' ), PHP_URL_PATH ), '/' );
	}

	/**
	 * Whether the site runs on Apache/LiteSpeed (i.e. honours `.htaccess`).
	 *
	 * @return bool
	 */
	public function is_apache_like(): bool {
		global $is_apache;
		if ( ! empty( $is_apache ) ) {
			return true;
		}
		$sw = strtolower( WPST_Request::server( 'SERVER_SOFTWARE' ) );
		return str_contains( $sw, 'apache' ) || str_contains( $sw, 'litespeed' );
	}

	/**
	 * Path of the site root `.htaccess`.
	 *
	 * @return string
	 */
	public function get_htaccess_path(): string {
		$root = function_exists( 'get_home_path' ) ? (string) get_home_path() : ABSPATH;
		return rtrim( $root, '/\\' ) . '/.htaccess';
	}

	/**
	 * Remove (and optionally insert) the plugin's marked block in `.htaccess` contents.
	 *
	 * The block is placed before `# BEGIN WordPress` so cached files are served before
	 * WordPress' catch-all rewrite, or at the top when that marker is missing.
	 *
	 * @param string      $contents Current file contents.
	 * @param string|null $block    Rules block (with BEGIN/END markers) or null to only remove.
	 * @return string
	 */
	public static function replace_htaccess_block( string $contents, ?string $block ): string {
		// Remove our block together with the blank lines we add after it, so add/remove round-trips exactly.
		$contents = (string) preg_replace( '/# BEGIN WP Super Toolkit Performance & Cache.*?# END WP Super Toolkit Performance & Cache[^\n]*\n*/s', '', $contents );
		if ( null === $block ) {
			return $contents;
		}
		$block = rtrim( $block ) . "\n\n";
		$pos   = strpos( $contents, '# BEGIN WordPress' );
		if ( false === $pos ) {
			return $block . $contents;
		}
		return substr( $contents, 0, $pos ) . $block . substr( $contents, $pos );
	}

	/**
	 * Write or remove the static cache rules in the site `.htaccess` automatically.
	 *
	 * Rules are written while page cache is on and removed when it is off. A backup of the
	 * previous file is kept as `.htaccess.wpst-backup`. Nothing is written on non-Apache servers.
	 *
	 * @param string $path  Optional `.htaccess` path (testing).
	 * @param bool   $force Skip the server-type check (testing).
	 * @return array{ok: bool, changed: bool, message: string}
	 */
	public function sync_htaccess( string $path = '', bool $force = false ): array {
		if ( ! $force && ! $this->is_apache_like() ) {
			return array(
				'ok'      => true,
				'changed' => false,
				'message' => __( '当前服务器不是 Apache/LiteSpeed，无需写入 .htaccess。', 'wp-super-toolkit' ),
			);
		}

		$path     = '' !== $path ? $path : $this->get_htaccess_path();
		$settings = $this->get_settings();
		$enabled  = ! empty( $settings['page_cache'] );
		$exists   = file_exists( $path );
		$current  = $exists ? (string) @file_get_contents( $path ) : '';
		$updated  = self::replace_htaccess_block( $current, $enabled ? $this->get_apache_cache_rules() : null );

		if ( $updated === $current || ( ! $exists && ! $enabled ) ) {
			return array(
				'ok'      => true,
				'changed' => false,
				'message' => __( '.htaccess 缓存规则已是最新。', 'wp-super-toolkit' ),
			);
		}

		$writable = $exists ? is_writable( $path ) : is_writable( dirname( $path ) );
		if ( ! $writable ) {
			return array(
				'ok'      => false,
				'changed' => false,
				'message' => __( '.htaccess 不可写，请手动复制页面下方的 Apache 规则到 .htaccess 的 # BEGIN WordPress 之前。', 'wp-super-toolkit' ),
			);
		}

		if ( $exists ) {
			@copy( $path, $path . '.wpst-backup' );
		}
		$ok = $this->atomic_write( $path, $updated );
		if ( $ok ) {
			@chmod( $path, 0644 );
		}

		return array(
			'ok'      => $ok,
			'changed' => $ok,
			'message' => $ok
				? ( $enabled ? __( '已自动写入 .htaccess 静态缓存规则。', 'wp-super-toolkit' ) : __( '已从 .htaccess 移除静态缓存规则。', 'wp-super-toolkit' ) )
				: __( '写入 .htaccess 失败，请手动复制 Apache 规则。', 'wp-super-toolkit' ),
		);
	}

	/**
	 * Keep `.htaccess` in sync after plugin updates or settings changes (cheap hash check).
	 *
	 * @return void
	 */
	public function maybe_sync_htaccess(): void {
		if ( ! $this->is_apache_like() ) {
			return;
		}
		$settings = $this->get_settings();
		$hash     = md5( ( ! empty( $settings['page_cache'] ) ? $this->get_apache_cache_rules() : 'off' ) );
		if ( get_option( 'wpst_htaccess_rules_hash' ) === $hash ) {
			return;
		}
		$res = $this->sync_htaccess();
		if ( $res['ok'] ) {
			update_option( 'wpst_htaccess_rules_hash', $hash, false );
		}
	}

	/**
	 * Generate Nginx static cache, compression & browser cache snippet.
	 *
	 * @return string
	 */
	public function get_nginx_cache_rules(): string {
		$cache_url_path = $this->cache_url_path();
		$cache_url_re   = preg_quote( $cache_url_path, '#' );
		$settings = $this->get_settings();
		$extra    = '';
		if ( ! empty( $settings['mobile_cache'] ) ) {
			$extra .= 'if ($http_user_agent ~* "(' . self::MOBILE_UA_REGEX . ')") { set $wpst_skip 1; }' . "\n";
		}
		foreach ( $this->get_excluded_url_regexes() as $re ) {
			$extra .= 'if ($uri ~* "' . $re . '") { set $wpst_skip 1; }' . "\n";
		}
		$cookie_re = $this->get_cookie_regex();

		return <<<NGINX
# WP Super Toolkit 静态页面快取、Gzip 压缩与静态资源加速 (置于 server {} 块中)
# 宝塔面板：网站设置 → 伪静态，用本段「整体替换」原有 WordPress 规则（不要追加，否则 location / 会重复）

# Gzip 实时压缩（未命中静态缓存的响应）
gzip on;
gzip_vary on;
gzip_proxied any;
gzip_comp_level 5;
gzip_min_length 256;
gzip_types text/plain text/css text/xml text/javascript application/javascript application/json application/ld+json application/xml application/xhtml+xml application/rss+xml application/atom+xml application/vnd.ms-fontobject font/ttf font/otf image/svg+xml image/x-icon;

# 直接发送预先压缩好的 .gz 缓存文件（ngx_http_gzip_static_module，多数发行版已内置）
gzip_static on;
# 若已安装 ngx_brotli 模块，可取消下一行注释以发送 .br 文件
# brotli_static on;

set \$wpst_skip 0;
if (\$request_method != GET) { set \$wpst_skip 1; }
if (\$query_string != "") { set \$wpst_skip 1; }
if (\$https != "on") { set \$wpst_skip 1; }
if (\$http_cookie ~* "{$cookie_re}") { set \$wpst_skip 1; }
{$extra}
set \$wpst_cache_file "/wpst-cache-bypass";
if (\$wpst_skip = 0) { set \$wpst_cache_file "{$cache_url_path}/\$http_host\$uri/index-https.html"; }

location / {
    try_files \$wpst_cache_file \$uri \$uri/ /index.php?\$args;
}

location ~ ^{$cache_url_re}/.*\.(php|json)$ {
    deny all;
}

location ~* \.(css|js|jpg|jpeg|png|gif|ico|svg|webp|avif|woff|woff2|ttf)$ {
    expires 365d;
    add_header Cache-Control "public, immutable";
    access_log off;
}
NGINX;
	}

	/**
	 * Recursively remove files inside a cache directory while keeping excluded filenames.
	 *
	 * @param string             $dir     Target directory.
	 * @param array<int, string> $exclude Filenames to keep.
	 * @return int
	 */
	private function delete_dir_files( string $dir, array $exclude = array() ): int {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$deleted = 0;
		$iter    = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iter as $item ) {
			/** @var \SplFileInfo $item */
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} elseif ( ! in_array( $item->getFilename(), $exclude, true ) ) {
				if ( ( wp_delete_file( $item->getPathname() ) || ! file_exists( $item->getPathname() ) ) ) {
					++$deleted;
				}
			}
		}
		return $deleted;
	}
}
