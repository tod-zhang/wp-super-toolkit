<?php
/**
 * Basic SEO, site-wide parts: sitemap (core providers, served at Rank Math's URLs), virtual robots.txt,
 * link attributes, image alt/title, category base removal, attachment redirects and
 * WooCommerce URL options. Setting names follow Rank Math so imported values behave the same.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Site {

	/**
	 * Option flag: rewrite rules must be flushed on the next request.
	 */
	public const FLUSH_FLAG = 'wpst_seo_flush_rewrite';

	/**
	 * Query var used to 301 old `/category/x/` URLs when the base is stripped.
	 */
	public const CAT_REDIRECT_VAR = 'wpst_category_redirect';

	/**
	 * SEO engine.
	 *
	 * @var WPST_SEO
	 */
	private WPST_SEO $seo;

	/**
	 * Image counter for %count(title)% within one post.
	 *
	 * @var int
	 */
	private int $img_count = 0;

	/**
	 * Constructor.
	 *
	 * @param WPST_SEO $seo Engine.
	 */
	public function __construct( WPST_SEO $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Register hooks according to settings.
	 *
	 * @return void
	 */
	public function init(): void {
		$s = $this->seo->get_settings();

		// Sitemap.
		if ( empty( $s['sitemap'] ) ) {
			add_filter( 'wp_sitemaps_enabled', '__return_false' );
		} else {
			// The settings page is the single source of truth: run last so another plugin, theme or
			// code snippet that drops providers / taxonomies cannot silently hide what was ticked.
			add_filter( 'wp_sitemaps_add_provider', array( $this, 'filter_sitemap_provider' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_sitemaps_post_types', array( $this, 'filter_sitemap_post_types' ), PHP_INT_MAX );
			add_filter( 'wp_sitemaps_taxonomies', array( $this, 'filter_sitemap_taxonomies' ), PHP_INT_MAX );
			add_filter( 'wp_sitemaps_posts_pre_max_num_pages', array( $this, 'filter_sitemap_pre_max_pages' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_sitemaps_taxonomies_pre_max_num_pages', array( $this, 'filter_sitemap_pre_max_pages' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filter_sitemap_posts_query' ), 10, 2 );
			add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'filter_sitemap_terms_query' ), 10, 2 );
			add_filter( 'wp_sitemaps_posts_entry', array( $this, 'filter_sitemap_post_entry' ), 10, 2 );
			add_filter( 'wp_sitemaps_users_query_args', array( $this, 'filter_sitemap_users_query' ) );
			( new WPST_SEO_Sitemap() )->init();
		}

		// robots.txt.
		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 99, 2 );

		// Links and images in content.
		if ( ! empty( $s['nofollow_external'] ) || ! empty( $s['nofollow_image'] ) || ! empty( $s['new_window_external'] ) ) {
			add_filter( 'the_content', array( $this, 'filter_content_links' ), 99 );
		}
		if ( ! empty( $s['img_alt'] ) || ! empty( $s['img_title'] ) ) {
			add_filter( 'the_content', array( $this, 'filter_content_images' ), 99 );
			add_filter( 'wp_get_attachment_image_attributes', array( $this, 'filter_attachment_image_attributes' ), 99, 2 );
		}

		// Attachment pages.
		if ( ! empty( $s['attachment_redirect'] ) ) {
			add_action( 'template_redirect', array( $this, 'redirect_attachment' ), 2 );
		}

		// Category base.
		if ( ! empty( $s['strip_category_base'] ) ) {
			add_filter( 'category_link', array( $this, 'filter_category_link' ), 10, 2 );
			add_filter( 'category_rewrite_rules', array( $this, 'filter_category_rewrite_rules' ) );
			add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
			add_filter( 'request', array( $this, 'redirect_old_category_base' ) );
			add_action( 'created_category', array( $this, 'schedule_flush' ) );
			add_action( 'edited_category', array( $this, 'schedule_flush' ) );
			add_action( 'delete_category', array( $this, 'schedule_flush' ) );
		}

		// WooCommerce.
		if ( ! empty( $s['wc_remove_generator'] ) ) {
			add_action( 'init', array( $this, 'remove_wc_generator' ), 99 );
		}
		if ( ! empty( $s['wc_remove_product_base'] ) || ! empty( $s['wc_remove_category_base'] ) || ! empty( $s['wc_remove_parent_slugs'] ) ) {
			add_filter( 'post_type_link', array( $this, 'filter_product_link' ), 20, 2 );
			add_filter( 'term_link', array( $this, 'filter_product_cat_link' ), 20, 3 );
			add_filter( 'request', array( $this, 'resolve_short_wc_request' ), 20 );
			add_action( 'template_redirect', array( $this, 'redirect_old_wc_urls' ), 3 );
		}
	}

	// ---------------------------------------------------------------------
	// Sitemap
	// ---------------------------------------------------------------------

	/**
	 * Whether a post type / taxonomy is ticked in the sitemap settings and not noindex as a whole.
	 *
	 * @param string $kind 'pt' or 'tax'.
	 * @param string $slug Post type or taxonomy.
	 * @return bool
	 */
	public function sitemap_wants( string $kind, string $slug ): bool {
		if ( ( 'pt' === $kind && 'attachment' === $slug ) || ( 'tax' === $kind && 'post_format' === $slug ) ) {
			return false;
		}
		$s   = $this->seo->get_settings();
		$key = $kind . '_' . $slug;
		$on  = array_key_exists( 'sitemap_' . $key, $s ) ? ! empty( $s[ 'sitemap_' . $key ] ) : WPST_SEO::sitemap_default( $kind, $slug );
		return $on && empty( $s[ 'noindex_' . $key ] );
	}

	/**
	 * Whether this plugin's own "block user enumeration" switch is on (it removes the author sitemap).
	 *
	 * @return bool
	 */
	public static function user_enum_blocked(): bool {
		$modules = get_option( 'wpst_modules_settings', array() );
		$sec     = get_option( 'wpst_security_settings', array() );
		return is_array( $modules ) && ! empty( $modules['security'] ) && is_array( $sec ) && ! empty( $sec['block_user_enum'] );
	}

	/**
	 * Providers follow the settings: the author sitemap only when ticked (and user enumeration is
	 * not blocked); post / taxonomy / author providers that another plugin or snippet removed are
	 * put back when something in them is ticked.
	 *
	 * @param WP_Sitemaps_Provider|mixed $provider Provider.
	 * @param string                     $name     Provider name.
	 * @return mixed
	 */
	public function filter_sitemap_provider( $provider, $name ) {
		if ( 'users' === $name ) {
			$s = $this->seo->get_settings();
			// Disabled author archives 301 to the home page: listing them would only send crawlers to redirects.
			if ( empty( $s['sitemap_users'] ) || ! empty( $s['disable_author_archives'] ) || self::user_enum_blocked() ) {
				return false;
			}
			return is_object( $provider ) ? $provider : ( class_exists( 'WP_Sitemaps_Users' ) ? new WP_Sitemaps_Users() : $provider );
		}
		if ( ! is_object( $provider ) ) {
			if ( 'taxonomies' === $name && class_exists( 'WP_Sitemaps_Taxonomies' ) ) {
				return new WP_Sitemaps_Taxonomies();
			}
			if ( 'posts' === $name && class_exists( 'WP_Sitemaps_Posts' ) ) {
				return new WP_Sitemaps_Posts();
			}
		}
		return $provider;
	}

	/**
	 * Exactly the post types ticked in the settings (public, viewable, not noindex), whatever
	 * other filters removed.
	 *
	 * @param array $post_types Post type objects keyed by name.
	 * @return array
	 */
	public function filter_sitemap_post_types( $post_types ): array {
		$post_types = (array) $post_types;
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( (array) get_post_types( array( 'public' => true ), 'objects' ) as $pt => $obj ) {
				if ( ! isset( $post_types[ $pt ] ) && ( ! function_exists( 'is_post_type_viewable' ) || is_post_type_viewable( $obj ) ) ) {
					$post_types[ $pt ] = $obj;
				}
			}
		}
		foreach ( array_keys( $post_types ) as $pt ) {
			if ( ! $this->sitemap_wants( 'pt', (string) $pt ) ) {
				unset( $post_types[ $pt ] );
			}
		}
		return $post_types;
	}

	/**
	 * Exactly the taxonomies ticked in the settings (public, viewable, not noindex; without Rank
	 * Math settings only category and product_cat are in by default), whatever other filters removed.
	 *
	 * @param array $taxonomies Taxonomy objects keyed by name.
	 * @return array
	 */
	public function filter_sitemap_taxonomies( $taxonomies ): array {
		$taxonomies = (array) $taxonomies;
		if ( function_exists( 'get_taxonomies' ) ) {
			foreach ( (array) get_taxonomies( array( 'public' => true ), 'objects' ) as $tax => $obj ) {
				if ( ! isset( $taxonomies[ $tax ] ) && ( ! function_exists( 'is_taxonomy_viewable' ) || is_taxonomy_viewable( $obj ) ) ) {
					$taxonomies[ $tax ] = $obj;
				}
			}
		}
		foreach ( array_keys( $taxonomies ) as $tax ) {
			if ( ! $this->sitemap_wants( 'tax', (string) $tax ) ) {
				unset( $taxonomies[ $tax ] );
			}
		}
		return $taxonomies;
	}

	/**
	 * Undo another plugin's page-count short-circuit for a ticked type, so core counts the real
	 * content (a forced 0 hides the sitemap from the index).
	 *
	 * @param int|null $max     Short-circuit value.
	 * @param string   $subtype Post type or taxonomy.
	 * @return int|null
	 */
	public function filter_sitemap_pre_max_pages( $max, $subtype = '' ) {
		$kind = 'wp_sitemaps_taxonomies_pre_max_num_pages' === ( function_exists( 'current_filter' ) ? current_filter() : '' ) ? 'tax' : 'pt';
		return null !== $max && '' !== (string) $subtype && $this->sitemap_wants( $kind, (string) $subtype ) ? null : $max;
	}

	/**
	 * Why a post type / taxonomy ticked in the sitemap settings is (not) in sitemap_index.xml, so the
	 * settings page can say so instead of the sub-sitemap silently not appearing.
	 *
	 * @param string $kind 'pt' or 'tax'.
	 * @param string $slug Post type or taxonomy.
	 * @return string off (not ticked) | noindex (whole type is noindex) | empty (nothing to list:
	 *                no published posts / no term with posts, or all excluded) | ok
	 */
	public function sitemap_item_status( string $kind, string $slug ): string {
		$s   = $this->seo->get_settings();
		$key = $kind . '_' . $slug;
		if ( ! ( array_key_exists( 'sitemap_' . $key, $s ) ? ! empty( $s[ 'sitemap_' . $key ] ) : WPST_SEO::sitemap_default( $kind, $slug ) ) ) {
			return 'off';
		}
		if ( ! empty( $s[ 'noindex_' . $key ] ) ) {
			return 'noindex';
		}
		if ( ! $this->sitemap_wants( $kind, $slug ) ) {
			return 'off';
		}
		if ( 'tax' === $kind && function_exists( 'get_terms' ) ) {
			// Same query core's taxonomy sitemap runs (empty terms are never listed).
			$ids = get_terms(
				$this->filter_sitemap_terms_query(
					array(
						'taxonomy'               => $slug,
						'hide_empty'             => true,
						'hierarchical'           => false,
						'fields'                 => 'ids',
						'number'                 => 1,
						'update_term_meta_cache' => false,
					),
					$slug
				)
			);
			if ( is_array( $ids ) && ! empty( $ids ) ) {
				return 'ok';
			}
			// Terms with posts exist, but each is excluded or set to noindex on its own edit screen.
			return ! empty( $this->sitemap_hidden_terms( $slug ) ) ? 'terms_hidden' : 'empty';
		}
		if ( 'pt' === $kind && class_exists( 'WP_Query' ) ) {
			$q = new WP_Query(
				$this->filter_sitemap_posts_query(
					array(
						'post_type'              => $slug,
						'post_status'            => array( 'publish' ),
						'posts_per_page'         => 1,
						'fields'                 => 'ids',
						'no_found_rows'          => true,
						'ignore_sticky_posts'    => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					),
					$slug
				)
			);
			return empty( $q->posts ) ? 'empty' : 'ok';
		}
		return 'ok';
	}

	/**
	 * Terms that have posts but are kept out of the sitemap: in the excluded IDs, or noindex in their
	 * own SEO settings (Rank Math's per-term robots).
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, array{name: string, reason: string}> Keyed by term ID; reason: excluded | noindex.
	 */
	public function sitemap_hidden_terms( string $taxonomy ): array {
		if ( ! function_exists( 'get_terms' ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => true,
				'number'     => 200,
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$excluded = self::ids( (string) $this->seo->get_settings()['sitemap_exclude_terms'] );
		$out      = array();
		foreach ( $terms as $term ) {
			$tid = (int) ( $term->term_id ?? 0 );
			if ( in_array( $tid, $excluded, true ) ) {
				$out[ $tid ] = array( 'name' => (string) $term->name, 'reason' => 'excluded' );
			} elseif ( in_array( 'noindex', WPST_SEO::normalize_robots( function_exists( 'get_term_meta' ) ? get_term_meta( $tid, 'rank_math_robots', true ) : '' ), true ) ) {
				$out[ $tid ] = array( 'name' => (string) $term->name, 'reason' => 'noindex' );
			}
		}
		return $out;
	}

	/**
	 * Why the author sitemap is (not) in sitemap_index.xml.
	 *
	 * @return string off | disabled (author archives switched off) | blocked (user enumeration blocked)
	 *                | noindex (author archives noindex and no author marked index) | empty | ok
	 */
	public function author_sitemap_status(): string {
		$s = $this->seo->get_settings();
		if ( empty( $s['sitemap_users'] ) ) {
			return 'off';
		}
		if ( ! empty( $s['disable_author_archives'] ) ) {
			return 'disabled';
		}
		if ( self::user_enum_blocked() ) {
			return 'blocked';
		}
		if ( ! class_exists( 'WP_User_Query' ) || ! function_exists( 'get_post_types' ) ) {
			return 'ok';
		}
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'], $types['page'] );
		$args  = array(
			'has_published_posts' => array_keys( $types ),
			'number'              => 1,
			'fields'              => 'ID',
			'count_total'         => false,
		);
		$all   = new WP_User_Query( $args );
		if ( empty( $all->get_results() ) ) {
			return 'empty';
		}
		$kept = new WP_User_Query( $this->filter_sitemap_users_query( $args ) );
		if ( ! empty( $kept->get_results() ) ) {
			return 'ok';
		}
		return ! empty( $s['noindex_author'] ) ? 'noindex' : 'empty';
	}

	/**
	 * Leave out excluded IDs, noindex posts and password-protected posts.
	 *
	 * @param array  $args      WP_Query args.
	 * @param string $post_type Post type.
	 * @return array
	 */
	public function filter_sitemap_posts_query( $args, $post_type = '' ): array {
		$args    = (array) $args;
		$exclude = self::ids( (string) $this->seo->get_settings()['sitemap_exclude_ids'] );
		if ( ! empty( $exclude ) ) {
			$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $exclude );
		}
		$args['has_password'] = false;
		$args['meta_query']   = array_merge(
			(array) ( $args['meta_query'] ?? array() ),
			array(
				array(
					'relation' => 'OR',
					array(
						'key'     => 'rank_math_robots',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => 'rank_math_robots',
						'value'   => '"noindex"',
						'compare' => 'NOT LIKE',
					),
				),
			)
		);
		return $args;
	}

	/**
	 * Leave out excluded and noindex terms.
	 *
	 * @param array  $args     get_terms() args.
	 * @param string $taxonomy Taxonomy.
	 * @return array
	 */
	public function filter_sitemap_terms_query( $args, $taxonomy = '' ): array {
		$args    = (array) $args;
		$exclude = self::ids( (string) $this->seo->get_settings()['sitemap_exclude_terms'] );
		if ( ! empty( $exclude ) ) {
			$args['exclude'] = array_merge( (array) ( $args['exclude'] ?? array() ), $exclude );
		}
		$args['meta_query'] = array_merge(
			(array) ( $args['meta_query'] ?? array() ),
			array(
				array(
					'relation' => 'OR',
					array(
						'key'     => 'rank_math_robots',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => 'rank_math_robots',
						'value'   => '"noindex"',
						'compare' => 'NOT LIKE',
					),
				),
			)
		);
		return $args;
	}

	/**
	 * Leave out noindex authors: a user's own Rank Math robots win, otherwise the
	 * "noindex author archives" setting decides (then only users marked "index" stay).
	 *
	 * @param array $args WP_User_Query args.
	 * @return array
	 */
	public function filter_sitemap_users_query( $args ): array {
		$args = (array) $args;
		if ( ! empty( $this->seo->get_settings()['noindex_author'] ) ) {
			$clause = array(
				'relation' => 'AND',
				array(
					'key'     => 'rank_math_robots',
					'value'   => '"index"',
					'compare' => 'LIKE',
				),
				array(
					'key'     => 'rank_math_robots',
					'value'   => '"noindex"',
					'compare' => 'NOT LIKE',
				),
			);
		} else {
			$clause = array(
				'relation' => 'OR',
				array(
					'key'     => 'rank_math_robots',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => 'rank_math_robots',
					'value'   => '"noindex"',
					'compare' => 'NOT LIKE',
				),
			);
		}
		$args['meta_query'] = array_merge( (array) ( $args['meta_query'] ?? array() ), array( $clause ) );
		return $args;
	}

	/**
	 * Add <lastmod> from the post's modified date (honours the Last Modified module's lock).
	 *
	 * @param array          $entry Sitemap entry.
	 * @param WP_Post|object $post  Post.
	 * @return array
	 */
	public function filter_sitemap_post_entry( $entry, $post ): array {
		$entry = (array) $entry;
		if ( is_object( $post ) && ! empty( $post->post_modified_gmt ) && '0000-00-00 00:00:00' !== $post->post_modified_gmt ) {
			$entry['lastmod'] = gmdate( 'c', (int) strtotime( $post->post_modified_gmt . ' UTC' ) );
		}
		return $entry;
	}

	// ---------------------------------------------------------------------
	// robots.txt
	// ---------------------------------------------------------------------

	/**
	 * Replace the virtual robots.txt with the saved content and make sure a Sitemap line is present.
	 *
	 * @param string $output Default output.
	 * @param bool   $public Whether the site is visible to search engines.
	 * @return string
	 */
	public function filter_robots_txt( $output, $public = true ): string {
		$s      = $this->seo->get_settings();
		$custom = trim( (string) $s['robots_txt'] );
		$sitemap = ! empty( $s['sitemap'] ) ? home_url( '/sitemap_index.xml' ) : '';
		if ( '' === $custom || ! $public ) {
			// Core adds its own wp-sitemap.xml line; point it at the Rank Math-format index.
			$core = function_exists( 'get_sitemap_url' ) ? (string) get_sitemap_url( 'index' ) : '';
			return '' !== $sitemap && '' !== $core ? str_replace( $core, $sitemap, (string) $output ) : (string) $output;
		}
		return self::build_robots_txt( $custom, $sitemap );
	}

	/**
	 * Custom robots.txt plus a Sitemap line when it has none.
	 *
	 * @param string $custom      Saved content.
	 * @param string $sitemap_url Sitemap URL ('' for none).
	 * @return string
	 */
	public static function build_robots_txt( string $custom, string $sitemap_url ): string {
		$text = rtrim( str_replace( "\r\n", "\n", $custom ) ) . "\n";
		// Only a line for core's root /wp-sitemap.xml is pointed at the index. Language sitemaps
		// (/es/sitemap_index.xml …) and anything else stay as written.
		if ( '' !== $sitemap_url ) {
			$root = (string) preg_replace( '#sitemap_index\.xml$#', '', (string) ( wp_parse_url( $sitemap_url, PHP_URL_PATH ) ?: '/' ) );
			// Core's own index (get_sitemap_url()); before WordPress has routes, its default name.
			$core = function_exists( 'get_sitemap_url' ) ? (string) wp_parse_url( (string) get_sitemap_url( 'index' ), PHP_URL_PATH ) : '';
			$core = '' !== $core ? $core : $root . 'wp-sitemap.xml';
			$text = (string) preg_replace_callback(
				'#^(Sitemap:\s*)(\S+)[ \t]*$#mi',
				static function ( array $m ) use ( $core, $sitemap_url ): string {
					$path = (string) ( wp_parse_url( $m[2], PHP_URL_PATH ) ?: '' );
					return $core === $path ? $m[1] . $sitemap_url : $m[0];
				},
				$text
			);
		}
		// Drop repeated identical Sitemap lines.
		$seen  = array();
		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			if ( preg_match( '#^Sitemap:\s*(\S+)\s*$#i', $line, $m ) ) {
				$key = strtolower( $m[1] );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
			}
			$lines[] = $line;
		}
		$text = implode( "\n", $lines );
		if ( '' !== $sitemap_url && ! preg_match( '/^Sitemap:/mi', $text ) ) {
			$text .= "\nSitemap: " . $sitemap_url . "\n";
		}
		return $text;
	}

	/**
	 * Whether a physical robots.txt shadows the virtual one.
	 *
	 * @return bool
	 */
	public static function physical_robots_exists(): bool {
		if ( ! function_exists( 'get_home_path' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$root = function_exists( 'get_home_path' ) ? (string) get_home_path() : '';
		return '' !== $root && file_exists( trailingslashit( $root ) . 'robots.txt' );
	}

	// ---------------------------------------------------------------------
	// Links
	// ---------------------------------------------------------------------

	/**
	 * Add rel="nofollow" / target="_blank" to links in post content.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public function filter_content_links( $content ): string {
		$content = (string) $content;
		if ( false === stripos( $content, '<a' ) ) {
			return $content;
		}
		$s       = $this->seo->get_settings();
		$home    = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$exclude = self::domain_list( (string) $s['nofollow_exclude_domains'] );
		return self::process_links( $content, $home, $exclude, ! empty( $s['nofollow_external'] ), ! empty( $s['nofollow_image'] ), ! empty( $s['new_window_external'] ) );
	}

	/**
	 * Rewrite `<a>` tags (pure function for tests).
	 *
	 * @param string   $content          HTML.
	 * @param string   $home_host        Site host.
	 * @param string[] $exclude          Domains never touched.
	 * @param bool     $nofollow_ext     Nofollow external links.
	 * @param bool     $nofollow_img     Nofollow links pointing to images.
	 * @param bool     $new_window       Open external links in a new tab.
	 * @return string
	 */
	public static function process_links( string $content, string $home_host, array $exclude, bool $nofollow_ext, bool $nofollow_img, bool $new_window ): string {
		$home_host = strtolower( (string) preg_replace( '/^www\./i', '', $home_host ) );
		return (string) preg_replace_callback(
			'#<a\s[^>]*>#i',
			static function ( array $m ) use ( $home_host, $exclude, $nofollow_ext, $nofollow_img, $new_window ): string {
				$tag = $m[0];
				if ( ! preg_match( '#\shref\s*=\s*(["\'])(.*?)\1#is', $tag, $h ) ) {
					return $tag;
				}
				$href = html_entity_decode( trim( $h[2] ), ENT_QUOTES, 'UTF-8' );
				$host = strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( $href, PHP_URL_HOST ) ) );
				if ( '' === $host && 0 === strpos( $href, '//' ) ) {
					$host = strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( 'https:' . $href, PHP_URL_HOST ) ) );
				}
				$external = '' !== $host && $host !== $home_host && ! self::host_matches( $host, $home_host );
				foreach ( $exclude as $d ) {
					if ( self::host_matches( $host, $d ) ) {
						$external = false;
					}
				}
				$is_image = (bool) preg_match( '#\.(jpe?g|png|gif|webp|avif|svg|bmp)(\?.*)?$#i', (string) wp_parse_url( $href, PHP_URL_PATH ) );

				$add_rel = array();
				if ( $external && $nofollow_ext ) {
					$add_rel[] = 'nofollow';
				}
				if ( $is_image && $nofollow_img && ( '' === $host || $external || $host === $home_host ) ) {
					$add_rel[] = 'nofollow';
				}
				$blank = false;
				if ( $external && $new_window && ! preg_match( '#\starget\s*=#i', $tag ) ) {
					$blank     = true;
					$add_rel[] = 'noopener';
				}
				if ( empty( $add_rel ) && ! $blank ) {
					return $tag;
				}
				if ( preg_match( '#\srel\s*=\s*(["\'])(.*?)\1#is', $tag, $r ) ) {
					$rels = array_unique( array_merge( preg_split( '/\s+/', trim( $r[2] ) ) ?: array(), $add_rel ) );
					$tag  = str_replace( $r[0], ' rel=' . $r[1] . trim( implode( ' ', array_filter( $rels ) ) ) . $r[1], $tag );
				} elseif ( ! empty( $add_rel ) ) {
					$tag = (string) preg_replace( '#>$#', ' rel="' . implode( ' ', array_unique( $add_rel ) ) . '">', $tag );
				}
				if ( $blank ) {
					$tag = (string) preg_replace( '#>$#', ' target="_blank">', $tag );
				}
				return $tag;
			},
			$content
		);
	}

	/**
	 * Host equals the domain or is a subdomain of it.
	 *
	 * @param string $host   Host.
	 * @param string $domain Domain.
	 * @return bool
	 */
	private static function host_matches( string $host, string $domain ): bool {
		$domain = strtolower( (string) preg_replace( '/^www\./i', '', trim( $domain ) ) );
		if ( '' === $host || '' === $domain ) {
			return false;
		}
		return $host === $domain || str_ends_with( $host, '.' . $domain );
	}

	/**
	 * Domains from a textarea (one per line, URLs allowed).
	 *
	 * @param string $raw Raw text.
	 * @return string[]
	 */
	public static function domain_list( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', $raw ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$host  = (string) wp_parse_url( false === strpos( $line, '//' ) ? 'https://' . $line : $line, PHP_URL_HOST );
			$out[] = strtolower( (string) preg_replace( '/^www\./i', '', $host ) );
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	// ---------------------------------------------------------------------
	// Images
	// ---------------------------------------------------------------------

	/**
	 * Fill empty alt / missing title on images in post content (output only; nothing is saved).
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public function filter_content_images( $content ): string {
		$content = (string) $content;
		if ( false === stripos( $content, '<img' ) ) {
			return $content;
		}
		$post  = function_exists( 'get_post' ) ? get_post() : null;
		$title = is_object( $post ) ? html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ) : '';
		$this->img_count = 0;
		return (string) preg_replace_callback(
			'#<img\s[^>]*>#i',
			function ( array $m ) use ( $title ): string {
				++$this->img_count;
				return $this->fill_image_tag( $m[0], $title, $this->img_count );
			},
			$content
		);
	}

	/**
	 * Same for images printed by wp_get_attachment_image() (featured images, galleries).
	 *
	 * @param array          $attr       Attributes.
	 * @param WP_Post|object $attachment Attachment.
	 * @return array
	 */
	public function filter_attachment_image_attributes( $attr, $attachment ): array {
		$attr = (array) $attr;
		$s    = $this->seo->get_settings();
		$post = function_exists( 'get_post' ) ? get_post() : null;
		$ctx  = array(
			'title'    => is_object( $post ) ? html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ) : '',
			'filename' => self::filename_label( (string) ( $attr['src'] ?? '' ) ),
		);
		if ( ! empty( $s['img_alt'] ) && '' === trim( (string) ( $attr['alt'] ?? '' ) ) ) {
			$attr['alt'] = $this->seo->replace_vars( (string) $s['img_alt_format'], $ctx );
		}
		if ( ! empty( $s['img_title'] ) && '' === trim( (string) ( $attr['title'] ?? '' ) ) ) {
			$attr['title'] = $this->seo->replace_vars( (string) $s['img_title_format'], $ctx );
		}
		return $attr;
	}

	/**
	 * Add alt/title to one <img> tag.
	 *
	 * @param string $tag   Tag.
	 * @param string $title Post title.
	 * @param int    $count Image number in the post.
	 * @return string
	 */
	public function fill_image_tag( string $tag, string $title, int $count ): string {
		$s   = $this->seo->get_settings();
		$src = preg_match( '#\ssrc\s*=\s*(["\'])(.*?)\1#is', $tag, $m ) ? $m[2] : '';
		$ctx = array(
			'title'    => $title,
			'filename' => self::filename_label( $src ),
			'count'    => $count,
		);
		if ( ! empty( $s['img_alt'] ) ) {
			$alt = $this->seo->replace_vars( (string) $s['img_alt_format'], $ctx );
			if ( '' !== $alt ) {
				if ( preg_match( '#\salt\s*=\s*(["\'])\s*\1#i', $tag, $a ) ) {
					$tag = str_replace( $a[0], ' alt="' . esc_attr( $alt ) . '"', $tag );
				} elseif ( ! preg_match( '#\salt\s*=#i', $tag ) ) {
					$tag = (string) preg_replace( '#\s*/?>$#', ' alt="' . esc_attr( $alt ) . '"$0', $tag, 1 );
				}
			}
		}
		if ( ! empty( $s['img_title'] ) && ! preg_match( '#\stitle\s*=#i', $tag ) ) {
			$t = $this->seo->replace_vars( (string) $s['img_title_format'], $ctx );
			if ( '' !== $t ) {
				$tag = (string) preg_replace( '#\s*/?>$#', ' title="' . esc_attr( $t ) . '"$0', $tag, 1 );
			}
		}
		return $tag;
	}

	/**
	 * Readable file name for %filename%: "red-mechanical_seal-300x200.webp" → "red mechanical seal".
	 *
	 * @param string $src Image URL.
	 * @return string
	 */
	public static function filename_label( string $src ): string {
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		$name = pathinfo( '' !== $path ? $path : $src, PATHINFO_FILENAME );
		$name = (string) preg_replace( '/-(\d+x\d+|scaled|rotated|e\d{10,})$/i', '', rawurldecode( $name ) );
		return trim( (string) preg_replace( '/[\s_-]+/', ' ', $name ) );
	}

	// ---------------------------------------------------------------------
	// Attachments
	// ---------------------------------------------------------------------

	/**
	 * Attachment pages → parent post, or the orphan URL (home by default).
	 *
	 * @return void
	 */
	public function redirect_attachment(): void {
		if ( ! function_exists( 'is_attachment' ) || ! is_attachment() ) {
			return;
		}
		$url = $this->attachment_target( get_queried_object() );
		if ( '' !== $url ) {
			wp_safe_redirect( $url, 301 );
			exit;
		}
	}

	/**
	 * Where an attachment page should go.
	 *
	 * @param WP_Post|object|null $attachment Attachment.
	 * @return string
	 */
	public function attachment_target( $attachment ): string {
		if ( ! is_object( $attachment ) ) {
			return '';
		}
		$parent = ! empty( $attachment->post_parent ) ? get_post( (int) $attachment->post_parent ) : null;
		if ( is_object( $parent ) && 'publish' === ( $parent->post_status ?? '' ) ) {
			return (string) get_permalink( $parent );
		}
		$orphan = trim( (string) $this->seo->get_settings()['attachment_redirect_url'] );
		return '' !== $orphan ? $orphan : home_url( '/' );
	}

	// ---------------------------------------------------------------------
	// Category base
	// ---------------------------------------------------------------------

	/**
	 * Category base slug ("category" unless changed in Settings → Permalinks).
	 *
	 * @return string
	 */
	public static function category_base(): string {
		$base = trim( (string) get_option( 'category_base', '' ), '/' );
		return '' !== $base ? $base : 'category';
	}

	/**
	 * /category/news/ → /news/.
	 *
	 * @param string $link    Link.
	 * @param int    $term_id Term ID.
	 * @return string
	 */
	public function filter_category_link( $link, $term_id = 0 ): string {
		return self::strip_base_from_link( (string) $link, home_url( '/' ), self::category_base() );
	}

	/**
	 * Remove "/{base}/" right after the home URL.
	 *
	 * @param string $link Link.
	 * @param string $home Home URL with trailing slash.
	 * @param string $base Base slug.
	 * @return string
	 */
	public static function strip_base_from_link( string $link, string $home, string $base ): string {
		$home   = trailingslashit( $home );
		$prefix = $home . trim( $base, '/' ) . '/';
		if ( '' !== trim( $base, '/' ) && 0 === strpos( $link, $prefix ) ) {
			return $home . substr( $link, strlen( $prefix ) );
		}
		return $link;
	}

	/**
	 * Rewrite rules for every category without the base, plus a catch for old base URLs.
	 *
	 * @param array $rules Core category rules.
	 * @return array
	 */
	public function filter_category_rewrite_rules( $rules ): array {
		$cats = function_exists( 'get_categories' ) ? get_categories( array( 'hide_empty' => false ) ) : array();
		$paths = array();
		foreach ( (array) $cats as $cat ) {
			if ( ! is_object( $cat ) ) {
				continue;
			}
			$path = (string) $cat->slug;
			if ( ! empty( $cat->parent ) && function_exists( 'get_category_parents' ) ) {
				$parents = get_category_parents( (int) $cat->parent, false, '/', true );
				if ( is_string( $parents ) ) {
					$path = $parents . $path;
				}
			}
			$paths[] = $path;
		}
		return self::build_category_rules( $paths, self::category_base() );
	}

	/**
	 * Build the rewrite rules (pure function for tests).
	 *
	 * @param string[] $paths Category paths ("parent/child").
	 * @param string   $base  Old base.
	 * @return array<string, string>
	 */
	public static function build_category_rules( array $paths, string $base ): array {
		$rules = array();
		foreach ( $paths as $path ) {
			$p = preg_quote( trim( $path, '/' ), '#' );
			$rules[ '(' . $p . ')/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' ] = 'index.php?category_name=$matches[1]&feed=$matches[2]';
			$rules[ '(' . $p . ')/page/?([0-9]{1,})/?$' ]                  = 'index.php?category_name=$matches[1]&paged=$matches[2]';
			$rules[ '(' . $p . ')/?$' ]                                     = 'index.php?category_name=$matches[1]';
		}
		$rules[ preg_quote( trim( $base, '/' ), '#' ) . '/(.*)$' ] = 'index.php?' . self::CAT_REDIRECT_VAR . '=$matches[1]';
		return $rules;
	}

	/**
	 * Register the redirect query var.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function add_query_vars( $vars ): array {
		$vars   = (array) $vars;
		$vars[] = self::CAT_REDIRECT_VAR;
		return $vars;
	}

	/**
	 * 301 /category/x/ to /x/.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function redirect_old_category_base( $vars ): array {
		$vars = (array) $vars;
		if ( isset( $vars[ self::CAT_REDIRECT_VAR ] ) ) {
			$target = trailingslashit( home_url( '/' ) ) . ltrim( (string) $vars[ self::CAT_REDIRECT_VAR ], '/' );
			wp_safe_redirect( $target, 301 );
			exit;
		}
		return $vars;
	}

	/**
	 * Flush rewrite rules on the next request (after a category or setting change).
	 *
	 * @return void
	 */
	public function schedule_flush(): void {
		update_option( self::FLUSH_FLAG, 1, false );
	}

	/**
	 * Flush once when flagged. Hooked by the loader even while the module is off,
	 * so switching it off also restores the default rules.
	 *
	 * @return void
	 */
	public static function maybe_flush_rewrite(): void {
		if ( get_option( self::FLUSH_FLAG ) ) {
			delete_option( self::FLUSH_FLAG );
			if ( function_exists( 'flush_rewrite_rules' ) ) {
				flush_rewrite_rules( false );
			}
		}
	}

	// ---------------------------------------------------------------------
	// WooCommerce
	// ---------------------------------------------------------------------

	/**
	 * Remove WooCommerce's generator tag.
	 *
	 * @return void
	 */
	public function remove_wc_generator(): void {
		remove_filter( 'get_the_generator_html', 'wc_generator_tag', 10 );
		remove_filter( 'get_the_generator_xhtml', 'wc_generator_tag', 10 );
	}

	/**
	 * WooCommerce product base ("product" or "shop"); '' when it holds %product_cat% (not removable).
	 *
	 * @return string
	 */
	public static function product_base(): string {
		$perma = get_option( 'woocommerce_permalinks', array() );
		$base  = is_array( $perma ) && ! empty( $perma['product_base'] ) ? (string) $perma['product_base'] : 'product';
		$base  = trim( $base, '/' );
		return false !== strpos( $base, '%' ) ? '' : $base;
	}

	/**
	 * WooCommerce product category base.
	 *
	 * @return string
	 */
	public static function product_cat_base(): string {
		$perma = get_option( 'woocommerce_permalinks', array() );
		$base  = is_array( $perma ) && ! empty( $perma['category_base'] ) ? (string) $perma['category_base'] : 'product-category';
		return trim( $base, '/' );
	}

	/**
	 * /product/x/ → /x/.
	 *
	 * @param string         $link Link.
	 * @param WP_Post|object $post Post.
	 * @return string
	 */
	public function filter_product_link( $link, $post ): string {
		$link = (string) $link;
		if ( ! is_object( $post ) || 'product' !== ( $post->post_type ?? '' ) || empty( $this->seo->get_settings()['wc_remove_product_base'] ) ) {
			return $link;
		}
		$base = self::product_base();
		return '' === $base ? $link : self::strip_base_from_link( $link, home_url( '/' ), $base );
	}

	/**
	 * /product-category/parent/child/ → /child/ (per settings).
	 *
	 * @param string         $link     Link.
	 * @param WP_Term|object $term     Term.
	 * @param string         $taxonomy Taxonomy.
	 * @return string
	 */
	public function filter_product_cat_link( $link, $term, $taxonomy = '' ): string {
		$link = (string) $link;
		if ( 'product_cat' !== $taxonomy || ! is_object( $term ) ) {
			return $link;
		}
		$s    = $this->seo->get_settings();
		$home = trailingslashit( home_url( '/' ) );
		$base = self::product_cat_base();
		if ( ! empty( $s['wc_remove_parent_slugs'] ) ) {
			$link = $home . $base . '/' . $term->slug . '/';
		}
		if ( ! empty( $s['wc_remove_category_base'] ) ) {
			$link = self::strip_base_from_link( $link, $home, $base );
		}
		return $link;
	}

	/**
	 * Resolve /x/ to a product or product category when nothing else owns that slug.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function resolve_short_wc_request( $vars ): array {
		$vars = (array) $vars;
		$s    = $this->seo->get_settings();
		$slug = '';
		foreach ( array( 'name', 'pagename', 'attachment', 'category_name' ) as $k ) {
			if ( ! empty( $vars[ $k ] ) ) {
				$slug = (string) $vars[ $k ];
				break;
			}
		}
		if ( '' === $slug || isset( $vars['post_type'] ) || ! function_exists( 'get_page_by_path' ) ) {
			return $vars;
		}
		$paged = $vars['paged'] ?? ( $vars['page'] ?? null );
		$last  = basename( $slug );

		// Something already owns the full path: leave it alone.
		if ( get_page_by_path( $slug, OBJECT, array( 'page', 'post' ) ) ) {
			return $vars;
		}
		if ( ! empty( $vars['category_name'] ) && function_exists( 'get_category_by_path' ) && get_category_by_path( $slug, true ) ) {
			return $vars;
		}

		if ( ! empty( $s['wc_remove_product_base'] ) && false === strpos( $slug, '/' ) && get_page_by_path( $last, OBJECT, 'product' ) ) {
			return array(
				'product'   => $last,
				'post_type' => 'product',
				'name'      => $last,
			);
		}
		if ( ( ! empty( $s['wc_remove_category_base'] ) ) && function_exists( 'get_term_by' ) ) {
			$term = get_term_by( 'slug', $last, 'product_cat' );
			if ( is_object( $term ) ) {
				$out = array( 'product_cat' => $last );
				if ( null !== $paged && '' !== $paged ) {
					$out['paged'] = $paged;
				}
				return $out;
			}
		}
		return $vars;
	}

	/**
	 * 301 old WooCommerce URLs (/product/x/, /product-category/a/b/) to the shortened ones.
	 *
	 * @return void
	 */
	public function redirect_old_wc_urls(): void {
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return;
		}
		$target = '';
		if ( function_exists( 'is_singular' ) && is_singular( 'product' ) ) {
			$target = (string) get_permalink( get_queried_object_id() );
		} elseif ( function_exists( 'is_tax' ) && is_tax( 'product_cat' ) ) {
			$term   = get_queried_object();
			$target = is_object( $term ) ? (string) get_term_link( $term ) : '';
			if ( function_exists( 'get_query_var' ) && (int) get_query_var( 'paged' ) > 1 ) {
				return;
			}
		}
		if ( '' === $target || ( function_exists( 'is_wp_error' ) && is_wp_error( $target ) ) ) {
			return;
		}
		$want = trim( rawurldecode( (string) wp_parse_url( $target, PHP_URL_PATH ) ), '/' );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === strpos( $want, $home . '/' ) ) {
			$want = substr( $want, strlen( $home ) + 1 );
		}
		$have = trim( self::request_path(), '/' );
		if ( self::should_redirect_wc( $have, $want, self::product_base(), self::product_cat_base() ) ) {
			$query = (string) wp_parse_url( WPST_Request::uri( '' ), PHP_URL_QUERY );
			wp_safe_redirect( $target . ( '' !== $query ? '?' . $query : '' ), 301 );
			exit;
		}
	}

	/**
	 * Redirect only requests that still use an old WooCommerce base and differ from the new URL.
	 *
	 * @param string $have      Requested path.
	 * @param string $want      Path of the current permalink.
	 * @param string $prod_base Product base.
	 * @param string $cat_base  Product category base.
	 * @return bool
	 */
	public static function should_redirect_wc( string $have, string $want, string $prod_base, string $cat_base ): bool {
		if ( '' === $want || $want === $have ) {
			return false;
		}
		foreach ( array( $prod_base, $cat_base ) as $base ) {
			if ( '' !== $base && 0 === strpos( $have . '/', $base . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * Request path relative to the site root (no leading slash).
	 *
	 * @return string
	 */
	public static function request_path(): string {
		$uri       = (string) wp_parse_url( WPST_Request::uri( '' ), PHP_URL_PATH );
		$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$uri       = ltrim( rawurldecode( $uri ), '/' );
		if ( '' !== $home_path && 0 === strpos( $uri, $home_path . '/' ) ) {
			$uri = substr( $uri, strlen( $home_path ) + 1 );
		}
		return $uri;
	}

	/**
	 * Integer IDs from "1,2,3".
	 *
	 * @param string $raw List.
	 * @return int[]
	 */
	public static function ids( string $raw ): array {
		return array_values( array_filter( array_map( 'intval', explode( ',', WPST_SEO::id_list( $raw ) ) ) ) );
	}
}
