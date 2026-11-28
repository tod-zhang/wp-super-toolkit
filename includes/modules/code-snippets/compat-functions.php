<?php
/**
 * Code_Snippets namespace helper compatibility functions.
 *
 * Only defined when original Code Snippets plugin is not active.
 *
 * @package WP_Super_Toolkit
 */

namespace Code_Snippets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( __NAMESPACE__ . '\\get_snippets' ) ) {
	/**
	 * Retrieve code snippets.
	 *
	 * @param array<int, int> $ids     Optional snippet IDs.
	 * @param bool|null       $network Network flag.
	 * @return array<int, array<string, mixed>>
	 */
	function get_snippets( array $ids = array(), ?bool $network = null ): array {
		$db  = new \WPST_Snippets_DB();
		$net = (bool) $network;
		if ( ! empty( $ids ) ) {
			$out = array();
			foreach ( $ids as $id ) {
				$item = $db->get_snippet( (int) $id, $net );
				if ( $item ) {
					$out[] = $item;
				}
			}
			return $out;
		}
		$res = $db->query_snippets( array( 'network' => $net ) );
		return $res['items'];
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_snippet' ) ) {
	/**
	 * Retrieve a single snippet by ID.
	 *
	 * @param int       $id      Snippet ID.
	 * @param bool|null $network Network flag.
	 * @return array<string, mixed>|null
	 */
	function get_snippet( int $id = 0, ?bool $network = null ): ?array {
		$db = new \WPST_Snippets_DB();
		return $db->get_snippet( $id, (bool) $network );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\save_snippet' ) ) {
	/**
	 * Save a snippet.
	 *
	 * @param array<string, mixed>|object $snippet Snippet array or object.
	 * @return array<string, mixed>|\WP_Error
	 */
	function save_snippet( $snippet ) {
		$db   = new \WPST_Snippets_DB();
		$data = is_object( $snippet ) ? get_object_vars( $snippet ) : (array) $snippet;
		return $db->save_snippet( $data, ! empty( $data['network'] ) );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\activate_snippet' ) ) {
	/**
	 * Activate a snippet by ID.
	 *
	 * @param int       $id      Snippet ID.
	 * @param bool|null $network Network flag.
	 * @return array<string, mixed>|\WP_Error
	 */
	function activate_snippet( int $id, ?bool $network = null ) {
		$db = new \WPST_Snippets_DB();
		return $db->set_active( $id, true, (bool) $network );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\deactivate_snippet' ) ) {
	/**
	 * Deactivate a snippet by ID.
	 *
	 * @param int       $id      Snippet ID.
	 * @param bool|null $network Network flag.
	 * @return array<string, mixed>|\WP_Error
	 */
	function deactivate_snippet( int $id, ?bool $network = null ) {
		$db = new \WPST_Snippets_DB();
		return $db->set_active( $id, false, (bool) $network );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\delete_snippet' ) ) {
	/**
	 * Delete a snippet by ID.
	 *
	 * @param int       $id      Snippet ID.
	 * @param bool|null $network Network flag.
	 * @return bool
	 */
	function delete_snippet( int $id, ?bool $network = null ): bool {
		$db = new \WPST_Snippets_DB();
		return $db->delete_snippet( $id, (bool) $network );
	}
}
