<?php
/**
 * 100% Compatible Rank Math REST API Controller (`/wp-json/rankmath/v1`).
 *
 * Implements:
 * - POST /wp-json/rankmath/v1/updateMeta
 * - POST /wp-json/rankmath/v1/updateSchemas
 * - POST /wp-json/rankmath/v1/updateRedirection
 * - GET  /wp-json/rankmath/v1/getHead?url=...
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_RankMath_REST {

	/**
	 * Exact Rank Math REST API namespace.
	 */
	public const NAMESPACE = 'rankmath/v1';

	/**
	 * Meta manager.
	 *
	 * @var WPST_RankMath_Meta
	 */
	private WPST_RankMath_Meta $meta;

	/**
	 * Frontend head renderer.
	 *
	 * @var WPST_RankMath_Frontend
	 */
	private WPST_RankMath_Frontend $frontend;

	/**
	 * Optional Redirection DB for bridging `updateRedirection`.
	 *
	 * @var WPST_Redirection_DB|null
	 */
	private ?WPST_Redirection_DB $redir_db;

	/**
	 * Constructor.
	 *
	 * @param WPST_RankMath_Meta       $meta     Meta repository.
	 * @param WPST_RankMath_Frontend   $frontend Frontend builder.
	 * @param WPST_Redirection_DB|null $redir_db Optional Redirection DB.
	 */
	public function __construct(
		WPST_RankMath_Meta $meta,
		WPST_RankMath_Frontend $frontend,
		?WPST_Redirection_DB $redir_db = null
	) {
		$this->meta     = $meta;
		$this->frontend = $frontend;
		$this->redir_db = $redir_db;
	}

	/**
	 * Hook REST API route registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register all `/wp-json/rankmath/v1` endpoints.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/updateMeta',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'update_meta' ),
				'permission_callback' => array( $this, 'can_update_meta' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/updateSchemas',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'update_schemas' ),
				'permission_callback' => array( $this, 'can_update_meta' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/updateRedirection',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'update_redirection' ),
				'permission_callback' => array( $this, 'can_update_redirection' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/getHead',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_head' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Extract JSON or form payload from request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function get_payload( WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		if ( is_array( $json ) && ! empty( $json ) ) {
			return $json;
		}
		$params = $request->get_params();
		return is_array( $params ) ? $params : array();
	}

	/**
	 * Strict permission check for `updateMeta` and `updateSchemas`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_update_meta( WP_REST_Request $request ) {
		$payload     = $this->get_payload( $request );
		$object_type = sanitize_key( (string) ( $payload['objectType'] ?? 'post' ) );
		$object_id   = absint( $payload['objectID'] ?? 0 );

		if ( 'term' === $object_type ) {
			$ok = current_user_can( 'manage_categories' );
		} elseif ( 'user' === $object_type ) {
			$ok = $object_id > 0 ? current_user_can( 'edit_user', $object_id ) : current_user_can( 'edit_users' );
		} else {
			$ok = $object_id > 0 ? current_user_can( 'edit_post', $object_id ) : current_user_can( 'edit_posts' );
		}

		if ( $ok ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( '您没有权限修改该对象的 SEO 元数据。', 'wp-super-toolkit' ), array( 'status' => 403 ) );
	}

	/**
	 * Permission check for `updateRedirection`.
	 *
	 * @return bool|WP_Error
	 */
	public function can_update_redirection() {
		if ( current_user_can( 'manage_options' ) || current_user_can( 'edit_posts' ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( '您没有权限修改重定向规则。', 'wp-super-toolkit' ), array( 'status' => 403 ) );
	}

	/**
	 * POST /wp-json/rankmath/v1/updateMeta
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_meta( WP_REST_Request $request ) {
		$payload     = $this->get_payload( $request );
		$object_id   = absint( $payload['objectID'] ?? 0 );
		$object_type = sanitize_key( (string) ( $payload['objectType'] ?? 'post' ) );
		$meta        = $payload['meta'] ?? array();

		if ( $object_id <= 0 ) {
			return new WP_Error( 'wpst_rm_invalid_id', __( '必须提供有效的 objectID。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $meta ) || empty( $meta ) ) {
			return new WP_Error( 'wpst_rm_empty_meta', __( 'meta 参数不能为空对象。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$result = $this->meta->update_object_meta( $object_type, $object_id, $meta );

		if ( empty( $result['updated'] ) && ! empty( $result['rejected'] ) ) {
			return new WP_Error(
				'wpst_rm_invalid_meta_keys',
				__( '仅允许更新 rank_math_* 前缀的 SEO 元数据字段。', 'wp-super-toolkit' ),
				array(
					'status'   => 400,
					'rejected' => $result['rejected'],
				)
			);
		}

		return new WP_REST_Response(
			array(
				'success'    => true,
				'objectID'   => $object_id,
				'objectType' => $object_type,
				'updated'    => $result['updated'],
				'rejected'   => $result['rejected'],
			),
			200
		);
	}

	/**
	 * POST /wp-json/rankmath/v1/updateSchemas
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_schemas( WP_REST_Request $request ) {
		$payload   = $this->get_payload( $request );
		$object_id = absint( $payload['objectID'] ?? 0 );
		$schemas   = $payload['schemas'] ?? array();

		if ( $object_id <= 0 ) {
			return new WP_Error( 'wpst_rm_invalid_id', __( '必须提供有效的 objectID。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $schemas ) ) {
			return new WP_Error( 'wpst_rm_invalid_schemas', __( 'schemas 必须是对象或数组。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$saved = $this->meta->save_post_schemas( $object_id, $schemas );

		return new WP_REST_Response(
			array(
				'success'  => true,
				'objectID' => $object_id,
				'schemas'  => $saved,
			),
			200
		);
	}

	/**
	 * POST /wp-json/rankmath/v1/updateRedirection
	 *
	 * Bridges seamlessly into Module 2 (`WPST_Redirection_DB`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_redirection( WP_REST_Request $request ) {
		$redir_db = $this->redir_db ?? ( class_exists( 'WPST_Redirection_DB' ) ? new WPST_Redirection_DB() : null );
		if ( ! $redir_db ) {
			return new WP_Error( 'wpst_rm_redir_unavailable', __( '重定向模块未启用。', 'wp-super-toolkit' ), array( 'status' => 500 ) );
		}

		$payload      = $this->get_payload( $request );
		$has_redirect = array_key_exists( 'hasRedirect', $payload ) ? filter_var( $payload['hasRedirect'], FILTER_VALIDATE_BOOLEAN ) : true;
		$redir_id     = absint( $payload['redirectionID'] ?? 0 );
		$target_url   = trim( (string) ( $payload['redirectionUrl'] ?? '' ) );
		$code         = absint( $payload['redirectionBehavior'] ?? ( $payload['redirectionType'] ?? 301 ) );
		$source_url   = '';

		if ( ! empty( $payload['redirectionSources'] ) ) {
			$src_raw = $payload['redirectionSources'];
			if ( is_string( $src_raw ) ) {
				$source_url = '/' . ltrim( trim( $src_raw ), '/' );
			} elseif ( is_array( $src_raw ) && ! empty( $src_raw[0] ) ) {
				$first      = $src_raw[0];
				$pattern    = is_array( $first ) ? (string) ( $first['pattern'] ?? '' ) : (string) $first;
				$source_url = '/' . ltrim( trim( $pattern ), '/' );
			}
		}

		if ( '' === $source_url && ! empty( $payload['objectID'] ) ) {
			$permalink  = get_permalink( absint( $payload['objectID'] ) );
			$source_url = (string) ( parse_url( $permalink, PHP_URL_PATH ) ?? '/' );
		}

		if ( ! $has_redirect ) {
			if ( $redir_id > 0 ) {
				$redir_db->bulk_items( 'disable', array( $redir_id ) );
			}
			return new WP_REST_Response(
				array(
					'success'       => true,
					'action'        => 'disabled',
					'redirectionID' => $redir_id,
				),
				200
			);
		}

		if ( '' === $source_url ) {
			return new WP_Error( 'wpst_rm_redir_source_missing', __( '缺少源重定向 URL。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$saved = $redir_db->save_item(
			array(
				'id'          => $redir_id,
				'url'         => $source_url,
				'action_type' => in_array( $code, array( 410, 451 ), true ) ? 'error' : 'url',
				'action_code' => $code > 0 ? $code : 301,
				'action_data' => array( 'url' => $target_url ),
				'match_type'  => 'url',
				'status'      => 'enabled',
				'group_id'    => 1,
			)
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return new WP_REST_Response(
			array(
				'success'       => true,
				'action'        => $redir_id > 0 ? 'updated' : 'created',
				'redirectionID' => (int) $saved['id'],
				'item'          => $saved,
			),
			200
		);
	}

	/**
	 * GET /wp-json/rankmath/v1/getHead?url=...
	 *
	 * Headless CMS support endpoint matching Rank Math's exact `{ "success": true, "head": "..." }` response.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_head( WP_REST_Request $request ) {
		$settings = $this->meta->get_settings();
		if ( empty( $settings['headless_support'] ) ) {
			return new WP_Error( 'wpst_rm_headless_disabled', __( 'Headless getHead 接口当前未开启。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$url = trim( (string) ( $request->get_param( 'url' ) ?? '' ) );
		if ( '' === $url ) {
			return new WP_Error( 'wpst_rm_missing_url', __( '必须提供有效的 url 查询参数。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		// Allow relative paths or internal URLs matching the site host; reject arbitrary external domains.
		$site_host = strtolower( (string) ( parse_url( home_url(), PHP_URL_HOST ) ?? '' ) );
		if ( preg_match( '#^https?://#i', $url ) ) {
			$req_host = strtolower( (string) ( parse_url( $url, PHP_URL_HOST ) ?? '' ) );
			if ( '' === $req_host || ( '' !== $site_host && $req_host !== $site_host ) ) {
				return new WP_Error( 'wpst_rm_invalid_url', __( 'url 参数必须属于当前站点域名。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
			}
		} else {
			$url = home_url( '/' . ltrim( $url, '/' ) );
		}

		$head_html = $this->frontend->build_head_for_url( $url );

		return new WP_REST_Response(
			array(
				'success' => true,
				'head'    => $head_html,
			),
			200
		);
	}
}
