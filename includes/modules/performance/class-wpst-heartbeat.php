<?php
/**
 * WordPress Heartbeat API frequency/disable controller (WP Rocket style).
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Heartbeat {

	/**
	 * Register Heartbeat control hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'maybe_disable_heartbeat' ), 1 );
		add_filter( 'heartbeat_settings', array( $this, 'filter_heartbeat_interval' ) );
	}

	/**
	 * Determine current Heartbeat context (`editor`, `dashboard`, or `frontend`).
	 *
	 * @return string
	 */
	private function get_context(): string {
		if ( ! is_admin() ) {
			return 'frontend';
		}
		global $pagenow;
		if ( in_array( (string) $pagenow, array( 'post.php', 'post-new.php' ), true ) ) {
			return 'editor';
		}
		return 'dashboard';
	}

	/**
	 * Get configured rule (`allow`, `reduce`, `disable`) for current context.
	 *
	 * @return string
	 */
	private function get_rule_for_current_context(): string {
		$settings = get_option( 'wpst_performance_settings', array() );
		$ctx      = $this->get_context();
		$key      = 'heartbeat_' . $ctx;
		return (string) ( $settings[ $key ] ?? 'allow' );
	}

	/**
	 * Deregister Heartbeat script when disabled for the active context.
	 *
	 * @return void
	 */
	public function maybe_disable_heartbeat(): void {
		if ( 'disable' === $this->get_rule_for_current_context() && function_exists( 'wp_deregister_script' ) ) {
			wp_deregister_script( 'heartbeat' );
		}
	}

	/**
	 * Throttle Heartbeat polling interval to 120 seconds when set to `reduce`.
	 *
	 * @param array<string, mixed> $settings Heartbeat settings.
	 * @return array<string, mixed>
	 */
	public function filter_heartbeat_interval( array $settings ): array {
		if ( 'reduce' === $this->get_rule_for_current_context() ) {
			$settings['interval'] = 120;
		}
		return $settings;
	}
}
