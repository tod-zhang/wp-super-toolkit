<?php
/**
 * Rank Math PHP template functions and namespace helper compatibility layer.
 *
 * Only loaded when original Rank Math plugin is not active.
 *
 * @package WP_Super_Toolkit
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	if ( ! defined( 'WPST_RANK_MATH_COMPAT' ) ) {
		define( 'WPST_RANK_MATH_COMPAT', true );
	}

	if ( ! function_exists( 'rank_math_get_breadcrumbs' ) ) {
		/**
		 * Return Rank Math-compatible breadcrumb HTML string.
		 *
		 * @param array<string, mixed> $args Optional args.
		 * @return string
		 */
		function rank_math_get_breadcrumbs( array $args = array() ): string {
			return WPST_RankMath_Frontend::instance()->get_breadcrumbs_html();
		}
	}

	if ( ! function_exists( 'rank_math_the_breadcrumbs' ) ) {
		/**
		 * Echo Rank Math-compatible breadcrumb HTML.
		 *
		 * @param array<string, mixed> $args Optional args.
		 * @return void
		 */
		function rank_math_the_breadcrumbs( array $args = array() ): void {
			echo rank_math_get_breadcrumbs( $args );
		}
	}
}

namespace RankMath {
	if ( ! class_exists( __NAMESPACE__ . '\\Post', false ) ) {
		class Post {
			/**
			 * Fetch `rank_math_{$key}` post meta value.
			 *
			 * @param string $key     Meta key without `rank_math_` prefix.
			 * @param int    $post_id Optional post ID (defaults to current post).
			 * @return mixed
			 */
			public static function get_meta( string $key, int $post_id = 0 ) {
				if ( $post_id <= 0 ) {
					$p       = \get_post();
					$post_id = $p ? (int) $p->ID : 0;
				}
				if ( $post_id <= 0 ) {
					return '';
				}
				$full_key = str_starts_with( $key, 'rank_math_' ) ? $key : 'rank_math_' . $key;
				return \get_post_meta( $post_id, $full_key, true );
			}
		}
	}

	if ( ! class_exists( __NAMESPACE__ . '\\Helper', false ) ) {
		class Helper {
			/**
			 * Replace Rank Math template variables.
			 *
			 * @param string      $string Template string.
			 * @param object|null $args   Optional post/term object.
			 * @return string
			 */
			public static function replace_vars( string $string, $args = null ): string {
				return \WPST_RankMath_Frontend::instance()->replace_vars( $string, $args );
			}
		}
	}
}
