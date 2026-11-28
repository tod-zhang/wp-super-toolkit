<?php
/**
 * Local multi-backend image compression & WebP/AVIF generation engine.
 *
 * Uses PHP Imagick (when available) or PHP GD (built-in on PHP 8.1+ with WebP/AVIF),
 * with adaptive per-image quality selection, original backups, one-click restore,
 * and strict byte-size guards so output files are never larger than sources.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Image_Engine {

	/**
	 * Adaptive analyzer instance.
	 *
	 * @var WPST_Image_Analyzer
	 */
	private WPST_Image_Analyzer $analyzer;

	/**
	 * Constructor.
	 *
	 * @param WPST_Image_Analyzer|null $analyzer Optional analyzer instance.
	 */
	public function __construct( ?WPST_Image_Analyzer $analyzer = null ) {
		$this->analyzer = $analyzer ?? new WPST_Image_Analyzer();
	}

	/**
	 * Detect local server image engine capabilities.
	 *
	 * @return array<string, mixed>
	 */
	public function get_capabilities(): array {
		$imagick_available = class_exists( 'Imagick' );
		$imagick_formats   = array();
		if ( $imagick_available ) {
			try {
				$imagick_formats = array_map( 'strtoupper', \Imagick::queryFormats() );
			} catch ( \Throwable $e ) {
				$imagick_formats = array();
			}
		}

		$gd_available = function_exists( 'gd_info' );
		$gd_info      = $gd_available ? gd_info() : array();

		$webp_imagick = in_array( 'WEBP', $imagick_formats, true );
		$avif_imagick = in_array( 'AVIF', $imagick_formats, true );
		$webp_gd      = $gd_available && function_exists( 'imagewebp' ) && ! empty( $gd_info['WebP Support'] );
		$avif_gd      = $gd_available && function_exists( 'imageavif' ) && ! empty( $gd_info['AVIF Support'] );

		return array(
			'imagick'         => $imagick_available,
			'gd'              => $gd_available,
			'preferred'       => $imagick_available ? 'Imagick' : ( $gd_available ? 'GD' : 'None' ),
			'webp'            => $webp_imagick || $webp_gd,
			'avif'            => $avif_imagick || $avif_gd,
			'webp_engine'     => $webp_imagick ? 'Imagick' : ( $webp_gd ? 'GD' : 'None' ),
			'avif_engine'     => $avif_imagick ? 'Imagick' : ( $avif_gd ? 'GD' : 'None' ),
		);
	}

	/**
	 * Optimize a single image file on disk (optional resize, backup, in-place re-encode, WebP & AVIF siblings).
	 *
	 * @param string               $file_path Absolute path to image file.
	 * @param array<string, mixed> $options   Optimization options.
	 * @return array<string, mixed> Optimization statistics and profile metadata.
	 */
	public function optimize_file( string $file_path, array $options = array() ): array {
		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return array(
				'success' => false,
				'error'   => __( '图片文件不存在或不可读。', 'wp-super-toolkit' ),
			);
		}

		$info = @getimagesize( $file_path );
		if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
			return array(
				'success' => false,
				'error'   => __( '不是有效的受支持图片格式。', 'wp-super-toolkit' ),
			);
		}

		$mime = (string) $info['mime'];
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/jpg', 'image/png', 'image/webp' ), true ) ) {
			return array(
				'success' => false,
				'error'   => sprintf( __( '跳过不支持的格式：%s', 'wp-super-toolkit' ), $mime ),
			);
		}

		$mode             = (string) ( $options['mode'] ?? 'smart' );
		$generate_webp    = ! empty( $options['generate_webp'] );
		$generate_avif    = ! empty( $options['generate_avif'] );
		$backup_originals = ! empty( $options['backup_originals'] );
		$strip_exif       = ! empty( $options['strip_exif'] );
		$max_width        = absint( $options['max_width'] ?? 0 );
		$max_height       = absint( $options['max_height'] ?? 0 );
		$backup_dir       = (string) ( $options['backup_dir'] ?? '' );
		$uploads_basedir  = (string) ( $options['uploads_basedir'] ?? '' );

		$orig_size = (int) filesize( $file_path );
		$profile   = $this->analyzer->analyze( $file_path, $mode );

		// 1. Backup original before mutating in place.
		$backup_path = '';
		if ( $backup_originals ) {
			$backup_path = $this->create_backup( $file_path, $backup_dir, $uploads_basedir );
		}

		// 2. Optional max-dimension resize.
		$resized = false;
		if ( ( $max_width > 0 && $profile['width'] > $max_width ) || ( $max_height > 0 && $profile['height'] > $max_height ) ) {
			$resized = $this->resize_in_place( $file_path, $mime, $max_width, $max_height, $profile );
		}

		// 3. Optimize original format in-place with strict byte-size guard.
		$this->compress_original_in_place( $file_path, $mime, $profile, $strip_exif );
		clearstatcache( true, $file_path );
		$optimized_size = (int) filesize( $file_path );

		// 4. Generate WebP sibling (`{path}.webp`) with strict byte-size guard.
		$webp_path = '';
		$webp_size = 0;
		if ( $generate_webp && 'image/webp' !== $mime ) {
			$candidate_webp = $file_path . '.webp';
			if ( $this->encode_nextgen( $file_path, $candidate_webp, 'webp', $mime, $profile, $strip_exif ) ) {
				clearstatcache( true, $candidate_webp );
				$sz = file_exists( $candidate_webp ) ? (int) filesize( $candidate_webp ) : 0;
				if ( $sz > 0 && $sz < $optimized_size ) {
					$webp_path = $candidate_webp;
					$webp_size = $sz;
				} else {
					@unlink( $candidate_webp );
				}
			}
		}

		// 5. Generate AVIF sibling (`{path}.avif`) with strict byte-size guard.
		$avif_path = '';
		$avif_size = 0;
		if ( $generate_avif ) {
			$candidate_avif = $file_path . '.avif';
			if ( $this->encode_nextgen( $file_path, $candidate_avif, 'avif', $mime, $profile, $strip_exif ) ) {
				clearstatcache( true, $candidate_avif );
				$sz = file_exists( $candidate_avif ) ? (int) filesize( $candidate_avif ) : 0;
				if ( $sz > 0 && $sz < $optimized_size ) {
					$avif_path = $candidate_avif;
					$avif_size = $sz;
				} else {
					@unlink( $candidate_avif );
				}
			}
		}

		$best_size = $optimized_size;
		if ( $webp_size > 0 && $webp_size < $best_size ) {
			$best_size = $webp_size;
		}
		if ( $avif_size > 0 && $avif_size < $best_size ) {
			$best_size = $avif_size;
		}

		$saved_bytes   = max( 0, $orig_size - $best_size );
		$percent_saved = $orig_size > 0 ? round( ( $saved_bytes / $orig_size ) * 100, 2 ) : 0.0;

		return array(
			'success'         => true,
			'file'            => $file_path,
			'backup_path'     => $backup_path,
			'resized'         => $resized,
			'original_bytes'  => $orig_size,
			'optimized_bytes' => $optimized_size,
			'webp_path'       => $webp_path,
			'webp_bytes'      => $webp_size,
			'avif_path'       => $avif_path,
			'avif_bytes'      => $avif_size,
			'best_bytes'      => $best_size,
			'saved_bytes'     => $saved_bytes,
			'percent_saved'   => $percent_saved,
			'profile'         => $profile['profile'],
			'profile_reason'  => $profile['profile_reason'],
			'qualities'       => array(
				'jpeg' => $profile['jpeg_quality'],
				'webp' => $profile['webp_quality'],
				'avif' => $profile['avif_quality'],
			),
		);
	}

	/**
	 * Restore an image from its backup and remove generated `.webp` / `.avif` siblings.
	 *
	 * @param string $file_path       Target image path.
	 * @param string $backup_path     Backup file path.
	 * @return bool
	 */
	public function restore_file( string $file_path, string $backup_path ): bool {
		$restored = false;
		if ( '' !== $backup_path && file_exists( $backup_path ) && is_readable( $backup_path ) ) {
			$restored = @copy( $backup_path, $file_path );
		}
		if ( file_exists( $file_path . '.webp' ) ) {
			@unlink( $file_path . '.webp' );
		}
		if ( file_exists( $file_path . '.avif' ) ) {
			@unlink( $file_path . '.avif' );
		}
		clearstatcache( true, $file_path );
		return $restored;
	}

	/**
	 * Create a backup copy of the untouched original file (never overwrites an existing backup).
	 *
	 * @param string $file_path       Source file.
	 * @param string $backup_dir      Backup root directory.
	 * @param string $uploads_basedir Uploads root directory.
	 * @return string Backup file path or empty string.
	 */
	private function create_backup( string $file_path, string $backup_dir = '', string $uploads_basedir = '' ): string {
		if ( '' === $uploads_basedir && function_exists( 'wp_upload_dir' ) ) {
			$up              = wp_upload_dir();
			$uploads_basedir = (string) ( $up['basedir'] ?? '' );
		}
		if ( '' === $backup_dir ) {
			$backup_dir = '' !== $uploads_basedir
				? rtrim( $uploads_basedir, '/\\' ) . '/wpst-backup'
				: dirname( $file_path ) . '/wpst-backup';
		}

		$rel = '' !== $uploads_basedir && str_starts_with( $file_path, $uploads_basedir )
			? ltrim( substr( $file_path, strlen( $uploads_basedir ) ), '/\\' )
			: basename( $file_path );

		$target = rtrim( $backup_dir, '/\\' ) . '/' . $rel;
		if ( file_exists( $target ) ) {
			return $target;
		}

		$dir = dirname( $target );
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}

		return @copy( $file_path, $target ) ? $target : '';
	}

	/**
	 * Resize image proportionally if it exceeds configured max width/height.
	 *
	 * @param string               $file_path  File path.
	 * @param string               $mime       MIME type.
	 * @param int                  $max_width  Max width (0 = unlimited).
	 * @param int                  $max_height Max height (0 = unlimited).
	 * @param array<string, mixed> $profile    Analyzer profile.
	 * @return bool
	 */
	private function resize_in_place( string $file_path, string $mime, int $max_width, int $max_height, array $profile ): bool {
		$w = (int) $profile['width'];
		$h = (int) $profile['height'];
		if ( $w <= 0 || $h <= 0 ) {
			return false;
		}

		$ratio_w = $max_width > 0 ? ( $max_width / $w ) : 1.0;
		$ratio_h = $max_height > 0 ? ( $max_height / $h ) : 1.0;
		$ratio   = min( $ratio_w, $ratio_h );
		if ( $ratio >= 1.0 ) {
			return false;
		}

		$new_w = max( 1, (int) round( $w * $ratio ) );
		$new_h = max( 1, (int) round( $h * $ratio ) );

		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new \Imagick( $file_path );
				$im->resizeImage( $new_w, $new_h, \Imagick::FILTER_LANCZOS, 1, true );
				$im->writeImage( $file_path );
				$im->clear();
				return true;
			} catch ( \Throwable $e ) {
				// Fall through to GD.
			}
		}

		if ( function_exists( 'imagecreatetruecolor' ) ) {
			$src = $this->analyzer->load_gd_image( $file_path, $mime );
			if ( ! $src ) {
				return false;
			}
			$dst = imagecreatetruecolor( $new_w, $new_h );
			if ( 'image/png' === $mime || 'image/webp' === $mime ) {
				imagealphablending( $dst, false );
				imagesavealpha( $dst, true );
			}
			imagecopyresampled( $dst, $src, 0, 0, 0, 0, $new_w, $new_h, $w, $h );
			$ok = $this->save_gd_by_mime( $dst, $file_path, $mime, $profile );
			unset( $dst, $src );
			return $ok;
		}

		return false;
	}

	/**
	 * Re-encode original JPEG/PNG/WebP into a temp file and replace only if strictly smaller.
	 *
	 * @param string               $file_path  Target file.
	 * @param string               $mime       MIME type.
	 * @param array<string, mixed> $profile    Analyzer profile.
	 * @param bool                 $strip_exif Strip EXIF/metadata.
	 * @return bool True if file size decreased and replacement succeeded.
	 */
	private function compress_original_in_place( string $file_path, string $mime, array $profile, bool $strip_exif ): bool {
		$orig_size = (int) filesize( $file_path );
		$tmp       = $file_path . '.wpst-tmp';

		$encoded = false;

		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new \Imagick( $file_path );
				if ( $strip_exif ) {
					$im->stripImage();
				}
				if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
					$im->setImageCompression( \Imagick::COMPRESSION_JPEG );
					$im->setImageCompressionQuality( (int) $profile['jpeg_quality'] );
					$im->setInterlaceScheme( \Imagick::INTERLACE_PLANE );
				} elseif ( 'image/png' === $mime ) {
					$im->setOption( 'png:compression-level', '9' );
				} elseif ( 'image/webp' === $mime ) {
					$im->setImageCompressionQuality( (int) $profile['webp_quality'] );
				}
				$encoded = $im->writeImage( $tmp );
				$im->clear();
			} catch ( \Throwable $e ) {
				$encoded = false;
			}
		}

		if ( ! $encoded && function_exists( 'imagecreatetruecolor' ) ) {
			$src = $this->analyzer->load_gd_image( $file_path, $mime );
			if ( $src ) {
				if ( 'image/png' === $mime || 'image/webp' === $mime ) {
					imagealphablending( $src, false );
					imagesavealpha( $src, true );
				}
				if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
					imageinterlace( $src, true );
				}
				$encoded = $this->save_gd_by_mime( $src, $tmp, $mime, $profile );
				unset( $src );
			}
		}

		if ( $encoded && file_exists( $tmp ) ) {
			clearstatcache( true, $tmp );
			$new_size = (int) filesize( $tmp );
			if ( $new_size > 0 && $new_size < $orig_size ) {
				$replaced = @rename( $tmp, $file_path );
				if ( ! $replaced ) {
					$replaced = @copy( $tmp, $file_path );
					@unlink( $tmp );
				}
				return $replaced;
			}
		}

		if ( file_exists( $tmp ) ) {
			@unlink( $tmp );
		}
		return false;
	}

	/**
	 * Encode image to WebP or AVIF using Imagick or GD.
	 *
	 * @param string               $src_path   Source image file.
	 * @param string               $dst_path   Output file path.
	 * @param string               $format     'webp' or 'avif'.
	 * @param string               $mime       Source MIME type.
	 * @param array<string, mixed> $profile    Analyzer profile.
	 * @param bool                 $strip_exif Strip metadata.
	 * @return bool
	 */
	private function encode_nextgen( string $src_path, string $dst_path, string $format, string $mime, array $profile, bool $strip_exif ): bool {
		$quality = 'avif' === $format ? (int) $profile['avif_quality'] : (int) $profile['webp_quality'];

		// Prefer Imagick when format is supported.
		if ( class_exists( 'Imagick' ) ) {
			try {
				$formats = array_map( 'strtoupper', \Imagick::queryFormats() );
				if ( in_array( strtoupper( $format ), $formats, true ) ) {
					$im = new \Imagick( $src_path );
					if ( $strip_exif ) {
						$im->stripImage();
					}
					$im->setImageFormat( $format );
					$im->setImageCompressionQuality( $quality );
					if ( 'webp' === $format && ! empty( $profile['webp_lossless'] ) ) {
						$im->setOption( 'webp:lossless', 'true' );
					}
					$ok = $im->writeImage( $dst_path );
					$im->clear();
					if ( $ok && file_exists( $dst_path ) && filesize( $dst_path ) > 0 ) {
						return true;
					}
				}
			} catch ( \Throwable $e ) {
				// Fallback to GD.
			}
		}

		// GD backend.
		$src = $this->analyzer->load_gd_image( $src_path, $mime );
		if ( ! $src ) {
			return false;
		}

		// GD WebP/AVIF requires truecolor images (palette PNGs must be converted first).
		if ( function_exists( 'imagepalettetotruecolor' ) && ! imageistruecolor( $src ) ) {
			imagepalettetotruecolor( $src );
		}
		imagealphablending( $src, true );
		imagesavealpha( $src, true );

		$ok = false;
		if ( 'webp' === $format && function_exists( 'imagewebp' ) ) {
			$ok = (bool) @imagewebp( $src, $dst_path, $quality );
		} elseif ( 'avif' === $format && function_exists( 'imageavif' ) ) {
			$ok = (bool) @imageavif( $src, $dst_path, $quality, 6 );
		}

		unset( $src );
		return $ok && file_exists( $dst_path ) && filesize( $dst_path ) > 0;
	}

	/**
	 * Save a GD image according to MIME type.
	 *
	 * @param \GdImage             $img      GD image object.
	 * @param string               $dst_path Destination path.
	 * @param string               $mime     MIME type.
	 * @param array<string, mixed> $profile  Analyzer profile.
	 * @return bool
	 */
	private function save_gd_by_mime( $img, string $dst_path, string $mime, array $profile ): bool {
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				return function_exists( 'imagejpeg' ) && (bool) @imagejpeg( $img, $dst_path, (int) $profile['jpeg_quality'] );
			case 'image/png':
				return function_exists( 'imagepng' ) && (bool) @imagepng( $img, $dst_path, (int) $profile['png_compression'] );
			case 'image/webp':
				return function_exists( 'imagewebp' ) && (bool) @imagewebp( $img, $dst_path, (int) $profile['webp_quality'] );
			default:
				return false;
		}
	}
}
