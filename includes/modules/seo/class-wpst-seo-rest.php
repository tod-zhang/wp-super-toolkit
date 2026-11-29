<?php
/**
 * REST: Rank Math compatible `POST /rankmath/v1/updateMeta` (the only Rank Math
 * route publish scripts use) and a read-only `wpst_seo` field with the final
 * title / description / canonical / robots of a post.
 *
 * Registered only while Rank Math itself is inactive.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_REST {

	public const NS = 'rankmath/v1';

	/**
	 * SEO engine.
	 *
	 * @var WPST_SEO
	 */
	private WPST_SEO $seo;

	/**
	 * Constructor.
	 *
	 * @param WPST_SEO $seo Engine.
	 */
	public function __construct( WPST_SEO $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the route and the read-only field.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NS,
			'/updateMeta',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'update_meta' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'objectID'   => array( 'required' => true ),
					'objectType' => array( 'required' => false ),
					'meta'       => array( 'required' => true ),
				),
			)
		);

		if ( function_exists( 'register_rest_field' ) ) {
			register_rest_field(
				array_keys( WPST_SEO::public_post_types() ),
				'wpst_seo',
				array(
					'get_callback' => array( $this, 'get_field' ),
					'schema'       => array(
						'description' => 'Final SEO output (read-only).',
						'type'        => 'object',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
				)
			);
		}
	}

	/**
	 * Permission: the caller must be able to edit that post or term.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_edit( $request ): bool {
		$id   = absint( $request->get_param( 'objectID' ) );
		$type = (string) ( $request->get_param( 'objectType' ) ?? 'post' );
		if ( $id <= 0 ) {
			return false;
		}
		return 'term' === $type ? current_user_can( 'edit_term', $id ) : current_user_can( 'edit_post', $id );
	}

	/**
	 * Write whitelisted `rank_math_*` meta. Empty values delete the meta (back to templates).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_meta( $request ) {
		$id   = absint( $request->get_param( 'objectID' ) );
		$type = (string) ( $request->get_param( 'objectType' ) ?? 'post' );
		$meta = $request->get_param( 'meta' );

		if ( ! in_array( $type, array( 'post', 'term' ), true ) ) {
			return new WP_Error( 'rest_invalid_param', 'objectType must be post or term.', array( 'status' => 400 ) );
		}
		if ( 'post' === $type && ! get_post( $id ) ) {
			return new WP_Error( 'rest_post_invalid_id', 'Invalid post ID.', array( 'status' => 404 ) );
		}
		if ( 'term' === $type && function_exists( 'get_term' ) && ! get_term( $id ) ) {
			return new WP_Error( 'rest_term_invalid', 'Invalid term ID.', array( 'status' => 404 ) );
		}
		if ( ! is_array( $meta ) ) {
			return new WP_Error( 'rest_invalid_param', 'meta must be an object.', array( 'status' => 400 ) );
		}

		$updated = array();
		$ignored = array();
		$allowed = array_merge( WPST_SEO::META_KEYS, array( 'rank_math_primary_category', 'rank_math_primary_product_cat', 'rank_math_focus_keyword' ) );
		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			if ( ! in_array( $key, $allowed, true ) ) {
				$ignored[] = $key;
				continue;
			}
			WPST_SEO_Meta::write( $type, $id, $key, WPST_SEO_Meta::sanitize_value( $key, $value ) );
			$updated[] = $key;
		}

		if ( 'post' === $type && ! empty( $updated ) && function_exists( 'wpst' ) && isset( wpst()->modules['page_cache'] ) ) {
			wpst()->modules['page_cache']->on_save_post_purge( $id );
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'updated' => $updated,
				'ignored' => $ignored,
			),
			200
		);
	}

	/**
	 * `wpst_seo` field value.
	 *
	 * @param array $object Prepared post.
	 * @return array<string, mixed>|null
	 */
	public function get_field( $object ): ?array {
		$post = get_post( (int) ( $object['id'] ?? 0 ) );
		if ( ! $post ) {
			return null;
		}
		$d = $this->seo->resolve_post( $post );
		return array(
			'title'       => (string) $d['title'],
			'description' => (string) $d['description'],
			'canonical'   => (string) $d['canonical'],
			'robots'      => array_values( (array) $d['robots'] ),
			'og_image'    => (string) $d['image'],
		);
	}
}
