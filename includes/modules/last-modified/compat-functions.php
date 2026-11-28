<?php
/**
 * WP Last Modified Info template tag compatibility functions.
 *
 * Only defined when original WP Last Modified Info is not active.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'get_the_last_modified_info' ) ) {
	/**
	 * Return formatted last modified info HTML for the current or specified post.
	 *
	 * @param int|WP_Post|null $post Optional post object or ID.
	 * @return string
	 */
	function get_the_last_modified_info( $post = null ): string {
		return WPST_Last_Modified::instance()->get_modified_info_html( $post, true );
	}
}

if ( ! function_exists( 'the_last_modified_info' ) ) {
	/**
	 * Echo formatted last modified info HTML for the current or specified post.
	 *
	 * @param int|WP_Post|null $post Optional post object or ID.
	 * @return void
	 */
	function the_last_modified_info( $post = null ): void {
		echo get_the_last_modified_info( $post );
	}
}
