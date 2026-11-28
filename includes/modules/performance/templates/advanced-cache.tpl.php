<?php
/**
 * WP Super Toolkit Static Page Cache Drop-in (WP_SUPER_TOOLKIT_ADVANCED_CACHE).
 *
 * Served before WordPress loads the database for sub-2ms static HTML delivery.
 *
 * WPST_DROPIN_VERSION 3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WP_SUPER_TOOLKIT_ADVANCED_CACHE', true );

( static function (): void {
	if ( empty( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) {
		return;
	}

	$cache_root  = WP_CONTENT_DIR . '/cache/wpst-cache';
	$config_file = $cache_root . '/config.php';
	if ( ! is_readable( $config_file ) ) {
		return;
	}

	$config = include $config_file;
	if ( ! is_array( $config ) || empty( $config['page_cache'] ) ) {
		return;
	}

	// Bypass logged-in users, WooCommerce cart sessions, comment authors, and custom cookies.
	$bypass_cookies = array_merge(
		array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'wordpress_no_cache', 'woocommerce_items_in_cart' ),
		is_array( $config['excluded_cookies'] ?? null ) ? $config['excluded_cookies'] : array()
	);

	if ( ! empty( $_COOKIE ) ) {
		foreach ( array_keys( $_COOKIE ) as $cookie_name ) {
			foreach ( $bypass_cookies as $prefix ) {
				if ( '' !== $prefix && stripos( (string) $cookie_name, (string) $prefix ) !== false ) {
					return;
				}
			}
		}
	}

	$request_uri = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
	$parsed      = parse_url( $request_uri );
	$path        = (string) ( $parsed['path'] ?? '/' );
	$query_str   = (string) ( $parsed['query'] ?? '' );

	// Skip wp-admin, wp-login, wp-json, feeds, and excluded URL patterns.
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

	$host = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? 'localhost' ) );
	$host = (string) preg_replace( '/[^a-z0-9.\-:]/', '', $host );
	$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
		|| ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] )
		|| ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) );

	$mobile = false;
	if ( ! empty( $config['mobile_cache'] ) ) {
		$ua     = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
		$mobile = (bool) preg_match( '/Mobile|Android|Silk\/|Kindle|BlackBerry|Opera Mini|Opera Mobi|iPhone|iPod/i', $ua );
	}

	$safe_path = trim( $path, '/' );
	$safe_path = '' === $safe_path ? '' : '/' . str_replace( '..', '', $safe_path );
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
	$extra = is_array( $config['extra_headers'] ?? null ) ? $config['extra_headers'] : array();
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
	$inm = trim( (string) ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) );
	$ims = (string) ( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '' );
	$not_modified = '' !== $inm
		? in_array( $etag, array_map( static fn( $t ) => trim( str_replace( 'W/', '', $t ) ), explode( ',', $inm ) ), true )
		: ( '' !== $ims && false !== strtotime( $ims ) && strtotime( $ims ) >= $mtime );
	if ( $not_modified ) {
		http_response_code( 304 );
		exit;
	}

	$accept_enc = (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' );
	$br_file    = $html_file . '.br';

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
	exit;
} )();
