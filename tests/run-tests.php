<?php
/**
 * Comprehensive PHP 8.5 Automated Test Suite & Installable Plugin ZIP Builder
 * for WP Super Toolkit (`wp-super-toolkit`).
 *
 * Usage:
 *   php -d error_reporting=E_ALL -d display_errors=1 tests/run-tests.php
 */

declare(strict_types=1);

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$plugin_root = realpath( dirname( __DIR__ ) );
if ( false === $plugin_root ) {
	fwrite( STDERR, "Failed to resolve plugin root.\n" );
	exit( 1 );
}

$passed = 0;
$failed = 0;

function wpst_assert( bool $condition, string $label ): void {
	global $passed, $failed;
	if ( $condition ) {
		++$passed;
		echo "  [PASS] {$label}\n";
	} else {
		++$failed;
		echo "  [FAIL] {$label}\n";
	}
}

echo "=== 0. PHP Syntax Lint Across All Plugin PHP Files ===\n";
$iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS ) );
$php_files = array();
foreach ( $iter as $file ) {
	/** @var SplFileInfo $file */
	if ( $file->isFile() && 'php' === $file->getExtension() && strpos( $file->getPathname(), '/dist/' ) === false ) {
		$php_files[] = $file->getPathname();
	}
}
sort( $php_files );
foreach ( $php_files as $pf ) {
	$cmd    = escapeshellarg( PHP_BINARY ) . ' -d error_reporting=E_ALL -l ' . escapeshellarg( $pf ) . ' 2>&1';
	$output = array();
	$code   = 0;
	exec( $cmd, $output, $code );
	$rel = str_replace( $plugin_root . '/', '', $pf );
	wpst_assert( 0 === $code, "Syntax OK: {$rel}" . ( 0 !== $code ? ' -> ' . implode( ' ', $output ) : '' ) );
}

// =========================================================================
// Lightweight In-Memory WordPress + SQLite $wpdb Harness
// =========================================================================
$tmp_env = sys_get_temp_dir() . '/wpst-test-env-' . getmypid();
@mkdir( $tmp_env . '/wp-content/uploads/2026/11', 0755, true );
@mkdir( $tmp_env . '/wp-content/cache/wpst-cache', 0755, true );
@mkdir( $tmp_env . '/wp-content/cache/wpst-min/css', 0755, true );
@mkdir( $tmp_env . '/wp-content/cache/wpst-min/js', 0755, true );

define( 'ABSPATH', $tmp_env . '/' );
define( 'WP_CONTENT_DIR', $tmp_env . '/wp-content' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WPST_VERSION', '1.1.0' );
define( 'WPST_PLUGIN_FILE', $plugin_root . '/wp-super-toolkit.php' );
define( 'WPST_PLUGIN_BASENAME', 'wp-super-toolkit/wp-super-toolkit.php' );
define( 'WPST_PLUGIN_DIR', $plugin_root . '/' );
define( 'WPST_PLUGIN_URL', 'https://example.com/wp-content/plugins/wp-super-toolkit/' );

// Global mock stores.
$wpst_mock_options     = array();
$wpst_mock_posts       = array();
$wpst_mock_postmeta    = array();
$wpst_mock_attachments = array();
$wpst_mock_shortcodes  = array();
$wpst_mock_rest_routes = array();
$wpst_mock_transients  = array();
$wpst_mock_http_queue  = array();
$wpst_mock_current_post_id = 0;

class WP_Error {
	public string $code;
	public string $message;
	/** @var mixed */
	public $data;
	public function __construct( string $code = '', string $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

class WP_REST_Request {
	private string $method;
	/** @var array<string, mixed> */
	private array $params = array();
	/** @var array<string, mixed> */
	private array $json = array();
	public function __construct( string $method = 'GET', array $params = array(), array $json = array() ) {
		$this->method = $method;
		$this->params = $params;
		$this->json   = $json;
	}
	public function get_param( string $key ) {
		return $this->params[ $key ] ?? $this->json[ $key ] ?? null;
	}
	public function get_params(): array { return array_merge( $this->params, $this->json ); }
	public function get_json_params(): array { return $this->json; }
	public function get_file_params(): array { return array(); }
}

class WP_REST_Response {
	/** @var mixed */
	public $data;
	public int $status;
	/** @var array<string, string> */
	public array $headers = array();
	public function __construct( $data = null, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( string $key, string $val ): void {
		$this->headers[ $key ] = $val;
	}
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
}

class MockWPDB {
	public string $prefix = 'wp_';
	public string $base_prefix = 'wp_';
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $comments = 'wp_comments';
	public string $options = 'wp_options';
	public int $insert_id = 0;
	private PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY AUTOINCREMENT, post_title TEXT, post_content TEXT, post_type TEXT, post_status TEXT, post_mime_type TEXT, post_date TEXT, post_date_gmt TEXT, post_modified TEXT, post_modified_gmt TEXT, post_author INTEGER, post_name TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_comments (comment_ID INTEGER PRIMARY KEY AUTOINCREMENT, comment_approved TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT, option_value TEXT)' );
	}

	public function get_charset_collate(): string { return ''; }
	public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$idx = 0;
		return (string) preg_replace_callback(
			'/%([sdF])/',
			function ( array $m ) use ( $args, &$idx ): string {
				$val = $args[ $idx++ ] ?? '';
				if ( 'd' === $m[1] ) {
					return (string) (int) $val;
				}
				return $this->pdo->quote( (string) $val );
			},
			$query
		);
	}

	private function translate_sql( string $sql ): string {
		$trim = trim( $sql );
		if ( preg_match( '/^SHOW TABLES LIKE\s+[\'"]([^\'"]+)[\'"]/i', $trim, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE " . $this->pdo->quote( $m[1] );
		}
		if ( preg_match( '/^SHOW COLUMNS FROM\s+([a-zA-Z0-9_]+)/i', $trim, $m ) ) {
			return "SELECT name FROM pragma_table_info('{$m[1]}')";
		}
		if ( preg_match( '/^OPTIMIZE TABLE/i', $trim ) ) {
			return 'SELECT 1';
		}
		if ( stripos( $trim, 'CREATE TABLE' ) === 0 ) {
			// Adapt MySQL DDL to SQLite DDL.
			$sql = (string) preg_replace( '/\bUNSIGNED\b/i', '', $sql );
			$sql = (string) preg_replace( '/\b(?:BIG)?INT\(\d+\)/i', 'INTEGER', $sql );
			$sql = (string) preg_replace( '/\bSMALLINT\b/i', 'INTEGER', $sql );
			$sql = (string) preg_replace( '/\bTINYINT\(\d+\)/i', 'INTEGER', $sql );
			$sql = (string) preg_replace( '/\bAUTO_INCREMENT\b/i', 'PRIMARY KEY AUTOINCREMENT', $sql );
			$sql = (string) preg_replace( '/\bENUM\([^)]+\)/i', 'TEXT', $sql );
			$sql = (string) preg_replace( '/\b(?:TINY|MEDIUM|LONG)TEXT\b/i', 'TEXT', $sql );
			$sql = (string) preg_replace( '/\bVARCHAR\(\d+\)/i', 'TEXT', $sql );
			$sql = (string) preg_replace( '/,\s*PRIMARY KEY\s*\([^)]+\)/i', '', $sql );
			$sql = (string) preg_replace( '/,\s*KEY\s+[a-zA-Z0-9_]+\s*\((?:[^()]|\([^)]*\))*\)/i', '', $sql );
		}
		$sql = (string) preg_replace( '/\bAS UNSIGNED\b/i', 'AS INTEGER', $sql );
		return $sql;
	}

	public function query( string $sql ) {
		$t = $this->translate_sql( $sql );
		return $this->pdo->exec( $t );
	}

	public function get_var( string $sql ) {
		$stmt = $this->pdo->query( $this->translate_sql( $sql ) );
		$val  = $stmt->fetchColumn();
		return false === $val ? null : $val;
	}

	public function get_col( string $sql ): array {
		$stmt = $this->pdo->query( $this->translate_sql( $sql ) );
		return $stmt->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_row( string $sql, string $output = ARRAY_A ) {
		$stmt = $this->pdo->query( $this->translate_sql( $sql ) );
		$row  = $stmt->fetch( PDO::FETCH_ASSOC );
		return false === $row ? null : $row;
	}

	public function get_results( string $sql, string $output = ARRAY_A ): array {
		$stmt = $this->pdo->query( $this->translate_sql( $sql ) );
		return $stmt->fetchAll( PDO::FETCH_ASSOC );
	}

	public function insert( string $table, array $data ) {
		$cols = array_keys( $data );
		$ph   = implode( ',', array_fill( 0, count( $cols ), '?' ) );
		$stmt = $this->pdo->prepare( "INSERT INTO {$table} (" . implode( ',', $cols ) . ") VALUES ({$ph})" );
		$ok   = $stmt->execute( array_values( $data ) );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $ok ? 1 : false;
	}

	public function update( string $table, array $data, array $where ) {
		$sets = array();
		$vals = array();
		foreach ( $data as $k => $v ) {
			$sets[] = "{$k} = ?";
			$vals[] = $v;
		}
		$conds = array();
		foreach ( $where as $k => $v ) {
			$conds[] = "{$k} = ?";
			$vals[]  = $v;
		}
		$stmt = $this->pdo->prepare( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds ) );
		$stmt->execute( $vals );
		return $stmt->rowCount();
	}

	public function delete( string $table, array $where ) {
		$conds = array();
		$vals  = array();
		foreach ( $where as $k => $v ) {
			$conds[] = "{$k} = ?";
			$vals[]  = $v;
		}
		$stmt = $this->pdo->prepare( "DELETE FROM {$table} WHERE " . implode( ' AND ', $conds ) );
		$stmt->execute( $vals );
		return $stmt->rowCount();
	}
}

$wpdb = new MockWPDB();

// Core WordPress helper stubs.
function __( string $text, string $domain = 'default' ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( string $url ): string { return trim( $url ); }
function esc_textarea( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function get_bloginfo( string $show = '' ): string {
	if ( 'name' === $show ) { return 'My WP Site'; }
	if ( 'description' === $show ) { return 'Awesome Site Desc'; }
	if ( 'language' === $show ) { return 'zh-CN'; }
	return 'My WP Site';
}
function get_locale(): string { return (string) ( $GLOBALS['wpst_mock_locale'] ?? 'zh_CN' ); }
function apply_filters( string $tag, $value, ...$args ) { return $value; }
function register_post_meta( string $post_type, string $meta_key, array $args ): bool {
	global $wpst_mock_registered_meta;
	$wpst_mock_registered_meta[ $meta_key ] = $args;
	return true;
}
function url_to_postid( string $url ): int {
	global $wpst_mock_posts;
	$path = trim( (string) ( parse_url( $url, PHP_URL_PATH ) ?? '' ), '/' );
	foreach ( $wpst_mock_posts as $p ) {
		if ( ! empty( $p->post_name ) && $p->post_name === $path ) {
			return (int) $p->ID;
		}
	}
	return 0;
}
function wp_get_attachment_url( int $id ) {
	global $wpst_mock_attachments;
	return $wpst_mock_attachments[ $id ]['url'] ?? false;
}
function wp_kses_post( string $text ): string { return $text; }
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( string $file ): bool { return @unlink( $file ); }
}
function sanitize_textarea_field( string $str ): string { return trim( strip_tags( $str ) ); }
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $str ): string { return trim( strip_tags( $str ) ); }
}
function sanitize_text_field( string $str ): string { return trim( strip_tags( $str ) ); }
function sanitize_key( string $str ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $str ) ); }
function sanitize_file_name( string $str ): string { return (string) preg_replace( '/[^a-zA-Z0-9._-]/', '', $str ); }
function absint( $val ): int { return abs( (int) $val ); }
function is_admin(): bool { return false; }
function is_multisite(): bool { return false; }
function is_singular(): bool { return true; }
function is_feed(): bool { return false; }
function is_404(): bool { return false; }
function is_search(): bool { return false; }
function is_user_logged_in(): bool { return false; }
function current_user_can( string $cap ): bool { return true; }
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function trailingslashit( string $str ): string { return rtrim( $str, '/\\' ) . '/'; }
function wp_unslash( $val ) { return is_string( $val ) ? stripslashes( $val ) : $val; }
function current_time( string $type = 'mysql' ) { return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
function wp_json_encode( $data, int $flags = 0 ): string { return (string) json_encode( $data, $flags ); }
function wp_get_inline_script_tag( string $data, array $attributes = array() ): string {
	$attr = '';
	foreach ( $attributes as $k => $v ) {
		$attr .= ' ' . $k . '="' . htmlspecialchars( (string) $v, ENT_QUOTES ) . '"';
	}
	return sprintf( "<script%s>%s</script>\n", $attr, $data );
}
function wp_get_script_tag( array $attributes ): string {
	$attr = '';
	foreach ( $attributes as $k => $v ) {
		$attr .= true === $v ? ' ' . $k : ' ' . $k . '="' . htmlspecialchars( (string) $v, ENT_QUOTES ) . '"';
	}
	return sprintf( "<script%s></script>\n", $attr );
}
function wp_print_inline_script_tag( string $data, array $attributes = array() ): void { echo wp_get_inline_script_tag( $data, $attributes ); }
function home_url( string $path = '' ): string { return 'https://example.com' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' ); }
function content_url( string $path = '' ): string { return 'https://example.com/wp-content' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' ); }
function site_url( string $path = '' ): string { return 'https://example.com' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' ); }
function date_i18n( string $format, int $timestamp ): string { return gmdate( $format, $timestamp ); }
function wp_parse_args( $args, array $defaults = array() ): array { return array_merge( $defaults, is_array( $args ) ? $args : array() ); }
function maybe_serialize( $data ) { return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data; }
function maybe_unserialize( $data ) {
	if ( is_string( $data ) && preg_match( '/^(a|O|s|i|b|d):/', $data ) ) {
		$u = @unserialize( $data );
		if ( false !== $u || 'b:0;' === $data ) {
			return $u;
		}
	}
	return $data;
}
function get_option( string $name, $default = false ) {
	global $wpst_mock_options;
	return array_key_exists( $name, $wpst_mock_options ) ? $wpst_mock_options[ $name ] : $default;
}
function add_option( string $name, $value ): bool {
	global $wpst_mock_options;
	if ( ! array_key_exists( $name, $wpst_mock_options ) ) {
		$wpst_mock_options[ $name ] = $value;
		return true;
	}
	return false;
}
function update_option( string $name, $value, $autoload = null ): bool {
	global $wpst_mock_options;
	$wpst_mock_options[ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	global $wpst_mock_options;
	unset( $wpst_mock_options[ $name ] );
	return true;
}
function get_site_transient( string $name ) {
	global $wpst_mock_transients;
	return array_key_exists( $name, $wpst_mock_transients ) ? $wpst_mock_transients[ $name ] : false;
}
function set_site_transient( string $name, $value, int $expiration = 0 ): bool {
	global $wpst_mock_transients;
	$wpst_mock_transients[ $name ] = $value;
	return true;
}
function delete_site_transient( string $name ): bool {
	global $wpst_mock_transients;
	unset( $wpst_mock_transients[ $name ] );
	return true;
}
function wp_remote_get( string $url, array $args = array() ) {
	global $wpst_mock_http_queue;
	if ( ! empty( $wpst_mock_http_queue ) ) {
		return array_shift( $wpst_mock_http_queue );
	}
	return new WP_Error( 'http_mock_empty', 'No mocked HTTP response' );
}
function wp_remote_retrieve_response_code( $resp ): int {
	return is_array( $resp ) ? (int) ( $resp['code'] ?? 200 ) : 0;
}
function wp_remote_retrieve_body( $resp ): string {
	return is_array( $resp ) ? (string) ( $resp['body'] ?? '' ) : '';
}
function wp_remote_retrieve_header( $resp, string $header ): string {
	return is_array( $resp ) ? (string) ( $resp['headers'][ strtolower( $header ) ] ?? '' ) : '';
}
function download_url( string $url, int $timeout = 300 ): string {
	return '/tmp/mock-downloaded-' . md5( $url ) . '.zip';
}
function add_action( string $hook, $cb, int $prio = 10, int $args = 1 ): void {}
function add_filter( string $hook, $cb, int $prio = 10, int $args = 1 ): void {}
function remove_action( string $hook, $cb, int $prio = 10 ): void {}
function remove_filter( string $hook, $cb, int $prio = 10 ): void {}
function add_shortcode( string $tag, $cb ): void {
	global $wpst_mock_shortcodes;
	$wpst_mock_shortcodes[ $tag ] = $cb;
}
function do_shortcode( string $content ): string {
	global $wpst_mock_shortcodes;
	return (string) preg_replace_callback(
		'/\[([a-zA-Z0-9_-]+)([^\]]*)\]/',
		static function ( array $m ) use ( $wpst_mock_shortcodes ): string {
			$tag = $m[1];
			if ( ! isset( $wpst_mock_shortcodes[ $tag ] ) ) {
				return $m[0];
			}
			$atts = array();
			if ( preg_match_all( '/([a-zA-Z0-9_-]+)=["\']([^"\']*)["\']/', $m[2], $am, PREG_SET_ORDER ) ) {
				foreach ( $am as $pair ) {
					$atts[ $pair[1] ] = $pair[2];
				}
			}
			return (string) call_user_func( $wpst_mock_shortcodes[ $tag ], $atts );
		},
		$content
	);
}
function shortcode_atts( array $pairs, array $atts, string $shortcode = '' ): array {
	$out = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}
function register_rest_route( string $ns, string $route, array $args ): void {
	global $wpst_mock_rest_routes;
	$wpst_mock_rest_routes[ $ns . $route ] = $args;
}
function wp_upload_dir(): array {
	return array(
		'basedir' => WP_CONTENT_DIR . '/uploads',
		'baseurl' => 'https://example.com/wp-content/uploads',
	);
}
function get_post( $post = null ) {
	global $wpst_mock_posts, $wpst_mock_current_post_id;
	if ( is_object( $post ) ) { return $post; }
	$id = null === $post ? $wpst_mock_current_post_id : (int) $post;
	return $wpst_mock_posts[ $id ] ?? null;
}
function get_permalink( $post = null ): string {
	$p = get_post( $post );
	return $p ? 'https://example.com/' . ( ! empty( $p->post_name ) ? $p->post_name : 'post-' . $p->ID ) . '/' : 'https://example.com/';
}
function get_post_meta( int $post_id, string $key, bool $single = false ) {
	global $wpst_mock_postmeta;
	$val = $wpst_mock_postmeta[ $post_id ][ $key ] ?? '';
	return $single ? $val : ( '' === $val ? array() : array( $val ) );
}
function update_post_meta( int $post_id, string $key, $value ): bool {
	global $wpst_mock_postmeta, $wpdb;
	$wpst_mock_postmeta[ $post_id ][ $key ] = $value;
	$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $post_id, 'meta_key' => $key ) );
	$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $post_id, 'meta_key' => $key, 'meta_value' => maybe_serialize( $value ) ) );
	return true;
}
function delete_post_meta( int $post_id, string $key ): bool {
	global $wpst_mock_postmeta, $wpdb;
	unset( $wpst_mock_postmeta[ $post_id ][ $key ] );
	$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $post_id, 'meta_key' => $key ) );
	return true;
}
function set_post_thumbnail( int $post_id, int $thumbnail_id ): bool {
	return update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
}
function wp_attachment_is_image( int $id ): bool {
	global $wpst_mock_attachments;
	return isset( $wpst_mock_attachments[ $id ] );
}
function attachment_url_to_postid( string $url ): int {
	global $wpst_mock_attachments;
	foreach ( $wpst_mock_attachments as $id => $att ) {
		if ( $att['url'] === $url ) {
			return (int) $id;
		}
	}
	return 0;
}
function get_attached_file( int $id ) {
	global $wpst_mock_attachments;
	return $wpst_mock_attachments[ $id ]['file'] ?? false;
}
function get_the_author_meta( string $field, int $user_id ): string {
	return '张编辑';
}
function parse_blocks( string $content ): array {
	$blocks = array();
	if ( preg_match_all( '/<!-- wp:([a-z0-9\/-]+)\s+(\{.*?\})\s*(?:\/)?-->/s', $content, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $bm ) {
			$blocks[] = array(
				'blockName'   => 'core/' . ltrim( str_replace( 'core/', '', $bm[1] ), '/' ),
				'attrs'       => json_decode( $bm[2], true ) ?: array(),
				'innerBlocks' => array(),
			);
		}
	}
	return $blocks;
}

/**
 * Render every plugin admin page with all modules switched off; returns page => problem ('' when fine).
 *
 * @return array<string, string>
 */
function wpst_admin_render_check(): array {
	if ( ! class_exists( 'WPST_Admin' ) ) {
		require_once WPST_PLUGIN_DIR . 'admin/class-wpst-admin.php';
	}
	// Stubs for the admin-only helpers the dashboard view uses.
	foreach ( array(
		'admin_url'          => static fn( $path = '' ) => 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' ),
		'selected'           => static fn( $a, $b = true, $echo = true ) => ( (string) $a === (string) $b ? ( $echo ? print( ' selected="selected"' ) : ' selected="selected"' ) : '' ),
		'checked'            => static fn( $a, $b = true, $echo = true ) => ( (string) $a === (string) $b ? ( $echo ? print( ' checked="checked"' ) : ' checked="checked"' ) : '' ),
		'disabled'           => static fn( $a, $b = true, $echo = true ) => '',
		'size_format'        => static fn( $bytes, $decimals = 0 ) => (int) $bytes . ' B',
		'wp_kses'            => static fn( $s, $allowed = array() ) => (string) $s,
		'wp_kses_post'       => static fn( $s ) => (string) $s,
		'wp_nonce_field'     => static fn( ...$a ) => '',
		'wp_nonce_url'       => static fn( $u, ...$a ) => (string) $u,
		'submit_button'      => static fn( ...$a ) => '',
		'number_format_i18n' => static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ),
		'get_admin_page_title' => static fn() => 'WP Super Toolkit',
		'wp_parse_url' => static fn( $u, $c = -1 ) => parse_url( (string) $u, (int) $c ),
		'rest_url' => static fn( ...$a ) => ( $a[0] ?? '' ),
		'wp_strip_all_tags' => static fn( $s, $r = false ) => trim( strip_tags( (string) $s ) ),
		'get_pages' => static fn( ...$a ) => array( (object) array( 'ID' => 5, 'post_title' => 'Sitemap' ) ),
	) as $wpst_fn => $wpst_impl ) {
		if ( ! function_exists( $wpst_fn ) ) {
			$GLOBALS['wpst_admin_stub_impls'][ $wpst_fn ] = $wpst_impl;
			eval( 'function ' . $wpst_fn . '( ...$a ) { return $GLOBALS["wpst_admin_stub_impls"]["' . $wpst_fn . '"]( ...$a ); }' );
		}
	}
	$saved = get_option( 'wpst_modules_settings' );
	update_option( 'wpst_modules_settings', array_fill_keys( array( 'code_snippets', 'redirection', 'last_modified', 'auto_featured_image', 'image_optimizer', 'performance', 'antispam', 'security', 'seo' ), false ) );
	$admin   = new WPST_Admin( ( new ReflectionClass( 'WPST_Loader' ) )->newInstanceWithoutConstructor() );
	$results = array();
	foreach ( array( 'wp-super-toolkit', 'wp-super-toolkit-content', 'wp-super-toolkit-images', 'wp-super-toolkit-performance', 'wp-super-toolkit-security', 'wp-super-toolkit-seo', 'wp-super-toolkit-redirection', 'wp-super-toolkit-settings' ) as $page ) {
		$_GET['page'] = $page;
		ob_start();
		$error = '';
		try {
			$admin->render_page();
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$html = (string) ob_get_clean();
		if ( '' === $error && ( str_contains( $html, '渲染出错' ) || str_contains( $html, '读取失败' ) ) ) {
			$error = trim( preg_replace( '/\s+/', ' ', strip_tags( substr( $html, 0, 400 ) ) ) );
		} elseif ( '' === $error && strlen( $html ) < 500 ) {
			$error = 'page output too short';
		}
		$results[ $page ] = $error;
	}
	unset( $_GET['page'] );
	update_option( 'wpst_modules_settings', $saved );
	return $results;
}

// Child mode: only the always-loaded plugin files are present, exactly like a site with every module off.
if ( getenv( 'WPST_ADMIN_RENDER_ONLY' ) ) {
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-request.php';
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-paths.php';
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-installer.php';
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-github-updater.php';
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-update-emails.php';
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-loader.php';
	WPST_Installer::activate();
	echo json_encode( wpst_admin_render_check(), JSON_UNESCAPED_UNICODE ), "\n";
	exit( 0 );
}

// Load plugin classes.
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-request.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-paths.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-installer.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-github-updater.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/class-wpst-snippets-db.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/class-wpst-snippets-executor.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/class-wpst-snippets-rest.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/code-snippets/compat-functions.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-db.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-engine.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/class-wpst-redirection-rest.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/compat-classes.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/last-modified/class-wpst-last-modified.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/last-modified/compat-functions.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/auto-featured-image/class-wpst-auto-featured-image.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-analyzer.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-engine.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/image-optimizer/class-wpst-image-optimizer.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-page-cache.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-preloader.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-google-fonts.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-local-analytics.php';

require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-external-assets.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-font-optimizer.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-html-optimizer.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-db-cleaner.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-heartbeat.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-bloat.php';

WPST_Installer::activate();

// =========================================================================
// TEST 1: Code Snippets Module & Compatible REST API
// =========================================================================
echo "\n=== 1. Code Snippets Module & REST API Tests ===\n";
$sn_db   = new WPST_Snippets_DB();
$sn_exec = new WPST_Snippets_Executor( $sn_db );
$sn_rest = new WPST_Snippets_REST( $sn_db, $sn_exec );
$sn_rest->register_routes();

wpst_assert( isset( $wpst_mock_rest_routes['code-snippets/v1/snippets'] ), 'REST route /code-snippets/v1/snippets registered' );
wpst_assert( isset( $wpst_mock_rest_routes['code-snippets/v1/snippets/(?P<id>\d+)/activate'] ), 'REST route activate registered' );

// Default snippets seeded on activation, once, and not re-created after deletion.
$defaults_all  = $sn_db->query_snippets( array( 'tag' => 'wpst-default' ) );
$default_names = array_column( $defaults_all['items'], 'name' );
wpst_assert( 2 === $defaults_all['total'], 'Activation seeds 2 default snippets' );
wpst_assert( in_array( 'Disable Rank Math sitemap cache', $default_names, true ) && in_array( 'Scheduled posts: modified date = publish date', $default_names, true ), 'Default snippet names match' );
$by_name = array_column( $defaults_all['items'], null, 'name' );
wpst_assert( 'global' === $by_name['Disable Rank Math sitemap cache']['scope'] && 10 === $by_name['Scheduled posts: modified date = publish date']['priority'], 'Default snippet scopes and priorities match' );
wpst_assert( count( array_filter( $defaults_all['items'], static fn( $s ) => $s['active'] ) ) === 2, 'Default snippets are active' );
foreach ( $defaults_all['items'] as $ds ) {
	$tok_ok = true;
	try { token_get_all( "<?php\n" . $ds['code'], TOKEN_PARSE ); } catch ( ParseError $e ) { $tok_ok = false; }
	wpst_assert( $tok_ok, 'Default snippet code parses: ' . $ds['name'] );
}
WPST_Installer::seed_default_snippets();
wpst_assert( 2 === $sn_db->query_snippets( array( 'tag' => 'wpst-default' ) )['total'], 'Re-running seeder does not duplicate defaults' );
$sn_db->delete_snippet( (int) $by_name['Disable Rank Math sitemap cache']['id'] );
WPST_Installer::seed_default_snippets();
wpst_assert( 1 === $sn_db->query_snippets( array( 'tag' => 'wpst-default' ) )['total'], 'Deleted default snippet is not re-created' );
update_option( 'wpst_default_snippets_seeded', array() );
WPST_Installer::seed_default_snippets();
wpst_assert( 2 === $sn_db->query_snippets( array( 'tag' => 'wpst-default' ) )['total'], 'Seeding with existing same-name snippets skips duplicates (only re-adds missing one)' );

$GLOBALS['wpst_exec_order'] = array();
$r1 = $sn_rest->create_item( new WP_REST_Request( 'POST', array(), array(
	'name'     => 'Second Priority Snippet',
	'desc'     => 'Runs second',
	'code'     => '<?php $GLOBALS["wpst_exec_order"][] = "second"; ?>',
	'tags'     => array( 'core', 'test' ),
	'scope'    => 'global',
	'priority' => 20,
	'active'   => true,
) ) );
wpst_assert( 201 === $r1->get_status() && is_array( $r1->get_data()['tags'] ) && count( $r1->get_data()['tags'] ) === 2, 'Create snippet via REST returns 201 & normalized tags array' );
$id1 = (int) $r1->get_data()['id'];

$r2 = $sn_rest->create_item( new WP_REST_Request( 'POST', array(), array(
	'name'     => 'First Priority Snippet',
	'description' => 'Runs first',
	'code'     => '$GLOBALS["wpst_exec_order"][] = "first";',
	'tags'     => 'alpha, beta',
	'scope'    => 'global',
	'priority' => 5,
	'active'   => true,
) ) );
$id2 = (int) $r2->get_data()['id'];

// Syntax validation guard on bad PHP code.
$bad_syntax = $sn_rest->create_item( new WP_REST_Request( 'POST', array(), array(
	'name'   => 'Bad Syntax',
	'code'   => 'if (true { echo "broken";',
	'scope'  => 'global',
	'active' => true,
) ) );
wpst_assert( is_wp_error( $bad_syntax ) && 'wpst_snippet_syntax_error' === $bad_syntax->get_error_code(), 'Syntax validator rejects malformed active PHP snippet' );

// Runtime Throwable isolation guard.
$r_err = $sn_rest->create_item( new WP_REST_Request( 'POST', array(), array(
	'name'     => 'Runtime Exception Snippet',
	'code'     => 'throw new RuntimeException("Boom safely caught");',
	'scope'    => 'global',
	'priority' => 30,
	'active'   => true,
) ) );
$id_err = (int) $r_err->get_data()['id'];

$exec_results = $sn_exec->execute_php_snippets();
wpst_assert( array( 'first', 'second' ) === $GLOBALS['wpst_exec_order'], 'Active snippets execute in exact priority order (5 before 20)' );
wpst_assert( false === $exec_results[ $id_err ]['ok'] && str_contains( (string) $exec_results[ $id_err ]['error'], 'Boom safely caught' ), 'Runtime Throwable caught cleanly without crashing PHP' );

// Safe Mode check.
$_REQUEST['snippets-safe-mode'] = '1';
wpst_assert( true === $sn_exec->is_safe_mode(), 'Safe Mode detected via ?snippets-safe-mode=1' );
unset( $_REQUEST['snippets-safe-mode'] );

// Deactivate, Update, Compat function & Delete.
$deact = $sn_rest->deactivate_item( new WP_REST_Request( 'POST', array( 'id' => $id_err ) ) );
wpst_assert( false === $deact->get_data()['active'], 'Deactivate endpoint sets active=false' );
wpst_assert( count( \Code_Snippets\get_snippets() ) === 5, 'Code_Snippets\\get_snippets() compat function returns 5 snippets (2 defaults + 3 created)' );
$del = $sn_rest->delete_item( new WP_REST_Request( 'DELETE', array( 'id' => $id_err ) ) );
wpst_assert( true === $del->get_data()['deleted'], 'Delete endpoint removes snippet' );

// =========================================================================
// TEST 2: Redirection Module & Compatible REST API
// =========================================================================
echo "\n=== 2. Redirection Module & REST API Tests ===\n";
$rd_db     = new WPST_Redirection_DB();
$rd_engine = new WPST_Redirection_Engine( $rd_db );
$rd_rest   = new WPST_Redirection_REST( $rd_db, $rd_engine );
$rd_rest->register_routes();

wpst_assert( isset( $wpst_mock_rest_routes['redirection/v1/redirect'] ), 'REST route /redirection/v1/redirect registered' );
wpst_assert( 2 === $rd_db->query_groups()['total'], 'Default 2 Redirection groups seeded automatically' );

// Plain URL redirect with query param pass-through.
$rd1 = $rd_rest->create_redirect( new WP_REST_Request( 'POST', array(), array(
	'url'         => '/old-pricing/',
	'action_type' => 'url',
	'action_code' => 301,
	'action_data' => array( 'url' => '/pricing-new/' ),
	'match_type'  => 'url',
	'match_data'  => array( 'source' => array( 'flag_query' => 'pass', 'flag_case' => true, 'flag_trailing' => true ) ),
	'group_id'    => 1,
) ) );
$rd1_data = $rd1->get_data();
wpst_assert( isset( $rd1_data['items'] ) && isset( $rd1_data['total'] ) && 1 === $rd1_data['total'], 'POST /redirection/v1/redirect returns exact { item, items, total } envelope' );

$m1 = $rd_engine->match_request( '/OLD-PRICING?utm_source=google&ref=abc' );
wpst_assert( null !== $m1 && '/pricing-new/?utm_source=google&ref=abc' === $m1['target'] && 301 === $m1['action_code'], 'Case-insensitive plain match + query pass-through resolves target accurately' );
$rd_engine->record_match_hit( $m1, '/OLD-PRICING?utm_source=google&ref=abc' );
$rd1_reloaded = $rd_db->get_item( (int) $rd1_data['item']['id'] );
wpst_assert( 1 === (int) $rd1_reloaded['hits'], 'Redirect hit counter incremented on match' );

// Regex capture substitution redirect.
$rd2 = $rd_rest->create_redirect( new WP_REST_Request( 'POST', array(), array(
	'url'         => '^/blog/([a-z0-9-]+)/*$',
	'regex'       => true,
	'action_type' => 'url',
	'action_code' => 302,
	'action_data' => array( 'url' => '/articles/$1/' ),
	'match_type'  => 'url',
	'group_id'    => 1,
) ) );
$m2 = $rd_engine->match_request( '/blog/hello-world/' );
wpst_assert( null !== $m2 && '/articles/hello-world/' === $m2['target'] && 302 === $m2['action_code'], 'Regex capture group $1 substitution works accurately' );
// Unmatched optional groups become empty strings (preg_match leaves trailing ones out).
$rd_cas = $rd_rest->create_redirect( new WP_REST_Request( 'POST', array(), array(
	'url'         => '^/((es|fr|ru)/)?product/115-96-8/?$',
	'regex'       => true,
	'action_type' => 'url',
	'action_code' => 301,
	'action_data' => array( 'url' => 'https://example.com/$1product/tcep/' ),
	'match_type'  => 'url',
	'group_id'    => 1,
) ) );
$rd_p13 = $rd_rest->create_redirect( new WP_REST_Request( 'POST', array(), array(
	'url'         => '^/((es|fr|ru)/)?(blogs/|blog/|product-info/)?p13/?$',
	'regex'       => true,
	'action_type' => 'url',
	'action_code' => 301,
	'action_data' => array( 'url' => 'https://example.com/$1blogs/how-to-choose-plasticizer-for-cable/' ),
	'match_type'  => 'url',
	'group_id'    => 1,
) ) );
$m = $rd_engine->match_request( '/product/115-96-8/' );
wpst_assert( null !== $m && 'https://example.com/product/tcep/' === $m['target'], 'Unmatched trailing optional group $1 becomes empty: ' . ( $m['target'] ?? 'null' ) );
$m = $rd_engine->match_request( '/fr/product/115-96-8/' );
wpst_assert( null !== $m && 'https://example.com/fr/product/tcep/' === $m['target'], 'Matched language group is kept' );
$m = $rd_engine->match_request( '/p13/' );
wpst_assert( null !== $m && 'https://example.com/blogs/how-to-choose-plasticizer-for-cable/' === $m['target'], 'No prefix, no language: $1 is empty' );
$m = $rd_engine->match_request( '/es/blog/p13/' );
wpst_assert( null !== $m && 'https://example.com/es/blogs/how-to-choose-plasticizer-for-cable/' === $m['target'], 'Language and prefix both matched' );
$caps = array( 'x', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'J' );
wpst_assert( '/J/a0/a/a/' === WPST_Redirection_Engine::substitute_captures( '/$10/${1}0/\\1/$1/', $caps ), '$10, ${1}0 and \\1 are substituted without $1 eating $10' );
wpst_assert( '/a//' === WPST_Redirection_Engine::substitute_captures( '/$1/$5/', array( 'x', 'a' ) ), 'Missing groups become empty strings' );
$rd_db->bulk_items( 'delete', array( (int) $rd_cas->get_data()['item']['id'], (int) $rd_p13->get_data()['item']['id'] ) );

// 410 Gone action & 404 logging.
$rd_rest->create_redirect( new WP_REST_Request( 'POST', array(), array(
	'url'         => '/removed-page',
	'action_type' => 'error',
	'action_code' => 410,
	'action_data' => array(),
	'match_type'  => 'url',
) ) );
$m3 = $rd_engine->match_request( '/removed-page/' );
wpst_assert( null !== $m3 && 'error' === $m3['action_type'] && 410 === $m3['action_code'], '410 Gone error action matches accurately' );

$rd_engine->log_404_request( '/missing-link-xyz' );
$logs_404 = $rd_rest->get_404s( new WP_REST_Request( 'GET' ) )->get_data();
wpst_assert( 1 === $logs_404['total'] && '/missing-link-xyz' === $logs_404['items'][0]['url'], '404 logger records and serves via /redirection/v1/404' );

// Bulk disable & Export Apache/Nginx/CSV.
$rd_rest->bulk_redirects( new WP_REST_Request( 'POST', array( 'bulk' => 'disable' ), array( 'items' => array( (int) $rd2->get_data()['item']['id'] ) ) ) );
wpst_assert( null === $rd_engine->match_request( '/blog/hello-world/' ), 'Bulk disable immediately prevents rule from matching' );

$exp_nginx  = $rd_rest->export_redirects( new WP_REST_Request( 'GET', array( 'module' => 'all', 'format' => 'nginx' ) ) )->get_data()['data'];
$exp_apache = $rd_rest->export_redirects( new WP_REST_Request( 'GET', array( 'module' => 'all', 'format' => 'apache' ) ) )->get_data()['data'];
$exp_csv    = $rd_rest->export_redirects( new WP_REST_Request( 'GET', array( 'module' => 'all', 'format' => 'csv' ) ) )->get_data()['data'];
wpst_assert( str_contains( $exp_nginx, 'rewrite "^/old-pricing/$" "/pricing-new/" permanent;' ), 'Nginx export generates valid rewrite directive' );
wpst_assert( str_contains( $exp_apache, 'RewriteRule ^old-pricing\/$ /pricing-new/ [R=301,L]' ), 'Apache export generates valid RewriteRule' );
wpst_assert( str_contains( $exp_csv, 'source,target,regex' ), 'CSV export generates valid header & rows without PHP 8.5 deprecation' );
// Export must include every rule, not just the first 200 (backup before bulk delete).
$exp_before = (int) $rd_rest->export_redirects( new WP_REST_Request( 'GET', array( 'module' => '1', 'format' => 'json' ) ) )->get_data()['total'];
for ( $i = 0; $i < 206; $i++ ) {
	$rd_db->save_item( array( 'url' => '/bulk-export-' . $i . '/', 'action_type' => 'url', 'action_code' => 301, 'action_data' => array( 'url' => '/x/' ), 'match_type' => 'url', 'group_id' => 1 ) );
}
$exp_all  = $rd_rest->export_redirects( new WP_REST_Request( 'GET', array( 'module' => '1', 'format' => 'json' ) ) )->get_data();
$exp_json = json_decode( (string) $exp_all['data'], true );
wpst_assert( $exp_before + 206 === (int) $exp_all['total'] && $exp_before + 206 === count( $exp_json['redirects'] ?? array() ), 'JSON export returns every redirect rule beyond the 200-row page cap' );
wpst_assert( class_exists( 'Red_Item' ) && count( Red_Item::get_for_url( '/old-pricing/' ) ) === 1, 'Red_Item::get_for_url() PHP compatibility facade works' );

// =========================================================================
// TEST 3: WP Last Modified Info Module
// =========================================================================
echo "\n=== 3. WP Last Modified Info Tests ===\n";
$lmt_saved = get_option( 'wpst_last_modified_settings', null );
delete_option( 'wpst_last_modified_settings' );
wpst_assert( 'manual' === ( new WPST_Last_Modified() )->get_settings()['position'], 'Last-modified display position defaults to manual only' );
if ( null !== $lmt_saved ) {
	update_option( 'wpst_last_modified_settings', $lmt_saved );
}
$lmt = new WPST_Last_Modified();
$lmt->init();

$sample_post = (object) array(
	'ID'                => 101,
	'post_title'        => 'WordPress 性能优化指南',
	'post_content'      => '<p>正文内容</p>',
	'post_type'         => 'post',
	'post_status'       => 'publish',
	'post_name'         => 'wp-perf-guide',
	'post_author'       => 1,
	'post_date'         => '2026-10-01 10:00:00',
	'post_date_gmt'     => '2026-10-01 02:00:00',
	'post_modified'     => '2026-11-20 15:30:00',
	'post_modified_gmt' => '2026-11-20 07:30:00',
);
$wpst_mock_posts[101]      = $sample_post;
$wpst_mock_current_post_id = 101;

$injected = $lmt->filter_content( '<p>正文内容</p>' );
wpst_assert( str_contains( $injected, 'wpst-last-modified-info' ) && str_contains( $injected, '2026-11-20' ), 'Auto-inject before_content renders modified info HTML' );

wpst_assert( str_contains( $injected, 'datetime="2026-11-20T07:30:00+00:00"' ), 'Last-modified <time datetime> uses post_modified_gmt (real UTC), not local time' );
$sc_out = do_shortcode( '[lmt-post-modified-info id="101"]' );
wpst_assert( str_contains( $sc_out, '张编辑' ) && str_contains( $sc_out, 'dateModified' ), '[lmt-post-modified-info] shortcode renders editor name & microdata' );
wpst_assert( str_contains( get_the_last_modified_info( 101 ), 'wpst-last-modified-info' ), 'get_the_last_modified_info() template tag works' );

// Test _lmt_disableupdate freeze date on save.
update_post_meta( 101, '_lmt_disableupdate', 'yes' );
$frozen = $lmt->maybe_freeze_modified_date(
	array(
		'post_modified'     => '2026-11-28 00:00:00',
		'post_modified_gmt' => '2026-11-27 16:00:00',
	),
	array( 'ID' => 101 )
);
wpst_assert( '2026-11-20 15:30:00' === $frozen['post_modified'], '_lmt_disableupdate freezes post_modified timestamp on post update' );

// _lmt_disableupdate over REST (WP Last Modified Info client sequence).
$wpst_mock_registered_meta = array();
$lmt->register_rest_meta();
$lmt_meta_args = $wpst_mock_registered_meta['_lmt_disableupdate'] ?? array();
wpst_assert( true === ( $lmt_meta_args['show_in_rest'] ?? null ) && true === ( $lmt_meta_args['single'] ?? null ) && 'string' === ( $lmt_meta_args['type'] ?? null ) && is_callable( $lmt_meta_args['auth_callback'] ?? null ), '_lmt_disableupdate is registered for REST (single string, auth callback)' );
update_post_meta( 101, '_lmt_disableupdate', '' );
$new_dates = array( 'post_modified' => '2026-11-28 00:00:00', 'post_modified_gmt' => '2026-11-27 16:00:00' );
$lmt->capture_rest_freeze( (object) array( 'ID' => 101 ), new WP_REST_Request( 'PUT', array(), array( 'meta' => array( '_lmt_disableupdate' => 'yes' ) ) ) );
$rest_lock = $lmt->maybe_freeze_modified_date( $new_dates, array( 'ID' => 101 ) );
wpst_assert( '2026-11-20 15:30:00' === $rest_lock['post_modified'], 'REST PUT with meta._lmt_disableupdate=yes keeps modified date (meta not stored yet)' );
update_post_meta( 101, '_lmt_disableupdate', 'yes' );
$lmt->capture_rest_freeze( (object) array( 'ID' => 101 ), new WP_REST_Request( 'PUT', array(), array( 'meta' => array( '_lmt_disableupdate' => '' ) ) ) );
$rest_unlock = $lmt->maybe_freeze_modified_date( $new_dates, array( 'ID' => 101 ) );
wpst_assert( '2026-11-20 15:30:00' === $rest_unlock['post_modified'], 'REST unlock PUT (meta "") still keeps modified date because stored value is yes' );
update_post_meta( 101, '_lmt_disableupdate', '' );
$lmt2 = new WPST_Last_Modified();
$rest_free = $lmt2->maybe_freeze_modified_date( $new_dates, array( 'ID' => 101 ) );
wpst_assert( '2026-11-28 00:00:00' === $rest_free['post_modified'], 'Unlocked post updates modified date normally' );
update_post_meta( 101, '_lmt_disableupdate', 'yes' );

// Default template follows the site language; untouched legacy Chinese defaults are not shown on English sites.
$lmt_saved_opt = get_option( 'wpst_last_modified_settings' );
$GLOBALS['wpst_mock_locale'] = 'en_US';
wpst_assert( str_starts_with( WPST_Last_Modified::default_template(), 'Last updated on' ) && 'Y-m-d H:i' === WPST_Last_Modified::default_date_format(), 'English site gets an English default template and date format' );
update_option( 'wpst_last_modified_settings', array( 'template' => WPST_Last_Modified::LEGACY_TEMPLATE, 'custom_date_format' => WPST_Last_Modified::LEGACY_DATE_FORMAT ) );
$en_settings = $lmt->get_settings();
wpst_assert( ! str_contains( (string) $en_settings['template'], '最后更新于' ) && 'Y-m-d H:i' === $en_settings['custom_date_format'], 'Untouched legacy Chinese defaults are localized on an English site' );
update_option( 'wpst_last_modified_settings', array( 'template' => 'Custom %post_modified%' ) );
wpst_assert( 'Custom %post_modified%' === $lmt->get_settings()['template'], 'A customized template is kept as is' );
$GLOBALS['wpst_mock_locale'] = 'zh_CN';
wpst_assert( WPST_Last_Modified::LEGACY_TEMPLATE === WPST_Last_Modified::default_template(), 'Chinese site keeps the Chinese default template' );
if ( false === $lmt_saved_opt ) {
	delete_option( 'wpst_last_modified_settings' );
} else {
	update_option( 'wpst_last_modified_settings', $lmt_saved_opt );
}

// JSON-LD Schema output.
ob_start();
$schema_html = $lmt->output_schema_json_ld( $sample_post );
ob_end_clean();
wpst_assert( str_contains( $schema_html, '"dateModified":"2026-11-20T07:30:00+00:00"' ), 'JSON-LD Schema outputs accurate ISO-8601 dateModified' );

// =========================================================================
// TEST 4: Auto Featured Image from First Image
// =========================================================================
echo "\n=== 4. Auto Featured Image Module Tests ===\n";
$afi = new WPST_Auto_Featured_Image();
$afi->init();

$wpst_mock_attachments[42] = array(
	'url'  => 'https://example.com/wp-content/uploads/2026/11/hero.jpg',
	'file' => WP_CONTENT_DIR . '/uploads/2026/11/hero.jpg',
);
$wpst_mock_attachments[88] = array(
	'url'  => 'https://example.com/wp-content/uploads/2026/11/block-img.png',
	'file' => WP_CONTENT_DIR . '/uploads/2026/11/block-img.png',
);

$post_gutenberg = (object) array(
	'ID'           => 201,
	'post_type'    => 'post',
	'post_status'  => 'publish',
	'post_content' => '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph --><!-- wp:image {"id":88,"sizeSlug":"large"} --><figure class="wp-block-image"><img src="https://example.com/wp-content/uploads/2026/11/block-img.png"/></figure><!-- /wp:image -->',
);
$post_classic = (object) array(
	'ID'           => 202,
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_content' => '<p>Hello</p><img class="aligncenter wp-image-42" src="https://example.com/wp-content/uploads/2026/11/hero-1024x768.jpg" />',
);
$post_resized_url_only = (object) array(
	'ID'           => 203,
	'post_type'    => 'post',
	'post_status'  => 'publish',
	'post_content' => '<p><img src="https://example.com/wp-content/uploads/2026/11/hero-1024x768.jpg.webp" /></p>',
);

wpst_assert( 88 === $afi->resolve_first_image_attachment_id( $post_gutenberg ), 'Extracts attachment ID from Gutenberg core/image block' );
wpst_assert( 42 === $afi->resolve_first_image_attachment_id( $post_classic ), 'Extracts attachment ID from classic wp-image-42 class on Page' );
wpst_assert( 42 === $afi->resolve_first_image_attachment_id( $post_resized_url_only ), 'Resolves resized + .webp local URL back to original attachment ID 42' );

// Bulk backfill test against SQLite wp_posts.
$wpst_mock_posts[201] = $post_gutenberg;
$wpst_mock_posts[202] = $post_classic;
$wpdb->insert( $wpdb->posts, array( 'ID' => 201, 'post_title' => 'P1', 'post_content' => $post_gutenberg->post_content, 'post_type' => 'post', 'post_status' => 'publish' ) );
$wpdb->insert( $wpdb->posts, array( 'ID' => 202, 'post_title' => 'Page1', 'post_content' => $post_classic->post_content, 'post_type' => 'page', 'post_status' => 'publish' ) );
$bulk_res = $afi->process_bulk_batch( 10 );
wpst_assert( 2 === $bulk_res['updated'] && 88 === (int) get_post_meta( 201, '_thumbnail_id', true ) && 42 === (int) get_post_meta( 202, '_thumbnail_id', true ), 'Bulk backfill populates _thumbnail_id for both Post and Page' );

// Posts with no usable image must be marked and not re-selected forever (regression: endless batch loop).
for ( $i = 301; $i <= 325; $i++ ) {
	$wpst_mock_posts[ $i ] = (object) array( 'ID' => $i, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'No img ' . $i, 'post_content' => '<p>text only</p>' );
	$wpdb->insert( $wpdb->posts, array( 'ID' => $i, 'post_title' => 'No img ' . $i, 'post_content' => '<p>text only</p>', 'post_type' => 'post', 'post_status' => 'publish' ) );
}
$b1 = $afi->process_bulk_batch( 20, true );
$b2 = $afi->process_bulk_batch( 20 );
$b3 = $afi->process_bulk_batch( 20 );
$b1_ids = array_column( $b1['skipped_items'], 'id' );
$b2_ids = array_column( $b2['skipped_items'], 'id' );
wpst_assert( 20 === $b1['skipped'] && 5 === $b1['remaining'] && 25 === $b1['missing'], 'Bulk backfill marks unfillable posts and reports remaining correctly' );
wpst_assert( 5 === $b2['processed'] && array() === array_intersect( $b1_ids, $b2_ids ) && 0 === $b2['remaining'], 'Next batch moves on to new posts instead of re-selecting unfillable ones' );
wpst_assert( 0 === $b3['processed'] && 25 === $b3['unfillable'], 'Bulk run ends cleanly once every post was checked' );
$b4 = $afi->process_bulk_batch( 20, true );
wpst_assert( 20 === $b4['processed'] && 'No img 325' === $b4['skipped_items'][0]['title'], 'Starting a new run clears marks and retries every post' );
$wpst_mock_posts[330] = (object) array( 'ID' => 330, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Has img', 'post_content' => '<img class="wp-image-42" src="x.jpg" />' );
$wpdb->insert( $wpdb->posts, array( 'ID' => 330, 'post_title' => 'Has img', 'post_content' => '', 'post_type' => 'post', 'post_status' => 'publish' ) );
$job = $afi->start_bulk();
wpst_assert( false === $job['running'] && 26 === $job['total'] && 1 === $job['updated'] && 25 === $job['skipped'] && 25 === count( $job['skipped_items'] ) && $job['finished'] > 0, 'Background featured-image job runs to completion and keeps skipped list' );
$again = $afi->bulk_status();
wpst_assert( 25 === $again['skipped'] && 0 === $again['remaining'] && 25 === $again['missing'], 'Featured-image job summary is still available after a page reload' );
update_option( WPST_Auto_Featured_Image::BULK_STATE_OPTION, array( 'running' => true, 'total' => 25 ) );
update_option( WPST_Auto_Featured_Image::BULK_LOCK_OPTION, time() );
wpst_assert( true === $afi->bulk_step()['running'], 'Featured-image step does not run while another worker holds the lock' );
update_option( WPST_Auto_Featured_Image::BULK_LOCK_OPTION, 0 );
delete_post_meta( 330, '_thumbnail_id' );
$wpdb->delete( $wpdb->posts, array( 'ID' => 330 ) );
unset( $wpst_mock_posts[330] );
foreach ( range( 301, 325 ) as $i ) {
	delete_post_meta( $i, '_wpst_af_no_image' );
	$wpdb->delete( $wpdb->posts, array( 'ID' => $i ) );
	unset( $wpst_mock_posts[ $i ] );
}

// =========================================================================
// TEST 5: Smart Image Optimizer (Real PHP GD WebP & AVIF Generation!)
// =========================================================================
echo "\n=== 5. Smart Image Optimizer (Adaptive Analyzer + Real GD WebP/AVIF) Tests ===\n";
$analyzer = new WPST_Image_Analyzer();
$engine   = new WPST_Image_Engine( $analyzer );
$img_opt  = new WPST_Image_Optimizer( $engine );

$caps = $engine->get_capabilities();
wpst_assert( true === $caps['gd'] && true === $caps['webp'], 'Local GD & WebP capability detected' );

$up_dir = WP_CONTENT_DIR . '/uploads/2026/11';

// Image A: Flat UI graphic PNG with alpha transparency (400x300).
$img_graphic_path = $up_dir . '/ui-logo.png';
$im_a = imagecreatetruecolor( 400, 300 );
imagealphablending( $im_a, false );
imagesavealpha( $im_a, true );
$trans = imagecolorallocatealpha( $im_a, 0, 0, 0, 127 );
imagefilledrectangle( $im_a, 0, 0, 399, 299, $trans );
$blue = imagecolorallocatealpha( $im_a, 34, 113, 177, 0 );
imagefilledrectangle( $im_a, 40, 40, 360, 260, $blue );
imagepng( $im_a, $img_graphic_path, 0 ); // Uncompressed PNG0 so optimization saves big!
unset( $im_a );

// Image B: Smooth gradient photo JPEG (600x400).
$img_smooth_path = $up_dir . '/smooth-sky.jpg';
$im_b = imagecreatetruecolor( 600, 400 );
for ( $y = 0; $y < 400; $y++ ) {
	for ( $x = 0; $x < 600; $x++ ) {
		$r = (int) ( 40 + ( $x / 600 ) * 160 );
		$g = (int) ( 90 + ( $y / 400 ) * 120 );
		$b = (int) ( 180 + ( $y / 400 ) * 60 );
		imagesetpixel( $im_b, $x, $y, imagecolorallocate( $im_b, $r, $g, $b ) );
	}
}
imagejpeg( $im_b, $img_smooth_path, 98 );
unset( $im_b );

// Image C: High-entropy detailed noisy texture JPEG (600x400).
$img_detail_path = $up_dir . '/detailed-foliage.jpg';
$im_c = imagecreatetruecolor( 600, 400 );
mt_srand( 12345 );
for ( $y = 0; $y < 400; $y += 2 ) {
	for ( $x = 0; $x < 600; $x += 2 ) {
		$col = imagecolorallocate( $im_c, mt_rand( 20, 235 ), mt_rand( 20, 235 ), mt_rand( 20, 235 ) );
		imagefilledrectangle( $im_c, $x, $y, $x + 1, $y + 1, $col );
	}
}
imagejpeg( $im_c, $img_detail_path, 98 );
unset( $im_c );

$p_graphic = $analyzer->analyze( $img_graphic_path, 'smart' );
$p_smooth  = $analyzer->analyze( $img_smooth_path, 'smart' );
$p_detail  = $analyzer->analyze( $img_detail_path, 'smart' );

wpst_assert( 'graphic' === $p_graphic['profile'] && true === $p_graphic['has_alpha'], 'Analyzer classifies alpha UI PNG as "graphic" profile (WebP Q=' . $p_graphic['webp_quality'] . ')' );
wpst_assert( 'smooth_photo' === $p_smooth['profile'], 'Analyzer classifies gradient JPEG as "smooth_photo" profile (WebP Q=' . $p_smooth['webp_quality'] . ')' );
wpst_assert( 'detailed_photo' === $p_detail['profile'], 'Analyzer classifies noisy texture JPEG as "detailed_photo" profile (WebP Q=' . $p_detail['webp_quality'] . ')' );
wpst_assert( $p_graphic['webp_quality'] > $p_smooth['webp_quality'] && $p_smooth['webp_quality'] > $p_detail['webp_quality'], 'Adaptive compression ratios strictly vary by image type (graphic > smooth > detailed)' );

$opt_opts = array(
	'mode'             => 'smart',
	'generate_webp'    => true,
	'generate_avif'    => true,
	'backup_originals' => true,
	'strip_exif'       => true,
	'uploads_basedir'  => WP_CONTENT_DIR . '/uploads',
	'backup_dir'       => WP_CONTENT_DIR . '/uploads/wpst-backup',
);

$res_smooth = $engine->optimize_file( $img_smooth_path, $opt_opts );
wpst_assert( true === $res_smooth['success'] && $res_smooth['saved_bytes'] > 0, "Smooth JPEG optimized successfully (saved {$res_smooth['percent_saved']}%)" );
wpst_assert( file_exists( $img_smooth_path . '.webp' ) && filesize( $img_smooth_path . '.webp' ) < $res_smooth['original_bytes'], 'Real .webp file generated on disk and smaller than original' );
if ( ! empty( $caps['avif'] ) && ! empty( $res_smooth['avif_path'] ) ) {
	wpst_assert( file_exists( $img_smooth_path . '.avif' ) && filesize( $img_smooth_path . '.avif' ) < $res_smooth['original_bytes'], 'Real .avif file generated on disk and smaller than original' );
} else {
	wpst_assert( true, 'AVIF encoding skipped cleanly because host GD lacks libavif encoder' );
}
wpst_assert( file_exists( (string) $res_smooth['backup_path'] ), 'Original image backed up to wpst-backup/' );

// Test <picture> HTML rewrite.
$pic_html = '<p><img src="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg" alt="Sky" class="hero" /></p>';
$pic_out  = $img_opt->rewrite_html_to_picture( $pic_html );
$avif_ok  = empty( $res_smooth['avif_path'] ) || str_contains( $pic_out, 'type="image/avif"' );
wpst_assert( str_contains( $pic_out, '<picture class="wpst-picture">' ) && $avif_ok && str_contains( $pic_out, 'type="image/webp"' ), '<picture> rewriter injects WebP (and AVIF when available) <source> tags' );

// Test Restore from Backup.
$orig_bytes_before_restore = (int) filesize( (string) $res_smooth['backup_path'] );
$restored_ok               = $engine->restore_file( $img_smooth_path, (string) $res_smooth['backup_path'] );
wpst_assert( $restored_ok && filesize( $img_smooth_path ) === $orig_bytes_before_restore && ! file_exists( $img_smooth_path . '.webp' ), 'Restore from backup recovers exact original bytes and cleans next-gen siblings' );

// Re-optimize smooth image so it exists for Test 6 dimensions + picture check.
$engine->optimize_file( $img_smooth_path, $opt_opts );

// --- 5b. Optimizer pipeline correctness (runs on GD, and on Imagick when installed) ---
echo "\n=== 5b. Image Optimizer Pipeline Fixes (bulk failures, single decode, resize, PNG quantize, ICC, EXIF) ===\n";

$opt_dir = $up_dir . '/opt-tests';
@mkdir( $opt_dir, 0755, true );

/** Build a raw JPEG APP1 EXIF segment containing only an Orientation tag. */
function wpst_test_exif_orientation_segment( int $orientation ): string {
	$tiff = "MM\x00\x2a\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack( 'n', $orientation ) . "\x00\x00" . "\x00\x00\x00\x00";
	$body = "Exif\x00\x00" . $tiff;
	return "\xFF\xE1" . pack( 'n', strlen( $body ) + 2 ) . $body;
}
/** Insert a raw segment right after a JPEG's SOI marker. */
function wpst_test_jpeg_insert_segment( string $path, string $segment ): void {
	$data = (string) file_get_contents( $path );
	file_put_contents( $path, substr( $data, 0, 2 ) . $segment . substr( $data, 2 ) );
}
/** PNG IHDR colour type (3 = palette, 6 = RGBA). */
function wpst_test_png_color_type( string $path ): int {
	return ord( substr( (string) file_get_contents( $path ), 25, 1 ) );
}

// JPEG source-quality estimation from DQT tables.
$q_probe = imagecreatetruecolor( 64, 64 );
imagejpeg( $q_probe, $opt_dir . '/q60.jpg', 60 );
$est_q = $analyzer->estimate_jpeg_quality( $opt_dir . '/q60.jpg' );
wpst_assert( null !== $est_q && abs( $est_q - 60 ) <= 2, "Source JPEG quality estimated from quantization tables (q60 → {$est_q})" );

// A detailed photo already saved at q60 must not be re-encoded at a higher quality.
$noise = imagecreatetruecolor( 400, 300 );
mt_srand( 777 );
for ( $y = 0; $y < 300; $y += 2 ) {
	for ( $x = 0; $x < 400; $x += 2 ) {
		imagefilledrectangle( $noise, $x, $y, $x + 1, $y + 1, imagecolorallocate( $noise, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
	}
}
imagejpeg( $noise, $opt_dir . '/low-q-photo.jpg', 60 );
$p_lowq = $analyzer->analyze( $opt_dir . '/low-q-photo.jpg', 'lossless' );
wpst_assert( $p_lowq['jpeg_quality'] <= 61, 'Re-encode quality is capped at the source JPEG quality (lossless mode target 90 → ' . $p_lowq['jpeg_quality'] . ')' );

$backends = array( 'gd' );
if ( class_exists( 'Imagick' ) ) {
	$backends[] = 'imagick';
}

foreach ( $backends as $backend ) {
	$engine->force_backend = $backend;
	$tag                   = strtoupper( $backend );
	$bdir                  = $opt_dir . '/' . $backend;
	@mkdir( $bdir, 0755, true );
	$base_opts = array(
		'mode'             => 'smart',
		'generate_webp'    => true,
		'generate_avif'    => false,
		'backup_originals' => true,
		'strip_exif'       => true,
		'uploads_basedir'  => WP_CONTENT_DIR . '/uploads',
		'backup_dir'       => WP_CONTENT_DIR . '/uploads/wpst-backup',
	);

	// WebP is encoded from the decoded source pixels, not from the re-compressed JPEG.
	$src_path = $bdir . '/gen-loss.jpg';
	imagejpeg( $noise, $src_path, 95 );
	$ref_pixels = imagecreatefromjpeg( $src_path );
	$res_gl     = $engine->optimize_file( $src_path, $base_opts );
	$webp_img   = imagecreatefromwebp( $src_path . '.webp' );
	$jpeg_img   = imagecreatefromjpeg( $src_path );
	$err_webp   = 0;
	$err_jpeg   = 0;
	for ( $y = 0; $y < 300; $y += 3 ) {
		for ( $x = 0; $x < 400; $x += 3 ) {
			$r0 = imagecolorat( $ref_pixels, $x, $y );
			$r1 = imagecolorat( $webp_img, $x, $y );
			$r2 = imagecolorat( $jpeg_img, $x, $y );
			$err_webp += abs( ( $r0 >> 16 & 255 ) - ( $r1 >> 16 & 255 ) ) + abs( ( $r0 >> 8 & 255 ) - ( $r1 >> 8 & 255 ) ) + abs( ( $r0 & 255 ) - ( $r1 & 255 ) );
			$err_jpeg += abs( ( $r0 >> 16 & 255 ) - ( $r2 >> 16 & 255 ) ) + abs( ( $r0 >> 8 & 255 ) - ( $r2 >> 8 & 255 ) ) + abs( ( $r0 & 255 ) - ( $r2 & 255 ) );
		}
	}
	// Ground truth: WebP encoded straight from the source pixels at the same quality.
	$direct_webp = $bdir . '/direct.webp';
	if ( 'gd' === $backend ) {
		imagewebp( $ref_pixels, $direct_webp, (int) $res_gl['qualities']['webp'] );
	} else {
		$dw = new Imagick( (string) $res_gl['backup_path'] );
		$dw->stripImage();
		$dw->setImageFormat( 'webp' );
		$dw->setImageCompressionQuality( (int) $res_gl['qualities']['webp'] );
		$dw->setOption( 'webp:method', '6' );
		$dw->writeImage( $direct_webp );
	}
	wpst_assert( ! empty( $res_gl['webp_path'] ) && abs( filesize( $src_path . '.webp' ) - filesize( $direct_webp ) ) <= max( 64, (int) ( filesize( $direct_webp ) * 0.01 ) ), "[{$tag}] WebP sibling matches a direct encode of the source (no second-generation JPEG loss)" );

	// Resize happens in memory with a single encode; dimensions are reported back.
	$big_path = $bdir . '/big.jpg';
	$big      = imagecreatetruecolor( 1200, 800 );
	imagefilledrectangle( $big, 0, 0, 599, 799, imagecolorallocate( $big, 200, 40, 40 ) );
	imagefilledrectangle( $big, 600, 0, 1199, 799, imagecolorallocate( $big, 40, 40, 200 ) );
	imagejpeg( $big, $big_path, 95 );
	$res_big = $engine->optimize_file( $big_path, $base_opts + array( 'max_width' => 600, 'max_height' => 600 ) );
	$dim     = getimagesize( $big_path );
	$dim_w   = getimagesize( $big_path . '.webp' );
	wpst_assert( true === $res_big['resized'] && 600 === $res_big['width'] && 400 === $res_big['height'] && 600 === $dim[0] && 400 === $dim[1] && 600 === $dim_w[0], "[{$tag}] Max-dimension resize writes 600x400 file + WebP and reports new dimensions" );

	// Flat antialiased logo PNG: palette-quantized (pngquant-style) and much smaller than lossless.
	$logo_path = $bdir . '/logo.png';
	$logo      = imagecreatetruecolor( 480, 240 );
	imagealphablending( $logo, false );
	imagesavealpha( $logo, true );
	imagefill( $logo, 0, 0, imagecolorallocatealpha( $logo, 0, 0, 0, 127 ) );
	imagealphablending( $logo, true );
	imageantialias( $logo, true );
	imagefilledellipse( $logo, 120, 120, 200, 200, imagecolorallocate( $logo, 230, 80, 30 ) );
	imagefilledrectangle( $logo, 260, 60, 440, 180, imagecolorallocate( $logo, 20, 110, 200 ) );
	for ( $i = 0; $i < 12; $i++ ) {
		imageline( $logo, 250 + $i * 16, 200, 270 + $i * 16, 230, imagecolorallocatealpha( $logo, 20, 20, 20, 40 ) );
	}
	imagesavealpha( $logo, true );
	imagepng( $logo, $logo_path, 0 );
	$logo_lossless = $bdir . '/logo-lossless.png';
	imagepng( $logo, $logo_lossless, 9 );
	$res_logo = $engine->optimize_file( $logo_path, $base_opts );
	wpst_assert( 3 === wpst_test_png_color_type( $logo_path ) && filesize( $logo_path ) < filesize( $logo_lossless ) * 0.6, "[{$tag}] Flat graphic PNG quantized to palette (" . filesize( $logo_lossless ) . 'B lossless → ' . filesize( $logo_path ) . 'B)' );

	// Smooth alpha gradient: quantization would band, so the PNG must stay truecolor.
	$grad_path = $bdir . '/glow.png';
	$grad      = imagecreatetruecolor( 256, 256 );
	imagealphablending( $grad, false );
	imagesavealpha( $grad, true );
	for ( $y = 0; $y < 256; $y++ ) {
		for ( $x = 0; $x < 256; $x++ ) {
			imagesetpixel( $grad, $x, $y, imagecolorallocatealpha( $grad, $x, $y, 255 - $x, (int) ( $y / 2 ) ) );
		}
	}
	imagepng( $grad, $grad_path, 0 );
	$engine->optimize_file( $grad_path, array( 'mode' => 'ultra' ) + $base_opts );
	wpst_assert( 6 === wpst_test_png_color_type( $grad_path ), "[{$tag}] Smooth alpha gradient PNG rejected by quantization fidelity check (stays RGBA)" );

	// EXIF Orientation=6 (rotate 90° CW) is baked into pixels before metadata is stripped.
	$rot_path = $bdir . '/rotated.jpg';
	$rot      = imagecreatetruecolor( 200, 100 );
	imagefilledrectangle( $rot, 0, 0, 99, 99, imagecolorallocate( $rot, 255, 0, 0 ) );
	imagefilledrectangle( $rot, 100, 0, 199, 99, imagecolorallocate( $rot, 0, 0, 255 ) );
	imagejpeg( $rot, $rot_path, 95 );
	wpst_test_jpeg_insert_segment( $rot_path, wpst_test_exif_orientation_segment( 6 ) );
	$engine->optimize_file( $rot_path, array( 'mode' => 'lossless' ) + $base_opts );
	$rot_out = imagecreatefromjpeg( $rot_path );
	$top     = imagecolorat( $rot_out, 50, 20 );
	$bottom  = imagecolorat( $rot_out, 50, 180 );
	$exif_after = function_exists( 'exif_read_data' ) ? @exif_read_data( $rot_path ) : array();
	wpst_assert( 100 === imagesx( $rot_out ) && 200 === imagesy( $rot_out ) && ( $top >> 16 & 255 ) > 200 && ( $bottom & 255 ) > 200 && (int) ( $exif_after['Orientation'] ?? 1 ) <= 1, "[{$tag}] EXIF-rotated JPEG is auto-oriented so stripping metadata keeps it upright" );

	// ICC colour profile survives metadata stripping.
	$icc_bytes = is_readable( '/usr/share/color/icc/ghostscript/a98.icc' ) ? (string) file_get_contents( '/usr/share/color/icc/ghostscript/a98.icc' ) : '';
	$icc_path  = $bdir . '/wide-gamut.jpg';
	imagejpeg( $noise, $icc_path, 95 );
	if ( 'gd' === $backend ) {
		$fake_icc = '' !== $icc_bytes ? $icc_bytes : str_repeat( "\x42", 300 );
		$body     = "ICC_PROFILE\x00\x01\x01" . $fake_icc;
		wpst_test_jpeg_insert_segment( $icc_path, "\xFF\xE2" . pack( 'n', strlen( $body ) + 2 ) . $body );
		$engine->optimize_file( $icc_path, $base_opts );
		wpst_assert( str_contains( (string) file_get_contents( $icc_path ), $body ), '[GD] ICC profile re-embedded into re-encoded JPEG after metadata strip' );
	} elseif ( '' !== $icc_bytes ) {
		$ii = new Imagick( $icc_path );
		$ii->profileImage( 'icc', $icc_bytes );
		$ii->setImageCompressionQuality( 95 );
		$ii->writeImage( $icc_path );
		$engine->optimize_file( $icc_path, $base_opts );
		$io       = new Imagick( $icc_path );
		$profiles = $io->getImageProfiles( 'icc', true );
		$sampling = (string) $io->getImageProperty( 'jpeg:sampling-factor' );
		wpst_assert( ! empty( $profiles['icc'] ) && strlen( $profiles['icc'] ) === strlen( $icc_bytes ), '[IMAGICK] ICC profile kept when EXIF is stripped' );
		wpst_assert( str_starts_with( $sampling, '2x2' ), "[IMAGICK] Photo JPEG written with 4:2:0 chroma subsampling ({$sampling})" );
	} else {
		wpst_assert( true, '[IMAGICK] ICC test skipped (no system ICC profile available)' );
	}
}
$engine->force_backend = '';

// Optimizing an attachment with resize returns corrected metadata dimensions & filesize.
$att_big = $opt_dir . '/attachment-big.jpg';
imagejpeg( $big, $att_big, 95 );
$wpst_mock_attachments[905] = array( 'url' => 'https://example.com/wp-content/uploads/2026/11/opt-tests/attachment-big.jpg', 'file' => $att_big );
$saved_img_settings = get_option( 'wpst_image_optimizer_settings', array() );
update_option( 'wpst_image_optimizer_settings', array( 'max_width' => 800, 'max_height' => 800, 'generate_avif' => false ) );
$meta_in  = array( 'width' => 1200, 'height' => 800, 'file' => '2026/11/opt-tests/attachment-big.jpg', 'filesize' => filesize( $att_big ), 'sizes' => array() );
$meta_out = $img_opt->on_upload_generate_metadata( $meta_in, 905 );
clearstatcache();
wpst_assert( 800 === $meta_out['width'] && 533 === $meta_out['height'] && filesize( $att_big ) === $meta_out['filesize'], 'Upload filter returns metadata with resized dimensions (800x533) and real filesize' );

// Bulk optimizer: failures are recorded and never re-selected (no infinite loop).
$wpdb->insert( $wpdb->posts, array( 'ID' => 905, 'post_title' => 'big', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
foreach ( array( 906, 907 ) as $missing_id ) {
	$wpst_mock_attachments[ $missing_id ] = array( 'url' => '', 'file' => $opt_dir . "/missing-{$missing_id}.jpg" );
	$wpdb->insert( $wpdb->posts, array( 'ID' => $missing_id, 'post_title' => 'missing', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
}
$bulk1 = $img_opt->process_bulk_batch( 5 );
$bulk2 = $img_opt->process_bulk_batch( 5 );
wpst_assert( 2 === $bulk1['processed'] && 0 === $bulk2['processed'] && 2 === $bulk1['stats']['failed_images'] && 0 === $bulk1['stats']['pending_images'], 'Bulk batch records failed images once and then terminates (failed=2, pending=0)' );
$fail_meta = get_post_meta( 906, '_wpst_image_opt_meta', true );
wpst_assert( 'failed' === ( $fail_meta['status'] ?? '' ) && '' !== ( $fail_meta['error'] ?? '' ), 'Failed attachment stores status=failed with an error message for the Media Library retry button' );
update_option( 'wpst_image_optimizer_settings', $saved_img_settings );

// --- 5c. Background queue, thumbnail backups, running stats, lazy/background delivery ---
echo "\n=== 5c. Image Optimizer Queue, Restore Rebuild, Stats Counters & Lazy/Background Delivery ===\n";

// Analyzer reading the engine's decoded canvas classifies exactly like decoding the file itself.
foreach ( $backends as $backend ) {
	$engine->force_backend = $backend;
	$cmp_path              = $opt_dir . "/cmp-{$backend}.jpg";
	imagejpeg( $noise, $cmp_path, 95 );
	$file_profile = $analyzer->analyze( $cmp_path, 'smart' );
	$res_cmp      = $engine->optimize_file( $cmp_path, array( 'mode' => 'smart', 'generate_webp' => false ) );
	wpst_assert( $res_cmp['profile'] === $file_profile['profile'] && $res_cmp['qualities']['jpeg'] === $file_profile['jpeg_quality'], '[' . strtoupper( $backend ) . "] Analyzer reuses the decoded canvas with identical results ({$res_cmp['profile']}, q{$res_cmp['qualities']['jpeg']})" );
}
$engine->force_backend = '';

// Background queue: enqueue on upload, drain in a worker run, honour the lock.
$q_file = $opt_dir . '/queued.jpg';
imagejpeg( $noise, $q_file, 95 );
$wpst_mock_attachments[910] = array( 'url' => '', 'file' => $q_file );
$wpdb->insert( $wpdb->posts, array( 'ID' => 910, 'post_title' => 'queued', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
$img_opt->enqueue( 910 );
$img_opt->enqueue( 910 );
wpst_assert( array( 910 ) === $img_opt->get_queue(), 'Upload enqueues the attachment once for background optimization' );
update_option( WPST_Image_Optimizer::QUEUE_LOCK_OPTION, time() );
wpst_assert( 0 === $img_opt->process_queue() && array( 910 ) === $img_opt->get_queue(), 'Queue worker respects a running lock' );
update_option( WPST_Image_Optimizer::QUEUE_LOCK_OPTION, 0 );
$q_done = $img_opt->process_queue();
$q_meta = get_post_meta( 910, '_wpst_image_opt_meta', true );
wpst_assert( 1 === $q_done && array() === $img_opt->get_queue() && 'optimized' === ( $q_meta['status'] ?? '' ) && 0 === (int) get_option( WPST_Image_Optimizer::QUEUE_LOCK_OPTION, 0 ), 'Queue worker optimizes queued attachment, empties queue and releases lock' );

// Thumbnails are not backed up; restore rebuilds them from the restored original.
$t_main = $opt_dir . '/with-thumbs.jpg';
$t_thumb = $opt_dir . '/with-thumbs-300x200.jpg';
$t_grad = imagecreatetruecolor( 400, 300 );
for ( $y = 0; $y < 300; $y++ ) {
	imageline( $t_grad, 0, $y, 399, $y, imagecolorallocate( $t_grad, (int) ( $y * 0.8 ), 120, 255 - (int) ( $y * 0.8 ) ) );
}
imagejpeg( $t_grad, $t_main, 95 );
$t_src = imagecreatefromjpeg( $t_main );
$t_dst = imagecreatetruecolor( 300, 200 );
imagecopyresampled( $t_dst, $t_src, 0, 0, 0, 0, 300, 200, 400, 300 );
imagejpeg( $t_dst, $t_thumb, 90 );
$t_main_bytes = filesize( $t_main );
$wpst_mock_attachments[911] = array( 'url' => '', 'file' => $t_main );
$t_meta = array(
	'width'  => 400,
	'height' => 300,
	'sizes'  => array( 'medium' => array( 'file' => 'with-thumbs-300x200.jpg', 'width' => 300, 'height' => 200 ) ),
);
$t_res = $img_opt->optimize_attachment( 911, $t_meta );
$thumb_backup = WPST_Image_Optimizer::backup_dir( WP_CONTENT_DIR . '/uploads' ) . '/2026/11/opt-tests/with-thumbs-300x200.jpg';
wpst_assert( ! empty( $t_res['success'] ) && ! file_exists( $thumb_backup ) && file_exists( $t_thumb . '.webp' ), 'Thumbnail optimized without its own backup copy (saves disk)' );
$img_opt->restore_attachment( 911 );
$t_dim = getimagesize( $t_thumb );
wpst_assert( filesize( $t_main ) === $t_main_bytes && 300 === $t_dim[0] && 200 === $t_dim[1] && ! file_exists( $t_thumb . '.webp' ), 'Restore recovers the original and rebuilds the 300x200 thumbnail from it' );

// Running totals match a full rescan of post meta.
$live    = $img_opt->get_library_stats();
$rescan  = $img_opt->get_stats_counters( true );
wpst_assert( $live['optimized_images'] === $rescan['optimized'] && $live['failed_images'] === $rescan['failed'] && $live['saved_bytes'] === $rescan['saved_bytes'], "Running stats counters stay in sync with post meta (optimized={$rescan['optimized']}, failed={$rescan['failed']})" );

// Server-side bulk job: state survives page reloads, pauses, and ends cleanly.
$img_opt->start_bulk();
wpst_assert( false === $img_opt->is_bulk_running() && 0 === (int) $img_opt->get_library_stats()['pending_images'], 'Background bulk optimize run finishes and clears its running flag' );
update_option( WPST_Image_Optimizer::BULK_STATE_OPTION, array( 'running' => true ) );
$status = $img_opt->bulk_status();
$img_opt->stop_bulk();
wpst_assert( true === $status['running'] && false === $img_opt->is_bulk_running() && 0 === $img_opt->bulk_step()['processed'], 'Bulk optimize status reports running across requests and pause stops it' );

// Lazy-loaded <img> (data-src/data-srcset) gets <source data-srcset>; inline backgrounds get image-set().
$lazy_html = '<img src="data:image/gif;base64,R0lGOD" data-src="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg" data-srcset="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg 600w" class="lazyload">';
$lazy_out  = $img_opt->rewrite_html_to_picture( $lazy_html );
wpst_assert( str_contains( $lazy_out, '<source type="image/webp" data-srcset="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg.webp 600w"' ), 'Lazy-loaded <img data-src/data-srcset> wrapped with <source data-srcset> WebP' );
$bg_html = '<div class="hero" style="background-image: url(\'https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg\'); color:#fff">x</div>';
$bg_out  = $img_opt->rewrite_html_to_picture( $bg_html );
wpst_assert( str_contains( $bg_out, "background-image:image-set(" ) && str_contains( $bg_out, "smooth-sky.jpg.webp) type('image/webp')" ) && str_contains( $bg_out, "url('https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg')" ), 'Inline CSS background gains an image-set() WebP/AVIF declaration after the original' );
$bg_ext = '<div style="background:url(https://cdn.other.com/a.jpg)"></div>';
wpst_assert( $bg_ext === $img_opt->rewrite_html_to_picture( $bg_ext ), 'External background URLs are left untouched' );

// =========================================================================
// TEST 6: WP Rocket Performance & Cache Suite
// =========================================================================
echo "\n=== 6. WP Rocket Performance & Cache Suite Tests ===\n";
update_option( 'wpst_performance_settings', array(
	'page_cache'          => true,
	'mobile_cache'        => false,
	'cache_lifespan_hrs'  => 10,
	'ignored_query_args'  => "utm_source\nfbclid",
	'excluded_urls'       => "/cart/*\n/checkout/*",
	'minify_html'         => true,
	'minify_css'          => true,
	'rucss_enabled'       => true,
	'rucss_safelist'      => "is-.*\nmodal.*",
	'critical_css'        => 'body { margin: 0; }',
	'minify_js'           => true,
	'defer_js'            => true,
	'defer_js_exclude'    => 'jquery.min.js',
	'delay_js'            => true,
	'delay_js_timeout'    => 10,
	'delay_js_exclude'    => 'jquery.min.js',
	'lazyload_images'     => true,
	'lazyload_iframes'    => true,
	'lazyload_skip_first' => 2,
	'hero_fetchpriority'  => true,
	'youtube_facade'      => true,
	'add_image_dims'      => true,
	'preload_hover_links' => true,
	'dns_prefetch'        => 'fonts.googleapis.com',
	'preconnect'          => 'https://cdn.example.com',
) );

$page_cache = new WPST_Page_Cache();
$page_cache->register_rest_routes();
$cache_route = $wpst_mock_rest_routes['wpst/v1/cache/purge'] ?? array();
wpst_assert( 'POST' === ( $cache_route['methods'] ?? '' ) && is_callable( $cache_route['permission_callback'] ?? null ), 'REST route wpst/v1/cache/purge is registered with a permission callback' );
$purge_all_resp = $page_cache->rest_purge( new WP_REST_Request( 'POST' ) )->get_data();
wpst_assert( 'all' === $purge_all_resp['scope'] && true === $purge_all_resp['success'], 'REST cache purge without urls purges everything' );
$purge_urls_resp = $page_cache->rest_purge( new WP_REST_Request( 'POST', array(), array( 'urls' => array( 'https://example.com/hello/', 'https://evil.test/x/' ) ) ) )->get_data();
wpst_assert( array( 'https://example.com/hello/' ) === $purge_urls_resp['purged'] && array( 'https://evil.test/x/' ) === $purge_urls_resp['skipped'], 'REST cache purge with urls purges only this site\'s URLs' );
$preloader  = new WPST_Preloader( $page_cache );
$html_opt   = new WPST_HTML_Optimizer( $page_cache, $img_opt, $preloader );

// Create a local CSS & JS file inside our temp ABSPATH.
@mkdir( ABSPATH . 'assets', 0755, true );
file_put_contents( ABSPATH . 'assets/style.css', "/* comment */\n.hero { color: red; }\n.is-open { display: block; }\n.unused-xyz { background: blue; }\n@keyframes spin { from { opacity: 0; } to { opacity: 1; } }\n" );
file_put_contents( ABSPATH . 'assets/app.js', "// app init\nconsole.log('https://example.com');\n" );

$sample_html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
	<title>Perf Test</title>
	<link rel="stylesheet" href="https://example.com/assets/style.css">
	<script src="https://example.com/assets/jquery.min.js"></script>
	<script src="https://example.com/assets/app.js"></script>
</head>
<body>
	<!-- regular html comment to strip -->
	<div class="hero">
		<img src="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg" alt="Hero1">
		<img src="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg" alt="Hero2">
		<img src="https://example.com/wp-content/uploads/2026/11/smooth-sky.jpg" alt="BelowFold3">
	</div>
	<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>
	<pre>  keep   spacing   in   pre  </pre>
</body>
</html>
HTML;

$out_html = $html_opt->optimize_html( $sample_html );

wpst_assert( ! str_contains( $out_html, 'regular html comment to strip' ) && str_contains( $out_html, '<pre>  keep   spacing   in   pre  </pre>' ), 'HTML minifier removes comments while preserving <pre> whitespace' );
$wpst_rucss_css = preg_match( '#href="https://example.com/wp-content/cache/wpst-min/rucss/([a-f0-9]{32}\.css)"#', $out_html, $wpst_rm ) ? (string) file_get_contents( WP_CONTENT_DIR . '/cache/wpst-min/rucss/' . $wpst_rm[1] ) : '';
wpst_assert( str_contains( $wpst_rucss_css, '.hero{color:red}' ) && str_contains( $wpst_rucss_css, '.is-open{display:block}' ) && str_contains( $wpst_rucss_css, '@keyframes spin' ) && ! str_contains( $wpst_rucss_css, '.unused-xyz' ), 'Local RUCSS preserves used classes, safelist & @keyframes while stripping .unused-xyz' );
wpst_assert( ! str_contains( $out_html, '<style class="wpst-rucss"' ) && str_contains( $out_html, '<link rel="stylesheet"' ), 'RUCSS links a cached stylesheet file instead of printing an inline <style>' );
wpst_assert( ! str_contains( $out_html, 'wpst-critical-css' ), 'Critical CSS is not printed into the buffer (it is enqueued with wp_add_inline_style)' );
wpst_assert( str_contains( $out_html, 'type="wpstlazyloadscript"' ) && str_contains( $out_html, 'data-wpst-src=' ) && str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), 'wpst-scripts-loaded' ) && ! str_contains( $out_html, 'wpst-scripts-loaded' ), 'Delay JS rewrites eligible scripts; the loader is a separate enqueued file' );
wpst_assert( str_contains( $out_html, '<script src="https://example.com/assets/jquery.min.js"></script>' ), 'Delay JS respects exclusion list (jquery.min.js untouched)' );

// 6a-bis. Delay JS defaults, companion exclusion, late DOMContentLoaded/load replay, CSS minifier safety.
$delay_defaults = WPST_Installer::default_delay_js_exclusions();
wpst_assert( str_contains( $delay_defaults, 'jquery-migrate' ) && str_contains( $delay_defaults, 'cookieyes' ) && str_contains( $delay_defaults, 'complianz' ) && str_contains( $delay_defaults, 'cookiebot' ), 'Default Delay JS exclusions cover jQuery and cookie-consent banners' );
$ga_html = '<html><body>'
	. '<script src="https://www.googletagmanager.com/gtag/js?id=G-TEST" id="google_gtagjs-js" async></script>'
	. '<script id="google_gtagjs-js-after">window.dataLayer = window.dataLayer || [];function gtag(){dataLayer.push(arguments);}gtag("config", "G-TEST");</script>'
	. '<script src="https://example.com/wp-content/plugins/google-site-kit/dist/assets/js/googlesitekit-events-provider-contact-form-7.js" id="googlesitekit-events-provider-contact-form-7-js"></script>'
	. '<script src="https://example.com/wp-content/uploads/wpst-analytics/gtag-G-TEST.js" id="wpst-analytics"></script>'
	. '<script src="https://example.com/wp-content/plugins/site-ask/assets/popup.js" id="site-ask-js"></script>'
	. '<script id="oaiq-pixel">window.oaiq = window.oaiq || [];</script>'
	. '<script>!function(f,b,e,v,n,t,s){t.src=v}(window,document,"script","https://connect.facebook.net/en_US/fbevents.js");fbq("init","1");</script>'
	. '<script>(function(g,d,o){var s=d.createElement(o);s.src="https://d.line-scdn.net/n/line_tag/public/release/v1/lt.js";})(window,document,"script");</script>'
	. '<script>(function(c,l,a,r,i,t,y){t.src="https://www.clarity.ms/tag/"+i;})(window,document,"clarity","script","abc");</script>'
	. '<script src="https://example.com/wp-content/themes/t/app.js" id="theme-js"></script>'
	. '</body></html>';
$ga_out = $html_opt->optimize_js( $ga_html, array( 'delay_js' => true, 'delay_js_timeout' => 10, 'delay_js_exclude' => $delay_defaults ), 'https://example.com', ABSPATH );
wpst_assert( 1 === substr_count( $ga_out, 'wpstlazyloadscript' ) && str_contains( $ga_out, 'data-wpst-src="https://example.com/wp-content/themes/t/app.js"' ), 'Default Delay JS exclusions keep GA4 / gtag, Site Kit events, local analytics, consult popup, oaiq / Meta / LINE pixels and Clarity un-delayed' );
$companion_html = '<html><body>'
	. '<script id="cookie-law-info-js-extra">var _ckyConfig = {"a":1};</script>'
	. '<script src="https://example.com/wp-content/plugins/cookie-law-info/script.js" id="cookie-law-info-js"></script>'
	. '<script id="cookie-law-info-js-after">window.ckyReady = true;</script>'
	. '<script id="theme-js-extra">var themeCfg = {};</script>'
	. '<script src="https://example.com/wp-content/themes/t/app.js" id="theme-js"></script>'
	. '</body></html>';
$companion_out = $html_opt->optimize_js( $companion_html, array( 'delay_js' => true, 'delay_js_timeout' => 10, 'delay_js_exclude' => $delay_defaults ), 'https://example.com', ABSPATH );
wpst_assert( str_contains( $companion_out, '<script id="cookie-law-info-js-extra">' ) && str_contains( $companion_out, '<script id="cookie-law-info-js-after">' ) && str_contains( $companion_out, '<script src="https://example.com/wp-content/plugins/cookie-law-info/script.js" id="cookie-law-info-js">' ), 'Delay JS keeps an excluded script and its -js-extra/-js-after companions un-delayed' );
wpst_assert( str_contains( $companion_out, '<script type="wpstlazyloadscript" id="theme-js-extra">' ) && str_contains( $companion_out, 'data-wpst-src="https://example.com/wp-content/themes/t/app.js"' ), 'Delay JS still delays non-excluded theme scripts with their companions' );
wpst_assert( str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), 'DOMContentLoaded' ) && str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), 'pointerdown' ) && str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), 'setTimeout(run, timeout)' ) && ' data-timeout="10000" data-idle="0"' === WPST_HTML_Optimizer::delay_js_attributes( array( 'delay_js_timeout' => 10 ) ), 'Delay JS loader replays late DOMContentLoaded/load handlers, listens for clicks, keeps 10s fallback' );
// Module scripts keep their type; nowprocket markers opt out; handles are delayed as a unit.
$cowseal_html = '<html><body>'
	. '<script type="module">import { mountSeal } from "/seal.js"; mountSeal();</script>'
	. '<script type="module" src="https://example.com/wp-content/themes/t/seal.js" id="seal-js"></script>'
	. '<script nowprocket>window.a = 1;</script>'
	. '<script data-nowprocket src="https://example.com/wp-content/themes/t/b.js"></script>'
	. '<script src="https://example.com/wp-content/themes/t/c.js" id="ctheme-js" nowprocket></script>'
	. '<script id="ctheme-js-after">ctheme.init();</script>'
	. '<script src="https://example.com/wp-includes/js/dist/i18n.min.js" id="wp-i18n-js"></script>'
	. '<script id="wp-i18n-js-after">wp.i18n.setLocaleData( { "text direction\u0004ltr": [ "ltr" ] } );</script>'
	. '<script src="https://example.com/wp-content/plugins/x/x.js" id="xplug-js"></script>'
	. '<script id="xplug-js-before">var mountSealCfg = {};</script>'
	. '</body></html>';
$cowseal_excl = "mountSeal\nwp.i18n";
$cowseal_out  = $html_opt->optimize_js( $cowseal_html, array( 'delay_js' => true, 'delay_js_timeout' => 10, 'delay_js_exclude' => $cowseal_excl ), 'https://example.com', ABSPATH );
wpst_assert( str_contains( $cowseal_out, '<script type="module">import { mountSeal }' ), 'Inline module script matching an exclusion stays a module' );
wpst_assert( str_contains( $cowseal_out, '<script type="wpstlazyloadscript" data-wpst-type="module"  data-wpst-src="https://example.com/wp-content/themes/t/seal.js" id="seal-js">' ), 'Delayed module script keeps its type in data-wpst-type' );
wpst_assert( str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), "if (a.name === 'data-wpst-type') { s.type = a.value; return; }" ), 'Delay JS loader restores the original script type' );
wpst_assert( str_contains( $cowseal_out, '<script nowprocket>window.a = 1;</script>' ) && str_contains( $cowseal_out, '<script data-nowprocket src="https://example.com/wp-content/themes/t/b.js"></script>' ), 'nowprocket / data-nowprocket scripts are not delayed' );
wpst_assert( str_contains( $cowseal_out, '<script id="ctheme-js-after">ctheme.init();</script>' ), 'Companion of a nowprocket main script is not delayed either' );
wpst_assert( str_contains( $cowseal_out, '<script type="wpstlazyloadscript" id="wp-i18n-js-after">' ) && str_contains( $cowseal_out, 'data-wpst-src="https://example.com/wp-includes/js/dist/i18n.min.js" id="wp-i18n-js"' ), 'Companion body matching an exclusion stays delayed with its delayed main script' );
wpst_assert( str_contains( $cowseal_out, '<script type="wpstlazyloadscript" id="xplug-js-before">' ), '-js-before companion follows its main script decision' );
// Round 2: Defer JS must not separate a main script from its inline -js-after companion.
$defer_html = '<html><body>'
	. '<script src="https://example.com/wp-includes/js/dist/hooks.min.js" id="wp-hooks-js"></script>'
	. '<script src="https://example.com/wp-includes/js/dist/i18n.min.js" id="wp-i18n-js"></script>'
	. '<script id="wp-i18n-js-after">wp.i18n.setLocaleData( { "": {} }, "default" );</script>'
	. '<script src="https://example.com/wp-content/themes/t/app.js" id="app-js" data-defer-hint="no"></script>'
	. '<script src="https://example.com/wp-content/plugins/k/keep.js" id="keepme-js"></script>'
	. '<script id="keepme-js-after">keep.go();</script>'
	. '</body></html>';
$defer_out = $html_opt->optimize_js( $defer_html, array( 'defer_js' => true, 'defer_js_exclude' => 'keepme' ), 'https://example.com', ABSPATH );
$after_b64 = base64_encode( 'wp.i18n.setLocaleData( { "": {} }, "default" );' );
wpst_assert( str_contains( $defer_out, 'id="wp-hooks-js" defer>' ) && str_contains( $defer_out, 'id="wp-i18n-js" defer>' ), 'Defer JS defers wp-hooks / wp-i18n' );
wpst_assert( str_contains( $defer_out, '<script id="wp-i18n-js-after" src="data:text/javascript;base64,' . $after_b64 . '" defer></script>' ), 'Inline -js-after of a deferred script is deferred with it (data: URL, document order kept)' );
wpst_assert( strpos( $defer_out, 'id="wp-i18n-js" defer' ) < strpos( $defer_out, 'id="wp-i18n-js-after"' ), 'Deferred -js-after stays right after its main script' );
wpst_assert( str_contains( $defer_out, 'data-defer-hint="no" defer>' ), 'A "defer" substring in another attribute no longer blocks Defer JS' );
wpst_assert( str_contains( $defer_out, 'id="keepme-js"></script><script id="keepme-js-after">keep.go();</script>' ), 'Defer exclusion also matches the script id; its -js-after stays inline' );

// Round 2: Minify HTML keeps Cloudflare directive comments.
$cf_html = '<p><!--email_off-->a@b.c<!--/email_off--></p><!--sse--><b>x</b><!--/sse--><!-- strip me --><!--[if IE]><p>ie</p><![endif]-->';
$cf_min  = $html_opt->minify_html( $cf_html );
wpst_assert( str_contains( $cf_min, '<!--email_off-->a@b.c<!--/email_off-->' ) && str_contains( $cf_min, '<!--sse-->' ) && str_contains( $cf_min, '<!--/sse-->' ), 'Minify HTML keeps Cloudflare email_off / sse comments' );
wpst_assert( ! str_contains( $cf_min, 'strip me' ) && str_contains( $cf_min, '<!--[if IE]>' ), 'Minify HTML still strips regular comments and keeps conditional comments' );
wpst_assert( in_array( '/^\s*\/?\s*(?:email_off|sse)\s*$/i', WPST_HTML_Optimizer::kept_comment_patterns(), true ), 'Kept-comment patterns are exposed for the wpst_minify_html_keep_comments filter' );
$css_min = $html_opt->minify_css_string( ".a { width: calc(100% + 10px); }\n.b :hover { color : red; }" );
wpst_assert( str_contains( $css_min, 'calc(100% + 10px)' ) && str_contains( $css_min, '.b :hover' ), 'CSS minifier keeps spaces required by calc() and descendant pseudo selectors' );
$perf_backup = get_option( 'wpst_performance_settings' );
update_option( 'wpst_performance_settings', array( 'delay_js' => false, 'delay_js_exclude' => "jquery.min.js\njquery.js\nwp-includes/js/dist" ) );
WPST_Installer::seed_default_options();
$perf_migrated = get_option( 'wpst_performance_settings' );
wpst_assert( false === $perf_migrated['delay_js'] && $perf_migrated['delay_js_exclude'] === $delay_defaults, 'Upgrade keeps an existing site\'s Delay JS switch but refreshes an untouched old exclusion list' );
$delay_1428 = "jquery.min.js\r\njquery.js\r\njquery-migrate\r\nwp-includes/js/dist\r\ncookie-law-info\r\ncookieyes\r\ncookie-notice\r\ncomplianz\r\ncmplz\r\ncookiebot\r\nconsent.cookiebot.com\r\niubenda\r\nborlabs-cookie\r\notSDKStub\r\ncookielaw.org\r\nusercentrics\r\ntermly\r\ngdpr-cookie-compliance\r\nreal-cookie-banner\r\n";
update_option( 'wpst_performance_settings', array( 'delay_js' => true, 'delay_js_exclude' => $delay_1428 ) );
WPST_Installer::seed_default_options();
$perf_migrated = get_option( 'wpst_performance_settings' );
wpst_assert( true === $perf_migrated['delay_js'] && $perf_migrated['delay_js_exclude'] === $delay_defaults, 'Upgrade refreshes an untouched 1.4.28 exclusion list (saved with CRLF) to add the analytics / conversion exclusions' );
update_option( 'wpst_performance_settings', array( 'delay_js' => true, 'delay_js_exclude' => $delay_1428 . "my-slider" ) );
WPST_Installer::seed_default_options();
$perf_migrated = get_option( 'wpst_performance_settings' );
wpst_assert( $perf_migrated['delay_js_exclude'] === $delay_1428 . "my-slider", 'Upgrade leaves a customised exclusion list alone' );
delete_option( 'wpst_performance_settings' );
WPST_Installer::seed_default_options();
$perf_fresh = get_option( 'wpst_performance_settings' );
wpst_assert( true === $perf_fresh['delay_js'] && 10 === $perf_fresh['delay_js_timeout'], 'Fresh install enables Delay JS by default with a 10s fallback' );
wpst_assert( empty( $perf_fresh['minify_css'] ) && empty( $perf_fresh['minify_js'] ) && empty( $perf_fresh['async_css'] ) && empty( $perf_fresh['rucss_enabled'] ), 'Fresh install keeps risky file optimizations (CSS/JS minify, async CSS, RUCSS) off' );
wpst_assert( true === $perf_fresh['defer_js'] && str_contains( $perf_fresh['defer_js_exclude'], 'jquery-migrate' ), 'Fresh install enables Defer JS by default and keeps jQuery core + migrate blocking' );
wpst_assert( true === $perf_fresh['page_cache'] && 1 === (int) get_option( 'wpst_cache_autodeploy' ), 'Fresh install enables page cache and schedules a one-time drop-in deploy' );
update_option( 'wpst_performance_settings', array( 'page_cache' => false, 'defer_js' => false ) );
delete_option( 'wpst_cache_autodeploy' );
WPST_Installer::seed_default_options();
$perf_kept = get_option( 'wpst_performance_settings' );
wpst_assert( false === $perf_kept['page_cache'] && false === $perf_kept['defer_js'] && false === get_option( 'wpst_cache_autodeploy', false ), 'Existing site keeps its saved page cache / Defer JS switches and gets no auto-deploy' );
// Auto-deploy: one attempt, never overwrites another plugin's drop-in.
$ad_dir = $tmp_env . '/autodeploy';
@mkdir( $ad_dir, 0755, true );
file_put_contents( $ad_dir . '/advanced-cache.php', "<?php\n// WP Rocket drop-in\n" );
wpst_assert( true === WPST_Installer::foreign_advanced_cache_present( $ad_dir ), 'Another plugin\'s advanced-cache.php is detected as foreign' );
update_option( 'wpst_performance_settings', array( 'page_cache' => true ) );
update_option( 'wpst_cache_autodeploy', 1 );
wpst_assert( false === $page_cache->maybe_autodeploy_advanced_cache( $ad_dir ) && str_contains( (string) file_get_contents( $ad_dir . '/advanced-cache.php' ), 'WP Rocket' ), 'Auto-deploy leaves a foreign advanced-cache.php untouched' );
wpst_assert( false === get_option( 'wpst_cache_autodeploy', false ), 'Auto-deploy flag is cleared after a single attempt' );
unlink( $ad_dir . '/advanced-cache.php' );
wpst_assert( false === WPST_Installer::foreign_advanced_cache_present( $ad_dir ), 'Missing advanced-cache.php is not foreign' );
update_option( 'wpst_cache_autodeploy', 1 );
wpst_assert( true === $page_cache->maybe_autodeploy_advanced_cache( $ad_dir ) && str_contains( (string) file_get_contents( $ad_dir . '/advanced-cache.php' ), "'WPST_ADVANCED_CACHE'" ), 'Auto-deploy writes our drop-in when none exists' );
wpst_assert( false === $page_cache->maybe_autodeploy_advanced_cache( $ad_dir ), 'Auto-deploy does not run a second time' );
update_option( 'wpst_performance_settings', $perf_backup );
wpst_assert( str_contains( $out_html, 'fetchpriority="high"' ) && str_contains( $out_html, 'alt="BelowFold3" width="600" height="400" loading="lazy" decoding="async"' ), 'LazyLoad protects first 2 LCP images, adds fetchpriority="high" + dimensions + lazy on 3rd image' );
wpst_assert( str_contains( $out_html, 'class="wpst-yt-facade"' ) && str_contains( $out_html, 'i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg' ), 'YouTube iframe replaced with lightweight thumbnail facade' );
wpst_assert( str_contains( $out_html, 'rel="dns-prefetch"' ) && str_contains( $out_html, 'rel="preconnect"' ), 'DNS Prefetch & Preconnect hints injected' );

// Static Page Cache + advanced-cache.php drop-in.
$deploy = $page_cache->deploy_advanced_cache();
wpst_assert( true === $deploy['ok'] && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) && file_exists( $page_cache->get_cache_root() . '/config.json' ) && ! file_exists( $page_cache->get_cache_root() . '/config.php' ), 'advanced-cache.php drop-in & config.json deployed cleanly' );
$wpst_cfg_json = json_decode( (string) file_get_contents( $page_cache->get_cache_root() . '/config.json' ), true );
wpst_assert( is_array( $wpst_cfg_json ) && array_key_exists( 'page_cache', $wpst_cfg_json ) && ! str_contains( (string) file_get_contents( $page_cache->get_cache_root() . '/config.json' ), '<?php' ), 'Drop-in config is stored as JSON data, not executable PHP' );
wpst_assert( null === WPST_Page_Cache::safe_cache_path( '/a/../../etc/' ) && null === WPST_Page_Cache::safe_cache_path( '/./x/' ) && null === WPST_Page_Cache::safe_cache_path( '/a\\b/' ) && '/news/%E4%B8%AD' === WPST_Page_Cache::safe_cache_path( '/news/%E4%B8%AD/' ) && '' === WPST_Page_Cache::safe_cache_path( '/' ), 'Cache paths refuse dot segments and backslashes, keep percent-encoded slugs' );
wpst_assert( '' === $page_cache->get_cache_file_path( '/a/../b/', 'example.com' ) && false === $page_cache->store( '<html><body>x</body></html>', '/a/../b/', 'example.com', true ), 'A traversal path is never written to the cache' );

// WP_CACHE auto-toggle in wp-config.php.
$cfg_root = $tmp_env . '/cfgtest';
@mkdir( $cfg_root . '/site', 0755, true );
$sample_cfg = "<?php\ndefine( 'DB_NAME', 'x' );\n\n/* That's all, stop editing! Happy publishing. */\nrequire_once ABSPATH . 'wp-settings.php';\n";
file_put_contents( $cfg_root . '/site/wp-config.php', $sample_cfg );
$en = WPST_WP_Config::enable( $cfg_root . '/site' );
$cfg_after = (string) file_get_contents( $cfg_root . '/site/wp-config.php' );
wpst_assert( $en['ok'] && $en['changed'] && strpos( $cfg_after, "define( 'WP_CACHE', true );" ) < strpos( $cfg_after, "That's all" ), 'WP_CACHE inserted above "That\'s all, stop editing"' );
wpst_assert( file_get_contents( $cfg_root . '/site/' . WPST_WP_Config::BACKUP_NAME ) === $sample_cfg, 'Original wp-config.php backed up before editing' );
$en2 = WPST_WP_Config::enable( $cfg_root . '/site' );
wpst_assert( $en2['ok'] && ! $en2['changed'] && 1 === substr_count( (string) file_get_contents( $cfg_root . '/site/wp-config.php' ), 'WP_CACHE' ), 'Enabling WP_CACHE twice is idempotent' );
wpst_assert( WPST_WP_Config::disable( $cfg_root . '/site' ) && file_get_contents( $cfg_root . '/site/wp-config.php' ) === $sample_cfg, 'Disabling removes only our WP_CACHE line' );
file_put_contents( $cfg_root . '/site/wp-config.php', "<?php\ndefine('WP_CACHE', false); // set by host\n/* That's all, stop editing! */\n" );
WPST_WP_Config::enable( $cfg_root . '/site' );
$flipped = (string) file_get_contents( $cfg_root . '/site/wp-config.php' );
wpst_assert( 1 === substr_count( $flipped, 'WP_CACHE' ) && WPST_WP_Config::file_has_wp_cache( $cfg_root . '/site' ), 'Existing WP_CACHE false is flipped in place, not duplicated' );
file_put_contents( $cfg_root . '/site/wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\n" );
wpst_assert( ! WPST_WP_Config::disable( $cfg_root . '/site' ) && str_contains( (string) file_get_contents( $cfg_root . '/site/wp-config.php' ), 'WP_CACHE' ), 'User-written WP_CACHE define is left alone on disable' );
unlink( $cfg_root . '/site/wp-config.php' );
file_put_contents( $cfg_root . '/wp-config.php', "<?php\n/* That's all, stop editing! */\n" );
wpst_assert( WPST_WP_Config::locate( $cfg_root . '/site' ) === $cfg_root . '/wp-config.php' && WPST_WP_Config::enable( $cfg_root . '/site' )['changed'], 'wp-config.php one level above ABSPATH is found and edited' );
file_put_contents( $cfg_root . '/wp-config.php', "<?php\n" );
chmod( $cfg_root . '/wp-config.php', 0444 );
$ro = WPST_WP_Config::enable( $cfg_root . '/site' );
wpst_assert( ( function_exists( 'posix_getuid' ) && 0 === posix_getuid() ) || ( ! $ro['ok'] && str_contains( $ro['message'], '写入权限' ) ), 'Read-only wp-config.php returns a clear fallback message' );
chmod( $cfg_root . '/wp-config.php', 0644 );

$cached_file = $page_cache->store( $out_html, '/perf-demo/', 'example.com', true );
wpst_assert( is_string( $cached_file ) && file_exists( $cached_file ) && file_exists( $cached_file . '.gz' ), 'Static .html and pre-compressed .html.gz cache files created atomically' );
wpst_assert( true === $page_cache->is_cacheable_request( '/perf-demo/?utm_source=x&fbclid=123' ), 'Ignored marketing query params (utm_source/fbclid) remain cacheable' );
wpst_assert( false === $page_cache->is_cacheable_request( '/cart/view' ), 'Excluded /cart/* URL bypasses cache' );

// 6b. Response-level cache guards.
wpst_assert( false === $page_cache->is_cacheable_response( 500, array() ) && false === $page_cache->is_cacheable_response( 301, array() ), 'Non-200 responses (500/301) are never cached' );
wpst_assert( false === $page_cache->is_cacheable_response( 200, array( 'Content-Type: application/json' ) ), 'Non-HTML responses are never cached' );
wpst_assert( false === $page_cache->is_cacheable_response( 200, array( 'Cache-Control: no-store, private' ) ), 'Responses marked private/no-store are never cached' );
wpst_assert( true === $page_cache->is_cacheable_response( 200, array( 'Content-Type: text/html; charset=UTF-8' ) ), 'Plain 200 HTML response is cacheable' );

// 6c. Tree purge clears pagination but never the whole host by accident.
$home_file  = $page_cache->store( $out_html, '/', 'example.com', true );
$cat_file   = $page_cache->store( $out_html, '/category/news/', 'example.com', true );
$cat_p2     = $page_cache->store( $out_html, '/category/news/page/2/', 'example.com', true );
$home_p2    = $page_cache->store( $out_html, '/page/2/', 'example.com', true );
$page_cache->purge_tree( 'https://example.com/category/news/' );
$page_cache->purge_tree( 'https://example.com/' );
wpst_assert( ! file_exists( (string) $cat_file ) && ! file_exists( (string) $cat_p2 ) && ! file_exists( (string) $cat_p2 . '.gz' ), 'purge_tree removes a term archive and all its paginated pages (+ .gz)' );
wpst_assert( file_exists( (string) $cached_file ) && file_exists( (string) $home_p2 ), 'purge_tree on site root does not wipe unrelated pages' );
$purge_urls = $page_cache->get_post_purge_urls( 101 );
wpst_assert( in_array( 'https://example.com/', $purge_urls['exact'], true ) && in_array( 'https://example.com/page/', $purge_urls['tree'], true ), 'Post purge list covers homepage and its pagination' );
$page_cache->on_save_post_purge( 101 );
wpst_assert( ! file_exists( (string) $home_file ) && ! file_exists( (string) $home_p2 ), 'Saving a post purges the homepage and /page/N/ archive pages' );

// 6d. Server rules: Nginx must honour the bypass flag, both servers serve pre-compressed files.
$nginx = $page_cache->get_nginx_cache_rules();
wpst_assert( str_contains( $nginx, 'try_files $wpst_cache_file' ) && str_contains( $nginx, 'if ($wpst_skip = 0)' ), 'Nginx try_files only serves cache when bypass conditions are not met' );
wpst_assert( str_contains( $nginx, 'gzip on;' ) && str_contains( $nginx, 'gzip_static on;' ) && str_contains( $nginx, 'gzip_vary on;' ), 'Nginx snippet enables gzip, gzip_vary and gzip_static' );
wpst_assert( str_contains( $nginx, '"^/cart/.*"' ) && str_contains( $nginx, 'woocommerce_items_in_cart' ), 'Nginx snippet includes excluded URLs and cart cookie bypass' );
$apache = $page_cache->get_apache_cache_rules();
wpst_assert( str_contains( $apache, 'index-https.html.gz [L]' ) && str_contains( $apache, 'index-https.html.br [L]' ) && str_contains( $apache, '<IfModule mod_filter.c>' ) && str_contains( $apache, 'application/rss+xml' ), 'Apache rules serve .br/.gz directly and use mod_filter with extended MIME list' );
wpst_assert( 1 === preg_match( '/RewriteCond %\{REQUEST_URI\} \^\/cart\/\.\* \[NC,OR\]\nRewriteCond %\{REQUEST_URI\} \^\/checkout\/\.\* \[NC\]\nRewriteRule \.\* - \[E=WPST_SKIP:1\]/', $apache ), 'Apache skip conditions are OR-chained with the last condition un-ORed' );
wpst_assert( ! str_contains( $apache, 'HTTP_USER_AGENT' ), 'Apache rules do not filter mobile UAs while separate mobile cache is off' );
$perf_tmp                 = get_option( 'wpst_performance_settings' );
$perf_tmp['mobile_cache'] = true;
update_option( 'wpst_performance_settings', $perf_tmp );
wpst_assert( str_contains( $page_cache->get_apache_cache_rules(), 'HTTP_USER_AGENT' ) && str_contains( $page_cache->get_nginx_cache_rules(), '$http_user_agent' ), 'With mobile cache on, server rules hand mobile visitors to PHP (no desktop page for phones)' );
$perf_tmp['mobile_cache'] = false;
update_option( 'wpst_performance_settings', $perf_tmp );
$page_cache->write_config_file();
wpst_assert( str_contains( (string) @file_get_contents( $page_cache->get_cache_root() . '/.htaccess' ), 'AddEncoding gzip .gz' ), 'Cache dir .htaccess lets Apache send .gz files with correct encoding' );

// 6d2. Automatic .htaccess sync (Apache/LiteSpeed).
$ht_path = $tmp_env . '/htaccess-test';
file_put_contents( $ht_path, "# custom top\nOptions -Indexes\n\n# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n" );
$ht_res  = $page_cache->sync_htaccess( $ht_path, true );
$ht_body = (string) file_get_contents( $ht_path );
$ht_pos  = strpos( $ht_body, '# BEGIN WP Super Toolkit Performance & Cache' );
wpst_assert( $ht_res['ok'] && $ht_res['changed'] && false !== $ht_pos && $ht_pos < strpos( $ht_body, '# BEGIN WordPress' ) && str_contains( $ht_body, 'Options -Indexes' ), '.htaccess rules auto-inserted before # BEGIN WordPress, custom rules kept' );
wpst_assert( file_exists( $ht_path . '.wpst-backup' ), '.htaccess backup written before modification' );
$ht_again = $page_cache->sync_htaccess( $ht_path, true );
wpst_assert( $ht_again['ok'] && ! $ht_again['changed'] && 1 === substr_count( (string) file_get_contents( $ht_path ), '# BEGIN WP Super Toolkit Performance & Cache' ), '.htaccess sync is idempotent (no duplicate blocks)' );
$perf_tmp               = get_option( 'wpst_performance_settings' );
$perf_tmp['page_cache'] = false;
update_option( 'wpst_performance_settings', $perf_tmp );
$page_cache->sync_htaccess( $ht_path, true );
$ht_off = (string) file_get_contents( $ht_path );
wpst_assert( ! str_contains( $ht_off, 'WP Super Toolkit' ) && str_contains( $ht_off, '# BEGIN WordPress' ) && str_contains( $ht_off, 'Options -Indexes' ), 'Turning page cache off removes only our .htaccess block' );
$perf_tmp['page_cache'] = true;
update_option( 'wpst_performance_settings', $perf_tmp );
wpst_assert( ! $page_cache->sync_htaccess( $ht_path )['changed'] || $page_cache->is_apache_like(), 'No .htaccess writes on non-Apache servers' );

// 6e. Drop-in: gzip delivery and 304 revalidation (run in a child PHP process).
$dropin_runner = $tmp_env . '/dropin-runner.php';
file_put_contents( $dropin_runner, '<?php
define( "ABSPATH", ' . var_export( ABSPATH, true ) . ' );
define( "WP_CONTENT_DIR", ' . var_export( WP_CONTENT_DIR, true ) . ' );
$_SERVER["REQUEST_METHOD"] = "GET";
$_SERVER["REQUEST_URI"] = "/perf-demo/";
$_SERVER["HTTP_HOST"] = "example.com";
$_SERVER["HTTPS"] = "on";
$_SERVER["HTTP_ACCEPT_ENCODING"] = "gzip";
if ( isset( $argv[1] ) ) { $_SERVER["HTTP_IF_NONE_MATCH"] = $argv[1]; }
register_shutdown_function( function () { fwrite( STDERR, "CODE:" . http_response_code() ); } );
ob_start();
include WP_CONTENT_DIR . "/advanced-cache.php";
' );
$page_cache->deploy_advanced_cache();
$cached_file = $page_cache->store( $out_html, '/perf-demo/', 'example.com', true );
$run_dropin  = static function ( string $etag = '' ) use ( $dropin_runner ): array {
	$cmd = escapeshellarg( PHP_BINARY ) . ' -d html_errors=0 ' . escapeshellarg( $dropin_runner ) . ( '' !== $etag ? ' ' . escapeshellarg( $etag ) : '' ) . ' 2>&1';
	return array( (string) shell_exec( $cmd ) );
};
$dropin_out = $run_dropin()[0];
wpst_assert( str_contains( $dropin_out, "\x1f\x8b\x08" ) && ! str_contains( $dropin_out, 'CODE:304' ), 'Drop-in serves the pre-compressed .gz file to gzip-capable clients' );
$etag_val   = '"' . dechex( (int) filemtime( (string) $cached_file ) ) . '-' . dechex( (int) filesize( (string) $cached_file ) ) . '"';
$dropin_304 = $run_dropin( $etag_val )[0];
wpst_assert( str_contains( $dropin_304, 'CODE:304' ) && ! str_contains( $dropin_304, "\x1f\x8b" ), 'Drop-in answers 304 Not Modified with no body when ETag matches' );
wpst_assert( str_contains( (string) file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' ), 'WPST_DROPIN_VERSION ' . WPST_Page_Cache::DROPIN_VERSION ), 'Deployed drop-in carries current version marker' );
file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', "<?php\ndefine( 'WP_SUPER_TOOLKIT_ADVANCED_CACHE', true );\n" );
wpst_assert( true === $page_cache->maybe_upgrade_advanced_cache() && str_contains( (string) file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' ), 'WPST_DROPIN_VERSION' ), 'Outdated drop-in is upgraded automatically' );

// 6f. RUCSS: selector extraction is shared and results are cached on disk.
$used_sel = $html_opt->extract_used_selectors( $sample_html );
wpst_assert( isset( $used_sel['classes']['hero'], $used_sel['tags']['img'] ) && ! isset( $used_sel['classes']['unused-xyz'] ), 'extract_used_selectors collects classes and tags used in the page' );
$rucss_dir = WP_CONTENT_DIR . '/cache/wpst-min/rucss';
$rucss_before = is_dir( $rucss_dir ) ? count( glob( $rucss_dir . '/*.css' ) ?: array() ) : 0;
$out_again    = $html_opt->optimize_html( $sample_html );
$rucss_after  = count( glob( $rucss_dir . '/*.css' ) ?: array() );
wpst_assert( $rucss_before > 0 && $rucss_before === $rucss_after && $out_again === $out_html, 'Second render reuses cached RUCSS output (no new files, identical HTML)' );
$light_html = $html_opt->optimize_html( $sample_html, array( 'light' => true ) );
wpst_assert( str_contains( $light_html, 'regular html comment to strip' ) && str_contains( $light_html, 'assets/style.css' ) && str_contains( $light_html, 'loading="lazy"' ), 'Logged-in light pipeline skips CSS/JS/HTML minification but keeps lazyload' );

// 6g. Preloader: purged URLs are queued for re-warming.
update_option( 'wpst_preloader_status', array() );
$q_len = $preloader->queue_urls( array( 'https://example.com/', 'https://example.com/category/news/' ) );
$q_len = $preloader->queue_urls( array( 'https://example.com/' ) );
wpst_assert( 2 === $q_len, 'Preloader de-duplicates re-warm queue for purged URLs' );

// 6g2. Expired cache files map back to their page URLs so they can be re-warmed.
$exp_root = $page_cache->get_cache_root();
wpst_assert( 'https://example.com/' === $page_cache->cache_file_to_url( $exp_root . '/example.com/index-https.html' ), 'Expired home page cache file maps back to the home URL' );
wpst_assert( 'https://example.com/blog/hello/' === $page_cache->cache_file_to_url( $exp_root . '/example.com/blog/hello/index-https-mobile.html.gz' ), 'Expired mobile gzip variant maps back to its page URL' );
wpst_assert( null === $page_cache->cache_file_to_url( $exp_root . '/other.test/index-https.html' ) && null === $page_cache->cache_file_to_url( $exp_root . '/config.php' ), 'Files of other hosts and non-page files are not re-warmed' );
$exp_file = $page_cache->get_cache_file_path( '/expired-page/', 'example.com', true, true );
@mkdir( dirname( $exp_file ), 0755, true );
file_put_contents( $exp_file, '<html>old</html>' );
touch( $exp_file, time() - 30 * 3600 );
wpst_assert( $page_cache->purge_expired() >= 1 && ! file_exists( $exp_file ), 'Hourly lifespan purge deletes pages older than the cache lifespan' );

// 6h. Purge + preload works on a site that has never preloaded (no started_at yet).
update_option( 'wpst_preloader_status', array() );
$pp_res    = $preloader->purge_and_preload();
$pp_status = get_option( 'wpst_preloader_status', array() );
wpst_assert( is_int( $pp_res['deleted'] ) && $pp_res['queued'] >= 1 && ! empty( $pp_status['started_at'] ) && in_array( 'https://example.com/', (array) $pp_status['queue'], true ), 'Purge + preload clears the cache and queues the sitemap even before any preload has run' );

// DB Cleaner test.
$wpdb->insert( $wpdb->posts, array( 'post_title' => 'Rev', 'post_content' => '', 'post_type' => 'revision', 'post_status' => 'inherit' ) );
$rev_id = (int) $wpdb->insert_id;
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $rev_id, 'meta_key' => '_rev_meta', 'meta_value' => 'x' ) );
$db_cleaner = new WPST_DB_Cleaner();
$counts_before = $db_cleaner->get_counts();
$cleaned       = $db_cleaner->clean( array( 'revisions', 'optimize_tables' ) );
wpst_assert( 1 === $counts_before['revisions'] && 1 === $cleaned['revisions'], 'DB Cleaner accurately counts and cleans post revisions' );
wpst_assert( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_postmeta WHERE post_id = {$rev_id}" ), 'DB Cleaner removes orphaned postmeta of deleted revisions' );

// =========================================================================
// TEST 8: GitHub Releases One-Click Auto-Updater (`WPST_GitHub_Updater`)
// =========================================================================
echo "\n=== 8. GitHub Releases Auto-Updater Tests ===\n";
$gh_updater = new WPST_GitHub_Updater();

$mock_release_payload = json_encode( array(
	'tag_name'     => 'v1.2.0',
	'name'         => 'WP Super Toolkit v1.2.0',
	'body'         => "- Added automated cache warmup\n- Bugfixes",
	'published_at' => '2026-01-01T10:00:00Z',
	'html_url'     => 'https://github.com/tod-zhang/wp-super-toolkit/releases/tag/v1.2.0',
	'zipball_url'  => 'https://api.github.com/repos/tod-zhang/wp-super-toolkit/zipball/v1.2.0',
	'assets'       => array(
		array(
			'name'                 => 'wp-super-toolkit.zip',
			'url'                  => 'https://api.github.com/repos/tod-zhang/wp-super-toolkit/releases/assets/999',
			'browser_download_url' => 'https://github.com/tod-zhang/wp-super-toolkit/releases/download/v1.2.0/wp-super-toolkit.zip',
		),
	),
) );

// 8a. Public mode (no token) -> selects browser_download_url and flags update 1.2.0 > 1.1.0.
update_option( 'wpst_general_settings', array( 'github_repo' => 'tod-zhang/wp-super-toolkit', 'github_token' => '' ) );
$gh_updater->clear_cache();
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => $mock_release_payload );

$tr = (object) array( 'response' => array(), 'no_update' => array() );
$tr = $gh_updater->check_for_updates( $tr );
wpst_assert( isset( $tr->response[ WPST_PLUGIN_BASENAME ] ) && '1.2.0' === $tr->response[ WPST_PLUGIN_BASENAME ]->new_version, 'check_for_updates() detects newer release v1.2.0 > 1.1.0' );
wpst_assert( str_contains( $tr->response[ WPST_PLUGIN_BASENAME ]->package, 'releases/download/v1.2.0/wp-super-toolkit.zip' ), 'Public repo mode uses direct browser_download_url' );

// 8b. Private mode (with token) -> selects API asset URL & resolves 302 pre-signed S3 Location cleanly.
update_option( 'wpst_general_settings', array( 'github_repo' => 'tod-zhang/wp-super-toolkit', 'github_token' => 'github_pat_test123' ) );
$tr_priv = $gh_updater->check_for_updates( (object) array( 'response' => array(), 'no_update' => array() ) );
wpst_assert( 'https://api.github.com/repos/tod-zhang/wp-super-toolkit/releases/assets/999' === $tr_priv->response[ WPST_PLUGIN_BASENAME ]->package, 'Private repo mode selects GitHub API asset endpoint' );

$wpst_mock_http_queue[] = array(
	'code'    => 302,
	'headers' => array( 'location' => 'https://objects.githubusercontent.com/signed-release-zip?sig=ok' ),
	'body'    => '',
);
$dl_path = $gh_updater->download_private_asset( false, 'https://api.github.com/repos/tod-zhang/wp-super-toolkit/releases/assets/999', null );
wpst_assert( is_string( $dl_path ) && str_starts_with( $dl_path, '/tmp/mock-downloaded-' ), 'download_private_asset() resolves 302 pre-signed S3 URL without forwarding Authorization header' );

// 8c. Native WordPress plugin info modal popup.
$modal = $gh_updater->plugin_info_modal( false, 'plugin_information', (object) array( 'slug' => 'wp-super-toolkit' ) );
wpst_assert( is_object( $modal ) && '1.2.0' === $modal->version && str_contains( (string) $modal->sections['changelog'], 'Added automated cache warmup' ), 'plugin_info_modal() populates changelog & metadata for WordPress details modal' );

// 8d. Up-to-date version populates no_update instead of response.
$gh_updater->clear_cache();
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => json_encode( array( 'tag_name' => 'v1.1.0', 'html_url' => 'https://github.com/tod-zhang/wp-super-toolkit/releases/tag/v1.1.0' ) ) );
$tr_same = $gh_updater->check_for_updates( (object) array( 'response' => array(), 'no_update' => array() ) );
wpst_assert( isset( $tr_same->no_update[ WPST_PLUGIN_BASENAME ] ) && ! isset( $tr_same->response[ WPST_PLUGIN_BASENAME ] ), 'Up-to-date v1.1.0 populates no_update and does not prompt update' );

// 8e. normalize_source_dir() fixes extracted GitHub zipball folder name.
$tmp_zipball_parent = $tmp_env . '/upgrader-tmp';
$tmp_zipball_src    = $tmp_zipball_parent . '/tod-zhang-wp-super-toolkit-abc123/';
@mkdir( $tmp_zipball_src, 0755, true );
$fixed_src = $gh_updater->normalize_source_dir( $tmp_zipball_src, $tmp_zipball_parent, null, array( 'plugin' => WPST_PLUGIN_BASENAME ) );
wpst_assert( str_ends_with( $fixed_src, '/wp-super-toolkit/' ) && is_dir( $fixed_src ), 'normalize_source_dir() renames extracted GitHub zipball folder to wp-super-toolkit/' );

// 8f. Auto-updates are switched on once by default, the switch round-trips, and an opt-out sticks.
delete_option( 'auto_update_plugins' );
delete_option( WPST_GitHub_Updater::DEFAULTED_FLAG );
$gh_auto = new WPST_GitHub_Updater();
$gh_auto->maybe_enable_auto_update_by_default();
wpst_assert( $gh_auto->is_auto_update_enabled() && in_array( WPST_PLUGIN_BASENAME, (array) get_option( 'auto_update_plugins' ), true ), 'Auto-updates are enabled by default via core auto_update_plugins' );
$gh_auto->set_auto_update( false );
$gh_auto->maybe_enable_auto_update_by_default();
wpst_assert( ! $gh_auto->is_auto_update_enabled(), 'Turning auto-updates off sticks (default applies only once)' );
update_option( 'auto_update_plugins', array( 'other/other.php' ) );
$gh_auto->set_auto_update( true );
wpst_assert( array( 'other/other.php', WPST_PLUGIN_BASENAME ) === get_option( 'auto_update_plugins' ), 'set_auto_update() keeps other plugins in the list' );

// 8g. Hourly check: skips when off, triggers the core auto-updater when a newer release exists.
$gh_auto->set_auto_update( false );
wpst_assert( false === $gh_auto->run_hourly_check(), 'Hourly check does nothing when auto-updates are off' );
$gh_auto->set_auto_update( true );
$GLOBALS['wpst_mock_auto_update_runs'] = 0;
$GLOBALS['wpst_mock_auto_update_all']  = 0;
if ( ! function_exists( 'wp_maybe_auto_update' ) ) {
	function wp_maybe_auto_update(): void { $GLOBALS['wpst_mock_auto_update_all']++; }
}
if ( ! class_exists( 'WP_Automatic_Updater' ) ) {
	class WP_Automatic_Updater {
		public function is_disabled() { return false; }
		public function should_update( $type, $item, $context ) { return (bool) $GLOBALS['gh_auto']->filter_auto_update( true, $item ); }
		public function update( $type, $item ) {
			$GLOBALS['wpst_mock_auto_update_runs']++;
			$GLOBALS['wpst_mock_auto_update_items'][] = $type . ':' . ( $item->plugin ?? '' );
			return true;
		}
	}
}
if ( ! function_exists( 'wp_update_plugins' ) ) {
	function wp_update_plugins(): void {
		$t = new stdClass();
		set_site_transient( 'update_plugins', $GLOBALS['gh_auto']->check_for_updates( $t ) );
	}
}
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => json_encode( array( 'tag_name' => 'v1.1.0', 'html_url' => 'https://github.com/x' ) ) );
wpst_assert( false === $gh_auto->run_hourly_check() && 0 === $GLOBALS['wpst_mock_auto_update_runs'], 'Hourly check does not run the updater when already up to date' );
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => $mock_release_payload );
$GLOBALS['gh_auto'] = $gh_auto;
$GLOBALS['wpst_mock_auto_update_items'] = array();
delete_option( WPST_GitHub_Updater::STATE_OPTION );
wpst_assert( true === $gh_auto->run_hourly_check() && 1 === $GLOBALS['wpst_mock_auto_update_runs'], 'Hourly check runs the core auto-updater when a newer release exists' );
wpst_assert( array( 'plugin:' . WPST_PLUGIN_BASENAME ) === $GLOBALS['wpst_mock_auto_update_items'] && 0 === $GLOBALS['wpst_mock_auto_update_all'], 'Hourly check updates only this plugin (not every pending core/plugin/theme auto-update)' );
delete_option( WPST_GitHub_Updater::STATE_OPTION );
$gh_auto->clear_cache();

// 8h. Safer automatic updates: settle time, attempt gap, failure back-off, interrupted attempts.
delete_option( WPST_GitHub_Updater::STATE_OPTION );
$wpst_offer = (object) array( 'plugin' => WPST_PLUGIN_BASENAME, 'new_version' => '1.2.0' );
wpst_assert( 'settling' === $gh_auto->auto_update_block_reason( '1.2.0', array( 'version' => '1.2.0', 'published_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 600 ) ) ), 'A release published 10 minutes ago is not auto-installed yet (waits for follow-up releases)' );
wpst_assert( '' === $gh_auto->auto_update_block_reason( '1.2.0', array( 'version' => '1.2.0', 'published_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 7200 ) ) ), 'A release published 2 hours ago may be auto-installed' );
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => str_replace( '2026-01-01T10:00:00Z', gmdate( 'Y-m-d\TH:i:s\Z', time() - 300 ), $mock_release_payload ) );
$GLOBALS['wpst_mock_auto_update_runs'] = 0;
wpst_assert( false === $gh_auto->run_hourly_check() && 0 === $GLOBALS['wpst_mock_auto_update_runs'], 'Hourly check skips a release that is only minutes old' );
$gh_auto->clear_cache();
wpst_assert( 'x' === $gh_auto->filter_auto_update( 'x', $wpst_offer ) && null === $gh_auto->filter_auto_update( null, $wpst_offer ), 'auto_update_plugin filter leaves non-true values (Plugins screen "forced" check) alone' );
wpst_assert( true === $gh_auto->filter_auto_update( true, (object) array( 'plugin' => 'other/other.php' ) ), 'auto_update_plugin filter ignores other plugins' );

$gh_auto->mark_attempt_started( true, array( 'plugin' => WPST_PLUGIN_BASENAME ) );
$wpst_state = $gh_auto->get_state();
wpst_assert( ! empty( $wpst_state['in_progress'] ) && 'in_progress' === $gh_auto->auto_update_block_reason( '1.2.0', array() ), 'An install in progress is recorded and blocks another automatic attempt' );
$gh_auto->record_install_result( new WP_Error( 'copy_failed_pclzip', 'Could not copy file.' ), array( 'plugin' => WPST_PLUGIN_BASENAME ) );
$wpst_state = $gh_auto->get_state();
wpst_assert( empty( $wpst_state['in_progress'] ) && 1 === (int) $wpst_state['failures'] && str_contains( (string) $wpst_state['last_error'], 'copy_failed_pclzip' ), 'A failed install is recorded with its error code' );
$gh_auto->record_automatic_results( array( 'plugin' => array( (object) array( 'item' => $wpst_offer, 'result' => new WP_Error( 'copy_failed_pclzip', 'Could not copy file.' ), 'messages' => array() ) ) ) );
wpst_assert( 1 === (int) $gh_auto->get_state()['failures'], 'The same failure reported again by the auto-updater is not counted twice' );
wpst_assert( 'backoff' === $gh_auto->auto_update_block_reason( '1.2.0', array() ) && false === $gh_auto->filter_auto_update( true, $wpst_offer ), 'After a failure, automatic updates back off' );
$wpst_state = $gh_auto->get_state();
wpst_assert( $gh_auto->next_retry_at( $wpst_state ) - (int) $wpst_state['failed_at'] === WPST_GitHub_Updater::FAILURE_BACKOFF[0], 'First failure backs off 6 hours' );
$wpst_state['failures'] = 5;
wpst_assert( $gh_auto->next_retry_at( $wpst_state ) - (int) $wpst_state['failed_at'] === WPST_GitHub_Updater::FAILURE_BACKOFF[2], 'Repeated failures back off at most 72 hours' );
$wpst_notice = $gh_auto->get_failure_notice_html();
wpst_assert( str_contains( $wpst_notice, '自动更新到 1.2.0 失败' ) && str_contains( $wpst_notice, 'copy_failed_pclzip' ), 'Admin notice shows the failed version and error' );
update_option( WPST_GitHub_Updater::STATE_OPTION, array_merge( $gh_auto->get_state(), array( 'failed_at' => time() - 7 * 3600, 'attempt_at' => time() - 7 * 3600 ) ) );
wpst_assert( '' === $gh_auto->auto_update_block_reason( '1.2.0', array() ), 'Automatic updates resume once the back-off has passed' );
update_option( WPST_GitHub_Updater::STATE_OPTION, array_merge( $gh_auto->get_state(), array( 'attempt_at' => time() - 600 ) ) );
wpst_assert( 'too_soon' === $gh_auto->auto_update_block_reason( '1.2.0', array() ), 'Two automatic attempts are at least 3 hours apart' );

delete_option( WPST_GitHub_Updater::STATE_OPTION );
update_option( WPST_GitHub_Updater::STATE_OPTION, array( 'in_progress' => true, 'attempt_at' => time() - 3600, 'attempt_version' => '1.2.0' ) );
$gh_auto2 = new WPST_GitHub_Updater();
$gh_auto2->reconcile_state();
$wpst_state = $gh_auto2->get_state();
wpst_assert( empty( $wpst_state['in_progress'] ) && 1 === (int) $wpst_state['failures'] && str_contains( (string) $wpst_state['last_error'], '中断' ), 'An attempt that never reported back is recorded as interrupted' );
update_option( WPST_GitHub_Updater::STATE_OPTION, array( 'failures' => 2, 'failed_at' => time(), 'failed_version' => '1.0.9', 'last_error' => 'x' ) );
$gh_auto2->reconcile_state();
wpst_assert( 0 === (int) $gh_auto2->get_state()['failures'] && '' === $gh_auto2->get_failure_notice_html(), 'Failures clear once the running version reaches the failed one' );
update_option( WPST_GitHub_Updater::STATE_OPTION, array( 'in_progress' => true, 'attempt_at' => time() - 60, 'attempt_version' => '1.1.0' ) );
$gh_auto2->reconcile_state();
wpst_assert( empty( $gh_auto2->get_state()['in_progress'] ) && (int) $gh_auto2->get_state()['success_at'] > 0, 'Loading the target version marks the attempt as successful' );
$gh_auto2->record_automatic_results( array( 'plugin' => array( (object) array( 'item' => $wpst_offer, 'result' => new WP_Error( 'plugin_update_fatal_error_rollback_successful', 'The update contained a fatal error. The previously installed version has been restored.' ), 'messages' => array() ) ) ) );
wpst_assert( 1 === (int) $gh_auto2->get_state()['failures'] && str_contains( (string) $gh_auto2->get_state()['last_error'], 'rollback' ), 'A core fatal-error rollback after install is recorded as a failure' );
delete_option( WPST_GitHub_Updater::STATE_OPTION );

echo "\n=== 9. Auto-Update Email Notification Switches ===\n";
require_once $plugin_root . '/includes/class-wpst-update-emails.php';
$upd_mail = new WPST_Update_Emails();
$ok_item   = (object) array( 'result' => true );
$fail_item = (object) array( 'result' => new WP_Error( 'update_failed', 'x' ) );

update_option( 'wpst_general_settings', array( 'github_repo' => 'tod-zhang/wp-super-toolkit' ) );
wpst_assert( false === $upd_mail->filter_core_email( true, 'success' ) && false === $upd_mail->filter_plugin_email( true, array( $ok_item ) ) && false === $upd_mail->filter_theme_email( true, array( $ok_item ) ), 'Unsaved switches default to on: success emails are disabled' );
wpst_assert( true === $upd_mail->filter_core_email( true, 'fail' ) && true === $upd_mail->filter_plugin_email( true, array( $fail_item ) ), 'Unsaved switches default to on: failure emails are still sent' );

update_option( 'wpst_general_settings', array( 'disable_core_update_email' => false, 'disable_plugin_update_email' => false, 'disable_theme_update_email' => false ) );
wpst_assert( true === $upd_mail->filter_core_email( true, 'success' ) && true === $upd_mail->filter_plugin_email( true, array( $ok_item ) ) && true === $upd_mail->filter_theme_email( true, array( $ok_item ) ), 'Explicitly saved off switches keep every auto-update email' );

update_option( 'wpst_general_settings', array( 'disable_core_update_email' => true, 'disable_plugin_update_email' => true, 'disable_theme_update_email' => true ) );
wpst_assert( false === $upd_mail->filter_core_email( true, 'success' ) && false === $upd_mail->filter_core_email( true, 'manual' ), 'Core success/manual emails disabled' );
wpst_assert( true === $upd_mail->filter_core_email( true, 'fail' ) && true === $upd_mail->filter_core_email( true, 'critical' ), 'Core failure emails still sent (on_failure defaults to true for old installs)' );
wpst_assert( false === $upd_mail->filter_plugin_email( true, array( $ok_item ) ) && true === $upd_mail->filter_plugin_email( true, array( $ok_item, $fail_item ) ), 'Plugin email suppressed on success, kept when any update failed' );
wpst_assert( false === $upd_mail->filter_theme_email( true, array( $ok_item ) ) && true === $upd_mail->filter_theme_email( true, array( $fail_item ) ), 'Theme email suppressed on success, kept on failure' );

update_option( 'wpst_general_settings', array( 'disable_core_update_email' => true, 'disable_plugin_update_email' => true, 'disable_theme_update_email' => false, 'update_email_on_failure' => false ) );
wpst_assert( false === $upd_mail->filter_core_email( true, 'critical' ) && false === $upd_mail->filter_plugin_email( true, array( $fail_item ) ), 'With on_failure off, failure emails are suppressed too' );
wpst_assert( true === $upd_mail->filter_theme_email( true, array( $ok_item ) ) && false === $upd_mail->filter_theme_email( false, array( $fail_item ) ), 'Non-disabled type passes the original value through' );

// =========================================================================
// TEST 9: Basic Security Module (`WPST_Security`)
// =========================================================================
echo "\n=== 9. Basic Security Module Tests ===\n";
require_once WPST_PLUGIN_DIR . 'includes/modules/security/class-wpst-security.php';

$wpst_mock_usermeta = array();
$wpst_mock_mails    = array();
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( int $user_id, string $key, bool $single = false ) {
		global $wpst_mock_usermeta;
		return $wpst_mock_usermeta[ $user_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( int $user_id, string $key, $value ): bool {
		global $wpst_mock_usermeta;
		$wpst_mock_usermeta[ $user_id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( string $to, string $subject, string $body ): bool {
		global $wpst_mock_mails;
		$wpst_mock_mails[] = array( 'to' => $to, 'subject' => $subject, 'body' => $body );
		return true;
	}
}
class WPST_Test_User {
	public int $ID = 7;
	public string $user_email = 'admin@example.com';
	public bool $admin = true;
	public function has_cap( string $cap ): bool { return $this->admin; }
}

$sec_def = WPST_Security::defaults();
wpst_assert(
	true === $sec_def['hide_wp_version'] && true === $sec_def['generic_login_errors'] && true === $sec_def['header_nosniff'] && true === $sec_def['header_referrer_policy'],
	'Zero-risk hardening (version hiding, generic errors, nosniff, referrer policy) is on by default'
);
wpst_assert(
	false === $sec_def['login_limit'] && false === $sec_def['block_user_enum'] && false === $sec_def['disable_xmlrpc'] && false === $sec_def['header_frame_options'] && false === $sec_def['hsts'] && false === $sec_def['login_notify'],
	'Options that can affect users (login limit, user enum, XML-RPC, frame options, HSTS, login emails) are off by default'
);
wpst_assert( 10 === $sec_def['login_limit_attempts'] && 30 === $sec_def['login_limit_window'] && 30 === $sec_def['login_lockout_minutes'], 'Login limit defaults: 10 failures within 30 minutes locks for 30 minutes' );
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-loader.php';
$mods = ( new WPST_Loader() )->get_module_switches();
wpst_assert( ! empty( $mods['security'] ), 'Security module switch defaults to on (its risky options stay off)' );

$sec = new WPST_Security();
update_option( WPST_Security::OPTION, array( 'login_limit' => true ) );
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$t0 = 1_800_000_000;
$locked_at = 0;
for ( $i = 1; $i <= 10; $i++ ) {
	if ( $sec->register_failure( '198.51.100.7', $t0 + $i * 60 ) ) {
		$locked_at = $i;
	}
}
wpst_assert( 10 === $locked_at, '10th failed login within 30 minutes locks the IP' );
wpst_assert( $sec->lockout_remaining( '198.51.100.7', $t0 + 600 ) > 29 * 60, 'Lockout lasts 30 minutes' );
wpst_assert( 0 === $sec->lockout_remaining( '198.51.100.7', $t0 + 600 + 31 * 60 ), 'Lockout expires after 30 minutes' );

delete_option( WPST_Security::LOG_OPTION );
$spread_locked = false;
for ( $i = 0; $i < 10; $i++ ) {
	// One failure every 4 minutes: at most 8 fall inside any 30-minute window.
	$spread_locked = $sec->register_failure( '198.51.100.8', $t0 + $i * 240 ) || $spread_locked;
}
wpst_assert( false === $spread_locked, 'Failures spread beyond the 30-minute window do not lock the IP' );

update_option( WPST_Security::OPTION, array( 'login_limit' => true, 'login_limit_whitelist' => "203.0.113.0/24\n2001:db8::/32" ) );
$wl_locked = false;
for ( $i = 0; $i < 15; $i++ ) {
	$wl_locked = $sec->register_failure( '203.0.113.50', $t0 + $i ) || $wl_locked;
}
wpst_assert( false === $wl_locked, 'Whitelisted CIDR range is never locked' );
wpst_assert( WPST_Security::ip_in_list( '2001:db8:1::5', "2001:db8::/32" ) && ! WPST_Security::ip_in_list( '2001:db9::1', "2001:db8::/32" ) && WPST_Security::ip_in_list( '10.0.0.1', '10.0.0.1' ) && ! WPST_Security::ip_in_list( '10.0.0.2', '10.0.0.0/31,bogus' ) && WPST_Security::ip_in_list( '10.0.0.1', '10.0.0.0/31' ), 'IPv4/IPv6 whitelist matching (exact + CIDR)' );

delete_option( WPST_Security::LOG_OPTION );
for ( $i = 0; $i < 10; $i++ ) {
	$sec->register_failure( '198.51.100.7' );
}
$blocked = $sec->filter_block_locked_ip( null );
wpst_assert( is_wp_error( $blocked ) && 'wpst_too_many_attempts' === $blocked->get_error_code(), 'Locked IP is refused at login (even before the password is checked)' );
wpst_assert( 1 === count( $sec->get_lockouts() ) && 1 === $sec->unlock_all() && 0 === count( $sec->get_lockouts() ), '"Unlock all" clears every locked IP' );
wpst_assert( ! is_wp_error( $sec->filter_block_locked_ip( null ) ), 'IP can log in again after unlock' );

update_option( WPST_Security::OPTION, array( 'ip_source' => 'cf' ) );
$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.44';
wpst_assert( '198.51.100.7' === $sec->get_client_ip(), 'Cloudflare IP source ignores CF-Connecting-IP on a request that did not come from Cloudflare (spoofed header)' );
$_SERVER['REMOTE_ADDR'] = '162.158.10.20';
wpst_assert( '192.0.2.44' === $sec->get_client_ip(), 'Cloudflare IP source reads CF-Connecting-IP' );
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
update_option( WPST_Security::OPTION, array( 'ip_source' => 'xff' ) );
$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6';
wpst_assert( '198.51.100.7' === $sec->get_client_ip(), 'X-Forwarded-For sent straight to the origin (no proxy) is ignored' );
$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 203.0.113.9';
wpst_assert( '203.0.113.9' === $sec->get_client_ip(), 'X-Forwarded-For behind a local proxy uses the address the proxy appended, not the forged left end' );
$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 203.0.113.9, 162.158.10.20';
wpst_assert( '203.0.113.9' === $sec->get_client_ip(), 'X-Forwarded-For skips Cloudflare hops' );
unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
update_option( WPST_Security::OPTION, array() );
wpst_assert( '198.51.100.7' === $sec->get_client_ip(), 'Default IP source ignores spoofable proxy headers' );
unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );

$generic = $sec->filter_generic_login_error( new WP_Error( 'invalid_username', 'Unknown username.' ) );
wpst_assert( 'wpst_invalid_credentials' === $generic->get_error_code() && str_contains( $generic->get_error_message(), '用户名或密码不正确' ), 'Unknown-username error replaced with a generic message' );
wpst_assert( 'wpst_invalid_credentials' === $sec->filter_generic_login_error( new WP_Error( 'incorrect_password', 'x' ) )->get_error_code(), 'Wrong-password error replaced with the same generic message' );
wpst_assert( 'empty_password' === $sec->filter_generic_login_error( new WP_Error( 'empty_password', 'x' ) )->get_error_code(), 'Non-revealing errors (empty password) are left alone' );

$GLOBALS['wp_version'] = '6.7.1';
wpst_assert( 'https://example.com/wp-includes/css/a.css' === $sec->strip_core_version_arg( 'https://example.com/wp-includes/css/a.css?ver=6.7.1' ), 'Core version stripped from asset URLs' );
wpst_assert( 'https://example.com/p/a.js?ver=2.3.0' === $sec->strip_core_version_arg( 'https://example.com/p/a.js?ver=2.3.0' ), 'Plugin/theme asset versions kept for cache busting' );

wpst_assert( $sec->is_author_probe( array( 'author' => '1' ), false ) && ! $sec->is_author_probe( array( 'author' => '1' ), true ) && ! $sec->is_author_probe( array( 's' => 'x' ), false ), '?author=N probes are detected for visitors only' );
wpst_assert( $sec->is_users_route( '/wp/v2/users' ) && $sec->is_users_route( '/wp/v2/users/1' ) && ! $sec->is_users_route( '/wp/v2/posts' ) && ! $sec->is_users_route( '/wp/v2/users-extra' ), 'REST users route matcher' );
wpst_assert( false === $sec->remove_users_sitemap( 'p', 'users' ) && 'p' === $sec->remove_users_sitemap( 'p', 'posts' ), 'Users sitemap provider removed, others kept' );

$hm = $sec->get_header_map( true );
wpst_assert( array( 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin' ) === $hm, 'Default headers: nosniff + Referrer-Policy only (no X-Frame-Options, no HSTS)' );
update_option( WPST_Security::OPTION, array( 'header_frame_options' => true, 'hsts' => true, 'hsts_max_age_days' => 1 ) );
$hm_http  = $sec->get_header_map( false );
$hm_https = $sec->get_header_map( true );
wpst_assert( 'SAMEORIGIN' === $hm_http['X-Frame-Options'] && ! isset( $hm_http['Strict-Transport-Security'] ) && 'max-age=86400' === $hm_https['Strict-Transport-Security'], 'X-Frame-Options when enabled; HSTS only on HTTPS' );
$cached = $sec->filter_cached_page_headers( array() );
wpst_assert( isset( $cached['always']['X-Frame-Options'] ) && isset( $cached['https']['Strict-Transport-Security'] ) && ! isset( $cached['always']['Strict-Transport-Security'] ), 'Static cache hits get the same headers (HSTS in the HTTPS-only set)' );
$dropin_tpl = (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/templates/advanced-cache.tpl.php' );
wpst_assert( str_contains( $dropin_tpl, "extra_headers" ) && str_contains( $dropin_tpl, 'WPST_DROPIN_VERSION ' . WPST_Page_Cache::DROPIN_VERSION ), 'Drop-in sends configured security headers and its version was bumped for auto-upgrade' );
update_option( WPST_Security::OPTION, array() );

$admin_user = new WPST_Test_User();
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
wpst_assert( false === $sec->maybe_notify_new_ip( 'boss', $admin_user ) && 0 === count( $wpst_mock_mails ), 'First admin login after enabling only records the IP (no email)' );
wpst_assert( false === $sec->maybe_notify_new_ip( 'boss', $admin_user ), 'Login from a known IP sends no email' );
$_SERVER['REMOTE_ADDR'] = '198.51.100.21';
wpst_assert( true === $sec->maybe_notify_new_ip( 'boss', $admin_user ) && 1 === count( $wpst_mock_mails ) && 'admin@example.com' === $wpst_mock_mails[0]['to'] && str_contains( $wpst_mock_mails[0]['body'], '198.51.100.21' ), 'Admin login from a new IP emails that admin' );
$admin_user->admin = false;
$_SERVER['REMOTE_ADDR'] = '198.51.100.22';
wpst_assert( false === $sec->maybe_notify_new_ip( 'editor', $admin_user ), 'Non-admin logins never trigger emails' );
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// =========================================================================
// 7. Build Installable Plugin ZIP (`dist/wp-super-toolkit.zip`)
// =========================================================================
echo "\n=== 9. Anti-spam Module Tests ===\n";
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $name ) { global $wpst_mock_transients; return $wpst_mock_transients[ $name ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $name, $value, int $exp = 0 ): bool { global $wpst_mock_transients; $wpst_mock_transients[ $name ] = $value; return true; }
}
require_once $plugin_root . '/includes/modules/antispam/class-wpst-antispam.php';
delete_option( 'wpst_antispam_settings' );
$as  = new WPST_Antispam();
$cd  = array( 'comment_author' => '张三', 'comment_author_email' => 'a@b.cn', 'comment_author_url' => '', 'comment_content' => '写得很好，谢谢分享！', 'comment_type' => 'comment', 'user_id' => 0 );
$def = WPST_Antispam::defaults();

// Defaults: only checks that can never block a real visitor are on.
$risky_off = true;
foreach ( array( 'min_time', 'js_token', 'max_links', 'blocklist', 'block_chinese', 'rate_limit', 'protect_login', 'protect_forms' ) as $k ) {
	$risky_off = $risky_off && false === $def[ $k ];
}
wpst_assert( $risky_off && true === $def['honeypot'] && true === $def['disable_pingbacks'] && 'spam' === $def['spam_action'], 'Defaults: honeypot + pingback off ON, every rule that may affect real visitors OFF, spam queue action' );

wpst_assert( '' === $as->evaluate( $cd, array(), '1.2.3.4' )['verdict'], 'Normal comment with no extra fields passes (theme without our hooks is never blocked)' );
wpst_assert( '' === $as->evaluate( $cd, array( WPST_Antispam::HP_FIELD => '' ), '1.2.3.4' )['verdict'], 'Empty honeypot passes' );
$r = $as->evaluate( $cd, array( WPST_Antispam::HP_FIELD => 'http://spam.example' ), '1.2.3.4' );
wpst_assert( 'spam' === $r['verdict'] && 'honeypot' === $r['reason'], 'Filled honeypot -> spam' );
wpst_assert( '' === $as->evaluate( array_merge( $cd, array( 'user_id' => 5 ) ), array( WPST_Antispam::HP_FIELD => 'x' ), '1.2.3.4' )['verdict'], 'Logged-in users are never checked' );
wpst_assert( 'reject' === $as->evaluate( array_merge( $cd, array( 'comment_type' => 'pingback' ) ), array(), '1.2.3.4' )['verdict'], 'Pingback rejected when pingbacks disabled' );
wpst_assert( '' === $as->evaluate( array_merge( $cd, array( 'comment_content' => 'Nice post http://a.com http://b.com http://c.com http://d.com' ) ), array(), '1.2.3.4' )['verdict'], 'Opt-in rules (links, language) inactive by default' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'spam_action' => 'discard' ) ) );
wpst_assert( 'reject' === $as->evaluate( $cd, array( WPST_Antispam::HP_FIELD => 'x' ), '1.2.3.4' )['verdict'], 'Discard action -> reject' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'min_time' => true, 'min_time_seconds' => 3 ) ) );
ob_start();
$as->render_comment_fields();
$html = (string) ob_get_clean();
preg_match( '/name="wpst_hp_ts" value="([^"]+)"/', $html, $m );
$sig_val = $m[1] ?? '';
wpst_assert( '' !== $sig_val && false !== strpos( $html, WPST_Antispam::HP_FIELD ), 'Comment form renders honeypot + signed timestamp' );
wpst_assert( 'too_fast' === $as->evaluate( $cd, array( WPST_Antispam::TIME_FIELD => $sig_val ), '1.2.3.4' )['reason'], 'Instant submit -> too_fast' );
$old = (string) ( time() - 30 );
wpst_assert( 'time_forged' === $as->evaluate( $cd, array( WPST_Antispam::TIME_FIELD => $old . '.deadbeef' ), '1.2.3.4' )['reason'], 'Tampered timestamp -> time_forged' );
$ref = new ReflectionMethod( $as, 'sign' );
$ref->setAccessible( true );
wpst_assert( '' === $as->evaluate( $cd, array( WPST_Antispam::TIME_FIELD => $old . '.' . $ref->invoke( $as, $old ) ), '1.2.3.4' )['verdict'], 'Submit after 30s (or from cached page) passes' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'js_token' => true ) ) );
wpst_assert( 'no_js' === $as->evaluate( $cd, array(), '1.2.3.4' )['reason'], 'JS token missing -> no_js' );
wpst_assert( '' === $as->evaluate( $cd, array( WPST_Antispam::JS_FIELD => strrev( $as->js_token() ) ), '1.2.3.4' )['verdict'], 'Correct JS token passes' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'max_links' => true, 'max_links_count' => 2 ) ) );
$links = array_merge( $cd, array( 'comment_content' => 'http://a.com https://b.com www.c.com' ) );
wpst_assert( 'hold' === $as->evaluate( $links, array(), '1.2.3.4' )['verdict'], '3 links over limit 2 -> held for moderation' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'blocklist' => true, 'blocklist_terms' => "casino\n9.9.9.9" ) ) );
wpst_assert( 'blocklist' === $as->evaluate( array_merge( $cd, array( 'comment_content' => 'Best CASINO bonus' ) ), array(), '1.2.3.4' )['reason'], 'Blocklist keyword (case-insensitive) -> spam' );
wpst_assert( 'blocklist' === $as->evaluate( $cd, array(), '9.9.9.9' )['reason'], 'Blocklist IP -> spam' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'block_chinese' => true ) ) );
$en = array_merge( $cd, array( 'comment_author' => 'John', 'comment_content' => 'Great article' ) );
wpst_assert( '' === $as->evaluate( $en, array(), '1.2.3.4' )['verdict'], 'block_chinese lets English comments through' );
wpst_assert( 'chinese' === $as->evaluate( $cd, array(), '1.2.3.4' )['reason'], 'block_chinese blocks Chinese content' );
wpst_assert( 'chinese' === $as->evaluate( array_merge( $en, array( 'comment_author' => '张三' ) ), array(), '1.2.3.4' )['reason'], 'block_chinese blocks Chinese author name' );
wpst_assert( '' === $as->evaluate( array_merge( $en, array( 'comment_content' => 'Привет' ) ), array(), '1.2.3.4' )['verdict'], 'Cyrillic is no longer blocked' );

// Saved settings of the removed rules are purged and ignored.
update_option( 'wpst_antispam_settings', array_merge( $def, array( 'require_cjk' => true, 'block_cyrillic' => true ) ) );
wpst_assert( '' === $as->evaluate( $en, array(), '1.2.3.4' )['verdict'], 'Legacy require_cjk / block_cyrillic no longer block anything' );
$saved = get_option( 'wpst_antispam_settings' );
wpst_assert( ! isset( $saved['require_cjk'] ) && ! isset( $saved['block_cyrillic'] ), 'Legacy language keys removed from the saved option' );

update_option( 'wpst_antispam_settings', array_merge( $def, array( 'rate_limit' => true, 'rate_limit_seconds' => 60 ) ) );
$_SERVER['REMOTE_ADDR'] = '5.6.7.8';
wpst_assert( '' === $as->evaluate( $cd, array(), '5.6.7.8' )['verdict'], 'First comment from IP passes rate limit' );
$as->after_comment_post( 1, 1, array() );
wpst_assert( 'rate' === $as->evaluate( $cd, array(), '5.6.7.8' )['verdict'], 'Second comment within window -> rate limited' );
wpst_assert( '' === $as->evaluate( $cd, array(), '5.6.7.9' )['verdict'], 'Other IP unaffected' );

// Round 2: comment rate limiting follows the Security "visitor IP source" setting.
$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.88';
wpst_assert( '5.6.7.8' === $as->get_client_ip(), 'Anti-spam client IP defaults to REMOTE_ADDR' );
wpst_assert( WPST_Security::cloudflare_source_mismatch( 'remote_addr' ) && ! WPST_Security::cloudflare_source_mismatch( 'cf' ), 'Settings warning: CF-Connecting-IP present while IP source is REMOTE_ADDR' );
update_option( WPST_Security::OPTION, array( 'ip_source' => 'cf' ) );
$_SERVER['REMOTE_ADDR'] = '172.64.1.1';
wpst_assert( '192.0.2.88' === $as->get_client_ip(), 'Anti-spam client IP uses CF-Connecting-IP when the IP source is Cloudflare' );
$_SERVER['REMOTE_ADDR'] = '5.6.7.8';
update_option( WPST_Security::OPTION, array() );
unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
wpst_assert( ! WPST_Security::cloudflare_source_mismatch( 'remote_addr' ), 'No Cloudflare warning without CF-Connecting-IP' );

delete_option( 'wpst_antispam_stats' );
$as->record_block();
$as->record_block();
$st = $as->get_stats();
wpst_assert( 2 === $st['total'] && 2 === $st['today'], 'Block stats counted' );
update_option( 'wpst_antispam_stats', array( 'total' => 5, 'today' => 3, 'date' => '2000-01-01' ) );
$st = $as->get_stats();
wpst_assert( 5 === $st['total'] && 0 === $st['today'], 'Today counter rolls over on new day' );
delete_option( 'wpst_antispam_settings' );

echo "\n=== 10. SiteGround Dynamic Cache Flush ===\n";
// Records actions so the test can check SiteGround is flushed before `wpst_cache_purged_*` fire.
$GLOBALS['wpst_sg_log'] = array();
if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook, ...$args ): void {
		$GLOBALS['wpst_sg_log'][] = array( 'action', $hook );
	}
}
$sg_sock = $tmp_env . '/site-tools.sock';
$sg_replies = array();
$sg_transport = static function ( string $socket, string $payload ) use ( &$sg_replies ) {
	$GLOBALS['wpst_sg_log'][] = array( 'sg', $payload );
	return array_shift( $sg_replies ) ?? '{"result":{"status":"ok"}}' . "\n";
};
$sg_sent = static function (): array {
	$out = array();
	foreach ( $GLOBALS['wpst_sg_log'] as $entry ) {
		if ( 'sg' === $entry[0] ) {
			$out[] = json_decode( $entry[1], true )['params']['path'] ?? null;
		}
	}
	return $out;
};
$sg_new = static function () use ( $sg_sock, $sg_transport ): array {
	$GLOBALS['wpst_sg_log'] = array();
	$sg = new WPST_SiteGround_Cache( $sg_sock, $sg_transport );
	$pc = new WPST_Page_Cache( WP_CONTENT_DIR . '/cache/wpst-cache' );
	$pc->set_siteground( $sg );
	return array( $sg, $pc );
};
delete_option( WPST_SiteGround_Cache::STATUS_OPTION );

// No socket: nothing is detected, queued or sent.
@unlink( $sg_sock );
[ $sg, $pc ] = $sg_new();
$pc->purge_all( true );
$pc->purge_url( 'https://example.com/hello/' );
$pc->flush_upstream();
wpst_assert( ! $sg->is_detected() && ! $sg->is_enabled() && array() === $sg_sent() && null === $sg->get_last_flush(), 'No Site Tools socket: SiteGround is not detected and no socket call is made' );
wpst_assert( false === ( new WPST_SiteGround_Cache() )->is_detected(), 'Default socket path /chroot/tmp/site-tools.sock is not detected outside SiteGround' );

touch( $sg_sock );
[ $sg, $pc ] = $sg_new();
wpst_assert( $sg->is_detected() && $sg->is_enabled(), 'Socket present: SiteGround detected and on by default (no saved setting)' );

// JSON shape.
$sg_line = $sg->build_request( '/hello/' );
$sg_json = json_decode( $sg_line, true );
wpst_assert( str_ends_with( $sg_line, "\n" ) && 1 === substr_count( $sg_line, "\n" ), 'Request is one JSON line ending in \\n' );
wpst_assert( 'domain-all' === $sg_json['api'] && 'update' === $sg_json['cmd'] && array( 'json' => 1 ) === $sg_json['settings'], 'Request uses api=domain-all, cmd=update, settings.json=1' );
wpst_assert( array( 'flush_cache', 'id', 'path' ) === array_keys( $sg_json['params'] ) && '1' === $sg_json['params']['flush_cache'] && 'example.com' === $sg_json['params']['id'] && '/hello/' === $sg_json['params']['path'], 'params holds flush_cache="1", id=home host, path' );
wpst_assert( $sg_line === json_encode( $sg_json, JSON_FORCE_OBJECT ) . "\n" && str_contains( $sg_line, '"settings":{"json":1}' ), 'Request is encoded with JSON_FORCE_OBJECT' );

// Path building.
wpst_assert( '/' === $sg->build_path( 'https://example.com/' ) && '/' === $sg->build_path( 'https://example.com' ), 'Home URL gives "/"' );
wpst_assert( '/slug/' === $sg->build_path( 'https://example.com/slug/' ) && '/slug/' === $sg->build_path( '/slug/' ), 'Exact URL gives its path' );
wpst_assert( '/category/news/(.*)' === $sg->build_path( 'https://example.com/category/news/', true ), 'Tree gives path(.*)' );
wpst_assert( '/(.*)' === $sg->build_path( 'https://example.com/', true ), 'Tree at site root gives /(.*)' );
wpst_assert( '/' === $sg->build_path( 'https://example.com/?s=x' ) && '/slug/' === $sg->build_path( 'https://www.example.com/slug/?a=1' ), 'Query string is dropped; home with a query is not a whole-site flush; www. host accepted' );
wpst_assert( null === $sg->build_path( 'https://evil.test/x/' ) && '/c\\+\\+/' === $sg->build_path( '/c++/' ), 'Other hosts are skipped; regex metacharacters are escaped' );

// Purge all: one /(.*) call, before wpst_cache_purged_all.
$pc->purge_url( 'https://example.com/hello/' );
$pc->purge_all( true );
$pc->purge_url( 'https://example.com/after/' );
$pc->flush_upstream();
$sg_log = $GLOBALS['wpst_sg_log'];
wpst_assert( array( '/(.*)' ) === $sg_sent(), 'Purge all sends exactly one /(.*) call, swallowing queued URLs and later purges in the same request' );
$sg_order = static function ( array $log, string $hook ): bool {
	$first_action = array_search( array( 'action', $hook ), $log, true );
	$last_sg      = max( array_keys( array_filter( $log, static fn( $e ) => 'sg' === $e[0] ) ) ?: array( PHP_INT_MAX ) );
	return false !== $first_action && $last_sg < $first_action;
};
wpst_assert( $sg_order( $sg_log, 'wpst_cache_purged_all' ), 'SiteGround is flushed before wpst_cache_purged_all fires' );
$sg_last = $sg->get_last_flush();
wpst_assert( is_array( $sg_last ) && true === $sg_last['ok'] && array( '/(.*)' ) === $sg_last['paths'] && $sg_last['time'] > 0, 'Last flush status records time, paths and OK' );

// Post save: post URL, home and tree paths, one call each, before wpst_cache_purged_urls.
[ $sg, $pc ] = $sg_new();
$wpst_mock_posts[ 9901 ] = (object) array( 'ID' => 9901, 'post_name' => 'sg-post', 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => 0 );
$pc->on_save_post_purge( 9901 );
$pc->on_save_post_purge( 9901 );
$sg_log = $GLOBALS['wpst_sg_log'];
$sg_paths = $sg_sent();
sort( $sg_paths );
wpst_assert( array( '/', '/page/(.*)', '/sg-post/' ) === $sg_paths, 'Saved post flushes "/", "/sg-post/" and "/page/(.*)" once each, even when save_post fires twice' );
wpst_assert( $sg_order( $sg_log, 'wpst_cache_purged_urls' ), 'All SiteGround calls are sent before wpst_cache_purged_urls fires' );
unset( $wpst_mock_posts[ 9901 ] );

// REST URL purge.
[ $sg, $pc ] = $sg_new();
$sg_rest = $pc->rest_purge( new WP_REST_Request( 'POST', array(), array( 'urls' => array( 'https://example.com/a/', 'https://example.com/a/', 'https://evil.test/x/' ) ) ) )->get_data();
wpst_assert( array( '/a/' ) === $sg_sent() && true === $sg_rest['siteground']['flush']['ok'] && true === $sg_rest['siteground']['detected'], 'REST URL purge flushes each path once and reports the SiteGround result' );
[ $sg, $pc ] = $sg_new();
$sg_rest = $pc->rest_purge( new WP_REST_Request( 'POST' ) )->get_data();
wpst_assert( array( '/(.*)' ) === $sg_sent() && array( '/(.*)' ) === $sg_rest['siteground']['flush']['paths'], 'REST purge all flushes /(.*)' );

// Tree + exact on the same path collapse to the tree.
[ $sg, $pc ] = $sg_new();
$sg->queue_url( 'https://example.com/news/' );
$sg->queue_tree( 'https://example.com/news/' );
wpst_assert( array( '/news/(.*)' ) === $sg->get_pending(), 'Exact path is dropped when its tree is also queued' );
$sg->flush();
wpst_assert( null === $sg->flush() && 1 === count( $sg_sent() ), 'Nothing more is sent once the queue is empty' );

// err_code reply.
[ $sg, $pc ] = $sg_new();
$sg_replies = array( '{"err_code":"permission_denied","message":"Not allowed"}' . "\n" );
$pc->purge_url( 'https://example.com/x/' );
$pc->flush_upstream();
$sg_last = $sg->get_last_flush();
wpst_assert( false === $sg_last['ok'] && 'err_code permission_denied: Not allowed' === ( $sg_last['errors']['/x/'] ?? '' ), 'err_code reply is recorded as a failure with its message' );
wpst_assert( true === WPST_SiteGround_Cache::parse_reply( '{"result":"ok"}' ) && is_string( WPST_SiteGround_Cache::parse_reply( '' ) ) && is_string( WPST_SiteGround_Cache::parse_reply( 'garbage' ) ), 'Empty or non-JSON replies are failures; a JSON reply without err_code is OK' );

// Setting off.
update_option( 'wpst_performance_settings', array_merge( (array) get_option( 'wpst_performance_settings', array() ), array( 'siteground_flush' => false ) ) );
[ $sg, $pc ] = $sg_new();
$pc->purge_all( true );
wpst_assert( ! $sg->is_enabled() && $sg->is_detected() && array() === $sg_sent(), 'Turning the setting off stops SiteGround flushes' );
$sg_perf = (array) get_option( 'wpst_performance_settings', array() );
unset( $sg_perf['siteground_flush'] );
update_option( 'wpst_performance_settings', $sg_perf );

// Real Unix socket round trip (forked fake Site Tools server).
@unlink( $sg_sock );
if ( function_exists( 'pcntl_fork' ) && function_exists( 'stream_socket_server' ) ) {
	$sg_server = @stream_socket_server( 'unix://' . $sg_sock, $sg_errno, $sg_errstr );
	if ( false !== $sg_server ) {
		$sg_pid = pcntl_fork();
		if ( 0 === $sg_pid ) {
			$conn = @stream_socket_accept( $sg_server, 5 );
			if ( $conn ) {
				$line = (string) fgets( $conn, 32 * 1024 );
				$req  = json_decode( $line, true );
				fwrite( $conn, ( '/(.*)' === ( $req['params']['path'] ?? '' ) ? '{"result":{"status":"ok"}}' : '{"err_code":"bad","message":"' . addslashes( trim( $line ) ) . '"}' ) . "\n" );
				fclose( $conn );
			}
			exit( 0 );
		}
		$sg_real = new WPST_SiteGround_Cache( $sg_sock );
		$sg_real->queue_all();
		$sg_res = $sg_real->flush();
		pcntl_waitpid( $sg_pid, $sg_status );
		fclose( $sg_server );
		wpst_assert( is_array( $sg_res ) && true === $sg_res['ok'], 'Real Unix socket: one JSON line sent and the reply line read back' . ( is_array( $sg_res ) && ! $sg_res['ok'] ? ' -> ' . implode( ' ', $sg_res['errors'] ) : '' ) );
	}
}
@unlink( $sg_sock );
delete_option( WPST_SiteGround_Cache::STATUS_OPTION );

echo "\n=== 11. Cloudflare Cache Purge ===\n";
$cf_replies = array();
$cf_transport = static function ( string $method, string $url, array $args ) use ( &$cf_replies ) {
	$GLOBALS['wpst_sg_log'][] = array( 'cf', $method, $url, isset( $args['body'] ) ? json_decode( $args['body'], true ) : null, $args['headers']['Authorization'] ?? '' );
	return array_shift( $cf_replies ) ?? array( 'code' => 200, 'body' => '{"success":true,"errors":[],"result":{"id":"x"}}' );
};
$cf_calls = static function (): array {
	return array_values( array_filter( $GLOBALS['wpst_sg_log'], static fn( $e ) => 'cf' === $e[0] ) );
};
$cf_new = static function () use ( $cf_transport ): array {
	$GLOBALS['wpst_sg_log'] = array();
	$cf = new WPST_Cloudflare_Cache( $cf_transport );
	$pc = new WPST_Page_Cache( WP_CONTENT_DIR . '/cache/wpst-cache' );
	$pc->set_siteground( new WPST_SiteGround_Cache( '' ) );
	$pc->set_cloudflare( $cf );
	return array( $cf, $pc );
};
$cf_token = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-ab';
delete_option( WPST_Cloudflare_Cache::OPTION );
delete_option( WPST_Cloudflare_Cache::STATUS_OPTION );

// Token template link.
$cf_link = WPST_Cloudflare_Cache::token_template_url();
parse_str( (string) parse_url( $cf_link, PHP_URL_QUERY ), $cf_q );
wpst_assert( str_starts_with( $cf_link, 'https://dash.cloudflare.com/profile/api-tokens?' ) && array( array( 'key' => 'cache', 'type' => 'purge' ), array( 'key' => 'zone', 'type' => 'read' ) ) === json_decode( $cf_q['permissionGroupKeys'], true ) && '*' === $cf_q['accountId'] && 'all' === $cf_q['zoneId'] && str_contains( $cf_q['name'], 'example.com' ), 'Token link pre-fills Cache Purge + Zone Read, all zones, named after the site' );
wpst_assert( array( 'blog.example.co.uk', 'example.co.uk', 'co.uk' ) === WPST_Cloudflare_Cache::zone_candidates( 'www.blog.example.co.uk' ) && array( 'example.com' ) === WPST_Cloudflare_Cache::zone_candidates( 'example.com' ), 'Zone names are tried from the host up to the registrable domain' );

// Not connected: nothing queued or sent.
[ $cf, $pc ] = $cf_new();
$pc->purge_all( true );
$pc->purge_url( 'https://example.com/x/' );
$pc->flush_upstream();
wpst_assert( ! $cf->is_connected() && ! $cf->is_enabled() && array() === $cf_calls() && false === wpst_cloudflare_is_active(), 'Not connected: no Cloudflare calls and wpst_cloudflare_is_active() is false' );

// Connect.
$cf_res = $cf->connect( 'not a token' );
wpst_assert( false === $cf_res['ok'] && array() === $cf_calls(), 'Malformed token is refused without calling Cloudflare' );
$cf_replies = array( array( 'code' => 403, 'body' => '{"success":false,"errors":[{"code":9109,"message":"Invalid access token"}]}' ) );
$cf_res = $cf->connect( $cf_token );
wpst_assert( false === $cf_res['ok'] && str_contains( $cf_res['message'], 'Invalid access token' ) && ! $cf->is_connected(), 'Rejected token reports Cloudflare\'s error and saves nothing' );
$cf_replies = array( array( 'code' => 200, 'body' => '{"success":true,"result":[]}' ) );
$cf_res = $cf->connect( $cf_token );
wpst_assert( false === $cf_res['ok'] && str_contains( $cf_res['message'], 'example.com' ), 'Token that cannot see the domain reports the missing zone' );
[ $cf, $pc ] = $cf_new();
$cf_replies = array( array( 'code' => 200, 'body' => '{"success":true,"result":[{"id":"zone123","name":"example.com"}]}' ) );
$cf_res = $cf->connect( ' ' . $cf_token . ' ' );
$cf_c = $cf_calls();
wpst_assert( true === $cf_res['ok'] && 'zone123' === $cf->get_zone_id() && 'example.com' === $cf->get_zone_name() && $cf->is_connected() && wpst_cloudflare_is_active(), 'Valid token: zone found by domain and saved' );
wpst_assert( 1 === count( $cf_c ) && 'GET' === $cf_c[0][1] && str_contains( $cf_c[0][2], '/zones?name=example.com' ) && 'Bearer ' . $cf_token === $cf_c[0][4], 'Zone lookup is GET /zones?name=<domain> with a Bearer token' );
$cf_saved = get_option( WPST_Cloudflare_Cache::OPTION );
wpst_assert( is_array( $cf_saved ) && ! str_contains( serialize( $cf_saved ), $cf_token ) && $cf_token === WPST_Cloudflare_Cache::decrypt( (string) $cf_saved['token'] ), 'Token is stored encrypted, not in plain text, and decrypts back' );
wpst_assert( '' === WPST_Cloudflare_Cache::decrypt( 's1:' . base64_encode( str_repeat( 'x', 60 ) ) ) && '' === WPST_Cloudflare_Cache::decrypt( 'garbage' ), 'Tampered or unknown stored values decrypt to an empty token' );

// Post save: files + prefixes after SiteGround, before wpst_cache_purged_urls.
[ $cf, $pc ] = $cf_new();
$wpst_mock_posts[ 9902 ] = (object) array( 'ID' => 9902, 'post_name' => 'cf-post', 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => 0 );
$pc->on_save_post_purge( 9902 );
$cf_c   = $cf_calls();
$cf_log = $GLOBALS['wpst_sg_log'];
$cf_files = $cf_c[0][3]['files'] ?? array();
sort( $cf_files );
wpst_assert( 2 === count( $cf_c ) && str_ends_with( $cf_c[0][2], '/zones/zone123/purge_cache' ) && 'POST' === $cf_c[0][1], 'Saved post: two purge_cache calls (files, prefixes) to the saved zone' );
wpst_assert( array( 'https://example.com/', 'https://example.com/cf-post/', 'https://example.com/page/' ) === $cf_files && array( 'example.com/page/' ) === ( $cf_c[1][3]['prefixes'] ?? null ), 'Exact URLs go as files, trees as host/path prefixes without scheme' );
$cf_first_action = array_search( array( 'action', 'wpst_cache_purged_urls' ), $cf_log, true );
$cf_last_call    = max( array_keys( array_filter( $cf_log, static fn( $e ) => 'cf' === $e[0] ) ) );
wpst_assert( false !== $cf_first_action && $cf_last_call < $cf_first_action, 'Cloudflare is purged before wpst_cache_purged_urls fires' );
$cf_last = $cf->get_last_purge();
wpst_assert( is_array( $cf_last ) && true === $cf_last['ok'] && 'urls' === $cf_last['scope'] && 3 === $cf_last['files'] && 1 === $cf_last['prefixes'], 'Last purge result is recorded' );
unset( $wpst_mock_posts[ 9902 ] );

// SiteGround then Cloudflare.
touch( $sg_sock );
[ $cf, $pc ] = $cf_new();
$pc->set_siteground( new WPST_SiteGround_Cache( $sg_sock, $sg_transport ) );
$pc->purge_url( 'https://example.com/order/' );
$pc->flush_upstream();
$cf_kinds = array_values( array_filter( array_map( static fn( $e ) => $e[0], $GLOBALS['wpst_sg_log'] ), static fn( $k ) => 'action' !== $k ) );
wpst_assert( array( 'sg', 'cf' ) === $cf_kinds, 'SiteGround is flushed before Cloudflare' );
@unlink( $sg_sock );

// Purge all: one purge_everything, later purges in the request are swallowed.
[ $cf, $pc ] = $cf_new();
$pc->purge_url( 'https://example.com/before/' );
$pc->purge_all( true );
$pc->purge_url( 'https://example.com/after/' );
$pc->flush_upstream();
$cf_c = $cf_calls();
wpst_assert( 1 === count( $cf_c ) && array( 'purge_everything' => true ) === $cf_c[0][3], 'Purge all sends exactly one purge_everything' );

// REST: batching, other hosts skipped, no token in the response.
[ $cf, $pc ] = $cf_new();
$cf_urls = array( 'https://evil.test/x/' );
for ( $i = 0; $i < 250; $i++ ) {
	$cf_urls[] = 'https://example.com/p' . $i . '/';
}
$cf_rest = $pc->rest_purge( new WP_REST_Request( 'POST', array(), array( 'urls' => $cf_urls ) ) )->get_data();
$cf_c    = $cf_calls();
wpst_assert( array( 100, 100, 50 ) === array_map( static fn( $e ) => count( $e[3]['files'] ?? array() ), $cf_c ), 'REST purge of 250 URLs is sent in batches of 100, 100, 50' );
wpst_assert( true === $cf_rest['cloudflare']['connected'] && 250 === $cf_rest['cloudflare']['purge']['files'] && ! str_contains( (string) json_encode( $cf_rest ), $cf_token ), 'REST response reports the Cloudflare result and never the token' );
[ $cf, $pc ] = $cf_new();
$cf_rest = $pc->rest_purge( new WP_REST_Request( 'POST' ) )->get_data();
wpst_assert( 'all' === $cf_rest['cloudflare']['purge']['scope'] && array( 'purge_everything' => true ) === ( $cf_calls()[0][3] ?? null ), 'REST purge all purges everything on Cloudflare' );

// Errors.
[ $cf, $pc ] = $cf_new();
$cf_replies = array( array( 'code' => 429, 'body' => '{"success":false,"errors":[{"code":10000,"message":"Rate limited"}]}' ) );
$pc->purge_url( 'https://example.com/err/' );
$pc->flush_upstream();
$cf_last = $cf->get_last_purge();
wpst_assert( false === $cf_last['ok'] && array( 'files: 10000 Rate limited' ) === $cf_last['errors'], 'API error is recorded with Cloudflare\'s message' );
[ $cf, $pc ] = $cf_new();
$cf_replies = array( new WP_Error( 'http', 'timeout' ) );
$cf_res = $cf->purge_all_now();
wpst_assert( false === $cf_res['ok'] && array( 'timeout' ) === $cf_res['errors'], 'Transport failure is recorded' );

// Disconnect.
$cf->disconnect();
wpst_assert( ! $cf->is_connected() && false === get_option( WPST_Cloudflare_Cache::OPTION ) && null === $cf->get_last_purge(), 'Disconnect removes the token, zone and last result' );
$pc->purge_all( true );
wpst_assert( 1 === count( $cf_calls() ), 'No Cloudflare calls after disconnect' );

echo "\n=== 12. Basic SEO (Rank Math data compatible) ===\n";
$GLOBALS['wpst_mock_terms']    = array();
$GLOBALS['wpst_mock_termmeta'] = array();
$GLOBALS['wpst_mock_post_terms'] = array();
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term, string $tax = '' ) { return $GLOBALS['wpst_mock_terms'][ (int) $term ] ?? null; }
}
if ( ! function_exists( 'get_the_terms' ) ) {
	function get_the_terms( $post, string $tax ) {
		$ids = $GLOBALS['wpst_mock_post_terms'][ (int) ( is_object( $post ) ? $post->ID : $post ) ][ $tax ] ?? array();
		return $ids ? array_map( static fn( $i ) => $GLOBALS['wpst_mock_terms'][ $i ], $ids ) : false;
	}
}
if ( ! function_exists( 'has_term' ) ) {
	function has_term( $term, string $tax, $post ): bool {
		return in_array( (int) $term, $GLOBALS['wpst_mock_post_terms'][ (int) ( is_object( $post ) ? $post->ID : $post ) ][ $tax ] ?? array(), true );
	}
}
if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( int $id, string $key, bool $single = false ) { return $GLOBALS['wpst_mock_termmeta'][ $id ][ $key ] ?? ''; }
}
if ( ! function_exists( 'update_term_meta' ) ) {
	function update_term_meta( int $id, string $key, $value ): bool { $GLOBALS['wpst_mock_termmeta'][ $id ][ $key ] = $value; return true; }
}
if ( ! function_exists( 'delete_term_meta' ) ) {
	function delete_term_meta( int $id, string $key ): bool { unset( $GLOBALS['wpst_mock_termmeta'][ $id ][ $key ] ); return true; }
}
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-meta.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-rest.php';

wpst_assert( empty( ( new WPST_Loader() )->get_module_switches()['seo'] ), 'SEO module switch defaults to off' );

// Defaults: template groups must not override the general noindex rules.
$seo_defaults = array_merge( WPST_SEO::defaults(), WPST_SEO::template_defaults() );
wpst_assert( true === $seo_defaults['noindex_search'] && true === $seo_defaults['noindex_date'] && false === $seo_defaults['noindex_author'], 'Search/date noindex stay on and author noindex stays off after template defaults merge' );
wpst_assert( '%title% %sep% %sitename%' === $seo_defaults['title_pt_post'] && '%term% %sep% %sitename%' === $seo_defaults['title_tax_category'], 'Template defaults match Rank Math' );

// Fresh sites (no Rank Math settings): thin types default to noindex and out of the sitemap.
delete_option( WPST_SEO::OPTION );
$fresh = ( new WPST_SEO() )->get_settings();
wpst_assert( true === $fresh['noindex_tax_post_tag'] && false === $fresh['sitemap_tax_post_tag'] && true === $fresh['noindex_tax_product_tag'] && true === $fresh['noindex_tax_product_shipping_class'] && true === $fresh['noindex_tax_product_brand'] && true === $fresh['noindex_pt_content_block'] && true === $fresh['noindex_pt_slider'], 'Fresh sites noindex tags, product tags, shipping classes, brands, content blocks and sliders' );
wpst_assert( false === $fresh['noindex_pt_post'] && false === $fresh['noindex_tax_category'], 'Fresh-site defaults leave posts and categories indexable' );
update_option( WPST_SEO::OPTION, array( 'noindex_tax_post_tag' => false ) );
wpst_assert( false === ( new WPST_SEO() )->get_settings()['noindex_tax_post_tag'], 'Saved values win over fresh-site defaults' );
update_option( 'rank-math-options-titles', array( 'title_separator' => '-' ) );
delete_option( WPST_SEO::OPTION );
$rm = ( new WPST_SEO() )->get_settings();
wpst_assert( false === $rm['noindex_tax_post_tag'] && ! isset( $rm['noindex_tax_product_tag'] ), 'Sites with Rank Math settings keep Rank Math defaults' );
delete_option( 'rank-math-options-titles' );

wpst_assert( true === $seo_defaults['new_window_external'] && false === $seo_defaults['img_alt'] && false === $seo_defaults['img_title'], 'External links open in a new tab by default; image alt/title auto-fill stays off' );
// Rank Math option import.
$mapped = WPST_SEO::map_rank_math_options(
	array(
		'title_separator'            => '&#124;',
		'pt_post_title'              => '%title% %sep% %sitename% %currentyear%',
		'pt_post_description'        => '%excerpt%',
		'pt_page_robots'             => array( 'noindex' ),
		'pt_page_custom_robots'      => 'on',
		'tax_post_tag_robots'        => array( 'noindex' ),
		'tax_post_tag_custom_robots' => 'off',
		'social_url_facebook'        => 'https://www.facebook.com/cowseal',
		'facebook_app_id'            => '12345',
		'twitter_author_names'       => 'cowseal',
		'noindex_search'             => 'off',
		'disable_author_archives'    => 'on',
	),
	array(
		'google_verify' => '<meta name="google-site-verification" content="abcXYZ" />',
		'baidu_verify'  => 'codeBaidu',
	)
);
wpst_assert( '|' === $mapped['separator'], 'Import decodes the Rank Math separator entity' );
wpst_assert( '%title% %sep% %sitename% %currentyear%' === $mapped['title_pt_post'] && '%excerpt%' === $mapped['desc_pt_post'], 'Import copies per post type title/description templates' );
wpst_assert( true === $mapped['noindex_pt_page'] && false === $mapped['noindex_tax_post_tag'], 'Import honours custom_robots on/off for noindex' );
wpst_assert( 'https://www.facebook.com/cowseal' === $mapped['facebook_url'] && '12345' === $mapped['facebook_app_id'] && 'cowseal' === $mapped['twitter_username'], 'Import copies social meta settings' );
wpst_assert( false === $mapped['noindex_search'] && true === $mapped['disable_author_archives'], 'Import maps on/off flags' );
wpst_assert( 'abcXYZ' === $mapped['verify_google'] && 'codeBaidu' === $mapped['verify_baidu'], 'Import extracts verification codes from meta tags or bare codes' );
wpst_assert( 'msv1' === WPST_SEO::extract_verification( "<meta name='msvalidate.01' content='msv1'>" ) && 'raw-code' === WPST_SEO::extract_verification( ' raw-code ' ), 'extract_verification handles both forms' );

update_option( 'rank-math-options-titles', array( 'title_separator' => '–', 'pt_post_title' => '%title% %sep% %sitename%' ) );
update_option( 'rank-math-options-general', array( 'bing_verify' => 'bing1' ) );
delete_option( WPST_SEO::OPTION );
$seo = new WPST_SEO();
wpst_assert( WPST_SEO::rank_math_options_exist() && $seo->import_from_rank_math() > 0, 'import_from_rank_math reads the Rank Math options' );
$seo_saved = get_option( WPST_SEO::OPTION );
wpst_assert( '–' === $seo_saved['separator'] && 'bing1' === $seo_saved['verify_bing'] && ! empty( $seo_saved['imported_at'] ), 'Imported settings are saved with imported_at' );
wpst_assert( is_array( get_option( 'rank-math-options-titles' ) ), 'Import leaves the Rank Math options untouched' );

// Variables.
update_option( WPST_SEO::OPTION, array( 'separator' => '-' ) );
$seo = new WPST_SEO();
wpst_assert( 'Hello - My WP Site' === $seo->replace_vars( '%title% %sep% %sitename%', array( 'title' => 'Hello' ) ), 'replace_vars fills title, separator and site name' );
wpst_assert( 'Hello - My WP Site' === $seo->replace_vars( '%title% %sep% %category% %sep% %sitename%', array( 'title' => 'Hello' ) ), 'Empty variables do not leave doubled separators' );
wpst_assert( 'Hello' === $seo->replace_vars( '%title% %unknown_var% %sep%', array( 'title' => 'Hello' ) ), 'Unknown variables are removed along with dangling separators' );
wpst_assert( 'X 2026' === $seo->replace_vars( '%title% %customfield(year)%', array( 'title' => 'X', 'customfield' => static fn( $k ) => 'year' === $k ? '2026' : '' ) ), '%customfield(name)% reads the custom field' );
wpst_assert( str_contains( $seo->replace_vars( '%title% %page%', array( 'title' => 'T', 'pagenumber' => 2, 'pagetotal' => 5 ) ), '第 2 页，共 5 页' ), '%page% renders the page number on page 2' );

// Search-result preview samples: a random real object of each template group.
wpst_assert( 'example.com › blog › 中文-slug' === WPST_SEO::serp_breadcrumb( 'https://example.com/blog/%E4%B8%AD%E6%96%87-slug/' ), 'serp_breadcrumb decodes the path into Google-style segments' );
wpst_assert( 'example.com › ?s=flange size' === WPST_SEO::serp_breadcrumb( 'https://example.com/?s=flange+size' ), 'serp_breadcrumb keeps the search query' );
$home_sample = $seo->preview_sample( 'home' );
wpst_assert( 'https://example.com/' === $home_sample['link'] && 'example.com' === $home_sample['url'] && ! isset( $home_sample['vars']['%sep%'] ), 'Home preview uses the real home URL and leaves %sep% to the page' );
wpst_assert( array() === $seo->preview_sample( 'nope' ), 'Unknown template group gives no sample' );
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = array() ): array {
		$ids = array();
		foreach ( $GLOBALS['wpst_mock_posts'] as $p ) {
			if ( ( $p->post_type ?? 'post' ) === ( $args['post_type'] ?? 'post' ) && 'publish' === ( $p->post_status ?? 'publish' ) ) {
				$ids[] = (int) $p->ID;
			}
		}
		return $ids;
	}
}
$wpst_saved_posts = $GLOBALS['wpst_mock_posts'];
$GLOBALS['wpst_mock_posts'] = array(
	901 => (object) array( 'ID' => 901, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Flange &amp; Gasket Guide', 'post_name' => 'flange-guide', 'post_excerpt' => 'All about flanges.', 'post_content' => '', 'post_date' => '2026-10-05 10:00:00', 'post_modified' => '2026-10-06 10:00:00', 'post_author' => 0, 'post_parent' => 0 ),
);
$post_sample = $seo->preview_sample( 'pt_post' );
wpst_assert( 'Flange & Gasket Guide' === $post_sample['vars']['%title%'] && 'All about flanges.' === $post_sample['vars']['%excerpt%'] && 'example.com › flange-guide' === $post_sample['url'], 'Post preview renders a real post of the site' );
$search_sample = $seo->preview_sample( 'search' );
wpst_assert( '' !== $search_sample['vars']['%search_query%'], 'Search preview builds a query from site content' );
$page_sample = $seo->preview_sample( 'pt_page' );
wpst_assert( ! empty( $page_sample['sample'] ) && 'example.com › sample-page' === $page_sample['url'] && str_starts_with( $page_sample['vars']['%title%'], '示例' ), 'Post type without content falls back to a neutral sample with this site\'s URL' );
$tag_sample = $seo->placeholder_preview_sample( 'tax_post_tag' );
wpst_assert( str_contains( $tag_sample['url'], '› tag ›' ) && ! str_contains( wp_json_encode( $tag_sample, JSON_UNESCAPED_UNICODE ), '法兰' ), 'Tag placeholder uses the tag URL and no other site\'s content' );
$GLOBALS['wpst_mock_posts'] = $wpst_saved_posts;
wpst_assert( array( 'wc_price' ) === WPST_SEO::unsupported_vars( '%title% %wc_price% %customfield(a)% %sep%' ), 'unsupported_vars lists only unknown variables' );
wpst_assert( 'First sentence.' === WPST_SEO::auto_excerpt( '', '<p>First sentence.</p><!-- wp:x --> [gallery]' ), 'auto_excerpt strips tags, comments and shortcodes' );

// Robots.
wpst_assert( array( 'noindex', 'nofollow' ) === WPST_SEO::normalize_robots( serialize( array( 'noindex', 'nofollow', 'bogus' ) ) ), 'normalize_robots accepts serialized arrays and drops unknown values' );
$mr = WPST_SEO::merge_robots( array( 'max-image-preview' => 'large' ), array(), true );
wpst_assert( ! empty( $mr['index'] ) && ! empty( $mr['follow'] ) && '-1' === $mr['max-snippet'] && 'large' === $mr['max-image-preview'], 'Indexable pages get index, follow and advanced robots' );
$mr = WPST_SEO::merge_robots( array( 'max-image-preview' => 'large' ), array( 'noindex', 'nofollow' ), true );
wpst_assert( ! empty( $mr['noindex'] ) && ! empty( $mr['nofollow'] ) && ! isset( $mr['index'] ) && ! isset( $mr['max-snippet'] ) && ! isset( $mr['max-image-preview'] ), 'noindex pages drop index and advanced robots' );

// Post resolution from rank_math_* meta.
$GLOBALS['wpst_mock_terms'][51] = (object) array( 'term_id' => 51, 'name' => 'Mechanical Seals', 'taxonomy' => 'category' );
$GLOBALS['wpst_mock_terms'][52] = (object) array( 'term_id' => 52, 'name' => 'News', 'taxonomy' => 'category' );
$GLOBALS['wpst_mock_post_terms'][9101]['category'] = array( 52, 51 );
$wpst_mock_posts[9101] = (object) array(
	'ID' => 9101, 'post_type' => 'post', 'post_title' => 'Seal Guide', 'post_name' => 'seal-guide', 'post_excerpt' => '',
	'post_content' => '<p>How to pick a seal.</p>', 'post_author' => 1, 'post_password' => '', 'post_parent' => 0,
	'post_date' => '2026-01-02 10:00:00', 'post_date_gmt' => '2026-01-02 02:00:00', 'post_modified' => '2026-02-03 10:00:00', 'post_modified_gmt' => '2026-02-03 02:00:00',
);
$d = $seo->resolve_post( $wpst_mock_posts[9101] );
wpst_assert( 'Seal Guide - My WP Site' === $d['title'] && 'How to pick a seal.' === $d['description'], 'Posts without rank_math_* meta use the templates and the content excerpt' );
wpst_assert( 'News' === $d['section'], 'Without a primary category the first category is used' );
update_post_meta( 9101, 'rank_math_primary_category', 51 );
update_post_meta( 9101, 'rank_math_title', '%primary_category% %sep% %title%' );
update_post_meta( 9101, 'rank_math_description', 'Custom description' );
update_post_meta( 9101, 'rank_math_robots', array( 'noindex', 'follow' ) );
update_post_meta( 9101, 'rank_math_canonical_url', 'https://example.com/canonical/' );
update_post_meta( 9101, 'rank_math_facebook_title', 'FB title' );
$d = $seo->resolve_post( $wpst_mock_posts[9101] );
wpst_assert( 'Mechanical Seals - Seal Guide' === $d['title'] && 'Custom description' === $d['description'], 'rank_math_title / rank_math_description and the primary category are honoured' );
wpst_assert( in_array( 'noindex', $d['robots'], true ) && 'https://example.com/canonical/' === $d['canonical'], 'rank_math_robots and rank_math_canonical_url are honoured' );
wpst_assert( 'FB title' === $d['og_title'] && 'FB title' === $d['tw_title'], 'Facebook title is used for Twitter when use_facebook is on' );
$primary = $seo->filter_post_link_category( $GLOBALS['wpst_mock_terms'][52], array( $GLOBALS['wpst_mock_terms'][52], $GLOBALS['wpst_mock_terms'][51] ), $wpst_mock_posts[9101] );
wpst_assert( 51 === (int) $primary->term_id, 'Permalink %category% uses the primary category' );

$head = $seo->build_head( $d, false );
wpst_assert( str_contains( $head, '<meta name="description" content="Custom description" />' ) && ! str_contains( $head, 'rel="canonical"' ), 'Head has the description and no canonical on noindex pages' );
wpst_assert( str_contains( $head, 'property="og:type" content="article"' ) && str_contains( $head, 'article:published_time' ) && str_contains( $head, 'article:section" content="Mechanical Seals"' ), 'Posts output article Open Graph tags' );
delete_post_meta( 9101, 'rank_math_robots' );
update_option( WPST_SEO::OPTION, array( 'verify_google' => 'g123', 'verify_baidu' => 'b456', 'twitter_username' => 'https://x.com/cowseal', 'facebook_admins' => '1, 2', 'verify_custom' => "<meta name=\"yandex-verification\" content=\"y1\">\n<script>alert(1)</script>" ) );
$seo  = new WPST_SEO();
$head = $seo->build_head( $seo->resolve_post( $wpst_mock_posts[9101] ), true );
wpst_assert( str_contains( $head, '<link rel="canonical" href="https://example.com/canonical/" />' ), 'Indexable pages output the canonical' );
wpst_assert( str_contains( $head, 'name="google-site-verification" content="g123"' ) && str_contains( $head, 'name="baidu-site-verification" content="b456"' ) && str_contains( $head, 'name="yandex-verification" content="y1"' ), 'Front page outputs verification tags, including custom ones' );
wpst_assert( ! str_contains( $head, '<script' ), 'Custom verification box drops anything that is not a meta tag' );
wpst_assert( str_contains( $head, 'name="twitter:site" content="@cowseal"' ) && 2 === substr_count( $head, 'fb:admins' ), 'Twitter username and fb:admins are normalised' );
$head_inner = $seo->build_head( $seo->resolve_post( $wpst_mock_posts[9101] ), false );
wpst_assert( ! str_contains( $head_inner, 'google-site-verification' ), 'Verification tags are only on the front page' );

// Password-protected post noindex.
$wpst_mock_posts[9102] = (object) array_merge( (array) $wpst_mock_posts[9101], array( 'ID' => 9102, 'post_password' => 'secret' ) );
wpst_assert( in_array( 'noindex', $seo->resolve_post( $wpst_mock_posts[9102] )['robots'], true ), 'Password-protected posts are noindex by default' );

// REST: publish.py compatible updateMeta.
$seo_rest = new WPST_SEO_REST( $seo );
$GLOBALS['wpst_mock_rest_routes'] = array();
$res = $seo_rest->update_meta( new WP_REST_Request( 'POST', array(), array(
	'objectID'   => 9101,
	'objectType' => 'post',
	'meta'       => array( 'rank_math_title' => '', 'rank_math_description' => 'From publish.py', 'evil_key' => 'x' ),
) ) );
$rd = $res->get_data();
wpst_assert( 200 === $res->status && true === $rd['success'] && array( 'rank_math_title', 'rank_math_description' ) === $rd['updated'] && array( 'evil_key' ) === $rd['ignored'], 'updateMeta writes whitelisted keys and reports ignored ones' );
wpst_assert( '' === get_post_meta( 9101, 'rank_math_title', true ) && 'From publish.py' === get_post_meta( 9101, 'rank_math_description', true ), 'Empty rank_math_title is deleted (falls back to the template); description is saved' );
wpst_assert( '' === get_post_meta( 9101, 'evil_key', true ), 'Non-whitelisted keys are not written' );
$bad = $seo_rest->update_meta( new WP_REST_Request( 'POST', array(), array( 'objectID' => 999999, 'meta' => array() ) ) );
wpst_assert( $bad instanceof WP_Error, 'updateMeta rejects unknown posts' );
$bad = $seo_rest->update_meta( new WP_REST_Request( 'POST', array(), array( 'objectID' => 9101, 'meta' => 'nope' ) ) );
wpst_assert( $bad instanceof WP_Error, 'updateMeta rejects a non-object meta' );
$seo_rest->update_meta( new WP_REST_Request( 'POST', array(), array( 'objectID' => 52, 'objectType' => 'term', 'meta' => array( 'rank_math_title' => 'Term title' ) ) ) );
wpst_assert( 'Term title' === get_term_meta( 52, 'rank_math_title', true ), 'updateMeta writes term meta for objectType term' );
wpst_assert( false === $seo_rest->can_edit( new WP_REST_Request( 'POST', array(), array( 'objectID' => 0 ) ) ), 'updateMeta permission fails without an object ID' );
wpst_assert( array( 'noindex' ) === WPST_SEO_Meta::sanitize_value( 'rank_math_robots', array( 'noindex', '<x>' ) ) && 'off' === WPST_SEO_Meta::sanitize_value( 'rank_math_twitter_use_facebook', 'off' ), 'Meta values are sanitised per key' );
$field = $seo_rest->get_field( array( 'id' => 9101 ) );
wpst_assert( 'From publish.py' === $field['description'] && 'Seal Guide - My WP Site' === $field['title'], 'wpst_seo REST field returns the final title and description' );

// Compare helper.
if ( ! class_exists( 'WPST_Admin' ) ) {
	require_once WPST_PLUGIN_DIR . 'admin/class-wpst-admin.php';
}
$ph = WPST_Admin::parse_head( '<html><head><title>A &amp; B</title><meta name="description" content="Desc &quot;x&quot;"></head></html>' );
wpst_assert( 'A & B' === $ph['title'] && 'Desc "x"' === $ph['description'], 'parse_head extracts the live title and description' );
delete_option( 'rank-math-options-titles' );
delete_option( 'rank-math-options-general' );
delete_option( WPST_SEO::OPTION );


// --- PR2: sitemap, robots.txt, links, images, category base, attachments, WooCommerce, .htaccess.
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
}
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-site.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-sitemap.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-htaccess.php';

$mapped2 = WPST_SEO::map_rank_math_options(
	array(),
	array(
		'strip_category_base'             => 'on',
		'attachment_redirect_urls'        => 'on',
		'attachment_redirect_default'     => 'https://cowseal.com',
		'nofollow_external_links'         => 'off',
		'new_window_external_links'       => 'on',
		'nofollow_exclude_domains'        => "a.com\nb.org",
		'add_img_alt'                     => 'on',
		'img_alt_format'                  => '%filename%',
		'robots_txt_content'              => "User-agent: *\nDisallow: /wp-admin/",
		'wc_remove_product_base'          => 'on',
		'wc_remove_category_parent_slugs' => 'on',
		'noindex_hidden_products'         => 'off',
	),
	array(
		'pt_page_sitemap'  => 'off',
		'tax_post_tag_sitemap' => 'on',
		'authors_sitemap'  => 'on',
		'exclude_posts'    => '12, 34,x',
	)
);
wpst_assert( true === $mapped2['strip_category_base'] && true === $mapped2['attachment_redirect'] && 'https://cowseal.com' === $mapped2['attachment_redirect_url'], 'Import maps category base and attachment redirect' );
wpst_assert( false === $mapped2['nofollow_external'] && true === $mapped2['new_window_external'] && "a.com\nb.org" === $mapped2['nofollow_exclude_domains'], 'Import maps link options' );
wpst_assert( true === $mapped2['img_alt'] && '%filename%' === $mapped2['img_alt_format'] && str_contains( $mapped2['robots_txt'], 'Disallow: /wp-admin/' ), 'Import maps image options and robots.txt' );
wpst_assert( true === $mapped2['wc_remove_product_base'] && true === $mapped2['wc_remove_parent_slugs'] && false === $mapped2['wc_noindex_hidden'], 'Import maps WooCommerce options' );
wpst_assert( false === $mapped2['sitemap_pt_page'] && true === $mapped2['sitemap_tax_post_tag'] && true === $mapped2['sitemap_users'] && '12,34' === $mapped2['sitemap_exclude_ids'], 'Import maps sitemap options' );

// Upgrade import only adds keys the user never saved.
update_option( 'rank-math-options-titles', array( 'title_separator' => '|' ) );
update_option( 'rank-math-options-general', array( 'strip_category_base' => 'on' ) );
update_option( WPST_SEO::OPTION, array( 'separator' => '~', 'imported_at' => 1 ) );
$seo = new WPST_SEO();
$seo->import_from_rank_math( true );
$up = get_option( WPST_SEO::OPTION );
wpst_assert( '~' === $up['separator'] && true === $up['strip_category_base'] && WPST_SEO::IMPORT_VERSION === $up['import_version'] && 1 === $up['imported_at'], 'Upgrade import keeps saved values and adds the new keys' );
delete_option( 'rank-math-options-titles' );
delete_option( 'rank-math-options-general' );

// Sitemap.
$sp = static function ( string $p ): array { return WPST_SEO_Sitemap::parse_path( $p ); };
wpst_assert( 'index' === $sp( 'sitemap_index.xml' )['kind'] && 'xsl' === $sp( '/main-sitemap.xsl' )['kind'], 'Rank Math index and stylesheet URLs are served' );
wpst_assert( array( 'kind' => 'sitemap', 'name' => 'post', 'page' => 1 ) === $sp( 'post-sitemap.xml' ) && array( 'kind' => 'sitemap', 'name' => 'product_cat', 'page' => 3 ) === $sp( 'product_cat-sitemap3.xml' ) && 'author' === $sp( 'author-sitemap.xml' )['name'], 'Rank Math sitemap pages are parsed' );
wpst_assert( 'sitemap_index.xml' === $sp( 'wp-sitemap.xml' )['target'] && 'sitemap_index.xml' === $sp( 'sitemap.xml' )['target'], 'Core and generic sitemap index URLs redirect to sitemap_index.xml' );
wpst_assert( 'post-sitemap.xml' === $sp( 'wp-sitemap-posts-post-1.xml' )['target'] && 'product_cat-sitemap2.xml' === $sp( 'wp-sitemap-taxonomies-product_cat-2.xml' )['target'] && 'author-sitemap.xml' === $sp( 'wp-sitemap-users-1.xml' )['target'], 'Core sitemap pages redirect to the matching Rank Math URL' );
wpst_assert( 'none' === $sp( 'my-post/' )['kind'] && 'none' === $sp( 'wp-sitemap-index.xsl' )['kind'] && 'none' === $sp( 'sitemap-guide/' )['kind'], 'Normal URLs and core stylesheets are left alone' );
$ix = WPST_SEO_Sitemap::index_xml( array( array( 'loc' => 'https://example.com/post-sitemap.xml', 'lastmod' => '2026-01-02T00:00:00+00:00' ), array( 'loc' => 'https://example.com/category-sitemap.xml' ) ), 'https://example.com/main-sitemap.xsl' );
wpst_assert( str_contains( $ix, '<?xml-stylesheet type="text/xsl" href="https://example.com/main-sitemap.xsl"?>' ) && 2 === substr_count( $ix, '<sitemap>' ) && 1 === substr_count( $ix, '<lastmod>' ) && str_contains( $ix, '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' ), 'Sitemap index XML lists each sitemap with lastmod' );
$us = WPST_SEO_Sitemap::urlset_xml( array( array( 'loc' => 'https://example.com/?a=1&b=2', 'lastmod' => '2026-01-02T00:00:00+00:00' ), array( 'loc' => '' ) ), 'x.xsl' );
wpst_assert( 1 === substr_count( $us, '<url>' ) && str_contains( $us, '<loc>https://example.com/?a=1&amp;b=2</loc>' ) && false !== simplexml_load_string( $us ), 'URL set XML is valid and escaped' );
wpst_assert( false !== simplexml_load_string( WPST_SEO_Sitemap::xsl() ), 'Sitemap stylesheet is valid XML' );

// HTML sitemap for visitors.
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-html-sitemap.php';
wpst_assert( true === WPST_SEO::defaults()['html_sitemap'] && 0 === WPST_SEO::defaults()['html_sitemap_page'], 'HTML sitemap is on by default and creates its own page' );
$hs_tree = WPST_SEO_HTML_Sitemap::tree_html(
	array(
		array( 'id' => 1, 'parent' => 0, 'title' => 'About', 'url' => 'https://example.com/about/' ),
		array( 'id' => 2, 'parent' => 1, 'title' => 'Team <b>&</b>', 'url' => 'https://example.com/about/team/?a=1&b=2' ),
		array( 'id' => 3, 'parent' => 99, 'title' => '', 'url' => 'https://example.com/orphan/' ),
	)
);
wpst_assert( '<ul><li><a href="https://example.com/about/">About</a><ul><li><a href="https://example.com/about/team/?a=1&amp;b=2">Team &lt;b&gt;&amp;&lt;/b&gt;</a></li></ul></li><li><a href="https://example.com/orphan/">https://example.com/orphan/</a></li></ul>' === $hs_tree, 'HTML sitemap nests children, escapes titles and URLs, and lists items with a missing parent at the top' );
$hs_html = WPST_SEO_HTML_Sitemap::sections_html(
	array(
		array( 'key' => 'pt-page', 'label' => 'Pages', 'items' => array( array( 'id' => 1, 'parent' => 0, 'title' => 'About', 'url' => 'https://example.com/about/' ) ) ),
		array( 'key' => 'pt-post', 'label' => 'Posts', 'items' => array() ),
		array( 'key' => 'tax-category"x', 'label' => 'Categories', 'items' => array( array( 'id' => 7, 'parent' => 0, 'title' => 'News', 'url' => 'https://example.com/news/' ) ) ),
	)
);
wpst_assert( str_starts_with( $hs_html, '<div class="wpst-html-sitemap">' ) && 2 === substr_count( $hs_html, '<section' ) && str_contains( $hs_html, '<h2>Pages</h2>' ) && ! str_contains( $hs_html, 'Posts' ) && str_contains( $hs_html, 'wpst-html-sitemap-tax-categoryx"' ), 'HTML sitemap has one section per non-empty type with a heading' );
wpst_assert( WPST_SEO_HTML_Sitemap::has_shortcode( 'x [wpst_html_sitemap] y' ) && WPST_SEO_HTML_Sitemap::has_shortcode( '[rank_math_html_sitemap]' ) && ! WPST_SEO_HTML_Sitemap::has_shortcode( '[wpst_html_sitemap_other]' ), 'HTML sitemap spots its shortcode on the page so it is not shown twice' );
wpst_assert( 'Tom’s & Jerry' === WPST_SEO_HTML_Sitemap::plain( 'Tom&#8217;s &amp; <em>Jerry</em>' ), 'HTML sitemap turns stored titles back into plain text before escaping once' );
update_option( WPST_SEO::OPTION, array( 'sitemap_pt_page' => false, 'noindex_tax_post_tag' => true, 'sitemap_exclude_ids' => '7,8', 'sitemap_exclude_terms' => '9' ) );
$seo  = new WPST_SEO();
$site = new WPST_SEO_Site( $seo );
$pts  = $site->filter_sitemap_post_types( array( 'post' => 1, 'page' => 1, 'product' => 1, 'attachment' => 1 ) );
wpst_assert( array( 'post', 'product' ) === array_keys( $pts ), 'Sitemap drops switched-off and attachment post types, keeps new ones' );
$taxes = $site->filter_sitemap_taxonomies( array( 'category' => 1, 'post_tag' => 1, 'product_cat' => 1, 'product_tag' => 1, 'post_format' => 1 ) );
wpst_assert( array( 'category', 'product_cat' ) === array_keys( $taxes ), 'Sitemap keeps product_cat and drops noindex taxonomies (product_tag is noindex on fresh sites)' );
$pts2   = $site->filter_sitemap_post_types( array( 'post' => 1, 'product' => 1, 'portfolio' => 1 ) );
$taxes2 = $site->filter_sitemap_taxonomies( array( 'category' => 1, 'product_cat' => 1, 'portfolio_cat' => 1 ) );
wpst_assert( array( 'post', 'product' ) === array_keys( $pts2 ) && array( 'category', 'product_cat' ) === array_keys( $taxes2 ), 'Fresh sites: sitemap only has posts, pages, products, categories and product categories by default' );
update_option( 'rank-math-options-titles', array( 'title_separator' => '-' ) );
$seo->flush_settings();
wpst_assert( array( 'post', 'product', 'portfolio' ) === array_keys( $site->filter_sitemap_post_types( array( 'post' => 1, 'product' => 1, 'portfolio' => 1 ) ) ), 'Sites with Rank Math settings keep other types in the sitemap' );
delete_option( 'rank-math-options-titles' );
$seo->flush_settings();
$q = $site->filter_sitemap_posts_query( array( 'post__not_in' => array( 3 ) ), 'post' );
wpst_assert( array( 3, 7, 8 ) === $q['post__not_in'] && false === $q['has_password'] && 'NOT LIKE' === $q['meta_query'][0][1]['compare'], 'Sitemap query excludes IDs, password posts and noindex posts' );
$tq = $site->filter_sitemap_terms_query( array(), 'category' );
wpst_assert( array( 9 ) === $tq['exclude'], 'Sitemap term query excludes term IDs' );
$entry = $site->filter_sitemap_post_entry( array( 'loc' => 'x' ), (object) array( 'post_modified_gmt' => '2026-03-04 05:06:07' ) );
wpst_assert( '2026-03-04T05:06:07+00:00' === $entry['lastmod'], 'Sitemap entries carry lastmod' );
wpst_assert( false === $site->filter_sitemap_provider( 'p', 'users' ) && 'p' === $site->filter_sitemap_provider( 'p', 'posts' ), 'Author sitemap is off by default' );
update_option( WPST_SEO::OPTION, array( 'sitemap_tax_post_tag' => true, 'noindex_tax_post_tag' => true, 'sitemap_pt_page' => false ) );
$site_st = new WPST_SEO_Site( new WPST_SEO() );
wpst_assert( 'noindex' === $site_st->sitemap_item_status( 'tax', 'post_tag' ) && 'off' === $site_st->sitemap_item_status( 'pt', 'page' ) && 'off' === $site_st->sitemap_item_status( 'tax', 'portfolio_cat' ), 'Sitemap settings explain why a ticked type is missing: whole-type noindex, or not ticked' );
wpst_assert( null === $site_st->filter_sitemap_pre_max_pages( 0, 'post' ) && 0 === $site_st->filter_sitemap_pre_max_pages( 0, 'page' ) && null === $site_st->filter_sitemap_pre_max_pages( null, 'post' ), 'Another plugin forcing 0 pages cannot hide a ticked type; unticked types keep the short-circuit' );
update_option( WPST_SEO::OPTION, array( 'sitemap_users' => true ) );
$site_u = new WPST_SEO_Site( new WPST_SEO() );
$wpst_saved_mods = get_option( 'wpst_modules_settings', array() );
update_option( 'wpst_modules_settings', array( 'security' => true ) );
update_option( 'wpst_security_settings', array( 'block_user_enum' => true ) );
wpst_assert( false === $site_u->filter_sitemap_provider( 'p', 'users' ) && WPST_SEO_Site::user_enum_blocked(), 'Blocking user enumeration keeps the author sitemap off even when ticked' );
update_option( 'wpst_security_settings', array( 'block_user_enum' => false ) );
wpst_assert( 'p' === $site_u->filter_sitemap_provider( 'p', 'users' ), 'Ticked author sitemap is kept' );
update_option( WPST_SEO::OPTION, array( 'sitemap_users' => true, 'disable_author_archives' => true ) );
$site_da = new WPST_SEO_Site( new WPST_SEO() );
wpst_assert( false === $site_da->filter_sitemap_provider( 'p', 'users' ) && 'disabled' === $site_da->author_sitemap_status(), 'Disabled author archives keep the author sitemap off and the settings page says why' );
update_option( WPST_SEO::OPTION, array( 'sitemap_users' => false ) );
wpst_assert( 'off' === ( new WPST_SEO_Site( new WPST_SEO() ) )->author_sitemap_status(), 'Unticked author sitemap reports off' );
delete_option( 'wpst_security_settings' );
update_option( 'wpst_modules_settings', $wpst_saved_mods );
wpst_assert( array( 'sitemap_index.xml', 'post-sitemap', 'category-sitemap', 'author-sitemap' ) === WPST_SEO_Sitemap::settings_purge_paths( array( 'post', 'category', 'post', 'author', '' ) ), 'Saving sitemap settings purges the index and every sitemap prefix' );
if ( class_exists( 'WPST_Admin' ) ) {
	wpst_assert( WPST_Admin::sitemap_settings_changed( array( 'sitemap_tax_category' => false ), array( 'sitemap_tax_category' => true ) ) && WPST_Admin::sitemap_settings_changed( array(), array( 'noindex_tax_category' => true ) ) && ! WPST_Admin::sitemap_settings_changed( array( 'separator' => '-' ), array( 'separator' => '|' ) ), 'Only sitemap / noindex changes trigger a sitemap purge' );
}

// Author sitemap: noindex authors are left out.
$uq = $site->filter_sitemap_users_query( array() );
wpst_assert( 'OR' === $uq['meta_query'][0]['relation'] && 'NOT LIKE' === $uq['meta_query'][0][1]['compare'], 'Author sitemap drops users whose own robots say noindex' );
update_option( WPST_SEO::OPTION, array( 'noindex_author' => true ) );
$site_na = new WPST_SEO_Site( new WPST_SEO() );
$uq      = $site_na->filter_sitemap_users_query( array() );
wpst_assert( 'AND' === $uq['meta_query'][0]['relation'] && '"index"' === $uq['meta_query'][0][0]['value'] && 'LIKE' === $uq['meta_query'][0][0]['compare'], 'With author archives noindex, only users marked index stay in the author sitemap' );
$GLOBALS['wpst_mock_usermeta'][71]['rank_math_robots'] = array( 'index' );
$GLOBALS['wpst_mock_usermeta'][72]['rank_math_robots'] = array( 'noindex' );
wpst_assert( WPST_SEO::user_is_noindex( 70, array( 'noindex_author' => true ) ) && ! WPST_SEO::user_is_noindex( 71, array( 'noindex_author' => true ) ), 'Author noindex setting applies unless the user is marked index' );
wpst_assert( WPST_SEO::user_is_noindex( 72, array( 'noindex_author' => false ) ) && ! WPST_SEO::user_is_noindex( 70, array( 'noindex_author' => false ) ), 'A user marked noindex is noindex even with the setting off' );

// Sitemap purge list.
wpst_assert( array( 'sitemap_index.xml', 'post-sitemap.xml', 'post-sitemap2.xml', 'post-sitemap3.xml', 'category-sitemap.xml', 'category-sitemap2.xml', 'author-sitemap.xml' ) === WPST_SEO_Sitemap::purge_paths( array( 'post' => 2, 'category' => 1, 'author' => 0 ) ), 'Saving a post purges the index and every page of the affected sitemaps' );

// Posts page (/blog/).
update_option( WPST_SEO::OPTION, array() );
$wpst_mock_posts[9150] = (object) array(
	'ID' => 9150, 'post_type' => 'page', 'post_title' => 'Blog', 'post_name' => 'blog', 'post_excerpt' => '',
	'post_content' => '', 'post_author' => 1, 'post_password' => '', 'post_parent' => 0,
	'post_date' => '2026-01-02 10:00:00', 'post_date_gmt' => '2026-01-02 02:00:00', 'post_modified' => '2026-02-03 10:00:00', 'post_modified_gmt' => '2026-02-03 02:00:00',
);
update_option( 'permalink_structure', '/%postname%/' );
$seo_bp = new WPST_SEO();
$bp     = $seo_bp->resolve_posts_page( $wpst_mock_posts[9150], 2 );
wpst_assert( '' !== $bp['description'] && $bp['description'] === $bp['og_desc'] && 'website' === $bp['type'], 'Posts page without its own description falls back to the homepage description / tagline' );
wpst_assert( 'https://example.com/blog/page/2/' === $bp['canonical'], 'Posts page canonical uses archive pagination' );
wpst_assert( 1 === preg_match( '/^Blog - (Page 2 of 2|第 2 页，共 2 页) - My WP Site$/', $bp['title'] ) && $bp['title'] === $bp['og_title'], 'Posts page 2+ titles carry the page number: ' . $bp['title'] );
update_post_meta( 9150, 'rank_math_description', 'Latest articles' );
$bp = $seo_bp->resolve_posts_page( $wpst_mock_posts[9150], 1 );
wpst_assert( 'Latest articles' === $bp['description'] && 'https://example.com/blog/' === $bp['canonical'], 'Posts page uses its own rank_math_description' );
delete_option( 'permalink_structure' );

// WooCommerce shop page: the page's own fields, then the imported product archive template.
if ( ! function_exists( 'get_post_type_object' ) ) {
	function get_post_type_object( string $pt ) {
		return 'product' === $pt ? (object) array( 'name' => 'product', 'labels' => (object) array( 'name' => 'Products', 'singular_name' => 'Product' ) ) : null;
	}
}
$pta = WPST_SEO::map_rank_math_options( array( 'pt_product_archive_title' => '%pt_plural% Archive %page% %sep% %sitename%', 'pt_product_archive_description' => '%pt_plural% Archive %sep% %sitename%' ), array(), array() );
wpst_assert( '%pt_plural% Archive %page% %sep% %sitename%' === ( $pta['title_pt_product_archive'] ?? '' ) && '%pt_plural% Archive %sep% %sitename%' === ( $pta['desc_pt_product_archive'] ?? '' ), 'Rank Math product archive templates are imported' );
update_option( 'permalink_structure', '/%postname%/' );
update_option( WPST_SEO::OPTION, $pta );
$wpst_mock_posts[9160] = (object) array(
	'ID' => 9160, 'post_type' => 'page', 'post_title' => 'Products', 'post_name' => 'products', 'post_excerpt' => '',
	'post_content' => '', 'post_author' => 1, 'post_password' => '', 'post_parent' => 0,
	'post_date' => '2026-01-02 10:00:00', 'post_date_gmt' => '2026-01-02 02:00:00', 'post_modified' => '2026-02-03 10:00:00', 'post_modified_gmt' => '2026-02-03 02:00:00',
);
update_post_meta( 9160, 'rank_math_title', 'All Products %sep% %sitename%' );
$seo_shop = new WPST_SEO();
$sp1      = $seo_shop->resolve_archive_page( $wpst_mock_posts[9160], 'product', 1 );
wpst_assert( 'All Products - My WP Site' === $sp1['title'] && 'Products Archive - My WP Site' === $sp1['description'] && $sp1['description'] === $sp1['og_desc'] && 'https://example.com/products/' === $sp1['canonical'], 'Shop page uses its own title and the product archive description: ' . $sp1['title'] . ' / ' . $sp1['description'] );
$sp2 = $seo_shop->resolve_archive_page( $wpst_mock_posts[9160], 'product', 2 );
wpst_assert( 1 === preg_match( '/^All Products (- )?(Page 2 of 2|第 2 页，共 2 页) - My WP Site$/', $sp2['title'] ) && 'https://example.com/products/page/2/' === $sp2['canonical'], 'Shop page 2 carries the page number: ' . $sp2['title'] );
delete_post_meta( 9160, 'rank_math_title' );
$sp3 = $seo_shop->resolve_archive_page( $wpst_mock_posts[9160], 'product', 1 );
wpst_assert( 'Products Archive - My WP Site' === $sp3['title'], 'Empty shop title falls back to the product archive template: ' . $sp3['title'] );
update_option( WPST_SEO::OPTION, array() );
delete_option( 'permalink_structure' );

// robots.txt.
$rt = WPST_SEO_Site::build_robots_txt( "User-agent: *\r\nDisallow: /wp-admin/", 'https://example.com/sitemap_index.xml' );
wpst_assert( str_contains( $rt, "Disallow: /wp-admin/\n" ) && str_contains( $rt, 'Sitemap: https://example.com/sitemap_index.xml' ), 'robots.txt gets a Sitemap line when it has none' );
$rt = WPST_SEO_Site::build_robots_txt( "User-agent: *\nSitemap: https://example.com/wp-sitemap.xml", 'https://example.com/sitemap_index.xml' );
wpst_assert( 1 === substr_count( $rt, 'Sitemap:' ) && str_contains( $rt, 'Sitemap: https://example.com/sitemap_index.xml' ), 'A core wp-sitemap.xml line is pointed at sitemap_index.xml' );
$rt = WPST_SEO_Site::build_robots_txt( "User-agent: *\nSitemap: https://example.com/wp-sitemap.xml", '' );
wpst_assert( str_contains( $rt, 'Sitemap: https://example.com/wp-sitemap.xml' ), 'Sitemap lines are left alone when the sitemap is off' );
$rt = WPST_SEO_Site::build_robots_txt( "User-agent: *\nSitemap: https://example.com/sitemap_index.xml\nSitemap: https://example.com/es/sitemap_index.xml\nSitemap: https://example.com/fr/sitemap_index.xml\nSitemap: https://example.com/ru/sitemap_index.xml\nSitemap: https://example.com/sitemap_index.xml\nSitemap: https://example.com/fr/wp-sitemap.xml", 'https://example.com/sitemap_index.xml' );
wpst_assert( 5 === substr_count( $rt, 'Sitemap:' ) && 1 === substr_count( $rt, 'Sitemap: https://example.com/sitemap_index.xml' ) && str_contains( $rt, 'Sitemap: https://example.com/es/sitemap_index.xml' ) && str_contains( $rt, 'Sitemap: https://example.com/ru/sitemap_index.xml' ) && str_contains( $rt, 'Sitemap: https://example.com/fr/wp-sitemap.xml' ), 'Language Sitemap lines are kept and duplicates removed: ' . $rt );
wpst_assert( 'default' === $site->filter_robots_txt( 'default', true ), 'Empty robots.txt setting keeps WordPress default' );

// Links.
$html = '<a href="https://other.com/x">a</a> <a href="https://example.com/y">b</a> <a href="https://www.a.com/z" rel="sponsored">c</a> <a href="/img/p.JPG">d</a> <a href="https://other.com/q" target="_self">e</a>';
$out  = WPST_SEO_Site::process_links( $html, 'example.com', array( 'a.com' ), true, true, true );
wpst_assert( str_contains( $out, '<a href="https://other.com/x" rel="nofollow noopener" target="_blank">' ), 'External links get nofollow, noopener and a new tab' );
wpst_assert( str_contains( $out, '<a href="https://example.com/y">' ) && str_contains( $out, '<a href="https://www.a.com/z" rel="sponsored">' ), 'Internal and excluded-domain links are untouched' );
wpst_assert( str_contains( $out, '<a href="/img/p.JPG" rel="nofollow">' ), 'Image links get nofollow' );
wpst_assert( str_contains( $out, '<a href="https://other.com/q" target="_self" rel="nofollow">' ), 'An existing target is kept' );
wpst_assert( $html === WPST_SEO_Site::process_links( $html, 'example.com', array(), false, false, false ), 'Links are untouched when every option is off' );
wpst_assert( array( 'a.com', 'b.org' ) === WPST_SEO_Site::domain_list( "https://www.a.com/path\n b.org " ), 'Excluded domains accept URLs' );

// Images.
wpst_assert( 'red mechanical seal' === WPST_SEO_Site::filename_label( 'https://example.com/wp-content/uploads/red-mechanical_seal-300x200.webp' ), '%filename% is readable and drops the size suffix' );
update_option( WPST_SEO::OPTION, array( 'img_alt' => true, 'img_title' => true ) );
$site = new WPST_SEO_Site( new WPST_SEO() );
$img  = $site->fill_image_tag( '<img src="/u/blue-pump.jpg" alt="">', 'Pump Guide', 2 );
wpst_assert( str_contains( $img, 'alt="blue pump"' ) && str_contains( $img, 'title="Pump Guide 2"' ), 'Empty alt and missing title are filled' );
$img  = $site->fill_image_tag( '<img src="/u/a.jpg" alt="Kept" title="T" />', 'X', 1 );
wpst_assert( '<img src="/u/a.jpg" alt="Kept" title="T" />' === $img, 'Existing alt and title are kept' );
$img  = $site->fill_image_tag( '<img src="/u/c-d.png" />', 'X', 1 );
wpst_assert( str_contains( $img, 'alt="c d"' ) && str_ends_with( $img, ' />' ), 'Missing alt is added before the tag end' );

// Category base.
wpst_assert( 'https://example.com/news/sub/' === WPST_SEO_Site::strip_base_from_link( 'https://example.com/category/news/sub/', 'https://example.com/', 'category' ), 'Category base is stripped from links' );
wpst_assert( 'https://example.com/blog/category/x/' === WPST_SEO_Site::strip_base_from_link( 'https://example.com/blog/category/x/', 'https://example.com/', 'category' ), 'Only a base right after the home URL is stripped' );
$rules = WPST_SEO_Site::build_category_rules( array( 'news', 'news/sub' ), 'category' );
wpst_assert( isset( $rules['(news)/?$'], $rules['(news/sub)/page/?([0-9]{1,})/?$'] ) && 'index.php?' . WPST_SEO_Site::CAT_REDIRECT_VAR . '=$matches[1]' === $rules['category/(.*)$'], 'Rewrite rules cover each category, paging, and old-base redirects' );

// Attachments.
update_option( WPST_SEO::OPTION, array( 'attachment_redirect_url' => '' ) );
$site = new WPST_SEO_Site( new WPST_SEO() );
$wpst_mock_posts[9201] = (object) array( 'ID' => 9201, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'parent-post', 'post_title' => 'P' );
wpst_assert( 'https://example.com/parent-post/' === $site->attachment_target( (object) array( 'post_parent' => 9201 ) ), 'Attachment page goes to its published parent' );
wpst_assert( 'https://example.com/' === $site->attachment_target( (object) array( 'post_parent' => 0 ) ), 'Orphan attachment goes home by default' );
update_option( WPST_SEO::OPTION, array( 'attachment_redirect_url' => 'https://cowseal.com' ) );
$site = new WPST_SEO_Site( new WPST_SEO() );
wpst_assert( 'https://cowseal.com' === $site->attachment_target( (object) array( 'post_parent' => 0 ) ), 'Orphan attachment uses the configured URL' );

// WooCommerce.
update_option( 'woocommerce_permalinks', array( 'product_base' => '/shop/%product_cat%' ) );
wpst_assert( '' === WPST_SEO_Site::product_base(), 'A %product_cat% product base is not removable' );
update_option( 'woocommerce_permalinks', array( 'product_base' => '/product' ) );
wpst_assert( 'product' === WPST_SEO_Site::product_base() && 'product-category' === WPST_SEO_Site::product_cat_base(), 'WooCommerce bases are read from its permalinks' );
update_option( WPST_SEO::OPTION, array( 'wc_remove_product_base' => true, 'wc_remove_category_base' => true, 'wc_remove_parent_slugs' => true ) );
$site = new WPST_SEO_Site( new WPST_SEO() );
wpst_assert( 'https://example.com/seal-a/' === $site->filter_product_link( 'https://example.com/product/seal-a/', (object) array( 'post_type' => 'product' ) ), 'Product base is removed' );
wpst_assert( 'https://example.com/child/' === $site->filter_product_cat_link( 'https://example.com/product-category/parent/child/', (object) array( 'slug' => 'child' ), 'product_cat' ), 'Product category base and parent slugs are removed' );
wpst_assert( 'https://example.com/category/x/' === $site->filter_product_cat_link( 'https://example.com/category/x/', (object) array( 'slug' => 'x' ), 'category' ), 'Other taxonomies are untouched' );
wpst_assert( WPST_SEO_Site::should_redirect_wc( 'product/seal-a', 'seal-a', 'product', 'product-category' ) && ! WPST_SEO_Site::should_redirect_wc( 'seal-a', 'seal-a', 'product', 'product-category' ) && ! WPST_SEO_Site::should_redirect_wc( 'about', 'seal-a', 'product', 'product-category' ), 'Only old-base WooCommerce URLs are 301ed' );
delete_option( 'woocommerce_permalinks' );

// .htaccess editor.
$ht_dir = sys_get_temp_dir() . '/wpst-ht-' . getmypid();
@mkdir( $ht_dir . '/bak', 0755, true );
$ht = $ht_dir . '/.htaccess';
file_put_contents( $ht, "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n" );
$r = WPST_SEO_Htaccess::save( "# custom\n# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n", static fn() => 200, $ht, $ht_dir . '/bak' );
wpst_assert( $r['ok'] && str_starts_with( (string) file_get_contents( $ht ), '# custom' ) && 1 === count( WPST_SEO_Htaccess::list_backups( $ht_dir . '/bak' ) ), '.htaccess saves with a backup' );
$r = WPST_SEO_Htaccess::save( "Broken <<<\n", static fn() => 500, $ht, $ht_dir . '/bak' );
wpst_assert( ! $r['ok'] && ! empty( $r['restored'] ) && str_starts_with( (string) file_get_contents( $ht ), '# custom' ), 'A 500 after saving restores the previous .htaccess' );
for ( $i = 0; $i < 12; $i++ ) {
	WPST_SEO_Htaccess::save( "# v{$i}\n", static fn() => 200, $ht, $ht_dir . '/bak' );
}
$baks = WPST_SEO_Htaccess::list_backups( $ht_dir . '/bak' );
wpst_assert( WPST_SEO_Htaccess::KEEP === count( $baks ), '.htaccess keeps only the newest 10 backups' );
$r = WPST_SEO_Htaccess::restore( $baks[0]['name'], static fn() => 200, $ht, $ht_dir . '/bak' );
wpst_assert( $r['ok'] && "# v10\n" === file_get_contents( $ht ), 'A backup can be restored' );
wpst_assert( ! WPST_SEO_Htaccess::restore( '../wp-config.php', null, $ht, $ht_dir . '/bak' )['ok'], 'Restore rejects names that are not backups' );
wpst_assert( ! WPST_SEO_Htaccess::save( str_repeat( 'x', WPST_SEO_Htaccess::MAX_LEN + 1 ), static fn() => 200, $ht, $ht_dir . '/bak' )['ok'], 'Oversized .htaccess content is refused' );
array_map( 'unlink', glob( $ht_dir . '/bak/*' ) ?: array() );
@unlink( $ht );
@rmdir( $ht_dir . '/bak' );
@rmdir( $ht_dir );
delete_option( WPST_SEO::OPTION );


// --- PR3: structured data, Local SEO, breadcrumbs, tools, quick edit, WooCommerce brand / GTIN.
if ( ! function_exists( 'get_term_link' ) ) {
	function get_term_link( $term ) { return 'https://example.com/category/' . ( is_object( $term ) ? $term->slug ?? $term->term_id : $term ) . '/'; }
}
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-breadcrumbs.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-schema.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-tools.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/class-wpst-seo-admin-list.php';
require_once WPST_PLUGIN_DIR . 'includes/modules/seo/compat-functions.php';

$mapped3 = WPST_SEO::map_rank_math_options(
	array(
		'knowledgegraph_type'    => 'company',
		'knowledgegraph_name'    => 'Cowseal',
		'website_alternate_name' => 'Mechanical seals Manufacturer',
		'url'                    => 'https://cowseal.com',
		'local_business_type'    => 'Organization',
		'local_address'          => array( 'streetAddress' => '1 Road', 'addressLocality' => 'Ningbo', 'addressCountry' => 'CN' ),
		'opening_hours'          => array( array( 'day' => 'Monday', 'time' => '09:00-17:00' ), array( 'day' => 'Tuesday', 'time' => '09:00-17:00' ) ),
		'phone_numbers'          => array( array( 'type' => 'sales', 'number' => '+86 1' ) ),
		'pt_post_default_article_type' => 'Article',
	),
	array(
		'breadcrumbs'           => 'on',
		'breadcrumbs_separator' => '&raquo;',
		'breadcrumbs_home_label' => 'Home',
		'product_brand'         => 'pa_brand',
		'gtin'                  => 'gtin13',
	)
);
wpst_assert( 'Organization' === $mapped3['local_type'] && 'Cowseal' === $mapped3['local_name'] && 'Mechanical seals Manufacturer' === $mapped3['local_alt_name'] && 'https://cowseal.com' === $mapped3['local_url'], 'Import maps the knowledge graph' );
wpst_assert( '1 Road' === $mapped3['local_street'] && 'CN' === $mapped3['local_country'] && "Monday 09:00-17:00\nTuesday 09:00-17:00" === $mapped3['local_hours'] && 'sales | +86 1' === $mapped3['local_phones'], 'Import maps address, opening hours and phones' );
wpst_assert( true === $mapped3['breadcrumbs'] && '»' === $mapped3['breadcrumbs_separator'] && 'Article' === $mapped3['schema_article_type'], 'Import maps breadcrumbs and article type' );
wpst_assert( 'pa_brand' === $mapped3['wc_brand_taxonomy'] && 'gtin13' === $mapped3['wc_gtin_type'], 'Import maps WooCommerce brand and GTIN' );

// Local SEO helpers.
$hours = WPST_SEO_Schema::opening_hours( "Monday 09:00-17:00\ntuesday 09:00 - 17:00\nSaturday 10:00-12:00\nbogus line" );
wpst_assert( 2 === count( $hours ) && array( 'Monday', 'Tuesday' ) === $hours[0]['dayOfWeek'] && '10:00' === $hours[1]['opens'], 'Opening hours are grouped by time' );
wpst_assert( array( array( '@type' => 'ContactPoint', 'telephone' => '+86 1', 'contactType' => 'sales' ) ) === WPST_SEO_Schema::contact_points( "sales | +86 1\n" ), 'Phone lines become ContactPoints' );
wpst_assert( '31.2' === WPST_SEO_Schema::geo( '31.2, 121.4' )['latitude'] && null === WPST_SEO_Schema::geo( 'nowhere' ), 'Geo coordinates are parsed' );
wpst_assert( 'https://twitter.com/cowseal' === WPST_SEO_Schema::twitter_url( '@cowseal' ) && 'https://x.com/a' === WPST_SEO_Schema::twitter_url( 'https://x.com/a' ), 'Twitter handles become URLs' );

update_option(
	WPST_SEO::OPTION,
	array(
		'local_name'          => 'Cowseal',
		'local_alt_name'      => 'Mechanical seals Manufacturer',
		'local_business_type' => 'LocalBusiness',
		'local_logo'          => 'https://example.com/logo.png',
		'local_street'        => '1 Road',
		'local_locality'      => 'Ningbo',
		'local_region'        => '',
		'local_postal'        => '315000',
		'local_hours'         => 'Monday 09:00-17:00',
		'local_phone'         => '+86 574 1',
		'local_email'         => 'info@example.com',
		'facebook_url'        => 'https://www.facebook.com/cowseal',
		'twitter_username'    => 'cowseal',
		'social_profiles'     => "https://www.linkedin.com/company/cowseal\nhttps://www.facebook.com/cowseal",
		'breadcrumbs'         => true,
	)
);
$seo    = new WPST_SEO();
$schema = new WPST_SEO_Schema( $seo, new WPST_SEO_Breadcrumbs( $seo ) );
$org    = $schema->publisher_node( true );
wpst_assert( 'LocalBusiness' === $org['@type'] && 'https://example.com/#organization' === $org['@id'] && 'Mechanical seals Manufacturer' === $org['alternateName'], 'Publisher node uses Local SEO name and type' );
wpst_assert( array( 'https://www.facebook.com/cowseal', 'https://twitter.com/cowseal', 'https://www.linkedin.com/company/cowseal' ) === $org['sameAs'], 'sameAs merges Facebook, Twitter and profiles without duplicates' );
wpst_assert( 'Ningbo' === $org['address']['addressLocality'] && ! isset( $org['address']['addressRegion'] ) && 'Monday' === $org['openingHoursSpecification'][0]['dayOfWeek'][0] && '+86 574 1' === $org['telephone'], 'Front page publisher has address, hours and phone' );
$org_min = $schema->publisher_node( false );
wpst_assert( ! isset( $org_min['address'] ) && ! isset( $org_min['openingHoursSpecification'] ) && isset( $org_min['logo'] ), 'Other pages carry only a short publisher node' );
$site_node = $schema->website_node( true );
wpst_assert( 'SearchAction' === $site_node['potentialAction']['@type'] && 'https://example.com/#organization' === $site_node['publisher']['@id'], 'WebSite node has SearchAction and publisher' );
delete_post_meta( 9101, 'rank_math_robots' );
$nodes   = $schema->post_nodes( $wpst_mock_posts[9101] );
$types   = array_column( $nodes, '@type' );
$article = $nodes[ array_search( 'BlogPosting', $types, true ) ] ?? array();
wpst_assert( in_array( 'WebPage', $types, true ) && ! empty( $article ), 'Posts get WebPage and BlogPosting nodes' );
wpst_assert( 'Seal Guide' === $article['headline'] && '2026-02-03T02:00:00+00:00' === $article['dateModified'] && 'https://example.com/#organization' === $article['publisher']['@id'] && 'Person' === $article['author']['@type'], 'Article has headline, dates, publisher and author' );
$page_post = (object) array_merge( (array) $wpst_mock_posts[9101], array( 'ID' => 9103, 'post_type' => 'page' ) );
wpst_assert( ! in_array( 'BlogPosting', array_column( $schema->post_nodes( $page_post ), '@type' ), true ), 'Pages get no Article node' );
$script = WPST_SEO_Schema::script( array( array( 'name' => '</script><script>alert(1)</script>' ) ) );
wpst_assert( 1 === substr_count( $script, '</script>' ) && str_contains( $script, '"@graph"' ), 'JSON-LD escapes closing script tags' );

// Local SEO: identity fields, full ContactPoint and branches.
$range = WPST_SEO_Schema::opening_hours( "Monday-Sunday 00:00-23:59" );
wpst_assert( 1 === count( $range ) && 7 === count( $range[0]['dayOfWeek'] ) && 'Sunday' === $range[0]['dayOfWeek'][6] && '23:59' === $range[0]['closes'], 'Day ranges expand to every day in between' );
$wrap = WPST_SEO_Schema::opening_hours( "Saturday-Monday 10:00-12:00" );
wpst_assert( array( 'Saturday', 'Sunday', 'Monday' ) === $wrap[0]['dayOfWeek'], 'Day ranges wrap around the week' );
wpst_assert( array( '@type' => 'Country', 'name' => '台灣' ) === WPST_SEO_Schema::area_served( 'Country | 台灣' ) && 'TW' === WPST_SEO_Schema::area_served( 'TW' ) && 2 === count( WPST_SEO_Schema::area_served( "TW\nCity | 台北" ) ) && null === WPST_SEO_Schema::area_served( '' ), 'areaServed parses typed and plain areas' );
$bj = json_decode( WPST_SEO::branches_json( '[{"name":" 北部 <b>x</b>","id":"Office North!","street":"中平路435號","hours":"Monday 09:00-17:00\n\n","bogus":"y"},{"name":""},"junk"]' ), true );
wpst_assert( 1 === count( $bj ) && '北部 x' === $bj[0]['name'] && 'officenorth' === $bj[0]['id'] && ! isset( $bj[0]['bogus'] ) && 'Monday 09:00-17:00' === $bj[0]['hours'], 'Branch JSON is sanitized and empty rows dropped' );
wpst_assert( '' === WPST_SEO::branches_json( 'not json' ) && '' === WPST_SEO::branches_json( '[]' ), 'Invalid or empty branch JSON saves as empty' );

$wpst_prev_seo = get_option( WPST_SEO::OPTION, array() );
update_option(
	WPST_SEO::OPTION,
	array(
		'local_name'              => '螢火國際徵信',
		'local_legal_name'        => '螢火國際徵信有限公司',
		'local_alt_name'          => 'LUMINA',
		'local_alt_names'         => "LUMINA\nLUMINA Investigations",
		'local_tax_id'            => '61925205',
		'local_tax_id_label'      => '統一編號',
		'local_founding_date'     => '2026-10-02',
		'local_description'       => '只為元配服務。',
		'local_slogan'            => '至暗時刻，也有一點光為你亮著。',
		'local_area_served'       => 'Country | 台灣',
		'local_phone'             => '0809-083-669',
		'local_contact_phone'     => '+886-809-083-669',
		'local_contact_option'    => 'TollFree',
		'local_contact_languages' => 'zh-TW',
		'local_contact_area'      => 'TW',
		'local_contact_hours'     => 'Monday-Sunday 00:00-23:59',
		'local_branches'          => WPST_SEO::branches_json(
			array(
				array( 'name' => '螢火國際徵信－北部辦公室', 'id' => 'office-north', 'street' => '中平路435號松Tower 8樓', 'locality' => '新莊區', 'region' => '新北市', 'country' => 'TW', 'area' => 'AdministrativeArea | 台灣北部' ),
				array( 'name' => '螢火國際徵信－南部辦公室', 'street' => '中正二路72號', 'region' => '高雄市', 'country' => 'TW', 'phone' => '07-1234567' ),
			)
		),
	)
);
$lseo   = new WPST_SEO();
$lsch   = new WPST_SEO_Schema( $lseo );
$lorg   = $lsch->publisher_node( true );
wpst_assert( 'Organization' === $lorg['@type'] && array( 'LUMINA', 'LUMINA Investigations' ) === $lorg['alternateName'] && '螢火國際徵信有限公司' === $lorg['legalName'], 'Organization has legalName and several alternateNames' );
wpst_assert( '61925205' === $lorg['taxID'] && '統一編號' === $lorg['identifier']['propertyID'] && '61925205' === $lorg['identifier']['value'] && '2026-10-02' === $lorg['foundingDate'], 'Organization has taxID, identifier and foundingDate' );
wpst_assert( '只為元配服務。' === $lorg['description'] && '至暗時刻，也有一點光為你亮著。' === $lorg['slogan'] && 'Country' === $lorg['areaServed']['@type'], 'Organization has description, slogan and areaServed' );
$lcp = $lorg['contactPoint'];
wpst_assert( 'ContactPoint' === $lcp['@type'] && 'customer service' === $lcp['contactType'] && 'https://schema.org/TollFree' === $lcp['contactOption'] && array( 'zh-TW' ) === $lcp['availableLanguage'] && 'TW' === $lcp['areaServed'] && 7 === count( $lcp['hoursAvailable']['dayOfWeek'] ), 'Main ContactPoint carries option, language, area and hours' );
wpst_assert( array( array( '@id' => 'https://example.com/#office-north' ), array( '@id' => 'https://example.com/#location-2' ) ) === $lorg['location'], 'Organization lists its branches as location' );
wpst_assert( ! isset( $lorg['address'] ) && ! isset( $lsch->publisher_node( false )['location'] ), 'No address without one and no branches on other pages' );
$lbr = $lsch->branch_nodes();
wpst_assert( 2 === count( $lbr ) && 'LocalBusiness' === $lbr[0]['@type'] && 'https://example.com/#office-north' === $lbr[0]['@id'] && 'https://example.com/#organization' === $lbr[0]['parentOrganization']['@id'], 'Branches become LocalBusiness nodes linked to the organization' );
wpst_assert( '新莊區' === $lbr[0]['address']['addressLocality'] && '0809-083-669' === $lbr[0]['telephone'] && '07-1234567' === $lbr[1]['telephone'] && 'https://example.com/' === $lbr[0]['url'] && '台灣北部' === $lbr[0]['areaServed']['name'], 'Branches have address and area and fall back to the main phone and URL' );
update_option( WPST_SEO::OPTION, array_merge( (array) get_option( WPST_SEO::OPTION, array() ), array( 'local_type' => 'Person' ) ) );
wpst_assert( array() === ( new WPST_SEO_Schema( new WPST_SEO() ) )->branch_nodes(), 'A person has no branches' );
update_option( WPST_SEO::OPTION, $wpst_prev_seo );

// [rank_math_contact_info].
$ci = WPST_SEO_Schema::contact_info_html( $seo->get_settings(), 'all', 'my-box' );
wpst_assert( str_contains( $ci, 'class="rank-math-contact-info my-box"' ) && str_contains( $ci, '<strong>Cowseal</strong>' ) && str_contains( $ci, '<address>1 Road Ningbo, 315000</address>' ), 'Contact info shows name and formatted address' );
wpst_assert( str_contains( $ci, 'href="tel:+865741"' ) && str_contains( $ci, 'mailto:info@example.com' ) && str_contains( $ci, 'linkedin.com' ) && str_contains( $ci, 'Monday' ), 'Contact info shows phone, email, hours and social links' );
$ci = WPST_SEO_Schema::contact_info_html( $seo->get_settings(), 'phone' );
wpst_assert( str_contains( $ci, 'tel:' ) && ! str_contains( $ci, '<address>' ), 'show= limits the parts' );

// Breadcrumbs.
$settings = $seo->get_settings();
$trail    = array( array( 'Home', 'https://example.com/' ), array( 'Seals & Pumps', 'https://example.com/seals/' ), array( 'Guide', 'https://example.com/guide/' ) );
$bc       = WPST_SEO_Breadcrumbs::to_html( $trail, $settings );
wpst_assert( '<nav aria-label="breadcrumbs" class="rank-math-breadcrumb"><p><a href="https://example.com/">Home</a><span class="separator"> - </span><a href="https://example.com/seals/">Seals &amp; Pumps</a><span class="separator"> - </span><span class="last">Guide</span></p></nav>' === $bc, 'Breadcrumb HTML matches Rank Math markup' );
wpst_assert( str_starts_with( WPST_SEO_Breadcrumbs::to_html( $trail, $settings, array( 'wrap_before' => '<div class="x">', 'wrap_after' => '</div>' ) ), '<div class="x">' ), 'Rank Math wrap arguments are honoured' );
$list = WPST_SEO_Breadcrumbs::schema_from_trail( $trail, 'https://example.com/guide/#breadcrumb' );
wpst_assert( 'BreadcrumbList' === $list['@type'] && 3 === $list['itemListElement'][2]['position'] && 'https://example.com/guide/' === $list['itemListElement'][2]['item'], 'BreadcrumbList is built from the trail' );
wpst_assert( null === WPST_SEO_Breadcrumbs::schema_from_trail( array( array( 'Home', '/' ) ), 'x' ), 'A single crumb gives no BreadcrumbList' );
$crumbs = new WPST_SEO_Breadcrumbs( $seo );
$pt     = $crumbs->post_trail( $wpst_mock_posts[9101] );
wpst_assert( 'Mechanical Seals' === $pt[0][0] && 'Seal Guide' === $pt[1][0] && 'https://example.com/seal-guide/' === $pt[1][1], 'Post trail uses the primary category, then the title' );
update_post_meta( 9101, 'rank_math_breadcrumb_title', 'Short Guide' );
wpst_assert( 'Short Guide' === $crumbs->post_trail( $wpst_mock_posts[9101] )[1][0], 'rank_math_breadcrumb_title overrides the crumb label' );
delete_post_meta( 9101, 'rank_math_breadcrumb_title' );
WPST_SEO_Breadcrumbs::$instance = null;
wpst_assert( function_exists( 'rank_math_the_breadcrumbs' ) && '' === rank_math_get_breadcrumbs(), 'rank_math_* breadcrumb functions exist and are safe before init' );

// WooCommerce brand / GTIN.
$GLOBALS['wpst_mock_terms'][61]                      = (object) array( 'term_id' => 61, 'name' => 'Cowseal Brand', 'taxonomy' => 'product_brand' );
$GLOBALS['wpst_mock_post_terms'][9301]['product_brand'] = array( 61 );
update_post_meta( 9301, '_rank_math_gtin_code', '0123456789012' );
$fake_product = new class() {
	public function get_id(): int { return 9301; }
};
$wc_markup = $schema->filter_wc_product_data( array( '@type' => 'Product' ), $fake_product );
wpst_assert( 'Cowseal Brand' === $wc_markup['brand']['name'] && '0123456789012' === $wc_markup['gtin'], 'WooCommerce product data gets brand and GTIN' );
wpst_assert( 'Fallback' === WPST_SEO_Schema::product_brand( 9302, '', 'Fallback' ), 'Default brand is used when the product has none' );

// Tools: Rank Math redirects.
wpst_assert( array( 'url' => '/old-page', 'regex' => false ) === WPST_SEO_Tools::convert_source( 'old-page', 'exact' ), 'Exact Rank Math source becomes a path' );
wpst_assert( '^/blog/(.*)' === WPST_SEO_Tools::convert_source( '^blog/(.*)', 'regex' )['url'] && '^/shop' === WPST_SEO_Tools::convert_source( 'shop', 'start' )['url'] && 'old\.html$' === WPST_SEO_Tools::convert_source( 'old.html', 'end' )['url'], 'Regex, start and end comparisons convert to Redirection regex' );
$rm_rows = array(
	array( 'id' => 1, 'sources' => serialize( array( array( 'pattern' => 'a', 'comparison' => 'exact', 'ignore' => 'case' ), array( 'pattern' => 'b', 'comparison' => 'exact' ) ) ), 'url_to' => 'https://example.com/new/', 'header_code' => 301, 'status' => 'active' ),
	array( 'id' => 2, 'sources' => serialize( array( array( 'pattern' => 'gone', 'comparison' => 'exact' ) ) ), 'url_to' => '', 'header_code' => 410, 'status' => 'inactive' ),
	array( 'id' => 3, 'sources' => serialize( array( array( 'pattern' => 'x', 'comparison' => 'exact' ) ) ), 'url_to' => '/', 'header_code' => 301, 'status' => 'trashed' ),
);
$rm_items = WPST_SEO_Tools::map_rank_math_redirects( $rm_rows );
wpst_assert( 3 === count( $rm_items ) && '/a' === $rm_items[0]['url'] && true === $rm_items[0]['match_data']['source']['flag_case'] && 'https://example.com/new/' === $rm_items[1]['action_data']['url'], 'Each Rank Math source becomes one redirect; trashed ones are skipped' );
wpst_assert( 'error' === $rm_items[2]['action_type'] && 410 === $rm_items[2]['action_code'] && 'disabled' === $rm_items[2]['status'], '410 rules and inactive status carry over' );

// Tools: Rank Math blocks scan.
$scan = WPST_SEO_Tools::scan_blocks(
	array(
		array( 'ID' => 1, 'post_title' => 'FAQ post', 'post_content' => '<!-- wp:rank-math/faq-block {"x":1} --><div></div><!-- /wp:rank-math/faq-block --> [rank_math_breadcrumb]' ),
		array( 'ID' => 2, 'post_title' => 'HowTo', 'post_content' => '<!-- wp:rank-math/howto-block --> [rank_math_rich_snippet id="1"]' ),
	)
);
wpst_assert( 1 === $scan['rank-math/faq-block']['count'] && isset( $scan['rank-math/howto-block'], $scan['[rank_math_rich_snippet]'] ) && ! isset( $scan['[rank_math_breadcrumb]'] ), 'Blocks scan lists Rank Math blocks and unsupported shortcodes only' );

// Tools: settings export / import.
$export = json_decode( WPST_SEO_Tools::export_settings(), true );
wpst_assert( 'seo-settings' === $export['type'] && 'Cowseal' === $export['settings']['local_name'] && ! isset( $export['settings']['imported_at'] ), 'Settings export holds saved settings only' );
wpst_assert( 'Cowseal' === WPST_SEO_Tools::parse_import( (string) wp_json_encode( $export ) )['local_name'] && WPST_SEO_Tools::parse_import( '{"a":1}' ) instanceof WP_Error, 'Settings import accepts only export files' );

// Quick edit.
update_post_meta( 9101, 'rank_math_robots', array( 'index', 'nofollow' ) );
WPST_SEO_Admin_List::apply( 9101, array( 'title' => 'QE title', 'desc' => '', 'noindex' => '1' ) );
wpst_assert( 'QE title' === get_post_meta( 9101, 'rank_math_title', true ) && '' === get_post_meta( 9101, 'rank_math_description', true ) && array( 'noindex', 'nofollow' ) === get_post_meta( 9101, 'rank_math_robots', true ), 'Quick edit saves title, clears description and sets noindex' );
WPST_SEO_Admin_List::apply( 9101, array( 'title' => '', 'desc' => 'D' ) );
wpst_assert( array( 'nofollow' ) === get_post_meta( 9101, 'rank_math_robots', true ) && '' === get_post_meta( 9101, 'rank_math_title', true ), 'Quick edit removes noindex and keeps other directives' );
$col = ( new WPST_SEO_Admin_List( $seo ) )->column_html( 9101 );
wpst_assert( str_contains( $col, 'data-desc="D"' ) && str_contains( $col, 'data-noindex="0"' ), 'SEO column carries raw values for quick edit' );
delete_post_meta( 9101, 'rank_math_robots' );

// Last Modified skips its own JSON-LD while the SEO graph is active.
WPST_SEO_Schema::$active = true;
wpst_assert( '' === ( new WPST_Last_Modified() )->output_schema_json_ld( $wpst_mock_posts[9101] ), 'Last Modified schema is skipped while the SEO graph is active' );
WPST_SEO_Schema::$active = false;
delete_option( WPST_SEO::OPTION );

echo "\n=== 14. Output Buffers And Partial Plugin Folders Never Fatal ===\n";
$wpst_pic_html = '<!doctype html><html><body><p>x</p></body></html>';
ob_start();
ob_start( array( $img_opt, 'picture_buffer_callback' ) );
echo $wpst_pic_html;
$wpst_pic_out = '';
try {
	ob_end_flush();
	$wpst_pic_ok = true;
} catch ( Throwable $e ) {
	$wpst_pic_ok = false;
	$wpst_pic_out = $e->getMessage();
}
ob_end_clean();
wpst_assert( $wpst_pic_ok, 'Standalone <picture> output buffer accepts PHP\'s (buffer, phase) callback arguments' . ( '' !== $wpst_pic_out ? ' -> ' . $wpst_pic_out : '' ) );
$wpst_bad_cache = new class() extends WPST_Page_Cache {
	public function is_cacheable_request( ?string $request_uri = null ): bool { throw new RuntimeException( 'boom' ); }
};
$wpst_bad_opt = new WPST_HTML_Optimizer( $wpst_bad_cache, null, null );
wpst_assert( $wpst_pic_html === $wpst_bad_opt->process_buffer( $wpst_pic_html ), 'Page buffer serves the untouched HTML when optimisation or caching throws' );
$wpst_partial_loader = ( new ReflectionClass( 'WPST_Loader' ) )->newInstanceWithoutConstructor();
wpst_assert( false === $wpst_partial_loader->require_files( 'demo', array( 'includes/modules/does-not-exist.php' ) ) && isset( $wpst_partial_loader->missing_files['demo'] ), 'Loader skips a module whose files are missing instead of fataling' );
wpst_assert( true === $wpst_partial_loader->require_files( 'demo2', array( 'includes/class-wpst-installer.php' ) ), 'Loader loads a module whose files are all present' );

echo "\n=== 15. Latent Issue Fixes (1.4.13) ===\n";
$lf_root = $tmp_env . '/lf';
@mkdir( $lf_root . '/content/cache/wpst-cache/example.com/old-post', 0755, true );
$lf_pc = new WPST_Page_Cache( $lf_root . '/content/cache/wpst-cache' );

// 1. Performance module switched off: the static cache is taken down, not left serving stale pages.
file_put_contents( $lf_root . '/content/cache/wpst-cache/config.php', "<?php return array( 'page_cache' => true );" );
file_put_contents( $lf_root . '/content/cache/wpst-cache/config.json', '{"page_cache":true}' );
file_put_contents( $lf_root . '/content/advanced-cache.php', "<?php\ndefine( 'WPST_ADVANCED_CACHE', true );\n" );
file_put_contents( $lf_root . '/content/cache/wpst-cache/example.com/old-post/index-https.html', '<html></html>' );
file_put_contents( $lf_root . '/htaccess', "# BEGIN WP Super Toolkit Performance & Cache\nRewriteRule x y\n# END WP Super Toolkit Performance & Cache\n\n# BEGIN WordPress\nwp\n# END WordPress\n" );
$lf_pc->teardown( $lf_root . '/content', $lf_root . '/htaccess' );
wpst_assert( ! file_exists( $lf_root . '/content/cache/wpst-cache/config.php' ) && ! file_exists( $lf_root . '/content/cache/wpst-cache/config.json' ) && ! file_exists( $lf_root . '/content/advanced-cache.php' ), 'Module off: drop-in and its config are removed' );
wpst_assert( ! file_exists( $lf_root . '/content/cache/wpst-cache/example.com/old-post/index-https.html' ), 'Module off: cached pages are deleted' );
$lf_ht = (string) file_get_contents( $lf_root . '/htaccess' );
wpst_assert( ! str_contains( $lf_ht, 'WP Super Toolkit' ) && str_contains( $lf_ht, '# BEGIN WordPress' ), 'Module off: .htaccess static rules removed, WordPress block kept' );
file_put_contents( $lf_root . '/content/advanced-cache.php', "<?php\n// NitroPack drop-in\n" );
$lf_pc->teardown( $lf_root . '/content', $lf_root . '/htaccess' );
wpst_assert( str_contains( (string) file_get_contents( $lf_root . '/content/advanced-cache.php' ), 'NitroPack' ), 'Module off: another plugin\'s drop-in is never touched' );

// 5. Deploy refuses to overwrite another plugin's drop-in.
$lf_dep = $lf_pc->deploy_advanced_cache( $lf_root . '/content' );
wpst_assert( false === $lf_dep['ok'] && str_contains( (string) file_get_contents( $lf_root . '/content/advanced-cache.php' ), 'NitroPack' ), 'Saving page cache settings never overwrites NitroPack / WP Rocket advanced-cache.php' );
@unlink( $lf_root . '/content/advanced-cache.php' );
$lf_dep = $lf_pc->deploy_advanced_cache( $lf_root . '/content' );
wpst_assert( true === $lf_dep['ok'] && str_contains( (string) file_get_contents( $lf_root . '/content/advanced-cache.php' ), "'WPST_ADVANCED_CACHE'" ) && empty( glob( $lf_root . '/content/.wpst-tmp-*' ) ), 'Drop-in is written atomically (no temp file left behind)' );

// 13. Only this site's host gets cached.
$lf_host_bak = $_SERVER['HTTP_HOST'] ?? null;
$_SERVER['HTTP_HOST'] = 'evil.test';
wpst_assert( false === $lf_pc->store( '<html><body>x</body></html>', '/forged/' ) && ! is_dir( $lf_root . '/content/cache/wpst-cache/evil.test' ), 'A forged Host header gets no cache folder' );
$_SERVER['HTTP_HOST'] = 'example.com:443';
wpst_assert( false !== $lf_pc->store( '<html><body>x</body></html>', '/real/' ), 'The site\'s own host (port ignored) is cached' );
if ( null === $lf_host_bak ) { unset( $_SERVER['HTTP_HOST'] ); } else { $_SERVER['HTTP_HOST'] = $lf_host_bak; }

// 15. Security headers on Apache-served hits.
$lf_ht2 = $lf_pc->get_cache_dir_htaccess( array( 'always' => array( 'X-Frame-Options' => 'SAMEORIGIN' ), 'https' => array( 'Strict-Transport-Security' => 'max-age=31536000"; evil' ) ) );
wpst_assert( str_contains( $lf_ht2, 'Header set X-Frame-Options "SAMEORIGIN"' ) && str_contains( $lf_ht2, 'Header set Strict-Transport-Security "max-age=31536000\\"; evil"' ), 'Cache folder .htaccess sends the Security module headers on Apache hits, quotes escaped' );
wpst_assert( ! str_contains( $lf_pc->get_cache_dir_htaccess(), 'Security headers' ), 'No header block without security headers' );

// 4. Old URL purged when a published post is unpublished or its slug changes.
@mkdir( $lf_root . '/content/cache/wpst-cache/example.com/secret-post', 0755, true );
file_put_contents( $lf_root . '/content/cache/wpst-cache/example.com/secret-post/index-https.html', '<html></html>' );
$lf_before = (object) array( 'ID' => 901, 'post_name' => 'secret-post', 'post_status' => 'publish', 'post_type' => 'post' );
$lf_after  = (object) array( 'ID' => 901, 'post_name' => 'secret-post', 'post_status' => 'private', 'post_type' => 'post' );
$lf_pc->on_post_updated_purge_old_url( 901, $lf_after, $lf_before );
wpst_assert( ! file_exists( $lf_root . '/content/cache/wpst-cache/example.com/secret-post/index-https.html' ), 'Published post made private: its cached page is purged' );
@mkdir( $lf_root . '/content/cache/wpst-cache/example.com/old-slug', 0755, true );
file_put_contents( $lf_root . '/content/cache/wpst-cache/example.com/old-slug/index-https.html', '<html></html>' );
$lf_pc->on_post_updated_purge_old_url( 902, (object) array( 'ID' => 902, 'post_name' => 'new-slug', 'post_status' => 'publish' ), (object) array( 'ID' => 902, 'post_name' => 'old-slug', 'post_status' => 'publish' ) );
wpst_assert( ! file_exists( $lf_root . '/content/cache/wpst-cache/example.com/old-slug/index-https.html' ), 'Slug change: the old URL\'s cached page is purged (so the slug 301 can run)' );
@mkdir( $lf_root . '/content/cache/wpst-cache/example.com/moved', 0755, true );
file_put_contents( $lf_root . '/content/cache/wpst-cache/example.com/moved/index-https.html', '<html></html>' );
$lf_pc->on_redirect_saved( array( 'url' => '/moved/', 'regex' => 0 ) );
wpst_assert( ! file_exists( $lf_root . '/content/cache/wpst-cache/example.com/moved/index-https.html' ), 'New redirect: the cached copy of its source URL is purged' );

// 7. WooCommerce stock / sale changes purge the product (parent of a variation).
$wpst_mock_posts[950] = (object) array( 'ID' => 950, 'post_name' => 'hoodie', 'post_status' => 'publish', 'post_type' => 'post' );
@mkdir( $lf_root . '/content/cache/wpst-cache/example.com/hoodie', 0755, true );
file_put_contents( $lf_root . '/content/cache/wpst-cache/example.com/hoodie/index-https.html', '<html></html>' );
$lf_variation = new class() { public function get_id() { return 951; } public function get_parent_id() { return 950; } };
$lf_pc->on_wc_product_changed( $lf_variation );
wpst_assert( ! file_exists( $lf_root . '/content/cache/wpst-cache/example.com/hoodie/index-https.html' ), 'Variation stock change purges the parent product page' );
file_put_contents( $lf_root . '/content/cache/wpst-cache/example.com/hoodie/index-https.html', '<html></html>' );
$lf_pc->on_wc_products_changed( array( 950 ) );
wpst_assert( file_exists( $lf_root . '/content/cache/wpst-cache/example.com/hoodie/index-https.html' ), 'A product is purged once per request even when several stock hooks fire' );
unset( $wpst_mock_posts[950] );

// 6. A huge inline script must not blank the page.
$lf_big  = '<html><head><style>.a{color:red}</style></head><body><p class="a">Hi</p><script>var d=' . json_encode( str_repeat( 'abc<def ', 400000 ) ) . ";\n// comment\nvar e=1;</script></body></html>";
$lf_lim  = ini_get( 'pcre.backtrack_limit' );
ini_set( 'pcre.backtrack_limit', '1000000' );
$lf_min  = $html_opt->minify_html( $lf_big );
wpst_assert( $lf_big === $lf_min, 'Minify HTML leaves a page with a >3MB inline script untouched instead of returning an empty page' );
$lf_opt  = $html_opt->optimize_js( $lf_big, array( 'defer_js' => true, 'delay_js' => true ), 'https://example.com', ABSPATH );
wpst_assert( '' !== $lf_opt && str_contains( $lf_opt, '<p class="a">Hi</p>' ), 'JS optimisation hands back the page when PCRE gives up' );
$lf_threw = false;
try { $html_opt->extract_used_selectors( str_repeat( '<div class="x">', 10 ) . str_repeat( 'y', 10 ) ); } catch ( RuntimeException $e ) { $lf_threw = true; }
wpst_assert( ! $lf_threw, 'RUCSS selector scan works on a normal page' );
ini_set( 'pcre.backtrack_limit', (string) $lf_lim );
$lf_buf = $html_opt->process_buffer( $lf_big );
wpst_assert( str_contains( $lf_buf, '<p class="a">Hi</p>' ) && str_contains( $lf_buf, 'var e=1' ), 'Page buffer serves a page with a huge inline script intact' );

// 3. [code_snippet] only shows content snippets.
$lf_php  = $sn_db->save_snippet( array( 'name' => 'Secret PHP', 'code' => '$api_key = "SECRET-123"; function wpst_lf_once() {}', 'scope' => 'global', 'active' => true ) );
$lf_html = $sn_db->save_snippet( array( 'name' => 'Banner', 'code' => '<b>Sale</b> <?php echo 1 + 1; ?>', 'scope' => 'content', 'active' => true ) );
wpst_assert( '' === $sn_exec->render_shortcode( array( 'id' => (string) $lf_php['id'] ) ), 'Shortcode never prints the source of a PHP snippet' );
wpst_assert( '' === $sn_exec->render_shortcode( array( 'id' => (string) $lf_php['id'], 'php' => '1' ) ), 'Shortcode never runs a functions snippet a second time' );
wpst_assert( str_contains( $sn_exec->render_shortcode( array( 'id' => (string) $lf_html['id'] ) ), '<b>Sale</b>' ), 'Shortcode shows a content snippet' );
wpst_assert( '<b>Sale</b> 2' === trim( $sn_exec->render_shortcode( array( 'id' => (string) $lf_html['id'], 'php' => '1' ) ) ), 'Shortcode with php=1 evaluates a content snippet as a template' );
$sn_db->delete_snippet( (int) $lf_php['id'] );
$lf_html_id = (int) $lf_html['id'];
$sn_db->delete_snippet( $lf_html_id );

// 12. Non-ASCII redirect sources typed as-is match the percent-encoded request.
$lf_rd = $rd_db->save_item( array( 'url' => '/关于我们/', 'action_type' => 'url', 'action_code' => 301, 'action_data' => array( 'url' => '/about/' ), 'match_type' => 'url', 'group_id' => 1 ) );
$lf_m  = $rd_engine->match_request( '/' . rawurlencode( '关于我们' ) . '/' );
wpst_assert( null !== $lf_m && '/about/' === $lf_m['target'], 'Redirect saved as /关于我们/ matches the browser\'s percent-encoded request' );
$lf_rd2 = $rd_db->save_item( array( 'url' => '/' . rawurlencode( '产品' ) . '/', 'action_type' => 'url', 'action_code' => 301, 'action_data' => array( 'url' => '/products/' ), 'match_type' => 'url', 'group_id' => 1 ) );
$lf_m2  = $rd_engine->match_request( '/' . rawurlencode( '产品' ) . '/' );
wpst_assert( null !== $lf_m2 && '/products/' === $lf_m2['target'], 'Redirect saved percent-encoded still matches' );
$lf_rd3 = $rd_db->save_item( array( 'url' => '^/新闻/(.*)$', 'regex' => true, 'action_type' => 'url', 'action_code' => 301, 'action_data' => array( 'url' => '/news/$1' ), 'match_type' => 'url', 'group_id' => 1, 'match_data' => array( 'source' => array( 'flag_query' => 'ignore' ) ) ) );
$lf_m3  = $rd_engine->match_request( '/' . rawurlencode( '新闻' ) . '/hello' );
wpst_assert( null !== $lf_m3 && '/news/hello' === $lf_m3['target'], 'Regex redirect with Chinese characters matches the encoded request' );
$rd_db->bulk_items( 'delete', array( (int) $lf_rd['id'], (int) $lf_rd2['id'], (int) $lf_rd3['id'] ) );

// 11. Scheduled DB cleanup keeps recent trash and live auto-drafts.
$wpdb->insert( $wpdb->posts, array( 'post_title' => 'Fresh trash', 'post_type' => 'post', 'post_status' => 'trash' ) );
$lf_fresh = (int) $wpdb->insert_id;
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $lf_fresh, 'meta_key' => '_wp_trash_meta_time', 'meta_value' => (string) ( time() - 3600 ) ) );
$wpdb->insert( $wpdb->posts, array( 'post_title' => 'Old trash', 'post_type' => 'post', 'post_status' => 'trash' ) );
$lf_old = (int) $wpdb->insert_id;
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $lf_old, 'meta_key' => '_wp_trash_meta_time', 'meta_value' => (string) ( time() - 30 * 86400 ) ) );
$wpdb->insert( $wpdb->posts, array( 'post_title' => '', 'post_type' => 'post', 'post_status' => 'auto-draft', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 600 ) ) );
$lf_live = (int) $wpdb->insert_id;
$wpdb->insert( $wpdb->posts, array( 'post_title' => '', 'post_type' => 'post', 'post_status' => 'auto-draft', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3 * 86400 ) ) );
$lf_stale = (int) $wpdb->insert_id;
$db_cleaner->clean( array( 'auto_drafts', 'trashed_posts' ), WPST_DB_Cleaner::SCHEDULED_TRASH_MIN_AGE_DAYS );
$lf_left = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM wp_posts WHERE ID IN ({$lf_fresh},{$lf_old},{$lf_live},{$lf_stale})" ) );
wpst_assert( in_array( $lf_fresh, $lf_left, true ) && ! in_array( $lf_old, $lf_left, true ), 'Scheduled cleanup keeps posts trashed in the last 7 days, removes older trash' );
wpst_assert( in_array( $lf_live, $lf_left, true ) && ! in_array( $lf_stale, $lf_left, true ), 'Auto-drafts younger than a day (posts being written) are kept' );
$db_cleaner->clean( array( 'trashed_posts' ) );
wpst_assert( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_posts WHERE ID = {$lf_fresh}" ), 'Manual "empty trash" still removes everything in the trash' );

// 14. Defaults are seeded once per version.
update_option( 'wpst_defaults_seeded', '' );
delete_option( 'wpst_antispam_settings' );
WPST_Installer::maybe_seed_default_options();
wpst_assert( WPST_VERSION === get_option( 'wpst_defaults_seeded' ) && is_array( get_option( 'wpst_antispam_settings' ) ), 'Defaults are seeded and the version is recorded' );
delete_option( 'wpst_antispam_settings' );
WPST_Installer::maybe_seed_default_options();
wpst_assert( false === get_option( 'wpst_antispam_settings', false ), 'Later requests of the same version skip seeding' );
WPST_Installer::seed_default_options();
delete_option( 'wpst_defaults_seeded' );

// 2. Partial plugin folder: sub-files a module loads later are checked too.
wpst_assert( false === $wpst_partial_loader->require_files( 'demo3', array( 'includes/class-wpst-installer.php' ), array( 'includes/modules/seo/missing-sub.php' ) ) && in_array( 'includes/modules/seo/missing-sub.php', $wpst_partial_loader->missing_files['demo3'], true ), 'Loader also checks files a module loads later (SEO sub-classes, compat shims)' );
wpst_assert( array( 'admin/views/nope.php' ) === WPST_Admin::missing_files( array( 'admin/views/dashboard.php', 'admin/views/nope.php' ) ), 'Admin page lists missing files instead of fataling' );

$wpst_clean = WPST_Admin::sanitize_settings(
	array( 'page_cache' => 'false', 'cache_lifespan_hrs' => '12', 'excluded_urls' => "/cart/*\n<b>/x</b>", 'cdn_cname' => '<script>x</script>cdn.example.com', 'bogus' => 'drop', 'Bad Key' => 1, 'kept_old' => 'a<b>' ),
	array( 'page_cache' => true, 'cache_lifespan_hrs' => 10, 'excluded_urls' => '', 'cdn_cname' => '' ),
	array( 'kept_old' => '' )
);
wpst_assert( false === $wpst_clean['page_cache'] && 12 === $wpst_clean['cache_lifespan_hrs'] && ! isset( $wpst_clean['bogus'] ) && ! isset( $wpst_clean['Bad Key'] ) && false === strpos( $wpst_clean['cdn_cname'], '<' ) && 'a' === $wpst_clean['kept_old'] && false !== strpos( $wpst_clean['excluded_urls'], "\n" ), 'Settings are whitelisted against the defaults and cleaned per type' );

// 10. Downloaded package must match the SHA-256 GitHub published.
$lf_zip = $tmp_env . '/pkg.zip';
file_put_contents( $lf_zip, 'zip-bytes' );
wpst_assert( $lf_zip === WPST_GitHub_Updater::verify_download( $lf_zip, hash( 'sha256', 'zip-bytes' ) ), 'Package with the published SHA-256 is accepted' );
$lf_bad = WPST_GitHub_Updater::verify_download( $lf_zip, str_repeat( '0', 64 ) );
wpst_assert( is_wp_error( $lf_bad ) && ! file_exists( $lf_zip ), 'Package with a different SHA-256 is rejected and deleted' );


echo "\n=== 13. Admin Pages Render With Modules Switched Off ===\n";
// Run in a fresh PHP process so module class files that this suite already loaded are really absent.
$wpst_child_out = array();
exec( 'WPST_ADMIN_RENDER_ONLY=1 ' . escapeshellarg( PHP_BINARY ) . ' -d error_reporting=E_ALL -d display_errors=1 ' . escapeshellarg( __FILE__ ) . ' 2>&1', $wpst_child_out );
$wpst_child_res = json_decode( (string) end( $wpst_child_out ), true );
wpst_assert( is_array( $wpst_child_res ) && count( $wpst_child_res ) >= 8, 'Admin render check ran in a clean process' . ( is_array( $wpst_child_res ) ? '' : ' -> ' . implode( ' | ', array_slice( $wpst_child_out, -5 ) ) ) );
foreach ( (array) $wpst_child_res as $wpst_page => $wpst_problem ) {
	wpst_assert( '' === $wpst_problem, "Admin page {$wpst_page} renders with every module off (module classes not loaded)" . ( '' !== $wpst_problem ? ' -> ' . $wpst_problem : '' ) );
}
foreach ( wpst_admin_render_check() as $wpst_page => $wpst_problem ) {
	wpst_assert( '' === $wpst_problem, "Admin page {$wpst_page} renders with every module off (module classes loaded)" . ( '' !== $wpst_problem ? ' -> ' . $wpst_problem : '' ) );
}

echo "\n=== 16. Self-Host Google Fonts ===\n";
$gf_dir = $tmp_env . '/wp-content/uploads/wpst-fonts';
$gf_url = 'https://example.com/wp-content/uploads/wpst-fonts';
$gf     = new WPST_Google_Fonts( null, $gf_dir, $gf_url );
delete_option( WPST_Google_Fonts::OPTION );

$gf_remote = 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;700&display=swap';
wpst_assert( $gf_remote === WPST_Google_Fonts::normalize_css_url( '//fonts.googleapis.com/css2?family=Roboto:wght@400;700&amp;display=swap' ), 'Google CSS URL: protocol-relative and &amp; are normalized' );
wpst_assert( null === WPST_Google_Fonts::normalize_css_url( 'https://evil.test/css2?family=Roboto' ) && null === WPST_Google_Fonts::normalize_css_url( 'https://fonts.googleapis.com/' ) && null === WPST_Google_Fonts::normalize_css_url( 'https://fonts.googleapis.com.evil.test/css?family=x' ), 'Non-Google or non-stylesheet URLs are not treated as Google Fonts' );
wpst_assert( null === WPST_Google_Fonts::normalize_font_url( 'https://evil.test/s/roboto/v30/a.woff2' ) && null !== WPST_Google_Fonts::normalize_font_url( '//fonts.gstatic.com/s/roboto/v30/a.woff2' ), 'Font downloads are limited to fonts.gstatic.com' );
$gf_disp = WPST_Google_Fonts::ensure_font_display( "@font-face{font-family:'A';src:url(a.woff2)}@font-face{font-family:'B';font-display:block;src:url(b.woff2)}" );
wpst_assert( 2 === substr_count( $gf_disp, 'font-display: swap' ) && ! str_contains( $gf_disp, 'block' ), 'font-display: swap is added or replaces another value in every @font-face' );

$gf_page = '<html><head><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
	. '<link rel="stylesheet" id="gf-css" href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;700&amp;display=swap" media="all">'
	. '<style>@import url("https://fonts.googleapis.com/css2?family=Roboto:wght@400;700&display=swap");body{font-family:Roboto}</style></head><body>x</body></html>';
$gf_first = $gf->rewrite_html( $gf_page );
$gf_state = $gf->get_state();
wpst_assert( $gf_first === $gf_page, 'Before download the page keeps the Google URLs and hints untouched' );
wpst_assert( array( $gf_remote ) === $gf_state['queue']['css'], 'Unknown Google stylesheet is queued once for background download (link + @import deduplicated)' );

$gf_css_body = "/* latin */\n@font-face {\n  font-family: 'Roboto';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/roboto/v30/KFOmCnqEu92Fr1Mu4mxK.woff2) format('woff2');\n  unicode-range: U+0000-00FF;\n}\n@font-face {\n  font-family: 'Roboto';\n  font-weight: 700;\n  font-display: block;\n  src: url(https://fonts.gstatic.com/s/roboto/v30/KFOlCnqEu92Fr1MmWUlfBBc4.woff2) format('woff2');\n}\n";
$wpst_mock_http_queue   = array();
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => $gf_css_body );
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => 'WOFF2-A' );
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => 'WOFF2-B' );
$gf_run = $gf->run_queue();
$gf_local_css = $gf_dir . '/css/' . WPST_Google_Fonts::css_file_name( $gf_remote );
wpst_assert( 1 === $gf_run['ok'] && 0 === $gf_run['failed'] && is_file( $gf_local_css ), 'Background job downloads the stylesheet and writes a local copy' );
$gf_local_body = (string) @file_get_contents( $gf_local_css );
wpst_assert( 2 === substr_count( $gf_local_body, 'url(../fonts/roboto-' ) && ! str_contains( $gf_local_body, 'fonts.gstatic.com/s/' ) && 2 === substr_count( $gf_local_body, 'font-display: swap' ), 'Local CSS points at local woff2 files and forces font-display: swap' );
wpst_assert( 2 === count( glob( $gf_dir . '/fonts/*.woff2' ) ?: array() ) && is_file( $gf_dir . '/.htaccess' ) && str_contains( (string) file_get_contents( $gf_dir . '/.htaccess' ), 'Access-Control-Allow-Origin' ), 'Font files are stored with a CORS .htaccess for CDN use' );

$gf_second = $gf->rewrite_html( $gf_page );
wpst_assert( str_contains( $gf_second, 'href="' . $gf_url . '/css/' . WPST_Google_Fonts::css_file_name( $gf_remote ) . '"' ) && str_contains( $gf_second, 'id="gf-css"' ) && str_contains( $gf_second, 'media="all"' ), 'Google <link> is rewritten to the local stylesheet, other attributes kept' );
wpst_assert( str_contains( $gf_second, '@import url("' . $gf_url . '/css/' ) && ! str_contains( $gf_second, 'fonts.googleapis.com' ) && ! str_contains( $gf_second, 'fonts.gstatic.com' ), 'Inline @import is rewritten and preconnect hints to Google hosts are removed' );

// Font preload hints and inline @font-face pointing at fonts.gstatic.com use the local files too.
$gf_inline = '<html><head><link rel="preload" as="font" href="https://fonts.gstatic.com/s/roboto/v30/KFOmCnqEu92Fr1Mu4mxK.woff2" crossorigin><style>@font-face{font-family:R;src:url(https://fonts.gstatic.com/s/roboto/v30/KFOmCnqEu92Fr1Mu4mxK.woff2) format("woff2")}</style></head></html>';
$gf_inline_out = $gf->rewrite_html( $gf_inline );
wpst_assert( 2 === substr_count( $gf_inline_out, $gf_url . '/fonts/roboto-' ) && str_contains( $gf_inline_out, 'font-display: swap' ), 'Font preload links and inline @font-face src use the local font file' );

// A failed font download never produces a half-local stylesheet; it backs off and keeps Google's URL.
$gf_bad = 'https://fonts.googleapis.com/css?family=Lato';
$gf->enqueue( array( $gf_bad ) );
$wpst_mock_http_queue   = array();
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => "@font-face{font-family:Lato;src:url(https://fonts.gstatic.com/s/lato/v24/a.woff2) format('woff2'),url(https://fonts.gstatic.com/s/lato/v24/b.woff2) format('woff2')}" );
$wpst_mock_http_queue[] = array( 'code' => 200, 'body' => 'LATO-A' );
$wpst_mock_http_queue[] = array( 'code' => 503, 'body' => '' );
$gf_run2  = $gf->run_queue();
$gf_state = $gf->get_state();
wpst_assert( 0 === $gf_run2['ok'] && 1 === $gf_run2['failed'] && ! is_file( $gf_dir . '/css/' . WPST_Google_Fonts::css_file_name( $gf_bad ) ), 'Stylesheet is not used when one of its fonts fails to download' );
wpst_assert( isset( $gf_state['failed'][ $gf_bad ] ) && $gf_state['failed'][ $gf_bad ]['next'] > time() && 0 === $gf->enqueue( array( $gf_bad ) ), 'Failed stylesheet waits out a back-off before being queued again' );
$gf_bad_page = '<html><head><link rel="preconnect" href="https://fonts.gstatic.com"><link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Lato"></head></html>';
wpst_assert( $gf_bad_page === $gf->rewrite_html( $gf_bad_page ), 'Page keeps the Google URL and its preconnect while the local copy is missing' );
$wpst_mock_http_queue = array( array( 'code' => 200, 'body' => '@font-face{src:url(https://evil.test/x.woff2)}' ) );
wpst_assert( '' !== $gf->download_css( 'https://fonts.googleapis.com/css?family=Evil' ) && ! is_file( $gf_dir . '/css/' . WPST_Google_Fonts::css_file_name( 'https://fonts.googleapis.com/css?family=Evil' ) ), 'Stylesheet referencing a non-Google font host is rejected' );
$wpst_mock_http_queue = array( new WP_Error( 'http_request_failed', 'timeout' ) );
wpst_assert( str_contains( $gf->download_css( 'https://fonts.googleapis.com/css?family=Timeout' ), 'timeout' ), 'Network errors are reported, nothing written' );

// Pipeline: optimizer runs it only when the setting is on, and also drops its own Google hints.
$gf_saved_perf = get_option( 'wpst_performance_settings' );
update_option( 'wpst_performance_settings', array( 'self_host_google_fonts' => true, 'dns_prefetch' => 'fonts.googleapis.com' ) );
$gf_pc  = new WPST_Page_Cache();
$gf_opt = new WPST_HTML_Optimizer( $gf_pc, null, new WPST_Preloader( $gf_pc ) );
$gf_opt->set_google_fonts( $gf );
$gf_opt_out = $gf_opt->optimize_html( $gf_page, array( 'site_url' => 'https://example.com', 'abspath' => ABSPATH ) );
wpst_assert( str_contains( $gf_opt_out, $gf_url . '/css/' ) && ! str_contains( $gf_opt_out, 'fonts.googleapis.com' ), 'HTML optimizer self-hosts Google Fonts and drops the configured Google dns-prefetch' );
update_option( 'wpst_performance_settings', array( 'self_host_google_fonts' => false ) );
wpst_assert( str_contains( $gf_opt->optimize_html( $gf_page, array( 'site_url' => 'https://example.com', 'abspath' => ABSPATH ) ), 'https://fonts.googleapis.com/css2' ), 'With the setting off the page is left on Google Fonts' );
update_option( 'wpst_performance_settings', $gf_saved_perf );

// Clear removes every local copy so pages fall back to Google.
wpst_assert( $gf->clear() >= 3 && null === $gf->local_css_url( $gf_remote ) && array() === $gf->get_state()['queue']['css'], 'Clearing deletes the local fonts and the queue' );
$wpst_mock_http_queue = array();


// WordPress bloat trimming (Dashicons, jQuery Migrate, oEmbed, revisions).
echo "\n--- WordPress bloat trimming ---\n";
wpst_assert( WPST_Bloat::should_dequeue_dashicons( false ) && ! WPST_Bloat::should_dequeue_dashicons( true ), 'Dashicons are dropped only for logged-out visitors' );
$bl_scripts = (object) array( 'registered' => array( 'jquery' => (object) array( 'deps' => array( 'jquery-core', 'jquery-migrate' ) ) ) );
wpst_assert( WPST_Bloat::strip_migrate_dependency( $bl_scripts ) && array( 'jquery-core' ) === $bl_scripts->registered['jquery']->deps, 'jQuery Migrate is removed from the jquery handle, jquery-core stays' );
wpst_assert( ! WPST_Bloat::strip_migrate_dependency( $bl_scripts ) && ! WPST_Bloat::strip_migrate_dependency( (object) array( 'registered' => array() ) ), 'Stripping jQuery Migrate is a no-op when it is absent or jquery is not registered' );
wpst_assert( null === WPST_Bloat::revision_limit( array() ) && null === WPST_Bloat::revision_limit( array( 'post_revisions_limit' => '' ) ) && null === WPST_Bloat::revision_limit( array( 'post_revisions_limit' => '0' ) ) && 5 === WPST_Bloat::revision_limit( array( 'post_revisions_limit' => '5' ) ), 'Revision limit: empty/0 leaves WordPress in charge, a number caps it' );
$bl_saved_perf = get_option( 'wpst_performance_settings' );
$bl = new WPST_Bloat();
update_option( 'wpst_performance_settings', array( 'post_revisions_limit' => '3' ) );
wpst_assert( 3 === $bl->filter_revisions_to_keep( -1 ) && 2 === $bl->filter_revisions_to_keep( 2 ) && 0 === $bl->filter_revisions_to_keep( 0 ), 'Revision cap applies to unlimited, never raises a lower limit, keeps revisions off when disabled' );
update_option( 'wpst_performance_settings', array( 'post_revisions_limit' => '' ) );
wpst_assert( -1 === $bl->filter_revisions_to_keep( -1 ), 'No revision cap configured: WordPress value is returned unchanged' );
update_option( 'wpst_performance_settings', $bl_saved_perf );
$bl_rules = array( '(.?.+?)/embed/?$' => 'index.php?pagename=$matches[1]&embed=true', '(.?.+?)/?$' => 'index.php?pagename=$matches[1]' );
wpst_assert( array( '(.?.+?)/?$' => 'index.php?pagename=$matches[1]' ) === $bl->remove_embed_rewrites( $bl_rules ), 'oEmbed: /embed/ rewrite rules are removed, other rules kept' );

echo "\n=== 17. Host Google Analytics Locally ===\n";
$ga_dir = $tmp_env . '/wp-content/uploads/wpst-analytics';
$ga_url = 'https://example.com/wp-content/uploads/wpst-analytics';
$ga     = new WPST_Local_Analytics( null, $ga_dir, $ga_url );
delete_option( WPST_Local_Analytics::OPTION );

wpst_assert( 'G-AB12CD34EF' === WPST_Local_Analytics::normalize_id( ' g-ab12cd34ef ' ) && null === WPST_Local_Analytics::normalize_id( 'UA-12345-1' ) && null === WPST_Local_Analytics::normalize_id( 'G-"><script>' ), 'Tracking ID: GA4 G- IDs are upper-cased, anything else is rejected' );
$ga_clean = WPST_Local_Analytics::sanitize( array( 'ga_tracking_id' => 'g-abc123', 'ga_position' => 'sidebar', 'ga_script_type' => 'evil', 'local_analytics' => 1, 'minify_html' => true ) );
wpst_assert( 'G-ABC123' === $ga_clean['ga_tracking_id'] && 'header' === $ga_clean['ga_position'] && 'gtag' === $ga_clean['ga_script_type'] && true === $ga_clean['local_analytics'] && true === $ga_clean['minify_html'], 'Settings sanitizer whitelists position / script type and leaves other performance keys alone' );

$ga->set_settings( array( 'local_analytics' => false, 'ga_tracking_id' => 'G-ABC123' ) );
wpst_assert( '' === $ga->tracking_code(), 'Feature off: no tracking code' );
$ga->set_settings( array( 'local_analytics' => true, 'ga_tracking_id' => 'nope' ) );
wpst_assert( '' === $ga->tracking_code(), 'Invalid tracking ID: no tracking code' );

$ga->set_settings( array( 'local_analytics' => true, 'ga_tracking_id' => 'G-ABC123', 'ga_track_admins' => true ) );
$ga_code = $ga->tracking_code();
wpst_assert( str_contains( $ga_code, 'src="https://www.googletagmanager.com/gtag/js?id=G-ABC123"' ) && str_contains( $ga_code, 'gtag("config","G-ABC123")' ), 'Before the first download the page falls back to Google\'s gtag.js URL' );

$ga_body = '(function(){var data={};window.dataLayer=window.dataLayer||[];' . str_repeat( '/*gtag*/', 300 ) . '})();';
$wpst_mock_http_queue = array( array( 'code' => 200, 'body' => $ga_body ) );
$ga_res = $ga->refresh();
$ga_file = $ga_dir . '/gtag-gabc123.min.js';
wpst_assert( $ga_res['ok'] && is_file( $ga_file ) && $ga_body === file_get_contents( $ga_file ), 'Refresh downloads gtag.js to uploads/wpst-analytics/*.min.js' );
$ga_code = $ga->tracking_code();
wpst_assert( str_contains( $ga_code, 'src="' . $ga_url . '/gtag-gabc123.min.js?id=G-ABC123&amp;ver=' ) && ! str_contains( $ga_code, 'googletagmanager.com' ) && str_contains( $ga_code, 'id="wpst-analytics-config"' ), 'With a local copy the tracking code loads gtag.js from this site' );

$wpst_mock_http_queue = array( array( 'code' => 200, 'body' => '<!DOCTYPE html><html>' . str_repeat( 'x', 2000 ) . '</html>' ) );
$ga_res = $ga->refresh();
wpst_assert( ! $ga_res['ok'] && $ga_body === file_get_contents( $ga_file ) && '' !== $ga->get_state()['error'], 'A bad response (HTML error page) is rejected and the previous local copy is kept' );
$wpst_mock_http_queue = array( new WP_Error( 'http_request_failed', 'timeout' ) );
wpst_assert( ! $ga->refresh()['ok'] && is_file( $ga_file ), 'A network failure keeps the previous local copy' );

$ga->set_settings( array( 'local_analytics' => true, 'ga_tracking_id' => 'G-NEW999', 'ga_track_admins' => true ) );
wpst_assert( str_contains( $ga->tracking_code(), 'googletagmanager.com/gtag/js?id=G-NEW999' ), 'Changing the ID falls back to Google until the new ID is downloaded' );
$wpst_mock_http_queue = array( array( 'code' => 200, 'body' => $ga_body ) );
$ga->refresh();
wpst_assert( is_file( $ga_dir . '/gtag-gnew999.min.js' ) && ! is_file( $ga_file ), 'Downloading a new ID removes the copy of the old ID' );

$ga->set_settings( array( 'local_analytics' => true, 'ga_tracking_id' => 'G-NEW999', 'ga_script_type' => 'minimal', 'ga_position' => 'footer', 'ga_track_admins' => true ) );
$ga_min = $ga->tracking_code();
wpst_assert( str_contains( $ga_min, 'includes/modules/performance/assets/wpst-ga4-minimal.min.js' ) && str_contains( $ga_min, 'data-ga-id="G-NEW999"' ) && str_contains( $ga_min, 'data-wpst-no-delay' ) && ! str_contains( $ga_min, 'gtag(' ), 'Minimal type: bundled ~2 KB script with the ID as a data attribute, kept out of Delay JS' );
$ga_min_file = WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-ga4-minimal.min.js';
wpst_assert( is_file( $ga_min_file ) && filesize( $ga_min_file ) < 4096 && str_contains( (string) file_get_contents( $ga_min_file ), 'google-analytics.com/g/collect' ), 'Minimal GA4 script ships with the plugin and stays under 4 KB' );
wpst_assert( 'footer' === $ga->config()['position'], 'Footer position is honoured' );

// Delay JS: both gtag tags are delayed together (or excluded together via the "wpst-analytics" keyword);
// the minimal script is never delayed.
$ga->set_settings( array( 'local_analytics' => true, 'ga_tracking_id' => 'G-NEW999', 'ga_track_admins' => true ) );
$ga_page  = '<html><head>' . $ga->tracking_code() . '</head><body>x' . $ga_min . '</body></html>';
$ga_opt   = new WPST_HTML_Optimizer( new WPST_Page_Cache(), null, null );
$ga_delay = $ga_opt->optimize_js( $ga_page, array( 'delay_js' => true, 'delay_js_exclude' => 'jquery.min.js' ), 'https://example.com', ABSPATH );
wpst_assert( 2 === substr_count( $ga_delay, '<script type="wpstlazyloadscript" id="wpst-analytics' ) && str_contains( $ga_delay, 'data-wpst-src="' . $ga_url . '/gtag-gnew999.min.js' ) && str_contains( $ga_delay, 'data-ga-id="G-NEW999"></script>' ) && ! str_contains( $ga_delay, 'type="wpstlazyloadscript" id="wpst-analytics" data-wpst-no-delay' ), 'Delay JS delays gtag.js and its config together, never the minimal script' );
$ga_excl = $ga_opt->optimize_js( $ga_page, array( 'delay_js' => true, 'delay_js_exclude' => 'wpst-analytics' ), 'https://example.com', ABSPATH );
wpst_assert( ! str_contains( $ga_excl, 'wpstlazyloadscript' ), 'Adding "wpst-analytics" to the Delay JS exclusions loads both gtag tags right away' );

wpst_assert( $ga->clear() >= 1 && ! is_file( $ga_dir . '/gtag-gnew999.min.js' ) && array( 'id' => '', 'last_ok' => 0, 'last_try' => 0, 'error' => '', 'bytes' => 0 ) === $ga->get_state(), 'Clearing deletes the local gtag.js and the stored state' );

echo "\n=== 18. Delay JS Scope / Idle Mode, Font Loading, External Assets ===\n";
$fp_opt = new WPST_HTML_Optimizer( new WPST_Page_Cache() );

// Delay JS: third-party only.
$fp_js_page = '<html><head></head><body>'
	. '<script src="https://example.com/wp-content/themes/t/app.js" id="app-js"></script>'
	. '<script src="https://www.example.com/wp-content/plugins/p/www.js"></script>'
	. '<script src="https://cdn.mysite.test/wp-content/plugins/p/cdn.js"></script>'
	. '<script src="https://www.googletagmanager.com/gtag/js?id=G-1" async></script>'
	. '<script>!function(f,b,e,v,n,t,s){t.src="https://connect.facebook.net/en_US/fbevents.js"}(window,document);fbq("init","1");</script>'
	. '<script>var siteLocal=1;</script>'
	. '<script id="chat-js-extra">var chatCfg={a:1};</script>'
	. '<script src="https://widget.chat.test/w.js" id="chat-js"></script>'
	. '<script src="/wp-includes/js/rel.js"></script>'
	. '</body></html>';
$fp_tp_settings = array( 'delay_js' => true, 'delay_js_timeout' => 10, 'delay_js_exclude' => '', 'delay_js_scope' => 'third_party', 'cdn_enabled' => true, 'cdn_cname' => 'cdn.mysite.test' );
$fp_tp = $fp_opt->optimize_js( $fp_js_page, $fp_tp_settings, 'https://example.com', ABSPATH );
wpst_assert( str_contains( $fp_tp, '<script src="https://example.com/wp-content/themes/t/app.js" id="app-js"></script>' ) && str_contains( $fp_tp, '<script src="https://www.example.com/wp-content/plugins/p/www.js">' ) && str_contains( $fp_tp, '<script src="https://cdn.mysite.test/wp-content/plugins/p/cdn.js">' ) && str_contains( $fp_tp, '<script src="/wp-includes/js/rel.js">' ), 'Third-party scope: site, www, CDN and relative scripts run normally' );
wpst_assert( str_contains( $fp_tp, 'data-wpst-src="https://www.googletagmanager.com/gtag/js?id=G-1"' ) && str_contains( $fp_tp, 'data-wpst-src="https://widget.chat.test/w.js"' ), 'Third-party scope: scripts from other domains are delayed' );
wpst_assert( (bool) preg_match( '#<script type="wpstlazyloadscript"[^>]*>!function\(f,b#', $fp_tp ) && str_contains( $fp_tp, '<script>var siteLocal=1;</script>' ), 'Third-party scope: known tracker snippets are delayed, other inline code is not' );
wpst_assert( (bool) preg_match( '#<script type="wpstlazyloadscript" id="chat-js-extra">#', $fp_tp ), 'Third-party scope: a delayed third-party handle takes its inline companion along' );
$fp_tp_excl = $fp_opt->optimize_js( $fp_js_page, array_merge( $fp_tp_settings, array( 'delay_js_exclude' => 'googletagmanager.com' ) ), 'https://example.com', ABSPATH );
wpst_assert( str_contains( $fp_tp_excl, '<script src="https://www.googletagmanager.com/gtag/js?id=G-1" async>' ), 'Third-party scope still honours the exclusion list' );
$fp_all = $fp_opt->optimize_js( $fp_js_page, array( 'delay_js' => true, 'delay_js_timeout' => 10, 'delay_js_exclude' => '' ), 'https://example.com', ABSPATH );
wpst_assert( str_contains( $fp_all, 'data-wpst-src="https://example.com/wp-content/themes/t/app.js"' ) && ! str_contains( $fp_all, 'requestIdleCallback' ) && str_contains( WPST_HTML_Optimizer::delay_js_attributes( array() ), 'data-idle="0"' ), 'Default scope still delays every script, interaction mode keeps the fallback timer' );
$fp_idle = $fp_opt->optimize_js( $fp_js_page, array( 'delay_js' => true, 'delay_js_timeout' => 10, 'delay_js_exclude' => '', 'delay_js_mode' => 'idle' ), 'https://example.com', ABSPATH );
wpst_assert( str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), 'requestIdleCallback' ) && str_contains( (string) file_get_contents( WPST_PLUGIN_DIR . 'includes/modules/performance/assets/wpst-delay-js.js' ), "window.addEventListener('load', idle)" ) && str_contains( WPST_HTML_Optimizer::delay_js_attributes( array( 'delay_js_mode' => 'idle' ) ), 'data-idle="1"' ), 'Idle mode starts delayed scripts once the page is loaded and the browser is idle' );

// Font display swap.
$fp_swap = WPST_Font_Optimizer::swap_font_display( "@font-face{font-family:'Inter';src:url(a.woff2)}@font-face{font-family:B;font-display:block;src:url(b.woff2)}@font-face{font-family:C;font-display:optional;src:url(c.woff2)}@font-face{font-family:'Font Awesome 6 Free';font-display:block;src:url(fa.woff2)}@font-face{font-family:dashicons;src:url(d.woff2)}" );
wpst_assert( 2 === substr_count( $fp_swap, 'font-display:swap' ) && str_contains( $fp_swap, 'font-display:optional' ) && str_contains( $fp_swap, "'Font Awesome 6 Free';font-display:block" ) && str_contains( $fp_swap, 'font-family:dashicons;src:url(d.woff2)}' ), 'font-display: swap is added / forced for text fonts, optional kept, icon fonts untouched' );
wpst_assert( '/wp-content/themes/t/fonts/a.woff2' === preg_replace( '#^https://example\.com#', '', (string) WPST_Font_Optimizer::resolve_url( '../t/./fonts/a.woff2', 'https://example.com/wp-content/themes/x/style.css' ) ) && null === WPST_Font_Optimizer::resolve_url( 'data:font/woff2;base64,AA', 'https://example.com/a.css' ), 'Relative CSS URLs resolve against the stylesheet, data: URLs are left alone' );

@mkdir( ABSPATH . 'wp-content/themes/t/fonts', 0755, true );
file_put_contents( ABSPATH . 'wp-content/themes/t/style.css', "@font-face{font-family:'Inter';font-style:normal;font-weight:700;src:url(fonts/inter-700.woff2) format('woff2')}\n@font-face{font-family:'Inter';font-style:normal;font-weight:400;src:url(fonts/inter-400.woff2) format('woff2'),url(fonts/inter-400.woff) format('woff')}\n@font-face{font-family:'Inter';font-style:italic;font-weight:400;src:url(fonts/inter-400i.woff2)}\n@font-face{font-family:'Font Awesome 6 Free';src:url(fonts/fa.woff2)}\nbody{background:url(img/bg.png)}" );
file_put_contents( ABSPATH . 'wp-content/themes/t/plain.css', 'body{color:red}' );
$fp_font_page = '<html><head><link rel="stylesheet" id="t-css" href="https://example.com/wp-content/themes/t/style.css?ver=1" media="all"><link rel="stylesheet" href="/wp-content/themes/t/plain.css"><style>@font-face{font-family:Lora;src:url(https://example.com/wp-content/uploads/lora.woff2) format("woff2")}</style></head><body>x</body></html>';
$fp_fonts   = new WPST_Font_Optimizer( WP_CONTENT_DIR . '/cache/wpst-min/css', 'https://example.com/wp-content/cache/wpst-min/css' );
$fp_fd      = $fp_fonts->apply_font_display( $fp_font_page, 'https://example.com', rtrim( ABSPATH, '/' ) );
wpst_assert( (bool) preg_match( '#<link rel="stylesheet" id="t-css" href="https://example\.com/wp-content/cache/wpst-min/css/[a-f0-9]{32}\.fd\.css" media="all">#', $fp_fd ) && str_contains( $fp_fd, 'href="/wp-content/themes/t/plain.css"' ) && str_contains( $fp_fd, 'font-family:Lora;src:url(https://example.com/wp-content/uploads/lora.woff2) format("woff2");font-display:swap}' ), 'Local stylesheet with @font-face is swapped via a cached copy; inline @font-face swapped; plain CSS untouched' );
$fp_copy = (string) @file_get_contents( WP_CONTENT_DIR . '/cache/wpst-min/css/' . ( preg_match( '#css/([a-f0-9]{32}\.fd\.css)#', $fp_fd, $fp_cm ) ? $fp_cm[1] : 'x' ) );
wpst_assert( str_contains( $fp_copy, 'url(/wp-content/themes/t/fonts/inter-400.woff2)' ) && str_contains( $fp_copy, 'url(/wp-content/themes/t/img/bg.png)' ) && 3 === substr_count( $fp_copy, 'font-display:swap' ), 'Swapped copy keeps working from its new folder (root-relative URLs) and skips the icon font' );
wpst_assert( $fp_fd === $fp_fonts->apply_font_display( $fp_font_page, 'https://example.com', rtrim( ABSPATH, '/' ) ), 'Second run reuses the cached copy' );

// Auto preload.
$fp_pre = $fp_fonts->detect_preload_fonts( $fp_font_page, 'https://example.com', rtrim( ABSPATH, '/' ), 5 );
wpst_assert( array( 'https://example.com/wp-content/uploads/lora.woff2', 'https://example.com/wp-content/themes/t/fonts/inter-400.woff2' ) === $fp_pre, 'Auto preload picks the regular woff2 face per text family (inline + local CSS), never icon fonts' );
$fp_inj = $fp_fonts->inject_preloads( $fp_font_page, 'https://example.com', rtrim( ABSPATH, '/' ), array( 'https://example.com/wp-content/uploads/lora.woff2' ) );
wpst_assert( str_contains( $fp_inj, '<head><link rel="preload" as="font" type="font/woff2" href="https://example.com/wp-content/themes/t/fonts/inter-400.woff2" crossorigin><link rel="stylesheet"' ) && 1 === substr_count( $fp_inj, 'rel="preload"' ), 'Preload tags go right after <head>, fonts already in the manual list are skipped' );

$fp_saved_perf = get_option( 'wpst_performance_settings' );
update_option( 'wpst_performance_settings', array( 'font_display_swap' => true, 'preload_fonts_auto' => true ) );
$fp_pipe = $fp_opt->optimize_html( $fp_font_page, array( 'site_url' => 'https://example.com', 'abspath' => rtrim( ABSPATH, '/' ) ) );
wpst_assert( str_contains( $fp_pipe, '.fd.css' ) && str_contains( $fp_pipe, 'rel="preload" as="font"' ), 'HTML optimizer applies font swap and auto preload when enabled' );
update_option( 'wpst_performance_settings', array() );
wpst_assert( ! str_contains( $fp_opt->optimize_html( $fp_font_page, array( 'site_url' => 'https://example.com', 'abspath' => rtrim( ABSPATH, '/' ) ) ), '.fd.css' ), 'Font options are off by default' );

// External assets: library CDNs and Gravatar.
$ea_dir = $tmp_env . '/wp-content/uploads/wpst-assets';
$ea_url = 'https://example.com/wp-content/uploads/wpst-assets';
$ea     = new WPST_External_Assets( null, $ea_dir, $ea_url );
delete_option( WPST_External_Assets::OPTION );
wpst_assert( 'https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.js' === WPST_External_Assets::normalize_asset_url( '//cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.js' ) && null !== WPST_External_Assets::normalize_asset_url( 'https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css' ) && null === WPST_External_Assets::normalize_asset_url( 'https://cdn.jsdelivr.net.evil.test/x.js' ) && null === WPST_External_Assets::normalize_asset_url( 'https://example.com/x.js' ), 'Only the known library CDN hosts (and subdomains) are self-hosted' );
$ea_css_remote = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css';
$ea_js_remote  = 'https://code.jquery.com/jquery-3.7.1.min.js';
$ea_av_remote  = 'https://secure.gravatar.com/avatar/0123456789abcdef0123456789abcdef?s=96&d=mm&r=g';
$ea_page = '<html><head><link rel="stylesheet" href="' . $ea_css_remote . '" integrity="sha512-abc" crossorigin="anonymous" referrerpolicy="no-referrer" />'
	. '<script src="' . $ea_js_remote . '" integrity="sha256-xyz" crossorigin="anonymous"></script>'
	. '<script type="module" src="https://cdn.jsdelivr.net/npm/lit@3/index.js"></script>'
	. '<script src="https://unpkg.com/skipme@1/dist/skip.js"></script></head><body>'
	. '<img alt="" src="https://secure.gravatar.com/avatar/0123456789abcdef0123456789abcdef?s=96&#038;d=mm&#038;r=g" srcset="https://secure.gravatar.com/avatar/0123456789abcdef0123456789abcdef?s=192&#038;d=mm&#038;r=g 2x" class="avatar" />'
	. '</body></html>';
$ea_first = $ea->rewrite_html( $ea_page, true, true, array( 'skipme' ) );
$ea_state = $ea->get_state();
wpst_assert( $ea_first === $ea_page, 'Before download the page keeps the CDN and Gravatar URLs' );
wpst_assert( array( 'css|' . $ea_css_remote, 'js|' . $ea_js_remote, 'avatar|' . $ea_av_remote, 'avatar|https://secure.gravatar.com/avatar/0123456789abcdef0123456789abcdef?s=192&d=mm&r=g' ) === $ea_state['queue'], 'CSS, JS and both avatar sizes are queued; module scripts and excluded files are not' );

$wpst_mock_http_queue = array(
	array( 'code' => 200, 'body' => '@font-face{font-family:"Font Awesome 6 Free";src:url(../webfonts/fa-solid-900.woff2) format("woff2"),url(data:font/woff2;base64,AA)}.x{background:url("https://images.other.test/bg.png")}' ),
	array( 'code' => 200, 'body' => 'WOFF2-FA' ),
	array( 'code' => 200, 'body' => '/*! jQuery */ window.jQuery=1;' ),
	array( 'code' => 200, 'body' => "\x89PNG\r\n\x1a\nAVATAR96" ),
	array( 'code' => 200, 'body' => "\xFF\xD8\xFF\xE0AVATAR192" ),
);
$ea_run = $ea->run_queue();
wpst_assert( 4 === $ea_run['ok'] && 0 === $ea_run['failed'], 'Background job downloads the stylesheet (with its font), the script and the avatars' );
$ea_css_local = (string) @file_get_contents( $ea_dir . '/css/' . WPST_External_Assets::asset_file_name( $ea_css_remote, 'css' ) );
wpst_assert( (bool) preg_match( '#url\(\.\./files/fa-solid-900-[a-f0-9]{12}\.woff2\)#', $ea_css_local ) && str_contains( $ea_css_local, 'url(data:font/woff2;base64,AA)' ) && str_contains( $ea_css_local, 'url("https://images.other.test/bg.png")' ) && 1 === count( glob( $ea_dir . '/files/*.woff2' ) ?: array() ), 'Local CSS uses a local copy of the CDN font; data: and other hosts are kept' );
$ea_second = $ea->rewrite_html( $ea_page, true, true, array( 'skipme' ) );
wpst_assert( str_contains( $ea_second, '<link rel="stylesheet" href="' . $ea_url . '/css/' . WPST_External_Assets::asset_file_name( $ea_css_remote, 'css' ) . '" crossorigin="anonymous" referrerpolicy="no-referrer" />' ), 'Stylesheet link points at the local copy and drops its now-invalid integrity hash' );
wpst_assert( str_contains( $ea_second, '<script src="' . $ea_url . '/js/' . WPST_External_Assets::asset_file_name( $ea_js_remote, 'js' ) . '" integrity="sha256-xyz"' ) && str_contains( $ea_second, 'https://cdn.jsdelivr.net/npm/lit@3/index.js' ) && str_contains( $ea_second, 'https://unpkg.com/skipme@1/dist/skip.js' ), 'Script points at the byte-identical local copy (integrity kept); module and excluded scripts untouched' );
wpst_assert( (bool) preg_match( '#src="' . preg_quote( $ea_url, '#' ) . '/avatars/[a-f0-9]{32}\.png" srcset="' . preg_quote( $ea_url, '#' ) . '/avatars/[a-f0-9]{32}\.jpg 2x"#', $ea_second ) && ! str_contains( $ea_second, 'gravatar.com' ), 'Gravatar src and srcset use local copies with the right image type' );
wpst_assert( str_contains( $ea->rewrite_html( $ea_page, false, true ), $ea_css_remote ) && str_contains( $ea->rewrite_html( $ea_page, true, false ), 'secure.gravatar.com' ), 'CSS/JS and Gravatar switches work independently' );

// Bad downloads.
$wpst_mock_http_queue = array( array( 'code' => 200, 'body' => '<!DOCTYPE html><html>Not found</html>' ) );
wpst_assert( '' !== $ea->download_asset( 'https://unpkg.com/missing@1/x.js', 'js' ) && ! is_file( $ea_dir . '/js/' . WPST_External_Assets::asset_file_name( 'https://unpkg.com/missing@1/x.js', 'js' ) ), 'An HTML error page is not saved as JavaScript' );
$wpst_mock_http_queue = array( array( 'code' => 200, 'body' => 'not an image' ) );
wpst_assert( '' !== $ea->download_avatar( 'https://secure.gravatar.com/avatar/ffffffffffffffffffffffffffffffff?s=10' ), 'A non-image Gravatar response is rejected' );
$ea->enqueue( array( 'js|https://unpkg.com/fail@1/f.js' ) );
$wpst_mock_http_queue = array( array( 'code' => 503, 'body' => '' ) );
$ea->run_queue();
wpst_assert( 0 === $ea->enqueue( array( 'js|https://unpkg.com/fail@1/f.js' ) ) && 0 === $ea->enqueue( array( 'js|https://evil.test/x.js' ) ) + $ea->enqueue( array( 'bogus' ) ) , 'Failed downloads back off; malformed jobs are ignored' );

// Pipeline + clear.
update_option( 'wpst_performance_settings', array( 'self_host_assets' => true, 'self_host_gravatars' => true, 'self_host_assets_exclude' => 'skipme' ) );
$fp_opt->set_external_assets( $ea );
$ea_pipe = $fp_opt->optimize_html( $ea_page, array( 'site_url' => 'https://example.com', 'abspath' => rtrim( ABSPATH, '/' ) ) );
wpst_assert( str_contains( $ea_pipe, $ea_url . '/js/' ) && str_contains( $ea_pipe, $ea_url . '/avatars/' ) && str_contains( $ea_pipe, 'unpkg.com/skipme' ), 'HTML optimizer self-hosts CDN files and avatars when enabled, honouring exclusions' );
update_option( 'wpst_performance_settings', array() );
wpst_assert( str_contains( $fp_opt->optimize_html( $ea_page, array( 'site_url' => 'https://example.com', 'abspath' => rtrim( ABSPATH, '/' ) ) ), $ea_js_remote ), 'External assets stay remote with the settings off' );
update_option( 'wpst_performance_settings', $fp_saved_perf );
wpst_assert( $ea->clear() >= 5 && array() === $ea->get_state()['queue'] && $ea_page === $ea->rewrite_html( $ea_page, false, false ), 'Clearing deletes every local copy and the queue' );
delete_option( WPST_External_Assets::OPTION );
$wpst_mock_http_queue = array();

echo "\n=== 7. Packaging Installable WordPress Plugin ZIP ===\n";
$dist_dir = $plugin_root . '/dist';
@mkdir( $dist_dir, 0755, true );
$zip_path = $dist_dir . '/wp-super-toolkit.zip';
if ( file_exists( $zip_path ) ) {
	@unlink( $zip_path );
}

$zip = new ZipArchive();
$open_ok = ( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
wpst_assert( $open_ok, 'Opened dist/wp-super-toolkit.zip for creation' );

$file_count = 0;
if ( $open_ok ) {
	$pack_iter = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::LEAVES_ONLY
	);
	foreach ( $pack_iter as $f ) {
		/** @var SplFileInfo $f */
		$abs = $f->getPathname();
		$rel = substr( $abs, strlen( $plugin_root ) + 1 );
		if (
			str_starts_with( $rel, 'tests/' ) ||
			str_starts_with( $rel, 'dist/' ) ||
			str_starts_with( $rel, 'scripts/' ) ||
			str_starts_with( $rel, '.git/' ) ||
			str_starts_with( $rel, '.github/' ) ||
			'.gitignore' === $f->getFilename() ||
			'.DS_Store' === $f->getFilename()
		) {
			continue;
		}
		$zip->addFile( $abs, 'wp-super-toolkit/' . $rel );
		++$file_count;
	}
	$zip->close();
}

// Verify ZIP archive structure.
$verify_zip = new ZipArchive();
$v_ok       = ( true === $verify_zip->open( $zip_path ) );
$has_main   = $v_ok && false !== $verify_zip->locateName( 'wp-super-toolkit/wp-super-toolkit.php' );
$has_rm     = $v_ok && false !== $verify_zip->locateName( 'wp-super-toolkit/includes/modules/rank-math/class-wpst-rankmath-rest.php' );
$has_tests  = $v_ok && false !== $verify_zip->locateName( 'wp-super-toolkit/tests/run-tests.php' );
$num_files  = $v_ok ? $verify_zip->numFiles : 0;
if ( $v_ok ) {
	$verify_zip->close();
}

wpst_assert( $has_main && ! $has_rm && ! $has_tests && $num_files >= 29, "Verified dist/wp-super-toolkit.zip ({$num_files} files, top-level wp-super-toolkit/, no Rank Math module, excludes tests/ & dist/)" );

// Clean temporary test directory.
$clean_iter = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $tmp_env, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::CHILD_FIRST
);
foreach ( $clean_iter as $ci ) {
	/** @var SplFileInfo $ci */
	$ci->isDir() ? @rmdir( $ci->getPathname() ) : @unlink( $ci->getPathname() );
}
@rmdir( $tmp_env );

echo "\n==================================================\n";
echo "TOTAL PASSED: {$passed} | TOTAL FAILED: {$failed}\n";
echo "ZIP ARCHIVE:  {$zip_path} (" . ( file_exists( $zip_path ) ? filesize( $zip_path ) : 0 ) . " bytes)\n";
echo "==================================================\n";

exit( $failed > 0 ? 1 : 0 );
