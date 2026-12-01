<?php
/**
 * Host Google Analytics (GA4) locally.
 *
 * Prints the GA4 tracking code in the header or footer, loading the script from this site
 * instead of www.googletagmanager.com. Two script types:
 *
 * - `gtag`    Google's full gtag.js for the tracking ID, downloaded into `uploads/wpst-analytics/`
 *             by a background WP-Cron job and refreshed daily. Until the first download succeeds
 *             (or when it keeps failing) the page uses Google's own URL, so tracking never stops.
 * - `minimal` A ~2 KB script shipped with the plugin that sends GA4 page_view / user_engagement
 *             hits only. No download needed; it never depends on Google being reachable at render time.
 *
 * Delay JS: the gtag.js tags follow the normal Delay JS rules (they run on first interaction or after
 * the fallback timeout; add `wpst-analytics` to the exclusions to load them right away). The inline
 * config works in either order relative to gtag.js because it only queues calls on `dataLayer`. The
 * minimal script is tiny and async, so it opts out of Delay JS to count visitors who never interact.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Local_Analytics {

	const OPTION      = 'wpst_local_analytics_state';
	const CRON_HOOK   = 'wpst_local_analytics_refresh';
	const DIR_NAME    = 'wpst-analytics';
	const REMOTE_BASE = 'https://www.googletagmanager.com/gtag/js?id=';
	const MAX_BYTES   = 2097152;
	// A failed download is retried at most this often (the page uses Google's URL meanwhile).
	const RETRY_AFTER = 3600;

	/**
	 * Page cache (purged when the first local copy appears).
	 *
	 * @var WPST_Page_Cache|null
	 */
	private ?WPST_Page_Cache $page_cache;

	/**
	 * Base dir / url override (tests).
	 *
	 * @var array{dir:string,url:string}|null
	 */
	private ?array $base_override;

	/**
	 * Settings override (tests).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $settings_override = null;

	/**
	 * Constructor.
	 *
	 * @param WPST_Page_Cache|null $page_cache Page cache.
	 * @param string               $base_dir   Optional storage dir override.
	 * @param string               $base_url   Optional storage URL override.
	 */
	public function __construct( ?WPST_Page_Cache $page_cache = null, string $base_dir = '', string $base_url = '' ) {
		$this->page_cache    = $page_cache;
		$this->base_override = ( '' !== $base_dir && '' !== $base_url ) ? array( 'dir' => rtrim( $base_dir, '/\\' ), 'url' => rtrim( $base_url, '/' ) ) : null;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::CRON_HOOK, array( $this, 'refresh' ) );
		$cfg = $this->config();
		if ( null === $cfg ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_tracking' ) );
		add_filter( 'script_loader_tag', array( $this, 'filter_script_tag' ), 10, 2 );
		if ( 'gtag' === $cfg['type'] ) {
			add_action( 'init', array( $this, 'ensure_schedule' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * Default values of the settings this feature owns (stored in wpst_performance_settings).
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'local_analytics'  => false,
			'ga_tracking_id'   => '',
			'ga_position'      => 'header',
			'ga_script_type'   => 'gtag',
			'ga_track_admins'  => false,
		);
	}

	/**
	 * Clean the feature's fields of a performance settings payload (other keys pass through).
	 *
	 * @param array<string, mixed> $data Raw settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $data ): array {
		if ( array_key_exists( 'ga_tracking_id', $data ) ) {
			$data['ga_tracking_id'] = self::normalize_id( (string) $data['ga_tracking_id'] ) ?? '';
		}
		if ( array_key_exists( 'ga_position', $data ) ) {
			$data['ga_position'] = 'footer' === $data['ga_position'] ? 'footer' : 'header';
		}
		if ( array_key_exists( 'ga_script_type', $data ) ) {
			$data['ga_script_type'] = 'minimal' === $data['ga_script_type'] ? 'minimal' : 'gtag';
		}
		foreach ( array( 'local_analytics', 'ga_track_admins' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$data[ $key ] = (bool) $data[ $key ];
			}
		}
		return $data;
	}

	/**
	 * Upper-cased GA4 measurement ID (G-XXXXXXXXXX), or null when it is not one.
	 *
	 * @param string $id Raw input.
	 * @return string|null
	 */
	public static function normalize_id( string $id ): ?string {
		$id = strtoupper( trim( $id ) );
		return preg_match( '/^G-[A-Z0-9]{4,20}$/', $id ) ? $id : null;
	}

	/**
	 * Use these settings instead of the stored option (tests).
	 *
	 * @param array<string, mixed>|null $settings Settings.
	 * @return void
	 */
	public function set_settings( ?array $settings ): void {
		$this->settings_override = $settings;
	}

	/**
	 * Active configuration, or null when the feature is off or has no valid ID.
	 *
	 * @return array{id:string,position:string,type:string,track_admins:bool}|null
	 */
	public function config(): ?array {
		$s = $this->settings_override;
		if ( null === $s ) {
			$s = get_option( 'wpst_performance_settings', array() );
			$s = is_array( $s ) ? $s : array();
		}
		$s  = array_merge( self::defaults(), $s );
		$id = self::normalize_id( (string) $s['ga_tracking_id'] );
		if ( empty( $s['local_analytics'] ) || null === $id ) {
			return null;
		}
		return array(
			'id'           => $id,
			'position'     => 'footer' === $s['ga_position'] ? 'footer' : 'header',
			'type'         => 'minimal' === $s['ga_script_type'] ? 'minimal' : 'gtag',
			'track_admins' => ! empty( $s['ga_track_admins'] ),
		);
	}

	/* ------------------------------------------------------------------
	 * Front end
	 * ------------------------------------------------------------------ */

	/**
	 * Enqueue the tracking script (header or footer, as configured) with the WordPress script API.
	 *
	 * @return void
	 */
	public function enqueue_tracking(): void {
		$parts = $this->tracking_parts();
		if ( null === $parts ) {
			return;
		}
		wp_enqueue_script( 'wpst-analytics', $parts['src'], array(), null, $parts['footer'] ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the URL already carries its own version.
		if ( '' !== $parts['inline'] ) {
			// "before": gtag()'s queue must exist first, and an "after" script would make WordPress drop async.
			wp_add_inline_script( 'wpst-analytics', $parts['inline'], 'before' );
		}
	}

	/**
	 * Add async and the data attributes to the enqueued tracking script tag.
	 *
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public function filter_script_tag( $tag, $handle ): string {
		$tag = (string) $tag;
		if ( 'wpst-analytics' !== $handle ) {
			return $tag;
		}
		$parts = $this->tracking_parts();
		if ( null === $parts ) {
			return $tag;
		}
		$extra = '';
		foreach ( $parts['attrs'] as $name => $value ) {
			if ( 'id' === $name || false !== stripos( $tag, ' ' . $name ) ) {
				continue;
			}
			$extra .= true === $value ? ' ' . $name : ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return (string) preg_replace( '#<script\b(?=[^>]*\bsrc=)#i', '<script' . $extra, $tag, 1 );
	}

	/**
	 * Tracking code for the current visitor as HTML, built with WordPress's script tag
	 * functions ('' when nothing should be loaded). The page itself gets it via enqueue_tracking().
	 *
	 * @return string
	 */
	public function tracking_code(): string {
		$parts = $this->tracking_parts();
		if ( null === $parts ) {
			return '';
		}
		$html = '';
		if ( '' !== $parts['inline'] ) {
			$html .= wp_get_inline_script_tag( $parts['inline'], array( 'id' => 'wpst-analytics-config' ) );
		}
		$src = $parts['src'];
		if ( 'minimal' === $parts['type'] ) {
			$src .= '?ver=' . rawurlencode( defined( 'WPST_VERSION' ) ? WPST_VERSION : '1' );
		}
		$attrs = array_merge( array( 'id' => 'wpst-analytics' ), array_diff_key( $parts['attrs'], array( 'id' => 1 ) ) );
		$attrs = array_merge( array_slice( $attrs, 0, 1, true ), array( 'src' => $src ), array_slice( $attrs, 1, null, true ) );
		return $html . wp_get_script_tag( $attrs );
	}

	/**
	 * What to load for the current visitor, or null when nothing should be loaded.
	 *
	 * @return array{type: string, src: string, attrs: array<string, string|bool>, inline: string, footer: bool}|null
	 */
	public function tracking_parts(): ?array {
		$cfg = $this->config();
		if ( null === $cfg ) {
			return null;
		}
		if ( ! $cfg['track_admins'] && function_exists( 'is_user_logged_in' ) && is_user_logged_in() && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
			return null;
		}
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return null;
		}
		$id     = $cfg['id'];
		$footer = 'footer' === $cfg['position'];

		if ( 'minimal' === $cfg['type'] ) {
			// Tiny and async: kept out of Delay JS so visitors who leave without interacting are counted.
			return array(
				'type'   => 'minimal',
				'src'    => $this->minimal_base_url(),
				'attrs'  => array(
					'id'                 => 'wpst-analytics',
					'data-wpst-no-delay' => '1',
					'async'              => true,
					'data-ga-id'         => $id,
				),
				'inline' => '',
				'footer' => $footer,
			);
		}

		$src = $this->local_script_url( $id );
		if ( null === $src ) {
			$src = self::REMOTE_BASE . rawurlencode( $id );
			$this->maybe_schedule_download();
		}
		return array(
			'type'   => 'gtag',
			'src'    => $src,
			'attrs'  => array(
				'id'    => 'wpst-analytics',
				'async' => true,
			),
			'inline' => 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag("js",new Date());gtag("config",' . wp_json_encode( $id ) . ');',
			'footer' => $footer,
		);
	}

	/**
	 * URL of the bundled minimal GA4 script, without a version query.
	 *
	 * @return string
	 */
	public function minimal_base_url(): string {
		$base = defined( 'WPST_PLUGIN_URL' ) ? WPST_PLUGIN_URL : '';
		return $base . 'includes/modules/performance/assets/wpst-ga4-minimal.min.js';
	}

	/**
	 * URL of the bundled minimal GA4 script.
	 *
	 * @return string
	 */
	public function minimal_url(): string {
		$base = defined( 'WPST_PLUGIN_URL' ) ? WPST_PLUGIN_URL : '';
		$ver  = defined( 'WPST_VERSION' ) ? WPST_VERSION : '1';
		return $base . 'includes/modules/performance/assets/wpst-ga4-minimal.min.js?ver=' . rawurlencode( $ver );
	}

	/**
	 * Local gtag.js URL for an ID, or null when no copy has been downloaded yet.
	 *
	 * @param string $id Measurement ID.
	 * @return string|null
	 */
	public function local_script_url( string $id ): ?string {
		$file = $this->local_script_path( $id );
		if ( ! is_file( $file ) || filesize( $file ) <= 0 ) {
			return null;
		}
		return $this->base_url() . '/' . basename( $file ) . '?id=' . rawurlencode( $id ) . '&ver=' . (int) @filemtime( $file );
	}

	/**
	 * Path of the local gtag.js copy for an ID (`.min.js` so Minify JS leaves it alone).
	 *
	 * @param string $id Measurement ID.
	 * @return string
	 */
	public function local_script_path( string $id ): string {
		return $this->base_dir() . '/gtag-' . strtolower( (string) preg_replace( '/[^A-Za-z0-9]/', '', $id ) ) . '.min.js';
	}

	/* ------------------------------------------------------------------
	 * Download & refresh
	 * ------------------------------------------------------------------ */

	/**
	 * Stored state.
	 *
	 * @return array{id:string,last_ok:int,last_try:int,error:string,bytes:int}
	 */
	public function get_state(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'id'       => (string) ( $s['id'] ?? '' ),
			'last_ok'  => (int) ( $s['last_ok'] ?? 0 ),
			'last_try' => (int) ( $s['last_try'] ?? 0 ),
			'error'    => (string) ( $s['error'] ?? '' ),
			'bytes'    => (int) ( $s['bytes'] ?? 0 ),
		);
	}

	/**
	 * Keep a daily refresh scheduled while the gtag.js type is active.
	 *
	 * @return void
	 */
	public function ensure_schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_event( time() + 60, 'daily', self::CRON_HOOK );
	}

	/**
	 * Settings changed: (un)schedule the refresh and fetch the new ID's script soon.
	 *
	 * @return void
	 */
	public function sync_schedule(): void {
		if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
			return;
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		$cfg = $this->config();
		if ( null === $cfg || 'gtag' !== $cfg['type'] ) {
			return;
		}
		// The daily refresh starts right away, so the first local copy arrives within seconds.
		wp_schedule_event( time() + 5, 'daily', self::CRON_HOOK );
	}

	/**
	 * Page rendered with Google's URL: make sure a download is on the way (throttled after failures).
	 *
	 * @return void
	 */
	private function maybe_schedule_download(): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		$state = $this->get_state();
		if ( $state['last_try'] > 0 && time() - $state['last_try'] < self::RETRY_AFTER ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::CRON_HOOK ) && wp_next_scheduled( self::CRON_HOOK ) <= time() + self::RETRY_AFTER ) {
			return;
		}
		wp_schedule_single_event( time() + 5, self::CRON_HOOK );
	}

	/**
	 * Download (or re-download) gtag.js for the configured ID. Runs from WP-Cron and the admin button.
	 * A failure keeps the previous local copy if there is one; otherwise pages stay on Google's URL.
	 *
	 * @return array{ok:bool,message:string,bytes:int}
	 */
	public function refresh(): array {
		$cfg = $this->config();
		if ( null === $cfg ) {
			return array( 'ok' => false, 'message' => 'Google Analytics 未启用或跟踪 ID 无效', 'bytes' => 0 );
		}
		if ( 'gtag' !== $cfg['type'] ) {
			return array( 'ok' => true, 'message' => '轻量脚本随插件提供，无需下载', 'bytes' => 0 );
		}
		$id    = $cfg['id'];
		$path  = $this->local_script_path( $id );
		$had   = is_file( $path );
		$state = $this->get_state();
		$now   = time();

		$state['id']       = $id;
		$state['last_try'] = $now;
		$err               = '';
		$body              = $this->fetch( self::REMOTE_BASE . rawurlencode( $id ) );
		if ( is_array( $body ) ) {
			$err = $body[0];
		} elseif ( ! self::looks_like_gtag( $body ) ) {
			$err = '下载内容不是有效的 gtag.js';
		} elseif ( ! $this->ensure_dir() ) {
			$err = '无法创建目录 ' . $this->base_dir();
		} elseif ( ! $this->write_atomic( $path, $body ) ) {
			$err = '无法写入 ' . $path;
		}

		if ( '' !== $err ) {
			$state['error'] = $err;
			update_option( self::OPTION, $state, false );
			return array( 'ok' => false, 'message' => $err, 'bytes' => $had ? (int) filesize( $path ) : 0 );
		}

		$state['error']   = '';
		$state['last_ok'] = $now;
		$state['bytes']   = strlen( $body );
		update_option( self::OPTION, $state, false );
		$this->remove_other_ids( $id );

		// Cached pages still point at Google: regenerate them once a local copy exists.
		if ( ! $had && null !== $this->page_cache ) {
			$this->page_cache->purge_all( false );
		}
		return array( 'ok' => true, 'message' => '', 'bytes' => strlen( $body ) );
	}

	/**
	 * Sanity check on a downloaded gtag.js body.
	 *
	 * @param string $body Response body.
	 * @return bool
	 */
	public static function looks_like_gtag( string $body ): bool {
		if ( strlen( $body ) < 1024 ) {
			return false;
		}
		$head = ltrim( substr( $body, 0, 512 ) );
		if ( '' === $head || '<' === $head[0] ) {
			return false;
		}
		return str_contains( $body, 'dataLayer' ) || str_contains( $body, 'gtag' );
	}

	/**
	 * Remove copies downloaded for other (old) IDs.
	 *
	 * @param string $keep_id Current ID.
	 * @return void
	 */
	private function remove_other_ids( string $keep_id ): void {
		$keep = $this->local_script_path( $keep_id );
		foreach ( glob( $this->base_dir() . '/gtag-*.js' ) ?: array() as $f ) {
			if ( $f !== $keep ) {
				wp_delete_file( $f );
			}
		}
	}

	/**
	 * Delete every local copy and the state; pages use Google's URL until the next download.
	 *
	 * @return int Files deleted.
	 */
	public function clear(): int {
		$n = 0;
		foreach ( glob( $this->base_dir() . '/gtag-*' ) ?: array() as $f ) {
			if ( is_file( $f ) && ( wp_delete_file( $f ) || ! file_exists( $f ) ) ) {
				++$n;
			}
		}
		delete_option( self::OPTION );
		if ( null !== $this->page_cache ) {
			$this->page_cache->purge_all( false );
		}
		return $n;
	}

	/**
	 * Summary for the settings page.
	 *
	 * @return array{local:bool,bytes:int,mtime:int,last_try:int,error:string,dir:string}
	 */
	public function get_stats(): array {
		$cfg   = $this->config();
		$state = $this->get_state();
		$file  = null !== $cfg ? $this->local_script_path( $cfg['id'] ) : '';
		$local = '' !== $file && is_file( $file );
		return array(
			'local'    => $local,
			'bytes'    => $local ? (int) filesize( $file ) : 0,
			'mtime'    => $local ? (int) filemtime( $file ) : 0,
			'last_try' => $state['last_try'],
			'error'    => $state['error'],
			'dir'      => $this->base_dir(),
		);
	}

	/**
	 * GET a URL.
	 *
	 * @param string $url URL.
	 * @return string|array{0:string} Body, or a one-element array holding the error.
	 */
	private function fetch( string $url ) {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return array( 'HTTP API unavailable' );
		}
		$resp = wp_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BYTES,
			)
		);
		if ( is_wp_error( $resp ) ) {
			return array( $resp->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 200 !== $code ) {
			return array( 'HTTP ' . $code );
		}
		return (string) wp_remote_retrieve_body( $resp );
	}

	/**
	 * Write via temp file + rename so a half-written file is never served.
	 *
	 * @param string $path    Target.
	 * @param string $content Content.
	 * @return bool
	 */
	private function write_atomic( string $path, string $content ): bool {
		$tmp = $path . '.' . uniqid( '', true ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $content ) ) {
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	/**
	 * Create the storage folder with caching headers.
	 *
	 * @return bool
	 */
	private function ensure_dir(): bool {
		$base = $this->base_dir();
		if ( ! is_dir( $base ) && ! @mkdir( $base, 0755, true ) && ! is_dir( $base ) ) {
			return false;
		}
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			// The URL carries ?ver=<mtime>, so a refreshed copy gets a new URL and long caching is safe.
			@file_put_contents(
				$base . '/.htaccess',
				"# WP Super Toolkit: self-hosted Google Analytics\n<IfModule mod_headers.c>\n\t<FilesMatch \"\\.js$\">\n\t\tHeader set Cache-Control \"public, max-age=31536000\"\n\t</FilesMatch>\n</IfModule>\n<IfModule mod_mime.c>\n\tAddType text/javascript .js\n</IfModule>\n"
			);
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			@file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return true;
	}

	/**
	 * Storage directory.
	 *
	 * @return string
	 */
	public function base_dir(): string {
		if ( null !== $this->base_override ) {
			return $this->base_override['dir'];
		}
		$up   = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
		$base = ! empty( $up['basedir'] ) ? (string) $up['basedir'] : WP_CONTENT_DIR . '/uploads';
		return rtrim( $base, '/\\' ) . '/' . self::DIR_NAME;
	}

	/**
	 * Storage URL (scheme follows the current request to avoid mixed content).
	 *
	 * @return string
	 */
	public function base_url(): string {
		if ( null !== $this->base_override ) {
			return $this->base_override['url'];
		}
		$up  = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
		$url = ! empty( $up['baseurl'] ) ? (string) $up['baseurl'] : content_url( 'uploads' );
		if ( function_exists( 'set_url_scheme' ) ) {
			$url = set_url_scheme( $url );
		}
		return rtrim( $url, '/' ) . '/' . self::DIR_NAME;
	}
}
