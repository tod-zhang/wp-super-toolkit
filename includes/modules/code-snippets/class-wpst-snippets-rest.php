<?php
/**
 * 100% Compatible Code Snippets REST API Controller (`/wp-json/code-snippets/v1`).
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Snippets_REST {

	/**
	 * REST API namespace matching Code Snippets.
	 */
	public const NAMESPACE = 'code-snippets/v1';

	/**
	 * Repository instance.
	 *
	 * @var WPST_Snippets_DB
	 */
	private WPST_Snippets_DB $db;

	/**
	 * Executor instance.
	 *
	 * @var WPST_Snippets_Executor
	 */
	private WPST_Snippets_Executor $executor;

	/**
	 * Constructor.
	 *
	 * @param WPST_Snippets_DB       $db       Snippets repository.
	 * @param WPST_Snippets_Executor $executor Snippets executor.
	 */
	public function __construct( WPST_Snippets_DB $db, WPST_Snippets_Executor $executor ) {
		$this->db       = $db;
		$this->executor = $executor;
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
	 * Permission callback for all Code Snippets endpoints.
	 *
	 * @return bool|WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( '您没有权限管理代码片段。', 'wp-super-toolkit' ), array( 'status' => 403 ) );
	}

	/**
	 * Register all `/wp-json/code-snippets/v1` routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/snippets',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/snippets/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => array( 'POST', 'PUT', 'PATCH' ),
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/snippets/(?P<id>\d+)/activate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'activate_item' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/snippets/(?P<id>\d+)/deactivate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'deactivate_item' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/snippets/(?P<id>\d+)/execute',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'execute_item' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/snippets/(?P<id>\d+)/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'export_item' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/snippets/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'import_items' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);
	}

	/**
	 * Extract JSON or form payload from request.
	 *
	 * @param WP_REST_Request $request Request object.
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
	 * GET /code-snippets/v1/snippets
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_items( WP_REST_Request $request ): WP_REST_Response {
		$args = array(
			'network'  => filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN ),
			'scope'    => $request->get_param( 'scope' ),
			'active'   => $request->get_param( 'active' ),
			'search'   => $request->get_param( 'search' ),
			'tag'      => $request->get_param( 'tag' ) ?: $request->get_param( 'tags' ),
			'orderby'  => $request->get_param( 'orderby' ) ?: 'priority',
			'order'    => $request->get_param( 'order' ) ?: 'ASC',
			'page'     => (int) ( $request->get_param( 'page' ) ?: 1 ),
			'per_page' => (int) ( $request->get_param( 'per_page' ) ?: 0 ),
		);

		$result   = $this->db->query_snippets( $args );
		$response = new WP_REST_Response( $result['items'], 200 );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$total_pages = $args['per_page'] > 0 ? (int) ceil( $result['total'] / $args['per_page'] ) : 1;
		$response->header( 'X-WP-TotalPages', (string) max( 1, $total_pages ) );

		return $response;
	}

	/**
	 * GET /code-snippets/v1/snippets/{id}
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$network = filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );
		$snippet = $this->db->get_snippet( $id, $network );

		if ( ! $snippet ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $snippet, 200 );
	}

	/**
	 * POST /code-snippets/v1/snippets
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( WP_REST_Request $request ) {
		$payload = $this->get_payload( $request );
		unset( $payload['id'] );
		$network = filter_var( $payload['network'] ?? $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );

		$scope     = (string) ( $payload['scope'] ?? 'global' );
		$is_active = ! empty( $payload['active'] ) && filter_var( $payload['active'], FILTER_VALIDATE_BOOLEAN );
		$php_scope = in_array( $scope, array( 'global', 'admin', 'front-end', 'single-use' ), true );

		if ( $php_scope && $is_active && isset( $payload['code'] ) ) {
			$check = $this->executor->validate_php_syntax( (string) $payload['code'] );
			if ( ! $check['valid'] ) {
				return new WP_Error(
					'wpst_snippet_syntax_error',
					sprintf( __( 'PHP 语法校验未通过（第 %1$d 行）：%2$s', 'wp-super-toolkit' ), $check['line'], $check['message'] ),
					array( 'status' => 400 )
				);
			}
		}

		$saved = $this->db->save_snippet( $payload, $network );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return new WP_REST_Response( $saved, 201 );
	}

	/**
	 * PUT|POST|PATCH /code-snippets/v1/snippets/{id}
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$payload = $this->get_payload( $request );
		$network = filter_var( $payload['network'] ?? $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );

		$existing = $this->db->get_snippet( $id, $network );
		if ( ! $existing ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$payload['id'] = $id;
		$scope         = (string) ( $payload['scope'] ?? $existing['scope'] );
		$will_activate = array_key_exists( 'active', $payload )
			? filter_var( $payload['active'], FILTER_VALIDATE_BOOLEAN )
			: (bool) $existing['active'];
		$code          = array_key_exists( 'code', $payload ) ? (string) $payload['code'] : (string) $existing['code'];

		if ( $will_activate && in_array( $scope, array( 'global', 'admin', 'front-end', 'single-use' ), true ) ) {
			$check = $this->executor->validate_php_syntax( $code );
			if ( ! $check['valid'] ) {
				return new WP_Error(
					'wpst_snippet_syntax_error',
					sprintf( __( 'PHP 语法校验未通过（第 %1$d 行）：%2$s', 'wp-super-toolkit' ), $check['line'], $check['message'] ),
					array( 'status' => 400 )
				);
			}
		}

		$saved = $this->db->save_snippet( $payload, $network );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return new WP_REST_Response( $saved, 200 );
	}

	/**
	 * DELETE /code-snippets/v1/snippets/{id}
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$network = filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );

		if ( ! $this->db->get_snippet( $id, $network ) ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$this->db->delete_snippet( $id, $network );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * POST /code-snippets/v1/snippets/{id}/activate
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function activate_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$network = filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );
		$snippet = $this->db->get_snippet( $id, $network );

		if ( ! $snippet ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		if ( in_array( $snippet['scope'], array( 'global', 'admin', 'front-end', 'single-use' ), true ) ) {
			$check = $this->executor->validate_php_syntax( (string) $snippet['code'] );
			if ( ! $check['valid'] ) {
				return new WP_Error(
					'wpst_snippet_syntax_error',
					sprintf( __( '无法启用，PHP 语法错误（第 %1$d 行）：%2$s', 'wp-super-toolkit' ), $check['line'], $check['message'] ),
					array( 'status' => 400 )
				);
			}
		}

		$updated = $this->db->set_active( $id, true, $network );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return new WP_REST_Response( $updated, 200 );
	}

	/**
	 * POST /code-snippets/v1/snippets/{id}/deactivate
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function deactivate_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$network = filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );
		$updated = $this->db->set_active( $id, false, $network );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return new WP_REST_Response( $updated, 200 );
	}

	/**
	 * POST /code-snippets/v1/snippets/{id}/execute (for single-use snippets).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function execute_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$network = filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );
		$snippet = $this->db->get_snippet( $id, $network );
		if ( ! $snippet ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$exec = $this->executor->execute_snippet( $snippet, false );
		return new WP_REST_Response( $exec, $exec['ok'] ? 200 : 400 );
	}

	/**
	 * GET /code-snippets/v1/snippets/{id}/export
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function export_item( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$network = filter_var( $request->get_param( 'network' ), FILTER_VALIDATE_BOOLEAN );
		$snippet = $this->db->get_snippet( $id, $network );

		if ( ! $snippet ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$export = array(
			'generator'    => 'WP Super Toolkit v' . WPST_VERSION . ' (Code Snippets Compatible)',
			'date_created' => gmdate( 'Y-m-d H:i' ),
			'snippets'     => array(
				array(
					'name'     => $snippet['name'],
					'desc'     => $snippet['description'],
					'code'     => $snippet['code'],
					'tags'     => $snippet['tags'],
					'scope'    => $snippet['scope'],
					'priority' => $snippet['priority'],
				),
			),
		);

		return new WP_REST_Response( $export, 200 );
	}

	/**
	 * POST /code-snippets/v1/snippets/import
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_items( WP_REST_Request $request ) {
		$payload  = $this->get_payload( $request );
		$snippets = $payload['snippets'] ?? array();
		if ( ! is_array( $snippets ) || empty( $snippets ) ) {
			return new WP_Error( 'wpst_invalid_import', __( '导入数据中未找到有效的 snippets 数组。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$network  = filter_var( $payload['network'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$imported = array();

		foreach ( $snippets as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$item['active'] = false; // Imported snippets start inactive for safety.
			unset( $item['id'] );
			$saved = $this->db->save_snippet( $item, $network );
			if ( ! is_wp_error( $saved ) ) {
				$imported[] = $saved;
			}
		}

		return new WP_REST_Response(
			array(
				'imported' => count( $imported ),
				'snippets' => $imported,
			),
			200
		);
	}
}
