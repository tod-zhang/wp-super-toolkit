<?php
/**
 * Safely toggle the WP_CACHE constant inside wp-config.php.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_WP_Config {

	/**
	 * Marker appended to every line this plugin writes, so it can be removed later.
	 */
	public const MARKER = '// Added by WP Super Toolkit';

	/**
	 * Backup copy written next to wp-config.php before the first edit (.php so it is never served as text).
	 */
	public const BACKUP_NAME = 'wp-config-wpst-backup.php';

	/**
	 * Regex matching an active (not commented-out) WP_CACHE define line.
	 */
	private const DEFINE_REGEX = '/^[ \t]*define\s*\(\s*([\'"])WP_CACHE\1\s*,\s*[^)]*\)\s*;[^\r\n]*/mi';

	/**
	 * Locate wp-config.php the same way WordPress does (ABSPATH, or one level up when it is not another install's).
	 *
	 * @param string $abspath Optional ABSPATH override (for testing).
	 * @return string Empty string when not found.
	 */
	public static function locate( string $abspath = '' ): string {
		$base = rtrim( '' !== $abspath ? $abspath : ABSPATH, '/\\' );
		if ( file_exists( $base . '/wp-config.php' ) ) {
			return $base . '/wp-config.php';
		}
		$parent = dirname( $base ) . '/wp-config.php';
		if ( file_exists( $parent ) && ! file_exists( dirname( $base ) . '/wp-settings.php' ) ) {
			return $parent;
		}
		return '';
	}

	/**
	 * Whether wp-config.php currently enables WP_CACHE (reads the file, so it is accurate right after an edit).
	 *
	 * @param string $abspath Optional ABSPATH override.
	 * @return bool
	 */
	public static function file_has_wp_cache( string $abspath = '' ): bool {
		$path = self::locate( $abspath );
		if ( '' === $path || ! is_readable( $path ) ) {
			return false;
		}
		$c = (string) file_get_contents( $path );
		if ( ! preg_match( self::DEFINE_REGEX, $c, $m ) ) {
			return false;
		}
		return (bool) preg_match( '/,\s*(true|1|\'1\'|"1")\s*\)/i', $m[0] );
	}

	/**
	 * Make sure wp-config.php contains `define( 'WP_CACHE', true );`.
	 *
	 * @param string $abspath Optional ABSPATH override.
	 * @return array{ok: bool, changed: bool, path: string, message: string}
	 */
	public static function enable( string $abspath = '' ): array {
		$path = self::locate( $abspath );
		if ( '' === $path ) {
			return self::result( false, false, '', __( '未找到 wp-config.php。', 'wp-super-toolkit' ) );
		}
		if ( self::file_has_wp_cache( $abspath ) || ( '' === $abspath && defined( 'WP_CACHE' ) && WP_CACHE ) ) {
			return self::result( true, false, $path, __( 'wp-config.php 中已开启 WP_CACHE。', 'wp-super-toolkit' ) );
		}
		if ( ! is_readable( $path ) || ! is_writable( $path ) ) {
			return self::result( false, false, $path, __( 'wp-config.php 没有写入权限，无法自动开启 WP_CACHE。', 'wp-super-toolkit' ) );
		}

		$orig = (string) file_get_contents( $path );
		$line = "define( 'WP_CACHE', true ); " . self::MARKER;

		if ( preg_match( self::DEFINE_REGEX, $orig ) ) {
			// An existing define (e.g. false) — flip that exact line instead of adding a duplicate.
			$new = (string) preg_replace( self::DEFINE_REGEX, $line, $orig, 1 );
		} elseif ( defined( 'WP_CACHE' ) && '' === $abspath && self::defined_outside_core() ) {
			// Defined somewhere else (host config, an included file); a second define would emit a warning.
			return self::result( false, false, $path, __( 'WP_CACHE 已在 wp-config.php 之外被定义为关闭，请联系主机商或手动修改。', 'wp-super-toolkit' ) );
		} elseif ( preg_match( '/^.*That\'s all, stop editing.*$/mi', $orig, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = (int) $m[0][1];
			$new = substr( $orig, 0, $pos ) . $line . "\n" . substr( $orig, $pos );
		} elseif ( preg_match( '/^\s*<\?php[ \t]*\r?\n?/i', $orig, $m ) ) {
			$new = $m[0] . $line . "\n" . substr( $orig, strlen( $m[0] ) );
		} else {
			return self::result( false, false, $path, __( 'wp-config.php 格式无法识别，未自动修改。', 'wp-super-toolkit' ) );
		}

		$dir    = dirname( $path );
		$backup = $dir . '/' . self::BACKUP_NAME;
		if ( ! file_exists( $backup ) && is_writable( $dir ) ) {
			@file_put_contents( $backup, $orig );
			@chmod( $backup, 0600 );
		}

		if ( ! self::write( $path, $new, $orig ) ) {
			return self::result( false, false, $path, __( '写入 wp-config.php 失败，已保持原文件不变。', 'wp-super-toolkit' ) );
		}
		return self::result( true, true, $path, __( '已自动在 wp-config.php 中开启 WP_CACHE。', 'wp-super-toolkit' ) );
	}

	/**
	 * Whether WP_CACHE was defined by a file other than WordPress's own defaults (a host's
	 * auto_prepend file, an included config ...). WordPress defines it as false in
	 * wp_initial_constants() when nothing else did, which must not block adding it to wp-config.php.
	 *
	 * @return bool
	 */
	private static function defined_outside_core(): bool {
		$skip = array_filter(
			array(
				defined( 'ABSPATH' ) && defined( 'WPINC' ) ? wp_normalize_path( ABSPATH . WPINC . '/' ) : '',
				defined( 'ABSPATH' ) ? wp_normalize_path( ABSPATH . 'wp-admin/' ) : '',
				defined( 'WP_CONTENT_DIR' ) ? wp_normalize_path( WP_CONTENT_DIR . '/' ) : '',
			)
		);
		foreach ( get_included_files() as $file ) {
			$file = wp_normalize_path( $file );
			foreach ( $skip as $dir ) {
				if ( str_starts_with( $file, $dir ) ) {
					continue 2;
				}
			}
			if ( is_readable( $file ) && filesize( $file ) < 1048576 && preg_match( '/define\s*\(\s*[\'"]WP_CACHE[\'"]/i', (string) file_get_contents( $file ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove the WP_CACHE line this plugin added (lines without our marker are left alone).
	 *
	 * @param string $abspath Optional ABSPATH override.
	 * @return bool True when a line was removed.
	 */
	public static function disable( string $abspath = '' ): bool {
		$path = self::locate( $abspath );
		if ( '' === $path || ! is_readable( $path ) || ! is_writable( $path ) ) {
			return false;
		}
		$orig = (string) file_get_contents( $path );
		if ( strpos( $orig, self::MARKER ) === false ) {
			return false;
		}
		$new = (string) preg_replace( '/^[^\r\n]*WP_CACHE[^\r\n]*' . preg_quote( self::MARKER, '/' ) . '[^\r\n]*(\r\n|\r|\n)?/m', '', $orig );
		if ( $new === $orig ) {
			return false;
		}
		return self::write( $path, $new, $orig );
	}

	/**
	 * Write the new contents and verify them; restore the original on any mismatch.
	 *
	 * @param string $path Target file.
	 * @param string $new  New contents.
	 * @param string $orig Original contents.
	 * @return bool
	 */
	private static function write( string $path, string $new, string $orig ): bool {
		if ( strpos( $new, '<?php' ) === false || strlen( $new ) < strlen( $orig ) - 200 ) {
			return false;
		}
		$ok = false !== @file_put_contents( $path, $new, LOCK_EX );
		clearstatcache( true, $path );
		if ( ! $ok || (string) @file_get_contents( $path ) !== $new ) {
			@file_put_contents( $path, $orig, LOCK_EX );
			return false;
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true );
		}
		return true;
	}

	/**
	 * Build a result array.
	 *
	 * @param bool   $ok      Success.
	 * @param bool   $changed Whether the file was modified.
	 * @param string $path    wp-config.php path.
	 * @param string $message Human readable message.
	 * @return array{ok: bool, changed: bool, path: string, message: string}
	 */
	private static function result( bool $ok, bool $changed, string $path, string $message ): array {
		return compact( 'ok', 'changed', 'path', 'message' );
	}
}
