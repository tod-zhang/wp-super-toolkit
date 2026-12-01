<?php
/**
 * Basic security hardening: login attempt limiting, WordPress version hiding,
 * generic login errors, user-enumeration blocking, XML-RPC switch, security
 * headers (also applied to static cache hits) and admin login notifications.
 *
 * Every option that could affect real visitors or break site features ships
 * OFF by default; only the zero-risk items are on.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Security {

	public const OPTION     = 'wpst_security_settings';
	public const LOG_OPTION = 'wpst_security_login_log';

	/**
	 * Hard cap on tracked IPs so a distributed attack cannot bloat the option.
	 */
	public const MAX_TRACKED_IPS = 2000;

	/**
	 * Default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			// On by default: no effect on visitors.
			'hide_wp_version'        => true,
			'generic_login_errors'   => true,
			'header_nosniff'         => true,
			'header_referrer_policy' => true,
			// Off by default: may affect users or site features.
			'login_limit'            => false,
			'login_limit_attempts'   => 10,
			'login_limit_window'     => 30, // Minutes.
			'login_lockout_minutes'  => 30,
			'login_limit_whitelist'  => '',
			'ip_source'              => 'remote_addr', // remote_addr, cf, xff, x_real_ip.
			'block_user_enum'        => false,
			'disable_xmlrpc'         => false,
			'header_frame_options'   => false,
			'hsts'                   => false,
			'hsts_max_age_days'      => 365,
			'hsts_subdomains'        => false,
			'login_notify'           => false,
		);
	}

	/**
	 * Merged settings.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Register hooks for the enabled features.
	 *
	 * @return void
	 */
	public function init(): void {
		$s = $this->get_settings();

		// XML-RPC must be stopped before WordPress spends time loading the server.
		if ( ! empty( $s['disable_xmlrpc'] ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'xmlrpc_methods', array( $this, 'filter_xmlrpc_methods' ) );
			add_filter( 'wp_headers', array( $this, 'remove_pingback_header' ) );
			add_action( 'init', array( $this, 'remove_rsd_link' ) );
			if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
				$this->deny_xmlrpc();
			}
		}

		if ( ! empty( $s['hide_wp_version'] ) ) {
			add_action( 'init', array( $this, 'remove_generator' ) );
			add_filter( 'the_generator', '__return_empty_string' );
			add_filter( 'style_loader_src', array( $this, 'strip_core_version_arg' ), 9999 );
			add_filter( 'script_loader_src', array( $this, 'strip_core_version_arg' ), 9999 );
		}

		if ( ! empty( $s['generic_login_errors'] ) ) {
			add_filter( 'authenticate', array( $this, 'filter_generic_login_error' ), 98 );
		}

		if ( ! empty( $s['login_limit'] ) ) {
			add_filter( 'authenticate', array( $this, 'filter_block_locked_ip' ), 99 );
			add_action( 'wp_login_failed', array( $this, 'record_failed_login' ) );
			add_action( 'wp_login', array( $this, 'clear_failures_on_success' ) );
		}

		if ( ! empty( $s['block_user_enum'] ) ) {
			// Before redirect_canonical (priority 10) turns ?author=1 into /author/<login>/.
			add_action( 'template_redirect', array( $this, 'block_author_query' ), 1 );
			add_filter( 'rest_pre_dispatch', array( $this, 'block_rest_users' ), 10, 3 );
			add_filter( 'wp_sitemaps_add_provider', array( $this, 'remove_users_sitemap' ), 10, 2 );
			add_filter( 'oembed_response_data', array( $this, 'strip_oembed_author' ) );
		}

		if ( ! empty( $s['login_notify'] ) ) {
			add_action( 'wp_login', array( $this, 'maybe_notify_new_ip' ), 20, 2 );
		}

		add_action( 'send_headers', array( $this, 'send_security_headers' ) );
		add_action( 'login_init', array( $this, 'send_security_headers' ) );
		add_filter( 'wpst_cached_page_headers', array( $this, 'filter_cached_page_headers' ) );
	}

	// ---------------------------------------------------------------------
	// Language helper (login-facing messages follow the site language).
	// ---------------------------------------------------------------------

	/**
	 * Pick the Chinese or English variant of a visitor-facing string.
	 *
	 * @param string $zh Chinese text.
	 * @param string $en English text.
	 * @return string
	 */
	private function t( string $zh, string $en ): string {
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'zh_CN';
		return 0 === strpos( $locale, 'zh' ) ? $zh : $en;
	}

	// ---------------------------------------------------------------------
	// Hide WordPress version.
	// ---------------------------------------------------------------------

	/**
	 * Remove the <meta name="generator"> tag.
	 *
	 * @return void
	 */
	public function remove_generator(): void {
		remove_action( 'wp_head', 'wp_generator' );
	}

	/**
	 * Strip `ver=` from asset URLs only when it equals the WordPress core version,
	 * so plugin/theme cache-busting versions keep working.
	 *
	 * @param mixed $src Asset URL.
	 * @return mixed
	 */
	public function strip_core_version_arg( $src ) {
		if ( ! is_string( $src ) || false === strpos( $src, 'ver=' ) ) {
			return $src;
		}
		$wp_version = $this->core_version();
		if ( '' === $wp_version ) {
			return $src;
		}
		$query = (string) wp_parse_url( $src, PHP_URL_QUERY );
		parse_str( $query, $args );
		if ( isset( $args['ver'] ) && (string) $args['ver'] === $wp_version ) {
			if ( function_exists( 'remove_query_arg' ) ) {
				return remove_query_arg( 'ver', $src );
			}
			$out = (string) preg_replace( '/([?&])ver=[^&#]*&?/', '$1', $src );
			return rtrim( $out, '?&' );
		}
		return $src;
	}

	/**
	 * WordPress core version string.
	 *
	 * @return string
	 */
	private function core_version(): string {
		global $wp_version;
		return isset( $wp_version ) ? (string) $wp_version : '';
	}

	// ---------------------------------------------------------------------
	// Generic login errors.
	// ---------------------------------------------------------------------

	/**
	 * Replace "unknown username" / "wrong password" with one message that does not
	 * reveal whether the account exists.
	 *
	 * @param mixed $user WP_User, WP_Error or null.
	 * @return mixed
	 */
	public function filter_generic_login_error( $user ) {
		if ( ! is_wp_error( $user ) ) {
			return $user;
		}
		$revealing = array( 'invalid_username', 'invalid_email', 'incorrect_password' );
		$codes     = method_exists( $user, 'get_error_codes' ) ? $user->get_error_codes() : array( $user->get_error_code() );
		if ( array() === array_intersect( $codes, $revealing ) ) {
			return $user;
		}
		return new WP_Error(
			'wpst_invalid_credentials',
			$this->t( '<strong>错误：</strong>用户名或密码不正确。', '<strong>Error:</strong> The username or password is incorrect.' )
		);
	}

	// ---------------------------------------------------------------------
	// Login attempt limiting.
	// ---------------------------------------------------------------------

	/**
	 * Visitor IP according to the configured source (REMOTE_ADDR unless the site
	 * sits behind a proxy/CDN that the admin explicitly trusts).
	 *
	 * @return string
	 */
	public function get_client_ip(): string {
		$s = $this->get_settings();
		return self::client_ip_for_source( (string) ( $s['ip_source'] ?? 'remote_addr' ) );
	}

	/**
	 * Visitor IP for an IP source (`remote_addr`, `cf`, `xff`, `x_real_ip`), falling back
	 * to REMOTE_ADDR when the header is missing or invalid.
	 *
	 * @param string $source IP source.
	 * @return string
	 */
	public static function client_ip_for_source( string $source ): string {
		$ip     = '';
		$remote = WPST_Request::ip( 'REMOTE_ADDR' );
		if ( 'cf' === $source ) {
			// Only Cloudflare (or a proxy on the host's own network in front of PHP) may set this;
			// anyone reaching the origin directly could otherwise pick any IP per request.
			if ( self::is_cloudflare_ip( $remote ) || self::is_internal_ip( $remote ) || self::trust_proxy_header( $source, $remote ) ) {
				$ip = WPST_Request::ip( 'HTTP_CF_CONNECTING_IP' );
			}
		} elseif ( 'xff' === $source ) {
			// The left end of X-Forwarded-For is whatever the client sent. Proxies append, so walk
			// the chain (ending with REMOTE_ADDR) from the right and stop at the first address that
			// is not a proxy (internal, Cloudflare, or trusted via the filter for REMOTE_ADDR).
			$chain = array_map( 'trim', explode( ',', WPST_Request::server( 'HTTP_X_FORWARDED_FOR' ) ) );
			$chain[] = $remote;
			foreach ( array_reverse( $chain ) as $i => $hop ) {
				if ( false === filter_var( $hop, FILTER_VALIDATE_IP ) ) {
					break;
				}
				$ip       = $hop;
				$is_proxy = self::is_internal_ip( $hop ) || self::is_cloudflare_ip( $hop ) || ( 0 === $i && self::trust_proxy_header( $source, $hop ) );
				if ( ! $is_proxy ) {
					break;
				}
			}
		} elseif ( 'x_real_ip' === $source ) {
			// Set by a reverse proxy in front of PHP; ignored when the request did not come through one.
			if ( self::is_internal_ip( $remote ) || self::is_cloudflare_ip( $remote ) || self::trust_proxy_header( $source, $remote ) ) {
				$ip = WPST_Request::ip( 'HTTP_X_REAL_IP' );
			}
		}
		$ip = trim( $ip );
		if ( '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ip = $remote;
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Cloudflare edge ranges (https://www.cloudflare.com/ips/).
	 */
	public const CLOUDFLARE_RANGES = "173.245.48.0/20\n103.21.244.0/22\n103.22.200.0/22\n103.31.4.0/22\n141.101.64.0/18\n108.162.192.0/18\n190.93.240.0/20\n188.114.96.0/20\n197.234.240.0/22\n198.41.128.0/17\n162.158.0.0/15\n104.16.0.0/13\n104.24.0.0/14\n172.64.0.0/13\n131.0.72.0/22\n2400:cb00::/32\n2606:4700::/32\n2803:f800::/32\n2405:b500::/32\n2405:8100::/32\n2a06:98c0::/29\n2c0f:f248::/32";

	/**
	 * Whether an IP belongs to Cloudflare.
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	public static function is_cloudflare_ip( string $ip ): bool {
		return '' !== $ip && self::ip_in_list( $ip, self::CLOUDFLARE_RANGES );
	}

	/**
	 * Whether an IP is loopback or private (a proxy on the host's own network).
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	public static function is_internal_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Filter for hosts whose proxy has a public, non-Cloudflare address.
	 *
	 * @param string $source Configured source.
	 * @param string $remote REMOTE_ADDR.
	 * @return bool
	 */
	private static function trust_proxy_header( string $source, string $remote ): bool {
		return function_exists( 'apply_filters' ) && (bool) apply_filters( 'wpst_trust_proxy_ip_header', false, $source, $remote );
	}

	/**
	 * Whether the current request came through Cloudflare (it carries `CF-Connecting-IP`)
	 * while the saved IP source is still REMOTE_ADDR. Login limiting and comment rate
	 * limiting would then see Cloudflare's edge IPs instead of the visitors'.
	 *
	 * @param string $source Saved IP source.
	 * @return bool
	 */
	public static function cloudflare_source_mismatch( string $source ): bool {
		return 'remote_addr' === $source && '' !== WPST_Request::server( 'HTTP_CF_CONNECTING_IP' );
	}

	/**
	 * Whether an IP matches a whitelist (one IP or CIDR per line; IPv4 and IPv6).
	 *
	 * @param string $ip   IP address.
	 * @param string $list Newline / comma separated list.
	 * @return bool
	 */
	public static function ip_in_list( string $ip, string $list ): bool {
		$bin = @inet_pton( $ip );
		if ( false === $bin ) {
			return false;
		}
		$entries = preg_split( '/[\s,]+/', $list ) ?: array();
		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( false === strpos( $entry, '/' ) ) {
				$e = @inet_pton( $entry );
				if ( false !== $e && $e === $bin ) {
					return true;
				}
				continue;
			}
			list( $net, $bits ) = explode( '/', $entry, 2 );
			$net_bin = @inet_pton( trim( $net ) );
			if ( false === $net_bin || strlen( $net_bin ) !== strlen( $bin ) || ! ctype_digit( trim( $bits ) ) ) {
				continue;
			}
			$bits = (int) $bits;
			if ( $bits < 0 || $bits > strlen( $bin ) * 8 ) {
				continue;
			}
			$full = intdiv( $bits, 8 );
			$rem  = $bits % 8;
			if ( substr( $bin, 0, $full ) !== substr( $net_bin, 0, $full ) ) {
				continue;
			}
			if ( 0 === $rem ) {
				return true;
			}
			$mask = ( 0xFF << ( 8 - $rem ) ) & 0xFF;
			if ( ( ord( $bin[ $full ] ) & $mask ) === ( ord( $net_bin[ $full ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Load the failure/lockout log, dropping expired entries.
	 *
	 * @param int|null $now Current timestamp (testing).
	 * @return array{fails: array<string, array<int, int>>, locks: array<string, int>}
	 */
	public function get_log( ?int $now = null ): array {
		$now    = $now ?? time();
		$s      = $this->get_settings();
		$window = max( 1, (int) $s['login_limit_window'] ) * 60;
		$raw    = get_option( self::LOG_OPTION, array() );
		$fails  = is_array( $raw['fails'] ?? null ) ? $raw['fails'] : array();
		$locks  = is_array( $raw['locks'] ?? null ) ? $raw['locks'] : array();

		foreach ( $fails as $ip => $times ) {
			$times = array_values( array_filter( (array) $times, static fn( $t ) => (int) $t > $now - $window ) );
			if ( empty( $times ) ) {
				unset( $fails[ $ip ] );
			} else {
				$fails[ $ip ] = array_map( 'intval', $times );
			}
		}
		foreach ( $locks as $ip => $until ) {
			if ( (int) $until <= $now ) {
				unset( $locks[ $ip ] );
			}
		}
		return array( 'fails' => $fails, 'locks' => $locks );
	}

	/**
	 * Persist the log (not autoloaded).
	 *
	 * @param array $log Log array.
	 * @return void
	 */
	private function save_log( array $log ): void {
		if ( count( $log['fails'] ) > self::MAX_TRACKED_IPS ) {
			$log['fails'] = array_slice( $log['fails'], -self::MAX_TRACKED_IPS, null, true );
		}
		if ( count( $log['locks'] ) > self::MAX_TRACKED_IPS ) {
			$log['locks'] = array_slice( $log['locks'], -self::MAX_TRACKED_IPS, null, true );
		}
		update_option( self::LOG_OPTION, $log, false );
	}

	/**
	 * Seconds until the IP's lockout ends (0 when not locked).
	 *
	 * @param string   $ip  IP.
	 * @param int|null $now Current timestamp (testing).
	 * @return int
	 */
	public function lockout_remaining( string $ip, ?int $now = null ): int {
		$now = $now ?? time();
		if ( '' === $ip ) {
			return 0;
		}
		$log = $this->get_log( $now );
		return isset( $log['locks'][ $ip ] ) ? max( 0, (int) $log['locks'][ $ip ] - $now ) : 0;
	}

	/**
	 * Record a failed login for an IP and lock it when the threshold is reached.
	 *
	 * @param string   $ip  IP.
	 * @param int|null $now Current timestamp (testing).
	 * @return bool True when this failure triggered a lockout.
	 */
	public function register_failure( string $ip, ?int $now = null ): bool {
		$now = $now ?? time();
		$s   = $this->get_settings();
		if ( '' === $ip || self::ip_in_list( $ip, (string) $s['login_limit_whitelist'] ) ) {
			return false;
		}
		$log = $this->get_log( $now );
		if ( isset( $log['locks'][ $ip ] ) ) {
			return false;
		}
		$times   = $log['fails'][ $ip ] ?? array();
		$times[] = $now;
		unset( $log['fails'][ $ip ] );
		$log['fails'][ $ip ] = $times; // Re-append so the cap keeps the most recent IPs.

		$locked = count( $times ) >= max( 1, (int) $s['login_limit_attempts'] );
		if ( $locked ) {
			unset( $log['fails'][ $ip ] );
			$log['locks'][ $ip ] = $now + max( 1, (int) $s['login_lockout_minutes'] ) * 60;
		}
		$this->save_log( $log );
		return $locked;
	}

	/**
	 * Hook: wp_login_failed.
	 *
	 * @return void
	 */
	public function record_failed_login(): void {
		$this->register_failure( $this->get_client_ip() );
	}

	/**
	 * Hook: wp_login — forget earlier failures for this IP.
	 *
	 * @return void
	 */
	public function clear_failures_on_success(): void {
		$ip = $this->get_client_ip();
		if ( '' === $ip ) {
			return;
		}
		$log = $this->get_log();
		if ( isset( $log['fails'][ $ip ] ) ) {
			unset( $log['fails'][ $ip ] );
			$this->save_log( $log );
		}
	}

	/**
	 * Hook: authenticate (late) — refuse every login from a locked IP, even with
	 * the right password, so the attacker learns nothing while locked.
	 *
	 * @param mixed $user WP_User, WP_Error or null.
	 * @return mixed
	 */
	public function filter_block_locked_ip( $user ) {
		$ip = $this->get_client_ip();
		$s  = $this->get_settings();
		if ( '' === $ip || self::ip_in_list( $ip, (string) $s['login_limit_whitelist'] ) ) {
			return $user;
		}
		$remaining = $this->lockout_remaining( $ip );
		if ( $remaining <= 0 ) {
			return $user;
		}
		$minutes = (int) ceil( $remaining / 60 );
		if ( function_exists( 'remove_action' ) ) {
			// A blocked attempt must not extend or re-count the lockout.
			remove_action( 'wp_login_failed', array( $this, 'record_failed_login' ) );
		}
		return new WP_Error(
			'wpst_too_many_attempts',
			sprintf(
				$this->t( '<strong>错误：</strong>登录失败次数过多，请 %d 分钟后再试。', '<strong>Error:</strong> Too many failed login attempts. Please try again in %d minutes.' ),
				$minutes
			)
		);
	}

	/**
	 * Unlock every IP and clear all failure counters.
	 *
	 * @return int Number of IPs that were locked.
	 */
	public function unlock_all(): int {
		$log   = $this->get_log();
		$count = count( $log['locks'] );
		delete_option( self::LOG_OPTION );
		return $count;
	}

	/**
	 * Currently locked IPs for the admin screen, soonest expiry first.
	 *
	 * @return array<int, array{ip: string, until: int}>
	 */
	public function get_lockouts(): array {
		$out = array();
		foreach ( $this->get_log()['locks'] as $ip => $until ) {
			$out[] = array( 'ip' => (string) $ip, 'until' => (int) $until );
		}
		usort( $out, static fn( $a, $b ) => $a['until'] <=> $b['until'] );
		return $out;
	}

	// ---------------------------------------------------------------------
	// User enumeration.
	// ---------------------------------------------------------------------

	/**
	 * Redirect `?author=N` probes to the home page for visitors.
	 *
	 * @return void
	 */
	public function block_author_query(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only check of a public query var.
		$author = null;
		if ( isset( $_GET['author'] ) ) {
			$author = is_array( $_GET['author'] )
				? sanitize_text_field( (string) wp_json_encode( map_deep( wp_unslash( $_GET['author'] ), 'sanitize_text_field' ) ) )
				: sanitize_text_field( wp_unslash( (string) $_GET['author'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $this->is_author_probe( null === $author ? array() : array( 'author' => $author ), is_user_logged_in() ) ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	/**
	 * Whether a request's query args are an author-ID probe.
	 *
	 * @param array $query     $_GET.
	 * @param bool  $logged_in Whether the visitor is logged in.
	 * @return bool
	 */
	public function is_author_probe( array $query, bool $logged_in ): bool {
		if ( $logged_in || is_admin() || ! isset( $query['author'] ) ) {
			return false;
		}
		return (bool) preg_match( '/\d/', (string) ( is_array( $query['author'] ) ? implode( ',', $query['author'] ) : $query['author'] ) );
	}

	/**
	 * Block /wp/v2/users for visitors who are not logged in.
	 *
	 * @param mixed  $result  Response to short-circuit with.
	 * @param mixed  $server  REST server.
	 * @param object $request REST request.
	 * @return mixed
	 */
	public function block_rest_users( $result, $server, $request ) {
		if ( null !== $result || is_user_logged_in() ) {
			return $result;
		}
		$route = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		if ( $this->is_users_route( $route ) ) {
			return new WP_Error(
				'rest_user_cannot_view',
				$this->t( '抱歉，您无权查看用户列表。', 'Sorry, you are not allowed to list users.' ),
				array( 'status' => 401 )
			);
		}
		return $result;
	}

	/**
	 * Whether a REST route is the core users endpoint.
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	public function is_users_route( string $route ): bool {
		return (bool) preg_match( '#^/wp/v2/users(/|$)#i', '/' . ltrim( strtolower( $route ), '/' ) );
	}

	/**
	 * Drop the users sitemap (wp-sitemap-users-1.xml lists every author login slug).
	 *
	 * @param mixed  $provider Provider.
	 * @param string $name     Provider name.
	 * @return mixed
	 */
	public function remove_users_sitemap( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	}

	/**
	 * Remove author name/URL from oEmbed responses.
	 *
	 * @param array $data oEmbed data.
	 * @return array
	 */
	public function strip_oembed_author( $data ) {
		if ( is_array( $data ) ) {
			unset( $data['author_name'], $data['author_url'] );
		}
		return $data;
	}

	// ---------------------------------------------------------------------
	// XML-RPC.
	// ---------------------------------------------------------------------

	/**
	 * Remove every XML-RPC method (including pingbacks).
	 *
	 * @return array
	 */
	public function filter_xmlrpc_methods(): array {
		return array();
	}

	/**
	 * Drop the X-Pingback header.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	public function remove_pingback_header( $headers ) {
		if ( is_array( $headers ) ) {
			unset( $headers['X-Pingback'] );
		}
		return $headers;
	}

	/**
	 * Remove the RSD <link> that advertises xmlrpc.php.
	 *
	 * @return void
	 */
	public function remove_rsd_link(): void {
		remove_action( 'wp_head', 'rsd_link' );
	}

	/**
	 * Answer xmlrpc.php with 403 and stop.
	 *
	 * @return void
	 */
	private function deny_xmlrpc(): void {
		if ( ! headers_sent() ) {
			http_response_code( 403 );
			header( 'Content-Type: text/plain; charset=UTF-8' );
		}
		echo 'XML-RPC services are disabled on this site.';
		exit;
	}

	// ---------------------------------------------------------------------
	// Security headers.
	// ---------------------------------------------------------------------

	/**
	 * Headers to send for the current settings.
	 *
	 * @param bool $https Whether the request is over HTTPS (HSTS is HTTPS-only).
	 * @return array<string, string> Header name => value.
	 */
	public function get_header_map( bool $https ): array {
		$s       = $this->get_settings();
		$headers = array();
		if ( ! empty( $s['header_nosniff'] ) ) {
			$headers['X-Content-Type-Options'] = 'nosniff';
		}
		if ( ! empty( $s['header_referrer_policy'] ) ) {
			$headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
		}
		if ( ! empty( $s['header_frame_options'] ) ) {
			$headers['X-Frame-Options'] = 'SAMEORIGIN';
		}
		if ( $https && ! empty( $s['hsts'] ) ) {
			$headers['Strict-Transport-Security'] = $this->hsts_value();
		}
		return $headers;
	}

	/**
	 * HSTS header value.
	 *
	 * @return string
	 */
	public function hsts_value(): string {
		$s    = $this->get_settings();
		$days = max( 1, (int) $s['hsts_max_age_days'] );
		return 'max-age=' . ( $days * 86400 ) . ( ! empty( $s['hsts_subdomains'] ) ? '; includeSubDomains' : '' );
	}

	/**
	 * Hook: send_headers / login_init.
	 *
	 * @return void
	 */
	public function send_security_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		$https = function_exists( 'is_ssl' ) && is_ssl();
		foreach ( $this->get_header_map( $https ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/**
	 * Hook: wpst_cached_page_headers — headers the static cache drop-in sends on a HIT.
	 *
	 * @param mixed $headers Existing list.
	 * @return array{always: array<string, string>, https: array<string, string>}
	 */
	public function filter_cached_page_headers( $headers ): array {
		$headers = is_array( $headers ) ? $headers : array();
		$always  = $this->get_header_map( false );
		$https   = array_diff_key( $this->get_header_map( true ), $always );
		return array(
			'always' => array_merge( (array) ( $headers['always'] ?? array() ), $always ),
			'https'  => array_merge( (array) ( $headers['https'] ?? array() ), $https ),
		);
	}

	// ---------------------------------------------------------------------
	// Admin login notification.
	// ---------------------------------------------------------------------

	/**
	 * Hook: wp_login — email an administrator when they sign in from an IP not seen before.
	 * The first login after enabling only records the IP, so nobody gets a surprise email.
	 *
	 * @param string $user_login Login.
	 * @param mixed  $user       WP_User.
	 * @return bool Whether an email was sent.
	 */
	public function maybe_notify_new_ip( $user_login, $user ): bool {
		if ( ! is_object( $user ) || empty( $user->ID ) || ! method_exists( $user, 'has_cap' ) || ! $user->has_cap( 'manage_options' ) ) {
			return false;
		}
		$ip = $this->get_client_ip();
		if ( '' === $ip ) {
			return false;
		}
		$known = get_user_meta( (int) $user->ID, 'wpst_known_login_ips', true );
		$known = is_array( $known ) ? $known : array();
		if ( in_array( $ip, $known, true ) ) {
			return false;
		}
		$first     = empty( $known );
		$known[]   = $ip;
		$known     = array_slice( $known, -20 );
		update_user_meta( (int) $user->ID, 'wpst_known_login_ips', $known );
		if ( $first || empty( $user->user_email ) ) {
			return false;
		}

		$site    = function_exists( 'wp_specialchars_decode' ) ? wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) : (string) get_bloginfo( 'name' );
		$time    = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s' );
		$ua      = substr( WPST_Request::user_agent(), 0, 300 );
		$subject = sprintf( $this->t( '[%s] 管理员账号从新的 IP 登录', '[%s] Administrator login from a new IP' ), $site );
		$body    = sprintf(
			$this->t(
				"您好，\n\n管理员账号 %1\$s 刚刚从一个新的 IP 地址登录了网站 %2\$s。\n\nIP：%3\$s\n时间：%4\$s\n浏览器：%5\$s\n\n如果这是您本人操作，可以忽略此邮件。\n如果不是，请立即修改密码，并检查网站的用户列表。\n",
				"Hello,\n\nThe administrator account %1\$s just signed in to %2\$s from a new IP address.\n\nIP: %3\$s\nTime: %4\$s\nBrowser: %5\$s\n\nIf this was you, you can ignore this email.\nIf not, change your password right away and review the site's users.\n"
			),
			(string) $user_login,
			$site,
			$ip,
			$time,
			'' !== $ua ? $ua : '-'
		);
		return (bool) wp_mail( (string) $user->user_email, $subject, $body );
	}
}
