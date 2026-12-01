<?php
/**
 * WP Rocket-like Database Cleaner & Optimizer.
 *
 * Cleans post revisions, auto-drafts, trashed posts, spam/trashed comments,
 * expired/all transients, and runs OPTIMIZE TABLE with optional scheduled WP-Cron.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// SQL here interpolates only table names ($wpdb tables and this plugin's own), integer IDs that went
// through absint()/intval(), and fixed conditions; every other value is passed through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

class WPST_DB_Cleaner {

	/**
	 * Scheduled cleanups only empty trash older than this many days.
	 */
	public const SCHEDULED_TRASH_MIN_AGE_DAYS = 7;

	/**
	 * Register scheduled DB cleanup cron.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wpst_db_scheduled_cleanup', array( $this, 'run_scheduled_cleanup' ) );
		$this->sync_cron_schedule();
	}

	/**
	 * Sync WP-Cron schedule with user setting (`off`, `daily`, `weekly`).
	 *
	 * @return void
	 */
	public function sync_cron_schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$settings = get_option( 'wpst_performance_settings', array() );
		$freq     = (string) ( $settings['db_auto_clean'] ?? 'off' );
		$next     = wp_next_scheduled( 'wpst_db_scheduled_cleanup' );

		if ( 'off' === $freq ) {
			if ( $next ) {
				wp_clear_scheduled_hook( 'wpst_db_scheduled_cleanup' );
			}
			return;
		}

		$recurrence = 'daily' === $freq ? 'daily' : 'weekly';
		// Frequency changed (e.g. daily -> weekly): drop the old event so the new interval applies.
		if ( $next && function_exists( 'wp_get_schedule' ) && wp_get_schedule( 'wpst_db_scheduled_cleanup' ) !== $recurrence ) {
			wp_clear_scheduled_hook( 'wpst_db_scheduled_cleanup' );
			$next = false;
		}
		if ( ! $next ) {
			wp_schedule_event( time() + 3600, $recurrence, 'wpst_db_scheduled_cleanup' );
		}
	}

	/**
	 * Count cleanable database items before running cleanup.
	 *
	 * @return array<string, int>
	 */
	public function get_counts(): array {
		global $wpdb;
		$now = time();

		return array(
			'revisions'          => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" ),
			'auto_drafts'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft'" ),
			'trashed_posts'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" ),
			'spam_comments'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'" ),
			'trashed_comments'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'trash'" ),
			'expired_transients' => (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
					'_transient_timeout_%',
					$now
				)
			),
			'all_transients'     => (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
					'_transient_%'
				)
			),
		);
	}

	/**
	 * Clean selected database categories.
	 *
	 * @param array<int, string> $targets List of target keys to clean.
	 * @return array<string, int> Affected counts per category.
	 */
	public function clean( array $targets, int $trash_min_age_days = 0 ): array {
		global $wpdb;
		$results = array();
		$now     = time();

		if ( in_array( 'revisions', $targets, true ) ) {
			$results['revisions'] = $this->delete_posts_where( "post_type = 'revision'" );
		}
		if ( in_array( 'auto_drafts', $targets, true ) ) {
			// An auto-draft is a post someone may be writing right now (the editor creates it on
			// open); like core, only remove ones that are clearly abandoned.
			$cutoff                 = gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
			$results['auto_drafts'] = $this->delete_posts_where( "post_status = 'auto-draft' AND post_date_gmt < '{$cutoff}'" );
		}
		if ( in_array( 'trashed_posts', $targets, true ) ) {
			$where = "post_status = 'trash'";
			if ( $trash_min_age_days > 0 ) {
				// Unattended runs leave recently trashed items restorable (WordPress keeps them 30 days).
				$cutoff = $now - $trash_min_age_days * DAY_IN_SECONDS;
				$where .= " AND ID NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_trash_meta_time' AND CAST(meta_value AS UNSIGNED) >= {$cutoff})";
			}
			$results['trashed_posts'] = $this->delete_posts_where( $where, true );
		}
		if ( in_array( 'spam_comments', $targets, true ) ) {
			$results['spam_comments'] = $this->delete_comments_where( 'spam' );
		}
		if ( in_array( 'trashed_comments', $targets, true ) ) {
			$results['trashed_comments'] = $this->delete_comments_where( 'trash' );
		}
		if ( in_array( 'expired_transients', $targets, true ) && function_exists( 'delete_expired_transients' ) ) {
			$before = $this->get_counts()['expired_transients'];
			delete_expired_transients( true );
			$results['expired_transients'] = $before;
		} elseif ( in_array( 'expired_transients', $targets, true ) ) {
			$expired = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
					'_transient_timeout_%',
					$now
				)
			);
			$count = 0;
			if ( is_array( $expired ) ) {
				foreach ( $expired as $timeout_key ) {
					$value_key = str_replace( '_transient_timeout_', '_transient_', (string) $timeout_key );
					$wpdb->delete( $wpdb->options, array( 'option_name' => $timeout_key ) );
					$wpdb->delete( $wpdb->options, array( 'option_name' => $value_key ) );
					++$count;
				}
			}
			$results['expired_transients'] = $count;
		}
		if ( in_array( 'all_transients', $targets, true ) ) {
			$results['all_transients'] = (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$wpdb->esc_like( '_transient_' ) . '%',
					$wpdb->esc_like( '_site_transient_' ) . '%'
				)
			);
		}
		if ( in_array( 'optimize_tables', $targets, true ) ) {
			$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
			$opt    = 0;
			if ( is_array( $tables ) ) {
				foreach ( $tables as $t ) {
					$safe = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $t );
					if ( '' !== $safe ) {
						$wpdb->query( "OPTIMIZE TABLE `{$safe}`" );
						++$opt;
					}
				}
			}
			$results['optimize_tables'] = $opt;
		}

		if ( in_array( 'optimize_fragmented_tables', $targets, true ) ) {
			$opt  = 0;
			$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$free = (int) ( $row['Data_free'] ?? 0 );
					$size = (int) ( $row['Data_length'] ?? 0 ) + (int) ( $row['Index_length'] ?? 0 );
					// Only worth it with >= 10 MB reclaimable and >= 20% fragmentation.
					if ( $free < 10 * 1024 * 1024 || $free < 0.2 * max( 1, $size ) ) {
						continue;
					}
					$safe = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) ( $row['Name'] ?? '' ) );
					if ( '' !== $safe ) {
						$wpdb->query( "OPTIMIZE TABLE `{$safe}`" );
						++$opt;
					}
				}
			}
			$results['optimize_fragmented_tables'] = $opt;
		}

		update_option( 'wpst_db_cleaner_last_run', gmdate( 'Y-m-d H:i:s' ), false );
		return $results;
	}

	/**
	 * Cron callback executing safe standard cleanup.
	 *
	 * @return void
	 */
	public function run_scheduled_cleanup(): void {
		// OPTIMIZE TABLE rebuilds InnoDB tables and can lock large tables for minutes,
		// so the unattended run only optimizes tables with significant reclaimable space.
		$this->clean( array( 'revisions', 'auto_drafts', 'trashed_posts', 'spam_comments', 'trashed_comments', 'expired_transients', 'optimize_fragmented_tables' ), self::SCHEDULED_TRASH_MIN_AGE_DAYS );
	}

	/**
	 * Delete posts matching a fixed WHERE clause in chunks, together with their metadata.
	 *
	 * @param string $where       Trusted, constant SQL condition on the posts table.
	 * @param bool   $full_delete Use wp_delete_post() so terms, comments and attachments are cleaned too.
	 * @return int Deleted post count.
	 */
	private function delete_posts_where( string $where, bool $full_delete = false ): int {
		global $wpdb;
		$deleted = 0;

		for ( $guard = 0; $guard < 200; $guard++ ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE {$where} LIMIT 500" ) );
			if ( empty( $ids ) ) {
				break;
			}

			if ( $full_delete && function_exists( 'wp_delete_post' ) ) {
				foreach ( $ids as $id ) {
					if ( wp_delete_post( $id, true ) ) {
						++$deleted;
					} else {
						// Avoid looping forever on a post that refuses to delete.
						$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID = {$id}" );
						++$deleted;
					}
				}
				continue;
			}

			$in = implode( ',', $ids );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})" );
			if ( ! empty( $wpdb->term_relationships ) ) {
				$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$in})" );
			}
			$deleted += (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})" );
			if ( function_exists( 'clean_post_cache' ) ) {
				foreach ( $ids as $id ) {
					clean_post_cache( $id );
				}
			}
		}

		return $deleted;
	}

	/**
	 * Delete comments with the given status in chunks, together with their metadata.
	 *
	 * @param string $status `spam` or `trash`.
	 * @return int Deleted comment count.
	 */
	private function delete_comments_where( string $status ): int {
		global $wpdb;
		$status  = 'spam' === $status ? 'spam' : 'trash';
		$deleted = 0;

		for ( $guard = 0; $guard < 200; $guard++ ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = '{$status}' LIMIT 500" ) );
			if ( empty( $ids ) ) {
				break;
			}
			$in = implode( ',', $ids );
			if ( ! empty( $wpdb->commentmeta ) ) {
				$wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN ({$in})" );
			}
			$deleted += (int) $wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_ID IN ({$in})" );
		}

		return $deleted;
	}
}
