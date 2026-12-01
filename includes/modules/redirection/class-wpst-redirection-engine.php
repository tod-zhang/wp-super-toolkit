<?php
/**
 * High-performance Redirection matching, 404 logging, and slug-change monitoring engine.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// SQL here interpolates only table names ($wpdb tables and this plugin's own), integer IDs that went
// through absint()/intval(), and fixed conditions; every other value is passed through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

class WPST_Redirection_Engine {

	/**
	 * Repository instance.
	 *
	 * @var WPST_Redirection_DB
	 */
	private WPST_Redirection_DB $db;

	/**
	 * Constructor.
	 *
	 * @param WPST_Redirection_DB $db Repository instance.
	 */
	public function __construct( WPST_Redirection_DB $db ) {
		$this->db = $db;
	}

	/**
	 * Hook WordPress lifecycle events.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'handle_incoming_request' ), 1 );
		add_action( 'template_redirect', array( $this, 'handle_404_logging' ), 99 );
		add_action( 'post_updated', array( $this, 'monitor_slug_change' ), 10, 3 );
		add_action( 'wpst_redirection_log_expire', array( $this, 'expire_old_logs' ) );

		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'wpst_redirection_log_expire' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'wpst_redirection_log_expire' );
		}
	}

	/**
	 * Evaluate an incoming request URI against active redirects without exiting (testable core).
	 *
	 * @param string               $request_uri Request path + optional query string.
	 * @param array<string, mixed> $context     Optional server/request context (referrer, agent, ip, logged_in, cookies, headers).
	 * @return array<string, mixed>|null Matched action payload or null if no rule matched.
	 */
	public function match_request( string $request_uri, array $context = array() ): ?array {
		if ( '' === $request_uri ) {
			return null;
		}

		// Browsers send non-ASCII paths percent-encoded while rules are often saved as typed
		// (/中文/), so both forms are looked up and compared.
		$decoded_uri     = rawurldecode( $request_uri );
		$normalized_path = WPST_Redirection_DB::normalize_match_url( $request_uri, false );
		$candidates      = $this->db->get_candidates_for_path( array( $normalized_path, WPST_Redirection_DB::normalize_match_url( $decoded_uri, false ) ) );
		if ( empty( $candidates ) ) {
			return null;
		}

		$req_path  = (string) ( wp_parse_url( $request_uri, PHP_URL_PATH ) ?? '/' );
		$req_query = (string) ( wp_parse_url( $request_uri, PHP_URL_QUERY ) ?? '' );
		$dec_path  = rawurldecode( $req_path );

		foreach ( $candidates as $row ) {
			$item       = $this->db->normalize_item( $row );
			$source_cfg = $item['match_data']['source'] ?? array();
			$flag_case  = ! empty( $source_cfg['flag_case'] );
			$flag_trail = ! empty( $source_cfg['flag_trailing'] );
			$flag_query = (string) ( $source_cfg['flag_query'] ?? 'exact' );
			$is_regex   = ! empty( $item['regex'] );

			$regex_matches = array();
			$matched       = false;

			if ( $is_regex ) {
				$pattern = '@' . str_replace( '@', '\@', $item['url'] ) . '@' . ( $flag_case ? 'i' : '' );
				$subject = ( 'ignore' === $flag_query || 'pass' === $flag_query ) ? $req_path : $request_uri;
				if ( @preg_match( $pattern, $subject, $regex_matches ) === 1 ) {
					$matched = true;
				} else {
					$decoded = ( 'ignore' === $flag_query || 'pass' === $flag_query ) ? $dec_path : $decoded_uri;
					if ( $decoded !== $subject && @preg_match( $pattern . 'u', $decoded, $regex_matches ) === 1 ) {
						$matched = true;
					} else {
						$regex_matches = array();
					}
				}
			} else {
				$rule_path  = (string) ( wp_parse_url( $item['url'], PHP_URL_PATH ) ?? '/' );
				$rule_query = (string) ( wp_parse_url( $item['url'], PHP_URL_QUERY ) ?? '' );

				$cmp_req_path  = $flag_case ? strtolower( $dec_path ) : $dec_path;
				$cmp_rule_path = $flag_case ? strtolower( rawurldecode( $rule_path ) ) : rawurldecode( $rule_path );

				if ( $flag_trail ) {
					$cmp_req_path  = '/' === $cmp_req_path ? '/' : rtrim( $cmp_req_path, '/' );
					$cmp_rule_path = '/' === $cmp_rule_path ? '/' : rtrim( $cmp_rule_path, '/' );
				}

				if ( $cmp_req_path === $cmp_rule_path ) {
					if ( 'exact' === $flag_query ) {
						$q1 = array();
						$q2 = array();
						parse_str( $req_query, $q1 );
						parse_str( $rule_query, $q2 );
						ksort( $q1 );
						ksort( $q2 );
						$matched = ( $q1 == $q2 );
					} else {
						// 'ignore' or 'pass'.
						$matched = true;
					}
				}
			}

			if ( ! $matched ) {
				continue;
			}

			$target = $this->resolve_target_url( $item, $context, $regex_matches );

			// Append original query parameters when flag_query === 'pass'.
			if ( 'pass' === $flag_query && '' !== $req_query && is_string( $target ) && '' !== $target ) {
				$sep    = strpos( $target, '?' ) === false ? '?' : '&';
				$target = $target . $sep . $req_query;
			}

			// Loop protection for URL redirects.
			if ( 'url' === $item['action_type'] && is_string( $target ) ) {
				$target_path  = (string) ( wp_parse_url( $target, PHP_URL_PATH ) ?? '' );
				$target_query = (string) ( wp_parse_url( $target, PHP_URL_QUERY ) ?? '' );
				$target_host  = wp_parse_url( $target, PHP_URL_HOST );
				$curr_host    = (string) ( $context['host'] ?? WPST_Request::host() );
				if ( ( empty( $target_host ) || $target_host === $curr_host )
					&& rtrim( strtolower( $target_path ), '/' ) === rtrim( strtolower( $req_path ), '/' )
					&& $target_query === $req_query
				) {
					continue;
				}
			}

			return array(
				'item'        => $item,
				'tracking'    => ! isset( $row['group_tracking'] ) || ! empty( $row['group_tracking'] ),
				'action_type' => $item['action_type'],
				'action_code' => (int) $item['action_code'],
				'target'      => $target,
			);
		}

		return null;
	}

	/**
	 * Resolve destination URL based on match_type and regex capture groups.
	 *
	 * @param array<string, mixed> $item          Normalized redirect rule.
	 * @param array<string, mixed> $context       Request context.
	 * @param array<int, string>   $regex_matches Regex capture groups.
	 * @return string|null
	 */
	private function resolve_target_url( array $item, array $context, array $regex_matches ): ?string {
		$action_data = is_array( $item['action_data'] ) ? $item['action_data'] : array();
		$match_type  = (string) $item['match_type'];
		$target      = '';

		switch ( $match_type ) {
			case 'login':
				$logged_in = array_key_exists( 'logged_in', $context )
					? (bool) $context['logged_in']
					: ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() );
				$target    = $logged_in ? (string) ( $action_data['logged_in'] ?? '' ) : (string) ( $action_data['logged_out'] ?? '' );
				break;

			case 'referrer':
				$ref    = (string) ( $context['referrer'] ?? WPST_Request::referrer() );
				$needle = (string) ( $action_data['referrer'] ?? '' );
				$is_hit = '' !== $needle && stripos( $ref, $needle ) !== false;
				$target = $is_hit ? (string) ( $action_data['url_from'] ?? '' ) : (string) ( $action_data['url_notfrom'] ?? '' );
				break;

			case 'agent':
				$agent  = (string) ( $context['agent'] ?? WPST_Request::user_agent() );
				$needle = (string) ( $action_data['agent'] ?? '' );
				$is_hit = '' !== $needle && stripos( $agent, $needle ) !== false;
				$target = $is_hit ? (string) ( $action_data['url_from'] ?? '' ) : (string) ( $action_data['url_notfrom'] ?? '' );
				break;

			case 'cookie':
				$cookies = is_array( $context['cookies'] ?? null ) ? $context['cookies'] : WPST_Request::cookies();
				$name    = (string) ( $action_data['name'] ?? '' );
				$val     = (string) ( $action_data['value'] ?? '' );
				$is_hit  = '' !== $name && isset( $cookies[ $name ] ) && ( '' === $val || (string) $cookies[ $name ] === $val );
				$target  = $is_hit ? (string) ( $action_data['url_from'] ?? '' ) : (string) ( $action_data['url_notfrom'] ?? '' );
				break;

			case 'ip':
				$ip     = (string) ( $context['ip'] ?? $this->get_client_ip( false ) );
				$ips    = is_array( $action_data['ip'] ?? null ) ? $action_data['ip'] : array( (string) ( $action_data['ip'] ?? '' ) );
				$is_hit = in_array( $ip, $ips, true );
				$target = $is_hit ? (string) ( $action_data['url_from'] ?? '' ) : (string) ( $action_data['url_notfrom'] ?? '' );
				break;

			default:
				$target = (string) ( $action_data['url'] ?? '' );
				break;
		}

		if ( '' === $target ) {
			return 'error' === $item['action_type'] || 'nothing' === $item['action_type'] ? '' : null;
		}

		// Replace $1, $2 ... \1, \2 regex capture references.
		if ( ! empty( $regex_matches ) ) {
			$target = self::substitute_captures( $target, $regex_matches );
		}

		return $target;
	}

	/**
	 * Replace `$n`, `${n}` and `\n` in a target with capture groups, like preg_replace(): a group
	 * that did not take part in the match (including trailing optional groups, which preg_match
	 * leaves out of the array) becomes an empty string, and `$10` is never read as `$1` + "0".
	 *
	 * @param string             $target  Target URL.
	 * @param array<int, string> $matches preg_match() groups.
	 * @return string
	 */
	public static function substitute_captures( string $target, array $matches ): string {
		return (string) preg_replace_callback(
			'/\$\{(\d{1,2})\}|\$(\d{1,2})|\\\\(\d{1,2})/',
			static function ( array $m ) use ( $matches ): string {
				$idx = (int) ( '' !== ( $m[1] ?? '' ) ? $m[1] : ( '' !== ( $m[2] ?? '' ) ? $m[2] : ( $m[3] ?? '0' ) ) );
				return (string) ( $matches[ $idx ] ?? '' );
			},
			$target
		);
	}

	/**
	 * Live WordPress `init` handler for executing matched redirects.
	 *
	 * @return void
	 */
	public function handle_incoming_request(): void {
		if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$request_uri = WPST_Request::uri( '' );
		if ( '' === $request_uri || str_starts_with( $request_uri, '/wp-json/' ) || str_starts_with( $request_uri, '/wp-admin' ) ) {
			return;
		}

		$match = $this->match_request( $request_uri );
		if ( null === $match ) {
			return;
		}

		$this->record_match_hit( $match, $request_uri );

		$action = $match['action_type'];
		$code   = (int) $match['action_code'];
		$target = (string) ( $match['target'] ?? '' );

		if ( 'nothing' === $action ) {
			return;
		}

		if ( 'error' === $action ) {
			status_header( $code > 0 ? $code : 410 );
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}
			echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html( (string) $code ) . '</title></head><body><h1>' . esc_html( (string) $code ) . '</h1></body></html>';
			exit;
		}

		if ( 'random' === $action ) {
			$posts = get_posts(
				array(
					'posts_per_page' => 1,
					'orderby'        => 'rand',
					'post_status'    => 'publish',
				)
			);
			if ( ! empty( $posts ) ) {
				$target = (string) get_permalink( $posts[0] );
			}
		}

		if ( 'url' === $action && '' !== $target ) {
			if ( function_exists( 'wp_redirect' ) ) {
				wp_redirect( $target, $code > 0 ? $code : 301, 'WP Super Toolkit' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect rules configured by an administrator may point to other sites.
			} else {
				header( 'Location: ' . $target, true, $code > 0 ? $code : 301 );
			}
			exit;
		}
	}

	/**
	 * Record hit statistics and write redirect log entry.
	 *
	 * @param array<string, mixed> $match       Match result from match_request().
	 * @param string               $request_uri Incoming request URI.
	 * @return void
	 */
	public function record_match_hit( array $match, string $request_uri ): void {
		$options = $this->db->get_options();
		$item    = $match['item'];

		if ( ! empty( $options['track_hits'] ) ) {
			$this->db->increment_hit( (int) $item['id'] );
		}

		if ( ! empty( $match['tracking'] ) && (int) ( $options['expire_redirect'] ?? 7 ) >= 0 ) {
			$this->db->add_log(
				array(
					'url'            => $request_uri,
					'domain'         => WPST_Request::host(),
					'sent_to'        => esc_url_raw( (string) ( $match['target'] ?? '' ) ),
					'agent'          => WPST_Request::user_agent(),
					'referrer'       => WPST_Request::referrer(),
					'http_code'      => (int) $match['action_code'],
					'request_method' => WPST_Request::method(),
					'redirection_id' => (int) $item['id'],
					'group_id'       => (int) $item['group_id'],
					'ip'             => $this->get_client_ip( 2 === (int) ( $options['ip_logging'] ?? 1 ) ),
				)
			);
		}
	}

	/**
	 * Log 404 responses on template_redirect.
	 *
	 * @return void
	 */
	public function handle_404_logging(): void {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return;
		}

		$options = $this->db->get_options();
		if ( empty( $options['log_404'] ) ) {
			return;
		}

		$this->log_404_request( WPST_Request::uri() );
	}

	/**
	 * Persist a 404 request record (also directly testable).
	 *
	 * @param string $request_uri Request URI.
	 * @return void
	 */
	public function log_404_request( string $request_uri ): void {
		$options = $this->db->get_options();
		$ip_mode = (int) ( $options['ip_logging'] ?? 1 );

		$this->db->add_404(
			array(
				'url'            => $request_uri,
				'domain'         => WPST_Request::host(),
				'agent'          => WPST_Request::user_agent(),
				'referrer'       => WPST_Request::referrer(),
				'request_method' => WPST_Request::method(),
				'ip'             => 0 === $ip_mode ? '' : $this->get_client_ip( 2 === $ip_mode ),
			)
		);
	}

	/**
	 * Automatically create a 301 redirect when a published post/page permalink changes.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Updated post object.
	 * @param WP_Post $post_before Previous post object.
	 * @return void
	 */
	public function monitor_slug_change( int $post_id, $post_after, $post_before ): void {
		$options = $this->db->get_options();
		$group   = (int) ( $options['monitor_post'] ?? 0 );
		if ( $group <= 0 ) {
			return;
		}

		$monitored_types = is_array( $options['monitor_types'] ?? null ) ? $options['monitor_types'] : array( 'post', 'page' );
		if ( ! in_array( $post_after->post_type, $monitored_types, true ) ) {
			return;
		}

		if ( 'publish' !== $post_before->post_status || 'publish' !== $post_after->post_status ) {
			return;
		}

		if ( $post_before->post_name === $post_after->post_name || '' === $post_before->post_name ) {
			return;
		}

		$old_path = '/' . trim( (string) $post_before->post_name, '/' ) . '/';
		$new_url  = function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '/' . trim( (string) $post_after->post_name, '/' ) . '/';
		$new_path = (string) ( wp_parse_url( $new_url, PHP_URL_PATH ) ?? $new_url );

		if ( $old_path === $new_path ) {
			return;
		}

		$this->db->save_item(
			array(
				'url'         => $old_path,
				'action_data' => array( 'url' => $new_path ),
				'action_type' => 'url',
				'action_code' => 301,
				'match_type'  => 'url',
				'group_id'    => $group,
				'title'       => sprintf( /* translators: %s: value shown in the message. */ __( '自动监控别名变更：%s', 'wp-super-toolkit' ), $post_after->post_title ),
			)
		);
	}

	/**
	 * Prune expired redirect and 404 logs via WP-Cron.
	 *
	 * @return void
	 */
	public function expire_old_logs(): void {
		global $wpdb;
		$options = $this->db->get_options();

		$days_log = (int) ( $options['expire_redirect'] ?? 7 );
		if ( $days_log > 0 ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days_log * DAY_IN_SECONDS ) );
			$table  = $this->db->table( 'logs' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s", $cutoff ) );
		}

		$days_404 = (int) ( $options['expire_404'] ?? 7 );
		if ( $days_404 > 0 ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days_404 * DAY_IN_SECONDS ) );
			$table  = $this->db->table( '404' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s", $cutoff ) );
		}
	}

	/**
	 * Extract client IP with optional anonymization.
	 *
	 * @param bool $anonymize Whether to mask last octet/segments.
	 * @return string
	 */
	private function get_client_ip( bool $anonymize = false ): string {
		$ip = WPST_Request::ip( 'REMOTE_ADDR' );
		if ( '' !== WPST_Request::ip( 'HTTP_CF_CONNECTING_IP' ) ) {
			$ip = WPST_Request::ip( 'HTTP_CF_CONNECTING_IP' );
		} elseif ( '' !== WPST_Request::ip( 'HTTP_X_FORWARDED_FOR' ) ) {
			$ip = WPST_Request::ip( 'HTTP_X_FORWARDED_FOR' );
		}

		if ( $anonymize && '' !== $ip ) {
			if ( function_exists( 'wp_privacy_anonymize_ip' ) ) {
				return (string) wp_privacy_anonymize_ip( $ip );
			}
			return (string) preg_replace( '/\.\d+$/', '.0', $ip );
		}

		return $ip;
	}
}
