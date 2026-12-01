<?php
/**
 * Map site URLs to local files with WordPress's own directory/URL pairs.
 *
 * The uploads folder, wp-content, the plugins folders and wp-includes can each live anywhere
 * (custom WP_CONTENT_DIR, WordPress in a sub-directory, multisite uploads ...), so a URL is
 * mapped with the pair it belongs to (wp_upload_dir(), content_url() + WP_CONTENT_DIR,
 * plugins_url() + WP_PLUGIN_DIR, includes_url() + WPINC, site_url() + ABSPATH), never by
 * gluing the URL path onto ABSPATH.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPST_Paths {

	/**
	 * Memoized URL prefix => directory pairs.
	 *
	 * @var array<int, array{0: string, 1: string}>|null
	 */
	private static ?array $map = null;

	/**
	 * URL prefix => local directory pairs, longest (most specific) prefix first.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function url_map(): array {
		if ( null !== self::$map ) {
			return self::$map;
		}
		$pairs = array();
		if ( function_exists( 'wp_upload_dir' ) ) {
			$up = wp_upload_dir( null, false );
			if ( empty( $up['error'] ) && ! empty( $up['baseurl'] ) && ! empty( $up['basedir'] ) ) {
				$pairs[] = array( (string) $up['baseurl'], (string) $up['basedir'] );
			}
		}
		if ( defined( 'WP_PLUGIN_DIR' ) && function_exists( 'plugins_url' ) ) {
			$pairs[] = array( plugins_url(), WP_PLUGIN_DIR );
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && defined( 'WPMU_PLUGIN_URL' ) ) {
			$pairs[] = array( WPMU_PLUGIN_URL, WPMU_PLUGIN_DIR );
		}
		if ( defined( 'WP_CONTENT_DIR' ) && function_exists( 'content_url' ) ) {
			$pairs[] = array( content_url(), WP_CONTENT_DIR );
		}
		if ( defined( 'WPINC' ) && function_exists( 'includes_url' ) ) {
			$pairs[] = array( includes_url(), ABSPATH . WPINC );
		}
		if ( function_exists( 'site_url' ) ) {
			$pairs[] = array( site_url(), ABSPATH );
		}
		$clean = array();
		foreach ( $pairs as $pair ) {
			$clean[] = array( rtrim( $pair[0], '/' ), rtrim( $pair[1], '/\\' ) );
		}
		usort(
			$clean,
			static function ( array $a, array $b ): int {
				return strlen( $b[0] ) <=> strlen( $a[0] );
			}
		);
		self::$map = $clean;
		return $clean;
	}

	/**
	 * Forget the memoized map (tests, switch_to_blog()).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$map = null;
	}

	/**
	 * Local file for a URL on this site, '' when it is not a local file.
	 *
	 * @param string $url      Absolute, protocol-relative or root-relative URL.
	 * @param string $site_url Front-end origin the page was rendered for.
	 * @param string $root     Explicit document root that $site_url maps to (tests and callers that
	 *                         already know it); '' maps with WordPress's directory/URL pairs.
	 * @return string
	 */
	public static function local_file( string $url, string $site_url = '', string $root = '' ): string {
		$clean = strtok( $url, '?#' );
		$clean = false === $clean ? $url : $clean;
		if ( '' === $clean ) {
			return '';
		}
		$pairs = '' !== $root
			? array( array( rtrim( $site_url, '/' ), rtrim( $root, '/\\' ) ) )
			: self::url_map();

		foreach ( $pairs as $pair ) {
			$rel = self::relative_to( $clean, $pair[0] );
			if ( null === $rel ) {
				continue;
			}
			$rel = rawurldecode( $rel );
			if ( str_contains( $rel, '..' ) || str_contains( $rel, "\0" ) ) {
				return '';
			}
			return $pair[1] . ( '' === $rel || '/' === $rel[0] ? $rel : '/' . $rel );
		}
		return '';
	}

	/**
	 * Path of $url below $base ('' for $base itself), or null when $url is not under $base.
	 * Scheme differences are ignored; a root-relative $url is compared with $base's path.
	 *
	 * @param string $url  URL (no query string).
	 * @param string $base Base URL without trailing slash.
	 * @return string|null
	 */
	private static function relative_to( string $url, string $base ): ?string {
		$strip = static function ( string $u ): string {
			return (string) preg_replace( '#^(https?:)?//#i', '//', $u );
		};
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$base_path = rtrim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' );
			if ( '' === $base_path ) {
				return $url;
			}
			if ( $url === $base_path || str_starts_with( $url, $base_path . '/' ) ) {
				return substr( $url, strlen( $base_path ) );
			}
			return null;
		}
		if ( ! preg_match( '#^(https?:)?//#i', $url ) ) {
			return null;
		}
		$u = $strip( $url );
		$b = $strip( $base );
		if ( 0 === strcasecmp( $u, $b ) ) {
			return '';
		}
		if ( 0 === strncasecmp( $u, $b . '/', strlen( $b ) + 1 ) ) {
			return substr( $u, strlen( $b ) );
		}
		return null;
	}

	/**
	 * URL of a folder below wp-content/cache (where the cache files are written).
	 *
	 * @param string $sub Sub-folder, e.g. 'wpst-min/css'.
	 * @return string
	 */
	public static function cache_url( string $sub ): string {
		return rtrim( content_url( 'cache/' . ltrim( $sub, '/' ) ), '/' );
	}
}
