<?php
/**
 * Content-aware adaptive image characteristic analyzer.
 *
 * Samples a 64x64 grid of each image to inspect palette complexity, alpha
 * transparency, local luminance edge entropy (smooth gradients vs busy textures),
 * and megapixel resolution in order to select an optimal per-image compression
 * ratio for JPEG, PNG, WebP, and AVIF.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Image_Analyzer {

	/**
	 * Analyze an image file and compute adaptive per-format compression targets.
	 *
	 * @param string $file_path Absolute path to image file.
	 * @param string        $mode      Optimization mode: 'smart', 'lossless', or 'ultra'.
	 * @param callable|null $pixels    Optional pixel reader `fn(int $x, int $y): int` returning a GD-style
	 *                                 ARGB integer, so an already-decoded image is not decoded again.
	 * @param int           $px_width  Width of the image behind $pixels (0 = use file header).
	 * @param int           $px_height Height of the image behind $pixels (0 = use file header).
	 * @return array<string, mixed>
	 */
	public function analyze( string $file_path, string $mode = 'smart', ?callable $pixels = null, int $px_width = 0, int $px_height = 0 ): array {
		$mode = in_array( $mode, array( 'smart', 'lossless', 'ultra' ), true ) ? $mode : 'smart';

		$info = @getimagesize( $file_path );
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return $this->default_profile( $mode, 'fallback' );
		}

		$width      = $px_width > 0 ? $px_width : (int) $info[0];
		$height     = $px_height > 0 ? $px_height : (int) $info[1];
		$mime       = (string) ( $info['mime'] ?? '' );
		$megapixels = ( $width * $height ) / 1000000.0;

		$metrics = $this->sample_image_metrics( $file_path, $mime, $width, $height, $pixels );

		$unique_colors   = (int) $metrics['unique_colors'];
		$has_alpha       = (bool) $metrics['has_alpha'];
		$mean_edge_delta = (float) $metrics['mean_edge_delta'];

		// Classify image content profile.
		if ( $has_alpha || $unique_colors < 128 ) {
			$profile = 'graphic';
			$reason  = $has_alpha
				? __( '含透明通道图像/图标（高保真抗锯齿策略）', 'wp-super-toolkit' )
				: __( '扁平图形/文字截图/Logo（低色彩复杂度高清晰策略）', 'wp-super-toolkit' );
		} elseif ( $mean_edge_delta <= 11.5 ) {
			$profile = 'smooth_photo';
			$reason  = __( '平滑渐变/人像/天空照片（防色带中等压缩策略）', 'wp-super-toolkit' );
		} else {
			$profile = 'detailed_photo';
			$reason  = __( '高纹理细节自然照片（高压缩率视觉无损策略）', 'wp-super-toolkit' );
		}

		// Base quality curves per profile & mode.
		$curves = array(
			'graphic'        => array(
				'lossless' => array( 'jpeg' => 92, 'webp' => 100, 'webp_lossless' => true, 'avif' => 85 ),
				'smart'    => array( 'jpeg' => 88, 'webp' => 90, 'webp_lossless' => false, 'avif' => 74 ),
				'ultra'    => array( 'jpeg' => 82, 'webp' => 82, 'webp_lossless' => false, 'avif' => 64 ),
			),
			'smooth_photo'   => array(
				'lossless' => array( 'jpeg' => 92, 'webp' => 92, 'webp_lossless' => false, 'avif' => 76 ),
				'smart'    => array( 'jpeg' => 83, 'webp' => 82, 'webp_lossless' => false, 'avif' => 64 ),
				'ultra'    => array( 'jpeg' => 75, 'webp' => 74, 'webp_lossless' => false, 'avif' => 54 ),
			),
			'detailed_photo' => array(
				'lossless' => array( 'jpeg' => 90, 'webp' => 90, 'webp_lossless' => false, 'avif' => 72 ),
				'smart'    => array( 'jpeg' => 76, 'webp' => 74, 'webp_lossless' => false, 'avif' => 54 ),
				'ultra'    => array( 'jpeg' => 68, 'webp' => 66, 'webp_lossless' => false, 'avif' => 45 ),
			),
		);

		$q = $curves[ $profile ][ $mode ];

		// Resolution-aware quality adjustment (skip for true lossless WebP).
		$mp_adjust = 0;
		if ( 'lossless' !== $mode ) {
			if ( $megapixels > 2.5 ) {
				$mp_adjust = -3;
			} elseif ( $megapixels < 0.15 ) {
				$mp_adjust = 4;
			}
		}

		$jpeg_q = max( 55, min( 95, (int) $q['jpeg'] + $mp_adjust ) );
		$webp_q = ! empty( $q['webp_lossless'] ) ? 100 : max( 52, min( 95, (int) $q['webp'] + $mp_adjust ) );
		$avif_q = max( 38, min( 90, (int) $q['avif'] + $mp_adjust ) );

		// Never re-encode a JPEG above the quality it was already saved at: doing so only
		// grows the file while adding a second generation of artifacts.
		$source_jpeg_q = null;
		if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
			$source_jpeg_q = $this->estimate_jpeg_quality( $file_path );
			if ( null !== $source_jpeg_q && $source_jpeg_q < $jpeg_q ) {
				$jpeg_q = max( 40, $source_jpeg_q );
			}
		}

		// Palette quantization (pngquant-style) for flat graphics, logos and screenshots.
		$png_quantize = 'graphic' === $profile && (
			( 'smart' === $mode && $unique_colors <= 512 ) || 'ultra' === $mode
		);

		return array(
			'profile'         => $profile,
			'profile_reason'  => $reason,
			'mode'            => $mode,
			'width'           => $width,
			'height'          => $height,
			'mime'            => $mime,
			'megapixels'      => round( $megapixels, 3 ),
			'unique_colors'   => $unique_colors,
			'has_alpha'       => $has_alpha,
			'mean_edge_delta' => round( $mean_edge_delta, 2 ),
			'jpeg_quality'    => $jpeg_q,
			'png_compression' => 9,
			'png_quantize'    => $png_quantize,
			'source_jpeg_q'   => $source_jpeg_q,
			'webp_quality'    => $webp_q,
			'webp_lossless'   => (bool) $q['webp_lossless'],
			'avif_quality'    => $avif_q,
		);
	}

	/**
	 * Sample a 64x64 pixel grid from a supplied pixel reader, or by decoding the file with GD.
	 *
	 * @param string        $file_path Image path.
	 * @param string        $mime      MIME type.
	 * @param int           $width     Width.
	 * @param int           $height    Height.
	 * @param callable|null $pixels    Optional pixel reader returning GD-style ARGB integers.
	 * @return array{unique_colors: int, has_alpha: bool, mean_edge_delta: float}
	 */
	private function sample_image_metrics( string $file_path, string $mime, int $width, int $height, ?callable $pixels = null ): array {
		if ( null === $pixels && function_exists( 'imagecreatetruecolor' ) ) {
			$src = $this->load_gd_image( $file_path, $mime );
			if ( $src ) {
				if ( function_exists( 'imagepalettetotruecolor' ) && ! imageistruecolor( $src ) ) {
					imagepalettetotruecolor( $src );
				}
				$pixels = static function ( int $x, int $y ) use ( $src ): int {
					return imagecolorat( $src, $x, $y );
				};
			}
		}

		if ( null === $pixels || $width <= 0 || $height <= 0 ) {
			return array(
				'unique_colors'   => 256,
				'has_alpha'       => 'image/png' === $mime,
				'mean_edge_delta' => 12.0,
			);
		}

		$sample_w = min( 64, max( 8, $width ) );
		$sample_h = min( 64, max( 8, $height ) );

		$buckets   = array();
		$has_alpha = false;
		$deltas    = 0.0;
		$pairs     = 0;

		// Direct stride sampling on the full-resolution image avoids box-filter blurring of high-frequency texture.
		$step_x = max( 1, (int) floor( $width / $sample_w ) );
		$step_y = max( 1, (int) floor( $height / $sample_h ) );

		for ( $sy = 0; $sy < $sample_h; $sy++ ) {
			$y = min( $height - 1, $sy * $step_y );
			for ( $sx = 0; $sx < $sample_w; $sx++ ) {
				$x    = min( $width - 1, $sx * $step_x );
				$rgba = $pixels( $x, $y );
				$a    = ( $rgba >> 24 ) & 0x7F;
				$r    = ( $rgba >> 16 ) & 0xFF;
				$g    = ( $rgba >> 8 ) & 0xFF;
				$b    = $rgba & 0xFF;

				if ( $a > 2 ) {
					$has_alpha = true;
				}

				// Quantize into 5-bit per channel color buckets to measure true color variety.
				$bucket             = ( ( $r >> 3 ) << 10 ) | ( ( $g >> 3 ) << 5 ) | ( $b >> 3 );
				$buckets[ $bucket ] = true;

				$y_luma = 0.299 * $r + 0.587 * $g + 0.114 * $b;

				// Measure local high-frequency detail against immediate neighbors (+2px stride avoids 2x2 subsampling artifacts).
				$nx = min( $width - 1, $x + 2 );
				if ( $nx !== $x ) {
					$nr      = $pixels( $nx, $y );
					$n_luma  = 0.299 * ( ( $nr >> 16 ) & 0xFF ) + 0.587 * ( ( $nr >> 8 ) & 0xFF ) + 0.114 * ( $nr & 0xFF );
					$deltas += abs( $y_luma - $n_luma );
					++$pairs;
				}
				$ny = min( $height - 1, $y + 2 );
				if ( $ny !== $y ) {
					$nd      = $pixels( $x, $ny );
					$d_luma  = 0.299 * ( ( $nd >> 16 ) & 0xFF ) + 0.587 * ( ( $nd >> 8 ) & 0xFF ) + 0.114 * ( $nd & 0xFF );
					$deltas += abs( $y_luma - $d_luma );
					++$pairs;
				}
			}
		}

		// PHP 8.5 safe: never call imagedestroy(); simply drop references.
		unset( $src, $pixels );

		return array(
			'unique_colors'   => count( $buckets ),
			'has_alpha'       => $has_alpha,
			'mean_edge_delta' => $pairs > 0 ? ( $deltas / $pairs ) : 12.0,
		);
	}

	/**
	 * Estimate the IJG quality a JPEG was saved at by reading its luminance quantization table.
	 *
	 * Compares the sum of the first DQT table against the IJG standard luminance table and
	 * inverts libjpeg's quality scaling. Accurate to within a couple of points for files
	 * written by libjpeg, Photoshop, GD and ImageMagick.
	 *
	 * @param string $file_path JPEG file path.
	 * @return int|null Estimated quality 1-100, or null when it cannot be determined.
	 */
	public function estimate_jpeg_quality( string $file_path ): ?int {
		$fh = @fopen( $file_path, 'rb' );
		if ( ! $fh ) {
			return null;
		}
		$data = (string) fread( $fh, 262144 );
		fclose( $fh );

		$len = strlen( $data );
		if ( $len < 4 || "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
			return null;
		}

		$pos = 2;
		while ( $pos + 4 <= $len ) {
			if ( "\xFF" !== $data[ $pos ] ) {
				return null;
			}
			$marker = ord( $data[ $pos + 1 ] );
			if ( 0xFF === $marker ) {
				++$pos;
				continue;
			}
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				break; // Start of scan / end of image: no DQT found before image data.
			}
			$seg_len = ( ord( $data[ $pos + 2 ] ) << 8 ) | ord( $data[ $pos + 3 ] );
			if ( 0xDB === $marker ) {
				$p   = $pos + 4;
				$end = min( $len, $pos + 2 + $seg_len );
				while ( $p < $end ) {
					$pq_tq     = ord( $data[ $p ] );
					$precision = $pq_tq >> 4;
					$table_id  = $pq_tq & 0x0F;
					++$p;
					$sum = 0;
					for ( $i = 0; $i < 64 && $p < $end; $i++ ) {
						if ( 1 === $precision ) {
							$sum += ( ord( $data[ $p ] ) << 8 ) | ord( $data[ $p + 1 ] );
							$p   += 2;
						} else {
							$sum += ord( $data[ $p ] );
							++$p;
						}
					}
					if ( 0 === $table_id && $sum > 0 ) {
						// Sum of the IJG Annex K standard luminance table.
						$scale = ( $sum * 100.0 ) / 3688.0;
						$q     = $scale <= 100.0 ? ( 200.0 - $scale ) / 2.0 : 5000.0 / $scale;
						return max( 1, min( 100, (int) round( $q ) ) );
					}
				}
			}
			$pos += 2 + $seg_len;
		}
		return null;
	}

	/**
	 * Load a GD image instance from path and MIME type.
	 *
	 * @param string $file_path Image file path.
	 * @param string $mime      Image MIME type.
	 * @return \GdImage|false
	 */
	public function load_gd_image( string $file_path, string $mime ) {
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				return function_exists( 'imagecreatefromjpeg' ) ? @imagecreatefromjpeg( $file_path ) : false;
			case 'image/png':
				return function_exists( 'imagecreatefrompng' ) ? @imagecreatefrompng( $file_path ) : false;
			case 'image/webp':
				return function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $file_path ) : false;
			case 'image/avif':
				return function_exists( 'imagecreatefromavif' ) ? @imagecreatefromavif( $file_path ) : false;
			case 'image/gif':
				return function_exists( 'imagecreatefromgif' ) ? @imagecreatefromgif( $file_path ) : false;
			default:
				return false;
		}
	}

	/**
	 * Fallback profile when image cannot be sampled.
	 *
	 * @param string $mode   Mode.
	 * @param string $reason Profile key.
	 * @return array<string, mixed>
	 */
	private function default_profile( string $mode, string $reason ): array {
		return array(
			'profile'         => $reason,
			'profile_reason'  => __( '默认平衡压缩策略', 'wp-super-toolkit' ),
			'mode'            => $mode,
			'width'           => 0,
			'height'          => 0,
			'mime'            => '',
			'megapixels'      => 0.0,
			'unique_colors'   => 0,
			'has_alpha'       => false,
			'mean_edge_delta' => 0.0,
			'jpeg_quality'    => 'ultra' === $mode ? 72 : ( 'lossless' === $mode ? 92 : 80 ),
			'png_compression' => 9,
			'png_quantize'    => false,
			'source_jpeg_q'   => null,
			'webp_quality'    => 'ultra' === $mode ? 70 : ( 'lossless' === $mode ? 92 : 78 ),
			'webp_lossless'   => 'lossless' === $mode,
			'avif_quality'    => 'ultra' === $mode ? 50 : ( 'lossless' === $mode ? 74 : 60 ),
		);
	}
}
