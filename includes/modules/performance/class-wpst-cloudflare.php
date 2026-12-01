<?php
/**
 * Cloudflare cache purge.
 *
 * Connection is "click once, paste once": the admin page links to Cloudflare's API-token
 * page with Zone > Cache Purge and Zone > Zone > Read pre-filled, the user pastes the token
 * back, and the Zone ID is looked up from the site's domain.
 *
 * Purges follow the page cache: URLs and trees are queued during the request and sent once,
 * after SiteGround's Dynamic Cache has been flushed (see WPST_Page_Cache::flush_upstream()).
 * Exact URLs go out as `files` (batched, Cloudflare takes up to 100 per call), trees as
 * `prefixes`, and purge all as `purge_everything`.
 *
 * The token is stored encrypted with the site's auth salt in a non-autoloaded option, is
 * never printed in HTML or returned by REST/AJAX, and can instead come from the
 * `WPST_CLOUDFLARE_API_TOKEN` constant in wp-config.php.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Cloudflare_Cache {

	/**
	 * Cloudflare API base.
	 */
	public const API = 'https://api.cloudflare.com/client/v4';

	/**
	 * Connection option: encrypted token + zone (not autoloaded).
	 */
	public const OPTION = 'wpst_cloudflare';

	/**
	 * Last purge result (not autoloaded).
	 */
	public const STATUS_OPTION = 'wpst_cloudflare_last_purge';

	/**
	 * Cloudflare's per-request limit for files / prefixes.
	 */
	public const BATCH = 100;

	/**
	 * Transport: fn( string $method, string $url, array $args ): array|WP_Error. Null = wp_remote_request().
	 *
	 * @var callable|null
	 */
	private $transport;

	/**
	 * Pending exact URLs.
	 *
	 * @var array<string, true>
	 */
	private array $files = array();

	/**
	 * Pending prefixes (host/path, no scheme).
	 *
	 * @var array<string, true>
	 */
	private array $prefixes = array();

	/**
	 * Whether purge everything is pending.
	 *
	 * @var bool
	 */
	private bool $queue_all = false;

	/**
	 * Whether everything was already purged during this request.
	 *
	 * @var bool
	 */
	private bool $purged_all = false;

	/**
	 * Whether the shutdown fallback is registered.
	 *
	 * @var bool
	 */
	private bool $shutdown_hooked = false;

	/**
	 * Result of the last purge sent during this request.
	 *
	 * @var array|null
	 */
	private ?array $request_result = null;

	/**
	 * Constructor.
	 *
	 * @param callable|null $transport Optional HTTP transport (tests).
	 */
	public function __construct( ?callable $transport = null ) {
		$this->transport = $transport;
	}

	/**
	 * Dashboard link that opens Cloudflare's token page with the needed permissions filled in.
	 *
	 * @return string
	 */
	public static function token_template_url(): string {
		$perms = array(
			array( 'key' => 'cache', 'type' => 'purge' ),
			array( 'key' => 'zone', 'type' => 'read' ),
		);
		$host = strtolower( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: '' ) );
		$name = 'WP Super Toolkit' . ( '' !== $host ? ' - ' . $host : '' );
		return 'https://dash.cloudflare.com/profile/api-tokens?permissionGroupKeys=' . rawurlencode( (string) wp_json_encode( $perms ) )
			. '&accountId=' . rawurlencode( '*' ) . '&zoneId=all&name=' . rawurlencode( $name );
	}

	/* ------------------------------------------------------------------
	 * Connection
	 * ------------------------------------------------------------------ */

	/**
	 * Saved connection.
	 *
	 * @return array{token?: string, zone_id?: string, zone_name?: string, connected_at?: int}
	 */
	private function get_conn(): array {
		$c = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		return is_array( $c ) ? $c : array();
	}

	/**
	 * Whether the token comes from the WPST_CLOUDFLARE_API_TOKEN constant.
	 *
	 * @return bool
	 */
	public function token_from_constant(): bool {
		return defined( 'WPST_CLOUDFLARE_API_TOKEN' ) && '' !== trim( (string) WPST_CLOUDFLARE_API_TOKEN );
	}

	/**
	 * The API token (never output this).
	 *
	 * @return string
	 */
	private function get_token(): string {
		if ( $this->token_from_constant() ) {
			return trim( (string) WPST_CLOUDFLARE_API_TOKEN );
		}
		$c = $this->get_conn();
		return isset( $c['token'] ) ? self::decrypt( (string) $c['token'] ) : '';
	}

	/**
	 * Zone ID in use.
	 *
	 * @return string
	 */
	public function get_zone_id(): string {
		return (string) ( $this->get_conn()['zone_id'] ?? '' );
	}

	/**
	 * Zone name in use (for display).
	 *
	 * @return string
	 */
	public function get_zone_name(): string {
		return (string) ( $this->get_conn()['zone_name'] ?? '' );
	}

	/**
	 * Whether a token and a zone are saved.
	 *
	 * @return bool
	 */
	public function is_connected(): bool {
		return '' !== $this->get_token() && '' !== $this->get_zone_id();
	}

	/**
	 * Whether purges should go to Cloudflare.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		$on = $this->is_connected();
		return function_exists( 'apply_filters' ) ? (bool) apply_filters( 'wpst_cloudflare_enabled', $on ) : $on;
	}

	/**
	 * Check a token and find the zone for this site's domain, then save both.
	 *
	 * @param string $token API token ('' to reuse the WPST_CLOUDFLARE_API_TOKEN constant).
	 * @return array{ok: bool, message: string, zone_name?: string}
	 */
	public function connect( string $token ): array {
		$token = trim( $token );
		if ( '' === $token && $this->token_from_constant() ) {
			$token = $this->get_token();
		}
		if ( '' === $token || ! preg_match( '/^[A-Za-z0-9_\-]{20,}$/', $token ) ) {
			return array( 'ok' => false, 'message' => 'Token 格式不对，请粘贴 Cloudflare 创建后显示的那一串 API Token（不是 Global API Key）。' );
		}

		$host = strtolower( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: '' ) );
		$zone = null;
		$err  = '';
		foreach ( self::zone_candidates( $host ) as $name ) {
			$res = $this->api( 'GET', '/zones?name=' . rawurlencode( $name ) . '&status=active', null, $token );
			if ( ! $res['ok'] ) {
				$err = $res['error'];
				if ( in_array( $res['code'], array( 400, 401, 403 ), true ) ) {
					break;
				}
				continue;
			}
			$list = is_array( $res['body']['result'] ?? null ) ? $res['body']['result'] : array();
			if ( ! empty( $list[0]['id'] ) ) {
				$zone = array( 'id' => (string) $list[0]['id'], 'name' => (string) ( $list[0]['name'] ?? $name ) );
				break;
			}
		}

		if ( null === $zone ) {
			$msg = '' !== $err
				? 'Cloudflare 拒绝了这个 Token：' . $err . '。请确认它包含 Zone → Cache Purge 和 Zone → Zone → Read 权限。'
				: 'Token 有效，但在 Cloudflare 里找不到 ' . $host . ' 的站点（Zone）。请确认 Token 的「区域资源」包含这个域名。';
			return array( 'ok' => false, 'message' => $msg );
		}

		$conn = array(
			'zone_id'      => $zone['id'],
			'zone_name'    => $zone['name'],
			'connected_at' => time(),
		);
		if ( ! $this->token_from_constant() ) {
			$conn['token'] = self::encrypt( $token );
		}
		update_option( self::OPTION, $conn, false );

		return array( 'ok' => true, 'message' => '已连接 Cloudflare：' . $zone['name'], 'zone_name' => $zone['name'] );
	}

	/**
	 * Forget the token, the zone and the last result.
	 *
	 * @return void
	 */
	public function disconnect(): void {
		delete_option( self::OPTION );
		delete_option( self::STATUS_OPTION );
		$this->files     = array();
		$this->prefixes  = array();
		$this->queue_all = false;
	}

	/**
	 * Zone names to try for a host: the host, then each parent domain (at least two labels).
	 *
	 * @param string $host Host.
	 * @return array<int, string>
	 */
	public static function zone_candidates( string $host ): array {
		$host   = (string) preg_replace( '/^www\./', '', strtolower( trim( $host, '.' ) ) );
		$labels = array_values( array_filter( explode( '.', $host ), 'strlen' ) );
		$out    = array();
		for ( $i = 0; $i <= count( $labels ) - 2; $i++ ) {
			$out[] = implode( '.', array_slice( $labels, $i ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Queue
	 * ------------------------------------------------------------------ */

	/**
	 * Absolute URL on this site, or null for other hosts / empty input. Fragments are dropped.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	public function normalize_url( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		$home      = home_url( '/' );
		$site_host = (string) preg_replace( '/^www\./', '', strtolower( (string) ( wp_parse_url( $home, PHP_URL_HOST ) ?: '' ) ) );
		$host      = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
		if ( '' === $host ) {
			$url = rtrim( $home, '/' ) . '/' . ltrim( $url, '/' );
		} elseif ( preg_replace( '/^www\./', '', $host ) !== $site_host ) {
			return null;
		}
		$hash = strpos( $url, '#' );
		return false === $hash ? $url : substr( $url, 0, $hash );
	}

	/**
	 * Prefix for a URL: host + path, no scheme or query.
	 *
	 * @param string $url Absolute URL.
	 * @return string
	 */
	public static function to_prefix( string $url ): string {
		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '/' );
		return $host . ( '/' === $path[0] ? $path : '/' . $path );
	}

	/**
	 * Queue one URL.
	 *
	 * @param string $url URL.
	 * @return void
	 */
	public function queue_url( string $url ): void {
		$url = $this->normalize_url( $url );
		if ( null === $url || ! $this->can_queue() ) {
			return;
		}
		$this->files[ $url ] = true;
		$this->hook_shutdown();
	}

	/**
	 * Queue a URL and everything below it (a tree at the site root purges everything).
	 *
	 * @param string $url URL.
	 * @return void
	 */
	public function queue_tree( string $url ): void {
		$url = $this->normalize_url( $url );
		if ( null === $url || ! $this->can_queue() ) {
			return;
		}
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '/' );
		if ( '' === trim( $path, '/' ) ) {
			$this->queue_all();
			return;
		}
		$this->files[ $url ]                       = true;
		$this->prefixes[ self::to_prefix( $url ) ] = true;
		$this->hook_shutdown();
	}

	/**
	 * Queue purge everything.
	 *
	 * @return void
	 */
	public function queue_all(): void {
		if ( ! $this->can_queue() ) {
			return;
		}
		$this->queue_all = true;
		$this->hook_shutdown();
	}

	/**
	 * Whether anything may be queued now.
	 *
	 * @return bool
	 */
	private function can_queue(): bool {
		return ! $this->purged_all && $this->is_enabled();
	}

	/**
	 * Flush on shutdown for purges that fire no action (comments, terms, third-party calls).
	 *
	 * @return void
	 */
	private function hook_shutdown(): void {
		if ( ! $this->shutdown_hooked && function_exists( 'add_action' ) ) {
			add_action( 'shutdown', array( $this, 'flush' ), 1 );
			$this->shutdown_hooked = true;
		}
	}

	/**
	 * What the next flush() would send.
	 *
	 * @return array{all: bool, files: array<int, string>, prefixes: array<int, string>}
	 */
	public function get_pending(): array {
		if ( $this->queue_all ) {
			return array( 'all' => true, 'files' => array(), 'prefixes' => array() );
		}
		return array(
			'all'      => false,
			'files'    => array_keys( $this->files ),
			'prefixes' => array_keys( $this->prefixes ),
		);
	}

	/* ------------------------------------------------------------------
	 * Purge
	 * ------------------------------------------------------------------ */

	/**
	 * Send everything queued and record the result.
	 *
	 * @return array{ok: bool, time: int, scope: string, files: int, prefixes: int, calls: int, sample: array<int, string>, errors: array<int, string>}|null Null when nothing was sent.
	 */
	public function flush(): ?array {
		$pending         = $this->get_pending();
		$this->files     = array();
		$this->prefixes  = array();
		$this->queue_all = false;
		if ( ( ! $pending['all'] && empty( $pending['files'] ) && empty( $pending['prefixes'] ) ) || ! $this->is_enabled() ) {
			return null;
		}

		$errors = array();
		$calls  = 0;
		$path   = '/zones/' . rawurlencode( $this->get_zone_id() ) . '/purge_cache';

		if ( $pending['all'] ) {
			$bodies = array( array( 'purge_everything' => true ) );
		} else {
			$size   = function_exists( 'apply_filters' ) ? (int) apply_filters( 'wpst_cloudflare_batch_size', self::BATCH ) : self::BATCH;
			$size   = max( 1, min( self::BATCH, $size ) );
			$bodies = array();
			foreach ( array_chunk( $pending['files'], $size ) as $chunk ) {
				$bodies[] = array( 'files' => $chunk );
			}
			foreach ( array_chunk( $pending['prefixes'], $size ) as $chunk ) {
				$bodies[] = array( 'prefixes' => $chunk );
			}
		}

		foreach ( $bodies as $body ) {
			++$calls;
			$res = $this->api( 'POST', $path, $body );
			if ( ! $res['ok'] ) {
				$errors[] = ( isset( $body['prefixes'] ) ? 'prefixes: ' : ( isset( $body['files'] ) ? 'files: ' : '' ) ) . $res['error'];
			}
		}

		if ( $pending['all'] ) {
			$this->purged_all = true;
		}

		$result = array(
			'ok'       => empty( $errors ),
			'time'     => time(),
			'scope'    => $pending['all'] ? 'all' : 'urls',
			'files'    => count( $pending['files'] ),
			'prefixes' => count( $pending['prefixes'] ),
			'calls'    => $calls,
			'sample'   => array_slice( array_merge( $pending['files'], $pending['prefixes'] ), 0, 10 ),
			'errors'   => $errors,
		);
		$this->request_result = $result;
		update_option( self::STATUS_OPTION, $result, false );
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_cloudflare_purged', $result );
		}
		return $result;
	}

	/**
	 * Purge everything now (manual button), even if done earlier in this request.
	 *
	 * @return array|null
	 */
	public function purge_all_now(): ?array {
		$this->purged_all = false;
		$this->queue_all();
		return $this->flush();
	}

	/**
	 * Call the Cloudflare API.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path below /client/v4.
	 * @param array|null $body   JSON body.
	 * @param string     $token  Token override (connect()).
	 * @return array{ok: bool, code: int, body: array, error: string}
	 */
	private function api( string $method, string $path, ?array $body = null, string $token = '' ): array {
		$token = '' !== $token ? $token : $this->get_token();
		$args  = array(
			'method'  => $method,
			'timeout' => 10,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES );
		}
		$url  = self::API . $path;
		$resp = null !== $this->transport
			? call_user_func( $this->transport, $method, $url, $args )
			: ( function_exists( 'wp_remote_request' ) ? wp_remote_request( $url, $args ) : new WP_Error( 'wpst_cf_http', 'wp_remote_request() is not available' ) );

		if ( $resp instanceof WP_Error ) {
			return array( 'ok' => false, 'code' => 0, 'body' => array(), 'error' => $resp->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$data = is_array( $data ) ? $data : array();
		if ( $code >= 200 && $code < 300 && ! empty( $data['success'] ) ) {
			return array( 'ok' => true, 'code' => $code, 'body' => $data, 'error' => '' );
		}
		$msgs = array();
		foreach ( (array) ( $data['errors'] ?? array() ) as $e ) {
			if ( is_array( $e ) ) {
				$msgs[] = trim( ( isset( $e['code'] ) ? $e['code'] . ' ' : '' ) . (string) ( $e['message'] ?? '' ) );
			}
		}
		return array(
			'ok'    => false,
			'code'  => $code,
			'body'  => $data,
			'error' => ! empty( $msgs ) ? implode( '; ', $msgs ) : 'HTTP ' . $code,
		);
	}

	/* ------------------------------------------------------------------
	 * Status
	 * ------------------------------------------------------------------ */

	/**
	 * Result of the last purge sent during this request.
	 *
	 * @return array|null
	 */
	public function get_request_result(): ?array {
		return $this->request_result;
	}

	/**
	 * Last purge result for the admin page.
	 *
	 * @return array|null
	 */
	public function get_last_purge(): ?array {
		$last = function_exists( 'get_option' ) ? get_option( self::STATUS_OPTION, null ) : null;
		return is_array( $last ) && isset( $last['time'] ) ? $last : null;
	}

	/**
	 * Public status (no token).
	 *
	 * @return array{connected: bool, zone: string, purge: array|null}
	 */
	public function get_rest_status(): array {
		return array(
			'connected' => $this->is_connected(),
			'zone'      => $this->get_zone_name(),
			'purge'     => $this->get_request_result(),
		);
	}

	/* ------------------------------------------------------------------
	 * Token storage
	 * ------------------------------------------------------------------ */

	/**
	 * Key derived from the site's secret salts.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function key(): string {
		$secret = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : '';
		if ( '' === $secret ) {
			$secret = ( defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '' );
		}
		return hash( 'sha256', 'wpst-cloudflare|' . $secret, true );
	}

	/**
	 * Encrypt a token for storage.
	 *
	 * @param string $plain Token.
	 * @return string
	 */
	// Encrypted API token storage: base64 wraps binary ciphertext, nothing is obfuscated.
	// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	public static function encrypt( string $plain ): string {
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $ct ) {
				return 'o1:' . base64_encode( $iv . $tag . $ct );
			}
		}
		return 'b1:' . base64_encode( $plain );
	}

	/**
	 * Decrypt a stored token ('' when it cannot be read, e.g. after the salts changed).
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( string $stored ): string {
		$raw = base64_decode( substr( $stored, 3 ), true );
		if ( false === $raw ) {
			return '';
		}
		$kind = substr( $stored, 0, 3 );
		if ( 's1:' === $kind && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$out = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
			return false === $out ? '' : $out;
		}
		if ( 'o1:' === $kind && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return 'b1:' === $kind ? $raw : '';
	}
	// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
}

if ( ! function_exists( 'wpst_cloudflare_is_active' ) ) {
	/**
	 * Whether WP Super Toolkit purges Cloudflare itself. Themes or plugins with their own
	 * Cloudflare purge on `wpst_cache_purged_*` should skip it when this returns true.
	 *
	 * @return bool
	 */
	function wpst_cloudflare_is_active(): bool {
		return ( new WPST_Cloudflare_Cache() )->is_enabled();
	}
}
