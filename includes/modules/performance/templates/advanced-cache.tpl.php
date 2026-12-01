<?php
/**
 * WP Super Toolkit Static Page Cache Drop-in (WPST_ADVANCED_CACHE).
 *
 * WordPress loads wp-content/advanced-cache.php (when WP_CACHE is true) before plugins,
 * the database and the WordPress API, so this file can only use plain PHP. It reads its
 * settings from a JSON data file written by the plugin and serves a cached copy of the page
 * when one exists for an anonymous visitor.
 *
 * WPST_DROPIN_VERSION 4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPST_ADVANCED_CACHE', true );

( static function (): void {
	// WordPress (wp_unslash(), sanitize_text_field() ...) is not loaded yet: every request value
	// read below goes through this function, which keeps only the characters the cache lookup
	// can use. Nothing read from the request is ever output.
	$server = static function ( string $key, string $allowed ): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized by the allow-list regex right here (WordPress is not loaded in a drop-in).
		$value = isset( $_SERVER[ $key ] ) && is_scalar( $_SERVER[ $key ] ) ? (string) $_SERVER[ $key ] : '';
		return (string) preg_replace( '/[^' . $allowed . ']/', '', $value );
	};

	if ( 'GET' !== strtoupper( $server( 'REQUEST_METHOD', 'A-Za-z' ) ) ) {
		return;
	}

	$cache_root  = WP_CONTENT_DIR . '/cache/wpst-cache';
	$config_file = $cache_root . '/config.json';
	if ( ! is_readable( $config_file ) ) {
		return;
	}

	// Settings are stored as data (JSON), never as executable code.
	$config = json_decode( (string) file_get_contents( $config_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local data file; WP_Filesystem is not available in a drop-in.
	if ( ! is_array( $config ) || empty( $config['page_cache'] ) ) {
		return;
	}

	// Never serve a cached page to logged-in users, password-protected post visitors, commenters,
	// WooCommerce cart / session holders, PHP sessions or any cookie excluded in the settings.
	$bypass_cookies = array_merge(
		array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'wordpress_no_cache', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_', 'PHPSESSID' ),
		is_array( $config['excluded_cookies'] ?? null ) ? $config['excluded_cookies'] : array()
	);
	if ( ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
		foreach ( array_keys( $_COOKIE ) as $cookie_name ) {
			foreach ( $bypass_cookies as $prefix ) {
				if ( '' !== (string) $prefix && false !== stripos( (string) $cookie_name, (string) $prefix ) ) {
					return;
				}
			}
		}
	}

	// Only a request URI made of printable ASCII (browsers percent-encode everything else) can be
	// served from cache; anything else falls through to WordPress unchanged.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated by the regex below before use.
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
	if ( ! preg_match( '#^/[\x21-\x7E]*$#', $request_uri ) ) {
		return;
	}
	$parsed = parse_url( $request_uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress is not loaded.
	$path      = (string) ( is_array( $parsed ) ? ( $parsed['path'] ?? '/' ) : '/' );
	$query_str = (string) ( is_array( $parsed ) ? ( $parsed['query'] ?? '' ) : '' );

	// Skip wp-admin, wp-login, wp-json and excluded URL patterns.
	if ( preg_match( '#^/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php)#i', $path ) ) {
		return;
	}

	$excluded_urls = is_array( $config['excluded_urls'] ?? null ) ? $config['excluded_urls'] : array();
	foreach ( $excluded_urls as $pattern ) {
		$pattern = trim( (string) $pattern );
		if ( '' === $pattern ) {
			continue;
		}
		$regex = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '#i';
		if ( preg_match( $regex, $path ) ) {
			return;
		}
	}

	// Strip ignored marketing query params; bypass cache if non-ignored query params remain.
	if ( '' !== $query_str ) {
		$query_params = array();
		parse_str( $query_str, $query_params );
		$ignored = is_array( $config['ignored_query_args'] ?? null ) ? $config['ignored_query_args'] : array();
		foreach ( $ignored as $ig ) {
			unset( $query_params[ $ig ] );
		}
		if ( ! empty( $query_params ) ) {
			return;
		}
	}

	// Cache folders are built from path segments; anything that could leave the cache folder
	// ('.', '..', backslashes, NUL) means the request is simply not served from cache.
	$segments = array();
	foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
		if ( '' === $segment ) {
			continue;
		}
		if ( '.' === $segment || '..' === $segment || ! preg_match( '/^[A-Za-z0-9\-._~%!$&\'()*+,;=:@]+$/', $segment ) ) {
			return;
		}
		$segments[] = $segment;
	}

	$host = strtolower( $server( 'HTTP_HOST', 'A-Za-z0-9.\-:' ) );
	if ( '' === $host ) {
		return;
	}
	$https = ( '' !== $server( 'HTTPS', 'A-Za-z0-9' ) && 'off' !== strtolower( $server( 'HTTPS', 'A-Za-z0-9' ) ) )
		|| '443' === $server( 'SERVER_PORT', '0-9' )
		|| 'https' === strtolower( $server( 'HTTP_X_FORWARDED_PROTO', 'A-Za-z' ) );

	$mobile = false;
	if ( ! empty( $config['mobile_cache'] ) ) {
		$mobile = (bool) preg_match( '/Mobile|Android|Silk\/|Kindle|BlackBerry|Opera Mini|Opera Mobi|iPhone|iPod/i', $server( 'HTTP_USER_AGENT', '\x20-\x7E' ) );
	}

	$safe_path = empty( $segments ) ? '' : '/' . implode( '/', $segments );
	$suffix    = ( $https ? '-https' : '' ) . ( $mobile ? '-mobile' : '' );
	$html_file = $cache_root . '/' . $host . $safe_path . '/index' . $suffix . '.html';
	$gz_file   = $html_file . '.gz';

	if ( ! is_readable( $html_file ) ) {
		return;
	}

	$ttl = max( 0, (int) ( $config['cache_lifespan_hrs'] ?? 10 ) ) * 3600;
	if ( $ttl > 0 && ( time() - (int) filemtime( $html_file ) ) > $ttl ) {
		return;
	}

	$mtime = (int) filemtime( $html_file );
	$etag  = '"' . dechex( $mtime ) . '-' . dechex( (int) filesize( $html_file ) ) . ( $mobile ? '-m' : '' ) . '"';

	header( 'X-WPST-Cache: HIT' );
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'Vary: Accept-Encoding' . ( ! empty( $config['mobile_cache'] ) ? ', User-Agent' : '' ) );
	header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
	header( 'ETag: ' . $etag );
	// Browsers may keep the page but must revalidate (cheap 304) so purges show up immediately.
	header( 'Cache-Control: no-cache' );

	// Security headers configured in the Security module (WordPress is not loaded on a HIT).
	$extra      = is_array( $config['extra_headers'] ?? null ) ? $config['extra_headers'] : array();
	$extra_sets = array( is_array( $extra['always'] ?? null ) ? $extra['always'] : array() );
	if ( $https ) {
		$extra_sets[] = is_array( $extra['https'] ?? null ) ? $extra['https'] : array();
	}
	foreach ( $extra_sets as $set ) {
		foreach ( $set as $h_name => $h_value ) {
			$h_name  = (string) preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $h_name );
			$h_value = str_replace( array( "\r", "\n" ), '', (string) $h_value );
			if ( '' !== $h_name ) {
				header( $h_name . ': ' . $h_value );
			}
		}
	}

	// Conditional request: answer 304 Not Modified without a body.
	$inm          = trim( $server( 'HTTP_IF_NONE_MATCH', 'A-Za-z0-9"\/,\-\x20' ) );
	$ims          = $server( 'HTTP_IF_MODIFIED_SINCE', 'A-Za-z0-9,:\-\x20' );
	$not_modified = '' !== $inm
		? in_array( $etag, array_map( static fn( $t ) => trim( str_replace( 'W/', '', $t ) ), explode( ',', $inm ) ), true )
		: ( '' !== $ims && false !== strtotime( $ims ) && strtotime( $ims ) >= $mtime );
	if ( $not_modified ) {
		http_response_code( 304 );
		exit;
	}

	$accept_enc = $server( 'HTTP_ACCEPT_ENCODING', 'A-Za-z0-9,;.=\-\x20*' );
	$br_file    = $html_file . '.br';

	// The files are local cache files written by the plugin (not remote URLs); streaming them with
	// readfile() is the only option this early, before WordPress and WP_Filesystem are loaded.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_readfile
	if ( stripos( $accept_enc, 'br' ) !== false && is_readable( $br_file ) && ! ini_get( 'zlib.output_compression' ) ) {
		header( 'Content-Encoding: br' );
		header( 'Content-Length: ' . (int) filesize( $br_file ) );
		readfile( $br_file );
	} elseif ( stripos( $accept_enc, 'gzip' ) !== false && is_readable( $gz_file ) && ! ini_get( 'zlib.output_compression' ) ) {
		header( 'Content-Encoding: gzip' );
		header( 'Content-Length: ' . (int) filesize( $gz_file ) );
		readfile( $gz_file );
	} else {
		readfile( $html_file );
	}
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_readfile
	exit;
} )();
