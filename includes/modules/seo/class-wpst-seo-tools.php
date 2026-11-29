<?php
/**
 * SEO tools: import Rank Math redirections into the Redirection module, settings export/import,
 * and a scan for Rank Math blocks / shortcodes that stop rendering once Rank Math is gone.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Tools {

	/**
	 * Rank Math redirection rows → Redirection items (pure function for tests).
	 *
	 * @param array $rows Rows from {prefix}rank_math_redirections.
	 * @return array<int, array<string, mixed>> Items for WPST_Redirection_DB::save_item().
	 */
	public static function map_rank_math_redirects( array $rows ): array {
		$items = array();
		foreach ( $rows as $row ) {
			$row = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
			if ( 'trashed' === ( $row['status'] ?? '' ) ) {
				continue;
			}
			$sources = maybe_unserialize( (string) ( $row['sources'] ?? '' ) );
			if ( ! is_array( $sources ) ) {
				continue;
			}
			$code = (int) ( $row['header_code'] ?? 301 );
			foreach ( $sources as $src ) {
				if ( ! is_array( $src ) || '' === trim( (string) ( $src['pattern'] ?? '' ) ) ) {
					continue;
				}
				$conv = self::convert_source( (string) $src['pattern'], (string) ( $src['comparison'] ?? 'exact' ) );
				$item = array(
					'url'        => $conv['url'],
					'regex'      => $conv['regex'],
					'match_type' => 'url',
					'match_data' => array(
						'source' => array(
							'flag_regex' => $conv['regex'],
							'flag_case'  => 'case' === ( $src['ignore'] ?? '' ),
						),
					),
					'status'     => 'active' === ( $row['status'] ?? 'active' ) ? 'enabled' : 'disabled',
					'title'      => 'Rank Math #' . (int) ( $row['id'] ?? 0 ),
					'group_id'   => 1,
				);
				if ( in_array( $code, array( 410, 451 ), true ) ) {
					$item['action_type'] = 'error';
					$item['action_code'] = $code;
					$item['action_data'] = array( 'url' => '' );
				} else {
					$item['action_type'] = 'url';
					$item['action_code'] = in_array( $code, array( 301, 302, 307, 308 ), true ) ? $code : 301;
					$item['action_data'] = array( 'url' => (string) ( $row['url_to'] ?? '/' ) );
				}
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * Rank Math comparison → Redirection source URL / regex.
	 *
	 * @param string $pattern    Pattern (Rank Math stores paths without the leading slash).
	 * @param string $comparison exact|contains|start|end|regex.
	 * @return array{url: string, regex: bool}
	 */
	public static function convert_source( string $pattern, string $comparison ): array {
		$pattern = trim( $pattern );
		$path    = ltrim( $pattern, '/' );
		switch ( $comparison ) {
			case 'regex':
				if ( 0 === strpos( $pattern, '^' ) && 0 !== strpos( $pattern, '^/' ) ) {
					$pattern = '^/' . substr( $pattern, 1 );
				}
				return array( 'url' => $pattern, 'regex' => true );
			case 'contains':
				return array( 'url' => preg_quote( $path, '@' ), 'regex' => true );
			case 'start':
				return array( 'url' => '^/' . preg_quote( $path, '@' ), 'regex' => true );
			case 'end':
				return array( 'url' => preg_quote( $path, '@' ) . '$', 'regex' => true );
			default:
				if ( preg_match( '#^https?://#i', $pattern ) ) {
					$path = ltrim( (string) wp_parse_url( $pattern, PHP_URL_PATH ), '/' );
					$q    = (string) wp_parse_url( $pattern, PHP_URL_QUERY );
					$path = $path . ( '' !== $q ? '?' . $q : '' );
				}
				return array( 'url' => '/' . $path, 'regex' => false );
		}
	}

	/**
	 * Import Rank Math redirections; skips sources that already exist.
	 *
	 * @param WPST_Redirection_DB $db Redirection DB.
	 * @return array{imported: int, skipped: int, found: int}
	 */
	public static function import_redirects( $db ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array( 'imported' => 0, 'skipped' => 0, 'found' => -1 );
		}
		$rows     = (array) $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items    = self::map_rank_math_redirects( $rows );
		$items_tb = $db->table( 'items' );
		$imported = 0;
		$skipped  = 0;
		foreach ( $items as $item ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items_tb} WHERE url = %s", $item['url'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $exists > 0 ) {
				++$skipped;
				continue;
			}
			$res = $db->save_item( $item );
			if ( is_wp_error( $res ) ) {
				++$skipped;
			} else {
				++$imported;
			}
		}
		return array( 'imported' => $imported, 'skipped' => $skipped, 'found' => count( $items ) );
	}

	/**
	 * Settings as a JSON export.
	 *
	 * @return string
	 */
	public static function export_settings(): string {
		$saved = get_option( WPST_SEO::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		unset( $saved['imported_at'], $saved['import_version'] );
		return (string) wp_json_encode(
			array(
				'plugin'   => 'wp-super-toolkit',
				'type'     => 'seo-settings',
				'version'  => defined( 'WPST_VERSION' ) ? WPST_VERSION : '',
				'settings' => $saved,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Parse an export file.
	 *
	 * @param string $json File content.
	 * @return array|WP_Error Settings (still to be sanitized).
	 */
	public static function parse_import( string $json ) {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || 'seo-settings' !== ( $data['type'] ?? '' ) || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
			return new WP_Error( 'wpst_seo_import', '这不是本插件导出的 SEO 设置文件。' );
		}
		return $data['settings'];
	}

	/**
	 * Posts that use Rank Math blocks or shortcodes.
	 *
	 * @return array<string, array{count: int, posts: array<int, array{id: int, title: string}>}>
	 */
	public static function rank_math_blocks_report(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( "SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE post_status IN ('publish','future','draft','private') AND post_type NOT IN ('revision','attachment') AND (post_content LIKE '%wp:rank-math/%' OR post_content LIKE '%[rank_math_%') LIMIT 500", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::scan_blocks( $rows );
	}

	/**
	 * Group posts by Rank Math block / shortcode (pure function for tests).
	 *
	 * @param array $rows Rows with ID, post_title, post_content.
	 * @return array
	 */
	public static function scan_blocks( array $rows ): array {
		$supported = array( '[rank_math_breadcrumb', '[rank_math_contact_info' );
		$out       = array();
		foreach ( $rows as $row ) {
			$content = (string) ( $row['post_content'] ?? '' );
			$found   = array();
			if ( preg_match_all( '#<!--\s+wp:rank-math/([a-z0-9-]+)#', $content, $m ) ) {
				foreach ( $m[1] as $b ) {
					$found[] = 'rank-math/' . $b;
				}
			}
			if ( preg_match_all( '#\[(rank_math_[a-z_]+)#', $content, $m ) ) {
				foreach ( $m[1] as $sc ) {
					if ( ! in_array( '[' . $sc, $supported, true ) ) {
						$found[] = '[' . $sc . ']';
					}
				}
			}
			foreach ( array_unique( $found ) as $name ) {
				if ( ! isset( $out[ $name ] ) ) {
					$out[ $name ] = array( 'count' => 0, 'posts' => array() );
				}
				++$out[ $name ]['count'];
				if ( count( $out[ $name ]['posts'] ) < 10 ) {
					$out[ $name ]['posts'][] = array( 'id' => (int) $row['ID'], 'title' => (string) $row['post_title'] );
				}
			}
		}
		return $out;
	}
}
