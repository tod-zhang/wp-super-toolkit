<?php
/**
 * Trim WordPress front-end bloat: Dashicons, jQuery Migrate, unused block CSS,
 * oEmbed discovery/host endpoints and the number of stored post revisions.
 *
 * Emoji removal and the wp-embed script live in WPST_HTML_Optimizer; this class
 * adds the rest of the "disable oEmbed" work on the same `disable_embeds` switch.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Bloat {

	/**
	 * Revision counts offered in the admin select ('' = WordPress default, unlimited).
	 */
	public const REVISION_CHOICES = array( 1, 3, 5, 10, 20 );

	/**
	 * Performance settings.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( 'wpst_performance_settings', array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Register hooks for the enabled options.
	 *
	 * @return void
	 */
	public function init(): void {
		$s = $this->get_settings();

		if ( ! empty( $s['remove_dashicons'] ) ) {
			add_action( 'wp_enqueue_scripts', array( $this, 'dequeue_dashicons' ), 9999 );
		}

		if ( ! empty( $s['disable_jquery_migrate'] ) ) {
			add_action( 'wp_default_scripts', array( $this, 'drop_jquery_migrate' ) );
		}

		if ( ! empty( $s['load_used_block_css'] ) ) {
			add_filter( 'should_load_separate_core_block_assets', '__return_true' );
			// WordPress 6.8+ name for the same switch.
			add_filter( 'should_load_block_assets_on_demand', '__return_true' );
		}

		if ( ! empty( $s['disable_embeds'] ) ) {
			add_action( 'init', array( $this, 'disable_oembed_discovery' ), 9999 );
			// Registered now so the rewrite flush (init, priority 999) after a settings change sees it.
			add_filter( 'rewrite_rules_array', array( $this, 'remove_embed_rewrites' ) );
		}

		if ( null !== self::revision_limit( $s ) ) {
			add_filter( 'wp_revisions_to_keep', array( $this, 'filter_revisions_to_keep' ), 10, 2 );
		}
	}

	// ---------------------------------------------------------------------
	// Dashicons.
	// ---------------------------------------------------------------------

	/**
	 * Logged-out visitors do not see the admin bar, so they never need Dashicons.
	 * Dequeue (not deregister): a theme style that lists Dashicons as a dependency
	 * still pulls it in, so icon fonts a theme really uses keep working.
	 *
	 * @return void
	 */
	public function dequeue_dashicons(): void {
		if ( self::should_dequeue_dashicons( is_user_logged_in() ) && function_exists( 'wp_dequeue_style' ) ) {
			wp_dequeue_style( 'dashicons' );
		}
	}

	/**
	 * Whether Dashicons should be dropped for this visitor.
	 *
	 * @param bool $logged_in Visitor is logged in.
	 * @return bool
	 */
	public static function should_dequeue_dashicons( bool $logged_in ): bool {
		return ! $logged_in;
	}

	// ---------------------------------------------------------------------
	// jQuery Migrate.
	// ---------------------------------------------------------------------

	/**
	 * Remove jquery-migrate from jQuery's dependencies on the front end. The admin
	 * keeps it because core screens and older plugins still rely on it there.
	 *
	 * @param object $scripts WP_Scripts instance.
	 * @return void
	 */
	public function drop_jquery_migrate( $scripts ): void {
		if ( is_admin() ) {
			return;
		}
		self::strip_migrate_dependency( $scripts );
	}

	/**
	 * Drop jquery-migrate from the `jquery` handle's dependencies.
	 *
	 * @param object $scripts WP_Scripts-like object with a `registered` array.
	 * @return bool True when the dependency was removed.
	 */
	public static function strip_migrate_dependency( $scripts ): bool {
		if ( ! is_object( $scripts ) || empty( $scripts->registered['jquery'] ) || ! is_object( $scripts->registered['jquery'] ) ) {
			return false;
		}
		$jquery = $scripts->registered['jquery'];
		$deps   = is_array( $jquery->deps ?? null ) ? $jquery->deps : array();
		if ( ! in_array( 'jquery-migrate', $deps, true ) ) {
			return false;
		}
		$jquery->deps = array_values( array_diff( $deps, array( 'jquery-migrate' ) ) );
		return true;
	}

	// ---------------------------------------------------------------------
	// oEmbed.
	// ---------------------------------------------------------------------

	/**
	 * Stop this site acting as an oEmbed provider: no discovery <link> tags, no
	 * host script, no /oembed REST route, and no fetching embeds from unknown
	 * sites. Whitelisted providers (YouTube, Vimeo, X ...) keep embedding.
	 *
	 * @return void
	 */
	public function disable_oembed_discovery(): void {
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		remove_action( 'wp_head', 'wp_oembed_add_host_js' );
		remove_action( 'rest_api_init', 'wp_oembed_register_route' );
		remove_filter( 'oembed_dataparse', 'wp_filter_oembed_result', 10 );
		add_filter( 'embed_oembed_discover', '__return_false' );
	}

	/**
	 * Drop the `/embed/` rewrite rules that serve iframe versions of posts.
	 *
	 * @param mixed $rules Rewrite rules.
	 * @return mixed
	 */
	public function remove_embed_rewrites( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}
		foreach ( $rules as $rule => $rewrite ) {
			if ( is_string( $rewrite ) && false !== strpos( $rewrite, 'embed=true' ) ) {
				unset( $rules[ $rule ] );
			}
		}
		return $rules;
	}

	// ---------------------------------------------------------------------
	// Post revisions.
	// ---------------------------------------------------------------------

	/**
	 * Configured revision cap, or null when WordPress decides.
	 *
	 * @param array<string, mixed> $settings Performance settings.
	 * @return int|null
	 */
	public static function revision_limit( array $settings ): ?int {
		$raw = $settings['post_revisions_limit'] ?? '';
		if ( '' === $raw || null === $raw || false === $raw ) {
			return null;
		}
		$n = (int) $raw;
		return $n > 0 ? $n : null;
	}

	/**
	 * Cap stored revisions; a post type with revisions switched off stays off.
	 *
	 * @param mixed $num  Revisions WordPress would keep (-1 = unlimited).
	 * @param mixed $post Post object.
	 * @return mixed
	 */
	public function filter_revisions_to_keep( $num, $post = null ) {
		$limit = self::revision_limit( $this->get_settings() );
		if ( null === $limit ) {
			return $num;
		}
		$num = (int) $num;
		if ( 0 === $num ) {
			return 0;
		}
		return $num < 0 ? $limit : min( $num, $limit );
	}
}
