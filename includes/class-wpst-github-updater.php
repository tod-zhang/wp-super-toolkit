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
	 * Fetch latest release metadata from GitHub Releases API (with 6-hour transient cache).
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
		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( ! is_array( $asset ) || empty( $asset['name'] ) ) {
					continue;
				}
				$name = strtolower( (string) $asset['name'] );
				if ( 'wp-super-toolkit.zip' === $name || ( '' === $browser_zip && str_ends_with( $name, '.zip' ) ) ) {
					$browser_zip = (string) ( $asset['browser_download_url'] ?? '' );
					$api_zip     = (string) ( $asset['url'] ?? '' );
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
			'zipball_url'          => (string) ( $data['zipball_url'] ?? '' ),
		);

		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::TRANSIENT_KEY, $release, 6 * 3600 );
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
				'description' => '<p>' . esc_html__( '一站式集成 Code Snippets、Redirection、Rank Math SEO（原数据表与 REST API 完全兼容）、最后修改时间、自动提取首图特色图、本机自适应 WebP/AVIF 压缩以及全套静态页面缓存加速。', 'wp-super-toolkit' ) . '</p>',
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

		$cfg = $this->get_config();
		if ( '' === $cfg['token'] ) {
			return $reply;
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
			return download_url( $location, 300 );
		}

		return new WP_Error(
			'wpst_gh_download_failed',
			sprintf( __( '无法从 GitHub 私有仓库获取安装包下载地址（HTTP %d），请检查 GitHub Token 权限。', 'wp-super-toolkit' ), (int) wp_remote_retrieve_response_code( $resp ) )
		);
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
