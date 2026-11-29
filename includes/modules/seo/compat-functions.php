<?php
/**
 * Rank Math template functions themes call, so they keep working after Rank Math is deactivated.
 * Defined only when Rank Math itself is not loaded.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'rank_math_get_breadcrumbs' ) ) {
	/**
	 * Breadcrumb HTML.
	 *
	 * @param array $args Rank Math args (wrap_before, wrap_after, before, after, delimiter).
	 * @return string
	 */
	function rank_math_get_breadcrumbs( $args = array() ) {
		return null !== WPST_SEO_Breadcrumbs::$instance ? WPST_SEO_Breadcrumbs::$instance->render( is_array( $args ) ? $args : array() ) : '';
	}
}

if ( ! function_exists( 'rank_math_the_breadcrumbs' ) ) {
	/**
	 * Print breadcrumbs.
	 *
	 * @param array $args Rank Math args.
	 * @return void
	 */
	function rank_math_the_breadcrumbs( $args = array() ) {
		echo rank_math_get_breadcrumbs( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in to_html().
	}
}

if ( ! function_exists( 'wpst_current_url' ) ) {
	/**
	 * Current request URL (home host + request path).
	 *
	 * @return string
	 */
	function wpst_current_url(): string {
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return esc_url_raw( $home . ( '' !== $path ? $path : '/' ) );
	}
}
