<?php
/**
 * Imagify-like WordPress Image Optimizer module.
 *
 * Hooks uploads, adds Media Library status/actions column, runs chunked bulk
 * optimization, rewrites frontend <img> tags into <picture> WebP/AVIF elements,
 * and generates Apache (.htaccess) & Nginx transparent rewrite snippets.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Image_Optimizer {

	/**
	 * Image processing engine.
	 *
	 * @var WPST_Image_Engine
	 */
	public WPST_Image_Engine $engine;

	/**
	 * Constructor.
	 *
	 * @param WPST_Image_Engine|null $engine Optional engine instance.
	 */
	public function __construct( ?WPST_Image_Engine $engine = null ) {
		$this->engine = $engine ?? new WPST_Image_Engine();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$settings = $this->get_settings();

		if ( ! empty( $settings['auto_optimize'] ) ) {
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_upload_generate_metadata' ), 20, 2 );
		}

		// Clean up siblings and backups when an attachment is deleted.
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );

		// Media Library UI column.
		if ( is_admin() ) {
			add_filter( 'manage_media_columns', array( $this, 'add_media_column' ) );
			add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
		}

		// Standalone <picture> buffer only if Performance module is disabled (otherwise Performance pipeline calls rewrite_html_to_picture).
		$modules = get_option( 'wpst_modules_settings', array() );
		if ( 'picture' === $settings['delivery_mode'] && empty( $modules['performance'] ) && ! is_admin() ) {
			add_action( 'template_redirect', array( $this, 'start_picture_buffer' ), 5 );
		}
	}

	/**
	 * Get image optimizer settings with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$defaults = array(
			'auto_optimize'    => true,
			'mode'             => 'smart',
			'generate_webp'    => true,
			'generate_avif'    => true,
			'backup_originals' => true,
			'strip_exif'       => true,
			'max_width'        => 2560,
			'max_height'       => 2560,
			'delivery_mode'    => 'picture', // picture, rewrite, off
			'optimize_thumbs'  => true,
			'exclude_classes'  => 'no-webp,skip-lazy',
		);
		$saved = get_option( 'wpst_image_optimizer_settings', array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * Auto-optimize newly uploaded attachment and all generated intermediate sizes.
	 *
	 * @param array<string, mixed> $metadata      Attachment metadata.
	 * @param int                  $attachment_id Attachment ID.
	 * @return array<string, mixed>
	 */
	public function on_upload_generate_metadata( array $metadata, int $attachment_id ): array {
		$res = $this->optimize_attachment( $attachment_id, $metadata, null, false );
		// Return the metadata with corrected dimensions/filesizes; WordPress saves it.
		return isset( $res['metadata'] ) && is_array( $res['metadata'] ) ? $res['metadata'] : $metadata;
	}

	/**
	 * Optimize a WordPress attachment (main file + intermediate sizes) and save stats in post meta.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Optional metadata array.
	 * @param string|null               $force_mode    Optional mode override.
	 * @param bool                      $save_metadata Persist updated attachment metadata (false when the caller saves it, e.g. upload filter).
	 * @return array<string, mixed>
	 */
	public function optimize_attachment( int $attachment_id, ?array $metadata = null, ?string $force_mode = null, bool $save_metadata = true ): array {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || ! file_exists( $file ) ) {
			return $this->record_failure( $attachment_id, __( '未找到附件对应的本地图片文件。', 'wp-super-toolkit' ) );
		}

		$settings = $this->get_settings();
		if ( null !== $force_mode ) {
			$settings['mode'] = $force_mode;
		}

		$upload                      = wp_upload_dir();
		$settings['uploads_basedir'] = (string) ( $upload['basedir'] ?? '' );
		$settings['backup_dir']      = '' !== $settings['uploads_basedir'] ? trailingslashit( $settings['uploads_basedir'] ) . 'wpst-backup' : '';

		$main_res = $this->engine->optimize_file( $file, $settings );
		if ( empty( $main_res['success'] ) ) {
			return $this->record_failure( $attachment_id, (string) ( $main_res['error'] ?? __( '优化失败。', 'wp-super-toolkit' ) ) );
		}

		$total_orig = (int) $main_res['original_bytes'];
		$total_best = (int) $main_res['best_bytes'];
		$total_opt  = (int) $main_res['optimized_bytes'];
		$total_webp = (int) $main_res['webp_bytes'];
		$total_avif = (int) $main_res['avif_bytes'];
		$thumbs     = array();

		if ( null === $metadata && function_exists( 'wp_get_attachment_metadata' ) ) {
			$meta = wp_get_attachment_metadata( $attachment_id );
			if ( is_array( $meta ) ) {
				$metadata = $meta;
			}
		}

		// Keep attachment metadata in sync with what is now on disk.
		$metadata_changed = false;
		if ( is_array( $metadata ) ) {
			if ( ! empty( $main_res['resized'] ) ) {
				$metadata['width']  = (int) $main_res['width'];
				$metadata['height'] = (int) $main_res['height'];
				$metadata_changed   = true;
			}
			if ( isset( $metadata['filesize'] ) ) {
				$metadata['filesize'] = (int) $main_res['optimized_bytes'];
				$metadata_changed     = true;
			}
		}

		if ( ! empty( $settings['optimize_thumbs'] ) && is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$base_dir = dirname( $file );
			$thumb_opts = $settings;
			$thumb_opts['max_width']  = 0;
			$thumb_opts['max_height'] = 0;

			foreach ( $metadata['sizes'] as $size_name => $size_info ) {
				if ( empty( $size_info['file'] ) ) {
					continue;
				}
				$thumb_file = $base_dir . '/' . $size_info['file'];
				if ( ! file_exists( $thumb_file ) ) {
					continue;
				}
				$t_res = $this->engine->optimize_file( $thumb_file, $thumb_opts );
				if ( ! empty( $t_res['success'] ) ) {
					$total_orig += (int) $t_res['original_bytes'];
					$total_best += (int) $t_res['best_bytes'];
					$total_opt  += (int) $t_res['optimized_bytes'];
					$total_webp += (int) $t_res['webp_bytes'];
					$total_avif += (int) $t_res['avif_bytes'];
					$thumbs[ $size_name ] = array(
						'file'        => $thumb_file,
						'backup_path' => $t_res['backup_path'],
						'webp'        => ! empty( $t_res['webp_path'] ),
						'avif'        => ! empty( $t_res['avif_path'] ),
					);
					if ( isset( $metadata['sizes'][ $size_name ]['filesize'] ) ) {
						$metadata['sizes'][ $size_name ]['filesize'] = (int) $t_res['optimized_bytes'];
						$metadata_changed                            = true;
					}
				}
			}
		}

		$saved_bytes   = max( 0, $total_orig - $total_best );
		$percent_saved = $total_orig > 0 ? round( ( $saved_bytes / $total_orig ) * 100, 2 ) : 0.0;

		$record = array(
			'status'          => 'optimized',
			'mode'            => $settings['mode'],
			'profile'         => $main_res['profile'],
			'profile_reason'  => $main_res['profile_reason'],
			'qualities'       => $main_res['qualities'],
			'original_bytes'  => $total_orig,
			'optimized_bytes' => $total_opt,
			'webp_bytes'      => $total_webp,
			'avif_bytes'      => $total_avif,
			'best_bytes'      => $total_best,
			'saved_bytes'     => $saved_bytes,
			'percent_saved'   => $percent_saved,
			'has_webp'        => ! empty( $main_res['webp_path'] ),
			'has_avif'        => ! empty( $main_res['avif_path'] ),
			'backup_path'     => $main_res['backup_path'],
			'thumbs'          => $thumbs,
			'optimized_at'    => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
		);

		update_post_meta( $attachment_id, '_wpst_image_opt_meta', $record );

		if ( $metadata_changed && $save_metadata && function_exists( 'wp_update_attachment_metadata' ) ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		return array_merge( array( 'success' => true, 'metadata' => $metadata ), $record );
	}

	/**
	 * Store a failed optimization so bulk runs skip it instead of retrying forever.
	 *
	 * The Media Library shows the error with a retry button; retrying overwrites this record.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $error         Error message.
	 * @return array<string, mixed>
	 */
	private function record_failure( int $attachment_id, string $error ): array {
		update_post_meta(
			$attachment_id,
			'_wpst_image_opt_meta',
			array(
				'status'       => 'failed',
				'error'        => $error,
				'optimized_at' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return array(
			'success' => false,
			'error'   => $error,
		);
	}

	/**
	 * Restore an attachment and its thumbnails from backups.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function restore_attachment( int $attachment_id ): bool {
		$file = get_attached_file( $attachment_id );
		$meta = get_post_meta( $attachment_id, '_wpst_image_opt_meta', true );
		if ( ! is_string( $file ) || ! is_array( $meta ) ) {
			return false;
		}

		$ok = $this->engine->restore_file( $file, (string) ( $meta['backup_path'] ?? '' ) );
		if ( ! empty( $meta['thumbs'] ) && is_array( $meta['thumbs'] ) ) {
			foreach ( $meta['thumbs'] as $t ) {
				if ( ! empty( $t['file'] ) ) {
					$this->engine->restore_file( (string) $t['file'], (string) ( $t['backup_path'] ?? '' ) );
				}
			}
		}

		delete_post_meta( $attachment_id, '_wpst_image_opt_meta' );
		return $ok;
	}

	/**
	 * Clean up sibling .webp/.avif and backups when attachment is deleted.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function on_delete_attachment( int $attachment_id ): void {
		$file = get_attached_file( $attachment_id );
		$meta = get_post_meta( $attachment_id, '_wpst_image_opt_meta', true );
		if ( is_string( $file ) && '' !== $file ) {
			@unlink( $file . '.webp' );
			@unlink( $file . '.avif' );
		}
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['backup_path'] ) && file_exists( (string) $meta['backup_path'] ) ) {
				@unlink( (string) $meta['backup_path'] );
			}
			if ( ! empty( $meta['thumbs'] ) && is_array( $meta['thumbs'] ) ) {
				foreach ( $meta['thumbs'] as $t ) {
					if ( ! empty( $t['file'] ) ) {
						@unlink( (string) $t['file'] . '.webp' );
						@unlink( (string) $t['file'] . '.avif' );
					}
					if ( ! empty( $t['backup_path'] ) && file_exists( (string) $t['backup_path'] ) ) {
						@unlink( (string) $t['backup_path'] );
					}
				}
			}
		}
	}

	/**
	 * Compute global Media Library optimization summary statistics.
	 *
	 * @return array<string, mixed>
	 */
	public function get_library_stats(): array {
		global $wpdb;
		$total_images = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_type = 'attachment'
			   AND post_mime_type IN ('image/jpeg','image/jpg','image/png','image/webp')"
		);

		$rows = $wpdb->get_results(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wpst_image_opt_meta'",
			ARRAY_A
		);

		$optimized_count = 0;
		$failed_count    = 0;
		$orig_total      = 0;
		$saved_total     = 0;
		$webp_count      = 0;
		$avif_count      = 0;

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$m = maybe_unserialize( $row['meta_value'] );
				if ( is_array( $m ) && ( $m['status'] ?? '' ) === 'failed' ) {
					++$failed_count;
				} elseif ( is_array( $m ) && ( $m['status'] ?? '' ) === 'optimized' ) {
					++$optimized_count;
					$orig_total  += (int) ( $m['original_bytes'] ?? 0 );
					$saved_total += (int) ( $m['saved_bytes'] ?? 0 );
					if ( ! empty( $m['has_webp'] ) ) {
						++$webp_count;
					}
					if ( ! empty( $m['has_avif'] ) ) {
						++$avif_count;
					}
				}
			}
		}

		return array(
			'total_images'     => $total_images,
			'optimized_images' => $optimized_count,
			'failed_images'    => $failed_count,
			'pending_images'   => max( 0, $total_images - $optimized_count - $failed_count ),
			'original_bytes'   => $orig_total,
			'saved_bytes'      => $saved_total,
			'percent_saved'    => $orig_total > 0 ? round( ( $saved_total / $orig_total ) * 100, 1 ) : 0.0,
			'webp_count'       => $webp_count,
			'avif_count'       => $avif_count,
		);
	}

	/**
	 * Process a chunk of unoptimized Media Library images (for AJAX/REST bulk optimizer).
	 *
	 * @param int $limit Batch size.
	 * @return array<string, mixed>
	 */
	public function process_bulk_batch( int $limit = 5 ): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wpst_image_opt_meta'
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type IN ('image/jpeg','image/jpg','image/png','image/webp')
				   AND pm.meta_id IS NULL
				 ORDER BY p.ID DESC
				 LIMIT %d",
				max( 1, $limit )
			)
		);

		$results = array();
		if ( is_array( $ids ) ) {
			foreach ( $ids as $att_id ) {
				$res       = $this->optimize_attachment( (int) $att_id );
				$results[] = array(
					'id'            => (int) $att_id,
					'success'       => ! empty( $res['success'] ),
					'percent_saved' => (float) ( $res['percent_saved'] ?? 0 ),
					'profile'       => (string) ( $res['profile'] ?? '' ),
					'error'         => (string) ( $res['error'] ?? '' ),
				);
			}
		}

		return array(
			'processed' => count( $results ),
			'results'   => $results,
			'stats'     => $this->get_library_stats(),
		);
	}

	/**
	 * Start standalone output buffer when Performance module is inactive.
	 *
	 * @return void
	 */
	public function start_picture_buffer(): void {
		ob_start( array( $this, 'rewrite_html_to_picture' ) );
	}

	/**
	 * Rewrite frontend <img> tags into <picture> with AVIF and WebP <source> elements.
	 *
	 * Preserves existing <picture> elements, skips excluded classes and non-local/SVG images,
	 * and checks disk existence for `.avif` and `.webp` siblings (including `srcset` URLs).
	 *
	 * @param string                    $html    Full HTML document or fragment.
	 * @param array<string, string>|null $uploads Optional override `['baseurl' => ..., 'basedir' => ...]` for testing.
	 * @return string
	 */
	public function rewrite_html_to_picture( string $html, ?array $uploads = null ): string {
		$settings = $this->get_settings();
		if ( 'picture' !== $settings['delivery_mode'] || '' === $html || stripos( $html, '<img' ) === false ) {
			return $html;
		}

		if ( null === $uploads && function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir();
		}
		$baseurl = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' );
		$basedir = rtrim( (string) ( $uploads['basedir'] ?? '' ), '/\\' );
		if ( '' === $baseurl || '' === $basedir ) {
			return $html;
		}

		$exclude_classes = array_filter( array_map( 'trim', explode( ',', (string) ( $settings['exclude_classes'] ?? '' ) ) ) );

		// Protect existing <picture>...</picture> blocks from double-wrapping.
		$protected = array();
		$html      = (string) preg_replace_callback(
			'#<picture\b[^>]*>.*?</picture>#is',
			static function ( array $m ) use ( &$protected ): string {
				$key               = '<!--WPST_PICTURE_' . count( $protected ) . '-->';
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		);

		$html = (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			function ( array $m ) use ( $baseurl, $basedir, $exclude_classes ): string {
				$img = $m[0];

				// Skip excluded classes.
				if ( ! empty( $exclude_classes ) && preg_match( '/\bclass=["\']([^"\']+)["\']/i', $img, $cm ) ) {
					$classes = preg_split( '/\s+/', $cm[1] ) ?: array();
					foreach ( $exclude_classes as $ex ) {
						if ( in_array( $ex, $classes, true ) ) {
							return $img;
						}
					}
				}

				if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $img, $sm ) ) {
					return $img;
				}
				$src = $sm[1];
				if ( ! str_starts_with( $src, $baseurl ) || ! preg_match( '/\.(jpe?g|png)(\?.*)?$/i', $src ) ) {
					return $img;
				}

				$clean_src = strtok( $src, '?' ) ?: $src;
				$rel       = substr( $clean_src, strlen( $baseurl ) );
				$disk_path = $basedir . $rel;

				$has_avif = file_exists( $disk_path . '.avif' );
				$has_webp = file_exists( $disk_path . '.webp' );

				if ( ! $has_avif && ! $has_webp ) {
					return $img;
				}

				$sizes_attr = '';
				if ( preg_match( '/\bsizes=["\']([^"\']+)["\']/i', $img, $szm ) ) {
					$sizes_attr = ' sizes="' . esc_attr( $szm[1] ) . '"';
				}

				$orig_srcset = '';
				if ( preg_match( '/\bsrcset=["\']([^"\']+)["\']/i', $img, $ssm ) ) {
					$orig_srcset = $ssm[1];
				}

				$sources = '';
				if ( $has_avif ) {
					$avif_srcset = '' !== $orig_srcset
						? $this->convert_srcset_extension( $orig_srcset, '.avif', $baseurl, $basedir )
						: $clean_src . '.avif';
					$sources    .= '<source type="image/avif" srcset="' . esc_attr( $avif_srcset ) . '"' . $sizes_attr . '>';
				}
				if ( $has_webp ) {
					$webp_srcset = '' !== $orig_srcset
						? $this->convert_srcset_extension( $orig_srcset, '.webp', $baseurl, $basedir )
						: $clean_src . '.webp';
					$sources    .= '<source type="image/webp" srcset="' . esc_attr( $webp_srcset ) . '"' . $sizes_attr . '>';
				}

				return '<picture class="wpst-picture">' . $sources . $img . '</picture>';
			},
			$html
		);

		if ( ! empty( $protected ) ) {
			$html = strtr( $html, $protected );
		}

		return $html;
	}

	/**
	 * Convert srcset URLs to `.webp` or `.avif` siblings when they exist on disk.
	 *
	 * @param string $srcset  Original srcset string.
	 * @param string $ext     '.webp' or '.avif'.
	 * @param string $baseurl Uploads base URL.
	 * @param string $basedir Uploads base dir.
	 * @return string
	 */
	private function convert_srcset_extension( string $srcset, string $ext, string $baseurl, string $basedir ): string {
		$entries = array_map( 'trim', explode( ',', $srcset ) );
		$out     = array();
		foreach ( $entries as $entry ) {
			if ( '' === $entry ) {
				continue;
			}
			$parts = preg_split( '/\s+/', $entry, 2 );
			$url   = (string) ( $parts[0] ?? '' );
			$desc  = isset( $parts[1] ) ? ' ' . $parts[1] : '';
			if ( str_starts_with( $url, $baseurl ) ) {
				$clean = strtok( $url, '?' ) ?: $url;
				$disk  = $basedir . substr( $clean, strlen( $baseurl ) );
				if ( file_exists( $disk . $ext ) ) {
					$url = $clean . $ext;
				}
			}
			$out[] = $url . $desc;
		}
		return implode( ', ', $out );
	}

	/**
	 * Generate Apache (.htaccess) transparent AVIF/WebP rewrite rules.
	 *
	 * @return string
	 */
	public function get_apache_rewrite_rules(): string {
		return <<<'APACHE'
# BEGIN WP Super Toolkit WebP/AVIF Rewrite
<IfModule mod_rewrite.c>
RewriteEngine On

# Serve AVIF when browser supports it and .avif sibling exists
RewriteCond %{HTTP_ACCEPT} image/avif
RewriteCond %{REQUEST_FILENAME} \.(jpe?g|png)$ [NC]
RewriteCond %{REQUEST_FILENAME}.avif -f
RewriteRule ^(.+)\.(jpe?g|png)$ $1.$2.avif [T=image/avif,E=REQUEST_image,L]

# Serve WebP when browser supports it and .webp sibling exists
RewriteCond %{HTTP_ACCEPT} image/webp
RewriteCond %{REQUEST_FILENAME} \.(jpe?g|png)$ [NC]
RewriteCond %{REQUEST_FILENAME}.webp -f
RewriteRule ^(.+)\.(jpe?g|png)$ $1.$2.webp [T=image/webp,E=REQUEST_image,L]
</IfModule>

<IfModule mod_headers.c>
Header append Vary Accept env=REQUEST_image
</IfModule>

<IfModule mod_mime.c>
AddType image/avif .avif
AddType image/webp .webp
</IfModule>
# END WP Super Toolkit WebP/AVIF Rewrite
APACHE;
	}

	/**
	 * Generate Nginx server config snippet for transparent AVIF/WebP serving.
	 *
	 * @return string
	 */
	public function get_nginx_rewrite_rules(): string {
		return <<<'NGINX'
# 在 http {} 块中添加以下 map 指令：
map $http_accept $wpst_avif_suffix {
    default "";
    "~*image/avif" ".avif";
}
map $http_accept $wpst_webp_suffix {
    default "";
    "~*image/webp" ".webp";
}

# 在对应站点的 server {} 块中添加：
location ~* ^/wp-content/uploads/.+\.(jpe?g|png)$ {
    add_header Vary Accept;
    expires 365d;
    try_files $uri$wpst_avif_suffix $uri$wpst_webp_suffix $uri =404;
}
NGINX;
	}

	/**
	 * Add Media Library optimization status column.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_media_column( array $columns ): array {
		$columns['wpst_image_opt'] = __( '图片优化 (WP Toolkit)', 'wp-super-toolkit' );
		return $columns;
	}

	/**
	 * Render Media Library optimization column cell.
	 *
	 * @param string $column        Column key.
	 * @param int    $attachment_id Attachment ID.
	 * @return void
	 */
	public function render_media_column( string $column, int $attachment_id ): void {
		if ( 'wpst_image_opt' !== $column ) {
			return;
		}

		$mime = get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/jpg', 'image/png', 'image/webp' ), true ) ) {
			echo '<span style="color:#888;">' . esc_html__( '不适用', 'wp-super-toolkit' ) . '</span>';
			return;
		}

		$meta = get_post_meta( $attachment_id, '_wpst_image_opt_meta', true );
		if ( is_array( $meta ) && ( $meta['status'] ?? '' ) === 'optimized' ) {
			$orig_kb = round( ( (int) $meta['original_bytes'] ) / 1024, 1 );
			$best_kb = round( ( (int) $meta['best_bytes'] ) / 1024, 1 );
			echo '<div class="wpst-media-stat">';
			echo '<strong>' . esc_html( sprintf( __( '已节省 %s%%', 'wp-super-toolkit' ), $meta['percent_saved'] ) ) . '</strong><br>';
			echo '<small>' . esc_html( "{$orig_kb}KB → {$best_kb}KB" ) . '</small><br>';
			echo '<small>';
			echo ! empty( $meta['has_webp'] ) ? '<span style="color:#00a32a;">WebP ✓</span> ' : '';
			echo ! empty( $meta['has_avif'] ) ? '<span style="color:#00a32a;">AVIF ✓</span>' : '';
			echo '</small><br>';
			echo '<button type="button" class="button button-small wpst-restore-img" data-id="' . esc_attr( (string) $attachment_id ) . '">' . esc_html__( '恢复原图', 'wp-super-toolkit' ) . '</button>';
			echo '</div>';
		} elseif ( is_array( $meta ) && ( $meta['status'] ?? '' ) === 'failed' ) {
			echo '<div class="wpst-media-stat">';
			echo '<span style="color:#d63638;">' . esc_html__( '优化失败', 'wp-super-toolkit' ) . '</span><br>';
			echo '<small>' . esc_html( (string) ( $meta['error'] ?? '' ) ) . '</small><br>';
			echo '<button type="button" class="button button-small wpst-opt-single-img" data-id="' . esc_attr( (string) $attachment_id ) . '">' . esc_html__( '重试', 'wp-super-toolkit' ) . '</button>';
			echo '</div>';
		} else {
			echo '<button type="button" class="button button-small wpst-opt-single-img" data-id="' . esc_attr( (string) $attachment_id ) . '">' . esc_html__( '立即优化', 'wp-super-toolkit' ) . '</button>';
		}
	}
}
