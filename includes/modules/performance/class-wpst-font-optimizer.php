<?php
/**
 * Font loading: "system fonts first" (font-display: swap everywhere) and automatic font preload.
 *
 * - Font display swap: every `@font-face` in inline `<style>` tags and in the site's own
 *   stylesheets gets `font-display: swap` (missing, `auto` or `block` values are replaced), so
 *   text shows in a system font right away and switches once the web font arrives. Icon fonts
 *   (Font Awesome, dashicons, …) are left alone: swapping them would flash raw glyph codes.
 *   A local stylesheet that needs the change is copied into `cache/wpst-min/css/` (relative
 *   `url()`s made absolute) and the page points at the copy; the original file is never edited.
 * - Auto preload: the regular (400, normal, Latin) woff2 face of the first few text font
 *   families found in the page's inline and local CSS is preloaded, so the browser does not
 *   wait for the stylesheet before fetching it.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Font loading optimizations (stateless; driven by WPST_HTML_Optimizer).
 */
class WPST_Font_Optimizer {

	/** Largest local stylesheet that is inspected. */
	const MAX_CSS_BYTES = 2097152;

	/** Default number of auto-preloaded fonts. */
	const DEFAULT_PRELOADS = 2;

	/**
	 * Cache dir for rewritten stylesheets.
	 *
	 * @var string
	 */
	private string $css_dir;

	/**
	 * Cache URL for rewritten stylesheets.
	 *
	 * @var string
	 */
	private string $css_url;

	/**
	 * Constructor.
	 *
	 * @param string $css_dir Directory for rewritten stylesheet copies.
	 * @param string $css_url URL of that directory.
	 */
	public function __construct( string $css_dir, string $css_url ) {
		$this->css_dir = rtrim( $css_dir, '/\\' );
		$this->css_url = rtrim( $css_url, '/' );
	}

	/**
	 * Whether a font family is an icon font (never swapped or preloaded).
	 *
	 * @param string $family Font family name (quotes allowed).
	 * @return bool
	 */
	public static function is_icon_font( string $family ): bool {
		$rx = '/awesome|icon|dashicons|eicons|genericons|fontello|icomoon|glyph|ionic|material\s*symbols|themify|linearicons|feather|etmodules|elusive|simple-line|woocommerce|star|flaticon|socicon|wpzoom|fa-?(?:solid|regular|brands|light|duotone)|bootstrap-icons|swiper|slick|revicons|fl-?builder/i';
		$on = (bool) preg_match( $rx, $family );
		return function_exists( 'apply_filters' ) ? (bool) apply_filters( 'wpst_is_icon_font', $on, $family ) : $on;
	}

	/**
	 * Add / force `font-display: swap` in every non-icon `@font-face` block of a stylesheet.
	 *
	 * @param string $css CSS.
	 * @return string
	 */
	public static function swap_font_display( string $css ): string {
		if ( stripos( $css, '@font-face' ) === false ) {
			return $css;
		}
		$out = preg_replace_callback(
			'#@font-face\s*\{([^{}]*)\}#i',
			static function ( array $m ): string {
				$body   = $m[1];
				$family = preg_match( '/font-family\s*:\s*([^;]+)/i', $body, $fm ) ? $fm[1] : '';
				if ( self::is_icon_font( $family ) ) {
					return $m[0];
				}
				if ( preg_match( '/font-display\s*:\s*([a-z-]+)/i', $body, $dm ) ) {
					if ( in_array( strtolower( $dm[1] ), array( 'swap', 'fallback', 'optional' ), true ) ) {
						return $m[0];
					}
					return '@font-face{' . preg_replace( '/font-display\s*:\s*[a-z-]+/i', 'font-display:swap', $body, 1 ) . '}';
				}
				return '@font-face{' . rtrim( rtrim( $body ), ';' ) . ';font-display:swap}';
			},
			$css
		);
		return null === $out ? $css : $out;
	}

	/**
	 * Make relative `url()`s root-relative against the stylesheet URL, so the moved copy still
	 * finds them (on the site or, after the CDN rewrite, on the CDN host).
	 *
	 * @param string $css      CSS.
	 * @param string $base_url Absolute stylesheet URL.
	 * @return string
	 */
	public static function absolutize_urls( string $css, string $base_url ): string {
		$out = preg_replace_callback(
			'#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#i',
			static function ( array $m ) use ( $base_url ): string {
				$abs = self::resolve_url( trim( $m[2] ), $base_url );
				if ( null === $abs ) {
					return $m[0];
				}
				$abs = (string) preg_replace( '#^https?://[^/]+#i', '', $abs );
				return 'url(' . $m[1] . $abs . $m[1] . ')';
			},
			$css
		);
		return null === $out ? $css : $out;
	}

	/**
	 * Resolve a URL found in a stylesheet against the stylesheet's URL. Null when it needs no change.
	 *
	 * @param string $url      URL as written.
	 * @param string $base_url Absolute stylesheet URL.
	 * @return string|null
	 */
	public static function resolve_url( string $url, string $base_url ): ?string {
		if ( '' === $url || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $url ) ) {
			return null;
		}
		$parts = parse_url( $base_url );
		if ( empty( $parts['host'] ) ) {
			return null;
		}
		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( str_starts_with( $url, '/' ) ) {
			return $origin . $url;
		}
		$dir  = (string) ( $parts['path'] ?? '/' );
		$dir  = substr( $dir, 0, (int) strrpos( $dir, '/' ) + 1 );
		$path = $dir . $url;
		// Collapse ./ and ../ segments (query / hash stay on the last segment).
		$suffix = '';
		if ( preg_match( '/^([^?#]*)([?#].*)$/', $path, $qm ) ) {
			$path   = $qm[1];
			$suffix = $qm[2];
		}
		$out = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '..' === $seg ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
			} elseif ( '.' !== $seg ) {
				$out[] = $seg;
			}
		}
		return $origin . implode( '/', $out ) . $suffix;
	}

	/**
	 * Local file path for a site URL (or root-relative path), '' when it is not a local file.
	 *
	 * @param string $url      URL.
	 * @param string $site_url Site URL.
	 * @param string $abspath  Site root.
	 * @return string
	 */
	public static function local_path( string $url, string $site_url, string $abspath ): string {
		$clean = strtok( $url, '?#' ) ?: $url;
		$host  = (string) parse_url( $site_url, PHP_URL_HOST );
		if ( str_starts_with( $clean, '//' ) ) {
			$clean = 'https:' . $clean;
		}
		if ( preg_match( '#^https?://([^/]+)(/.*)?$#i', $clean, $m ) ) {
			if ( strcasecmp( $m[1], $host ) !== 0 ) {
				return '';
			}
			$site_path = rtrim( (string) parse_url( $site_url, PHP_URL_PATH ), '/' );
			$path      = (string) ( $m[2] ?? '/' );
			if ( '' !== $site_path && ! str_starts_with( $path, $site_path . '/' ) ) {
				return '';
			}
			$rel = substr( $path, strlen( $site_path ) );
		} elseif ( str_starts_with( $clean, '/' ) ) {
			$rel = $clean;
		} else {
			return '';
		}
		$rel = rawurldecode( $rel );
		if ( str_contains( $rel, '..' ) ) {
			return '';
		}
		return rtrim( $abspath, '/\\' ) . $rel;
	}

	/**
	 * Absolute URL for a stylesheet href (root-relative → site origin).
	 *
	 * @param string $href     Href.
	 * @param string $site_url Site URL.
	 * @return string
	 */
	private static function absolute_href( string $href, string $site_url ): string {
		if ( str_starts_with( $href, '//' ) ) {
			return 'https:' . $href;
		}
		if ( str_starts_with( $href, '/' ) ) {
			$p = parse_url( $site_url );
			return ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $href;
		}
		return $href;
	}

	/**
	 * Local stylesheets linked from the page: list of [tag, href attr value, absolute URL, file].
	 *
	 * @param string $html     HTML.
	 * @param string $site_url Site URL.
	 * @param string $abspath  Site root.
	 * @return array<int, array{0:string,1:string,2:string,3:string}>
	 */
	private static function local_stylesheets( string $html, string $site_url, string $abspath ): array {
		$list = array();
		if ( ! preg_match_all( '#<link\b[^>]*>#i', $html, $tags ) ) {
			return $list;
		}
		foreach ( $tags[0] as $tag ) {
			if ( ! preg_match( '/\brel=["\']?stylesheet\b/i', $tag ) || ! preg_match( '/\bhref=(["\'])([^"\']+)\1/i', $tag, $hm ) ) {
				continue;
			}
			$href = html_entity_decode( $hm[2], ENT_QUOTES );
			$file = self::local_path( $href, $site_url, $abspath );
			if ( '' === $file || ! str_ends_with( strtolower( $file ), '.css' ) || ! is_readable( $file ) || (int) @filesize( $file ) > self::MAX_CSS_BYTES ) {
				continue;
			}
			$list[] = array( $tag, $hm[2], self::absolute_href( $href, $site_url ), $file );
		}
		return $list;
	}

	/**
	 * Apply font-display: swap to inline styles and local stylesheets of a page.
	 *
	 * @param string $html     HTML.
	 * @param string $site_url Site URL.
	 * @param string $abspath  Site root.
	 * @return string
	 */
	public function apply_font_display( string $html, string $site_url, string $abspath ): string {
		if ( stripos( $html, '@font-face' ) !== false ) {
			$out = preg_replace_callback(
				'#(<style\b[^>]*>)(.*?)(</style>)#is',
				static function ( array $m ): string {
					return stripos( $m[2], '@font-face' ) === false ? $m[0] : $m[1] . self::swap_font_display( $m[2] ) . $m[3];
				},
				$html
			);
			$html = null === $out ? $html : $out;
		}

		foreach ( self::local_stylesheets( $html, $site_url, $abspath ) as list( $tag, $attr, $abs, $file ) ) {
			// Our own copies (and the self-hosted Google Fonts, which already use swap) need nothing.
			if ( str_starts_with( $file, $this->css_dir . '/' ) || str_contains( $file, '/wpst-fonts/' ) ) {
				continue;
			}
			$copy = $this->swapped_copy( $file, $abs );
			if ( '' !== $copy ) {
				$html = str_replace( $tag, str_replace( $attr, esc_url( $copy ), $tag ), $html );
			}
		}
		return $html;
	}

	/**
	 * URL of a swapped copy of a local stylesheet, or '' when the file needs no change.
	 *
	 * @param string $file Local file.
	 * @param string $abs  Absolute URL of the original.
	 * @return string
	 */
	private function swapped_copy( string $file, string $abs ): string {
		$hash = md5( $file . '|' . (string) @filemtime( $file ) . '|' . (string) @filesize( $file ) );
		$name = $hash . '.fd.css';
		$path = $this->css_dir . '/' . $name;
		if ( is_file( $path ) ) {
			return $this->css_url . '/' . $name;
		}
		if ( is_file( $this->css_dir . '/' . $hash . '.fd.none' ) ) {
			return '';
		}
		$css     = (string) @file_get_contents( $file );
		$swapped = self::swap_font_display( $css );
		if ( ! is_dir( $this->css_dir ) ) {
			@mkdir( $this->css_dir, 0755, true );
		}
		if ( $swapped === $css ) {
			@file_put_contents( $this->css_dir . '/' . $hash . '.fd.none', '' );
			return '';
		}
		$tmp = $path . '.' . uniqid( '', true ) . '.tmp';
		if ( false === @file_put_contents( $tmp, self::absolutize_urls( $swapped, $abs ) ) || ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return '';
		}
		return $this->css_url . '/' . $name;
	}

	/**
	 * Pick the fonts to preload: per family, its regular Latin woff2 face, in order of appearance.
	 *
	 * @param string $html     HTML.
	 * @param string $site_url Site URL.
	 * @param string $abspath  Site root.
	 * @param int    $max      Maximum number of fonts.
	 * @return string[] Absolute font URLs.
	 */
	public function detect_preload_fonts( string $html, string $site_url, string $abspath, int $max = self::DEFAULT_PRELOADS ): array {
		if ( $max < 1 ) {
			return array();
		}
		$sheets = array();
		if ( preg_match_all( '#<style\b[^>]*>(.*?)</style>#is', $html, $sm ) ) {
			foreach ( $sm[1] as $css ) {
				if ( stripos( $css, '@font-face' ) !== false ) {
					$sheets[] = array( $css, $site_url . '/' );
				}
			}
		}
		foreach ( self::local_stylesheets( $html, $site_url, $abspath ) as list( , , $abs, $file ) ) {
			$css = (string) @file_get_contents( $file );
			if ( stripos( $css, '@font-face' ) !== false ) {
				$sheets[] = array( $css, $abs );
			}
		}

		$best = array(); // family => [score, url].
		foreach ( $sheets as list( $css, $base ) ) {
			if ( ! preg_match_all( '#@font-face\s*\{([^{}]*)\}#i', $css, $fm ) ) {
				continue;
			}
			foreach ( $fm[1] as $body ) {
				$family = preg_match( '/font-family\s*:\s*([^;]+)/i', $body, $m ) ? strtolower( trim( $m[1], " \t\"'" ) ) : '';
				if ( '' === $family || self::is_icon_font( $family ) ) {
					continue;
				}
				if ( ! preg_match( '#url\(\s*([\'"]?)([^\'")]+\.woff2(?:[?\#][^\'")]*)?)\1\s*\)#i', $body, $um ) ) {
					continue;
				}
				$url = self::resolve_url( trim( $um[2] ), $base ) ?? trim( $um[2] );
				if ( str_starts_with( $url, '//' ) ) {
					$url = 'https:' . $url;
				}
				if ( ! preg_match( '#^https?://#i', $url ) ) {
					continue;
				}
				$weight = preg_match( '/font-weight\s*:\s*([^;]+)/i', $body, $w ) ? strtolower( trim( $w[1] ) ) : '400';
				$style  = preg_match( '/font-style\s*:\s*([a-z]+)/i', $body, $st ) ? strtolower( $st[1] ) : 'normal';
				$range  = preg_match( '/unicode-range\s*:\s*([^;]+)/i', $body, $r ) ? strtoupper( $r[1] ) : '';
				$score  = 0;
				$score += ( 'normal' === $style ) ? 4 : 0;
				$score += ( in_array( $weight, array( '400', 'normal' ), true ) || preg_match( '/^\d+\s+\d+$/', $weight ) ) ? 2 : 0;
				$score += ( '' === $range || preg_match( '/U\+0+(?:-|,|$)|U\+0000-00FF/', $range ) ) ? 1 : 0;
				if ( ! isset( $best[ $family ] ) || $score > $best[ $family ][0] ) {
					$best[ $family ] = array( $score, $url );
				}
			}
		}
		$urls = array_values( array_unique( array_map( static fn( $b ) => $b[1], $best ) ) );
		$urls = array_slice( $urls, 0, $max );
		if ( function_exists( 'apply_filters' ) ) {
			$urls = (array) apply_filters( 'wpst_auto_preload_fonts', $urls, $html );
		}
		return array_values( array_filter( array_map( 'strval', $urls ) ) );
	}

	/**
	 * Insert preload tags for automatically detected fonts right after `<head>`.
	 *
	 * @param string   $html     HTML.
	 * @param string   $site_url Site URL.
	 * @param string   $abspath  Site root.
	 * @param string[] $manual   Fonts already preloaded by the manual list.
	 * @return string
	 */
	public function inject_preloads( string $html, string $site_url, string $abspath, array $manual = array() ): string {
		if ( ! preg_match( '#<head\b[^>]*>#i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$max  = function_exists( 'apply_filters' ) ? (int) apply_filters( 'wpst_auto_preload_fonts_max', self::DEFAULT_PRELOADS ) : self::DEFAULT_PRELOADS;
		$tags = '';
		foreach ( $this->detect_preload_fonts( $html, $site_url, $abspath, $max ) as $url ) {
			if ( in_array( $url, $manual, true ) || preg_match( '#<link\b[^>]*rel=["\']?preload[^>]*href=["\']' . preg_quote( esc_url( $url ), '#' ) . '["\']#i', $html ) ) {
				continue;
			}
			$tags .= '<link rel="preload" as="font" type="font/woff2" href="' . esc_url( $url ) . '" crossorigin>';
		}
		if ( '' === $tags ) {
			return $html;
		}
		$at = $hm[0][1] + strlen( $hm[0][0] );
		return substr( $html, 0, $at ) . $tags . substr( $html, $at );
	}
}
