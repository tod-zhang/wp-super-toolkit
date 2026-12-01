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
	 * Force a backend: '' (auto, Imagick preferred), 'gd' or 'imagick'. Mainly for tests.
	 *
	 * @var string
	 */
	public string $force_backend = '';

	/**
	 * Cached Imagick format list.
	 *
	 * @var array<int, string>|null
	 */
	private ?array $imagick_formats = null;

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
	 * The source is decoded exactly once into an in-memory canvas (auto-oriented, optionally
	 * resized). The original-format file and the WebP/AVIF siblings are all encoded from that
	 * canvas, so next-gen files never inherit a second generation of JPEG artifacts.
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
				'error'   => sprintf( /* translators: %s: value shown in the message. */ __( '跳过不支持的格式：%s', 'wp-super-toolkit' ), $mime ),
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

		// 1. Decode once into an in-memory canvas; the analyzer samples that same canvas.
		$canvas = $this->load_canvas( $file_path, $mime, $strip_exif );
		if ( null === $canvas ) {
			return array(
				'success' => false,
				'error'   => __( '无法解码图片（动图，或服务器缺少对应的 GD/Imagick 支持）。', 'wp-super-toolkit' ),
			);
		}
		$orig_w  = (int) $canvas['width'];
		$orig_h  = (int) $canvas['height'];
		$profile = $this->analyzer->analyze( $file_path, $mode, $this->canvas_pixel_reader( $canvas ), $orig_w, $orig_h );

		// 2. Backup original before mutating in place.
		$backup_path = '';
		if ( $backup_originals ) {
			$backup_path = $this->create_backup( $file_path, $backup_dir, $uploads_basedir );
		}

		// 3. Optional max-dimension resize, in memory (no intermediate lossy write).
		$resized = $this->resize_canvas( $canvas, $max_width, $max_height );

		// 4. Encode original format once; replace when smaller (always when resized).
		$replaced = $this->write_original( $canvas, $file_path, $mime, $profile, $resized );
		if ( $resized && ! $replaced ) {
			// Could not write the resized file: keep the original and skip siblings so dimensions stay consistent.
			$this->free_canvas( $canvas );
			return array(
				'success' => false,
				'error'   => __( '缩放后写入图片失败，已保留原图。', 'wp-super-toolkit' ),
			);
		}
		clearstatcache( true, $file_path );
		$optimized_size = (int) filesize( $file_path );

		// 5. Generate WebP sibling (`{path}.webp`) from the canvas with strict byte-size guard.
		$webp_path = '';
		$webp_size = 0;
		if ( $generate_webp && 'image/webp' !== $mime ) {
			$webp_size = $this->write_nextgen_sibling( $canvas, $file_path . '.webp', 'webp', $profile, $optimized_size );
			$webp_path = $webp_size > 0 ? $file_path . '.webp' : '';
		}

		// 6. Generate AVIF sibling (`{path}.avif`) from the canvas with strict byte-size guard.
		$avif_path = '';
		$avif_size = 0;
		if ( $generate_avif ) {
			$avif_size = $this->write_nextgen_sibling( $canvas, $file_path . '.avif', 'avif', $profile, $optimized_size );
			$avif_path = $avif_size > 0 ? $file_path . '.avif' : '';
		}

		$final_w = $resized ? (int) $canvas['width'] : $orig_w;
		$final_h = $resized ? (int) $canvas['height'] : $orig_h;
		$this->free_canvas( $canvas );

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
			'width'           => $final_w,
			'height'          => $final_h,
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
			wp_delete_file( $file_path . '.webp' );
		}
		if ( file_exists( $file_path . '.avif' ) ) {
			wp_delete_file( $file_path . '.avif' );
		}
		clearstatcache( true, $file_path );
		return $restored;
	}

	/**
	 * Re-create one intermediate size from a (restored) source image, WordPress-style.
	 *
	 * Thumbnails are no longer backed up individually; on restore they are rebuilt from the
	 * restored original with the same width/height/crop rules WordPress uses.
	 *
	 * @param string $src_path Source image (the restored original).
	 * @param string $dst_path Thumbnail path to write.
	 * @param int    $width    Target width (0 = unconstrained).
	 * @param int    $height   Target height (0 = unconstrained).
	 * @param bool   $crop     Hard-crop to exact dimensions (centered).
	 * @param int    $quality  JPEG/WebP quality (WordPress default 82).
	 * @return bool
	 */
	public function regenerate_size( string $src_path, string $dst_path, int $width, int $height, bool $crop, int $quality = 82 ): bool {
		$info = @getimagesize( $src_path );
		if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
			return false;
		}
		$mime   = (string) $info['mime'];
		$canvas = $this->load_canvas( $src_path, $mime, false );
		if ( null === $canvas ) {
			return false;
		}

		$ow = (int) $canvas['width'];
		$oh = (int) $canvas['height'];
		if ( $width <= 0 && $height <= 0 ) {
			$this->free_canvas( $canvas );
			return false;
		}

		// Source rectangle and destination size (mirrors image_resize_dimensions()).
		$src_x = 0;
		$src_y = 0;
		$src_w = $ow;
		$src_h = $oh;
		if ( $crop && $width > 0 && $height > 0 ) {
			$dst_w = min( $width, $ow );
			$dst_h = min( $height, $oh );
			$ratio = max( $dst_w / $ow, $dst_h / $oh );
			$src_w = min( $ow, max( 1, (int) round( $dst_w / $ratio ) ) );
			$src_h = min( $oh, max( 1, (int) round( $dst_h / $ratio ) ) );
			$src_x = (int) floor( ( $ow - $src_w ) / 2 );
			$src_y = (int) floor( ( $oh - $src_h ) / 2 );
		} else {
			$ratio = min( $width > 0 ? $width / $ow : PHP_FLOAT_MAX, $height > 0 ? $height / $oh : PHP_FLOAT_MAX, 1.0 );
			$dst_w = max( 1, (int) round( $ow * $ratio ) );
			$dst_h = max( 1, (int) round( $oh * $ratio ) );
		}

		$profile = array(
			'profile'         => 'regenerated',
			'mode'            => 'smart',
			'jpeg_quality'    => $quality,
			'png_compression' => 9,
			'png_quantize'    => false,
			'webp_quality'    => $quality,
			'webp_lossless'   => false,
		);

		if ( 'imagick' === $canvas['engine'] ) {
			try {
				if ( $src_w !== $ow || $src_h !== $oh ) {
					$canvas['im']->cropImage( $src_w, $src_h, $src_x, $src_y );
					$canvas['im']->setImagePage( 0, 0, 0, 0 );
				}
				$canvas['im']->resizeImage( $dst_w, $dst_h, \Imagick::FILTER_LANCZOS, 1 );
				$canvas['width']  = $dst_w;
				$canvas['height'] = $dst_h;
			} catch ( \Throwable $e ) {
				$this->free_canvas( $canvas );
				return false;
			}
		} else {
			$dst = imagecreatetruecolor( $dst_w, $dst_h );
			imagealphablending( $dst, false );
			imagesavealpha( $dst, true );
			imagefill( $dst, 0, 0, imagecolorallocatealpha( $dst, 0, 0, 0, 127 ) );
			imagecopyresampled( $dst, $canvas['gd'], 0, 0, $src_x, $src_y, $dst_w, $dst_h, $src_w, $src_h );
			$canvas['gd']     = $dst;
			$canvas['width']  = $dst_w;
			$canvas['height'] = $dst_h;
		}

		$ok = $this->encode_original_format( $canvas, $dst_path, $mime, $profile, false );
		$this->free_canvas( $canvas );
		clearstatcache( true, $dst_path );
		return $ok;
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

		if ( preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $rel ) ) {
			return '';
		}
		$target = rtrim( $backup_dir, '/\\' ) . '/' . $rel;
		if ( file_exists( $target ) ) {
			return $target;
		}
		self::protect_dir( $backup_dir );

		$dir = dirname( $target );
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}

		return @copy( $file_path, $target ) ? $target : '';
	}

	/**
	 * Keep a backup folder private: deny web access on Apache/LiteSpeed (.htaccess) and stop
	 * directory listings (index.php). Nginx ignores .htaccess, which is why the folder name also
	 * carries a random key (WPST_Image_Optimizer::backup_dir()).
	 *
	 * @param string $dir Backup root directory.
	 * @return void
	 */
	public static function protect_dir( string $dir ): void {
		$dir = rtrim( $dir, '/\\' );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
			return;
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "# WP Super Toolkit: original image backups are not public.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Decode an image into an in-memory canvas (Imagick preferred, GD fallback).
	 *
	 * The canvas is auto-oriented from EXIF so that stripping metadata can never leave a
	 * photo displayed sideways. When metadata is stripped, the ICC colour profile is kept
	 * so wide-gamut (Adobe RGB / Display P3) photos do not shift colour.
	 *
	 * @param string $path       Image path.
	 * @param string $mime       MIME type.
	 * @param bool   $strip_exif Strip EXIF and other non-colour metadata.
	 * @return array<string, mixed>|null
	 */
	private function load_canvas( string $path, string $mime, bool $strip_exif ): ?array {
		$canvas = array(
			'engine' => '',
			'im'     => null,
			'gd'     => null,
			'mime'   => $mime,
			'width'  => 0,
			'height' => 0,
			'icc'    => '',
		);

		if ( 'gd' !== $this->force_backend && class_exists( 'Imagick' ) ) {
			try {
				$im = new \Imagick( $path );
				if ( $im->getNumberImages() > 1 ) {
					// Animated images are left untouched (re-encoding would drop frames).
					$im->clear();
					return null;
				}
				$this->imagick_auto_orient( $im );
				if ( $strip_exif ) {
					$icc = '';
					try {
						$profiles = $im->getImageProfiles( 'icc', true );
						$icc      = (string) ( $profiles['icc'] ?? '' );
					} catch ( \Throwable $e ) {
						$icc = '';
					}
					$im->stripImage();
					if ( '' !== $icc ) {
						$im->profileImage( 'icc', $icc );
					}
				}
				$canvas['engine'] = 'imagick';
				$canvas['im']     = $im;
				$canvas['width']  = (int) $im->getImageWidth();
				$canvas['height'] = (int) $im->getImageHeight();
				return $canvas;
			} catch ( \Throwable $e ) {
				// Fall through to GD.
			}
		}

		if ( 'imagick' === $this->force_backend || ! function_exists( 'imagecreatetruecolor' ) ) {
			return null;
		}

		$gd = $this->analyzer->load_gd_image( $path, $mime );
		if ( ! $gd ) {
			return null;
		}
		if ( function_exists( 'imagepalettetotruecolor' ) && ! imageistruecolor( $gd ) ) {
			imagepalettetotruecolor( $gd );
		}
		if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
			$gd = $this->gd_auto_orient( $gd, $path );
		}
		imagealphablending( $gd, false );
		imagesavealpha( $gd, true );

		$canvas['engine'] = 'gd';
		$canvas['gd']     = $gd;
		$canvas['width']  = (int) imagesx( $gd );
		$canvas['height'] = (int) imagesy( $gd );
		// GD always drops metadata; keep the raw ICC segment so it can be re-embedded.
		$canvas['icc'] = $this->read_icc_segment( $path, $mime );
		return $canvas;
	}

	/**
	 * Build a GD-style ARGB pixel reader over the canvas for the analyzer.
	 *
	 * @param array<string, mixed> $canvas Canvas.
	 * @return callable|null
	 */
	private function canvas_pixel_reader( array $canvas ): ?callable {
		if ( 'gd' === $canvas['engine'] && $canvas['gd'] ) {
			$gd = $canvas['gd'];
			return static function ( int $x, int $y ) use ( $gd ): int {
				return imagecolorat( $gd, $x, $y );
			};
		}
		if ( 'imagick' === $canvas['engine'] && $canvas['im'] instanceof \Imagick ) {
			$im = $canvas['im'];
			return static function ( int $x, int $y ) use ( $im ): int {
				$c = $im->getImagePixelColor( $x, $y )->getColor( 2 );
				$a = (int) round( ( 255 - (int) ( $c['a'] ?? 255 ) ) / 2 );
				return ( min( 127, $a ) << 24 ) | ( ( (int) $c['r'] & 255 ) << 16 ) | ( ( (int) $c['g'] & 255 ) << 8 ) | ( (int) $c['b'] & 255 );
			};
		}
		return null;
	}

	/**
	 * Release canvas resources.
	 *
	 * @param array<string, mixed> $canvas Canvas.
	 * @return void
	 */
	private function free_canvas( array &$canvas ): void {
		if ( $canvas['im'] instanceof \Imagick ) {
			$canvas['im']->clear();
		}
		// PHP 8.5 safe: never call imagedestroy(); simply drop references.
		$canvas['im'] = null;
		$canvas['gd'] = null;
	}

	/**
	 * Apply EXIF orientation to an Imagick image and reset the tag.
	 *
	 * @param \Imagick $im Image.
	 * @return void
	 */
	private function imagick_auto_orient( \Imagick $im ): void {
		$orientation = (int) $im->getImageOrientation();
		if ( $orientation <= 1 ) {
			return;
		}
		switch ( $orientation ) {
			case 2:
				$im->flopImage();
				break;
			case 3:
				$im->rotateImage( '#000', 180 );
				break;
			case 4:
				$im->flipImage();
				break;
			case 5:
				$im->transposeImage();
				break;
			case 6:
				$im->rotateImage( '#000', 90 );
				break;
			case 7:
				$im->transverseImage();
				break;
			case 8:
				$im->rotateImage( '#000', 270 );
				break;
		}
		$im->setImageOrientation( \Imagick::ORIENTATION_TOPLEFT );
	}

	/**
	 * Apply EXIF orientation to a GD JPEG (GD discards EXIF, so the rotation must be baked in).
	 *
	 * @param \GdImage $gd   Image.
	 * @param string   $path Source JPEG path.
	 * @return \GdImage
	 */
	private function gd_auto_orient( $gd, string $path ) {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $gd;
		}
		$exif        = @exif_read_data( $path );
		$orientation = is_array( $exif ) ? (int) ( $exif['Orientation'] ?? 1 ) : 1;

		// imagerotate() angles are counter-clockwise.
		switch ( $orientation ) {
			case 2:
				imageflip( $gd, IMG_FLIP_HORIZONTAL );
				break;
			case 3:
				$gd = imagerotate( $gd, 180, 0 ) ?: $gd;
				break;
			case 4:
				imageflip( $gd, IMG_FLIP_VERTICAL );
				break;
			case 5: // Transpose.
				$gd = imagerotate( $gd, 90, 0 ) ?: $gd;
				imageflip( $gd, IMG_FLIP_VERTICAL );
				break;
			case 6:
				$gd = imagerotate( $gd, 270, 0 ) ?: $gd;
				break;
			case 7: // Transverse.
				$gd = imagerotate( $gd, 90, 0 ) ?: $gd;
				imageflip( $gd, IMG_FLIP_HORIZONTAL );
				break;
			case 8:
				$gd = imagerotate( $gd, 90, 0 ) ?: $gd;
				break;
		}
		return $gd;
	}

	/**
	 * Get (and cache) a GD view of the canvas, converting losslessly from Imagick if needed.
	 *
	 * @param array<string, mixed> $canvas Canvas.
	 * @return \GdImage|null
	 */
	private function canvas_gd( array &$canvas ) {
		if ( null !== $canvas['gd'] ) {
			return $canvas['gd'];
		}
		if ( ! ( $canvas['im'] instanceof \Imagick ) || ! function_exists( 'imagecreatefromstring' ) ) {
			return null;
		}
		try {
			$copy = clone $canvas['im'];
			$copy->setImageFormat( 'png' );
			$gd = @imagecreatefromstring( $copy->getImageBlob() );
			$copy->clear();
		} catch ( \Throwable $e ) {
			$gd = false;
		}
		if ( ! $gd ) {
			return null;
		}
		if ( function_exists( 'imagepalettetotruecolor' ) && ! imageistruecolor( $gd ) ) {
			imagepalettetotruecolor( $gd );
		}
		imagealphablending( $gd, false );
		imagesavealpha( $gd, true );
		$canvas['gd'] = $gd;
		return $gd;
	}

	/**
	 * Resize the canvas proportionally if it exceeds configured max width/height.
	 *
	 * @param array<string, mixed> $canvas     Canvas.
	 * @param int                  $max_width  Max width (0 = unlimited).
	 * @param int                  $max_height Max height (0 = unlimited).
	 * @return bool True when the canvas was resized.
	 */
	private function resize_canvas( array &$canvas, int $max_width, int $max_height ): bool {
		$w = (int) $canvas['width'];
		$h = (int) $canvas['height'];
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

		if ( 'imagick' === $canvas['engine'] ) {
			try {
				$canvas['im']->resizeImage( $new_w, $new_h, \Imagick::FILTER_LANCZOS, 1 );
				$canvas['gd']     = null;
				$canvas['width']  = (int) $canvas['im']->getImageWidth();
				$canvas['height'] = (int) $canvas['im']->getImageHeight();
				return true;
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		$src = $canvas['gd'];
		$dst = imagecreatetruecolor( $new_w, $new_h );
		imagealphablending( $dst, false );
		imagesavealpha( $dst, true );
		imagefill( $dst, 0, 0, imagecolorallocatealpha( $dst, 0, 0, 0, 127 ) );
		if ( ! imagecopyresampled( $dst, $src, 0, 0, 0, 0, $new_w, $new_h, $w, $h ) ) {
			return false;
		}
		$canvas['gd']     = $dst;
		$canvas['width']  = $new_w;
		$canvas['height'] = $new_h;
		return true;
	}

	/**
	 * Encode the canvas back into the original format and replace the file when it is smaller.
	 *
	 * PNG graphics also get a palette-quantized candidate (pngquant-style); the smallest
	 * candidate that passes the visual-fidelity check wins.
	 *
	 * @param array<string, mixed> $canvas         Canvas.
	 * @param string               $file_path      Target file.
	 * @param string               $mime           MIME type.
	 * @param array<string, mixed> $profile        Analyzer profile.
	 * @param bool                 $force_replace  Replace even if not smaller (e.g. after resize).
	 * @return bool True if the file was replaced.
	 */
	private function write_original( array &$canvas, string $file_path, string $mime, array $profile, bool $force_replace ): bool {
		$orig_size  = (int) filesize( $file_path );
		$tmp_plain  = $file_path . '.wpst-tmp';
		$tmp_quant  = $file_path . '.wpst-tmpq';
		$candidates = array();

		if ( $this->encode_original_format( $canvas, $tmp_plain, $mime, $profile, false ) ) {
			$candidates[] = $tmp_plain;
		}
		if ( 'image/png' === $mime && ! empty( $profile['png_quantize'] )
			&& $this->encode_original_format( $canvas, $tmp_quant, $mime, $profile, true )
			&& $this->quantization_acceptable( $canvas, $tmp_quant, (string) $profile['mode'] ) ) {
			$candidates[] = $tmp_quant;
		}

		$best      = '';
		$best_size = PHP_INT_MAX;
		foreach ( $candidates as $candidate ) {
			clearstatcache( true, $candidate );
			$sz = (int) filesize( $candidate );
			if ( $sz > 0 && $sz < $best_size ) {
				$best      = $candidate;
				$best_size = $sz;
			}
		}

		$replaced = false;
		if ( '' !== $best && ( $force_replace || $best_size < $orig_size ) ) {
			$replaced = @rename( $best, $file_path );
			if ( ! $replaced ) {
				$replaced = @copy( $best, $file_path );
			}
		}

		foreach ( array( $tmp_plain, $tmp_quant ) as $tmp ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
		return $replaced;
	}

	/**
	 * Encode the canvas to JPEG/PNG/WebP (the original format).
	 *
	 * @param array<string, mixed> $canvas   Canvas.
	 * @param string               $dst_path Output path.
	 * @param string               $mime     Original MIME type.
	 * @param array<string, mixed> $profile  Analyzer profile.
	 * @param bool                 $quantize PNG only: reduce to a 256-colour palette.
	 * @return bool
	 */
	private function encode_original_format( array &$canvas, string $dst_path, string $mime, array $profile, bool $quantize ): bool {
		$is_jpeg = 'image/jpeg' === $mime || 'image/jpg' === $mime;

		if ( 'imagick' === $canvas['engine'] ) {
			try {
				$im = clone $canvas['im'];
				if ( $is_jpeg ) {
					$im->setImageFormat( 'jpeg' );
					$im->setImageCompression( \Imagick::COMPRESSION_JPEG );
					$im->setImageCompressionQuality( (int) $profile['jpeg_quality'] );
					$im->setInterlaceScheme( \Imagick::INTERLACE_PLANE );
					if ( 'graphic' !== $profile['profile'] ) {
						// 4:2:0 chroma subsampling for photos (ImageMagick keeps 4:4:4 at q>=90).
						$im->setOption( 'jpeg:sampling-factor', '2x2,1x1,1x1' );
					}
				} elseif ( 'image/png' === $mime ) {
					$im->setImageFormat( 'png' );
					if ( $quantize ) {
						$im->quantizeImage( 256, \Imagick::COLORSPACE_SRGB, 0, false, false );
					}
					$im->setOption( 'png:compression-level', '9' );
				} else {
					$im->setImageFormat( 'webp' );
					$im->setImageCompressionQuality( (int) $profile['webp_quality'] );
					$im->setOption( 'webp:method', '6' );
					if ( ! empty( $profile['webp_lossless'] ) ) {
						$im->setOption( 'webp:lossless', 'true' );
					}
				}
				$ok = $im->writeImage( $dst_path );
				$im->clear();
				clearstatcache( true, $dst_path );
				if ( $ok && file_exists( $dst_path ) && filesize( $dst_path ) > 0 ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				// Fall back to GD below.
			}
		}

		$gd = $this->canvas_gd( $canvas );
		if ( ! $gd ) {
			return false;
		}

		$ok = false;
		if ( $is_jpeg && function_exists( 'imagejpeg' ) ) {
			imageinterlace( $gd, true );
			$ok = (bool) @imagejpeg( $gd, $dst_path, (int) $profile['jpeg_quality'] );
			imageinterlace( $gd, false );
		} elseif ( 'image/png' === $mime && function_exists( 'imagepng' ) ) {
			$img = $gd;
			if ( $quantize ) {
				$img = $this->gd_clone( $gd );
				imagetruecolortopalette( $img, false, 256 );
				// Re-fit the palette entries to the true colours they stand for.
				imagecolormatch( $gd, $img );
				imagesavealpha( $img, true );
			}
			$ok = (bool) @imagepng( $img, $dst_path, (int) $profile['png_compression'] );
		} elseif ( 'image/webp' === $mime && function_exists( 'imagewebp' ) ) {
			$q  = ! empty( $profile['webp_lossless'] ) && defined( 'IMG_WEBP_LOSSLESS' ) ? IMG_WEBP_LOSSLESS : (int) $profile['webp_quality'];
			$ok = (bool) @imagewebp( $gd, $dst_path, $q );
		}

		if ( $ok && '' !== $canvas['icc'] && ( $is_jpeg || 'image/png' === $mime ) ) {
			$this->inject_icc_segment( $dst_path, $mime, (string) $canvas['icc'] );
		}
		clearstatcache( true, $dst_path );
		return $ok && file_exists( $dst_path ) && filesize( $dst_path ) > 0;
	}

	/**
	 * Encode a WebP/AVIF sibling from the canvas and keep it only if smaller than the original-format file.
	 *
	 * @param array<string, mixed> $canvas   Canvas.
	 * @param string               $dst_path Sibling path.
	 * @param string               $format   'webp' or 'avif'.
	 * @param array<string, mixed> $profile  Analyzer profile.
	 * @param int                  $limit    Byte size the sibling must beat.
	 * @return int Sibling size in bytes, or 0 when not kept.
	 */
	private function write_nextgen_sibling( array &$canvas, string $dst_path, string $format, array $profile, int $limit ): int {
		if ( $this->encode_nextgen( $canvas, $dst_path, $format, $profile ) ) {
			clearstatcache( true, $dst_path );
			$sz = file_exists( $dst_path ) ? (int) filesize( $dst_path ) : 0;
			if ( $sz > 0 && $sz < $limit ) {
				return $sz;
			}
		}
		if ( file_exists( $dst_path ) ) {
			wp_delete_file( $dst_path );
		}
		return 0;
	}

	/**
	 * Encode the canvas to WebP or AVIF using Imagick or GD.
	 *
	 * @param array<string, mixed> $canvas   Canvas.
	 * @param string               $dst_path Output file path.
	 * @param string               $format   'webp' or 'avif'.
	 * @param array<string, mixed> $profile  Analyzer profile.
	 * @return bool
	 */
	private function encode_nextgen( array &$canvas, string $dst_path, string $format, array $profile ): bool {
		$quality = 'avif' === $format ? (int) $profile['avif_quality'] : (int) $profile['webp_quality'];

		if ( 'imagick' === $canvas['engine'] && $this->imagick_supports( $format ) ) {
			try {
				$im = clone $canvas['im'];
				$im->setImageFormat( $format );
				$im->setImageCompressionQuality( $quality );
				if ( 'webp' === $format ) {
					$im->setOption( 'webp:method', '6' );
					if ( ! empty( $profile['webp_lossless'] ) ) {
						$im->setOption( 'webp:lossless', 'true' );
					}
				} else {
					$im->setOption( 'heic:speed', '6' );
				}
				$ok = $im->writeImage( $dst_path );
				$im->clear();
				clearstatcache( true, $dst_path );
				if ( $ok && file_exists( $dst_path ) && filesize( $dst_path ) > 0 ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				// Fallback to GD.
			}
		}

		$gd = $this->canvas_gd( $canvas );
		if ( ! $gd ) {
			return false;
		}

		$ok = false;
		if ( 'webp' === $format && function_exists( 'imagewebp' ) ) {
			$q  = ! empty( $profile['webp_lossless'] ) && defined( 'IMG_WEBP_LOSSLESS' ) ? IMG_WEBP_LOSSLESS : $quality;
			$ok = (bool) @imagewebp( $gd, $dst_path, $q );
		} elseif ( 'avif' === $format && function_exists( 'imageavif' ) ) {
			$ok = (bool) @imageavif( $gd, $dst_path, $quality, 6 );
		}

		clearstatcache( true, $dst_path );
		return $ok && file_exists( $dst_path ) && filesize( $dst_path ) > 0;
	}

	/**
	 * Whether the Imagick build can write the given format (cached).
	 *
	 * @param string $format Format name.
	 * @return bool
	 */
	private function imagick_supports( string $format ): bool {
		if ( null === $this->imagick_formats ) {
			try {
				$this->imagick_formats = class_exists( 'Imagick' ) ? array_map( 'strtoupper', \Imagick::queryFormats() ) : array();
			} catch ( \Throwable $e ) {
				$this->imagick_formats = array();
			}
		}
		return in_array( strtoupper( $format ), $this->imagick_formats, true );
	}

	/**
	 * Check that a palette-quantized PNG stays visually faithful to the canvas.
	 *
	 * Compares a 64x64 sample grid (RGBA, alpha-weighted) and rejects the candidate when the
	 * mean channel error is visible, e.g. on smooth gradients or photos with transparency.
	 *
	 * @param array<string, mixed> $canvas Canvas.
	 * @param string               $path   Quantized PNG path.
	 * @param string               $mode   Optimization mode.
	 * @return bool
	 */
	private function quantization_acceptable( array &$canvas, string $path, string $mode ): bool {
		$ref = $this->canvas_gd( $canvas );
		$cmp = function_exists( 'imagecreatefrompng' ) ? @imagecreatefrompng( $path ) : false;
		if ( ! $ref || ! $cmp ) {
			return false;
		}
		$w = imagesx( $ref );
		$h = imagesy( $ref );
		if ( imagesx( $cmp ) !== $w || imagesy( $cmp ) !== $h ) {
			return false;
		}

		$step_x = max( 1, (int) floor( $w / 64 ) );
		$step_y = max( 1, (int) floor( $h / 64 ) );
		$err    = 0.0;
		$n      = 0;
		for ( $y = 0; $y < $h; $y += $step_y ) {
			for ( $x = 0; $x < $w; $x += $step_x ) {
				$a = imagecolorsforindex( $ref, imagecolorat( $ref, $x, $y ) );
				$b = imagecolorsforindex( $cmp, imagecolorat( $cmp, $x, $y ) );
				// GD alpha: 0 = opaque, 127 = transparent. Weight colour error by opacity.
				$opacity = 1.0 - ( $a['alpha'] / 127.0 );
				$err    += $opacity * ( abs( $a['red'] - $b['red'] ) + abs( $a['green'] - $b['green'] ) + abs( $a['blue'] - $b['blue'] ) ) / 3.0;
				$err    += abs( $a['alpha'] - $b['alpha'] ) * 2.0;
				++$n;
			}
		}
		unset( $cmp );
		if ( 0 === $n ) {
			return false;
		}
		$limit = 'ultra' === $mode ? 5.0 : 2.5;
		return ( $err / $n ) <= $limit;
	}

	/**
	 * Make a truecolor copy of a GD image preserving alpha.
	 *
	 * @param \GdImage $src Source.
	 * @return \GdImage
	 */
	private function gd_clone( $src ) {
		$w   = imagesx( $src );
		$h   = imagesy( $src );
		$dst = imagecreatetruecolor( $w, $h );
		imagealphablending( $dst, false );
		imagesavealpha( $dst, true );
		imagecopy( $dst, $src, 0, 0, 0, 0, $w, $h );
		return $dst;
	}

	/**
	 * Read the raw ICC profile segment(s) of a JPEG (APP2) or PNG (iCCP chunk).
	 *
	 * @param string $path File path.
	 * @param string $mime MIME type.
	 * @return string Raw bytes ready to re-insert, or '' when none.
	 */
	private function read_icc_segment( string $path, string $mime ): string {
		$data = @file_get_contents( $path );
		if ( ! is_string( $data ) || strlen( $data ) < 16 ) {
			return '';
		}

		if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
			if ( "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
				return '';
			}
			$out = '';
			$pos = 2;
			$len = strlen( $data );
			while ( $pos + 4 <= $len && "\xFF" === $data[ $pos ] ) {
				$marker = ord( $data[ $pos + 1 ] );
				if ( 0xDA === $marker || 0xD9 === $marker ) {
					break;
				}
				$seg_len = ( ord( $data[ $pos + 2 ] ) << 8 ) | ord( $data[ $pos + 3 ] );
				if ( 0xE2 === $marker && 'ICC_PROFILE' === substr( $data, $pos + 4, 11 ) ) {
					$out .= substr( $data, $pos, 2 + $seg_len );
				}
				$pos += 2 + $seg_len;
			}
			return $out;
		}

		if ( 'image/png' === $mime && "\x89PNG\r\n\x1a\n" === substr( $data, 0, 8 ) ) {
			$pos = 8;
			$len = strlen( $data );
			while ( $pos + 12 <= $len ) {
				$chunk_len = unpack( 'N', substr( $data, $pos, 4 ) )[1];
				$type      = substr( $data, $pos + 4, 4 );
				if ( 'iCCP' === $type ) {
					return substr( $data, $pos, 12 + $chunk_len );
				}
				if ( 'IDAT' === $type || 'IEND' === $type ) {
					break;
				}
				$pos += 12 + $chunk_len;
			}
		}
		return '';
	}

	/**
	 * Re-embed a raw ICC segment into a GD-written JPEG or PNG.
	 *
	 * @param string $path    File path.
	 * @param string $mime    MIME type.
	 * @param string $segment Raw segment from read_icc_segment().
	 * @return void
	 */
	private function inject_icc_segment( string $path, string $mime, string $segment ): void {
		$data = @file_get_contents( $path );
		if ( ! is_string( $data ) || '' === $segment ) {
			return;
		}

		if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
			if ( "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
				return;
			}
			$insert_at = 2;
			// Keep the JFIF APP0 segment first, as the spec requires.
			if ( "\xFF\xE0" === substr( $data, 2, 2 ) ) {
				$insert_at = 4 + ( ( ord( $data[4] ) << 8 ) | ord( $data[5] ) );
			}
			@file_put_contents( $path, substr( $data, 0, $insert_at ) . $segment . substr( $data, $insert_at ) );
			return;
		}

		if ( 'image/png' === $mime && "\x89PNG\r\n\x1a\n" === substr( $data, 0, 8 ) && 'IHDR' === substr( $data, 12, 4 ) ) {
			$ihdr_end = 8 + 12 + unpack( 'N', substr( $data, 8, 4 ) )[1];
			if ( false !== strpos( substr( $data, 0, 4096 ), 'sRGB' ) ) {
				return; // sRGB and iCCP must not both be present.
			}
			@file_put_contents( $path, substr( $data, 0, $ihdr_end ) . $segment . substr( $data, $ihdr_end ) );
		}
	}
}
