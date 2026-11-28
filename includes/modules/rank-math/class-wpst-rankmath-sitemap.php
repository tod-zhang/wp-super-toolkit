<?php
/**
 * Rank Math compatible XML Sitemap (`/sitemap_index.xml`, `/{type}-sitemap.xml`),
 * Virtual `robots.txt`, and IndexNow Instant Indexing.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_RankMath_Sitemap {

	/**
	 * Meta settings manager.
	 *
	 * @var WPST_RankMath_Meta
	 */
	private WPST_RankMath_Meta $meta;

	/**
	 * Constructor.
	 *
	 * @param WPST_RankMath_Meta|null $meta Meta instance.
	 */
	public function __construct( ?WPST_RankMath_Meta $meta = null ) {
		$this->meta = $meta ?? new WPST_RankMath_Meta();
	}

	/**
	 * Register sitemap request interceptor, robots.txt filter, and IndexNow hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$settings = $this->meta->get_settings();

		if ( ! empty( $settings['sitemap_enabled'] ) ) {
			add_filter( 'wp_sitemaps_enabled', '__return_false' );
			add_action( 'init', array( $this, 'handle_sitemap_request' ), 2 );
		}

		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 20, 2 );

		if ( ! empty( $settings['indexnow_enabled'] ) ) {
			add_action( 'init', array( $this, 'handle_indexnow_key_file' ), 2 );
			add_action( 'transition_post_status', array( $this, 'on_post_publish_indexnow' ), 10, 3 );
		}
	}

	/**
	 * Intercept `/sitemap_index.xml` and `/{type}-sitemap.xml` requests cleanly without needing flush_rewrite_rules.
	 *
	 * @return void
	 */
	public function handle_sitemap_request(): void {
		$uri  = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$path = trim( (string) ( parse_url( $uri, PHP_URL_PATH ) ?? '' ), '/' );

		if ( 'sitemap_index.xml' === $path ) {
			header( 'Content-Type: application/xml; charset=UTF-8' );
			echo $this->build_sitemap_index_xml();
			exit;
		}

		if ( preg_match( '/^([a-z0-9_-]+)-sitemap\.xml$/i', $path, $m ) ) {
			$type = sanitize_key( $m[1] );
			header( 'Content-Type: application/xml; charset=UTF-8' );
			if ( in_array( $type, array( 'category', 'post_tag' ), true ) ) {
				echo $this->build_taxonomy_sitemap_xml( $type );
			} else {
				echo $this->build_post_type_sitemap_xml( $type );
			}
			exit;
		}
	}

	/**
	 * Build Rank Math-compatible `sitemap_index.xml`.
	 *
	 * @return string
	 */
	public function build_sitemap_index_xml(): string {
		$types = array( 'post', 'page', 'category' );
		$now   = gmdate( 'c' );

		$xml   = array(
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
		);

		foreach ( $types as $t ) {
			$loc   = home_url( '/' . $t . '-sitemap.xml' );
			$xml[] = "\t<sitemap>";
			$xml[] = "\t\t<loc>" . esc_url( $loc ) . '</loc>';
			$xml[] = "\t\t<lastmod>" . esc_html( $now ) . '</lastmod>';
			$xml[] = "\t</sitemap>";
		}

		$xml[] = '</sitemapindex>';
		return implode( "\n", $xml ) . "\n";
	}

	/**
	 * Build post/page/CPT XML Sitemap excluding `noindex` items and including `<image:image>` tags.
	 *
	 * @param string $post_type Post type slug.
	 * @param int    $limit     Max URLs per sitemap.
	 * @return string
	 */
	public function build_post_type_sitemap_xml( string $post_type = 'post', int $limit = 1000 ): string {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_name, post_content, post_modified, post_modified_gmt
				 FROM {$wpdb->posts}
				 WHERE post_type = %s AND post_status = 'publish'
				 ORDER BY post_modified DESC
				 LIMIT %d",
				$post_type,
				$limit
			),
			ARRAY_A
		);

		$xml = array(
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">',
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$pid    = (int) $row['ID'];
				$robots = $this->meta->normalize_robots( get_post_meta( $pid, 'rank_math_robots', true ) );
				if ( in_array( 'noindex', $robots, true ) ) {
					continue;
				}

				$post_obj = get_post( $pid ) ?: (object) $row;
				$loc      = get_permalink( $post_obj );
				$mod_ts   = strtotime( (string) ( $row['post_modified_gmt'] ?: $row['post_modified'] ) );

				$xml[] = "\t<url>";
				$xml[] = "\t\t<loc>" . esc_url( $loc ) . '</loc>';
				if ( $mod_ts ) {
					$xml[] = "\t\t<lastmod>" . esc_html( gmdate( 'c', $mod_ts ) ) . '</lastmod>';
				}

				// Extract images from featured thumbnail & post content for Image Sitemap.
				$images   = array();
				$thumb_id = (int) get_post_meta( $pid, '_thumbnail_id', true );
				if ( $thumb_id > 0 && function_exists( 'wp_get_attachment_url' ) ) {
					$u = wp_get_attachment_url( $thumb_id );
					if ( is_string( $u ) && '' !== $u ) {
						$images[] = $u;
					}
				}
				if ( preg_match_all( '/<img\b[^>]*\bsrc=["\'](https?:\/\/[^"\']+)["\']/i', (string) ( $row['post_content'] ?? '' ), $im ) ) {
					foreach ( $im[1] as $img_url ) {
						$images[] = $img_url;
					}
				}
				foreach ( array_slice( array_values( array_unique( $images ) ), 0, 10 ) as $img_loc ) {
					$xml[] = "\t\t<image:image><image:loc>" . esc_url( $img_loc ) . '</image:loc></image:image>';
				}

				$xml[] = "\t</url>";
			}
		}

		$xml[] = '</urlset>';
		return implode( "\n", $xml ) . "\n";
	}

	/**
	 * Build taxonomy XML sitemap (`category-sitemap.xml`, `post_tag-sitemap.xml`).
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	public function build_taxonomy_sitemap_xml( string $taxonomy = 'category' ): string {
		$xml = array(
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
		);

		if ( function_exists( 'get_terms' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
				)
			);
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( ! is_object( $term ) ) {
						continue;
					}
					$link = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
					if ( is_string( $link ) && '' !== $link ) {
						$xml[] = "\t<url><loc>" . esc_url( $link ) . '</loc></url>';
					}
				}
			}
		}

		$xml[] = '</urlset>';
		return implode( "\n", $xml ) . "\n";
	}

	/**
	 * Append Sitemap directive and custom rules to virtual `robots.txt`.
	 *
	 * @param string $output Existing robots.txt output.
	 * @param bool   $public Site visibility flag.
	 * @return string
	 */
	public function filter_robots_txt( string $output, $public ): string {
		$settings = $this->meta->get_settings();
		$custom   = trim( (string) ( $settings['custom_robots_txt'] ?? '' ) );
		if ( '' !== $custom ) {
			$output = $custom . "\n";
		}

		if ( ! empty( $settings['sitemap_enabled'] ) && stripos( $output, 'sitemap_index.xml' ) === false ) {
			$output = rtrim( $output ) . "\n\nSitemap: " . home_url( '/sitemap_index.xml' ) . "\n";
		}

		return $output;
	}

	/**
	 * Serve IndexNow verification key file at `/{key}.txt`.
	 *
	 * @return void
	 */
	public function handle_indexnow_key_file(): void {
		$key = $this->get_or_create_indexnow_key();
		if ( '' === $key ) {
			return;
		}
		$path = trim( (string) ( parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ?? '' ), '/' );
		if ( $path === $key . '.txt' ) {
			header( 'Content-Type: text/plain; charset=UTF-8' );
			echo $key;
			exit;
		}
	}

	/**
	 * Ping IndexNow API when a post or page transitions to publish.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Post object.
	 * @return void
	 */
	public function on_post_publish_indexnow( string $new_status, string $old_status, $post ): void {
		if ( 'publish' !== $new_status || ! is_object( $post ) || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return;
		}

		$key  = $this->get_or_create_indexnow_key();
		$url  = get_permalink( $post );
		$host = (string) ( parse_url( home_url(), PHP_URL_HOST ) ?? '' );
		if ( '' === $key || '' === $host || '' === $url ) {
			return;
		}

		wp_remote_post(
			'https://api.indexnow.org/indexnow',
			array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'     => wp_json_encode(
					array(
						'host'        => $host,
						'key'         => $key,
						'keyLocation' => home_url( '/' . $key . '.txt' ),
						'urlList'     => array( $url ),
					)
				),
			)
		);
	}

	/**
	 * Return existing IndexNow API key or generate a 32-char hex key.
	 *
	 * @return string
	 */
	public function get_or_create_indexnow_key(): string {
		$settings = $this->meta->get_settings();
		$key      = trim( (string) ( $settings['indexnow_key'] ?? '' ) );
		if ( '' === $key ) {
			$key                      = bin2hex( random_bytes( 16 ) );
			$settings['indexnow_key'] = $key;
			update_option( 'wpst_rankmath_settings', $settings );
		}
		return $key;
	}
}
