<?php
/**
 * Auto Featured Image from First Image module.
 *
 * Automatically sets or dynamically resolves the first image of Posts/Pages
 * (from Gutenberg blocks, HTML <img>, [gallery], or Elementor data) as the
 * featured image (`_thumbnail_id`) whenever no featured image is explicitly set.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// SQL here interpolates only table names ($wpdb tables and this plugin's own), integer IDs that went
// through absint()/intval(), and fixed conditions; every other value is passed through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

class WPST_Auto_Featured_Image {

	/**
	 * Recursion guard for save_post and get_post_metadata hooks.
	 *
	 * @var array<int, bool>
	 */
	private static array $processing = array();

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::BULK_HOOK, array( $this, 'run_bulk_worker' ) );

		$settings = $this->get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		if ( ! empty( $settings['on_save'] ) ) {
			add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		}

		if ( ! empty( $settings['runtime_fallback'] ) ) {
			add_filter( 'get_post_metadata', array( $this, 'filter_thumbnail_metadata' ), 10, 4 );
		}

		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta_box' ), 5, 2 );
	}

	/**
	 * Return module settings with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$defaults = array(
			'enabled'           => true,
			'post_types'        => array( 'post', 'page' ),
			'on_save'           => true,
			'runtime_fallback'  => true,
			'sideload_external' => false,
			'min_width'         => 120,
			'min_height'        => 120,
			'default_image_id'  => 0,
			'skip_domains'      => '',
		);
		$saved = get_option( 'wpst_auto_featured_settings', array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * Automatically assign featured image when saving a post/page without one.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function on_save_post( int $post_id, $post ): void {
		if ( ! $post || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( isset( self::$processing[ $post_id ] ) ) {
			return;
		}

		$settings   = $this->get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		if ( ! in_array( $post->post_type, $post_types, true ) ) {
			return;
		}

		if ( get_post_meta( $post_id, '_wpst_skip_auto_thumb', true ) === 'yes' ) {
			return;
		}

		self::$processing[ $post_id ] = true;
		try {
			$existing = (int) get_post_meta( $post_id, '_thumbnail_id', true );
			if ( $existing > 0 ) {
				return;
			}

			$attachment_id = $this->resolve_first_image_attachment_id( $post, ! empty( $settings['sideload_external'] ) );
			if ( $attachment_id > 0 ) {
				set_post_thumbnail( $post_id, $attachment_id );
			}
		} finally {
			unset( self::$processing[ $post_id ] );
		}
	}

	/**
	 * Dynamic runtime fallback for `_thumbnail_id` on historical posts without featured images.
	 *
	 * @param mixed  $value     Current filter value.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Whether single value requested.
	 * @return mixed
	 */
	public function filter_thumbnail_metadata( $value, int $object_id, string $meta_key, bool $single ) {
		if ( '_thumbnail_id' !== $meta_key || isset( self::$processing[ $object_id ] ) ) {
			return $value;
		}

		self::$processing[ $object_id ] = true;
		try {
			$existing = get_post_meta( $object_id, '_thumbnail_id', true );
			if ( ! empty( $existing ) ) {
				return $value;
			}

			$post = get_post( $object_id );
			if ( ! $post ) {
				return $value;
			}

			$settings   = $this->get_settings();
			$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
			if ( ! in_array( $post->post_type, $post_types, true ) ) {
				return $value;
			}

			if ( get_post_meta( $object_id, '_wpst_skip_auto_thumb', true ) === 'yes' ) {
				return $value;
			}

			// Never perform slow external HTTP sideload inside a frontend read filter; local lookup only.
			$att_id = $this->resolve_first_image_attachment_id( $post, false );
			if ( $att_id > 0 ) {
				return $single ? $att_id : array( $att_id );
			}
		} finally {
			unset( self::$processing[ $object_id ] );
		}

		return $value;
	}

	/**
	 * Extract the first image reference (attachment ID and/or URL) from a post.
	 *
	 * Priority order:
	 * 1. Gutenberg blocks (core/image, core/media-text, core/cover, core/gallery)
	 * 2. Classic HTML <img> tags (wp-image-{id}, data-id, src, data-src, srcset)
	 * 3. [gallery ids="..."] shortcode
	 * 4. Elementor `_elementor_data` meta JSON
	 *
	 * @param WP_Post|object $post Post object.
	 * @return array{id: int, url: string}
	 */
	public function extract_first_image_from_post( $post ): array {
		// The content of a password-protected post stays private.
		if ( '' !== (string) ( $post->post_password ?? '' ) ) {
			return array( 'id' => 0, 'url' => '' );
		}
		$content = (string) ( $post->post_content ?? '' );

		// 1. Gutenberg blocks.
		if ( '' !== $content && strpos( $content, '<!-- wp:' ) !== false && function_exists( 'parse_blocks' ) ) {
			$blocks = parse_blocks( $content );
			$found  = $this->scan_blocks_for_image( $blocks );
			if ( $found['id'] > 0 || '' !== $found['url'] ) {
				return $found;
			}
		}

		// 2. Classic HTML <img> tags.
		if ( '' !== $content && preg_match_all( '/<img\b[^>]*>/i', $content, $img_matches ) ) {
			foreach ( $img_matches[0] as $img_tag ) {
				$id  = 0;
				$url = '';

				if ( preg_match( '/\bwp-image-(\d+)\b/i', $img_tag, $m ) ) {
					$id = absint( $m[1] );
				} elseif ( preg_match( '/\bdata-id=["\'](\d+)["\']/i', $img_tag, $m ) ) {
					$id = absint( $m[1] );
				}

				if ( preg_match( '/\b(?:data-lazy-src|data-src|src)=["\']([^"\']+)["\']/i', $img_tag, $m ) ) {
					$url = html_entity_decode( trim( $m[1] ), ENT_QUOTES );
				} elseif ( preg_match( '/\bsrcset=["\']([^"\']+)["\']/i', $img_tag, $m ) ) {
					$first = trim( explode( ',', $m[1] )[0] );
					$url   = trim( preg_split( '/\s+/', $first )[0] ?? '' );
				}

				// Skip inline base64 data URIs or tiny tracking SVGs unless an attachment ID was found.
				if ( $id > 0 || ( '' !== $url && ! str_starts_with( $url, 'data:' ) ) ) {
					return array(
						'id'  => $id,
						'url' => $url,
					);
				}
			}
		}

		// 3. [gallery ids="12,34"] shortcode.
		if ( '' !== $content && preg_match( '/\[gallery\b[^\]]*\bids=["\']?(\d+)/i', $content, $m ) ) {
			return array(
				'id'  => absint( $m[1] ),
				'url' => '',
			);
		}

		// 4. Elementor `_elementor_data` meta JSON.
		if ( ! empty( $post->ID ) ) {
			$el_data = get_post_meta( (int) $post->ID, '_elementor_data', true );
			if ( is_string( $el_data ) && '' !== $el_data ) {
				if ( preg_match( '/"image"\s*:\s*\{[^}]*"id"\s*:\s*(\d+)/', $el_data, $m ) && absint( $m[1] ) > 0 ) {
					return array(
						'id'  => absint( $m[1] ),
						'url' => '',
					);
				}
				if ( preg_match( '/"image"\s*:\s*\{[^}]*"url"\s*:\s*"(https?:[^"]+)"/', $el_data, $m ) ) {
					return array(
						'id'  => 0,
						'url' => stripslashes( $m[1] ),
					);
				}
			}
		}

		return array(
			'id'  => 0,
			'url' => '',
		);
	}

	/**
	 * Recursively scan Gutenberg blocks for the first image ID/URL.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array{id: int, url: string}
	 */
	private function scan_blocks_for_image( array $blocks ): array {
		foreach ( $blocks as $block ) {
			$name  = (string) ( $block['blockName'] ?? '' );
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'core/image' === $name || 'core/cover' === $name ) {
				$id  = absint( $attrs['id'] ?? 0 );
				$url = (string) ( $attrs['url'] ?? '' );
				if ( $id > 0 || '' !== $url ) {
					return array(
						'id'  => $id,
						'url' => $url,
					);
				}
			} elseif ( 'core/media-text' === $name ) {
				$id  = absint( $attrs['mediaId'] ?? 0 );
				$url = (string) ( $attrs['mediaUrl'] ?? '' );
				if ( $id > 0 || '' !== $url ) {
					return array(
						'id'  => $id,
						'url' => $url,
					);
				}
			} elseif ( 'core/gallery' === $name ) {
				if ( ! empty( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) {
					$first_id = absint( $attrs['ids'][0] ?? 0 );
					if ( $first_id > 0 ) {
						return array(
							'id'  => $first_id,
							'url' => '',
						);
					}
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$nested = $this->scan_blocks_for_image( $block['innerBlocks'] );
				if ( $nested['id'] > 0 || '' !== $nested['url'] ) {
					return $nested;
				}
			}
		}

		return array(
			'id'  => 0,
			'url' => '',
		);
	}

	/**
	 * Resolve a post's first image into a valid WordPress attachment ID.
	 *
	 * @param WP_Post|object $post           Post object.
	 * @param bool           $allow_sideload Allow downloading external images.
	 * @return int Attachment ID or 0.
	 */
	public function resolve_first_image_attachment_id( $post, bool $allow_sideload = false ): int {
		$settings = $this->get_settings();
		$found    = $this->extract_first_image_from_post( $post );

		if ( $found['id'] > 0 && ( ! function_exists( 'wp_attachment_is_image' ) || wp_attachment_is_image( $found['id'] ) ) ) {
			return $found['id'];
		}

		if ( '' !== $found['url'] ) {
			$local_id = $this->resolve_local_url_to_attachment_id( $found['url'] );
			if ( $local_id > 0 ) {
				return $local_id;
			}

			if ( $allow_sideload && preg_match( '#^https?://#i', $found['url'] ) ) {
				$sideloaded = $this->sideload_external_image( $found['url'], (int) $post->ID );
				if ( $sideloaded > 0 ) {
					return $sideloaded;
				}
			}
		}

		$fallback_id = absint( $settings['default_image_id'] ?? 0 );
		if ( $fallback_id > 0 ) {
			return $fallback_id;
		}

		return 0;
	}

	/**
	 * Resolve a local image URL (even resized `-1024x768.jpg` or `.jpg.webp`) to its WP attachment ID.
	 *
	 * @param string $url Image URL.
	 * @return int
	 */
	public function resolve_local_url_to_attachment_id( string $url ): int {
		if ( ! function_exists( 'attachment_url_to_postid' ) ) {
			return 0;
		}

		$clean_url = strtok( $url, '?' ) ?: $url;

		// Strip appended .webp / .avif sibling suffixes (e.g. photo.jpg.webp -> photo.jpg).
		$clean_url = (string) preg_replace( '/\.(jpe?g|png|gif)\.(webp|avif)$/i', '.$1', $clean_url );

		$att_id = (int) attachment_url_to_postid( $clean_url );
		if ( $att_id > 0 ) {
			return $att_id;
		}

		// Strip WordPress intermediate size suffix (e.g. photo-1024x683.jpg -> photo.jpg or -scaled.jpg).
		$stripped = (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $clean_url );
		if ( $stripped !== $clean_url ) {
			$att_id = (int) attachment_url_to_postid( $stripped );
			if ( $att_id > 0 ) {
				return $att_id;
			}
			$scaled = (string) preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', $stripped );
			$att_id = (int) attachment_url_to_postid( $scaled );
			if ( $att_id > 0 ) {
				return $att_id;
			}
		}

		return 0;
	}

	/**
	 * Download and attach an external image URL to the Media Library with size and domain safety guards.
	 *
	 * @param string $url     External image URL.
	 * @param int    $post_id Parent post ID.
	 * @return int Attachment ID or 0.
	 */
	private function sideload_external_image( string $url, int $post_id ): int {
		$settings     = $this->get_settings();
		$skip_domains = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', (string) ( $settings['skip_domains'] ?? '' ) ) ?: array() ) );
		$host         = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?? '' ) );

		foreach ( $skip_domains as $blocked ) {
			if ( '' !== $blocked && str_contains( $host, strtolower( $blocked ) ) ) {
				return 0;
			}
		}

		if ( ! function_exists( 'download_url' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'download_url' ) || ! function_exists( 'media_handle_sideload' ) ) {
			return 0;
		}

		$tmp = download_url( $url, 8 );
		if ( is_wp_error( $tmp ) ) {
			return 0;
		}

		$info = @getimagesize( $tmp );
		$min_w = max( 1, (int) ( $settings['min_width'] ?? 120 ) );
		$min_h = max( 1, (int) ( $settings['min_height'] ?? 120 ) );

		if ( ! is_array( $info ) || (int) $info[0] < $min_w || (int) $info[1] < $min_h ) {
			wp_delete_file( $tmp );
			return 0;
		}

		$filename = basename( (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? 'featured.jpg' ) );
		if ( ! preg_match( '/\.(jpe?g|png|gif|webp|avif)$/i', $filename ) ) {
			$ext      = image_type_to_extension( (int) $info[2], true ) ?: '.jpg';
			$filename = 'featured-' . $post_id . $ext;
		}

		$file_array = array(
			'name'     => sanitize_file_name( $filename ),
			'tmp_name' => $tmp,
		);

		$att_id = media_handle_sideload( $file_array, $post_id );
		if ( is_wp_error( $att_id ) ) {
			wp_delete_file( $tmp );
			return 0;
		}

		return (int) $att_id;
	}

	/**
	 * Count published posts/pages currently missing a featured image.
	 *
	 * @return int
	 */
	public function count_missing_thumbnails(): int {
		global $wpdb;
		$settings   = $this->get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		if ( empty( $post_types ) ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$sql          = "SELECT COUNT(p.ID)
						 FROM {$wpdb->posts} p
						 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id'
						 WHERE p.post_status = 'publish'
						   AND p.post_type IN ({$placeholders})
						   AND (pm.meta_value IS NULL OR pm.meta_value = '' OR pm.meta_value = '0')";
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $post_types ) );
	}

	/**
	 * Meta key marking posts the current bulk run could not find any usable image for.
	 */
	const NO_IMAGE_META = '_wpst_af_no_image';

	/** Option holding the server-side bulk backfill state (survives page reloads). */
	const BULK_STATE_OPTION = 'wpst_af_bulk_state';

	/** Lock so the cron worker and the admin page never run the same step twice. */
	const BULK_LOCK_OPTION = 'wpst_af_bulk_lock';

	/** Cron hook that keeps a bulk run going after the admin page is closed. */
	const BULK_HOOK = 'wpst_af_bulk_run';

	/** Maximum skipped posts remembered for the summary list. */
	const SKIPPED_LIST_MAX = 300;

	/**
	 * Bulk backfill featured images for existing posts/pages missing `_thumbnail_id`.
	 *
	 * Posts where no usable image can be resolved are marked with NO_IMAGE_META so the
	 * next batch moves on instead of re-selecting them forever. Passing $reset = true
	 * (first batch of a new run) clears those marks so every post is retried once,
	 * e.g. after the default image or external sideload setting changed.
	 *
	 * @param int  $limit Batch size.
	 * @param bool $reset Start a fresh run by clearing previous "no image" marks.
	 * @return array{processed: int, updated: int, skipped: int, remaining: int, missing: int, unfillable: int, skipped_items: array<int, array{id: int, title: string, edit: string}>}
	 */
	public function process_bulk_batch( int $limit = 20, bool $reset = false ): array {
		global $wpdb;
		$settings   = $this->get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		if ( empty( $post_types ) ) {
			return array(
				'processed'     => 0,
				'updated'       => 0,
				'skipped'       => 0,
				'remaining'     => 0,
				'missing'       => 0,
				'unfillable'    => 0,
				'skipped_items' => array(),
			);
		}

		if ( $reset ) {
			if ( function_exists( 'delete_post_meta_by_key' ) ) {
				delete_post_meta_by_key( self::NO_IMAGE_META );
			} else {
				$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => self::NO_IMAGE_META ) );
			}
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$params       = array_merge( $post_types, array( max( 1, $limit ) ) );

		$sql = $this->pending_sql( $placeholders, 'p.ID' ) . ' ORDER BY p.ID DESC LIMIT %d';

		$ids           = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
		$processed     = 0;
		$updated       = 0;
		$skipped       = 0;
		$skipped_items = array();
		$started       = microtime( true );
		$sideload      = ! empty( $settings['sideload_external'] );

		if ( is_array( $ids ) ) {
			foreach ( $ids as $post_id ) {
				// External downloads can be slow; stop early so the AJAX request never times out.
				if ( $processed > 0 && $sideload && ( microtime( true ) - $started ) > 20 ) {
					break;
				}
				++$processed;
				$post_id = (int) $post_id;
				$post    = get_post( $post_id );
				$att_id  = $post ? $this->resolve_first_image_attachment_id( $post, $sideload ) : 0;
				if ( $att_id > 0 ) {
					set_post_thumbnail( $post_id, $att_id );
					delete_post_meta( $post_id, self::NO_IMAGE_META );
					++$updated;
					continue;
				}

				update_post_meta( $post_id, self::NO_IMAGE_META, '1' );
				++$skipped;
				$title = $post ? trim( (string) ( $post->post_title ?? '' ) ) : '';
				$skipped_items[] = array(
					'id'    => $post_id,
					'title' => '' !== $title ? $title : sprintf( '#%d', $post_id ),
					'edit'  => function_exists( 'admin_url' ) ? admin_url( 'post.php?post=' . $post_id . '&action=edit' ) : '',
				);
			}
		}

		$missing   = $this->count_missing_thumbnails();
		$remaining = (int) $wpdb->get_var( $wpdb->prepare( $this->pending_sql( $placeholders, 'COUNT(p.ID)' ), $post_types ) );

		return array(
			'processed'     => $processed,
			'updated'       => $updated,
			'skipped'       => $skipped,
			'remaining'     => $remaining,
			'missing'       => $missing,
			'unfillable'    => max( 0, $missing - $remaining ),
			'skipped_items' => $skipped_items,
		);
	}

	/**
	 * Saved bulk state with defaults.
	 *
	 * @return array<string, mixed>
	 */
	private function get_bulk_state(): array {
		$state = get_option( self::BULK_STATE_OPTION, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'running'       => false,
				'total'         => 0,
				'updated'       => 0,
				'skipped'       => 0,
				'skipped_items' => array(),
				'finished'      => 0,
			)
		);
	}

	/**
	 * Start a background bulk run: forget earlier "no image" marks and retry every post once.
	 *
	 * @return array<string, mixed>
	 */
	public function start_bulk(): array {
		if ( function_exists( 'delete_post_meta_by_key' ) ) {
			delete_post_meta_by_key( self::NO_IMAGE_META );
		} else {
			global $wpdb;
			$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => self::NO_IMAGE_META ) );
		}
		update_option(
			self::BULK_STATE_OPTION,
			array(
				'running'       => true,
				'total'         => $this->count_missing_thumbnails(),
				'updated'       => 0,
				'skipped'       => 0,
				'skipped_items' => array(),
				'finished'      => 0,
			),
			false
		);
		$this->schedule_bulk_run( 1 );
		return $this->bulk_step();
	}

	/**
	 * Current bulk state for the admin page.
	 *
	 * @return array<string, mixed>
	 */
	public function bulk_status(): array {
		global $wpdb;
		$state            = $this->get_bulk_state();
		$state['missing'] = $this->count_missing_thumbnails();
		$post_types       = is_array( $this->get_settings()['post_types'] ) ? $this->get_settings()['post_types'] : array( 'post', 'page' );
		$state['remaining'] = 0;
		if ( ! empty( $post_types ) ) {
			$placeholders       = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
			$state['remaining'] = (int) $wpdb->get_var( $wpdb->prepare( $this->pending_sql( $placeholders, 'COUNT(p.ID)' ), $post_types ) );
		}
		return $state;
	}

	/**
	 * Process batches for up to $time_budget seconds while a bulk run is active.
	 *
	 * @param int $time_budget Seconds to spend.
	 * @return array<string, mixed>
	 */
	public function bulk_step( int $time_budget = 8 ): array {
		$state = $this->get_bulk_state();
		if ( empty( $state['running'] ) ) {
			return $this->bulk_status();
		}
		$lock = (int) get_option( self::BULK_LOCK_OPTION, 0 );
		if ( $lock > 0 && ( time() - $lock ) < 120 ) {
			return $this->bulk_status();
		}
		update_option( self::BULK_LOCK_OPTION, time(), false );

		$started = microtime( true );
		try {
			while ( ( microtime( true ) - $started ) < max( 1, $time_budget ) ) {
				$res               = $this->process_bulk_batch( 20 );
				$state['updated'] += (int) $res['updated'];
				$state['skipped'] += (int) $res['skipped'];
				$room              = self::SKIPPED_LIST_MAX - count( $state['skipped_items'] );
				if ( $room > 0 && ! empty( $res['skipped_items'] ) ) {
					$state['skipped_items'] = array_merge( $state['skipped_items'], array_slice( $res['skipped_items'], 0, $room ) );
				}
				if ( 0 === (int) $res['processed'] || 0 === (int) $res['remaining'] ) {
					$state['running']  = false;
					$state['finished'] = time();
					break;
				}
			}
		} finally {
			update_option( self::BULK_STATE_OPTION, $state, false );
			update_option( self::BULK_LOCK_OPTION, 0, false );
		}

		if ( ! empty( $state['running'] ) ) {
			$this->schedule_bulk_run( 2 );
		}
		return $this->bulk_status();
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
	 * SQL selecting published posts that still lack a featured image and have not been
	 * opted out or already found to have no usable image in the current run.
	 *
	 * @param string $placeholders Post type placeholders.
	 * @param string $select       SELECT expression.
	 * @return string
	 */
	private function pending_sql( string $placeholders, string $select ): string {
		global $wpdb;
		$no_image = self::NO_IMAGE_META;
		return "SELECT {$select}
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id'
				LEFT JOIN {$wpdb->postmeta} sk ON p.ID = sk.post_id AND sk.meta_key = '_wpst_skip_auto_thumb'
				LEFT JOIN {$wpdb->postmeta} ni ON p.ID = ni.post_id AND ni.meta_key = '{$no_image}'
				WHERE p.post_status = 'publish'
				  AND p.post_type IN ({$placeholders})
				  AND (pm.meta_value IS NULL OR pm.meta_value = '' OR pm.meta_value = '0')
				  AND (sk.meta_value IS NULL OR sk.meta_value != 'yes')
				  AND ni.meta_value IS NULL";
	}

	/**
	 * Register opt-out checkbox meta box on post editor.
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		$settings = $this->get_settings();
		foreach ( (array) $settings['post_types'] as $pt ) {
			add_meta_box(
				'wpst_auto_featured_box',
				__( '自动首图特色图片 (WP Super Toolkit)', 'wp-super-toolkit' ),
				array( $this, 'render_meta_box' ),
				(string) $pt,
				'side',
				'low'
			);
		}
	}

	/**
	 * Render per-post opt-out checkbox.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	public function render_meta_box( $post ): void {
		wp_nonce_field( 'wpst_af_meta', 'wpst_af_nonce' );
		$skip = get_post_meta( (int) $post->ID, '_wpst_skip_auto_thumb', true );
		?>
		<label>
			<input type="checkbox" name="wpst_skip_auto_thumb" value="yes" <?php checked( 'yes', $skip ); ?> />
			<?php esc_html_e( '禁用自动提取首图作为特色图片', 'wp-super-toolkit' ); ?>
		</label>
		<?php
	}

	/**
	 * Save opt-out checkbox value.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function save_meta_box( int $post_id, $post ): void {
		if ( ! isset( $_POST['wpst_af_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpst_af_nonce'] ) ), 'wpst_af_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, '_wpst_skip_auto_thumb', ! empty( $_POST['wpst_skip_auto_thumb'] ) ? 'yes' : 'no' );
	}
}
