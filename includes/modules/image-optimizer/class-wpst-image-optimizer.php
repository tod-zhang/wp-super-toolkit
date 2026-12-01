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
	 * Output buffer level opened by this class (0 when none is open).
	 *
	 * @var int
	 */
	private int $buffer_level = 0;

	/**
	 * Image processing engine.
	 *
	 * @var WPST_Image_Engine
	 */
	public WPST_Image_Engine $engine;

	/** Option holding attachment IDs waiting for background optimization. */
	/**
	 * Option holding the random part of the backup folder name.
	 */
	public const BACKUP_KEY_OPTION = 'wpst_image_backup_key';

	const QUEUE_OPTION = 'wpst_image_opt_queue';

	/** Option used as a lock so overlapping cron runs do not process the same queue. */
	const QUEUE_LOCK_OPTION = 'wpst_image_opt_queue_lock';

	/** Cron hook that drains the queue. */
	const QUEUE_HOOK = 'wpst_image_opt_queue_run';

	/** Option holding the server-side bulk optimization state (survives page reloads). */
	const BULK_STATE_OPTION = 'wpst_image_bulk_state';

	/** Lock so the cron worker and the admin page never run the same bulk step twice. */
	const BULK_LOCK_OPTION = 'wpst_image_bulk_lock';

	/** Cron hook that keeps a bulk run going after the admin page is closed. */
	const BULK_HOOK = 'wpst_image_bulk_run';

	/** Option holding running library totals (avoids scanning every meta row). */
	const STATS_OPTION = 'wpst_image_opt_stats';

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

		// Background queue worker (uploads are optimized asynchronously).
		add_action( self::QUEUE_HOOK, array( $this, 'process_queue' ) );
		add_action( self::BULK_HOOK, array( $this, 'run_bulk_worker' ) );

		// Clean up siblings and backups when an attachment is deleted.
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );

		// Media Library UI column.
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'protect_legacy_backup_dir' ) );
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
		/**
		 * Whether uploads are optimized in the background (WP-Cron) instead of during the upload request.
		 *
		 * @param bool $async Default true whenever WP-Cron is available.
		 */
		$async = (bool) apply_filters( 'wpst_image_optimize_async', function_exists( 'wp_schedule_single_event' ) );
		if ( $async ) {
			$this->enqueue( $attachment_id );
			return $metadata;
		}

		$res = $this->optimize_attachment( $attachment_id, $metadata, null, false );
		// Return the metadata with corrected dimensions/filesizes; WordPress saves it.
		return isset( $res['metadata'] ) && is_array( $res['metadata'] ) ? $res['metadata'] : $metadata;
	}

	/**
	 * Add an attachment to the background optimization queue and make sure a worker is scheduled.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function enqueue( int $attachment_id ): void {
		$queue = $this->get_queue();
		if ( ! in_array( $attachment_id, $queue, true ) ) {
			$queue[] = $attachment_id;
			update_option( self::QUEUE_OPTION, $queue, false );
		}
		$this->schedule_queue_run( 5 );
	}

	/**
	 * Current queue of attachment IDs.
	 *
	 * @return array<int, int>
	 */
	public function get_queue(): array {
		$queue = get_option( self::QUEUE_OPTION, array() );
		return is_array( $queue ) ? array_values( array_unique( array_map( 'intval', $queue ) ) ) : array();
	}

	/**
	 * Schedule a queue worker run if none is pending.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule_queue_run( int $delay ): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::QUEUE_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + $delay, self::QUEUE_HOOK );
	}

	/**
	 * WP-Cron worker: optimize queued attachments within a time budget, then reschedule if work remains.
	 *
	 * @param int $time_budget Seconds to spend in this run.
	 * @return int Number of attachments processed.
	 */
	public function process_queue( int $time_budget = 20 ): int {
		$lock = (int) get_option( self::QUEUE_LOCK_OPTION, 0 );
		if ( $lock > 0 && ( time() - $lock ) < 120 ) {
			return 0; // Another worker is running.
		}
		update_option( self::QUEUE_LOCK_OPTION, time(), false );

		$started   = microtime( true );
		$processed = 0;
		try {
			while ( ( microtime( true ) - $started ) < max( 1, $time_budget ) ) {
				// Re-read each time: uploads may add IDs while this worker runs.
				$queue = $this->get_queue();
				if ( empty( $queue ) ) {
					break;
				}
				$id = (int) array_shift( $queue );
				update_option( self::QUEUE_OPTION, $queue, false );

				$existing = get_post_meta( $id, '_wpst_image_opt_meta', true );
				if ( is_array( $existing ) && 'optimized' === ( $existing['status'] ?? '' ) ) {
					continue; // Already handled (e.g. by a bulk run).
				}
				if ( ! get_attached_file( $id ) ) {
					continue; // Attachment deleted while queued.
				}
				$this->optimize_attachment( $id );
				++$processed;
			}
		} finally {
			update_option( self::QUEUE_LOCK_OPTION, 0, false );
		}

		if ( ! empty( $this->get_queue() ) ) {
			$this->schedule_queue_run( 1 );
		}
		return $processed;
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
		$settings['backup_dir']      = '' !== $settings['uploads_basedir'] ? self::backup_dir( $settings['uploads_basedir'] ) : '';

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
			// Thumbnails are rebuilt from the original on restore, so they need no backup of their own.
			$thumb_opts['backup_originals'] = false;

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
						'file'   => $thumb_file,
						'width'  => (int) ( $size_info['width'] ?? 0 ),
						'height' => (int) ( $size_info['height'] ?? 0 ),
						'webp'   => ! empty( $t_res['webp_path'] ),
						'avif'   => ! empty( $t_res['avif_path'] ),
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

		$this->write_record( $attachment_id, $record );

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
		$this->write_record(
			$attachment_id,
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
				if ( empty( $t['file'] ) ) {
					continue;
				}
				$thumb_backup = (string) ( $t['backup_path'] ?? '' );
				// Removes .webp/.avif siblings; restores from a per-thumbnail backup if an older record has one.
				$thumb_ok = $this->engine->restore_file( (string) $t['file'], $thumb_backup );
				if ( ! $thumb_ok && $ok && ! empty( $t['width'] ) && ! empty( $t['height'] ) ) {
					// Rebuild the thumbnail from the restored original at its exact recorded size.
					$this->engine->regenerate_size( $file, (string) $t['file'], (int) $t['width'], (int) $t['height'], true );
				}
			}
		}

		$this->remove_record( $attachment_id );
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
			wp_delete_file( $file . '.webp' );
			wp_delete_file( $file . '.avif' );
		}
		if ( is_array( $meta ) ) {
			$this->stats_apply( $meta, -1 );
			if ( ! empty( $meta['backup_path'] ) && file_exists( (string) $meta['backup_path'] ) ) {
				wp_delete_file( (string) $meta['backup_path'] );
			}
			if ( ! empty( $meta['thumbs'] ) && is_array( $meta['thumbs'] ) ) {
				foreach ( $meta['thumbs'] as $t ) {
					if ( ! empty( $t['file'] ) ) {
						wp_delete_file( (string) $t['file'] . '.webp' );
						wp_delete_file( (string) $t['file'] . '.avif' );
					}
					if ( ! empty( $t['backup_path'] ) && file_exists( (string) $t['backup_path'] ) ) {
						wp_delete_file( (string) $t['backup_path'] );
					}
				}
			}
		}
	}

	/**
	 * Save an optimization record and update the running totals.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $record        Record.
	 * @return void
	 */
	private function write_record( int $attachment_id, array $record ): void {
		$this->get_stats_counters(); // Make sure totals exist before the new row lands (avoids double counting).
		$old = get_post_meta( $attachment_id, '_wpst_image_opt_meta', true );
		update_post_meta( $attachment_id, '_wpst_image_opt_meta', $record );
		if ( is_array( $old ) ) {
			$this->stats_apply( $old, -1 );
		}
		$this->stats_apply( $record, 1 );
	}

	/**
	 * Delete an optimization record and update the running totals.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function remove_record( int $attachment_id ): void {
		$this->get_stats_counters();
		$old = get_post_meta( $attachment_id, '_wpst_image_opt_meta', true );
		delete_post_meta( $attachment_id, '_wpst_image_opt_meta' );
		if ( is_array( $old ) ) {
			$this->stats_apply( $old, -1 );
		}
	}

	/**
	 * Add (+1) or subtract (-1) one record from the running totals.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $sign   +1 or -1.
	 * @return void
	 */
	private function stats_apply( array $record, int $sign ): void {
		$c      = $this->get_stats_counters();
		$status = (string) ( $record['status'] ?? '' );
		if ( 'optimized' === $status ) {
			$c['optimized']      += $sign;
			$c['original_bytes'] += $sign * (int) ( $record['original_bytes'] ?? 0 );
			$c['saved_bytes']    += $sign * (int) ( $record['saved_bytes'] ?? 0 );
			$c['webp']           += ! empty( $record['has_webp'] ) ? $sign : 0;
			$c['avif']           += ! empty( $record['has_avif'] ) ? $sign : 0;
		} elseif ( 'failed' === $status ) {
			$c['failed'] += $sign;
		} else {
			return;
		}
		foreach ( $c as $k => $v ) {
			$c[ $k ] = max( 0, (int) $v );
		}
		update_option( self::STATS_OPTION, $c, false );
	}

	/**
	 * Running totals; rebuilt from post meta once when missing.
	 *
	 * @param bool $rebuild Force a full rescan.
	 * @return array<string, int>
	 */
	public function get_stats_counters( bool $rebuild = false ): array {
		$keys = array( 'optimized', 'failed', 'original_bytes', 'saved_bytes', 'webp', 'avif' );
		$c    = $rebuild ? null : get_option( self::STATS_OPTION, null );
		if ( is_array( $c ) ) {
			return array_merge( array_fill_keys( $keys, 0 ), array_map( 'intval', $c ) );
		}

		global $wpdb;
		$c    = array_fill_keys( $keys, 0 );
		$rows = $wpdb->get_results(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wpst_image_opt_meta'",
			ARRAY_A
		);
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$m = maybe_unserialize( $row['meta_value'] );
				if ( ! is_array( $m ) ) {
					continue;
				}
				if ( 'failed' === ( $m['status'] ?? '' ) ) {
					++$c['failed'];
				} elseif ( 'optimized' === ( $m['status'] ?? '' ) ) {
					++$c['optimized'];
					$c['original_bytes'] += (int) ( $m['original_bytes'] ?? 0 );
					$c['saved_bytes']    += (int) ( $m['saved_bytes'] ?? 0 );
					$c['webp']           += ! empty( $m['has_webp'] ) ? 1 : 0;
					$c['avif']           += ! empty( $m['has_avif'] ) ? 1 : 0;
				}
			}
		}
		update_option( self::STATS_OPTION, $c, false );
		return $c;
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

		$c = $this->get_stats_counters();

		$optimized_count = (int) $c['optimized'];
		$failed_count    = (int) $c['failed'];
		$orig_total      = (int) $c['original_bytes'];
		$saved_total     = (int) $c['saved_bytes'];
		$webp_count      = (int) $c['webp'];
		$avif_count      = (int) $c['avif'];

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
		if ( is_array( $ids ) && empty( $ids ) ) {
			// Library fully processed: re-sync running totals with the real rows once.
			$this->get_stats_counters( true );
		}
		if ( is_array( $ids ) ) {
			$queued = $this->get_queue();
			foreach ( $ids as $att_id ) {
				if ( in_array( (int) $att_id, $queued, true ) ) {
					// Will be handled by the background worker; drop it from the queue to avoid double work.
					update_option( self::QUEUE_OPTION, array_values( array_diff( $this->get_queue(), array( (int) $att_id ) ) ), false );
				}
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
	 * Whether a server-side bulk run is in progress.
	 *
	 * @return bool
	 */
	public function is_bulk_running(): bool {
		$state = get_option( self::BULK_STATE_OPTION, array() );
		return is_array( $state ) && ! empty( $state['running'] );
	}

	/**
	 * Start a background bulk run. It keeps going via WP-Cron even if the admin page is closed.
	 *
	 * @return array<string, mixed>
	 */
	public function start_bulk(): array {
		update_option(
			self::BULK_STATE_OPTION,
			array(
				'running' => true,
				'started' => time(),
			),
			false
		);
		$this->schedule_bulk_run( 1 );
		return $this->bulk_step();
	}

	/**
	 * Pause the background bulk run.
	 *
	 * @return array<string, mixed>
	 */
	public function stop_bulk(): array {
		update_option( self::BULK_STATE_OPTION, array( 'running' => false ), false );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::BULK_HOOK );
		}
		return $this->bulk_status();
	}

	/**
	 * Current bulk state and library stats.
	 *
	 * @param int $processed Images processed by the current request.
	 * @return array<string, mixed>
	 */
	public function bulk_status( int $processed = 0 ): array {
		return array(
			'running'   => $this->is_bulk_running(),
			'processed' => $processed,
			'stats'     => $this->get_library_stats(),
		);
	}

	/**
	 * Optimize pending images for up to $time_budget seconds while a bulk run is active.
	 * Called by the admin page poll and by the cron worker; a lock keeps them from overlapping.
	 *
	 * @param int $time_budget Seconds to spend.
	 * @return array<string, mixed>
	 */
	public function bulk_step( int $time_budget = 8 ): array {
		if ( ! $this->is_bulk_running() ) {
			return $this->bulk_status();
		}
		$lock = (int) get_option( self::BULK_LOCK_OPTION, 0 );
		if ( $lock > 0 && ( time() - $lock ) < 120 ) {
			return $this->bulk_status(); // Another request is working right now.
		}
		update_option( self::BULK_LOCK_OPTION, time(), false );

		$started   = microtime( true );
		$processed = 0;
		try {
			while ( ( microtime( true ) - $started ) < max( 1, $time_budget ) && $this->is_bulk_running() ) {
				$res = $this->process_bulk_batch( 5 );
				$processed += (int) $res['processed'];
				if ( 0 === (int) $res['processed'] ) {
					update_option(
						self::BULK_STATE_OPTION,
						array(
							'running'  => false,
							'finished' => time(),
						),
						false
					);
					break;
				}
			}
		} finally {
			update_option( self::BULK_LOCK_OPTION, 0, false );
		}

		if ( $this->is_bulk_running() ) {
			$this->schedule_bulk_run( 2 );
		}
		return $this->bulk_status( $processed );
	}

	/**
	 * WP-Cron entry point for the bulk run.
	 *
	 * @return void
	 */
	public function run_bulk_worker(): void {
		$this->bulk_step( 20 );
	}

	/**
	 * Schedule the bulk worker if not already pending.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule_bulk_run( int $delay ): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::BULK_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + $delay, self::BULK_HOOK );
	}

	/**
	 * Older versions kept backups in uploads/wpst-backup (restore paths still point there): add
	 * the same deny rules and index.php to that folder.
	 *
	 * @return void
	 */
	public function protect_legacy_backup_dir(): void {
		$upload = wp_upload_dir( null, false );
		$legacy = ! empty( $upload['basedir'] ) ? rtrim( (string) $upload['basedir'], '/\\' ) . '/wpst-backup' : '';
		if ( '' !== $legacy && is_dir( $legacy ) && ! file_exists( $legacy . '/.htaccess' ) ) {
			WPST_Image_Engine::protect_dir( $legacy );
		}
	}

	/**
	 * Folder for original-image backups: uploads/wpst-backup-<random key>. The key is generated
	 * once per site, so the folder name cannot be guessed; the engine also writes a deny-all
	 * .htaccess and an empty index.php into it.
	 *
	 * @param string $uploads_basedir Uploads root directory.
	 * @return string
	 */
	public static function backup_dir( string $uploads_basedir ): string {
		$key = (string) get_option( self::BACKUP_KEY_OPTION, '' );
		if ( ! preg_match( '/^[a-f0-9]{16}$/', $key ) ) {
			$key = bin2hex( random_bytes( 8 ) );
			update_option( self::BACKUP_KEY_OPTION, $key, false );
		}
		return rtrim( $uploads_basedir, '/\\' ) . '/wpst-backup-' . $key;
	}

	/**
	 * Start standalone output buffer when Performance module is inactive.
	 *
	 * @return void
	 */
	public function start_picture_buffer(): void {
		ob_start( array( $this, 'picture_buffer_callback' ) );
		$this->buffer_level = ob_get_level();
		add_action( 'shutdown', array( $this, 'end_picture_buffer' ), 0 );
	}

	/**
	 * Close the buffer opened by start_picture_buffer() (and any buffer opened inside it) when WordPress
	 * shuts down, so the processed page is flushed before WordPress's own wp_ob_end_flush_all().
	 *
	 * @return void
	 */
	public function end_picture_buffer(): void {
		if ( $this->buffer_level < 1 ) {
			return;
		}
		while ( ob_get_level() >= $this->buffer_level ) {
			if ( ! ob_end_flush() ) {
				break;
			}
		}
		$this->buffer_level = 0;
	}

	/**
	 * Output buffer callback. PHP passes the buffer phase (int) as the 2nd argument, which must not
	 * reach rewrite_html_to_picture()'s ?array parameter (that TypeError turned every page into a 500).
	 * Any error falls back to the untouched HTML.
	 *
	 * @param string $html Buffered HTML.
	 * @return string
	 */
	public function picture_buffer_callback( string $html ): string {
		try {
			return $this->rewrite_html_to_picture( $html );
		} catch ( \Throwable $e ) {
			error_log( '[WP Super Toolkit] picture buffer: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $html;
		}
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
		if ( 'picture' !== $settings['delivery_mode'] || '' === $html || ( stripos( $html, '<img' ) === false && stripos( $html, 'url(' ) === false ) ) {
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
		$html      = self::rx_cb(
			'#<picture\b[^>]*>.*?</picture>#is',
			static function ( array $m ) use ( &$protected ): string {
				$key               = '<!--WPST_PICTURE_' . count( $protected ) . '-->';
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		);

		$html = self::rx_cb(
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

				// Lazy-load plugins keep the real URL in data-src / data-srcset and a placeholder in src.
				$lazy = false;
				if ( preg_match( '/\sdata-(?:lazy-)?src=["\']([^"\']+)["\']/i', $img, $sm ) ) {
					$lazy = true;
				} elseif ( ! preg_match( '/\ssrc=["\']([^"\']+)["\']/i', $img, $sm ) ) {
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
				if ( preg_match( '/\sdata-(?:lazy-)?srcset=["\']([^"\']+)["\']/i', $img, $ssm ) ) {
					$orig_srcset = $ssm[1];
					$lazy        = true;
				} elseif ( preg_match( '/\ssrcset=["\']([^"\']+)["\']/i', $img, $ssm ) ) {
					$orig_srcset = $ssm[1];
				}
				// Lazy loaders swap data-srcset → srcset on <source> too; native/eager images use srcset directly.
				$srcset_attr = $lazy ? 'data-srcset' : 'srcset';

				$sources = '';
				if ( $has_avif ) {
					$avif_srcset = '' !== $orig_srcset
						? $this->convert_srcset_extension( $orig_srcset, '.avif', $baseurl, $basedir )
						: $clean_src . '.avif';
					$sources    .= '<source type="image/avif" ' . $srcset_attr . '="' . esc_attr( $avif_srcset ) . '"' . $sizes_attr . '>';
				}
				if ( $has_webp ) {
					$webp_srcset = '' !== $orig_srcset
						? $this->convert_srcset_extension( $orig_srcset, '.webp', $baseurl, $basedir )
						: $clean_src . '.webp';
					$sources    .= '<source type="image/webp" ' . $srcset_attr . '="' . esc_attr( $webp_srcset ) . '"' . $sizes_attr . '>';
				}

				return '<picture class="wpst-picture">' . $sources . $img . '</picture>';
			},
			$html
		);

		if ( ! empty( $protected ) ) {
			$html = strtr( $html, $protected );
		}

		if ( stripos( $html, 'url(' ) !== false ) {
			$html = $this->rewrite_inline_backgrounds( $html, $baseurl, $basedir );
		}

		return $html;
	}

	/**
	 * Add AVIF/WebP alternatives to inline `style="background…: url(…)"` declarations via image-set().
	 *
	 * The original declaration is kept first; browsers that understand `image-set()` with
	 * `type()` use the next-gen file, older browsers ignore the extra declaration.
	 *
	 * @param string $html    HTML.
	 * @param string $baseurl Uploads base URL.
	 * @param string $basedir Uploads base dir.
	 * @return string
	 */
	private function rewrite_inline_backgrounds( string $html, string $baseurl, string $basedir ): string {
		return self::rx_cb(
			'/\sstyle=(["\'])(.*?)\1/is',
			function ( array $m ) use ( $baseurl, $basedir ): string {
				$quote = $m[1];
				$style = $m[2];
				if ( stripos( $style, 'url(' ) === false || stripos( $style, 'image-set' ) !== false ) {
					return $m[0];
				}
				$extra = '';
				if ( preg_match_all( '/background(?:-image)?\s*:[^;]*?url\(\s*(?:&quot;|&#039;|["\'])?([^"\'()&]+?\.(?:jpe?g|png))(?:&quot;|&#039;|["\'])?\s*\)/i', $style, $all, PREG_SET_ORDER ) ) {
					foreach ( $all as $bm ) {
						$url = $bm[1];
						if ( ! str_starts_with( $url, $baseurl ) ) {
							continue;
						}
						$disk = $basedir . substr( $url, strlen( $baseurl ) );
						$set  = array();
						if ( file_exists( $disk . '.avif' ) ) {
							$set[] = 'url(' . $url . '.avif) type("image/avif")';
						}
						if ( file_exists( $disk . '.webp' ) ) {
							$set[] = 'url(' . $url . '.webp) type("image/webp")';
						}
						if ( empty( $set ) ) {
							continue;
						}
						$orig_type = preg_match( '/\.png$/i', $url ) ? 'image/png' : 'image/jpeg';
						$set[]     = 'url(' . $url . ') type("' . $orig_type . '")';
						$extra    .= 'background-image:image-set(' . implode( ', ', $set ) . ');';
						break; // One background per element.
					}
				}
				if ( '' === $extra ) {
					return $m[0];
				}
				if ( '"' === $quote ) {
					$extra = str_replace( '"', "'", $extra );
				}
				$style = rtrim( trim( $style ), ';' ) . ';' . $extra;
				return ' style=' . $quote . $style . $quote;
			},
			$html
		);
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
		$up   = wp_upload_dir( null, false );
		$path = rtrim( (string) wp_parse_url( (string) ( $up['baseurl'] ?? '' ), PHP_URL_PATH ), '/' );
		$path = '' !== $path ? $path : '/wp-content/uploads';
		return str_replace( '/wp-content/uploads/', preg_quote( $path, '#' ) . '/', self::NGINX_TEMPLATE );
	}

	/**
	 * Nginx rules template (the uploads path is filled in from wp_upload_dir()).
	 */
	private const NGINX_TEMPLATE = <<<'NGINX'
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
			echo '<strong>' . esc_html( sprintf( /* translators: %s: value shown in the message. */ __( '已节省 %s%%', 'wp-super-toolkit' ), $meta['percent_saved'] ) ) . '</strong><br>';
			echo '<small>' . esc_html( "{$orig_kb}KB → {$best_kb}KB" ) . '</small><br>';
			echo '<small>';
			echo ! empty( $meta['has_webp'] ) ? '<span style="color:#00a32a;">WebP ✓</span> ' : '';
			echo ! empty( $meta['has_avif'] ) ? '<span style="color:#00a32a;">AVIF ✓</span>' : '';
			echo '</small><br>';
			echo '<button type="button" class="button button-small wpst-restore-img" data-id="' . esc_attr( (string) $attachment_id ) . '">' . esc_html__( '恢复原图', 'wp-super-toolkit' ) . '</button>';
			echo '</div>';
		} elseif ( ! is_array( $meta ) && in_array( $attachment_id, $this->get_queue(), true ) ) {
			echo '<span style="color:#996800;">' . esc_html__( '排队优化中…', 'wp-super-toolkit' ) . '</span>';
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

	/**
	 * preg_replace() that hands back the input unchanged when PCRE gives up (backtrack or JIT
	 * limit on a very large inline script/style): an empty string here would be a blank page.
	 *
	 * @param string|array<int, string> $pattern     Pattern(s).
	 * @param string|array<int, string> $replacement Replacement(s).
	 * @param string                    $subject     Subject.
	 * @param int                       $limit       Limit.
	 * @return string
	 */
	private static function rx( $pattern, $replacement, $subject, int $limit = -1 ): string {
		$subject = (string) $subject;
		$out     = preg_replace( $pattern, $replacement, $subject, $limit );
		return null === $out ? $subject : $out;
	}

	/**
	 * preg_replace_callback() with the same fail-safe as rx().
	 *
	 * @param string   $pattern  Pattern.
	 * @param callable $callback Callback.
	 * @param string   $subject  Subject.
	 * @param int      $limit    Limit.
	 * @return string
	 */
	private static function rx_cb( string $pattern, callable $callback, $subject, int $limit = -1 ): string {
		$subject = (string) $subject;
		$out     = preg_replace_callback( $pattern, $callback, $subject, $limit );
		return null === $out ? $subject : $out;
	}
}
