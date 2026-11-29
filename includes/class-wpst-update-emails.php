<?php
/**
 * Disable WordPress auto-update email notifications (core / plugins / themes).
 *
 * Settings live in `wpst_general_settings`:
 *   - disable_core_update_email   (bool)
 *   - disable_plugin_update_email (bool)
 *   - disable_theme_update_email  (bool)
 *   - update_email_on_failure     (bool) keep sending when an update failed.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Update_Emails {

	/**
	 * Register auto-update email filters.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'auto_core_update_send_email', array( $this, 'filter_core_email' ), 10, 2 );
		add_filter( 'auto_plugin_update_send_email', array( $this, 'filter_plugin_email' ), 10, 2 );
		add_filter( 'auto_theme_update_send_email', array( $this, 'filter_theme_email' ), 10, 2 );
	}

	/**
	 * Read settings. Every switch defaults to on: success emails are disabled and
	 * failure emails are still sent. A key the site never saved uses that default;
	 * a saved value (on or off) is always kept.
	 *
	 * @return array<string, bool>
	 */
	public function get_settings(): array {
		$saved = get_option( 'wpst_general_settings', array() );
		$saved = is_array( $saved ) ? $saved : array();
		$on = static function ( string $key ) use ( $saved ): bool {
			return ! array_key_exists( $key, $saved ) || ! empty( $saved[ $key ] );
		};
		return array(
			'core'       => $on( 'disable_core_update_email' ),
			'plugin'     => $on( 'disable_plugin_update_email' ),
			'theme'      => $on( 'disable_theme_update_email' ),
			'on_failure' => $on( 'update_email_on_failure' ),
		);
	}

	/**
	 * Core update emails. `$type` is success, fail, critical or manual.
	 *
	 * @param bool   $send Whether to send.
	 * @param string $type Email type.
	 * @return bool
	 */
	public function filter_core_email( $send, $type = '' ): bool {
		$s = $this->get_settings();
		if ( ! $s['core'] ) {
			return (bool) $send;
		}
		if ( $s['on_failure'] && in_array( (string) $type, array( 'fail', 'critical' ), true ) ) {
			return (bool) $send;
		}
		return false;
	}

	/**
	 * Plugin update summary emails.
	 *
	 * @param bool         $send    Whether to send.
	 * @param array<mixed> $results Update results.
	 * @return bool
	 */
	public function filter_plugin_email( $send, $results = array() ): bool {
		return $this->filter_items_email( 'plugin', (bool) $send, $results );
	}

	/**
	 * Theme update summary emails.
	 *
	 * @param bool         $send    Whether to send.
	 * @param array<mixed> $results Update results.
	 * @return bool
	 */
	public function filter_theme_email( $send, $results = array() ): bool {
		return $this->filter_items_email( 'theme', (bool) $send, $results );
	}

	/**
	 * Shared logic for plugin/theme emails.
	 *
	 * @param string       $kind    `plugin` or `theme`.
	 * @param bool         $send    Whether to send.
	 * @param array<mixed> $results Update results.
	 * @return bool
	 */
	private function filter_items_email( string $kind, bool $send, $results ): bool {
		$s = $this->get_settings();
		if ( ! $s[ $kind ] ) {
			return $send;
		}
		if ( $s['on_failure'] && self::has_failure( $results ) ) {
			return $send;
		}
		return false;
	}

	/**
	 * Whether any update result in the list failed.
	 *
	 * @param mixed $results Update result objects (each with a `result` property).
	 * @return bool
	 */
	public static function has_failure( $results ): bool {
		if ( ! is_array( $results ) ) {
			return false;
		}
		foreach ( $results as $item ) {
			$result = is_object( $item ) ? ( $item->result ?? null ) : ( is_array( $item ) ? ( $item['result'] ?? null ) : null );
			if ( true !== $result ) {
				return true;
			}
		}
		return false;
	}
}
