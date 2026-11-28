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

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 2, 'wpst_cache_preload_batch' );
		}

		return array(
			'queued'  => count( $urls ),
			'sitemap' => $matched,
		);
	}

	/**
	 * Warm up a batch of URLs from the preload queue.
	 *
	 * @param int $batch_size URLs per cron batch.
	 * @return array{warmed: int, remaining: int}
	 */
	public function run_preload_batch( int $batch_size = 10 ): array {
		$status = get_option( 'wpst_preloader_status', array() );
		$queue  = is_array( $status['queue'] ?? null ) ? $status['queue'] : array();
		if ( empty( $queue ) ) {
			return array(
				'warmed'    => 0,
				'remaining' => 0,
			);
		}

		$batch     = array_splice( $queue, 0, max( 1, $batch_size ) );
		$warmed    = 0;
		$user_ag   = 'WP-Super-Toolkit-Preloader/' . WPST_VERSION;

		foreach ( $batch as $url ) {
			if ( function_exists( 'wp_remote_get' ) ) {
				wp_remote_get(
					(string) $url,
					array(
						'timeout'    => 6,
						'blocking'   => true,
						'sslverify'  => false,
						'user-agent' => $user_ag,
					)
				);
				++$warmed;
			}
		}

		$status['queue'] = $queue;
		$status['done']  = (int) ( $status['done'] ?? 0 ) + $warmed;
		update_option( 'wpst_preloader_status', $status, false );

		if ( ! empty( $queue ) && function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 15, 'wpst_cache_preload_batch' );
		}

		return array(
			'warmed'    => $warmed,
			'remaining' => count( $queue ),
		);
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
				'timeout'   => 6,
				'sslverify' => false,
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
