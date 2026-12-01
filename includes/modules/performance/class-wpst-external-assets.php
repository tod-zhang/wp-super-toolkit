<?php
/**
 * Self-host external CSS / JS libraries and Gravatar images.
 *
 * - CSS / JS: `<script src>` and `<link rel="stylesheet">` (or `preload as=style`) tags that load
 *   from a known public library CDN (jsDelivr, cdnjs, unpkg, code.jquery.com, Google Hosted
 *   Libraries, Font Awesome, BootstrapCDN, RawGit) are switched to a copy in
 *   `uploads/wpst-assets/`. Fonts and images referenced by such a stylesheet are downloaded too
 *   (or, when that fails, linked at their original absolute URL so the copy still works).
 * - Gravatar: `<img>` avatars from `*.gravatar.com/avatar/…` are served from local copies that are
 *   refreshed weekly.
 *
 * Like the Google Fonts helper, nothing is downloaded during a visitor's request: unknown URLs are
 * queued, the page keeps the original URL, and a WP-Cron job fetches them in the background. Once
 * new copies exist the page cache is purged so cached pages switch over.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * External asset self-hosting.
 */
class WPST_External_Assets {

	const OPTION        = 'wpst_external_assets_state';
	const CRON_HOOK     = 'wpst_external_assets_download';
	const DIR_NAME      = 'wpst-assets';
	const MAX_QUEUE     = 100;
	const MAX_DONE      = 1000;
	const MAX_SUBFILES  = 60;
	const ASSET_TTL     = 30 * 86400;
	const AVATAR_TTL    = 7 * 86400;
	const USER_AGENT    = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
	const SUB_EXTS      = array( 'woff2', 'woff', 'ttf', 'otf', 'eot', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'cur' );
	const GRAVATAR_RX   = '#(?:https?:)?//(?:[a-z0-9-]+\.)?gravatar\.com/avatar/[a-f0-9]{32,64}[^"\'\s,<>]*#i';

	/**
	 * Page cache (purged once new copies are ready).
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
	 * Whether this request already scheduled the cron job.
	 *
	 * @var bool
	 */
	private bool $scheduled = false;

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
	 * Register the background download job.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::CRON_HOOK, array( $this, 'run_queue' ) );
	}

	/**
	 * Library CDN hosts whose files are self-hosted (a host matches itself and its subdomains).
	 * Extend with the `wpst_self_host_asset_domains` filter.
	 *
	 * @return string[]
	 */
	public static function domains(): array {
		$d = array( 'cdn.jsdelivr.net', 'cdnjs.cloudflare.com', 'unpkg.com', 'code.jquery.com', 'ajax.googleapis.com', 'use.fontawesome.com', 'bootstrapcdn.com', 'cdn.rawgit.com' );
		if ( function_exists( 'apply_filters' ) ) {
			$d = (array) apply_filters( 'wpst_self_host_asset_domains', $d );
		}
		return array_values( array_filter( array_map( static fn( $h ) => strtolower( trim( (string) $h, " ./\t" ) ), $d ) ) );
	}

	/**
	 * Whether a host is one of the library CDNs.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_cdn_host( string $host ): bool {
		$host = strtolower( $host );
		foreach ( self::domains() as $d ) {
			if ( $host === $d || str_ends_with( $host, '.' . $d ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Canonical https URL of a library CDN file, or null.
	 *
	 * @param string $url Raw URL (may be HTML-encoded or protocol-relative).
	 * @return string|null
	 */
	public static function normalize_asset_url( string $url ): ?string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES ) );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		if ( ! preg_match( '#^https?://([^/?\#:]+)(/[^\s"\'<>]*)$#i', $url, $m ) || ! self::is_cdn_host( $m[1] ) || strlen( $m[2] ) < 2 ) {
			return null;
		}
		return 'https://' . strtolower( $m[1] ) . preg_replace( '/#.*$/', '', $m[2] );
	}

	/**
	 * Canonical https URL of a Gravatar image, or null.
	 *
	 * @param string $url Raw URL.
	 * @return string|null
	 */
	public static function normalize_avatar_url( string $url ): ?string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES ) );
		if ( ! preg_match( self::GRAVATAR_RX, $url, $m ) || $m[0] !== $url ) {
			return null;
		}
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		return (string) preg_replace( '#^http://#i', 'https://', $url );
	}

	/**
	 * Local file name for a CSS / JS copy.
	 *
	 * @param string $remote Normalized URL.
	 * @param string $type   'css' or 'js'.
	 * @return string
	 */
	public static function asset_file_name( string $remote, string $type ): string {
		// Keep the original file name (`jquery.min.js`) so Defer / Delay JS exclusion keywords still match.
		$ext  = 'css' === $type ? 'css' : 'js';
		$path = (string) wp_parse_url( $remote, PHP_URL_PATH );
		$base = strtolower( (string) preg_replace( '/\.' . $ext . '$/i', '', basename( $path ) ) );
		$base = trim( (string) preg_replace( '/[^a-z0-9._-]+/', '-', $base ), '.-' );
		$base = '' !== $base ? substr( $base, -60 ) : 'asset';
		return substr( md5( $remote ), 0, 12 ) . '-' . ltrim( $base, '.-' ) . '.' . $ext;
	}

	/**
	 * Local file name for a font / image referenced by a stylesheet, or '' when its type is not allowed.
	 *
	 * @param string $remote Absolute URL.
	 * @return string
	 */
	public static function sub_file_name( string $remote ): string {
		$path = (string) wp_parse_url( $remote, PHP_URL_PATH );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, self::SUB_EXTS, true ) ) {
			return '';
		}
		$base = strtolower( (string) preg_replace( '/[^a-z0-9_-]+/i', '-', pathinfo( $path, PATHINFO_FILENAME ) ) );
		$base = '' !== trim( $base, '-' ) ? substr( trim( $base, '-' ), 0, 40 ) : 'file';
		return $base . '-' . substr( md5( $remote ), 0, 12 ) . '.' . $ext;
	}

	/**
	 * Local avatar path (any stored image type) or ''.
	 *
	 * @param string $remote Normalized avatar URL.
	 * @return string
	 */
	public function avatar_file( string $remote ): string {
		$base = $this->base_dir() . '/avatars/' . md5( $remote );
		foreach ( array( 'jpg', 'png', 'gif', 'webp' ) as $ext ) {
			if ( is_file( $base . '.' . $ext ) ) {
				return $base . '.' . $ext;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Front end: rewrite the page
	 * ------------------------------------------------------------------ */

	/**
	 * Rewrite library CDN tags and/or Gravatar images to local copies; queue what is missing.
	 *
	 * @param string   $html    HTML document.
	 * @param bool     $assets  Self-host CSS / JS.
	 * @param bool     $avatars Self-host Gravatar images.
	 * @param string[] $exclude Keywords: matching tags are left alone.
	 * @return string
	 */
	public function rewrite_html( string $html, bool $assets, bool $avatars, array $exclude = array() ): string {
		$queue = array();
		$now   = time();

		if ( $assets ) {
			$out  = preg_replace_callback(
				'#<(script|link)\b[^>]*>#i',
				function ( array $m ) use ( &$queue, $exclude, $now ): string {
					$tag    = $m[0];
					$is_js  = 'script' === strtolower( $m[1] );
					$attr   = $is_js ? 'src' : 'href';
					if ( ! preg_match( '/\b' . $attr . '=(["\'])([^"\']+)\1/i', $tag, $um ) ) {
						return $tag;
					}
					if ( $is_js ) {
						if ( preg_match( '/\btype=["\']?module\b/i', $tag ) ) {
							return $tag;
						}
					} elseif ( ! preg_match( '/\brel=["\']?stylesheet\b/i', $tag ) && ! ( preg_match( '/\brel=["\']?preload\b/i', $tag ) && preg_match( '/\bas=["\']?style\b/i', $tag ) ) ) {
						return $tag;
					}
					$remote = self::normalize_asset_url( $um[2] );
					if ( null === $remote ) {
						return $tag;
					}
					foreach ( $exclude as $ex ) {
						if ( '' !== $ex && stripos( $tag, $ex ) !== false ) {
							return $tag;
						}
					}
					$type = $is_js ? 'js' : 'css';
					$file = $this->base_dir() . '/' . $type . '/' . self::asset_file_name( $remote, $type );
					if ( ! is_file( $file ) ) {
						$queue[ $type . '|' . $remote ] = true;
						return $tag;
					}
					if ( $now - (int) @filemtime( $file ) > self::ASSET_TTL ) {
						$queue[ $type . '|' . $remote ] = true;
					}
					$local = $this->base_url() . '/' . $type . '/' . basename( $file );
					$tag   = str_replace( $um[0], $attr . '=' . $um[1] . esc_url( $local ) . $um[1], $tag );
					// The CSS copy has rewritten url()s, so its hash no longer matches the original.
					if ( ! $is_js ) {
						$tag = (string) preg_replace( '/\s+integrity=(["\'])[^"\']*\1/i', '', $tag );
					}
					return $tag;
				},
				$html
			);
			$html = null === $out ? $html : $out;
		}

		if ( $avatars && stripos( $html, 'gravatar.com/avatar/' ) !== false ) {
			$out  = preg_replace_callback(
				'#<img\b[^>]*>#i',
				function ( array $m ) use ( &$queue, $now ): string {
					if ( stripos( $m[0], 'gravatar.com/avatar/' ) === false ) {
						return $m[0];
					}
					$tag = preg_replace_callback(
						self::GRAVATAR_RX,
						function ( array $u ) use ( &$queue, $now ): string {
							$remote = self::normalize_avatar_url( $u[0] );
							if ( null === $remote ) {
								return $u[0];
							}
							$file = $this->avatar_file( $remote );
							if ( '' === $file ) {
								$queue[ 'avatar|' . $remote ] = true;
								return $u[0];
							}
							if ( $now - (int) @filemtime( $file ) > self::AVATAR_TTL ) {
								$queue[ 'avatar|' . $remote ] = true;
							}
							return esc_url( $this->base_url() . '/avatars/' . basename( $file ) );
						},
						$m[0]
					);
					return null === $tag ? $m[0] : $tag;
				},
				$html
			);
			$html = null === $out ? $html : $out;
		}

		if ( ! empty( $queue ) ) {
			$this->enqueue( array_keys( $queue ) );
		}
		return $html;
	}

	/* ------------------------------------------------------------------
	 * Background download
	 * ------------------------------------------------------------------ */

	/**
	 * Stored state.
	 *
	 * @return array{queue:array<int,string>,failed:array<string,array<string,mixed>>,done:array<string,int>,last_run:int}
	 */
	public function get_state(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'queue'    => array_values( array_filter( (array) ( $s['queue'] ?? array() ), 'is_string' ) ),
			'failed'   => is_array( $s['failed'] ?? null ) ? $s['failed'] : array(),
			'done'     => is_array( $s['done'] ?? null ) ? $s['done'] : array(),
			'last_run' => (int) ( $s['last_run'] ?? 0 ),
		);
	}

	/**
	 * Save state.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function save_state( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Queue jobs (`css|url`, `js|url`, `avatar|url`), skipping ones waiting out a failure back-off.
	 *
	 * @param string[] $jobs Jobs.
	 * @return int Newly queued.
	 */
	public function enqueue( array $jobs ): int {
		$state = $this->get_state();
		$now   = time();
		$added = 0;
		foreach ( array_unique( $jobs ) as $job ) {
			if ( ! self::valid_job( (string) $job ) || in_array( $job, $state['queue'], true ) || count( $state['queue'] ) >= self::MAX_QUEUE ) {
				continue;
			}
			if ( isset( $state['failed'][ $job ] ) && (int) ( $state['failed'][ $job ]['next'] ?? 0 ) > $now ) {
				continue;
			}
			$state['queue'][] = $job;
			++$added;
		}
		if ( $added > 0 ) {
			$this->save_state( $state );
			$this->schedule();
		}
		return $added;
	}

	/**
	 * Whether a job string is well formed and points at an allowed host.
	 *
	 * @param string $job Job (`type|url`).
	 * @return bool
	 */
	private static function valid_job( string $job ): bool {
		$parts = explode( '|', $job, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		if ( 'avatar' === $parts[0] ) {
			return $parts[1] === self::normalize_avatar_url( $parts[1] );
		}
		return in_array( $parts[0], array( 'css', 'js' ), true ) && $parts[1] === self::normalize_asset_url( $parts[1] );
	}

	/**
	 * Schedule the background job unless one is pending.
	 *
	 * @return void
	 */
	private function schedule(): void {
		if ( $this->scheduled || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		$this->scheduled = true;
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 5, self::CRON_HOOK );
	}

	/**
	 * Download queued jobs. Runs from WP-Cron, or directly from the admin "regenerate" button.
	 *
	 * @param int $max Maximum jobs per run (the rest are rescheduled).
	 * @return array{ok:int,failed:int,errors:array<string,string>}
	 */
	public function run_queue( $max = 30 ): array {
		$max = max( 1, (int) $max );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$state          = $this->get_state();
		$batch          = array_slice( $state['queue'], 0, $max );
		$state['queue'] = array_values( array_diff( $state['queue'], $batch ) );
		// Take the batch off the queue first so a crash mid-download cannot loop forever.
		$this->save_state( $state );

		$jobs = array();
		foreach ( $batch as $job ) {
			list( $type, $url ) = explode( '|', $job, 2 );
			$jobs[]             = array( $job, 'avatar' === $type ? $this->download_avatar( $url ) : $this->download_asset( $url, $type ) );
		}

		$result = array( 'ok' => 0, 'failed' => 0, 'errors' => array() );
		$state  = $this->get_state();
		$now    = time();
		foreach ( $jobs as list( $job, $err ) ) {
			if ( '' === $err ) {
				++$result['ok'];
				unset( $state['failed'][ $job ] );
				$state['done'][ $job ] = $now;
				continue;
			}
			++$result['failed'];
			$result['errors'][ $job ] = $err;
			$tries                    = (int) ( $state['failed'][ $job ]['tries'] ?? 0 ) + 1;
			$state['failed'][ $job ]  = array(
				'tries' => $tries,
				'error' => $err,
				'time'  => $now,
				// 10 min, 20 min, 40 min … capped at one day.
				'next'  => $now + min( DAY_IN_SECONDS, 600 * ( 2 ** min( 8, $tries - 1 ) ) ),
			);
		}
		if ( count( $state['done'] ) > self::MAX_DONE ) {
			arsort( $state['done'] );
			$state['done'] = array_slice( $state['done'], 0, self::MAX_DONE, true );
		}
		if ( count( $state['failed'] ) > 200 ) {
			$state['failed'] = array_slice( $state['failed'], -200, null, true );
		}
		$state['last_run'] = $now;
		$this->save_state( $state );

		if ( ! empty( $state['queue'] ) ) {
			$this->scheduled = false;
			$this->schedule();
		}
		if ( $result['ok'] > 0 && null !== $this->page_cache ) {
			$this->page_cache->purge_all( false );
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_external_assets_downloaded', $result );
		}
		return $result;
	}

	/**
	 * Download a CSS / JS file (and a stylesheet's fonts / images).
	 *
	 * @param string $remote Normalized URL.
	 * @param string $type   'css' or 'js'.
	 * @return string '' on success, error otherwise.
	 */
	public function download_asset( string $remote, string $type ): string {
		if ( null === self::normalize_asset_url( $remote ) || ! in_array( $type, array( 'css', 'js' ), true ) ) {
			return 'not a supported CDN URL';
		}
		$body = $this->fetch( $remote, 5242880 );
		if ( ! is_string( $body ) ) {
			return (string) $body[0];
		}
		if ( '' === trim( $body ) ) {
			return 'empty response';
		}
		// An HTML error / directory page instead of the file.
		if ( preg_match( '/^\s*<(?:!doctype|html|head|body)\b/i', $body ) ) {
			return 'response is not ' . strtoupper( $type );
		}
		if ( ! $this->ensure_dirs() ) {
			return 'cannot create ' . $this->base_dir();
		}
		if ( 'css' === $type ) {
			$body = $this->localize_css( $body, $remote );
			$body = "/* Self-hosted copy of {$remote} */\n" . $body;
		}
		return $this->write_atomic( $this->base_dir() . '/' . $type . '/' . self::asset_file_name( $remote, $type ), $body ) ? '' : 'cannot write file';
	}

	/**
	 * Point a stylesheet's url()s at local copies (CDN files) or at their absolute remote URL.
	 *
	 * @param string $css    CSS.
	 * @param string $remote Stylesheet URL.
	 * @return string
	 */
	private function localize_css( string $css, string $remote ): string {
		$count = 0;
		$out   = preg_replace_callback(
			'#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#i',
			function ( array $m ) use ( $remote, &$count ): string {
				$raw = trim( $m[2] );
				if ( '' === $raw || preg_match( '#^(?:data:|\#)#i', $raw ) ) {
					return $m[0];
				}
				$abs = class_exists( 'WPST_Font_Optimizer', false ) ? WPST_Font_Optimizer::resolve_url( $raw, $remote ) : null;
				$abs = $abs ?? ( str_starts_with( $raw, '//' ) ? 'https:' . $raw : $raw );
				if ( ! preg_match( '#^https?://#i', $abs ) ) {
					return $m[0];
				}
				$hash   = (string) strstr( $abs, '#' );
				$clean  = '' !== $hash ? substr( $abs, 0, -strlen( $hash ) ) : $abs;
				$asset  = self::normalize_asset_url( $clean );
				$name   = null !== $asset ? self::sub_file_name( $asset ) : '';
				if ( '' !== $name && ++$count <= self::MAX_SUBFILES && '' === $this->download_sub( $asset, $name ) ) {
					return 'url(' . $m[1] . '../files/' . $name . $hash . $m[1] . ')';
				}
				return 'url(' . $m[1] . $abs . $m[1] . ')';
			},
			$css
		);
		if ( null === $out ) {
			return $css;
		}
		// @import of a relative file would now resolve against our folder: make it absolute.
		$out2 = preg_replace_callback(
			'#@import\s+(["\'])([^"\']+)\1#i',
			static function ( array $m ) use ( $remote ): string {
				$abs = class_exists( 'WPST_Font_Optimizer', false ) ? WPST_Font_Optimizer::resolve_url( $m[2], $remote ) : null;
				return null === $abs ? $m[0] : '@import ' . $m[1] . $abs . $m[1];
			},
			$out
		);
		return null === $out2 ? $out : $out2;
	}

	/**
	 * Download one font / image referenced by a stylesheet (skips files already present).
	 *
	 * @param string $remote Normalized URL.
	 * @param string $name   Local file name.
	 * @return string '' on success, error otherwise.
	 */
	private function download_sub( string $remote, string $name ): string {
		$path = $this->base_dir() . '/files/' . $name;
		if ( is_file( $path ) && filesize( $path ) > 0 ) {
			return '';
		}
		$body = $this->fetch( $remote, 10485760 );
		if ( ! is_string( $body ) || '' === $body ) {
			return is_string( $body ) ? 'empty file' : (string) $body[0];
		}
		return $this->write_atomic( $path, $body ) ? '' : 'cannot write file';
	}

	/**
	 * Download one Gravatar image (replacing an older copy).
	 *
	 * @param string $remote Normalized avatar URL.
	 * @return string '' on success, error otherwise.
	 */
	public function download_avatar( string $remote ): string {
		if ( null === self::normalize_avatar_url( $remote ) ) {
			return 'not a Gravatar URL';
		}
		$body = $this->fetch( $remote, 1048576 );
		if ( ! is_string( $body ) ) {
			return (string) $body[0];
		}
		$ext = self::image_ext( $body );
		if ( '' === $ext ) {
			return 'response is not an image';
		}
		if ( ! $this->ensure_dirs() ) {
			return 'cannot create ' . $this->base_dir();
		}
		$old  = $this->avatar_file( $remote );
		$path = $this->base_dir() . '/avatars/' . md5( $remote ) . '.' . $ext;
		if ( ! $this->write_atomic( $path, $body ) ) {
			return 'cannot write file';
		}
		if ( '' !== $old && $old !== $path ) {
			wp_delete_file( $old );
		}
		return '';
	}

	/**
	 * Image extension from magic bytes, or ''.
	 *
	 * @param string $bytes File content.
	 * @return string
	 */
	public static function image_ext( string $bytes ): string {
		if ( str_starts_with( $bytes, "\x89PNG" ) ) {
			return 'png';
		}
		if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			return 'jpg';
		}
		if ( str_starts_with( $bytes, 'GIF8' ) ) {
			return 'gif';
		}
		if ( str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'webp';
		}
		return '';
	}

	/**
	 * GET a URL.
	 *
	 * @param string $url       URL.
	 * @param int    $max_bytes Size limit.
	 * @return string|array{0:string} Body, or a one-element array holding the error.
	 */
	private function fetch( string $url, int $max_bytes ) {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return array( 'HTTP API unavailable' );
		}
		$resp = wp_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 3,
				'user-agent'          => self::USER_AGENT,
				'limit_response_size' => $max_bytes,
			)
		);
		if ( is_wp_error( $resp ) ) {
			return array( $resp->get_error_message() . ' (' . $url . ')' );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 200 !== $code ) {
			return array( 'HTTP ' . $code . ' (' . $url . ')' );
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
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return false;
		}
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
	 * Create the storage folders, plus an .htaccess for long caching and cross-origin fonts.
	 *
	 * @return bool
	 */
	private function ensure_dirs(): bool {
		$base = $this->base_dir();
		foreach ( array( 'css', 'js', 'files', 'avatars' ) as $sub ) {
			$dir = $base . '/' . $sub;
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return false;
			}
		}
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			@file_put_contents(
				$base . '/.htaccess',
				"# WP Super Toolkit: self-hosted CSS, JS and avatars\n<IfModule mod_headers.c>\n\t<FilesMatch \"\\.(woff2?|ttf|otf|eot|svg)$\">\n\t\tHeader set Access-Control-Allow-Origin \"*\"\n\t</FilesMatch>\n\t<FilesMatch \"\\.(css|js|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|avif)$\">\n\t\tHeader set Cache-Control \"public, max-age=2592000\"\n\t</FilesMatch>\n</IfModule>\n<IfModule mod_mime.c>\n\tAddType font/woff2 .woff2\n\tAddType font/woff .woff\n</IfModule>\n"
			);
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			@file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return true;
	}

	/* ------------------------------------------------------------------
	 * Admin: status, clear, regenerate
	 * ------------------------------------------------------------------ */

	/**
	 * Summary for the settings page.
	 *
	 * @return array{css:int,js:int,avatars:int,bytes:int,queued:int,failed:array<string,array<string,mixed>>,last_run:int}
	 */
	public function get_stats(): array {
		$state = $this->get_state();
		$base  = $this->base_dir();
		$count = array();
		$bytes = 0;
		foreach ( array( 'css', 'js', 'files', 'avatars' ) as $sub ) {
			$files         = array_filter( glob( $base . '/' . $sub . '/*' ) ?: array(), static fn( $f ) => ! str_ends_with( $f, '.tmp' ) );
			$count[ $sub ] = count( $files );
			foreach ( $files as $f ) {
				$bytes += (int) @filesize( $f );
			}
		}
		return array(
			'css'      => $count['css'],
			'js'       => $count['js'],
			'avatars'  => $count['avatars'],
			'bytes'    => $bytes,
			'queued'   => count( $state['queue'] ),
			'failed'   => $state['failed'],
			'last_run' => $state['last_run'],
		);
	}

	/**
	 * Delete local files in the given folders.
	 *
	 * @return int Files deleted.
	 */
	private function delete_files(): int {
		$deleted = 0;
		foreach ( array( 'css', 'js', 'files', 'avatars' ) as $sub ) {
			foreach ( glob( $this->base_dir() . '/' . $sub . '/*' ) ?: array() as $f ) {
				if ( is_file( $f ) && ( wp_delete_file( $f ) || ! file_exists( $f ) ) ) {
					++$deleted;
				}
			}
		}
		return $deleted;
	}

	/**
	 * Delete every local copy and forget the queue; pages fall back to the original URLs.
	 *
	 * @return int Files deleted.
	 */
	public function clear(): int {
		$deleted = $this->delete_files();
		delete_option( self::OPTION );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		if ( null !== $this->page_cache ) {
			$this->page_cache->purge_all( false );
		}
		return $deleted;
	}

	/**
	 * Re-download every file seen so far (and anything queued or failed), right now.
	 *
	 * @return array{ok:int,failed:int,errors:array<string,string>,total:int}
	 */
	public function regenerate(): array {
		$state = $this->get_state();
		$jobs  = array_values( array_unique( array_merge( $state['queue'], array_map( 'strval', array_keys( $state['done'] ) ), array_map( 'strval', array_keys( $state['failed'] ) ) ) ) );
		$this->delete_files();
		$this->save_state(
			array(
				'queue'    => array_slice( $jobs, 0, self::MAX_QUEUE ),
				'failed'   => array(),
				'done'     => array(),
				'last_run' => $state['last_run'],
			)
		);
		if ( empty( $jobs ) ) {
			if ( null !== $this->page_cache ) {
				$this->page_cache->purge_all( false );
			}
			return array( 'ok' => 0, 'failed' => 0, 'errors' => array(), 'total' => 0 );
		}
		$res          = $this->run_queue( self::MAX_QUEUE );
		$res['total'] = min( count( $jobs ), self::MAX_QUEUE );
		if ( 0 === $res['ok'] && null !== $this->page_cache ) {
			$this->page_cache->purge_all( false );
		}
		return $res;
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
