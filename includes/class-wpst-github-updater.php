<?php
/**
 * Native WordPress Admin GitHub Releases One-Click Auto-Updater.
 *
 * Enables seamless updates directly from GitHub Releases (`tod-zhang/wp-super-toolkit`)
 * inside WordPress Admin -> Plugins & Dashboard -> Updates.
 * Supports both Public repositories (zero-config) and Private repositories
 * (via fine-grained read-only GitHub Token in settings or `WPST_GITHUB_TOKEN` constant),
 * safely handling GitHub's 302 pre-signed S3 asset redirects without leaking Authorization headers.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_GitHub_Updater {

	/**
	 * Site transient key caching latest GitHub release metadata.
	 */
	public const TRANSIENT_KEY = 'wpst_gh_release_cache';

	/**
	 * Hourly cron hook that looks for a new release and installs it right away when auto-updates are on.
	 */
	public const CRON_HOOK = 'wpst_hourly_update_check';

	/**
	 * Option flag: auto-updates were switched on by default once (so a later opt-out sticks).
	 */
	public const DEFAULTED_FLAG = 'wpst_auto_update_defaulted';

	/**
	 * How long a GitHub release lookup is cached (seconds).
	 */
	public const CACHE_TTL = 3600;

	/**
	 * Option holding the last automatic update attempt, its result and the failure back-off.
	 */
	public const STATE_OPTION = 'wpst_update_state';

	/**
	 * A release must be this old before it is installed automatically, so a burst of quick
	 * follow-up releases is installed once (the last one) instead of one update per release.
	 */
	public const SETTLE_SECONDS = 3600;

	/**
	 * Minimum gap between two automatic update attempts of this plugin.
	 */
	public const MIN_ATTEMPT_GAP = 3 * 3600;

	/**
	 * An attempt still marked "in progress" after this long was cut off (PHP killed, timeout).
	 */
	public const STALE_ATTEMPT = 1800;

	/**
	 * Wait after the 1st, 2nd and 3rd+ consecutive failed automatic update.
	 *
	 * @var array<int, int>
	 */
	public const FAILURE_BACKOFF = array( 6 * 3600, 24 * 3600, 72 * 3600 );


	/**
	 * Plugin directory slug.
	 *
	 * @var string
	 */
	private string $slug = 'wp-super-toolkit';

	/**
	 * Default GitHub repository (`owner/repo`).
	 *
	 * @var string
	 */
	private string $default_repo = 'tod-zhang/wp-super-toolkit';

	/**
	 * Register WordPress core plugin update hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_updates' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info_modal' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download_private_asset' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_source_dir' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'purge_cache_after_upgrade' ), 10, 2 );
		add_filter( 'plugin_action_links_' . WPST_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );
		add_action( 'admin_init', array( $this, 'handle_manual_check_query' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_hourly_check' ) );
		add_filter( 'auto_update_plugin', array( $this, 'filter_auto_update' ), 20, 2 );
		add_filter( 'upgrader_pre_install', array( $this, 'mark_attempt_started' ), 10, 2 );
		add_filter( 'upgrader_install_package_result', array( $this, 'record_install_result' ), 10, 2 );
		add_action( 'automatic_updates_complete', array( $this, 'record_automatic_results' ) );
		add_action( 'admin_notices', array( $this, 'render_failure_notice' ) );

		$this->reconcile_state();
		$this->maybe_enable_auto_update_by_default();
		$this->schedule_hourly_check();
	}

	/**
	 * Read WordPress core's list of plugins with auto-updates on.
	 *
	 * @return array<int, string>
	 */
	private function get_core_auto_update_list(): array {
		$list = function_exists( 'get_site_option' ) ? get_site_option( 'auto_update_plugins', array() ) : get_option( 'auto_update_plugins', array() );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	/**
	 * Whether WordPress core auto-updates are switched on for this plugin.
	 *
	 * @return bool
	 */
	public function is_auto_update_enabled(): bool {
		return in_array( WPST_PLUGIN_BASENAME, $this->get_core_auto_update_list(), true );
	}

	/**
	 * Turn this plugin's WordPress core auto-update on or off (same switch as the Plugins screen link).
	 *
	 * @param bool $enabled Desired state.
	 * @return void
	 */
	public function set_auto_update( bool $enabled ): void {
		$list = array_values( array_diff( $this->get_core_auto_update_list(), array( WPST_PLUGIN_BASENAME ) ) );
		if ( $enabled ) {
			$list[] = WPST_PLUGIN_BASENAME;
		}
		if ( function_exists( 'update_site_option' ) ) {
			update_site_option( 'auto_update_plugins', $list );
		} else {
			update_option( 'auto_update_plugins', $list );
		}
	}

	/**
	 * Switch auto-updates on once for new and existing installs; a later opt-out is respected.
	 *
	 * @return void
	 */
	public function maybe_enable_auto_update_by_default(): void {
		if ( get_option( self::DEFAULTED_FLAG ) ) {
			return;
		}
		$this->set_auto_update( true );
		update_option( self::DEFAULTED_FLAG, 1 );
	}

	/**
	 * Make sure the hourly release check is scheduled.
	 *
	 * @return void
	 */
	public function schedule_hourly_check(): void {
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Hourly: ask GitHub for the latest release; when it is newer and auto-updates are on,
	 * refresh WordPress's update data and run the core auto-updater now instead of waiting up to 12 hours.
	 *
	 * @return bool True when an auto-update run was started.
	 */
	public function run_hourly_check(): bool {
		if ( ! $this->is_auto_update_enabled() ) {
			return false;
		}

		$release = $this->fetch_latest_release( true );
		if ( null === $release || empty( $release['version'] ) || ! version_compare( (string) $release['version'], WPST_VERSION, '>' ) ) {
			return false;
		}
		if ( '' !== $this->auto_update_block_reason( (string) $release['version'], $release ) ) {
			return false;
		}

		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'update_plugins' );
		}
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}

		return $this->run_self_update();
	}

	/**
	 * Update only this plugin through core's automatic updater (same checks, lock, fatal-error
	 * rollback). wp_maybe_auto_update() would also run every other pending automatic update
	 * (core, other plugins, themes) once an hour.
	 *
	 * @return bool True when an update attempt was made.
	 */
	public function run_self_update(): bool {
		if ( ! class_exists( 'WP_Automatic_Updater' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/class-wp-upgrader.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/admin.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! class_exists( 'WP_Automatic_Updater' ) ) {
			return false;
		}
		$plugins = function_exists( 'get_site_transient' ) ? get_site_transient( 'update_plugins' ) : null;
		$item    = is_object( $plugins ) && isset( $plugins->response[ WPST_PLUGIN_BASENAME ] ) ? $plugins->response[ WPST_PLUGIN_BASENAME ] : null;
		if ( ! is_object( $item ) ) {
			return false;
		}
		$updater = new WP_Automatic_Updater();
		if ( $updater->is_disabled() || ! $updater->should_update( 'plugin', $item, defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' ) ) {
			return false;
		}
		$locking = class_exists( 'WP_Upgrader' ) && method_exists( 'WP_Upgrader', 'create_lock' );
		if ( $locking && ! WP_Upgrader::create_lock( 'auto_updater' ) ) {
			return false; // Core's own automatic update run is busy.
		}
		try {
			$result = $updater->update( 'plugin', $item );
		} finally {
			if ( $locking ) {
				WP_Upgrader::release_lock( 'auto_updater' );
			}
		}
		$this->record_automatic_results(
			array(
				'plugin' => array(
					(object) array(
						'item'     => $item,
						'result'   => $result,
						'messages' => array(),
					),
				),
			)
		);
		return true;
	}

	/**
	 * Read the stored update state with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return array_merge(
			array(
				'in_progress'     => false,
				'attempt_at'      => 0,
				'attempt_version' => '',
				'failures'        => 0,
				'failed_at'       => 0,
				'failed_version'  => '',
				'last_error'      => '',
				'success_at'      => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Save the update state.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state );
	}

	/**
	 * Per request: notice that an update finished (this code is the new version) or was cut off.
	 *
	 * @return void
	 */
	public function reconcile_state(): void {
		$state = $this->get_state();
		if ( ! empty( $state['in_progress'] ) && '' !== $state['attempt_version'] && version_compare( WPST_VERSION, (string) $state['attempt_version'], '>=' ) ) {
			$this->save_state( array_merge( $state, array( 'in_progress' => false, 'failures' => 0, 'last_error' => '', 'success_at' => time() ) ) );
			return;
		}
		if ( ! empty( $state['in_progress'] ) && time() - (int) $state['attempt_at'] > self::STALE_ATTEMPT ) {
			$this->record_failure( (string) $state['attempt_version'], __( '更新过程中途中断（PHP 进程被终止或超时），WordPress 可能已还原旧版本。', 'wp-super-toolkit' ) );
			return;
		}
		if ( (int) $state['failures'] > 0 && '' !== $state['failed_version'] && version_compare( WPST_VERSION, (string) $state['failed_version'], '>=' ) ) {
			// Updated some other way (manually, by the host): the failure no longer applies.
			$this->save_state( array_merge( $state, array( 'failures' => 0, 'last_error' => '' ) ) );
		}
	}

	/**
	 * Why an automatic update to $version may not run right now ('' when it may).
	 *
	 * @param string                    $version Target version.
	 * @param array<string, mixed>|null $release Release data (for its publish time), fetched from cache when null.
	 * @return string
	 */
	public function auto_update_block_reason( string $version, ?array $release = null ): string {
		$now   = time();
		$state = $this->get_state();

		if ( ! empty( $state['in_progress'] ) && $now - (int) $state['attempt_at'] <= self::STALE_ATTEMPT ) {
			return 'in_progress';
		}
		if ( (int) $state['failures'] > 0 && $now < $this->next_retry_at( $state ) ) {
			return 'backoff';
		}
		if ( (int) $state['attempt_at'] > 0 && $now - (int) $state['attempt_at'] < self::MIN_ATTEMPT_GAP ) {
			return 'too_soon';
		}

		$release = $release ?? $this->fetch_latest_release( false );
		if ( is_array( $release ) && (string) ( $release['version'] ?? '' ) === $version && ! empty( $release['published_at'] ) ) {
			$published = strtotime( (string) $release['published_at'] );
			if ( false !== $published && $now - $published < self::SETTLE_SECONDS ) {
				return 'settling';
			}
		}
		return '';
	}

	/**
	 * When the next automatic attempt is allowed after the recorded failures.
	 *
	 * @param array<string, mixed> $state Update state.
	 * @return int Unix time.
	 */
	public function next_retry_at( array $state ): int {
		$n = (int) $state['failures'];
		if ( $n <= 0 ) {
			return 0;
		}
		$steps = self::FAILURE_BACKOFF;
		return (int) $state['failed_at'] + $steps[ min( $n, count( $steps ) ) - 1 ];
	}

	/**
	 * Core `auto_update_plugin` filter: hold back this plugin's automatic update during back-off,
	 * right after another attempt, or while the newest release is only minutes old.
	 * Manual updates from the Plugins screen are never blocked.
	 *
	 * @param mixed  $update Whether to update.
	 * @param object $item   Update offer.
	 * @return mixed
	 */
	public function filter_auto_update( $update, $item ) {
		if ( true !== $update || ! is_object( $item ) || ( $item->plugin ?? '' ) !== WPST_PLUGIN_BASENAME ) {
			return $update;
		}
		return '' === $this->auto_update_block_reason( (string) ( $item->new_version ?? '' ) ) ? $update : false;
	}

	/**
	 * Remember that an install of this plugin is starting (cleared on the result or on the next load).
	 *
	 * @param mixed                $return     Pass-through.
	 * @param array<string, mixed> $hook_extra Upgrade context.
	 * @return mixed
	 */
	public function mark_attempt_started( $return, $hook_extra = array() ) {
		if ( ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== WPST_PLUGIN_BASENAME ) {
			return $return;
		}
		$target = '';
		$plugins = function_exists( 'get_site_transient' ) ? get_site_transient( 'update_plugins' ) : null;
		if ( is_object( $plugins ) && isset( $plugins->response[ WPST_PLUGIN_BASENAME ]->new_version ) ) {
			$target = (string) $plugins->response[ WPST_PLUGIN_BASENAME ]->new_version;
		}
		$this->save_state( array_merge( $this->get_state(), array( 'in_progress' => true, 'attempt_at' => time(), 'attempt_version' => $target ) ) );
		return $return;
	}

	/**
	 * Record a failed install of this plugin (manual or automatic).
	 *
	 * @param mixed                $result     Install result (array or WP_Error).
	 * @param array<string, mixed> $hook_extra Upgrade context.
	 * @return mixed
	 */
	public function record_install_result( $result, $hook_extra = array() ) {
		if ( ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== WPST_PLUGIN_BASENAME ) {
			return $result;
		}
		$state = $this->get_state();
		if ( is_wp_error( $result ) ) {
			$this->record_failure( (string) $state['attempt_version'], self::error_text( $result ) );
		} elseif ( ! empty( $state['in_progress'] ) ) {
			// Files are in place. Core may still roll back after its fatal-error check; that is
			// reported through `automatic_updates_complete`, and the next load reconciles the version.
			$this->save_state( array_merge( $state, array( 'in_progress' => false ) ) );
		}
		return $result;
	}

	/**
	 * After core's automatic update run: record this plugin's outcome, including core's
	 * fatal-error rollback, which happens after the files were installed.
	 *
	 * @param array<string, mixed> $results Results by type.
	 * @return void
	 */
	public function record_automatic_results( $results ): void {
		foreach ( (array) ( $results['plugin'] ?? array() ) as $row ) {
			$item = is_object( $row ) ? ( $row->item ?? null ) : null;
			if ( ! is_object( $item ) || ( $item->plugin ?? '' ) !== WPST_PLUGIN_BASENAME ) {
				continue;
			}
			$version = (string) ( $item->new_version ?? '' );
			if ( true === $row->result || ( is_array( $row->result ) && ! empty( $row->result ) ) ) {
				$state = $this->get_state();
				$this->save_state( array_merge( $state, array( 'in_progress' => false, 'failures' => 0, 'last_error' => '', 'success_at' => time() ) ) );
				continue;
			}
			$message = is_wp_error( $row->result ) ? self::error_text( $row->result ) : '';
			if ( '' === $message && ! empty( $row->messages ) ) {
				$message = implode( ' ', array_slice( array_map( 'strval', (array) $row->messages ), -3 ) );
			}
			$this->record_failure( $version, '' !== $message ? $message : __( '未知错误', 'wp-super-toolkit' ) );
		}
	}

	/**
	 * Store a failure, start the back-off and write it to the PHP error log.
	 *
	 * @param string $version Target version.
	 * @param string $message Error text.
	 * @return void
	 */
	public function record_failure( string $version, string $message ): void {
		$state = $this->get_state();
		// Core can report one attempt twice (install result, then the auto-update summary): count it once.
		$again = (int) $state['attempt_at'] > 0 && (int) ( $state['counted_attempt'] ?? 0 ) === (int) $state['attempt_at'];
		if ( (int) $state['attempt_at'] <= 0 ) {
			$state['attempt_at'] = time();
		}
		$state['counted_attempt'] = (int) $state['attempt_at'];

		$state['in_progress']    = false;
		$state['failed_at']      = time();
		$state['failed_version'] = '' !== $version ? $version : (string) $state['failed_version'];
		$state['last_error']     = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $message ) : wp_strip_all_tags( $message );
		if ( ! $again ) {
			$state['failures'] = (int) $state['failures'] + 1;
		}
		$this->save_state( $state );

		if ( ! $again ) {
			error_log( sprintf( '[WP Super Toolkit] Update %s -> %s failed (%d in a row): %s', WPST_VERSION, '' !== $version ? $version : '?', (int) $state['failures'], $state['last_error'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/**
	 * Flatten a WP_Error into one line.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private static function error_text( $error ): string {
		$parts = array();
		if ( method_exists( $error, 'get_error_codes' ) ) {
			foreach ( $error->get_error_codes() as $code ) {
				foreach ( $error->get_error_messages( $code ) as $msg ) {
					$parts[] = $msg . ' [' . $code . ']';
				}
			}
		}
		if ( empty( $parts ) ) {
			$parts[] = $error->get_error_message() . ' [' . $error->get_error_code() . ']';
		}
		return implode( '; ', $parts );
	}

	/**
	 * Admin notice on the Plugins, Updates and plugin pages while an update failure is on record.
	 *
	 * @return void
	 */
	public function render_failure_notice(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$pagenow = (string) ( $GLOBALS['pagenow'] ?? '' );
		$page    = sanitize_key( (string) ( $_GET['page'] ?? '' ) );
		if ( ! in_array( $pagenow, array( 'plugins.php', 'update-core.php' ), true ) && ! str_starts_with( $page, 'wp-super-toolkit' ) ) {
			return;
		}
		echo $this->get_failure_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
	}

	/**
	 * Notice markup for the last failed update ('' when none is on record).
	 *
	 * @return string
	 */
	public function get_failure_notice_html(): string {
		$state = $this->get_state();
		if ( (int) $state['failures'] <= 0 ) {
			return '';
		}
		$fmt  = static fn( int $t ): string => function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', $t ) : gmdate( 'Y-m-d H:i', $t ) . ' UTC';
		$text = sprintf(
			/* translators: 1: version, 2: time, 3: count, 4: error, 5: next try */
			__( '自动更新到 %1$s 失败（%2$s，连续 %3$d 次）：%4$s。当前仍在运行 %6$s；下次自动尝试不早于 %5$s，也可以在「插件」页手动更新。', 'wp-super-toolkit' ),
			'' !== $state['failed_version'] ? (string) $state['failed_version'] : '?',
			$fmt( (int) $state['failed_at'] ),
			(int) $state['failures'],
			'' !== $state['last_error'] ? (string) $state['last_error'] : __( '未知错误', 'wp-super-toolkit' ),
			$fmt( $this->next_retry_at( $state ) ),
			WPST_VERSION
		);
		return '<div class="notice notice-warning"><p><strong>WP Super Toolkit：</strong>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Resolve active repository and optional read-only GitHub token.
	 *
	 * @return array{repo: string, token: string, token_from_const: bool}
	 */
	public function get_config(): array {
		$general = get_option( 'wpst_general_settings', array() );
		if ( ! is_array( $general ) ) {
			$general = array();
		}

		$repo = defined( 'WPST_GITHUB_REPO' ) && is_string( WPST_GITHUB_REPO ) && '' !== trim( WPST_GITHUB_REPO )
			? trim( WPST_GITHUB_REPO )
			: trim( (string) ( $general['github_repo'] ?? $this->default_repo ) );

		if ( '' === $repo || ! preg_match( '#^[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+$#', $repo ) ) {
			$repo = $this->default_repo;
		}

		$token_const = defined( 'WPST_GITHUB_TOKEN' ) && is_string( WPST_GITHUB_TOKEN ) && '' !== trim( WPST_GITHUB_TOKEN );
		$token       = $token_const
			? trim( WPST_GITHUB_TOKEN )
			: trim( (string) ( $general['github_token'] ?? '' ) );

		return array(
			'repo'             => $repo,
			'token'            => $token,
			'token_from_const' => $token_const,
		);
	}

	/**
	 * Fetch latest release metadata from GitHub Releases API (with 1-hour transient cache).
	 *
	 * @param bool $force_refresh Bypass transient cache when true.
	 * @return array<string, mixed>|null
	 */
	public function fetch_latest_release( bool $force_refresh = false ): ?array {
		if ( ! $force_refresh && function_exists( 'get_site_transient' ) ) {
			$cached = get_site_transient( self::TRANSIENT_KEY );
			if ( is_array( $cached ) ) {
				return ! empty( $cached['_error'] ) ? null : $cached;
			}
		}

		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}

		$cfg     = $this->get_config();
		$api_url = 'https://api.github.com/repos/' . $cfg['repo'] . '/releases/latest';
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'WP-Super-Toolkit-Updater/' . WPST_VERSION,
		);
		if ( '' !== $cfg['token'] ) {
			$headers['Authorization'] = 'Bearer ' . $cfg['token'];
		}

		$response = wp_remote_get(
			$api_url,
			array(
				'timeout' => 12,
				'headers' => $headers,
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( is_wp_error( $response ) || 200 !== $code ) {
			if ( function_exists( 'set_site_transient' ) ) {
				set_site_transient( self::TRANSIENT_KEY, array( '_error' => $code ), 15 * 60 );
			}
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			return null;
		}

		$tag     = (string) $data['tag_name'];
		$version = ltrim( $tag, 'vV' );

		$browser_zip = '';
		$api_zip     = '';
		$zip_digest  = '';
		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( ! is_array( $asset ) || empty( $asset['name'] ) ) {
					continue;
				}
				$name = strtolower( (string) $asset['name'] );
				if ( 'wp-super-toolkit.zip' === $name || ( '' === $browser_zip && str_ends_with( $name, '.zip' ) ) ) {
					$browser_zip = (string) ( $asset['browser_download_url'] ?? '' );
					$api_zip     = (string) ( $asset['url'] ?? '' );
					$zip_digest  = (string) ( $asset['digest'] ?? '' );
					if ( 'wp-super-toolkit.zip' === $name ) {
						break;
					}
				}
			}
		}

		$release = array(
			'repo'                 => $cfg['repo'],
			'tag_name'             => $tag,
			'version'              => $version,
			'name'                 => (string) ( $data['name'] ?? ( 'WP Super Toolkit ' . $tag ) ),
			'body'                 => (string) ( $data['body'] ?? '' ),
			'published_at'         => (string) ( $data['published_at'] ?? '' ),
			'html_url'             => (string) ( $data['html_url'] ?? ( 'https://github.com/' . $cfg['repo'] . '/releases' ) ),
			'browser_download_url' => $browser_zip,
			'asset_api_url'        => $api_zip,
			'asset_digest'         => $zip_digest,
			'zipball_url'          => (string) ( $data['zipball_url'] ?? '' ),
		);

		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::TRANSIENT_KEY, $release, self::CACHE_TTL );
		}

		return $release;
	}

	/**
	 * Build standard WordPress plugin update object for `$transient->response` or `$transient->no_update`.
	 *
	 * @param array<string, mixed> $release Normalized release info.
	 * @return object
	 */
	public function build_update_object( array $release ): object {
		$cfg = $this->get_config();

		if ( '' !== $cfg['token'] && ! empty( $release['asset_api_url'] ) ) {
			$package = (string) $release['asset_api_url'];
		} elseif ( ! empty( $release['browser_download_url'] ) ) {
			$package = (string) $release['browser_download_url'];
		} else {
			$package = (string) ( $release['zipball_url'] ?? '' );
		}

		return (object) array(
			'id'           => 'github.com/' . $cfg['repo'],
			'slug'         => $this->slug,
			'plugin'       => WPST_PLUGIN_BASENAME,
			'new_version'  => (string) $release['version'],
			'url'          => (string) $release['html_url'],
			'package'      => $package,
			'tested'       => '7.1',
			'requires_php' => '8.0',
		);
	}

	/**
	 * Inject GitHub release info into WordPress `update_plugins` transient.
	 *
	 * @param mixed $transient Update transient object.
	 * @return mixed
	 */
	public function check_for_updates( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$force   = ! empty( $_GET['force-check'] );
		$release = $this->fetch_latest_release( $force );
		if ( null === $release || empty( $release['version'] ) ) {
			return $transient;
		}

		$item = $this->build_update_object( $release );

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		if ( version_compare( (string) $release['version'], WPST_VERSION, '>' ) ) {
			$transient->response[ WPST_PLUGIN_BASENAME ] = $item;
			unset( $transient->no_update[ WPST_PLUGIN_BASENAME ] );
		} else {
			$transient->no_update[ WPST_PLUGIN_BASENAME ] = $item;
			unset( $transient->response[ WPST_PLUGIN_BASENAME ] );
		}

		return $transient;
	}

	/**
	 * Render native WordPress "View version details" modal popup with GitHub Release changelog.
	 *
	 * @param mixed  $result Default result.
	 * @param string $action Plugins API action.
	 * @param object $args   Query args.
	 * @return mixed
	 */
	public function plugin_info_modal( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== $this->slug ) {
			return $result;
		}

		$release = $this->fetch_latest_release( false );
		if ( null === $release ) {
			return $result;
		}

		$update_obj = $this->build_update_object( $release );
		$changelog  = '' !== trim( (string) $release['body'] )
			? nl2br( esc_html( (string) $release['body'] ) )
			: esc_html__( '请查看 GitHub Release 页面了解详细更新日志。', 'wp-super-toolkit' );

		return (object) array(
			'name'          => 'WP Super Toolkit (WordPress 超级多合一工具箱)',
			'slug'          => $this->slug,
			'version'       => (string) $release['version'],
			'author'        => '<a href="https://github.com/' . esc_attr( (string) $release['repo'] ) . '" target="_blank">WP Super Toolkit</a>',
			'homepage'      => 'https://github.com/' . (string) $release['repo'],
			'requires'      => '6.0',
			'tested'        => '7.1',
			'requires_php'  => '8.0',
			'last_updated'  => (string) $release['published_at'],
			'download_link' => (string) $update_obj->package,
			'sections'      => array(
				'description' => '<p>' . esc_html__( '一站式集成 Code Snippets、Redirection（原数据表与 REST API 完全兼容）、最后修改时间、自动提取首图特色图、本机自适应 WebP/AVIF 压缩以及全套静态页面缓存加速。', 'wp-super-toolkit' ) . '</p>',
				'changelog'   => '<h4>' . esc_html( (string) $release['name'] ) . '</h4><p>' . $changelog . '</p>',
			),
		);
	}

	/**
	 * Download private GitHub Release assets cleanly by resolving GitHub's 302 pre-signed S3 Location
	 * before calling `download_url()`, avoiding S3's `400 Only one auth mechanism allowed` error.
	 *
	 * @param bool|string|WP_Error $reply    Current short-circuit value.
	 * @param string               $package  Package URL.
	 * @param mixed                $upgrader WP_Upgrader instance.
	 * @return bool|string|WP_Error
	 */
	public function download_private_asset( $reply, string $package, $upgrader ) {
		if ( false !== $reply || '' === $package ) {
			return $reply;
		}

		$cfg    = $this->get_config();
		$digest = $this->expected_digest( $package );
		if ( '' === $cfg['token'] ) {
			if ( '' === $digest || ! function_exists( 'download_url' ) ) {
				return $reply;
			}
			// Public release asset with a published SHA-256: download it here so it can be checked.
			return self::verify_download( download_url( $package, 300 ), $digest );
		}

		if ( ! str_starts_with( $package, 'https://api.github.com/repos/' ) ) {
			return $reply;
		}
		if ( ! str_contains( $package, '/releases/assets/' ) && ! str_contains( $package, '/zipball/' ) ) {
			return $reply;
		}

		$resp = wp_remote_get(
			$package,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Accept'        => 'application/octet-stream',
					'Authorization' => 'Bearer ' . $cfg['token'],
					'User-Agent'    => 'WP-Super-Toolkit-Updater/' . WPST_VERSION,
				),
			)
		);

		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		$location = (string) wp_remote_retrieve_header( $resp, 'location' );
		if ( '' !== $location && function_exists( 'download_url' ) ) {
			return self::verify_download( download_url( $location, 300 ), $digest );
		}

		return new WP_Error(
			'wpst_gh_download_failed',
			sprintf( __( '无法从 GitHub 私有仓库获取安装包下载地址（HTTP %d），请检查 GitHub Token 权限。', 'wp-super-toolkit' ), (int) wp_remote_retrieve_response_code( $resp ) )
		);
	}

	/**
	 * SHA-256 GitHub published for the release asset behind $package ('' when unknown).
	 *
	 * @param string $package Package URL.
	 * @return string
	 */
	private function expected_digest( string $package ): string {
		$release = $this->fetch_latest_release( false );
		if ( ! is_array( $release ) || empty( $release['asset_digest'] ) ) {
			return '';
		}
		if ( $package !== (string) ( $release['browser_download_url'] ?? '' ) && $package !== (string) ( $release['asset_api_url'] ?? '' ) ) {
			return '';
		}
		$digest = strtolower( (string) $release['asset_digest'] );
		return 1 === preg_match( '/^sha256:[0-9a-f]{64}$/', $digest ) ? substr( $digest, 7 ) : '';
	}

	/**
	 * Reject a downloaded package whose SHA-256 does not match (corrupted or tampered download).
	 *
	 * @param string|WP_Error $file   Downloaded temp file.
	 * @param string          $sha256 Expected hash ('' skips the check).
	 * @return string|WP_Error
	 */
	public static function verify_download( $file, string $sha256 ) {
		if ( ! is_string( $file ) || '' === $sha256 ) {
			return $file;
		}
		$actual = (string) @hash_file( 'sha256', $file );
		if ( ! hash_equals( $sha256, $actual ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'wpst_gh_checksum', __( '下载的安装包校验失败（SHA-256 与 GitHub 发布的不一致），已取消本次更新。', 'wp-super-toolkit' ) );
		}
		return $file;
	}

	/**
	 * Normalize extracted plugin directory name to `wp-super-toolkit/` (handles fallback GitHub zipballs).
	 *
	 * @param string               $source        Extracted folder path.
	 * @param string               $remote_source Parent temp folder path.
	 * @param mixed                $upgrader      Upgrader instance.
	 * @param array<string, mixed> $hook_extra    Extra hook args.
	 * @return string|WP_Error
	 */
	public function normalize_source_dir( string $source, string $remote_source, $upgrader, array $hook_extra = array() ) {
		if ( ( $hook_extra['plugin'] ?? '' ) !== WPST_PLUGIN_BASENAME ) {
			return $source;
		}

		$current_dir = basename( rtrim( $source, '/\\' ) );
		if ( $current_dir === $this->slug ) {
			return $source;
		}

		$corrected = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( is_dir( $source ) && @rename( $source, $corrected ) ) {
			return $corrected;
		}

		return $source;
	}

	/**
	 * Clear release cache transient after plugin upgrade completes.
	 *
	 * @param mixed                $upgrader Upgrader instance.
	 * @param array<string, mixed> $options  Upgrade options.
	 * @return void
	 */
	public function purge_cache_after_upgrade( $upgrader, array $options ): void {
		if ( ( $options['action'] ?? '' ) === 'update' && ( $options['type'] ?? '' ) === 'plugin' ) {
			$this->clear_cache();
		}
	}

	/**
	 * Purge cached GitHub release metadata and WordPress `update_plugins` transient.
	 *
	 * @return void
	 */
	public function clear_cache(): void {
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( self::TRANSIENT_KEY );
		}
	}

	/**
	 * Add "设置" and "检查更新" quick links on the WordPress Plugins screen.
	 *
	 * @param array<int, string> $links Existing action links.
	 * @return array<int, string>
	 */
	public function add_plugin_action_links( array $links ): array {
		$settings_url = admin_url( 'admin.php?page=wp-super-toolkit' );
		$check_url    = wp_nonce_url( admin_url( 'plugins.php?wpst_check_update=1' ), 'wpst_check_update' );

		array_unshift(
			$links,
			'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( '设置', 'wp-super-toolkit' ) . '</a>',
			'<a href="' . esc_url( $check_url ) . '">' . esc_html__( '检查更新', 'wp-super-toolkit' ) . '</a>'
		);

		return $links;
	}

	/**
	 * Handle manual "检查更新" click from the Plugins list page.
	 *
	 * @return void
	 */
	public function handle_manual_check_query(): void {
		if ( empty( $_GET['wpst_check_update'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wpst_check_update' ) ) {
			return;
		}

		$this->clear_cache();
		$this->fetch_latest_release( true );
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'update_plugins' );
		}
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( admin_url( 'plugins.php?wpst_checked=1' ) );
			exit;
		}
	}
}
