<?php
/**
 * .htaccess editor: read, back up (keeps 10), write atomically, check the homepage and
 * roll back automatically when it answers 5xx.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Htaccess {

	public const KEEP    = 10;
	public const MAX_LEN = 65536;

	/**
	 * Path of the site's .htaccess.
	 *
	 * @return string
	 */
	public static function path(): string {
		if ( ! function_exists( 'get_home_path' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$root = function_exists( 'get_home_path' ) ? (string) get_home_path() : ABSPATH;
		return rtrim( $root, '/\\' ) . '/.htaccess';
	}

	/**
	 * Whether editing is allowed (not when DISALLOW_FILE_EDIT is set).
	 *
	 * @return bool
	 */
	public static function editable(): bool {
		return ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT );
	}

	/**
	 * Backup folder inside uploads, closed to the web.
	 *
	 * @return string
	 */
	public static function backup_dir(): string {
		$up  = wp_upload_dir();
		$dir = rtrim( (string) $up['basedir'], '/\\' ) . '/wpst-htaccess-backups';
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}

	/**
	 * Current state for the editor.
	 *
	 * @param string $path Override path (tests).
	 * @return array{exists: bool, writable: bool, editable: bool, content: string, backups: array}
	 */
	public static function state( string $path = '' ): array {
		$path   = '' !== $path ? $path : self::path();
		$exists = file_exists( $path );
		return array(
			'exists'   => $exists,
			'writable' => $exists ? is_writable( $path ) : is_writable( dirname( $path ) ),
			'editable' => self::editable(),
			'content'  => $exists ? (string) @file_get_contents( $path ) : '',
			'backups'  => self::list_backups(),
		);
	}

	/**
	 * Backups, newest first.
	 *
	 * @param string $dir Override dir (tests).
	 * @return array<int, array{name: string, time: int, size: int}>
	 */
	public static function list_backups( string $dir = '' ): array {
		$dir   = '' !== $dir ? $dir : self::backup_dir();
		$files = glob( $dir . '/htaccess-*.bak' ) ?: array();
		$out   = array();
		foreach ( $files as $f ) {
			$out[] = array(
				'name' => basename( $f ),
				'time' => (int) filemtime( $f ),
				'size' => (int) filesize( $f ),
			);
		}
		usort( $out, static fn( $a, $b ) => strcmp( $b['name'], $a['name'] ) );
		return $out;
	}

	/**
	 * Copy the current file to a new backup and prune to KEEP.
	 *
	 * @param string $path Path.
	 * @param string $dir  Backup dir.
	 * @return string Backup file name ('' when there was nothing to back up).
	 */
	public static function backup( string $path, string $dir ): string {
		if ( ! file_exists( $path ) ) {
			return '';
		}
		// Sortable by name: date, time, then microseconds (bumped on a clash).
		$now  = microtime( true );
		$usec = (int) ( ( $now - floor( $now ) ) * 1000000 );
		do {
			$name = 'htaccess-' . gmdate( 'Ymd-His', (int) $now ) . '-' . sprintf( '%06d', $usec ) . '.bak';
			++$usec;
		} while ( file_exists( $dir . '/' . $name ) && $usec < 1000000 );
		if ( ! @copy( $path, $dir . '/' . $name ) ) {
			return '';
		}
		$all = self::list_backups( $dir );
		foreach ( array_slice( $all, self::KEEP ) as $old ) {
			wp_delete_file( $dir . '/' . $old['name'] );
		}
		return $name;
	}

	/**
	 * Write content with a backup and a homepage check.
	 *
	 * @param string        $content New content.
	 * @param callable|null $check   Returns the homepage HTTP status (0 = unreachable). Null: real request.
	 * @param string        $path    Override path (tests).
	 * @param string        $dir     Override backup dir (tests).
	 * @return array{ok: bool, message: string, restored?: bool, backup?: string}
	 */
	public static function save( string $content, ?callable $check = null, string $path = '', string $dir = '' ): array {
		if ( ! self::editable() ) {
			return array( 'ok' => false, 'message' => '已设置 DISALLOW_FILE_EDIT，.htaccess 只能查看不能修改。' );
		}
		if ( strlen( $content ) > self::MAX_LEN ) {
			return array( 'ok' => false, 'message' => '内容超过 64 KB，未保存。' );
		}
		$path    = '' !== $path ? $path : self::path();
		$dir     = '' !== $dir ? $dir : self::backup_dir();
		$content = str_replace( "\r\n", "\n", $content );
		$writable = file_exists( $path ) ? is_writable( $path ) : is_writable( dirname( $path ) );
		if ( ! $writable ) {
			return array( 'ok' => false, 'message' => '.htaccess 不可写，请检查文件权限。' );
		}
		$previous = file_exists( $path ) ? (string) file_get_contents( $path ) : null;
		if ( $previous === $content ) {
			return array( 'ok' => true, 'message' => '内容没有变化。' );
		}
		$backup = self::backup( $path, $dir );
		if ( null !== $previous && '' === $backup ) {
			return array( 'ok' => false, 'message' => '无法创建备份，为安全起见没有保存。' );
		}
		if ( ! self::write( $path, $content ) ) {
			return array( 'ok' => false, 'message' => '写入 .htaccess 失败。' );
		}

		$status = null !== $check ? (int) $check() : self::homepage_status();
		if ( $status >= 500 ) {
			if ( null === $previous ) {
				wp_delete_file( $path );
			} else {
				self::write( $path, $previous );
			}
			return array(
				'ok'       => false,
				'restored' => true,
				'message'  => sprintf( '保存后首页返回 %d 错误，已自动恢复为修改前的内容。', $status ),
			);
		}
		$msg = '.htaccess 已保存' . ( '' !== $backup ? '，旧内容已备份为 ' . $backup : '' ) . '。';
		if ( 0 === $status ) {
			$msg .= ' 无法从服务器访问首页来确认，请自己打开网站看一下。';
		}
		return array( 'ok' => true, 'message' => $msg, 'backup' => $backup );
	}

	/**
	 * Restore a backup (itself saved with a backup and the same homepage check).
	 *
	 * @param string        $name  Backup file name.
	 * @param callable|null $check Status callback.
	 * @param string        $path  Override path.
	 * @param string        $dir   Override dir.
	 * @return array
	 */
	public static function restore( string $name, ?callable $check = null, string $path = '', string $dir = '' ): array {
		$dir = '' !== $dir ? $dir : self::backup_dir();
		if ( ! preg_match( '/^htaccess-[0-9]{8}-[0-9]{6}-[0-9]{6}\.bak$/', $name ) || ! file_exists( $dir . '/' . $name ) ) {
			return array( 'ok' => false, 'message' => '找不到这个备份。' );
		}
		return self::save( (string) file_get_contents( $dir . '/' . $name ), $check, $path, $dir );
	}

	/**
	 * Atomic write.
	 *
	 * @param string $path    Path.
	 * @param string $content Content.
	 * @return bool
	 */
	private static function write( string $path, string $content ): bool {
		$tmp = $path . '.wpst-tmp-' . substr( md5( uniqid( '', true ) ), 0, 6 );
		if ( false === @file_put_contents( $tmp, $content, LOCK_EX ) ) {
			return false;
		}
		@chmod( $tmp, 0644 );
		if ( ! @rename( $tmp, $path ) ) {
			wp_delete_file( $tmp );
			return false === @file_put_contents( $path, $content, LOCK_EX ) ? false : true;
		}
		return true;
	}

	/**
	 * Homepage status code (0 when the request itself failed).
	 *
	 * @return int
	 */
	public static function homepage_status(): int {
		$res = wp_remote_get(
			add_query_arg( 'wpst_htaccess_check', (string) time(), home_url( '/' ) ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => false,
			)
		);
		if ( is_wp_error( $res ) ) {
			return 0;
		}
		return (int) wp_remote_retrieve_response_code( $res );
	}
}
