<?php
/**
 * Self-host Google Fonts.
 *
 * Finds Google Fonts stylesheets in the page (`<link href="https://fonts.googleapis.com/css…">`,
 * `@import` inside inline `<style>`, and inline `@font-face` rules pointing at fonts.gstatic.com),
 * downloads the CSS and every font file into `uploads/wpst-fonts/`, forces `font-display: swap`,
 * and rewrites the page to the local copies. Preconnect / DNS prefetch hints for the Google font
 * hosts are dropped once nothing on the page loads from them any more.
 *
 * Downloads never run inside a visitor's page request: an unknown stylesheet is queued, the page
 * keeps the original Google URL, and a background WP-Cron job fetches it. Only a stylesheet whose
 * every font file arrived is ever used, so a failed or partial download simply leaves Google's
 * URL in place. When new fonts become available the page cache is purged so cached pages switch
 * over too.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Google_Fonts {

	const OPTION     = 'wpst_google_fonts_state';
	const CRON_HOOK  = 'wpst_google_fonts_download';
	const DIR_NAME   = 'wpst-fonts';
	const MAX_QUEUE  = 50;
	const MAX_FONTS  = 400;
	const MAX_DONE   = 200;
	const CSS_HOST   = 'fonts.googleapis.com';
	const FONT_HOST  = 'fonts.gstatic.com';
	// Google picks the font format by User-Agent: a current Chrome UA gets woff2.
	const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

	/**
	 * Page cache (purged once new fonts are ready).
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
	 * Whether rewriting should run on this site right now.
	 *
	 * @param array<string, mixed> $settings Performance settings.
	 * @return bool
	 */
	public static function is_active( array $settings ): bool {
		$on = ! empty( $settings['self_host_google_fonts'] ) && '' === self::conflicting_plugin();
		return function_exists( 'apply_filters' ) ? (bool) apply_filters( 'wpst_self_host_google_fonts', $on ) : $on;
	}

	/**
	 * Name of an active plugin that already handles Google Fonts, or ''.
	 *
	 * @return string
	 */
	public static function conflicting_plugin(): string {
		if ( class_exists( 'WPST_Loader', false ) ) {
			$optimizer = WPST_Loader::active_optimizer_plugin();
			if ( '' !== $optimizer ) {
				return $optimizer;
			}
		}
		if ( defined( 'OMGF_PLUGIN_FILE' ) || defined( 'OMGF_PLUGIN_DIR' ) || class_exists( 'OMGF\\Plugin', false ) ) {
			return 'OMGF';
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Front end: rewrite the page
	 * ------------------------------------------------------------------ */

	/**
	 * Rewrite Google Fonts references in a page to local copies where they exist; queue the rest.
	 * Never throws and never removes a reference that has no local replacement.
	 *
	 * @param string $html HTML document.
	 * @return string
	 */
	public function rewrite_html( string $html ): string {
		if ( stripos( $html, self::CSS_HOST ) === false && stripos( $html, self::FONT_HOST ) === false ) {
			return $html;
		}
		$queue = array( 'css' => array(), 'font' => array() );

		// 1. <link href="https://fonts.googleapis.com/css…"> (stylesheet, preload as=style, noscript copies).
		$out = preg_replace_callback(
			'#<link\b[^>]*>#i',
			function ( array $m ) use ( &$queue ): string {
				$tag = $m[0];
				if ( ( stripos( $tag, self::CSS_HOST ) === false && stripos( $tag, self::FONT_HOST ) === false ) || ! preg_match( '/\bhref=(["\'])([^"\']+)\1/i', $tag, $hm ) ) {
					return $tag;
				}
				if ( preg_match( '/\brel=["\']?(?:preconnect|dns-prefetch)/i', $tag ) ) {
					return $tag;
				}
				// <link rel="preload" as="font" href="https://fonts.gstatic.com/…">: point it at the local file once present.
				$font = self::normalize_font_url( $hm[2] );
				if ( null !== $font ) {
					$name = self::font_file_name( $font );
					if ( ! is_file( $this->base_dir() . '/fonts/' . $name ) ) {
						return $tag;
					}
					return str_replace( $hm[0], 'href=' . $hm[1] . esc_url( $this->base_url() . '/fonts/' . $name ) . $hm[1], $tag );
				}
				$remote = self::normalize_css_url( $hm[2] );
				if ( null === $remote ) {
					return $tag;
				}
				$local = $this->local_css_url( $remote );
				if ( null === $local ) {
					$queue['css'][] = $remote;
					return $tag;
				}
				return str_replace( $hm[0], 'href=' . $hm[1] . esc_url( $local ) . $hm[1], $tag );
			},
			$html
		);
		$html = null === $out ? $html : $out;

		// 2. Inline <style>: @import of Google CSS and @font-face rules pointing at fonts.gstatic.com.
		$out = preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style>)#is',
			function ( array $m ) use ( &$queue ): string {
				$css = $m[2];
				if ( stripos( $css, self::CSS_HOST ) === false && stripos( $css, self::FONT_HOST ) === false ) {
					return $m[0];
				}
				return $m[1] . $this->rewrite_inline_css( $css, $queue ) . $m[3];
			},
			$html
		);
		$html = null === $out ? $html : $out;

		// 3. Hints for the Google hosts are useless once nothing loads from them.
		$html = $this->strip_google_hints( $html );

		if ( ! empty( $queue['css'] ) || ! empty( $queue['font'] ) ) {
			$this->enqueue( $queue['css'], $queue['font'] );
		}
		return $html;
	}

	/**
	 * Rewrite one inline stylesheet.
	 *
	 * @param string                                    $css   CSS.
	 * @param array{css:array<int,string>,font:array<int,string>} $queue Queue collector.
	 * @return string
	 */
	private function rewrite_inline_css( string $css, array &$queue ): string {
		$out = preg_replace_callback(
			// Google URLs contain ";" (wght@400;700), so quoted URLs are matched up to their closing quote.
			'#@import\s+(?:url\(\s*(["\']?)(.*?)\1\s*\)|(["\'])(.*?)\3)([^;]*);#i',
			function ( array $m ) use ( &$queue ): string {
				$remote = self::normalize_css_url( '' !== $m[2] ? $m[2] : (string) ( $m[4] ?? '' ) );
				if ( null === $remote ) {
					return $m[0];
				}
				$local = $this->local_css_url( $remote );
				if ( null === $local ) {
					$queue['css'][] = $remote;
					return $m[0];
				}
				return '@import url("' . $local . '")' . ( $m[5] ?? '' ) . ';';
			},
			$css
		);
		$css = null === $out ? $css : $out;

		if ( stripos( $css, self::FONT_HOST ) === false ) {
			return $css;
		}
		$changed = false;
		$out     = preg_replace_callback(
			'#url\(\s*(["\']?)((?:https?:)?//fonts\.gstatic\.com/[^"\')\s]+)\1\s*\)#i',
			function ( array $m ) use ( &$queue, &$changed ): string {
				$remote = self::normalize_font_url( $m[2] );
				if ( null === $remote ) {
					return $m[0];
				}
				$file = $this->base_dir() . '/fonts/' . self::font_file_name( $remote );
				if ( ! is_file( $file ) ) {
					$queue['font'][] = $remote;
					return $m[0];
				}
				$changed = true;
				return 'url(' . $this->base_url() . '/fonts/' . self::font_file_name( $remote ) . ')';
			},
			$css
		);
		if ( null === $out ) {
			return $css;
		}
		return $changed ? self::ensure_font_display( $out ) : $out;
	}

	/**
	 * Remove preconnect / dns-prefetch / preload hints to Google font hosts when the page no longer
	 * loads anything from them.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public function strip_google_hints( string $html ): string {
		$hint_rx = '#<link\b(?=[^>]*\brel=["\']?(?:preconnect|dns-prefetch)\b)(?=[^>]*\bhref=["\']?(?:https?:)?//(?:fonts\.googleapis\.com|fonts\.gstatic\.com))[^>]*>\s*#i';
		$without = preg_replace( $hint_rx, '', $html );
		if ( null === $without || $without === $html ) {
			return $html;
		}
		// Anything left that still loads from Google (an unresolved stylesheet, a font URL, a script) keeps the hints.
		if ( preg_match( '#fonts\.(?:googleapis|gstatic)\.com#i', $without ) ) {
			return $html;
		}
		return $without;
	}

	/**
	 * Canonical https URL for a Google Fonts stylesheet, or null when it is not one.
	 *
	 * @param string $url Raw URL (may be HTML-encoded or protocol-relative).
	 * @return string|null
	 */
	public static function normalize_css_url( string $url ): ?string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5 ) );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || self::CSS_HOST !== strtolower( $p['host'] ) ) {
			return null;
		}
		$path = (string) ( $p['path'] ?? '' );
		if ( ! preg_match( '#^/(?:css2?|icon)$#', $path ) || empty( $p['query'] ) ) {
			return null;
		}
		return 'https://' . self::CSS_HOST . $path . '?' . $p['query'];
	}

	/**
	 * Canonical https URL for a font file on fonts.gstatic.com, or null.
	 *
	 * @param string $url Raw URL.
	 * @return string|null
	 */
	public static function normalize_font_url( string $url ): ?string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5 ) );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || self::FONT_HOST !== strtolower( $p['host'] ) || empty( $p['path'] ) ) {
			return null;
		}
		return 'https://' . self::FONT_HOST . $p['path'] . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	/**
	 * Local URL for a stylesheet already downloaded, or null.
	 *
	 * @param string $remote Normalized Google CSS URL.
	 * @return string|null
	 */
	public function local_css_url( string $remote ): ?string {
		$name = self::css_file_name( $remote );
		if ( ! is_file( $this->base_dir() . '/css/' . $name ) ) {
			return null;
		}
		return $this->base_url() . '/css/' . $name;
	}

	/**
	 * File name for a stylesheet.
	 *
	 * @param string $remote Normalized CSS URL.
	 * @return string
	 */
	public static function css_file_name( string $remote ): string {
		return substr( md5( $remote ), 0, 16 ) . '.css';
	}

	/**
	 * File name for a font file: readable stem plus a hash of the full URL.
	 *
	 * @param string $remote Normalized font URL.
	 * @param string $format Optional format() hint from the CSS.
	 * @return string
	 */
	public static function font_file_name( string $remote, string $format = '' ): string {
		$path = (string) wp_parse_url( $remote, PHP_URL_PATH );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'woff2', 'woff', 'ttf', 'otf', 'eot', 'svg' ), true ) ) {
			$map = array( 'woff2' => 'woff2', 'woff' => 'woff', 'truetype' => 'ttf', 'opentype' => 'otf', 'embedded-opentype' => 'eot', 'svg' => 'svg' );
			$ext = $map[ strtolower( $format ) ] ?? 'woff2';
		}
		// /s/roboto/v30/KFOmCnqEu92Fr1Mu4mxK.woff2 -> roboto
		$parts = array_values( array_filter( explode( '/', $path ) ) );
		$stem  = isset( $parts[0], $parts[1] ) && 's' === $parts[0] ? $parts[1] : 'font';
		$stem  = substr( (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( $stem ) ), 0, 40 );
		return ( '' !== $stem ? $stem : 'font' ) . '-' . substr( md5( $remote ), 0, 12 ) . '.' . $ext;
	}

	/**
	 * Force `font-display: swap` on every @font-face rule.
	 *
	 * @param string $css CSS.
	 * @return string
	 */
	public static function ensure_font_display( string $css ): string {
		$out = preg_replace_callback(
			'#@font-face\s*\{([^}]*)\}#i',
			static function ( array $m ): string {
				$body = $m[1];
				if ( preg_match( '/font-display\s*:/i', $body ) ) {
					$body = (string) preg_replace( '/font-display\s*:\s*[a-z-]+/i', 'font-display: swap', $body );
				} else {
					$body = rtrim( $body );
					$body = $body . ( '' !== $body && ! str_ends_with( $body, ';' ) ? ';' : '' ) . "\n  font-display: swap;\n";
				}
				return '@font-face {' . $body . '}';
			},
			$css
		);
		return null === $out ? $css : $out;
	}

	/* ------------------------------------------------------------------
	 * Queue & background download
	 * ------------------------------------------------------------------ */

	/**
	 * Stored state.
	 *
	 * @return array{queue:array{css:array<int,string>,font:array<int,string>},failed:array<string,array<string,mixed>>,done:array<string,int>,last_run:int}
	 */
	public function get_state(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'queue'    => array(
				'css'  => array_values( array_filter( (array) ( $s['queue']['css'] ?? array() ), 'is_string' ) ),
				'font' => array_values( array_filter( (array) ( $s['queue']['font'] ?? array() ), 'is_string' ) ),
			),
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
	 * Queue stylesheets / font files for download (skipping ones waiting out a failure back-off).
	 *
	 * @param array<int, string> $css   Normalized CSS URLs.
	 * @param array<int, string> $fonts Normalized font URLs.
	 * @return int Number newly queued.
	 */
	public function enqueue( array $css, array $fonts = array() ): int {
		$state = $this->get_state();
		$now   = time();
		$added = 0;
		foreach ( array( 'css' => $css, 'font' => $fonts ) as $type => $urls ) {
			foreach ( array_unique( $urls ) as $url ) {
				if ( in_array( $url, $state['queue'][ $type ], true ) || count( $state['queue'][ $type ] ) >= self::MAX_QUEUE ) {
					continue;
				}
				if ( isset( $state['failed'][ $url ] ) && (int) ( $state['failed'][ $url ]['next'] ?? 0 ) > $now ) {
					continue;
				}
				$state['queue'][ $type ][] = $url;
				++$added;
			}
		}
		if ( $added > 0 ) {
			$this->save_state( $state );
			$this->schedule();
		}
		return $added;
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
	 * Download everything queued. Runs from WP-Cron, or directly from the admin "regenerate" button.
	 *
	 * @param int $max_css Maximum stylesheets per run (the rest are rescheduled).
	 * @return array{ok:int,failed:int,errors:array<string,string>}
	 */
	public function run_queue( $max_css = 10 ): array {
		$max_css = max( 1, (int) $max_css );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$state  = $this->get_state();
		$result = array( 'ok' => 0, 'failed' => 0, 'errors' => array() );

		$css_batch  = array_slice( $state['queue']['css'], 0, $max_css );
		$font_batch = array_slice( $state['queue']['font'], 0, self::MAX_FONTS );
		$state['queue']['css']  = array_values( array_diff( $state['queue']['css'], $css_batch ) );
		$state['queue']['font'] = array_values( array_diff( $state['queue']['font'], $font_batch ) );
		// Take the batch off the queue first so a crash mid-download cannot loop forever.
		$this->save_state( $state );

		$jobs = array();
		foreach ( $css_batch as $url ) {
			$jobs[] = array( $url, $this->download_css( $url ) );
		}
		foreach ( $font_batch as $url ) {
			$err    = $this->download_font( $url );
			$jobs[] = array( $url, $err );
		}

		$state = $this->get_state();
		$now   = time();
		foreach ( $jobs as list( $url, $err ) ) {
			if ( '' === $err ) {
				++$result['ok'];
				unset( $state['failed'][ $url ] );
				$state['done'][ $url ] = $now;
				continue;
			}
			++$result['failed'];
			$result['errors'][ $url ] = $err;
			$tries                    = (int) ( $state['failed'][ $url ]['tries'] ?? 0 ) + 1;
			$state['failed'][ $url ]  = array(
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
		if ( count( $state['failed'] ) > self::MAX_DONE ) {
			$state['failed'] = array_slice( $state['failed'], -self::MAX_DONE, null, true );
		}
		$state['last_run'] = $now;
		$this->save_state( $state );

		if ( ! empty( $state['queue']['css'] ) || ! empty( $state['queue']['font'] ) ) {
			$this->scheduled = false;
			$this->schedule();
		}

		// Cached pages still point at Google: regenerate them now that local copies exist.
		if ( $result['ok'] > 0 && null !== $this->page_cache ) {
			$this->page_cache->purge_all( false );
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpst_google_fonts_downloaded', $result );
		}
		return $result;
	}

	/**
	 * Fetch a Google stylesheet and all its fonts; write the local CSS only when every font arrived.
	 *
	 * @param string $remote Normalized CSS URL.
	 * @return string '' on success, error message otherwise.
	 */
	public function download_css( string $remote ): string {
		if ( null === self::normalize_css_url( $remote ) ) {
			return 'not a Google Fonts URL';
		}
		$body = $this->fetch( $remote, 1048576 );
		if ( ! is_string( $body ) || '' === $body ) {
			return is_string( $body ) ? 'empty response' : (string) $body[0];
		}
		if ( stripos( $body, '@font-face' ) === false ) {
			return 'response has no @font-face';
		}
		if ( ! $this->ensure_dirs() ) {
			return 'cannot create ' . $this->base_dir();
		}

		$errors = array();
		$count  = 0;
		$css    = preg_replace_callback(
			'#url\(\s*(["\']?)([^"\')\s]+)\1\s*\)(\s*format\(\s*["\']?([a-z0-9-]+)["\']?\s*\))?#i',
			function ( array $m ) use ( &$errors, &$count ): string {
				$font = self::normalize_font_url( $m[2] );
				if ( null === $font ) {
					$errors[] = 'unexpected font host: ' . $m[2];
					return $m[0];
				}
				if ( ++$count > self::MAX_FONTS ) {
					$errors[] = 'too many font files';
					return $m[0];
				}
				$format = (string) ( $m[4] ?? '' );
				$err    = $this->download_font( $font, $format );
				if ( '' !== $err ) {
					$errors[] = $err;
					return $m[0];
				}
				return 'url(../fonts/' . self::font_file_name( $font, $format ) . ')' . ( $m[3] ?? '' );
			},
			$body
		);
		if ( null === $css ) {
			return 'could not parse stylesheet';
		}
		if ( ! empty( $errors ) ) {
			return implode( '; ', array_slice( array_unique( $errors ), 0, 3 ) );
		}
		$css = "/* Self-hosted copy of {$remote} */\n" . self::ensure_font_display( $css );
		return $this->write_atomic( $this->base_dir() . '/css/' . self::css_file_name( $remote ), $css ) ? '' : 'cannot write stylesheet';
	}

	/**
	 * Download one font file (skips files already present).
	 *
	 * @param string $remote Normalized font URL.
	 * @param string $format Optional format() hint.
	 * @return string '' on success, error otherwise.
	 */
	public function download_font( string $remote, string $format = '' ): string {
		if ( null === self::normalize_font_url( $remote ) ) {
			return 'not a Google font URL';
		}
		$path = $this->base_dir() . '/fonts/' . self::font_file_name( $remote, $format );
		if ( is_file( $path ) && filesize( $path ) > 0 ) {
			return '';
		}
		if ( ! $this->ensure_dirs() ) {
			return 'cannot create ' . $this->base_dir();
		}
		$body = $this->fetch( $remote, 10485760 );
		if ( ! is_string( $body ) || '' === $body ) {
			return is_string( $body ) ? 'empty font file: ' . $remote : (string) $body[0];
		}
		return $this->write_atomic( $path, $body ) ? '' : 'cannot write font file';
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
				'redirection'         => 2,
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
	 * Create the storage folders, plus an .htaccess that lets a CDN or another origin load the fonts.
	 *
	 * @return bool
	 */
	private function ensure_dirs(): bool {
		$base = $this->base_dir();
		foreach ( array( $base . '/css', $base . '/fonts' ) as $dir ) {
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return false;
			}
		}
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			@file_put_contents(
				$base . '/.htaccess',
				"# WP Super Toolkit: self-hosted Google Fonts\n<IfModule mod_headers.c>\n\t<FilesMatch \"\\.(woff2?|ttf|otf|eot|svg)$\">\n\t\tHeader set Access-Control-Allow-Origin \"*\"\n\t</FilesMatch>\n\t<FilesMatch \"\\.(css|woff2?|ttf|otf|eot|svg)$\">\n\t\tHeader set Cache-Control \"public, max-age=31536000\"\n\t</FilesMatch>\n</IfModule>\n<IfModule mod_mime.c>\n\tAddType font/woff2 .woff2\n\tAddType font/woff .woff\n</IfModule>\n"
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
	 * @return array{css:int,fonts:int,bytes:int,queued:int,failed:array<string,array<string,mixed>>,last_run:int,dir:string}
	 */
	public function get_stats(): array {
		$state = $this->get_state();
		$base  = $this->base_dir();
		$css   = glob( $base . '/css/*.css' ) ?: array();
		$fonts = glob( $base . '/fonts/*' ) ?: array();
		$fonts = array_filter( $fonts, static fn( $f ) => ! str_ends_with( $f, '.tmp' ) );
		$bytes = 0;
		foreach ( array_merge( $css, $fonts ) as $f ) {
			$bytes += (int) @filesize( $f );
		}
		return array(
			'css'      => count( $css ),
			'fonts'    => count( $fonts ),
			'bytes'    => $bytes,
			'queued'   => count( $state['queue']['css'] ) + count( $state['queue']['font'] ),
			'failed'   => $state['failed'],
			'last_run' => $state['last_run'],
			'dir'      => $base,
		);
	}

	/**
	 * Delete every local copy and forget the queue; pages fall back to Google until re-downloaded.
	 *
	 * @return int Files deleted.
	 */
	public function clear(): int {
		$deleted = 0;
		$base    = $this->base_dir();
		foreach ( array( 'css', 'fonts' ) as $sub ) {
			foreach ( glob( $base . '/' . $sub . '/*' ) ?: array() as $f ) {
				if ( is_file( $f ) && ( wp_delete_file( $f ) || ! file_exists( $f ) ) ) {
					++$deleted;
				}
			}
		}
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
	 * Re-download every stylesheet seen so far (and anything queued or failed), right now.
	 *
	 * @return array{ok:int,failed:int,errors:array<string,string>,total:int}
	 */
	public function regenerate(): array {
		$state = $this->get_state();
		$css   = $state['queue']['css'];
		$fonts = $state['queue']['font'];
		foreach ( array_merge( array_keys( $state['done'] ), array_keys( $state['failed'] ) ) as $url ) {
			$url = (string) $url;
			if ( null !== self::normalize_css_url( $url ) ) {
				$css[] = $url;
			} elseif ( null !== self::normalize_font_url( $url ) ) {
				$fonts[] = $url;
			}
		}
		$css   = array_values( array_unique( $css ) );
		$fonts = array_values( array_unique( $fonts ) );

		// Start from empty folders so changed Google files are picked up.
		$base = $this->base_dir();
		foreach ( array( 'css', 'fonts' ) as $sub ) {
			foreach ( glob( $base . '/' . $sub . '/*' ) ?: array() as $f ) {
				if ( is_file( $f ) ) {
					wp_delete_file( $f );
				}
			}
		}
		$this->save_state(
			array(
				'queue'    => array( 'css' => array_slice( $css, 0, self::MAX_QUEUE ), 'font' => array_slice( $fonts, 0, self::MAX_FONTS ) ),
				'failed'   => array(),
				'done'     => array(),
				'last_run' => $state['last_run'],
			)
		);
		if ( empty( $css ) && empty( $fonts ) ) {
			if ( null !== $this->page_cache ) {
				$this->page_cache->purge_all( false );
			}
			return array( 'ok' => 0, 'failed' => 0, 'errors' => array(), 'total' => 0 );
		}
		$res          = $this->run_queue( self::MAX_QUEUE );
		$res['total'] = count( $css ) + count( $fonts );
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
		$up = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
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
