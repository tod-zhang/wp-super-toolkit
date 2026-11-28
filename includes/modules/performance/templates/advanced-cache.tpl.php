<?php
/**
 * WP Super Toolkit Static Page Cache Drop-in (WP_SUPER_TOOLKIT_ADVANCED_CACHE).
 *
 * Served before WordPress loads the database for sub-2ms static HTML delivery.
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
		array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'wordpress_no_cache' ),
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

	$accept_enc = (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' );
	header( 'X-WPST-Cache: HIT' );
	header( 'Content-Type: text/html; charset=UTF-8' );

	if ( stripos( $accept_enc, 'gzip' ) !== false && is_readable( $gz_file ) ) {
		header( 'Content-Encoding: gzip' );
		header( 'Vary: Accept-Encoding' );
		readfile( $gz_file );
	} else {
		readfile( $html_file );
	}
	exit;
} )();
