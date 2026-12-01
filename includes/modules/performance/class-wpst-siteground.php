<?php
/**
 * SiteGround Dynamic Cache flush.
 *
 * SiteGround serves HTML from an NGINX cache ("Dynamic Cache", `x-proxy-cache: HIT`) in
 * front of WordPress. Without SiteGround's own plugin nothing flushes it, so every purge
 * here (and any CDN purge listening on our actions) would refill from a stale copy.
 *
 * This class talks to the Site Tools Unix socket that SiteGround exposes to each site:
 * one JSON line per request, `domain-all` / `update` with `flush_cache`, where `path` is
 * a regex on the URL path. It is a clean-room implementation of that protocol.
 *
 * Paths are collected during the request and sent once each, deduplicated, before the
 * page cache fires `wpst_cache_purged_*`, so listeners (for example a Cloudflare purge)
 * always find SiteGround already clean.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SiteGround_Cache {

	/**
	 * Site Tools socket path on SiteGround servers.
	 */
	public const SOCKET = '/chroot/tmp/site-tools.sock';

	/**
	 * Option holding the last flush result (not autoloaded).
	 */
	public const STATUS_OPTION = 'wpst_siteground_last_flush';

	/**
	 * Path regex that flushes the whole site.
	 */
	public const ALL_PATH = '/(.*)';

	/**
	 * Socket path (overridable for tests).
	 *
	 * @var string
	 */
	private string $socket_path;

	/**
	 * Transport: fn( string $socket_path, string $payload ): string|WP_Error. Null = real socket.
	 *
	 * @var callable|null
	 */
	private $transport;

	/**
	 * Pending paths for this request, keyed by path regex.
	 *
	 * @var array<string, true>
	 */
	private array $queue = array();

	/**
	 * Whether a whole-site flush is pending.
	 *
	 * @var bool
	 */
	private bool $queue_all = false;

	/**
	 * Paths already flushed during this request.
	 *
	 * @var array<string, true>
	 */
	private array $flushed = array();

	/**
	 * Whether the whole site was already flushed during this request.
	 *
	 * @var bool
	 */
	private bool $flushed_all = false;

	/**
	 * Whether the shutdown fallback is registered.
	 *
	 * @var bool
	 */
	private bool $shutdown_hooked = false;

	/**
	 * Result of the last flush sent during this request.
	 *
	 * @var array|null
	 */
	private ?array $request_result = null;

	/**
	 * Constructor.
	 *
	 * @param string        $socket_path Socket path.
	 * @param callable|null $transport   Optional transport (tests).
	 */
	public function __construct( string $socket_path = self::SOCKET, ?callable $transport = null ) {
		$this->socket_path = $socket_path;
		$this->transport   = $transport;
	}

	/**
	 * Whether the Site Tools socket exists (the site is on SiteGround).
	 *
	 * @return bool
	 */
	public function is_detected(): bool {
		return '' !== $this->socket_path && @file_exists( $this->socket_path );
	}

	/**
	 * Whether flushing is switched on in the settings (on unless explicitly turned off).
	 *
	 * @return bool
	 */
	public function is_setting_on(): bool {
		$settings = function_exists( 'get_option' ) ? get_option( 'wpst_performance_settings', array() ) : array();
		if ( ! is_array( $settings ) || ! array_key_exists( 'siteground_flush', $settings ) ) {
			return true;
		}
		$val = $settings['siteground_flush'];
		return ! ( false === $val || 0 === $val || '0' === $val || 'false' === $val || '' === $val || null === $val );
	}

	/**
	 * Whether purges should flush SiteGround.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->is_setting_on() && $this->is_detected();
	}

	/**
	 * Site id sent to Site Tools: the home host, lowercased, without a leading `www.`.
	 *
	 * @return string
	 */
	public function get_site_id(): string {
		$host = strtolower( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: '' ) );
		return (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Build the path regex for a URL.
	 *
	 * An exact URL gives its path; a tree adds `(.*)` to cover child paths; a tree at the
	 * site root is the whole site. URLs on other hosts give null. The query string is
	 * ignored, so a home URL with a query never turns into a whole-site flush.
	 *
	 * @param string $url  Full or relative URL.
	 * @param bool   $tree Include child paths.
	 * @return string|null
	 */
	public function build_path( string $url, bool $tree = false ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
		if ( '' !== $host && preg_replace( '/^www\./', '', $host ) !== $this->get_site_id() ) {
			return null;
		}
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '/' );
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		// Keep the path literal where it matters: regex metacharacters other than `.`/`-`.
		$path = (string) preg_replace( '/([()\[\]{}+*?|^$\\\\])/', '\\\\$1', $path );

		if ( $tree ) {
			return '/' === $path ? self::ALL_PATH : $path . '(.*)';
		}
		return $path;
	}

	/**
	 * Queue one URL (exact).
	 *
	 * @param string $url URL.
	 * @return void
	 */
	public function queue_url( string $url ): void {
		$this->queue_path( $this->build_path( $url, false ) );
	}

	/**
	 * Queue a URL and everything below it.
	 *
	 * @param string $url URL.
	 * @return void
	 */
	public function queue_tree( string $url ): void {
		$this->queue_path( $this->build_path( $url, true ) );
	}

	/**
	 * Queue a whole-site flush.
	 *
	 * @return void
	 */
	public function queue_all(): void {
		$this->queue_path( self::ALL_PATH );
	}

	/**
	 * Add a path regex to the queue.
	 *
	 * @param string|null $path Path regex.
	 * @return void
	 */
	private function queue_path( ?string $path ): void {
		if ( null === $path || $this->flushed_all || ! $this->is_enabled() ) {
			return;
		}
		if ( self::ALL_PATH === $path ) {
			$this->queue_all = true;
		} elseif ( ! isset( $this->flushed[ $path ] ) ) {
			$this->queue[ $path ] = true;
		}
		if ( ! $this->shutdown_hooked && function_exists( 'add_action' ) ) {
			// Fallback for purges that fire no action (comments, terms, third-party calls).
			add_action( 'shutdown', array( $this, 'flush' ), 0 );
			$this->shutdown_hooked = true;
		}
	}

	/**
	 * Paths the next flush() would send.
	 *
	 * @return array<int, string>
	 */
	public function get_pending(): array {
		if ( $this->queue_all ) {
			return array( self::ALL_PATH );
		}
		$paths = array_keys( $this->queue );
		// `/x/` is covered by `/x/(.*)` when both are queued.
		return array_values(
			array_filter(
				$paths,
				function ( string $p ): bool {
					return ! isset( $this->queue[ $p . '(.*)' ] );
				}
			)
		);
	}

	/**
	 * Send every pending path (one socket call each) and record the result.
	 *
	 * @return array{ok: bool, time: int, paths: array<int, string>, errors: array<string, string>}|null Null when nothing was sent.
	 */
	public function flush(): ?array {
		$paths           = $this->get_pending();
		$this->queue     = array();
		$this->queue_all = false;
		if ( empty( $paths ) || ! $this->is_enabled() ) {
			return null;
		}

		$errors = array();
		foreach ( $paths as $path ) {
			$res = $this->send( $path );
			if ( true !== $res ) {
				$errors[ $path ] = (string) $res;
			}
			$this->flushed[ $path ] = true;
			if ( self::ALL_PATH === $path ) {
				$this->flushed_all = true;
			}
		}

		$result = array(
			'ok'     => empty( $errors ),
			'time'   => time(),
			'paths'  => $paths,
			'errors' => $errors,
		);
		$this->request_result = $result;
		if ( function_exists( 'update_option' ) ) {
			update_option( self::STATUS_OPTION, $result, false );
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_siteground_flushed', $result );
		}
		return $result;
	}

	/**
	 * Flush the whole site now (manual button), even if it was flushed earlier in this request.
	 *
	 * @return array{ok: bool, time: int, paths: array<int, string>, errors: array<string, string>}|null
	 */
	public function flush_all_now(): ?array {
		$this->flushed_all = false;
		unset( $this->flushed[ self::ALL_PATH ] );
		$this->queue_all();
		return $this->flush();
	}

	/**
	 * JSON line for one flush call.
	 *
	 * @param string $path Path regex.
	 * @return string
	 */
	public function build_request( string $path ): string {
		$payload = array(
			'api'      => 'domain-all',
			'cmd'      => 'update',
			'params'   => array(
				'flush_cache' => '1',
				'id'          => $this->get_site_id(),
				'path'        => $path,
			),
			'settings' => array( 'json' => 1 ),
		);
		return (string) wp_json_encode( $payload, JSON_FORCE_OBJECT ) . "\n";
	}

	/**
	 * Read a Site Tools reply: true on success, else an error message.
	 *
	 * @param string $reply Raw reply line.
	 * @return true|string
	 */
	public static function parse_reply( string $reply ) {
		$reply = trim( $reply );
		if ( '' === $reply ) {
			return 'Empty reply from Site Tools';
		}
		$data = json_decode( $reply, true );
		if ( ! is_array( $data ) ) {
			return 'Invalid reply from Site Tools: ' . substr( $reply, 0, 200 );
		}
		if ( array_key_exists( 'err_code', $data ) ) {
			$msg = isset( $data['message'] ) && is_scalar( $data['message'] ) ? (string) $data['message'] : '';
			return trim( 'err_code ' . ( is_scalar( $data['err_code'] ) ? (string) $data['err_code'] : '?' ) . ( '' !== $msg ? ': ' . $msg : '' ) );
		}
		return true;
	}

	/**
	 * Send one flush call.
	 *
	 * @param string $path Path regex.
	 * @return true|string
	 */
	private function send( string $path ) {
		$payload = $this->build_request( $path );
		$reply   = null !== $this->transport
			? call_user_func( $this->transport, $this->socket_path, $payload )
			: $this->socket_call( $payload );
		if ( $reply instanceof WP_Error ) {
			return $reply->get_error_message();
		}
		return self::parse_reply( (string) $reply );
	}

	/**
	 * Real transport: write one line to the socket and read one line back.
	 *
	 * @param string $payload JSON line.
	 * @return string|WP_Error
	 */
	private function socket_call( string $payload ) {
		if ( ! function_exists( 'stream_socket_client' ) ) {
			return new WP_Error( 'wpst_sg_no_streams', 'stream_socket_client() is not available' );
		}
		$errno  = 0;
		$errstr = '';
		$fp     = @stream_socket_client( 'unix://' . $this->socket_path, $errno, $errstr, 5 );
		if ( false === $fp ) {
			return new WP_Error( 'wpst_sg_connect', trim( 'Cannot connect to Site Tools: ' . $errstr . ' (' . $errno . ')' ) );
		}
		stream_set_timeout( $fp, 5 );
		$written = @fwrite( $fp, $payload );
		if ( false === $written || 0 === $written ) {
			fclose( $fp );
			return new WP_Error( 'wpst_sg_write', 'Cannot write to Site Tools socket' );
		}
		$line = fgets( $fp, 32 * 1024 );
		fclose( $fp );
		return false === $line ? '' : $line;
	}

	/**
	 * Result of the last flush sent during this request (null if none).
	 *
	 * @return array|null
	 */
	public function get_request_result(): ?array {
		return $this->request_result;
	}

	/**
	 * Last flush result for the admin page.
	 *
	 * @return array{ok: bool, time: int, paths: array<int, string>, errors: array<string, string>}|null
	 */
	public function get_last_flush(): ?array {
		$last = function_exists( 'get_option' ) ? get_option( self::STATUS_OPTION, null ) : null;
		return is_array( $last ) && isset( $last['time'] ) ? $last : null;
	}
}
