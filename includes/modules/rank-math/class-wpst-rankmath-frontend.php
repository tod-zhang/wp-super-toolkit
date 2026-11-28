<?php
/**
 * Rank Math SEO compatible Frontend Engine:
 * - Variable template engine (%title%, %sep%, %sitename%, etc.)
 * - <title>, meta description, robots, canonical, OpenGraph, Twitter Cards
 * - Unified JSON-LD Schema @graph (Organization, WebSite, WebPage, BreadcrumbList, Article, custom rank_math_schema_*)
 * - Breadcrumbs ([rank_math_breadcrumb])
 * - Image SEO (auto-missing alt/title) & External Link rel="nofollow"/target="_blank"
 *
 * Also powers `GET /wp-json/rankmath/v1/getHead?url=...` cleanly.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_RankMath_Frontend {

	/**
	 * Singleton reference for compat helpers.
	 *
	 * @var WPST_RankMath_Frontend|null
	 */
	private static ?WPST_RankMath_Frontend $instance = null;

	/**
	 * Meta repository.
	 *
	 * @var WPST_RankMath_Meta
	 */
	private WPST_RankMath_Meta $meta;

	/**
	 * Constructor.
	 *
	 * @param WPST_RankMath_Meta|null $meta Meta manager.
	 */
	public function __construct( ?WPST_RankMath_Meta $meta = null ) {
		$this->meta     = $meta ?? new WPST_RankMath_Meta();
		self::$instance = $this;
	}

	/**
	 * Return active instance.
	 *
	 * @return WPST_RankMath_Frontend
	 */
	public static function instance(): WPST_RankMath_Frontend {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook frontend head tags, title filter, breadcrumbs shortcode, and content SEO enhancers.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'pre_get_document_title', array( $this, 'filter_document_title' ), 20 );
		add_action( 'wp_head', array( $this, 'render_wp_head' ), 1 );
		remove_action( 'wp_head', 'rel_canonical' );

		add_shortcode( 'rank_math_breadcrumb', array( $this, 'shortcode_breadcrumb' ) );
		add_filter( 'the_content', array( $this, 'enhance_content_seo' ), 25 );
	}

	/**
	 * Replace Rank Math template variables (`%title%`, `%sep%`, `%sitename%`, etc.).
	 *
	 * @param string              $template Raw template string.
	 * @param WP_Post|object|null $object   Optional post or term object.
	 * @return string
	 */
	public function replace_vars( string $template, $object = null ): string {
		if ( '' === $template || ! str_contains( $template, '%' ) ) {
			return $template;
		}

		$settings = $this->meta->get_settings();
		$sitename = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : (string) get_option( 'blogname', 'WordPress' );
		$sitedesc = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'description' ) : (string) get_option( 'blogdescription', '' );
		$sep      = (string) ( $settings['title_separator'] ?? '-' );

		$title    = '';
		$excerpt  = '';
		$date     = '';
		$modified = '';
		$author   = '';
		$category = '';
		$pt_label = '';
		$term_nm  = '';
		$term_dsc = '';

		if ( is_object( $object ) ) {
			if ( isset( $object->ID ) ) {
				$title    = (string) ( $object->post_title ?? '' );
				$raw_ex   = ! empty( $object->post_excerpt ) ? (string) $object->post_excerpt : wp_trim_excerpt_safe( (string) ( $object->post_content ?? '' ) );
				$excerpt  = $raw_ex;
				$date     = ! empty( $object->post_date ) ? substr( (string) $object->post_date, 0, 10 ) : '';
				$modified = ! empty( $object->post_modified ) ? substr( (string) $object->post_modified, 0, 10 ) : '';
				$author   = function_exists( 'get_the_author_meta' ) ? (string) get_the_author_meta( 'display_name', (int) ( $object->post_author ?? 0 ) ) : '';
				$pt_label = ucfirst( (string) ( $object->post_type ?? 'post' ) );

				if ( function_exists( 'get_the_category' ) ) {
					$cats = get_the_category( (int) $object->ID );
					if ( is_array( $cats ) && ! empty( $cats ) ) {
						$category = (string) ( $cats[0]->name ?? '' );
					}
				}
			} elseif ( isset( $object->term_id ) ) {
				$term_nm  = (string) ( $object->name ?? '' );
				$term_dsc = strip_tags( (string) ( $object->description ?? '' ) );
				$title    = $term_nm;
			}
		}

		$map = array(
			'%title%'            => $title,
			'%sitename%'         => $sitename,
			'%sitedesc%'         => $sitedesc,
			'%sep%'              => $sep,
			'%excerpt%'          => $excerpt,
			'%excerpt_only%'     => $excerpt,
			'%category%'         => $category,
			'%primary_category%' => $category,
			'%date%'             => $date,
			'%modified%'         => $modified,
			'%name%'             => $author,
			'%currentyear%'      => gmdate( 'Y' ),
			'%currentmonth%'     => gmdate( 'm' ),
			'%pt_single%'        => $pt_label,
			'%pt_plural%'        => $pt_label,
			'%term%'             => $term_nm,
			'%term_description%' => $term_dsc,
		);

		$result = strtr( $template, $map );
		$result = (string) preg_replace( '/\s{2,}/', ' ', $result );
		return trim( $result, " \t\n\r\0\x0B" . $sep );
	}

	/**
	 * Resolve SEO data bundle for a given context (post, home, term, or 404).
	 *
	 * @param array<string, mixed> $ctx Context array (`type`, `post`, `term`, `url`).
	 * @return array<string, mixed>
	 */
	public function resolve_seo_data( array $ctx ): array {
		$settings = $this->meta->get_settings();
		$type     = (string) ( $ctx['type'] ?? 'home' );
		$post     = $ctx['post'] ?? null;
		$term     = $ctx['term'] ?? null;
		$url      = (string) ( $ctx['url'] ?? home_url( '/' ) );
		$sitename = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : (string) get_option( 'blogname', 'WordPress' );

		$title       = '';
		$description = '';
		$canonical   = $url;
		$robots      = is_array( $settings['default_robots'] ?? null ) ? $settings['default_robots'] : array( 'index' );
		$og_type     = 'website';
		$og_title    = '';
		$og_desc     = '';
		$og_image    = (string) ( $settings['default_og_image'] ?? '' );
		$tw_card     = 'summary_large_image';
		$tw_title    = '';
		$tw_desc     = '';
		$tw_image    = '';

		if ( 'post' === $type && is_object( $post ) ) {
			$pid     = (int) $post->ID;
			$og_type = 'page' === $post->post_type ? 'website' : 'article';
			$tpl     = 'page' === $post->post_type ? (string) $settings['page_title_tpl'] : (string) $settings['post_title_tpl'];

			$raw_title = (string) get_post_meta( $pid, 'rank_math_title', true );
			$title     = $this->replace_vars( '' !== $raw_title ? $raw_title : $tpl, $post );

			$raw_desc    = (string) get_post_meta( $pid, 'rank_math_description', true );
			$description = '' !== $raw_desc
				? $this->replace_vars( $raw_desc, $post )
				: wp_trim_excerpt_safe( ! empty( $post->post_excerpt ) ? (string) $post->post_excerpt : (string) ( $post->post_content ?? '' ) );

			$custom_can = (string) get_post_meta( $pid, 'rank_math_canonical_url', true );
			$canonical  = '' !== $custom_can ? $custom_can : get_permalink( $post );

			$post_robots = $this->meta->normalize_robots( get_post_meta( $pid, 'rank_math_robots', true ) );
			if ( ! empty( $post_robots ) ) {
				$robots = $post_robots;
			}

			$og_title = (string) get_post_meta( $pid, 'rank_math_facebook_title', true );
			$og_desc  = (string) get_post_meta( $pid, 'rank_math_facebook_description', true );
			$fb_img   = (string) get_post_meta( $pid, 'rank_math_facebook_image', true );

			if ( '' !== $fb_img ) {
				$og_image = $fb_img;
			} else {
				$thumb_id = (int) get_post_meta( $pid, '_thumbnail_id', true );
				if ( $thumb_id > 0 && function_exists( 'wp_get_attachment_url' ) ) {
					$thumb_url = wp_get_attachment_url( $thumb_id );
					if ( is_string( $thumb_url ) && '' !== $thumb_url ) {
						$og_image = $thumb_url;
					}
				}
			}

			$tw_card  = (string) get_post_meta( $pid, 'rank_math_twitter_card_type', true ) ?: 'summary_large_image';
			$tw_title = (string) get_post_meta( $pid, 'rank_math_twitter_title', true );
			$tw_desc  = (string) get_post_meta( $pid, 'rank_math_twitter_description', true );
			$tw_image = (string) get_post_meta( $pid, 'rank_math_twitter_image', true );
		} elseif ( 'term' === $type && is_object( $term ) ) {
			$tid       = (int) ( $term->term_id ?? 0 );
			$raw_title = function_exists( 'get_term_meta' ) ? (string) get_term_meta( $tid, 'rank_math_title', true ) : '';
			$title     = $this->replace_vars( '' !== $raw_title ? $raw_title : '%term% %sep% %sitename%', $term );
			$raw_desc  = function_exists( 'get_term_meta' ) ? (string) get_term_meta( $tid, 'rank_math_description', true ) : '';
			$description = '' !== $raw_desc ? $this->replace_vars( $raw_desc, $term ) : strip_tags( (string) ( $term->description ?? '' ) );
		} elseif ( '404' === $type ) {
			$title  = $this->replace_vars( '404 未找到页面 %sep% %sitename%' );
			$robots = array( 'noindex', 'follow' );
		} else {
			$title       = $this->replace_vars( (string) $settings['homepage_title'] );
			$description = $this->replace_vars( (string) $settings['homepage_description'] );
			$canonical   = home_url( '/' );
		}

		if ( ! in_array( 'nofollow', $robots, true ) && ! in_array( 'follow', $robots, true ) ) {
			$robots[] = 'follow';
		}

		$robots_str = implode( ', ', $robots );
		if ( in_array( 'index', $robots, true ) && ! in_array( 'nosnippet', $robots, true ) ) {
			$robots_str .= ', max-snippet:-1, max-video-preview:-1, max-image-preview:large';
		}

		// Apply Rank Math compatible filter hooks.
		if ( function_exists( 'apply_filters' ) ) {
			$title       = (string) apply_filters( 'rank_math/frontend/title', $title );
			$description = (string) apply_filters( 'rank_math/frontend/description', $description );
			$canonical   = (string) apply_filters( 'rank_math/frontend/canonical', $canonical );
			$robots_str  = (string) apply_filters( 'rank_math/frontend/robots', $robots_str );
		}

		return array(
			'type'        => $type,
			'post'        => $post,
			'title'       => $title,
			'description' => $description,
			'canonical'   => $canonical,
			'robots'      => $robots_str,
			'sitename'    => $sitename,
			'og_type'     => $og_type,
			'og_title'    => '' !== $og_title ? $this->replace_vars( $og_title, $post ) : $title,
			'og_desc'     => '' !== $og_desc ? $this->replace_vars( $og_desc, $post ) : $description,
			'og_image'    => $og_image,
			'tw_card'     => $tw_card,
			'tw_title'    => '' !== $tw_title ? $this->replace_vars( $tw_title, $post ) : ( '' !== $og_title ? $this->replace_vars( $og_title, $post ) : $title ),
			'tw_desc'     => '' !== $tw_desc ? $this->replace_vars( $tw_desc, $post ) : ( '' !== $og_desc ? $this->replace_vars( $og_desc, $post ) : $description ),
			'tw_image'    => '' !== $tw_image ? $tw_image : $og_image,
		);
	}

	/**
	 * Build JSON-LD Schema `@graph` array for a resolved SEO context.
	 *
	 * @param array<string, mixed> $seo Resolved SEO data from resolve_seo_data().
	 * @return array<string, mixed>
	 */
	public function build_schema_graph( array $seo ): array {
		$settings = $this->meta->get_settings();
		$site_url = trailingslashit( home_url( '/' ) );
		$org_name = ! empty( $settings['schema_org_name'] ) ? (string) $settings['schema_org_name'] : (string) $seo['sitename'];
		$org_type = (string) ( $settings['schema_org_type'] ?? 'Organization' );

		$graph = array();

		$org_node = array(
			'@type' => $org_type,
			'@id'   => $site_url . '#organization',
			'name'  => $org_name,
			'url'   => $site_url,
		);
		if ( ! empty( $settings['schema_org_logo'] ) ) {
			$org_node['logo'] = array(
				'@type' => 'ImageObject',
				'url'   => (string) $settings['schema_org_logo'],
			);
		}
		$graph[] = $org_node;

		$graph[] = array(
			'@type'           => 'WebSite',
			'@id'             => $site_url . '#website',
			'url'             => $site_url,
			'name'            => (string) $seo['sitename'],
			'publisher'       => array( '@id' => $site_url . '#organization' ),
			'potentialAction' => array(
				'@type'       => 'SearchAction',
				'target'      => $site_url . '?s={search_term_string}',
				'query-input' => 'required name=search_term_string',
			),
		);

		$page_url = (string) $seo['canonical'];
		$webpage  = array(
			'@type'      => 'WebPage',
			'@id'        => $page_url . '#webpage',
			'url'        => $page_url,
			'name'       => (string) $seo['title'],
			'isPartOf'   => array( '@id' => $site_url . '#website' ),
			'inLanguage' => function_exists( 'get_bloginfo' ) ? ( (string) get_bloginfo( 'language' ) ?: 'zh-CN' ) : 'zh-CN',
		);

		$post = $seo['post'] ?? null;
		if ( 'post' === $seo['type'] && is_object( $post ) ) {
			$pid    = (int) $post->ID;
			$pub_ts = strtotime( (string) ( $post->post_date_gmt ?: $post->post_date ) );
			$mod_ts = strtotime( (string) ( $post->post_modified_gmt ?: $post->post_modified ) );
			if ( $pub_ts ) {
				$webpage['datePublished'] = gmdate( 'c', $pub_ts );
			}
			if ( $mod_ts ) {
				$webpage['dateModified'] = gmdate( 'c', $mod_ts );
			}
			$graph[] = $webpage;

			// BreadcrumbList node.
			$crumbs = $this->get_breadcrumb_items( $post );
			if ( ! empty( $crumbs ) ) {
				$list_items = array();
				foreach ( $crumbs as $idx => $c ) {
					$item_node = array(
						'@type'    => 'ListItem',
						'position' => $idx + 1,
						'name'     => (string) $c[0],
					);
					if ( ! empty( $c[1] ) ) {
						$item_node['item'] = (string) $c[1];
					}
					$list_items[] = $item_node;
				}
				$graph[] = array(
					'@type'           => 'BreadcrumbList',
					'@id'             => $page_url . '#breadcrumb',
					'itemListElement' => $list_items,
				);
			}

			$snippet_type = (string) get_post_meta( $pid, 'rank_math_rich_snippet', true );
			if ( 'off' !== $snippet_type ) {
				$custom_schemas = $this->meta->get_post_schemas( $pid );
				if ( ! empty( $custom_schemas ) ) {
					foreach ( $custom_schemas as $sc ) {
						unset( $sc['metadata'] );
						$graph[] = $sc;
					}
				} elseif ( 'page' !== $post->post_type ) {
					$article_type = (string) get_post_meta( $pid, 'rank_math_snippet_article_type', true );
					if ( '' === $article_type ) {
						$article_type = 'blogposting' === $snippet_type ? 'BlogPosting' : ( 'newsarticle' === $snippet_type ? 'NewsArticle' : 'Article' );
					}
					$article = array(
						'@type'            => $article_type,
						'@id'              => $page_url . '#article',
						'headline'         => (string) $post->post_title,
						'description'      => (string) $seo['description'],
						'datePublished'    => $pub_ts ? gmdate( 'c', $pub_ts ) : '',
						'dateModified'     => $mod_ts ? gmdate( 'c', $mod_ts ) : '',
						'mainEntityOfPage' => array( '@id' => $page_url . '#webpage' ),
						'publisher'        => array( '@id' => $site_url . '#organization' ),
					);
					if ( ! empty( $seo['og_image'] ) ) {
						$article['image'] = array(
							'@type' => 'ImageObject',
							'url'   => (string) $seo['og_image'],
						);
					}
					$graph[] = $article;
				}
			}
		} else {
			$graph[] = $webpage;
		}

		$payload = array(
			'@context' => 'https://schema.org',
			'@graph'   => $graph,
		);

		if ( function_exists( 'apply_filters' ) ) {
			$payload = (array) apply_filters( 'rank_math/json_ld', $payload, $this );
		}

		return $payload;
	}

	/**
	 * Render complete `<head>` SEO HTML block (used by both live `wp_head` and `/rankmath/v1/getHead`).
	 *
	 * @param array<string, mixed> $ctx           Resolved page context.
	 * @param bool                 $include_title Include `<title>` tag (true for `getHead`, false for `wp_head` since WP prints `<title>` via `pre_get_document_title`).
	 * @return string
	 */
	public function build_head_for_context( array $ctx, bool $include_title = true ): string {
		$seo   = $this->resolve_seo_data( $ctx );
		$lines = array();
		$lines[] = '<!-- Search Engine Optimization by WP Super Toolkit (Rank Math Compatible) -->';

		if ( $include_title && '' !== $seo['title'] ) {
			$lines[] = '<title>' . esc_html( (string) $seo['title'] ) . '</title>';
		}
		if ( '' !== $seo['description'] ) {
			$lines[] = '<meta name="description" content="' . esc_attr( (string) $seo['description'] ) . '" />';
		}
		if ( '' !== $seo['robots'] ) {
			$lines[] = '<meta name="robots" content="' . esc_attr( (string) $seo['robots'] ) . '" />';
		}
		if ( '' !== $seo['canonical'] && ! str_contains( (string) $seo['robots'], 'noindex' ) ) {
			$lines[] = '<link rel="canonical" href="' . esc_url( (string) $seo['canonical'] ) . '" />';
		}

		// Open Graph tags.
		$locale  = function_exists( 'get_locale' ) ? (string) get_locale() : 'zh_CN';
		$lines[] = '<meta property="og:locale" content="' . esc_attr( $locale ) . '" />';
		$lines[] = '<meta property="og:type" content="' . esc_attr( (string) $seo['og_type'] ) . '" />';
		$lines[] = '<meta property="og:title" content="' . esc_attr( (string) $seo['og_title'] ) . '" />';
		if ( '' !== $seo['og_desc'] ) {
			$lines[] = '<meta property="og:description" content="' . esc_attr( (string) $seo['og_desc'] ) . '" />';
		}
		$lines[] = '<meta property="og:url" content="' . esc_url( (string) $seo['canonical'] ) . '" />';
		$lines[] = '<meta property="og:site_name" content="' . esc_attr( (string) $seo['sitename'] ) . '" />';
		if ( '' !== $seo['og_image'] ) {
			$lines[] = '<meta property="og:image" content="' . esc_url( (string) $seo['og_image'] ) . '" />';
		}

		if ( 'post' === $seo['type'] && is_object( $seo['post'] ) ) {
			$pub_ts = strtotime( (string) ( $seo['post']->post_date_gmt ?: $seo['post']->post_date ) );
			$mod_ts = strtotime( (string) ( $seo['post']->post_modified_gmt ?: $seo['post']->post_modified ) );
			if ( $pub_ts ) {
				$lines[] = '<meta property="article:published_time" content="' . esc_attr( gmdate( 'c', $pub_ts ) ) . '" />';
			}
			if ( $mod_ts ) {
				$lines[] = '<meta property="article:modified_time" content="' . esc_attr( gmdate( 'c', $mod_ts ) ) . '" />';
				$lines[] = '<meta property="og:updated_time" content="' . esc_attr( gmdate( 'c', $mod_ts ) ) . '" />';
			}
		}

		// Twitter / X Card tags.
		$lines[] = '<meta name="twitter:card" content="' . esc_attr( (string) $seo['tw_card'] ) . '" />';
		$lines[] = '<meta name="twitter:title" content="' . esc_attr( (string) $seo['tw_title'] ) . '" />';
		if ( '' !== $seo['tw_desc'] ) {
			$lines[] = '<meta name="twitter:description" content="' . esc_attr( (string) $seo['tw_desc'] ) . '" />';
		}
		if ( '' !== $seo['tw_image'] ) {
			$lines[] = '<meta name="twitter:image" content="' . esc_url( (string) $seo['tw_image'] ) . '" />';
		}

		// Schema JSON-LD @graph.
		$schema  = $this->build_schema_graph( $seo );
		$lines[] = '<script type="application/ld+json" class="rank-math-schema">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>';
		$lines[] = '<!-- /WP Super Toolkit SEO -->';

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Resolve any internal site URL into its complete `<head>` HTML string for `/rankmath/v1/getHead`.
	 *
	 * @param string $url Target internal URL.
	 * @return string
	 */
	public function build_head_for_url( string $url ): string {
		$path = (string) ( parse_url( $url, PHP_URL_PATH ) ?? '/' );
		$trim = trim( $path, '/' );

		if ( '' === $trim ) {
			return $this->build_head_for_context(
				array(
					'type' => 'home',
					'url'  => home_url( '/' ),
				),
				true
			);
		}

		// 1. Try WordPress url_to_postid().
		$post_id = function_exists( 'url_to_postid' ) ? (int) url_to_postid( $url ) : 0;

		// 2. Fallback slug lookup directly in $wpdb->posts.
		if ( $post_id <= 0 ) {
			global $wpdb;
			$segments = explode( '/', $trim );
			$slug     = sanitize_title_safe( (string) end( $segments ) );
			if ( '' !== $slug ) {
				$found = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' LIMIT 1",
						$slug
					)
				);
				if ( $found ) {
					$post_id = (int) $found;
				}
			}
		}

		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			if ( $post ) {
				return $this->build_head_for_context(
					array(
						'type' => 'post',
						'post' => $post,
						'url'  => get_permalink( $post ),
					),
					true
				);
			}
		}

		// 3. Fallback taxonomy term check.
		if ( function_exists( 'get_term_by' ) ) {
			$segments = explode( '/', $trim );
			$slug     = (string) end( $segments );
			foreach ( array( 'category', 'post_tag' ) as $tax ) {
				$term = get_term_by( 'slug', $slug, $tax );
				if ( is_object( $term ) ) {
					return $this->build_head_for_context(
						array(
							'type' => 'term',
							'term' => $term,
							'url'  => $url,
						),
						true
					);
				}
			}
		}

		return $this->build_head_for_context(
			array(
				'type' => '404',
				'url'  => $url,
			),
			true
		);
	}

	/**
	 * Build current WordPress request context.
	 *
	 * @return array<string, mixed>
	 */
	private function get_current_context(): array {
		if ( function_exists( 'is_404' ) && is_404() ) {
			return array( 'type' => '404', 'url' => home_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		}
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$post = get_post();
			if ( $post ) {
				return array( 'type' => 'post', 'post' => $post, 'url' => get_permalink( $post ) );
			}
		}
		if ( function_exists( 'get_queried_object' ) ) {
			$obj = get_queried_object();
			if ( is_object( $obj ) && isset( $obj->term_id ) ) {
				return array( 'type' => 'term', 'term' => $obj, 'url' => home_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
			}
		}
		return array( 'type' => 'home', 'url' => home_url( '/' ) );
	}

	/**
	 * Filter `pre_get_document_title` to output SEO title.
	 *
	 * @param string $title Current title.
	 * @return string
	 */
	public function filter_document_title( string $title ): string {
		$seo = $this->resolve_seo_data( $this->get_current_context() );
		return '' !== $seo['title'] ? (string) $seo['title'] : $title;
	}

	/**
	 * Output SEO meta, OG, Twitter, and Schema tags inside `wp_head`.
	 *
	 * @return void
	 */
	public function render_wp_head(): void {
		echo $this->build_head_for_context( $this->get_current_context(), false );
	}

	/**
	 * Compute breadcrumb items `[ [label, url], ... ]`.
	 *
	 * @param WP_Post|object|null $post Optional post object.
	 * @return array<int, array{0: string, 1: string}>
	 */
	public function get_breadcrumb_items( $post = null ): array {
		$settings = $this->meta->get_settings();
		$bc_cfg   = array(
			'separator' => (string) ( $settings['breadcrumb_sep'] ?? '»' ),
			'homepage'  => (string) ( $settings['breadcrumb_home'] ?? __( '首页', 'wp-super-toolkit' ) ),
		);
		if ( function_exists( 'apply_filters' ) ) {
			$bc_cfg = (array) apply_filters( 'rank_math/breadcrumb/settings', $bc_cfg );
		}

		$items = array(
			array( (string) $bc_cfg['homepage'], home_url( '/' ) ),
		);

		$post = $post ?? get_post();
		if ( is_object( $post ) && ! empty( $post->ID ) ) {
			if ( 'post' === $post->post_type && function_exists( 'get_the_category' ) ) {
				$cats = get_the_category( (int) $post->ID );
				if ( is_array( $cats ) && ! empty( $cats ) ) {
					$cat     = $cats[0];
					$cat_url = function_exists( 'get_category_link' ) ? (string) get_category_link( $cat ) : '';
					$items[] = array( (string) $cat->name, $cat_url );
				}
			}
			$custom_label = (string) get_post_meta( (int) $post->ID, 'rank_math_breadcrumb_title', true );
			$items[]      = array( '' !== $custom_label ? $custom_label : (string) $post->post_title, '' );
		}

		if ( function_exists( 'apply_filters' ) ) {
			$items = (array) apply_filters( 'rank_math/frontend/breadcrumb/items', $items, $this );
		}

		return $items;
	}

	/**
	 * Render Rank Math-compatible breadcrumb HTML.
	 *
	 * @param WP_Post|object|null $post Optional post override.
	 * @return string
	 */
	public function get_breadcrumbs_html( $post = null ): string {
		$settings = $this->meta->get_settings();
		if ( empty( $settings['breadcrumbs_enabled'] ) ) {
			return '';
		}
		$sep   = (string) ( $settings['breadcrumb_sep'] ?? '»' );
		$items = $this->get_breadcrumb_items( $post );
		if ( empty( $items ) ) {
			return '';
		}

		$parts = array();
		foreach ( $items as $idx => $item ) {
			$label = esc_html( (string) ( $item[0] ?? '' ) );
			$url   = (string) ( $item[1] ?? '' );
			if ( '' !== $url && $idx < count( $items ) - 1 ) {
				$parts[] = '<a href="' . esc_url( $url ) . '">' . $label . '</a>';
			} else {
				$parts[] = '<span class="last">' . $label . '</span>';
			}
		}

		$sep_html = ' <span class="separator">' . esc_html( $sep ) . '</span> ';
		return '<nav aria-label="breadcrumbs" class="rank-math-breadcrumb"><p>' . implode( $sep_html, $parts ) . '</p></nav>';
	}

	/**
	 * Shortcode `[rank_math_breadcrumb]`.
	 *
	 * @return string
	 */
	public function shortcode_breadcrumb(): string {
		return $this->get_breadcrumbs_html();
	}

	/**
	 * Enhance post HTML content with Image SEO (auto-missing alt/title) and external link controls.
	 *
	 * @param string              $content HTML content.
	 * @param WP_Post|object|null $post    Optional post override.
	 * @return string
	 */
	public function enhance_content_seo( string $content, $post = null ): string {
		if ( '' === $content ) {
			return $content;
		}
		$settings   = $this->meta->get_settings();
		$post       = $post ?? get_post();
		$post_title = is_object( $post ) ? (string) ( $post->post_title ?? '' ) : '';

		// 1. Image SEO: auto-fill missing alt / title attributes.
		if ( ( ! empty( $settings['image_auto_alt'] ) || ! empty( $settings['image_auto_title'] ) ) && stripos( $content, '<img' ) !== false ) {
			$auto_alt   = ! empty( $settings['image_auto_alt'] );
			$auto_title = ! empty( $settings['image_auto_title'] );

			$content = (string) preg_replace_callback(
				'#<img\b[^>]*>#i',
				static function ( array $m ) use ( $auto_alt, $auto_title, $post_title ): string {
					$tag  = $m[0];
					$name = $post_title;
					if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $tag, $sm ) ) {
						$base = pathinfo( (string) parse_url( $sm[1], PHP_URL_PATH ), PATHINFO_FILENAME );
						$base = trim( (string) preg_replace( '/[-_]+/', ' ', $base ) );
						if ( '' !== $base ) {
							$name = $base;
						}
					}
					if ( '' === $name ) {
						return $tag;
					}

					if ( $auto_alt && ( ! preg_match( '/\balt=/i', $tag ) || preg_match( '/\balt=["\']\s*["\']/i', $tag ) ) ) {
						$tag = (string) preg_replace( '/\s*\balt=["\']\s*["\']/i', '', $tag );
						$tag = (string) preg_replace( '#\s*/?>$#', ' alt="' . esc_attr( $name ) . '"$0', $tag, 1 );
					}
					if ( $auto_title && ! preg_match( '/\btitle=/i', $tag ) ) {
						$tag = (string) preg_replace( '#\s*/?>$#', ' title="' . esc_attr( $name ) . '"$0', $tag, 1 );
					}
					return $tag;
				},
				$content
			);
		}

		// 2. External link rel="nofollow" and target="_blank".
		if ( ( ! empty( $settings['ext_links_nofollow'] ) || ! empty( $settings['ext_links_new_tab'] ) ) && stripos( $content, '<a' ) !== false ) {
			$site_host = strtolower( (string) ( parse_url( home_url(), PHP_URL_HOST ) ?? '' ) );
			$whitelist = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', (string) ( $settings['ext_links_whitelist'] ?? '' ) ) ?: array() ) );
			$nofollow  = ! empty( $settings['ext_links_nofollow'] );
			$new_tab   = ! empty( $settings['ext_links_new_tab'] );

			$content = (string) preg_replace_callback(
				'#<a\b[^>]*\bhref=["\'](https?://[^"\']+)["\'][^>]*>#i',
				static function ( array $m ) use ( $site_host, $whitelist, $nofollow, $new_tab ): string {
					$tag  = $m[0];
					$host = strtolower( (string) ( parse_url( $m[1], PHP_URL_HOST ) ?? '' ) );
					if ( '' === $host || $host === $site_host ) {
						return $tag;
					}
					foreach ( $whitelist as $w ) {
						if ( '' !== $w && str_contains( $host, strtolower( $w ) ) ) {
							return $tag;
						}
					}
					if ( $new_tab && stripos( $tag, 'target=' ) === false ) {
						$tag = (string) preg_replace( '#>$#', ' target="_blank">', $tag, 1 );
					}
					if ( $nofollow ) {
						if ( preg_match( '/\brel=["\']([^"\']*)["\']/i', $tag, $rm ) ) {
							$rels = array_filter( preg_split( '/\s+/', $rm[1] ) ?: array() );
							foreach ( array( 'nofollow', 'noopener' ) as $add ) {
								if ( ! in_array( $add, $rels, true ) ) {
									$rels[] = $add;
								}
							}
							$tag = str_replace( $rm[0], 'rel="' . esc_attr( implode( ' ', $rels ) ) . '"', $tag );
						} else {
							$tag = (string) preg_replace( '#>$#', ' rel="nofollow noopener">', $tag, 1 );
						}
					}
					return $tag;
				},
				$content
			);
		}

		return $content;
	}
}

/**
 * Lightweight excerpt trimmer safe both inside WordPress and standalone tests.
 *
 * @param string $content Raw content.
 * @param int    $length  Max characters.
 * @return string
 */
function wp_trim_excerpt_safe( string $content, int $length = 160 ): string {
	$text = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $content ) ) );
	if ( mb_strlen( $text ) <= $length ) {
		return $text;
	}
	return rtrim( mb_substr( $text, 0, $length ) ) . '...';
}

/**
 * Lightweight slug sanitizer safe in standalone tests.
 *
 * @param string $str Raw slug.
 * @return string
 */
function sanitize_title_safe( string $str ): string {
	if ( function_exists( 'sanitize_title' ) ) {
		return sanitize_title( $str );
	}
	return strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $str ), '-' ) );
}
