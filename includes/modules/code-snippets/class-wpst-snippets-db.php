<?php
/**
 * Code Snippets compatible database repository.
 *
 * Directly reads and writes `{$wpdb->prefix}snippets` (and `{$wpdb->base_prefix}ms_snippets`
 * for network snippets) with dynamic column detection for v3/v4 compatibility.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Snippets_DB {

	/**
	 * Cached column lists per table name.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $table_columns = array();

	/**
	 * Allowed snippet scopes.
	 *
	 * @var array<int, string>
	 */
	public const ALLOWED_SCOPES = array(
		'global',
		'admin',
		'front-end',
		'single-use',
		'content',
		'head-content',
		'footer-content',
		'site-css',
		'admin-css',
		'site-head-js',
		'site-footer-js',
	);

	/**
	 * Return table name for site or network snippets.
	 *
	 * @param bool $network Whether to use multisite network table.
	 * @return string
	 */
	public function get_table_name( bool $network = false ): string {
		global $wpdb;
		if ( $network && is_multisite() ) {
			return $wpdb->base_prefix . 'ms_snippets';
		}
		return $wpdb->prefix . 'snippets';
	}

	/**
	 * Inspect existing columns on the snippets table to support both v3 and v4 schemas.
	 *
	 * @param bool $network Whether multisite table.
	 * @return array<int, string>
	 */
	public function get_columns( bool $network = false ): array {
		global $wpdb;
		$table = $this->get_table_name( $network );

		if ( isset( self::$table_columns[ $table ] ) ) {
			return self::$table_columns[ $table ];
		}

		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		if ( ! is_array( $cols ) || empty( $cols ) ) {
			$cols = array( 'id', 'name', 'description', 'code', 'tags', 'scope', 'priority', 'active', 'modified', 'revision', 'cloud_id' );
		}

		self::$table_columns[ $table ] = $cols;
		return $cols;
	}

	/**
	 * Reset cached columns (useful in tests).
	 *
	 * @return void
	 */
	public static function clear_column_cache(): void {
		self::$table_columns = array();
	}

	/**
	 * Normalize a DB row into a consistent snippet array.
	 *
	 * @param array<string, mixed>|object $row     Database row.
	 * @param bool                        $network Multisite flag.
	 * @return array<string, mixed>
	 */
	public function normalize_row( $row, bool $network = false ): array {
		$r = is_object( $row ) ? get_object_vars( $row ) : (array) $row;

		$raw_tags = isset( $r['tags'] ) ? (string) $r['tags'] : '';
		$tags     = array();
		if ( '' !== trim( $raw_tags ) ) {
			foreach ( explode( ',', $raw_tags ) as $tag ) {
				$t = trim( $tag );
				if ( '' !== $t ) {
					$tags[] = $t;
				}
			}
		}

		$description = isset( $r['description'] ) ? (string) $r['description'] : '';
		$errors      = get_option( 'wpst_snippet_errors', array() );
		$id          = isset( $r['id'] ) ? (int) $r['id'] : 0;
		$code_error  = ( is_array( $errors ) && isset( $errors[ $id ] ) ) ? $errors[ $id ] : null;

		return array(
			'id'             => $id,
			'name'           => isset( $r['name'] ) ? (string) $r['name'] : '',
			'desc'           => $description,
			'description'    => $description,
			'code'           => isset( $r['code'] ) ? (string) $r['code'] : '',
			'tags'           => array_values( array_unique( $tags ) ),
			'scope'          => isset( $r['scope'] ) && in_array( (string) $r['scope'], self::ALLOWED_SCOPES, true ) ? (string) $r['scope'] : 'global',
			'priority'       => isset( $r['priority'] ) ? (int) $r['priority'] : 10,
			'active'         => ! empty( $r['active'] ),
			'network'        => $network,
			'shared_network' => false,
			'modified'       => isset( $r['modified'] ) ? (string) $r['modified'] : '',
			'revision'       => isset( $r['revision'] ) ? (int) $r['revision'] : 1,
			'cloud_id'       => isset( $r['cloud_id'] ) ? $r['cloud_id'] : null,
			'code_error'     => $code_error,
		);
	}

	/**
	 * Fetch snippets with optional filtering, sorting, and pagination.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function query_snippets( array $args = array() ): array {
		global $wpdb;

		$network = ! empty( $args['network'] );
		$table   = $this->get_table_name( $network );

		$where  = array( '1=1' );
		$params = array();

		if ( isset( $args['scope'] ) && ( is_array( $args['scope'] ) ? ! empty( $args['scope'] ) : '' !== (string) $args['scope'] ) ) {
			if ( is_array( $args['scope'] ) ) {
				$scopes       = array_values( array_intersect( $args['scope'], self::ALLOWED_SCOPES ) );
				if ( ! empty( $scopes ) ) {
					$placeholders = implode( ',', array_fill( 0, count( $scopes ), '%s' ) );
					$where[]      = "scope IN ({$placeholders})";
					$params       = array_merge( $params, $scopes );
				}
			} elseif ( in_array( (string) $args['scope'], self::ALLOWED_SCOPES, true ) ) {
				$where[]  = 'scope = %s';
				$params[] = (string) $args['scope'];
			}
		}

		if ( isset( $args['active'] ) && null !== $args['active'] && '' !== $args['active'] ) {
			$where[]  = 'active = %d';
			$params[] = filter_var( $args['active'], FILTER_VALIDATE_BOOLEAN ) ? 1 : 0;
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(name LIKE %s OR description LIKE %s OR code LIKE %s OR tags LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		if ( ! empty( $args['tag'] ) ) {
			$tag_like = '%' . $wpdb->esc_like( (string) $args['tag'] ) . '%';
			$where[]  = 'tags LIKE %s';
			$params[] = $tag_like;
		}

		$where_sql = implode( ' AND ', $where );

		$allowed_orderby = array( 'id', 'name', 'priority', 'modified', 'active', 'scope' );
		$orderby         = isset( $args['orderby'] ) && in_array( (string) $args['orderby'], $allowed_orderby, true ) ? (string) $args['orderby'] : 'priority';
		$order           = ( isset( $args['order'] ) && strtoupper( (string) $args['order'] ) === 'DESC' ) ? 'DESC' : 'ASC';

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

		$sql        = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order}, id ASC";
		$sql_params = $params;

		if ( isset( $args['per_page'] ) && (int) $args['per_page'] > 0 ) {
			$per_page     = min( 500, max( 1, (int) $args['per_page'] ) );
			$page         = max( 1, (int) ( $args['page'] ?? 1 ) );
			$offset       = ( $page - 1 ) * $per_page;
			$sql         .= ' LIMIT %d OFFSET %d';
			$sql_params[] = $per_page;
			$sql_params[] = $offset;
		}

		$rows = empty( $sql_params )
			? $wpdb->get_results( $sql, ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( $sql, $sql_params ), ARRAY_A );

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = $this->normalize_row( $row, $network );
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Fetch active snippets for given scopes ordered by priority ASC, id ASC.
	 *
	 * @param array<int, string> $scopes  Scopes to fetch.
	 * @param bool               $network Multisite table flag.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_active_snippets( array $scopes = array(), bool $network = false ): array {
		$res = $this->query_snippets(
			array(
				'network' => $network,
				'active'  => true,
				'scope'   => $scopes,
				'orderby' => 'priority',
				'order'   => 'ASC',
			)
		);
		return $res['items'];
	}

	/**
	 * Get a single snippet by ID.
	 *
	 * @param int  $id      Snippet ID.
	 * @param bool $network Multisite flag.
	 * @return array<string, mixed>|null
	 */
	public function get_snippet( int $id, bool $network = false ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}

		$table = $this->get_table_name( $network );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->normalize_row( $row, $network );
	}

	/**
	 * Create or update a snippet.
	 *
	 * @param array<string, mixed> $data    Snippet fields.
	 * @param bool                 $network Multisite flag.
	 * @return array<string, mixed>|WP_Error
	 */
	public function save_snippet( array $data, bool $network = false ) {
		global $wpdb;

		$table    = $this->get_table_name( $network );
		$columns  = $this->get_columns( $network );
		$id       = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$existing = $id > 0 ? $this->get_snippet( $id, $network ) : null;

		$name = $existing ? $existing['name'] : '';
		if ( array_key_exists( 'name', $data ) ) {
			$name = sanitize_text_field( (string) $data['name'] );
		} elseif ( array_key_exists( 'title', $data ) ) {
			$name = sanitize_text_field( (string) $data['title'] );
		}

		$description = $existing ? $existing['description'] : '';
		if ( array_key_exists( 'desc', $data ) ) {
			$description = wp_kses_post( (string) $data['desc'] );
		} elseif ( array_key_exists( 'description', $data ) ) {
			$description = wp_kses_post( (string) $data['description'] );
		}

		$code = array_key_exists( 'code', $data ) ? (string) $data['code'] : ( $existing ? $existing['code'] : '' );

		$tags_arr = $existing ? $existing['tags'] : array();
		if ( array_key_exists( 'tags', $data ) ) {
			if ( is_array( $data['tags'] ) ) {
				$tags_arr = array_filter( array_map( static fn( $t ) => sanitize_text_field( trim( (string) $t ) ), $data['tags'] ) );
			} else {
				$tags_arr = array_filter( array_map( static fn( $t ) => sanitize_text_field( trim( $t ) ), explode( ',', (string) $data['tags'] ) ) );
			}
		}
		$tags_str = implode( ', ', array_values( array_unique( $tags_arr ) ) );

		$scope = $existing ? $existing['scope'] : 'global';
		if ( array_key_exists( 'scope', $data ) && in_array( (string) $data['scope'], self::ALLOWED_SCOPES, true ) ) {
			$scope = (string) $data['scope'];
		}

		$priority = array_key_exists( 'priority', $data ) ? (int) $data['priority'] : ( $existing ? $existing['priority'] : 10 );
		$active   = array_key_exists( 'active', $data )
			? ( filter_var( $data['active'], FILTER_VALIDATE_BOOLEAN ) ? 1 : 0 )
			: ( $existing && $existing['active'] ? 1 : 0 );

		$now      = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
		$revision = $existing ? ( (int) $existing['revision'] + 1 ) : 1;

		$row_data = array(
			'name'        => $name,
			'description' => $description,
			'code'        => $code,
			'tags'        => $tags_str,
			'scope'       => $scope,
			'priority'    => $priority,
			'active'      => $active,
			'modified'    => $now,
		);

		if ( in_array( 'revision', $columns, true ) ) {
			$row_data['revision'] = $revision;
		}

		if ( in_array( 'cloud_id', $columns, true ) && array_key_exists( 'cloud_id', $data ) ) {
			$row_data['cloud_id'] = null === $data['cloud_id'] ? null : sanitize_text_field( (string) $data['cloud_id'] );
		}

		// Filter to existing columns for full backward compatibility.
		$filtered = array();
		foreach ( $row_data as $col => $val ) {
			if ( in_array( $col, $columns, true ) ) {
				$filtered[ $col ] = $val;
			}
		}

		if ( $existing ) {
			$updated = $wpdb->update( $table, $filtered, array( 'id' => $id ) );
			if ( false === $updated ) {
				return new WP_Error( 'wpst_snippet_update_failed', __( '更新代码片段失败。', 'wp-super-toolkit' ), array( 'status' => 500 ) );
			}
			$this->clear_snippet_error( $id );
			return $this->get_snippet( $id, $network );
		}

		$inserted = $wpdb->insert( $table, $filtered );
		if ( false === $inserted ) {
			return new WP_Error( 'wpst_snippet_create_failed', __( '创建代码片段失败。', 'wp-super-toolkit' ), array( 'status' => 500 ) );
		}

		$new_id = (int) $wpdb->insert_id;
		return $this->get_snippet( $new_id, $network );
	}

	/**
	 * Set snippet active state.
	 *
	 * @param int  $id      Snippet ID.
	 * @param bool $active  New active flag.
	 * @param bool $network Multisite flag.
	 * @return array<string, mixed>|WP_Error
	 */
	public function set_active( int $id, bool $active, bool $network = false ) {
		global $wpdb;
		$existing = $this->get_snippet( $id, $network );
		if ( ! $existing ) {
			return new WP_Error( 'wpst_snippet_not_found', __( '未找到指定的代码片段。', 'wp-super-toolkit' ), array( 'status' => 404 ) );
		}

		$table = $this->get_table_name( $network );
		$wpdb->update(
			$table,
			array(
				'active'   => $active ? 1 : 0,
				'modified' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id )
		);

		if ( ! $active ) {
			$this->clear_snippet_error( $id );
		}

		return $this->get_snippet( $id, $network );
	}

	/**
	 * Delete snippet by ID.
	 *
	 * @param int  $id      Snippet ID.
	 * @param bool $network Multisite flag.
	 * @return bool
	 */
	public function delete_snippet( int $id, bool $network = false ): bool {
		global $wpdb;
		if ( $id <= 0 ) {
			return false;
		}
		$table   = $this->get_table_name( $network );
		$deleted = $wpdb->delete( $table, array( 'id' => $id ) );
		$this->clear_snippet_error( $id );
		return false !== $deleted && (int) $deleted > 0;
	}

	/**
	 * Record a runtime or parse error for a snippet.
	 *
	 * @param int    $id      Snippet ID.
	 * @param string $message Error message.
	 * @param int    $line    Error line.
	 * @return void
	 */
	public function record_snippet_error( int $id, string $message, int $line = 0 ): void {
		$errors = get_option( 'wpst_snippet_errors', array() );
		if ( ! is_array( $errors ) ) {
			$errors = array();
		}
		$errors[ $id ] = array(
			'message' => $message,
			'line'    => $line,
			'time'    => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( 'wpst_snippet_errors', $errors, false );
	}

	/**
	 * Clear recorded error for a snippet.
	 *
	 * @param int $id Snippet ID.
	 * @return void
	 */
	public function clear_snippet_error( int $id ): void {
		$errors = get_option( 'wpst_snippet_errors', array() );
		if ( is_array( $errors ) && isset( $errors[ $id ] ) ) {
			unset( $errors[ $id ] );
			update_option( 'wpst_snippet_errors', $errors, false );
		}
	}
}
