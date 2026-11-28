<?php
/**
 * 100% Compatible Redirection REST API Controller (`/wp-json/redirection/v1`).
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Redirection_REST {

	/**
	 * REST API namespace matching Redirection plugin.
	 */
	public const NAMESPACE = 'redirection/v1';

	/**
	 * Repository instance.
	 *
	 * @var WPST_Redirection_DB
	 */
	private WPST_Redirection_DB $db;

	/**
	 * Engine instance.
	 *
	 * @var WPST_Redirection_Engine
	 */
	private WPST_Redirection_Engine $engine;

	/**
	 * Constructor.
	 *
	 * @param WPST_Redirection_DB     $db     Repository.
	 * @param WPST_Redirection_Engine $engine Matching engine.
	 */
	public function __construct( WPST_Redirection_DB $db, WPST_Redirection_Engine $engine ) {
		$this->db     = $db;
		$this->engine = $engine;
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
	 * Permission callback.
	 *
	 * @return bool|WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( '您没有权限管理重定向规则。', 'wp-super-toolkit' ), array( 'status' => 403 ) );
	}

	/**
	 * Register all `/wp-json/redirection/v1` endpoints.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Redirects collection & single item.
		register_rest_route(
			self::NAMESPACE,
			'/redirect',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_redirects' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_redirect' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/redirect/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_redirect' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => array( 'POST', 'PUT', 'PATCH' ),
					'callback'            => array( $this, 'update_redirect' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_redirect' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/bulk/redirect/(?P<bulk>delete|enable|disable|reset)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'bulk_redirects' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		// Groups.
		register_rest_route(
			self::NAMESPACE,
			'/group',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_groups' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_group' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/group/(?P<id>\d+)',
			array(
				'methods'             => array( 'POST', 'PUT' ),
				'callback'            => array( $this, 'update_group' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/bulk/group/(?P<bulk>delete|enable|disable)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'bulk_groups' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		// Redirect Logs & 404 Logs.
		register_rest_route(
			self::NAMESPACE,
			'/log',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_logs' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_all_logs' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/bulk/log/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'bulk_delete_logs' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/404',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_404s' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/bulk/404/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'bulk_delete_404s' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		// Settings & Plugin status.
		register_rest_route(
			self::NAMESPACE,
			'/setting',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/plugin/test',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( $this, 'plugin_test' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		// Import / Export.
		register_rest_route(
			self::NAMESPACE,
			'/export/(?P<module>1|2|3|all)/(?P<format>csv|apache|nginx|json)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'export_redirects' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/import/file/(?P<group_id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'import_redirects' ),
				'permission_callback' => array( $this, 'permissions_check' ),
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
	 * GET /redirection/v1/redirect
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_redirects( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->db->query_items(
			array(
				'filterBy'  => $request->get_param( 'filterBy' ) ?: array(),
				'orderby'   => $request->get_param( 'orderby' ) ?: 'id',
				'direction' => $request->get_param( 'direction' ) ?: 'desc',
				'per_page'  => $request->get_param( 'per_page' ) ?: 25,
				'page'      => $request->get_param( 'page' ) ?: 0,
			)
		);
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * GET /redirection/v1/redirect/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_redirect( WP_REST_Request $request ) {
		$item = $this->db->get_item( absint( $request->get_param( 'id' ) ) );
		if ( ! $item ) {
			return new WP_Error( 'wpst_redir_not_found', __( '未找到该重定向规则。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'item' => $item ), 200 );
	}

	/**
	 * POST /redirection/v1/redirect
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_redirect( WP_REST_Request $request ) {
		$payload = $this->get_payload( $request );
		unset( $payload['id'] );

		$saved = $this->db->save_item( $payload );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$list = $this->db->query_items(
			array(
				'per_page' => (int) ( $request->get_param( 'per_page' ) ?: 25 ),
				'page'     => 0,
			)
		);

		return new WP_REST_Response(
			array(
				'item'  => $saved,
				'items' => $list['items'],
				'total' => $list['total'],
			),
			200
		);
	}

	/**
	 * POST|PUT /redirection/v1/redirect/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_redirect( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $this->db->get_item( $id ) ) {
			return new WP_Error( 'wpst_redir_not_found', __( '未找到该重定向规则。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$payload       = $this->get_payload( $request );
		$payload['id'] = $id;
		$saved         = $this->db->save_item( $payload );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return new WP_REST_Response( array( 'item' => $saved ), 200 );
	}

	/**
	 * DELETE /redirection/v1/redirect/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_redirect( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $this->db->get_item( $id ) ) {
			return new WP_Error( 'wpst_redir_not_found', __( '未找到该重定向规则。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}
		$this->db->bulk_items( 'delete', array( $id ) );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * POST /redirection/v1/bulk/redirect/(delete|enable|disable|reset)
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function bulk_redirects( WP_REST_Request $request ): WP_REST_Response {
		$payload = $this->get_payload( $request );
		$action  = (string) $request->get_param( 'bulk' );
		$items   = is_array( $payload['items'] ?? null ) ? $payload['items'] : array();
		$global  = ! empty( $payload['global'] );

		$this->db->bulk_items( $action, $items, $global );
		$list = $this->db->query_items(
			array(
				'per_page' => (int) ( $request->get_param( 'per_page' ) ?: 25 ),
				'page'     => (int) ( $request->get_param( 'page' ) ?: 0 ),
			)
		);

		return new WP_REST_Response( $list, 200 );
	}

	/**
	 * GET /redirection/v1/group
	 *
	 * @return WP_REST_Response
	 */
	public function get_groups(): WP_REST_Response {
		return new WP_REST_Response( $this->db->query_groups(), 200 );
	}

	/**
	 * POST /redirection/v1/group
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_group( WP_REST_Request $request ) {
		$payload = $this->get_payload( $request );
		unset( $payload['id'] );
		$group = $this->db->save_group( $payload );
		if ( is_wp_error( $group ) ) {
			return $group;
		}
		$all = $this->db->query_groups();
		return new WP_REST_Response(
			array(
				'item'  => $group,
				'items' => $all['items'],
				'total' => $all['total'],
			),
			200
		);
	}

	/**
	 * POST|PUT /redirection/v1/group/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_group( WP_REST_Request $request ) {
		$payload       = $this->get_payload( $request );
		$payload['id'] = absint( $request->get_param( 'id' ) );
		$group         = $this->db->save_group( $payload );
		if ( is_wp_error( $group ) ) {
			return $group;
		}
		return new WP_REST_Response( array( 'item' => $group ), 200 );
	}

	/**
	 * POST /redirection/v1/bulk/group/(delete|enable|disable)
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function bulk_groups( WP_REST_Request $request ): WP_REST_Response {
		$payload = $this->get_payload( $request );
		$action  = (string) $request->get_param( 'bulk' );
		$items   = is_array( $payload['items'] ?? null ) ? $payload['items'] : array();
		$this->db->bulk_groups( $action, $items );
		return new WP_REST_Response( $this->db->query_groups(), 200 );
	}

	/**
	 * GET /redirection/v1/log
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_logs( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->db->query_logs(
				'logs',
				array(
					'filterBy' => $request->get_param( 'filterBy' ) ?: array(),
					'per_page' => $request->get_param( 'per_page' ) ?: 25,
					'page'     => $request->get_param( 'page' ) ?: 0,
				)
			),
			200
		);
	}

	/**
	 * DELETE /redirection/v1/log
	 *
	 * @return WP_REST_Response
	 */
	public function delete_all_logs(): WP_REST_Response {
		$this->db->delete_logs( 'logs', array(), true );
		return new WP_REST_Response(
			array(
				'items' => array(),
				'total' => 0,
			),
			200
		);
	}

	/**
	 * POST /redirection/v1/bulk/log/delete
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function bulk_delete_logs( WP_REST_Request $request ): WP_REST_Response {
		$payload = $this->get_payload( $request );
		$this->db->delete_logs( 'logs', is_array( $payload['items'] ?? null ) ? $payload['items'] : array(), ! empty( $payload['global'] ) );
		return new WP_REST_Response( $this->db->query_logs( 'logs' ), 200 );
	}

	/**
	 * GET /redirection/v1/404
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_404s( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->db->query_logs(
				'404',
				array(
					'filterBy' => $request->get_param( 'filterBy' ) ?: array(),
					'per_page' => $request->get_param( 'per_page' ) ?: 25,
					'page'     => $request->get_param( 'page' ) ?: 0,
				)
			),
			200
		);
	}

	/**
	 * POST /redirection/v1/bulk/404/delete
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function bulk_delete_404s( WP_REST_Request $request ): WP_REST_Response {
		$payload = $this->get_payload( $request );
		$this->db->delete_logs( '404', is_array( $payload['items'] ?? null ) ? $payload['items'] : array(), ! empty( $payload['global'] ) );
		return new WP_REST_Response( $this->db->query_logs( '404' ), 200 );
	}

	/**
	 * GET /redirection/v1/setting
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'settings' => $this->db->get_options(),
				'groups'   => $this->db->query_groups()['items'],
			),
			200
		);
	}

	/**
	 * POST /redirection/v1/setting
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function save_settings( WP_REST_Request $request ): WP_REST_Response {
		$payload = $this->get_payload( $request );
		$current = $this->db->get_options();
		$allowed = array( 'expire_redirect', 'expire_404', 'ip_logging', 'monitor_post', 'monitor_types', 'flag_case', 'flag_trailing', 'flag_query', 'track_hits', 'log_404' );

		foreach ( $allowed as $key ) {
			if ( array_key_exists( $key, $payload ) ) {
				$current[ $key ] = $payload[ $key ];
			}
		}

		update_option( 'redirection_options', $current );
		return new WP_REST_Response( array( 'settings' => $current ), 200 );
	}

	/**
	 * GET|POST /redirection/v1/plugin/test
	 *
	 * @return WP_REST_Response
	 */
	public function plugin_test(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'success' => true,
				'engine'  => 'WP Super Toolkit Redirection Compatible API',
				'version' => WPST_VERSION,
			),
			200
		);
	}

	/**
	 * GET /redirection/v1/export/{module}/{format}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function export_redirects( WP_REST_Request $request ): WP_REST_Response {
		$format = (string) $request->get_param( 'format' );
		// Export every rule (Redirection does), paging through the 200-row query cap.
		$items = array();
		$page  = 0;
		do {
			$res   = $this->db->query_items(
				array(
					'per_page' => 200,
					'page'     => $page,
				)
			);
			$batch = $res['items'];
			$items = array_merge( $items, $batch );
			++$page;
		} while ( count( $batch ) >= 200 && count( $items ) < (int) $res['total'] );

		if ( 'json' === $format ) {
			$data = wp_json_encode(
				array(
					'plugin'    => array(
						'version' => WPST_VERSION,
						'date'    => gmdate( 'c' ),
					),
					'groups'    => $this->db->query_groups()['items'],
					'redirects' => $items,
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			);
		} elseif ( 'csv' === $format ) {
			$fh = fopen( 'php://temp', 'r+' );
			if ( false !== $fh ) {
				fputcsv( $fh, array( 'source', 'target', 'regex', 'type', 'code', 'match', 'hits', 'title' ), ',', '"', '\\' );
				foreach ( $items as $item ) {
					fputcsv(
						$fh,
						array(
							$item['url'],
							(string) ( $item['action_data']['url'] ?? '' ),
							$item['regex'] ? '1' : '0',
							$item['action_type'],
							$item['action_code'],
							$item['match_type'],
							$item['hits'],
							$item['title'],
						),
						',',
						'"',
						'\\'
					);
				}
				rewind( $fh );
				$data = (string) stream_get_contents( $fh );
				fclose( $fh );
			} else {
				$data = '';
			}
		} elseif ( 'apache' === $format ) {
			$lines = array( '# Generated by WP Super Toolkit (Redirection Compatible)', '<IfModule mod_rewrite.c>', 'RewriteEngine On' );
			foreach ( $items as $item ) {
				if ( 'enabled' !== $item['status'] || 'url' !== $item['action_type'] ) {
					continue;
				}
				$target = (string) ( $item['action_data']['url'] ?? '' );
				if ( '' === $target ) {
					continue;
				}
				$src     = ltrim( $item['url'], '/' );
				$pattern = $item['regex'] ? $src : '^' . str_replace( '\-', '-', preg_quote( $src, '/' ) ) . '$';
				$lines[] = sprintf( 'RewriteRule %s %s [R=%d,L]', $pattern, $target, (int) $item['action_code'] );
			}
			$lines[] = '</IfModule>';
			$data    = implode( "\n", $lines ) . "\n";
		} else {
			// Nginx rules.
			$lines = array( '# Generated by WP Super Toolkit (Redirection Compatible)' );
			foreach ( $items as $item ) {
				if ( 'enabled' !== $item['status'] || 'url' !== $item['action_type'] ) {
					continue;
				}
				$target = (string) ( $item['action_data']['url'] ?? '' );
				if ( '' === $target ) {
					continue;
				}
				$flag    = 301 === (int) $item['action_code'] ? 'permanent' : 'redirect';
				$pattern = $item['regex'] ? $item['url'] : '^' . $item['url'] . '$';
				$lines[] = sprintf( 'rewrite "%s" "%s" %s;', $pattern, $target, $flag );
			}
			$data = implode( "\n", $lines ) . "\n";
		}

		return new WP_REST_Response(
			array(
				'data'  => $data,
				'total' => count( $items ),
			),
			200
		);
	}

	/**
	 * POST /redirection/v1/import/file/{group_id} (accepts JSON or CSV string in `content` or uploaded file).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_redirects( WP_REST_Request $request ) {
		$group_id = max( 1, absint( $request->get_param( 'group_id' ) ) );
		$payload  = $this->get_payload( $request );
		$content  = (string) ( $payload['content'] ?? '' );

		if ( '' === $content ) {
			$files = $request->get_file_params();
			if ( ! empty( $files['file']['tmp_name'] ) && is_readable( (string) $files['file']['tmp_name'] ) ) {
				$content = (string) file_get_contents( (string) $files['file']['tmp_name'] );
			}
		}

		if ( '' === trim( $content ) ) {
			return new WP_Error( 'wpst_redir_empty_import', __( '导入内容不能为空。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$imported = 0;
		$trimmed  = ltrim( $content );
		if ( '{' === $trimmed[0] || '[' === $trimmed[0] ) {
			$decoded = json_decode( $content, true );
			$list    = is_array( $decoded['redirects'] ?? null ) ? $decoded['redirects'] : ( is_array( $decoded ) ? $decoded : array() );
			foreach ( $list as $item ) {
				if ( ! is_array( $item ) || empty( $item['url'] ) ) {
					continue;
				}
				unset( $item['id'] );
				$item['group_id'] = $group_id;
				$saved            = $this->db->save_item( $item );
				if ( ! is_wp_error( $saved ) ) {
					++$imported;
				}
			}
		} else {
			$lines = preg_split( '/\r\n|\r|\n/', $content );
			if ( is_array( $lines ) ) {
				foreach ( $lines as $idx => $line ) {
					$line = trim( $line );
					if ( '' === $line ) {
						continue;
					}
					$cols = str_getcsv( $line, ',', '"', '\\' );
					if ( 0 === $idx && isset( $cols[0] ) && strtolower( trim( (string) $cols[0] ) ) === 'source' ) {
						continue;
					}
					if ( count( $cols ) < 2 ) {
						continue;
					}
					$saved = $this->db->save_item(
						array(
							'url'         => trim( (string) $cols[0] ),
							'action_data' => array( 'url' => trim( (string) $cols[1] ) ),
							'regex'       => ! empty( $cols[2] ) && '1' === trim( (string) $cols[2] ),
							'action_type' => ! empty( $cols[3] ) ? trim( (string) $cols[3] ) : 'url',
							'action_code' => ! empty( $cols[4] ) ? absint( $cols[4] ) : 301,
							'group_id'    => $group_id,
						)
					);
					if ( ! is_wp_error( $saved ) ) {
						++$imported;
					}
				}
			}
		}

		return new WP_REST_Response( array( 'imported' => $imported ), 200 );
	}
}
