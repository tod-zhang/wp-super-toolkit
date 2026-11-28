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
	 * @param string $mode      Optimization mode: 'smart', 'lossless', or 'ultra'.
	 * @return array<string, mixed>
	 */
	public function analyze( string $file_path, string $mode = 'smart' ): array {
		$mode = in_array( $mode, array( 'smart', 'lossless', 'ultra' ), true ) ? $mode : 'smart';

		$info = @getimagesize( $file_path );
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return $this->default_profile( $mode, 'fallback' );
		}

		$width      = (int) $info[0];
		$height     = (int) $info[1];
		$mime       = (string) ( $info['mime'] ?? '' );
		$megapixels = ( $width * $height ) / 1000000.0;

		$metrics = $this->sample_image_metrics( $file_path, $mime, $width, $height );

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
			'webp_quality'    => $webp_q,
			'webp_lossless'   => (bool) $q['webp_lossless'],
			'avif_quality'    => $avif_q,
		);
	}

	/**
	 * Sample a 64x64 pixel grid using GD (preferred for speed) or Imagick.
	 *
	 * @param string $file_path Image path.
	 * @param string $mime      MIME type.
	 * @param int    $width     Original width.
	 * @param int    $height    Original height.
	 * @return array{unique_colors: int, has_alpha: bool, mean_edge_delta: float}
	 */
	private function sample_image_metrics( string $file_path, string $mime, int $width, int $height ): array {
		if ( function_exists( 'imagecreatetruecolor' ) ) {
			$src = $this->load_gd_image( $file_path, $mime );
			if ( $src ) {
				if ( function_exists( 'imagepalettetotruecolor' ) && ! imageistruecolor( $src ) ) {
					imagepalettetotruecolor( $src );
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
						$rgba = imagecolorat( $src, $x, $y );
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
							$nr     = imagecolorat( $src, $nx, $y );
							$n_luma = 0.299 * ( ( $nr >> 16 ) & 0xFF ) + 0.587 * ( ( $nr >> 8 ) & 0xFF ) + 0.114 * ( $nr & 0xFF );
							$deltas += abs( $y_luma - $n_luma );
							++$pairs;
						}
						$ny = min( $height - 1, $y + 2 );
						if ( $ny !== $y ) {
							$nd     = imagecolorat( $src, $x, $ny );
							$d_luma = 0.299 * ( ( $nd >> 16 ) & 0xFF ) + 0.587 * ( ( $nd >> 8 ) & 0xFF ) + 0.114 * ( $nd & 0xFF );
							$deltas += abs( $y_luma - $d_luma );
							++$pairs;
						}
					}
				}

				// PHP 8.5 safe: never call imagedestroy(); simply unset resources.
				unset( $src );

				return array(
					'unique_colors'   => count( $buckets ),
					'has_alpha'       => $has_alpha,
					'mean_edge_delta' => $pairs > 0 ? ( $deltas / $pairs ) : 12.0,
				);
			}
		}

		return array(
			'unique_colors'   => 256,
			'has_alpha'       => 'image/png' === $mime,
			'mean_edge_delta' => 12.0,
		);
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
			'webp_quality'    => 'ultra' === $mode ? 70 : ( 'lossless' === $mode ? 92 : 78 ),
			'webp_lossless'   => 'lossless' === $mode,
			'avif_quality'    => 'ultra' === $mode ? 50 : ( 'lossless' === $mode ? 74 : 60 ),
		);
	}
}
