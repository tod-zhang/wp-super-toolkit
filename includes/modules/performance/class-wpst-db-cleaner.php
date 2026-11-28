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

class WPST_DB_Cleaner {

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

		if ( ! $next ) {
			$recurrence = 'daily' === $freq ? 'daily' : 'weekly';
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
	public function clean( array $targets ): array {
		global $wpdb;
		$results = array();
		$now     = time();

		if ( in_array( 'revisions', $targets, true ) ) {
			$results['revisions'] = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'revision'" );
		}
		if ( in_array( 'auto_drafts', $targets, true ) ) {
			$results['auto_drafts'] = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_status = 'auto-draft'" );
		}
		if ( in_array( 'trashed_posts', $targets, true ) ) {
			$results['trashed_posts'] = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_status = 'trash'" );
		}
		if ( in_array( 'spam_comments', $targets, true ) ) {
			$results['spam_comments'] = (int) $wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_approved = 'spam'" );
		}
		if ( in_array( 'trashed_comments', $targets, true ) ) {
			$results['trashed_comments'] = (int) $wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_approved = 'trash'" );
		}
		if ( in_array( 'expired_transients', $targets, true ) ) {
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
					'_transient_%',
					'_site_transient_%'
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

		update_option( 'wpst_db_cleaner_last_run', gmdate( 'Y-m-d H:i:s' ), false );
		return $results;
	}

	/**
	 * Cron callback executing safe standard cleanup.
	 *
	 * @return void
	 */
	public function run_scheduled_cleanup(): void {
		$this->clean( array( 'revisions', 'auto_drafts', 'trashed_posts', 'spam_comments', 'trashed_comments', 'expired_transients', 'optimize_tables' ) );
	}
}
