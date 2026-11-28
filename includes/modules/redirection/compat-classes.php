<?php
/**
 * Red_Item compatibility facade for snippets/themes calling Redirection PHP API directly.
 *
 * Only defined when original Redirection plugin is not active.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Red_Item', false ) ) {
	define( 'WPST_RED_ITEM_COMPAT', true );

	class Red_Item {

		/**
		 * Underlying normalized redirect array.
		 *
		 * @var array<string, mixed>
		 */
		private array $data;

		/**
		 * Constructor.
		 *
		 * @param array<string, mixed> $data Normalized item.
		 */
		public function __construct( array $data ) {
			$this->data = $data;
		}

		/**
		 * Fetch matching redirects for a given URL.
		 *
		 * @param string $url Source URL.
		 * @return array<int, Red_Item>
		 */
		public static function get_for_url( string $url ): array {
			$db   = new WPST_Redirection_DB();
			$path = WPST_Redirection_DB::normalize_match_url( $url, false );
			$rows = $db->get_candidates_for_path( $path );
			$out  = array();
			foreach ( $rows as $row ) {
				$out[] = new self( $db->normalize_item( $row ) );
			}
			return $out;
		}

		/**
		 * Fetch a redirect by ID.
		 *
		 * @param int $id Redirect ID.
		 * @return Red_Item|false
		 */
		public static function get_by_id( int $id ) {
			$db   = new WPST_Redirection_DB();
			$item = $db->get_item( $id );
			return $item ? new self( $item ) : false;
		}

		/**
		 * Create a new redirect rule.
		 *
		 * @param array<string, mixed> $details Rule fields.
		 * @return Red_Item|WP_Error
		 */
		public static function create( array $details ) {
			$db    = new WPST_Redirection_DB();
			$saved = $db->save_item( $details );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			return new self( $saved );
		}

		/**
		 * Return ID.
		 *
		 * @return int
		 */
		public function get_id(): int {
			return (int) ( $this->data['id'] ?? 0 );
		}

		/**
		 * Return source URL.
		 *
		 * @return string
		 */
		public function get_url(): string {
			return (string) ( $this->data['url'] ?? '' );
		}

		/**
		 * Return destination URL.
		 *
		 * @return string
		 */
		public function get_action_data(): string {
			return (string) ( $this->data['action_data']['url'] ?? '' );
		}

		/**
		 * Return associative array representation.
		 *
		 * @return array<string, mixed>
		 */
		public function to_json(): array {
			return $this->data;
		}
	}
}
