<?php
/**
 * Redirection compatible database repository.
 *
 * Directly reads and writes `redirection_items`, `redirection_groups`,
 * `redirection_logs`, and `redirection_404` with dynamic column detection
 * for seamless compatibility across Redirection 4.x / 5.x installations.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// SQL here interpolates only table names ($wpdb tables and this plugin's own), integer IDs that went
// through absint()/intval(), and fixed conditions; every other value is passed through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

class WPST_Redirection_DB {

	/**
	 * Cached columns per table.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $table_columns = array();

	/**
	 * Table name helpers.
	 *
	 * @param string $suffix Table suffix (items, groups, logs, 404).
	 * @return string
	 */
	public function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'redirection_' . $suffix;
	}

	/**
	 * Return actual DB columns for a given table.
	 *
	 * @param string $suffix Table suffix.
	 * @return array<int, string>
	 */
	public function get_columns( string $suffix ): array {
		global $wpdb;
		$table = $this->table( $suffix );
		if ( isset( self::$table_columns[ $table ] ) ) {
			return self::$table_columns[ $table ];
		}
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		if ( ! is_array( $cols ) ) {
			$cols = array();
		}
		self::$table_columns[ $table ] = $cols;
		return $cols;
	}

	/**
	 * Reset cached column names (useful in tests).
	 *
	 * @return void
	 */
	public static function clear_column_cache(): void {
		self::$table_columns = array();
	}

	/**
	 * Compute Redirection-compatible indexed `match_url` from a source URL.
	 *
	 * @param string $url   Source URL or pattern.
	 * @param bool   $regex Whether pattern is a regex.
	 * @return string
	 */
	public static function normalize_match_url( string $url, bool $regex = false ): string {
		if ( $regex ) {
			return 'regex';
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = $url;
		}

		$path = '/' . ltrim( strtolower( $path ), '/' );
		if ( '/' !== $path ) {
			$path = rtrim( $path, '/' );
		}

		return substr( $path, 0, 2000 );
	}

	/**
	 * Decode stored `match_data` JSON into normalized structure.
	 *
	 * @param mixed $raw Raw DB value or array.
	 * @return array<string, mixed>
	 */
	public static function decode_match_data( $raw ): array {
		$defaults = array(
			'source' => array(
				'flag_query'    => 'exact',
				'flag_case'     => true,
				'flag_trailing' => true,
				'flag_regex'    => false,
			),
		);

		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			}
		}

		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		$source = isset( $raw['source'] ) && is_array( $raw['source'] ) ? $raw['source'] : array();
		return array_merge(
			$raw,
			array(
				'source' => array_merge( $defaults['source'], $source ),
			)
		);
	}

	/**
	 * Decode stored `action_data` (plain URL string, PHP serialized array, or JSON) to array.
	 *
	 * @param mixed  $raw         Stored value.
	 * @param string $match_type  Match type.
	 * @param string $action_type Action type.
	 * @return array<string, mixed>
	 */
	public static function decode_action_data( $raw, string $match_type = 'url', string $action_type = 'url' ): array {
		if ( is_array( $raw ) ) {
			return $raw;
		}

		$str = (string) $raw;
		if ( '' === $str ) {
			return array();
		}

		// Try PHP unserialize first (standard Redirection format for conditional matchers).
		if ( function_exists( 'maybe_unserialize' ) ) {
			$unser = maybe_unserialize( $str );
			if ( is_array( $unser ) ) {
				return $unser;
			}
		}

		// Try JSON object.
		if ( '{' === $str[0] || '[' === $str[0] ) {
			$json = json_decode( $str, true );
			if ( is_array( $json ) ) {
				return $json;
			}
		}

		if ( in_array( $action_type, array( 'url', 'pass' ), true ) && 'url' === $match_type ) {
			return array( 'url' => $str );
		}

		return array( 'url' => $str );
	}

	/**
	 * Encode `action_data` for DB storage compatible with Redirection.
	 *
	 * @param mixed  $input       Input action_data (string or array).
	 * @param string $match_type  Match type.
	 * @param string $action_type Action type.
	 * @return string
	 */
	public static function encode_action_data( $input, string $match_type = 'url', string $action_type = 'url' ): string {
		if ( is_string( $input ) ) {
			return $input;
		}
		if ( ! is_array( $input ) ) {
			return '';
		}
		if ( 'url' === $match_type && in_array( $action_type, array( 'url', 'pass' ), true ) && isset( $input['url'] ) && 1 === count( $input ) ) {
			return (string) $input['url'];
		}
		return function_exists( 'maybe_serialize' ) ? (string) maybe_serialize( $input ) : serialize( $input ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fallback for maybe_serialize(); same storage format as the Redirection plugin.
	}

	/**
	 * Normalize a DB redirect item row into Redirection REST JSON schema.
	 *
	 * @param array<string, mixed>|object $row Database row.
	 * @return array<string, mixed>
	 */
	public function normalize_item( $row ): array {
		$r           = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
		$match_type  = (string) ( $r['match_type'] ?? 'url' );
		$action_type = (string) ( $r['action_type'] ?? 'url' );
		$regex       = ! empty( $r['regex'] );
		$match_data  = self::decode_match_data( $r['match_data'] ?? '' );
		$match_data['source']['flag_regex'] = $regex || ! empty( $match_data['source']['flag_regex'] );

		$last_access = (string) ( $r['last_access'] ?? '1970-01-01 00:00:00' );
		if ( '0000-00-00 00:00:00' === $last_access || '1970-01-01 00:00:00' === $last_access ) {
			$last_access_display = '-';
		} else {
			$last_access_display = $last_access;
		}

		return array(
			'id'          => (int) ( $r['id'] ?? 0 ),
			'url'         => (string) ( $r['url'] ?? '' ),
			'match_url'   => (string) ( $r['match_url'] ?? '' ),
			'match_data'  => $match_data,
			'action_code' => (int) ( $r['action_code'] ?? 301 ),
			'action_type' => $action_type,
			'action_data' => self::decode_action_data( $r['action_data'] ?? '', $match_type, $action_type ),
			'match_type'  => $match_type,
			'title'       => (string) ( $r['title'] ?? '' ),
			'hits'        => (int) ( $r['last_count'] ?? 0 ),
			'last_count'  => (int) ( $r['last_count'] ?? 0 ),
			'regex'       => $regex,
			'group_id'    => (int) ( $r['group_id'] ?? 1 ),
			'position'    => (int) ( $r['position'] ?? 0 ),
			'last_access' => $last_access_display,
			'enabled'     => ( (string) ( $r['status'] ?? 'enabled' ) ) === 'enabled',
			'status'      => ( (string) ( $r['status'] ?? 'enabled' ) ) === 'disabled' ? 'disabled' : 'enabled',
		);
	}

	/**
	 * Query redirect items with Redirection-compatible filters and pagination (0-indexed page).
	 *
	 * @param array<string, mixed> $args Filter/sort/pagination params.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function query_items( array $args = array() ): array {
		global $wpdb;
		$table = $this->table( 'items' );

		$where  = array( '1=1' );
		$params = array();
		$filter = isset( $args['filterBy'] ) && is_array( $args['filterBy'] ) ? $args['filterBy'] : array();

		if ( ! empty( $filter['status'] ) && in_array( $filter['status'], array( 'enabled', 'disabled' ), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $filter['status'];
		}
		if ( ! empty( $filter['url'] ) ) {
			$where[]  = 'url LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filter['url'] ) . '%';
		}
		if ( ! empty( $filter['url-match'] ) ) {
			if ( 'regular' === $filter['url-match'] ) {
				$where[] = 'regex = 1';
			} elseif ( 'plain' === $filter['url-match'] ) {
				$where[] = 'regex = 0';
			}
		}
		if ( ! empty( $filter['match'] ) ) {
			$where[]  = 'match_type = %s';
			$params[] = sanitize_text_field( (string) $filter['match'] );
		}
		if ( ! empty( $filter['action'] ) ) {
			$where[]  = 'action_type = %s';
			$params[] = sanitize_text_field( (string) $filter['action'] );
		}
		if ( ! empty( $filter['http'] ) ) {
			$where[]  = 'action_code = %d';
			$params[] = absint( $filter['http'] );
		}
		if ( ! empty( $filter['target'] ) ) {
			$where[]  = 'action_data LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filter['target'] ) . '%';
		}
		if ( ! empty( $filter['title'] ) ) {
			$where[]  = 'title LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filter['title'] ) . '%';
		}
		if ( isset( $filter['group'] ) && '' !== (string) $filter['group'] ) {
			$where[]  = 'group_id = %d';
			$params[] = absint( $filter['group'] );
		}
		if ( isset( $filter['id'] ) && '' !== (string) $filter['id'] ) {
			$where[]  = 'id = %d';
			$params[] = absint( $filter['id'] );
		}

		$where_sql = implode( ' AND ', $where );

		$orderby_map = array(
			'source'      => 'url',
			'url'         => 'url',
			'last_count'  => 'last_count',
			'hits'        => 'last_count',
			'last_access' => 'last_access',
			'position'    => 'position',
			'id'          => 'id',
		);
		$req_orderby = (string) ( $args['orderby'] ?? 'id' );
		$orderby     = $orderby_map[ $req_orderby ] ?? 'id';
		$direction   = ( isset( $args['direction'] ) && strtoupper( (string) $args['direction'] ) === 'ASC' ) ? 'ASC' : 'DESC';

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

		$per_page = min( 200, max( 1, (int) ( $args['per_page'] ?? 25 ) ) );
		$page     = max( 0, (int) ( $args['page'] ?? 0 ) );
		$offset   = $page * $per_page;

		$sql          = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$direction}, id DESC LIMIT %d OFFSET %d";
		$sql_params   = $params;
		$sql_params[] = $per_page;
		$sql_params[] = $offset;

		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $sql_params ), ARRAY_A );
		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = $this->normalize_item( $row );
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Fetch a single redirect item by ID.
	 *
	 * @param int $id Item ID.
	 * @return array<string, mixed>|null
	 */
	public function get_item( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$table = $this->table( 'items' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $this->normalize_item( $row ) : null;
	}

	/**
	 * Fetch candidate enabled redirect rows matching a normalized path or regex.
	 *
	 * @param string $normalized_path Normalized request path.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_candidates_for_path( $normalized_path ): array {
		global $wpdb;
		// One or more normalized forms of the path (raw and percent-decoded).
		$paths = array_values( array_unique( array_map( 'strval', (array) $normalized_path ) ) );
		if ( empty( $paths ) ) {
			$paths = array( '/' );
		}
		$items_table  = $this->table( 'items' );
		$groups_table = $this->table( 'groups' );

		$sql = "SELECT r.*, g.tracking AS group_tracking
				FROM {$items_table} r
				LEFT JOIN {$groups_table} g ON r.group_id = g.id
				WHERE r.status = 'enabled'
				  AND (g.status = 'enabled' OR g.status IS NULL)
				  AND r.match_url IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ", 'regex')
				ORDER BY r.position ASC, r.id ASC";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$paths ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create or update a redirect rule.
	 *
	 * @param array<string, mixed> $data Redirect fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public function save_item( array $data ) {
		global $wpdb;
		$table    = $this->table( 'items' );
		$id       = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$existing = $id > 0 ? $this->get_item( $id ) : null;

		$url = array_key_exists( 'url', $data ) ? trim( (string) $data['url'] ) : ( $existing ? $existing['url'] : '' );
		if ( '' === $url ) {
			return new WP_Error( 'wpst_redir_empty_url', __( '源 URL 不能为空。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$match_data = self::decode_match_data( $data['match_data'] ?? ( $existing['match_data'] ?? array() ) );
		$regex      = array_key_exists( 'regex', $data )
			? ( filter_var( $data['regex'], FILTER_VALIDATE_BOOLEAN ) ? 1 : 0 )
			: ( ! empty( $match_data['source']['flag_regex'] ) ? 1 : ( $existing && $existing['regex'] ? 1 : 0 ) );

		$match_data['source']['flag_regex'] = (bool) $regex;
		$match_url                          = self::normalize_match_url( $url, (bool) $regex );

		$match_type  = sanitize_text_field( (string) ( $data['match_type'] ?? ( $existing['match_type'] ?? 'url' ) ) );
		$action_type = sanitize_text_field( (string) ( $data['action_type'] ?? ( $existing['action_type'] ?? 'url' ) ) );
		$action_code = isset( $data['action_code'] ) ? absint( $data['action_code'] ) : ( $existing ? (int) $existing['action_code'] : 301 );
		$group_id    = isset( $data['group_id'] ) ? absint( $data['group_id'] ) : ( $existing ? (int) $existing['group_id'] : 1 );
		$position    = isset( $data['position'] ) ? absint( $data['position'] ) : ( $existing ? (int) $existing['position'] : 0 );
		$title       = array_key_exists( 'title', $data ) ? sanitize_text_field( (string) $data['title'] ) : ( $existing ? $existing['title'] : '' );

		if ( array_key_exists( 'status', $data ) ) {
			$status = 'disabled' === (string) $data['status'] ? 'disabled' : 'enabled';
		} elseif ( array_key_exists( 'enabled', $data ) ) {
			$status = filter_var( $data['enabled'], FILTER_VALIDATE_BOOLEAN ) ? 'enabled' : 'disabled';
		} else {
			$status = $existing ? $existing['status'] : 'enabled';
		}

		$raw_action_data = array_key_exists( 'action_data', $data )
			? $data['action_data']
			: ( $existing ? $existing['action_data'] : array( 'url' => '/' ) );
		$action_data_str = self::encode_action_data( $raw_action_data, $match_type, $action_type );

		$row_data = array(
			'url'         => $url,
			'match_url'   => $match_url,
			'match_data'  => wp_json_encode( $match_data ),
			'regex'       => $regex,
			'position'    => $position,
			'group_id'    => max( 1, $group_id ),
			'status'      => $status,
			'action_type' => $action_type,
			'action_code' => $action_code,
			'action_data' => $action_data_str,
			'match_type'  => $match_type,
			'title'       => $title,
		);

		if ( $existing ) {
			$updated = $wpdb->update( $table, $row_data, array( 'id' => $id ) );
			if ( false === $updated ) {
				return new WP_Error( 'wpst_redir_update_failed', __( '更新重定向规则失败。', 'wp-super-toolkit' ), array( 'status' => 500 ) );
			}
			return $this->after_save( $this->get_item( $id ) );
		}

		$row_data['last_count']  = 0;
		$row_data['last_access'] = '1970-01-01 00:00:00';
		$inserted                = $wpdb->insert( $table, $row_data );
		if ( false === $inserted ) {
			return new WP_Error( 'wpst_redir_create_failed', __( '创建重定向规则失败。', 'wp-super-toolkit' ), array( 'status' => 500 ) );
		}
		return $this->after_save( $this->get_item( (int) $wpdb->insert_id ) );
	}

	/**
	 * Tell listeners (the page cache) that a rule was saved, so a cached copy of its source URL
	 * does not keep hiding the redirect.
	 *
	 * @param array<string, mixed>|null $item Saved rule.
	 * @return array<string, mixed>|null
	 */
	private function after_save( $item ) {
		if ( is_array( $item ) && 'enabled' === ( $item['status'] ?? 'enabled' ) && function_exists( 'do_action' ) ) {
			do_action( 'wpst_redirection_item_saved', $item );
		}
		return $item;
	}

	/**
	 * Perform bulk action on redirect items.
	 *
	 * @param string          $action delete|enable|disable|reset
	 * @param array<int, int> $ids    Item IDs.
	 * @param bool            $global Apply to all items when true.
	 * @return int Affected count.
	 */
	public function bulk_items( string $action, array $ids = array(), bool $global = false ): int {
		global $wpdb;
		$table = $this->table( 'items' );
		$ids   = array_values( array_filter( array_map( 'absint', $ids ) ) );

		if ( ! $global && empty( $ids ) ) {
			return 0;
		}

		$where = $global ? '1=1' : 'id IN (' . implode( ',', $ids ) . ')';

		switch ( $action ) {
			case 'delete':
				return (int) $wpdb->query( "DELETE FROM {$table} WHERE {$where}" );
			case 'enable':
				$n = (int) $wpdb->query( "UPDATE {$table} SET status = 'enabled' WHERE {$where}" );
				if ( $n > 0 && function_exists( 'do_action' ) ) {
					foreach ( (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} LIMIT 1000", ARRAY_A ) as $row ) {
						do_action( 'wpst_redirection_item_saved', $row );
					}
				}
				return $n;
			case 'disable':
				return (int) $wpdb->query( "UPDATE {$table} SET status = 'disabled' WHERE {$where}" );
			case 'reset':
				return (int) $wpdb->query( "UPDATE {$table} SET last_count = 0, last_access = '1970-01-01 00:00:00' WHERE {$where}" );
			default:
				return 0;
		}
	}

	/**
	 * Record a hit on a redirect item.
	 *
	 * @param int $id Redirect item ID.
	 * @return void
	 */
	public function increment_hit( int $id ): void {
		global $wpdb;
		$table = $this->table( 'items' );
		$now   = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET last_count = last_count + 1, last_access = %s WHERE id = %d",
				$now,
				$id
			)
		);
	}

	/**
	 * Query redirect groups with redirect counts.
	 *
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function query_groups(): array {
		global $wpdb;
		$groups_table = $this->table( 'groups' );
		$items_table  = $this->table( 'items' );

		$rows = $wpdb->get_results(
			"SELECT g.*, (SELECT COUNT(*) FROM {$items_table} i WHERE i.group_id = g.id) AS redirects
			 FROM {$groups_table} g
			 ORDER BY g.position ASC, g.id ASC",
			ARRAY_A
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$items[] = array(
					'id'        => (int) $r['id'],
					'name'      => (string) $r['name'],
					'tracking'  => ! empty( $r['tracking'] ),
					'module_id' => (int) $r['module_id'],
					'moduleName'=> 2 === (int) $r['module_id'] ? 'Apache' : ( 3 === (int) $r['module_id'] ? 'Nginx' : 'WordPress' ),
					'status'    => (string) $r['status'],
					'enabled'   => 'enabled' === (string) $r['status'],
					'position'  => (int) $r['position'],
					'redirects' => (int) ( $r['redirects'] ?? 0 ),
				);
			}
		}

		return array(
			'items' => $items,
			'total' => count( $items ),
		);
	}

	/**
	 * Save (create or update) a redirect group.
	 *
	 * @param array<string, mixed> $data Group payload.
	 * @return array<string, mixed>|WP_Error
	 */
	public function save_group( array $data ) {
		global $wpdb;
		$table = $this->table( 'groups' );
		$id    = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$name  = sanitize_text_field( (string) ( $data['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error( 'wpst_group_name_required', __( '分组名称不能为空。', 'wp-super-toolkit' ), array( 'status' => 400 ) );
		}

		$row = array(
			'name'      => $name,
			'module_id' => max( 1, absint( $data['module_id'] ?? 1 ) ),
			'tracking'  => array_key_exists( 'tracking', $data ) ? ( filter_var( $data['tracking'], FILTER_VALIDATE_BOOLEAN ) ? 1 : 0 ) : 1,
			'status'    => array_key_exists( 'enabled', $data )
				? ( filter_var( $data['enabled'], FILTER_VALIDATE_BOOLEAN ) ? 'enabled' : 'disabled' )
				: ( ( 'disabled' === (string) ( $data['status'] ?? 'enabled' ) ) ? 'disabled' : 'enabled' ),
			'position'  => absint( $data['position'] ?? 0 ),
		);

		if ( $id > 0 ) {
			$wpdb->update( $table, $row, array( 'id' => $id ) );
		} else {
			$wpdb->insert( $table, $row );
			$id = (int) $wpdb->insert_id;
		}

		$all = $this->query_groups();
		foreach ( $all['items'] as $g ) {
			if ( (int) $g['id'] === $id ) {
				return $g;
			}
		}
		return new WP_Error( 'wpst_group_not_found', __( '保存分组失败。', 'wp-super-toolkit' ), array( 'status' => 500 ) );
	}

	/**
	 * Bulk action on groups.
	 *
	 * @param string          $action delete|enable|disable
	 * @param array<int, int> $ids    Group IDs.
	 * @return int
	 */
	public function bulk_groups( string $action, array $ids ): int {
		global $wpdb;
		$table = $this->table( 'groups' );
		$ids   = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}
		$in = implode( ',', $ids );
		if ( 'delete' === $action ) {
			return (int) $wpdb->query( "DELETE FROM {$table} WHERE id IN ({$in})" );
		}
		if ( 'enable' === $action ) {
			return (int) $wpdb->query( "UPDATE {$table} SET status = 'enabled' WHERE id IN ({$in})" );
		}
		if ( 'disable' === $action ) {
			return (int) $wpdb->query( "UPDATE {$table} SET status = 'disabled' WHERE id IN ({$in})" );
		}
		return 0;
	}

	/**
	 * Insert a redirect log entry adapting dynamically to existing table columns (`sent_to` vs `sent`).
	 *
	 * @param array<string, mixed> $entry Log data.
	 * @return void
	 */
	public function add_log( array $entry ): void {
		global $wpdb;
		$table = $this->table( 'logs' );
		$cols  = $this->get_columns( 'logs' );
		$now   = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		$data = array(
			'created'        => $now,
			'url'            => (string) ( $entry['url'] ?? '' ),
			'domain'         => (string) ( $entry['domain'] ?? '' ),
			'sent_to'        => (string) ( $entry['sent_to'] ?? '' ),
			'sent'           => (string) ( $entry['sent_to'] ?? '' ),
			'agent'          => substr( (string) ( $entry['agent'] ?? '' ), 0, 255 ),
			'referrer'       => substr( (string) ( $entry['referrer'] ?? '' ), 0, 255 ),
			'http_code'      => (int) ( $entry['http_code'] ?? 301 ),
			'request_method' => substr( (string) ( $entry['request_method'] ?? 'GET' ), 0, 10 ),
			'redirect_by'    => 'wp-super-toolkit',
			'redirection_id' => isset( $entry['redirection_id'] ) ? (int) $entry['redirection_id'] : null,
			'group_id'       => isset( $entry['group_id'] ) ? (int) $entry['group_id'] : null,
			'ip'             => substr( (string) ( $entry['ip'] ?? '' ), 0, 45 ),
		);

		$filtered = array();
		foreach ( $data as $col => $val ) {
			if ( empty( $cols ) || in_array( $col, $cols, true ) ) {
				$filtered[ $col ] = $val;
			}
		}

		if ( ! empty( $filtered ) ) {
			$wpdb->insert( $table, $filtered );
		}
	}

	/**
	 * Insert a 404 error log entry dynamically matching existing table columns.
	 *
	 * @param array<string, mixed> $entry 404 data.
	 * @return void
	 */
	public function add_404( array $entry ): void {
		global $wpdb;
		$table = $this->table( '404' );
		$cols  = $this->get_columns( '404' );
		$now   = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		$data = array(
			'created'        => $now,
			'url'            => (string) ( $entry['url'] ?? '' ),
			'domain'         => (string) ( $entry['domain'] ?? '' ),
			'agent'          => substr( (string) ( $entry['agent'] ?? '' ), 0, 255 ),
			'referrer'       => substr( (string) ( $entry['referrer'] ?? '' ), 0, 255 ),
			'http_code'      => 404,
			'request_method' => substr( (string) ( $entry['request_method'] ?? 'GET' ), 0, 10 ),
			'ip'             => substr( (string) ( $entry['ip'] ?? '' ), 0, 45 ),
		);

		$filtered = array();
		foreach ( $data as $col => $val ) {
			if ( empty( $cols ) || in_array( $col, $cols, true ) ) {
				$filtered[ $col ] = $val;
			}
		}

		if ( ! empty( $filtered ) ) {
			$wpdb->insert( $table, $filtered );
		}
	}

	/**
	 * Query redirect logs or 404 logs.
	 *
	 * @param string               $type 'logs' or '404'.
	 * @param array<string, mixed> $args Pagination/filter args.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function query_logs( string $type, array $args = array() ): array {
		global $wpdb;
		$suffix   = '404' === $type ? '404' : 'logs';
		$table    = $this->table( $suffix );
		$per_page = min( 200, max( 1, (int) ( $args['per_page'] ?? 25 ) ) );
		$page     = max( 0, (int) ( $args['page'] ?? 0 ) );
		$offset   = $page * $per_page;

		$where  = array( '1=1' );
		$params = array();
		$filter = isset( $args['filterBy'] ) && is_array( $args['filterBy'] ) ? $args['filterBy'] : array();
		if ( ! empty( $filter['url'] ) ) {
			$where[]  = 'url LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filter['url'] ) . '%';
		}
		if ( ! empty( $filter['ip'] ) ) {
			$where[]  = 'ip = %s';
			$params[] = sanitize_text_field( (string) $filter['ip'] );
		}
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

		$sql          = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
		$sql_params   = $params;
		$sql_params[] = $per_page;
		$sql_params[] = $offset;
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $sql_params ), ARRAY_A );

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$r['id']      = (int) ( $r['id'] ?? 0 );
				$r['sent_to'] = (string) ( $r['sent_to'] ?? ( $r['sent'] ?? '' ) );
				$items[]      = $r;
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Delete logs or 404 entries.
	 *
	 * @param string          $type   'logs' or '404'.
	 * @param array<int, int> $ids    Row IDs.
	 * @param bool            $global Delete all rows when true.
	 * @return int
	 */
	public function delete_logs( string $type, array $ids = array(), bool $global = false ): int {
		global $wpdb;
		$table = $this->table( '404' === $type ? '404' : 'logs' );
		if ( $global ) {
			return (int) $wpdb->query( "DELETE FROM {$table}" );
		}
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}
		return (int) $wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', $ids ) . ')' );
	}

	/**
	 * Get Redirection-compatible options from `redirection_options`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_options(): array {
		$defaults = array(
			'expire_redirect'   => 7,
			'expire_404'        => 7,
			'ip_logging'        => 1, // 0=off, 1=full, 2=anonymized
			'monitor_post'      => 2, // Group ID for modified posts (0=disabled)
			'monitor_types'     => array( 'post', 'page' ),
			'flag_case'         => true,
			'flag_trailing'     => true,
			'flag_query'        => 'exact',
			'track_hits'        => true,
			'log_404'           => true,
		);
		$saved = get_option( 'redirection_options', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, $defaults );
	}
}
