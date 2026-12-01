<?php
/**
 * Sanitized access to request data ($_SERVER, $_COOKIE).
 *
 * Every value read from the request goes through one of these methods, so it is unslashed and
 * sanitized for its kind (path, host, IP, plain text) before the plugin uses or stores it.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPST_Request {

	/**
	 * A $_SERVER value as plain text (user agent, method, protocol flags ...).
	 *
	 * @param string $key     $_SERVER key.
	 * @param string $default Value when missing.
	 * @return string
	 */
	public static function server( string $key, string $default = '' ): string {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_scalar( $_SERVER[ $key ] ) ) {
			return $default;
		}
		return sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) );
	}

	/**
	 * The request URI (path + query), with characters that never belong in a URL removed.
	 * Percent-encoded octets are kept, so non-ASCII slugs still match.
	 *
	 * @param string $default Value when missing.
	 * @return string
	 */
	public static function uri( string $default = '/' ): string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_scalar( $_SERVER['REQUEST_URI'] ) ) {
			return $default;
		}
		return self::clean_uri( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_uri() strips everything that does not belong in a URI; sanitize_text_field() would also drop percent-encoded octets.
	}

	/**
	 * Whether the raw request URI is plain printable ASCII starting with '/' (what browsers send,
	 * with everything else percent-encoded). Used where the URI decides a file name, so a URI that
	 * needed cleaning is never mapped onto another page's cache file.
	 *
	 * @return bool
	 */
	public static function uri_is_plain(): bool {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_scalar( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}
		// Validated by the regex, not used otherwise.
		return 1 === preg_match( '#^/[\x21-\x7E]*$#', wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Strip control characters, whitespace and HTML/quote characters from a request URI.
	 *
	 * @param string $uri Raw URI.
	 * @return string
	 */
	public static function clean_uri( string $uri ): string {
		return (string) preg_replace( '/[\x00-\x20\x7F<>"\'`\\\\{}|^]/', '', $uri );
	}

	/**
	 * The request method in upper case (GET when missing).
	 *
	 * @return string
	 */
	public static function method(): string {
		$method = strtoupper( self::server( 'REQUEST_METHOD', 'GET' ) );
		return (string) preg_replace( '/[^A-Z]/', '', $method );
	}

	/**
	 * The Host header, lower case, limited to host-name characters (and a port).
	 *
	 * @return string
	 */
	public static function host(): string {
		return (string) preg_replace( '/[^a-z0-9.\-:\[\]]/', '', strtolower( self::server( 'HTTP_HOST' ) ) );
	}

	/**
	 * The Referer header as a URL ('' when missing or not a URL).
	 *
	 * @return string
	 */
	public static function referrer(): string {
		if ( ! isset( $_SERVER['HTTP_REFERER'] ) || ! is_scalar( $_SERVER['HTTP_REFERER'] ) ) {
			return '';
		}
		return esc_url_raw( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) );
	}

	/**
	 * The User-Agent header as plain text.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return self::server( 'HTTP_USER_AGENT' );
	}

	/**
	 * A $_SERVER value that must be an IP address ('' when it is not one). For headers that
	 * carry a list (X-Forwarded-For) the first entry is used.
	 *
	 * @param string $key $_SERVER key.
	 * @return string
	 */
	public static function ip( string $key = 'REMOTE_ADDR' ): string {
		$value = self::server( $key );
		if ( '' === $value ) {
			return '';
		}
		$first = trim( explode( ',', $value )[0] );
		return false !== filter_var( $first, FILTER_VALIDATE_IP ) ? $first : '';
	}

	/**
	 * Whether the request came over HTTPS.
	 *
	 * @return bool
	 */
	public static function is_https(): bool {
		if ( function_exists( 'is_ssl' ) && is_ssl() ) {
			return true;
		}
		$https = strtolower( self::server( 'HTTPS' ) );
		return ( '' !== $https && 'off' !== $https ) || '443' === self::server( 'SERVER_PORT' );
	}

	/**
	 * Names of the cookies sent with the request (sanitized; values are never read).
	 *
	 * @return array<int, string>
	 */
	public static function cookie_names(): array {
		if ( empty( $_COOKIE ) || ! is_array( $_COOKIE ) ) {
			return array();
		}
		$names = array();
		foreach ( array_keys( $_COOKIE ) as $name ) {
			$name = (string) preg_replace( '/[^A-Za-z0-9_\-.%]/', '', (string) $name );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * One cookie value as plain text ('' when missing).
	 *
	 * @param string $name Cookie name.
	 * @return string
	 */
	public static function cookie( string $name ): string {
		if ( ! isset( $_COOKIE[ $name ] ) || ! is_scalar( $_COOKIE[ $name ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( (string) $_COOKIE[ $name ] ) );
	}

	/**
	 * All cookies as name => plain-text value.
	 *
	 * @return array<string, string>
	 */
	public static function cookies(): array {
		$out = array();
		foreach ( self::cookie_names() as $name ) {
			$out[ $name ] = self::cookie( $name );
		}
		return $out;
	}

	/**
	 * Whether any request cookie name starts with (or contains) one of the given prefixes.
	 *
	 * @param array<int, string> $prefixes Cookie name prefixes.
	 * @return bool
	 */
	public static function has_cookie_like( array $prefixes ): bool {
		foreach ( self::cookie_names() as $name ) {
			foreach ( $prefixes as $prefix ) {
				$prefix = (string) $prefix;
				if ( '' !== $prefix && false !== stripos( $name, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
