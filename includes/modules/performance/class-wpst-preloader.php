<?php
/**
 * Sitemap Cache Preloader, Hover Link Prefetcher, and DNS Prefetch/Preconnect/Font Preload.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Preloader {

	/**
	 * Page cache controller.
	 *
	 * @var WPST_Page_Cache
	 */
	private WPST_Page_Cache $page_cache;

	/**
	 * Constructor.
	 *
	 * @param WPST_Page_Cache $page_cache Page cache instance.
	 */
	public function __construct( WPST_Page_Cache $page_cache ) {
		$this->page_cache = $page_cache;
	}

	/**
	 * Register cron hook for batch sitemap preloading.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wpst_cache_preload_batch', array( $this, 'run_preload_batch' ) );
		add_action( 'wpst_cache_purged_urls', array( $this, 'queue_urls' ) );
		add_action( 'wpst_cache_purged_all', array( $this, 'on_purge_all' ) );
		add_action( 'wpst_cache_rewarm_sitemap', array( $this, 'start_sitemap_preload' ) );
	}

	/**
	 * Re-warm purged URLs in the background (e.g. post + archives after publishing).
	 *
	 * @param array<int, string> $urls URLs to warm.
	 * @return int Queue length after merge.
	 */
	public function queue_urls( $urls ): int {
		$settings = $this->page_cache->get_settings();
		if ( empty( $settings['page_cache'] ) || ! is_array( $urls ) || empty( $urls ) ) {
			return 0;
		}

		$status = get_option( 'wpst_preloader_status', array() );
		$status = is_array( $status ) ? $status : array();
		$queue  = is_array( $status['queue'] ?? null ) ? $status['queue'] : array();
		$queue  = array_values( array_unique( array_merge( $queue, array_map( 'strval', $urls ) ) ) );

		$status['queue'] = $queue;
		$status['total'] = max( (int) ( $status['total'] ?? 0 ), count( $queue ) );
		update_option( 'wpst_preloader_status', $status, false );

		$this->schedule_batch( 5 );
		return count( $queue );
	}

	/**
	 * After a full purge, re-run the sitemap preload if the site has used preloading before.
	 *
	 * @return void
	 */
	public function on_purge_all(): void {
		$settings = $this->page_cache->get_settings();
		$status   = get_option( 'wpst_preloader_status', array() );
		if ( empty( $settings['page_cache'] ) || ! is_array( $status ) || empty( $status['started_at'] ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'wpst_cache_rewarm_sitemap' ) ) {
			// Small delay so several consecutive purges (e.g. saving settings twice) collapse into one run.
			wp_schedule_single_event( time() + 60, 'wpst_cache_rewarm_sitemap' );
		}
	}

	/**
	 * Purge every cached page, then start the sitemap preload right away.
	 *
	 * Works on a site that has never preloaded before. The delayed re-warm that a full purge
	 * normally schedules is cancelled so the sitemap is not queued twice.
	 *
	 * @return array{deleted: int, queued: int, sitemap: string}
	 */
	public function purge_and_preload(): array {
		$deleted = $this->page_cache->purge_all( true );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'wpst_cache_rewarm_sitemap' );
		}
		$res = $this->start_sitemap_preload();
		return array(
			'deleted' => $deleted,
			'queued'  => (int) $res['queued'],
			'sitemap' => (string) $res['sitemap'],
		);
	}

	/**
	 * Schedule the next preload batch unless one is already pending.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule_batch( int $delay ): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( 'wpst_cache_preload_batch' ) ) {
			return;
		}
		wp_schedule_single_event( time() + $delay, 'wpst_cache_preload_batch' );
	}

	/**
	 * Build `<head>` DNS prefetch, preconnect, and font preload link tags.
	 *
	 * @return string
	 */
	public function build_head_resource_hints(): string {
		$settings = $this->page_cache->get_settings();
		$lines    = array();

		$split = static function ( string $raw ): array {
			return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) ?: array() ) ) );
		};

		foreach ( $split( (string) ( $settings['dns_prefetch'] ?? '' ) ) as $host ) {
			$url     = str_starts_with( $host, '//' ) || preg_match( '#^https?://#i', $host ) ? $host : '//' . $host;
			$lines[] = '<link rel="dns-prefetch" href="' . esc_url( $url ) . '">';
		}

		foreach ( $split( (string) ( $settings['preconnect'] ?? '' ) ) as $origin ) {
			$url     = preg_match( '#^https?://#i', $origin ) ? $origin : 'https://' . ltrim( $origin, '/' );
			$lines[] = '<link rel="preconnect" href="' . esc_url( $url ) . '" crossorigin>';
		}

		foreach ( $split( (string) ( $settings['preload_fonts'] ?? '' ) ) as $font_url ) {
			$ext     = strtolower( (string) pathinfo( (string) parse_url( $font_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$mime    = 'woff2' === $ext ? 'font/woff2' : ( 'woff' === $ext ? 'font/woff' : 'font/ttf' );
			$lines[] = '<link rel="preload" as="font" type="' . esc_attr( $mime ) . '" href="' . esc_url( $font_url ) . '" crossorigin>';
		}

		return implode( "\n", $lines );
	}

	/**
	 * Build lightweight (<1KB) instant hover/touch link prefetcher script.
	 *
	 * @return string
	 */
	public function build_hover_prefetch_script(): string {
		$settings = $this->page_cache->get_settings();
		if ( empty( $settings['preload_hover_links'] ) ) {
			return '';
		}

		return '<script data-wpst-no-delay="1">(function(){var done={},t;function pref(a){if(!a||!a.href||done[a.href])return;if(a.origin!==location.origin||a.pathname===location.pathname||a.href.indexOf("/wp-admin")!==-1||a.href.indexOf("#")!==-1)return;done[a.href]=1;var l=document.createElement("link");l.rel="prefetch";l.href=a.href;document.head.appendChild(l);}document.addEventListener("mouseover",function(e){var a=e.target.closest&&e.target.closest("a");if(!a)return;t=setTimeout(function(){pref(a);},65);},{passive:true});document.addEventListener("mouseout",function(){clearTimeout(t);},{passive:true});document.addEventListener("touchstart",function(e){var a=e.target.closest&&e.target.closest("a");if(a)pref(a);},{passive:true});})();</script>';
	}

	/**
	 * Discover URLs from WordPress core or SEO plugin XML sitemaps and queue preload batch.
	 *
	 * @param int $max_urls Max URLs to enqueue.
	 * @return array{queued: int, sitemap: string}
	 */
	public function start_sitemap_preload( int $max_urls = 150 ): array {
		$candidates = array(
			home_url( '/sitemap_index.xml' ),
			home_url( '/wp-sitemap.xml' ),
			home_url( '/sitemap.xml' ),
		);

		$urls    = array( home_url( '/' ) );
		$matched = '';

		foreach ( $candidates as $sm_url ) {
			$found = $this->parse_sitemap_urls( $sm_url, $max_urls );
			if ( ! empty( $found ) ) {
				$matched = $sm_url;
				$urls    = array_values( array_unique( array_merge( $urls, $found ) ) );
				break;
			}
		}

		$urls = array_slice( $urls, 0, $max_urls );
		update_option(
			'wpst_preloader_status',
			array(
				'queue'      => $urls,
				'total'      => count( $urls ),
				'done'       => 0,
				'sitemap'    => $matched,
				'started_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);

		$this->schedule_batch( 2 );

		return array(
			'queued'  => count( $urls ),
			'sitemap' => $matched,
		);
	}

	/**
	 * Warm up a batch of URLs from the preload queue.
	 *
	 * Requests run in parallel (WordPress Requests library) and, when separate mobile cache is
	 * enabled, each URL is also fetched with a mobile user agent.
	 *
	 * @param int $batch_size URLs per cron batch.
	 * @return array{warmed: int, remaining: int}
	 */
	public function run_preload_batch( int $batch_size = 20 ): array {
		$status = get_option( 'wpst_preloader_status', array() );
		$queue  = is_array( $status['queue'] ?? null ) ? $status['queue'] : array();
		if ( empty( $queue ) ) {
			return array(
				'warmed'    => 0,
				'remaining' => 0,
			);
		}

		$batch    = array_splice( $queue, 0, max( 1, $batch_size ) );
		$settings = $this->page_cache->get_settings();
		$agents   = array( 'desktop' => 'Mozilla/5.0 (compatible; WP-Super-Toolkit-Preloader/' . WPST_VERSION . ')' );
		if ( ! empty( $settings['mobile_cache'] ) ) {
			$agents['mobile'] = 'Mozilla/5.0 (iPhone; Mobile; compatible; WP-Super-Toolkit-Preloader/' . WPST_VERSION . ')';
		}

		$requests = array();
		foreach ( $batch as $url ) {
			foreach ( $agents as $agent ) {
				$requests[] = array(
					'url'     => (string) $url,
					'headers' => array(
						'User-Agent'      => $agent,
						'Accept-Encoding' => 'gzip',
					),
				);
			}
		}

		$this->fetch_parallel( $requests );
		$warmed = count( $batch );

		// Re-read in case new URLs were queued while this batch was running.
		$latest          = get_option( 'wpst_preloader_status', array() );
		$latest          = is_array( $latest ) ? $latest : array();
		$latest_queue    = is_array( $latest['queue'] ?? null ) ? $latest['queue'] : array();
		$queue           = array_values( array_unique( array_merge( $queue, array_diff( $latest_queue, $batch, $queue ) ) ) );
		$status          = array_merge( $status, $latest );
		$status['queue'] = $queue;
		$status['done']  = (int) ( $status['done'] ?? 0 ) + $warmed;
		update_option( 'wpst_preloader_status', $status, false );

		if ( ! empty( $queue ) ) {
			$this->schedule_batch( 5 );
		}

		return array(
			'warmed'    => $warmed,
			'remaining' => count( $queue ),
		);
	}

	/**
	 * Fire GET requests concurrently, falling back to sequential wp_remote_get().
	 *
	 * @param array<int, array{url: string, headers: array<string, string>}> $requests Requests.
	 * @return void
	 */
	private function fetch_parallel( array $requests ): void {
		// Same filter WordPress core uses for loopback requests (self-signed certs on staging/local).
		$verify  = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'https_local_ssl_verify', false ) : false;
		$options = array(
			'timeout'         => 15,
			'connect_timeout' => 5,
			'verify'          => $verify,
			'verifyname'      => $verify,
		);

		$multi = null;
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			$multi = array( '\WpOrg\Requests\Requests', 'request_multiple' );
		} elseif ( class_exists( '\Requests' ) && method_exists( '\Requests', 'request_multiple' ) ) {
			$multi = array( '\Requests', 'request_multiple' );
		}

		if ( null !== $multi ) {
			$list = array();
			foreach ( $requests as $r ) {
				$list[] = array(
					'url'     => $r['url'],
					'headers' => $r['headers'],
					'type'    => 'GET',
				);
			}
			try {
				call_user_func( $multi, $list, $options );
				return;
			} catch ( \Throwable $e ) {
				// Fall through to sequential requests.
			}
		}

		if ( ! function_exists( 'wp_remote_get' ) ) {
			return;
		}
		foreach ( $requests as $r ) {
			wp_remote_get(
				$r['url'],
				array(
					'timeout'    => 10,
					'blocking'   => true,
					'sslverify'  => $verify,
					'user-agent' => $r['headers']['User-Agent'],
					'headers'    => array( 'Accept-Encoding' => 'gzip' ),
				)
			);
		}
	}

	/**
	 * Parse URLs from an XML sitemap or sitemap index.
	 *
	 * @param string $sitemap_url XML sitemap URL.
	 * @param int    $limit       Max URLs.
	 * @param int    $depth       Recursion guard.
	 * @return array<int, string>
	 */
	private function parse_sitemap_urls( string $sitemap_url, int $limit = 150, int $depth = 0 ): array {
		if ( $depth > 1 || ! function_exists( 'wp_remote_get' ) ) {
			return array();
		}

		$resp = wp_remote_get(
			$sitemap_url,
			array(
				'timeout'   => 10,
				'sslverify' => function_exists( 'apply_filters' ) ? (bool) apply_filters( 'https_local_ssl_verify', false ) : false,
			)
		);
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			return array();
		}

		$body = (string) wp_remote_retrieve_body( $resp );
		if ( '' === $body || stripos( $body, '<loc>' ) === false ) {
			return array();
		}

		$urls = array();
		if ( preg_match_all( '#<loc>\s*(https?://[^<\s]+)\s*</loc>#i', $body, $m ) ) {
			$is_index = stripos( $body, '<sitemapindex' ) !== false;
			foreach ( $m[1] as $loc ) {
				if ( count( $urls ) >= $limit ) {
					break;
				}
				if ( $is_index ) {
					$child = $this->parse_sitemap_urls( $loc, $limit - count( $urls ), $depth + 1 );
					$urls  = array_merge( $urls, $child );
				} else {
					$urls[] = $loc;
				}
			}
		}

		return array_slice( array_values( array_unique( $urls ) ), 0, $limit );
	}
}
