<?php
/**
 * Basic SEO: titles & meta, robots, canonical, Open Graph / Twitter cards,
 * webmaster verification and primary category.
 *
 * Reads and writes Rank Math's own `rank_math_*` post/term meta and imports
 * Rank Math's global options, so switching from Rank Math keeps every title,
 * description and robots setting as it was. Nothing is copied or migrated.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO {

	public const OPTION = 'wpst_seo_settings';

	/**
	 * Post/term meta keys shared with Rank Math.
	 */
	public const META_KEYS = array(
		'rank_math_title',
		'rank_math_description',
		'rank_math_robots',
		'rank_math_canonical_url',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_facebook_image',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
		'rank_math_twitter_image',
		'rank_math_twitter_card_type',
		'rank_math_twitter_use_facebook',
	);

	/**
	 * Fields of one Local SEO branch (LocalBusiness linked to the organization).
	 */
	public const BRANCH_FIELDS = array( 'name', 'id', 'type', 'url', 'phone', 'street', 'locality', 'region', 'postal', 'country', 'geo', 'area', 'hours' );

	/**
	 * Webmaster verification services: setting key => meta name.
	 */
	public const VERIFY = array(
		'google'    => 'google-site-verification',
		'bing'      => 'msvalidate.01',
		'baidu'     => 'baidu-site-verification',
		'yandex'    => 'yandex-verification',
		'so360'     => '360-site-verification',
		'sogou'     => 'sogou_site_verification',
		'shenma'    => 'shenma-site-verification',
		'naver'     => 'naver-site-verification',
		'pinterest' => 'p:domain_verify',
		'norton'    => 'norton-safeweb-site-verification',
	);

	/**
	 * Cached merged settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $settings = null;

	/**
	 * Resolved data for the current request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $current = null;

	/**
	 * Default settings. Per-type templates are filled in by get_settings().
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'separator'                => '-',
			'og_default_image'         => '',
			'twitter_card_type'        => 'summary_large_image',
			'facebook_url'             => '',
			'facebook_author'          => '',
			'facebook_admins'          => '',
			'facebook_app_id'          => '',
			'twitter_username'         => '',
			'social_profiles'          => '',
			// Low-risk robots rules (on).
			'noindex_search'           => true,
			'noindex_empty_tax'        => true,
			'noindex_date'             => true,
			'noindex_password'         => true,
			'advanced_robots'          => true,
			'canonical'                => true,
			// May remove pages from search (off).
			'noindex_author'           => false,
			'noindex_paged'            => false,
			'disable_author_archives'  => false,
			'disable_date_archives'    => false,
			'verify_custom'            => '',
			// Sitemap (core wp-sitemap.xml, extended).
			'sitemap'                  => true,
			'sitemap_users'            => false,
			'sitemap_exclude_ids'      => '',
			'sitemap_exclude_terms'    => '',
			// HTML sitemap for visitors ([wpst_html_sitemap] on the page below; 0 = create one).
			'html_sitemap'             => true,
			'html_sitemap_page'        => 0,
			// robots.txt (virtual; empty keeps WordPress' default).
			'robots_txt'               => '',
			// Links.
			'strip_category_base'      => false,
			'attachment_redirect'      => true,
			'attachment_redirect_url'  => '',
			'nofollow_external'        => false,
			'nofollow_image'           => false,
			'new_window_external'      => true,
			'nofollow_exclude_domains' => '',
			// Images.
			'img_alt'                  => false,
			'img_alt_format'           => '%filename%',
			'img_title'                => false,
			'img_title_format'         => '%title% %count(title)%',
			// WooCommerce.
			'wc_remove_product_base'   => false,
			'wc_remove_category_base'  => false,
			'wc_remove_parent_slugs'   => false,
			'wc_noindex_hidden'        => true,
			'wc_remove_generator'      => true,
			'wc_brand_taxonomy'        => '',
			'wc_brand_default'         => '',
			'wc_gtin_type'             => 'gtin',
			// Structured data and Local SEO (homepage Organization / Person + WebSite).
			'schema'                   => true,
			'schema_article_type'      => 'BlogPosting',
			'local_type'               => 'Organization',
			'local_business_type'      => 'Organization',
			'local_name'               => '',
			'local_alt_name'           => '',
			'local_logo'               => '',
			'local_url'                => '',
			'local_email'              => '',
			'local_phone'              => '',
			'local_street'             => '',
			'local_locality'           => '',
			'local_region'             => '',
			'local_postal'             => '',
			'local_country'            => '',
			'local_address_format'     => '{address} {locality}, {region} {postalcode}',
			'local_hours'              => '',
			'local_phones'             => '',
			'local_price_range'        => '',
			'local_geo'                => '',
			'local_legal_name'         => '',
			'local_alt_names'          => '',
			'local_tax_id'             => '',
			'local_tax_id_label'       => '',
			'local_founding_date'      => '',
			'local_description'        => '',
			'local_slogan'             => '',
			'local_area_served'        => '',
			'local_contact_type'       => '',
			'local_contact_phone'      => '',
			'local_contact_option'     => '',
			'local_contact_languages'  => '',
			'local_contact_area'       => '',
			'local_contact_hours'      => '',
			'local_branches'           => '',
			'local_about_page'         => 0,
			'local_contact_page'       => 0,
			// Breadcrumbs (rank_math_the_breadcrumbs(), [rank_math_breadcrumb], [wpst_breadcrumb]).
			'breadcrumbs'              => false,
			'breadcrumbs_schema'       => true,
			'breadcrumbs_separator'    => '-',
			'breadcrumbs_home'         => true,
			'breadcrumbs_home_label'   => 'Home',
			'breadcrumbs_home_link'    => '',
			'breadcrumbs_prefix'       => '',
			'breadcrumbs_archive_format' => 'Archives for %s',
			'breadcrumbs_search_format' => 'Results for %s',
			'breadcrumbs_404_label'    => '404 Error: page not found',
			'breadcrumbs_ancestors'    => false,
			'breadcrumbs_hide_title'   => false,
			'breadcrumbs_hide_taxonomy' => false,
			'breadcrumbs_blog_page'    => false,
			'imported_at'              => 0,
			'import_version'           => 0,
		);
	}

	/**
	 * Settings merged with defaults and per-type template defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		if ( null !== $this->settings ) {
			return $this->settings;
		}
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$fresh          = self::has_rank_math_settings() ? array() : self::fresh_site_defaults();
		$this->settings = array_merge( self::defaults(), self::template_defaults(), $fresh, $saved );
		return $this->settings;
	}

	/**
	 * Whether Rank Math left global settings on this site (imported or importable).
	 *
	 * @return bool
	 */
	public static function has_rank_math_settings(): bool {
		$titles = get_option( 'rank-math-options-titles', array() );
		return is_array( $titles ) && ! empty( $titles );
	}

	/**
	 * Types in the sitemap by default on sites without Rank Math settings.
	 */
	public const FRESH_SITEMAP_TYPES = array(
		'pt'  => array( 'post', 'page', 'product' ),
		'tax' => array( 'category', 'product_cat' ),
	);

	/**
	 * Whether a post type / taxonomy with no saved sitemap switch is in the sitemap.
	 *
	 * @param string $kind 'pt' or 'tax'.
	 * @param string $slug Post type or taxonomy.
	 * @return bool
	 */
	public static function sitemap_default( string $kind, string $slug ): bool {
		return self::has_rank_math_settings() || in_array( $slug, self::FRESH_SITEMAP_TYPES[ $kind ] ?? array(), true );
	}

	/**
	 * Fresh-site defaults (no Rank Math settings): only posts, pages, products, categories and
	 * product categories are in the sitemap; tags, product tags / shipping classes, brands,
	 * content blocks and sliders are also noindex.
	 *
	 * @return array<string, bool>
	 */
	public static function fresh_site_defaults(): array {
		$pts   = array( 'content_block', 'content-block', 'content_blocks', 'cms_block', 'blocks', 'slider', 'sliders' );
		$taxes = array( 'post_tag', 'product_tag', 'product_shipping_class', 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand', 'brand', 'brands' );
		$match = static function ( string $slug, string $label ): bool {
			foreach ( array( $slug, $label ) as $name ) {
				$name = strtolower( trim( (string) preg_replace( '/[\s\-]+/', '_', $name ) ) );
				if ( preg_match( '/^(content_blocks?|sliders?|brands?|product_brands?)$/', $name ) ) {
					return true;
				}
			}
			return false;
		};
		foreach ( self::public_post_types() as $slug => $label ) {
			if ( $match( (string) $slug, (string) $label ) ) {
				$pts[] = (string) $slug;
			}
		}
		foreach ( self::public_taxonomies() as $slug => $label ) {
			if ( $match( (string) $slug, (string) $label ) ) {
				$taxes[] = (string) $slug;
			}
		}
		$out = array();
		foreach ( array_unique( $pts ) as $pt ) {
			$out[ 'noindex_pt_' . $pt ] = true;
			$out[ 'sitemap_pt_' . $pt ] = false;
		}
		foreach ( array_unique( $taxes ) as $tax ) {
			$out[ 'noindex_tax_' . $tax ] = true;
			$out[ 'sitemap_tax_' . $tax ] = false;
		}
		foreach ( array_keys( self::public_post_types() ) as $pt ) {
			$out[ 'sitemap_pt_' . $pt ] = self::sitemap_default( 'pt', (string) $pt ) && empty( $out[ 'noindex_pt_' . $pt ] );
		}
		foreach ( array_keys( self::public_taxonomies() ) as $tax ) {
			$out[ 'sitemap_tax_' . $tax ] = self::sitemap_default( 'tax', (string) $tax ) && empty( $out[ 'noindex_tax_' . $tax ] );
		}
		return $out;
	}

	/**
	 * Forget cached settings (after save/import).
	 *
	 * @return void
	 */
	public function flush_settings(): void {
		$this->settings = null;
		$this->current  = null;
	}

	/**
	 * Template keys: home, pt_{post type}, tax_{taxonomy}, author, date, search, 404.
	 *
	 * @return array<string, string> key => label
	 */
	public static function template_groups(): array {
		$groups = array( 'home' => '首页' );
		foreach ( self::public_post_types() as $pt => $label ) {
			$groups[ 'pt_' . $pt ] = $label;
		}
		foreach ( self::public_taxonomies() as $tax => $label ) {
			$groups[ 'tax_' . $tax ] = $label;
		}
		$groups['author'] = '作者归档';
		$groups['date']   = '日期归档';
		$groups['search'] = '搜索结果';
		$groups['404']    = '404 页';
		return $groups;
	}

	/**
	 * A random real object of a template group, for the admin search-result preview.
	 *
	 * Returns array( 'label' => object name, 'link' => full URL, 'url' => Google-style
	 * breadcrumb, 'vars' => %var% => value ), or an empty array when the site has nothing
	 * of that kind (the preview then falls back to its built-in sample). %sep%, %sitename%
	 * and %sitedesc% are left to the page, which updates them live.
	 *
	 * @param string $key Template group key (home, pt_post, tax_category, author, ...).
	 * @return array<string, mixed>
	 */
	public function preview_sample( string $key ): array {
		if ( ! isset( self::template_groups()[ $key ] ) ) {
			return array();
		}
		$real = $this->real_preview_sample( $key );
		return ! empty( $real ) ? $real : $this->placeholder_preview_sample( $key );
	}

	/**
	 * Neutral stand-in when the site has nothing of this kind yet: generic wording
	 * (no other site's content) and this site's own URL shape for the type.
	 *
	 * @param string $key Template group key.
	 * @return array<string, mixed>
	 */
	public function placeholder_preview_sample( string $key ): array {
		$home   = function_exists( 'home_url' ) ? rtrim( (string) home_url( '/' ), '/' ) : '';
		$groups = self::template_groups();
		$label  = (string) ( $groups[ $key ] ?? '' );
		$ctx    = array(
			'title'            => '示例' . $label . '标题',
			'excerpt'          => '这里会显示' . $label . '的摘要；还没有内容时用这段文字代替。',
			'category'         => '示例分类',
			'categories'       => '示例分类',
			'tag'              => '示例标签',
			'tags'             => '示例标签',
			'term'             => '示例' . $label,
			'term_description' => '这里会显示' . $label . '的描述。',
			'name'             => '示例作者',
			'date'             => 'date' !== $key ? self::format_date( time() ) : ( function_exists( 'date_i18n' ) ? (string) date_i18n( 'F Y', time() ) : gmdate( 'F Y' ) ),
			'modified'         => self::format_date( time() ),
			'search_query'     => '关键词',
		);
		$path = '';
		if ( 0 === strpos( $key, 'pt_' ) ) {
			$pt   = substr( $key, 3 );
			$obj  = function_exists( 'get_post_type_object' ) ? get_post_type_object( $pt ) : null;
			$base = 'post' === $pt || 'page' === $pt ? '' : ( is_object( $obj ) && ! empty( $obj->rewrite['slug'] ) ? (string) $obj->rewrite['slug'] : $pt );
			$path = ltrim( $base . '/sample-' . $pt, '/' );
		} elseif ( 0 === strpos( $key, 'tax_' ) ) {
			$tax  = substr( $key, 4 );
			$obj  = function_exists( 'get_taxonomy' ) ? get_taxonomy( $tax ) : null;
			$base = is_object( $obj ) && ! empty( $obj->rewrite['slug'] ) ? (string) $obj->rewrite['slug'] : ( 'post_tag' === $tax ? 'tag' : $tax );
			$path = $base . '/sample';
		} elseif ( 'author' === $key ) {
			$path = 'author/sample';
		} elseif ( 'date' === $key ) {
			$path = gmdate( 'Y/m' );
		} elseif ( 'search' === $key ) {
			$path = '?s=' . $ctx['search_query'];
		}
		$link = $home . '/' . $path;
		return array(
			'label'  => '',
			'link'   => '',
			'sample' => true,
			'url'    => self::serp_breadcrumb( $link ),
			'vars'   => $this->preview_vars( $ctx ),
		);
	}

	/**
	 * Every supported %var% rendered for a context (sep / sitename / sitedesc are left to the page).
	 *
	 * @param array $ctx Context.
	 * @return array<string, string>
	 */
	private function preview_vars( array $ctx ): array {
		$vars = array();
		foreach ( self::supported_vars() as $var ) {
			if ( in_array( $var, array( 'sep', 'sitename', 'sitedesc', 'customfield', 'customterm' ), true ) ) {
				continue;
			}
			$vars[ '%' . $var . '%' ] = $this->replace_vars( '%' . $var . '%', $ctx );
		}
		return $vars;
	}

	/**
	 * A random real object of a template group, or an empty array.
	 *
	 * @param string $key Template group key.
	 * @return array<string, mixed>
	 */
	private function real_preview_sample( string $key ): array {
		$pick = static function ( array $list ) {
			return empty( $list ) ? null : $list[ array_rand( $list ) ];
		};
		$home  = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$ctx   = array();
		$label = '';
		$link  = '';

		if ( 'home' === $key ) {
			$label = '首页';
			$link  = $home;
		} elseif ( 0 === strpos( $key, 'pt_' ) || 'date' === $key || 'search' === $key ) {
			if ( ! function_exists( 'get_posts' ) ) {
				return array();
			}
			$ids  = get_posts(
				array(
					'post_type'        => 0 === strpos( $key, 'pt_' ) ? substr( $key, 3 ) : 'post',
					'post_status'      => 'publish',
					'has_password'     => false,
					'numberposts'      => 50,
					'orderby'          => 'date',
					'order'            => 'DESC',
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
			$post = get_post( (int) $pick( array_values( (array) $ids ) ) );
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				return array();
			}
			if ( 0 === strpos( $key, 'pt_' ) ) {
				$ctx   = $this->post_context( $post );
				$label = (string) $ctx['title'];
				$link  = (string) get_permalink( $post );
			} elseif ( 'date' === $key ) {
				$ts = (int) strtotime( (string) ( $post->post_date ?? '' ) );
				if ( $ts <= 0 ) {
					return array();
				}
				$ctx['date'] = function_exists( 'date_i18n' ) ? (string) date_i18n( 'F Y', $ts ) : gmdate( 'F Y', $ts );
				$label       = $ctx['date'];
				$link        = function_exists( 'get_month_link' ) ? (string) get_month_link( (int) gmdate( 'Y', $ts ), (int) gmdate( 'n', $ts ) ) : $home;
			} else {
				// A real word people could search for: one of the post's terms, else the start of its title.
				$words = array();
				foreach ( array( 'post_tag', 'category' ) as $tax ) {
					foreach ( function_exists( 'get_the_terms' ) ? (array) get_the_terms( (int) $post->ID, $tax ) : array() as $t ) {
						if ( is_object( $t ) && ! in_array( (string) $t->slug, array( 'uncategorized', '' ), true ) ) {
							$words[] = html_entity_decode( (string) $t->name, ENT_QUOTES, 'UTF-8' );
						}
					}
				}
				$query = (string) $pick( $words );
				if ( '' === $query ) {
					$title = trim( html_entity_decode( (string) ( $post->post_title ?? '' ), ENT_QUOTES, 'UTF-8' ) );
					$query = self::is_chinese_site() || preg_match( '/\p{Han}/u', $title ) ? mb_substr( $title, 0, 4 ) : implode( ' ', array_slice( preg_split( '/\s+/', $title ) ?: array(), 0, 2 ) );
				}
				if ( '' === $query ) {
					return array();
				}
				$ctx['search_query'] = $query;
				$label               = '搜索「' . $query . '」';
				$link                = function_exists( 'get_search_link' ) ? (string) get_search_link( $query ) : $home . '?s=' . rawurlencode( $query );
			}
		} elseif ( 0 === strpos( $key, 'tax_' ) ) {
			if ( ! function_exists( 'get_terms' ) ) {
				return array();
			}
			// Prefer terms that have posts; a site whose tags are all unused still has real tag names.
			foreach ( array( true, false ) as $hide_empty ) {
				$terms = get_terms(
					array(
						'taxonomy'   => substr( $key, 4 ),
						'hide_empty' => $hide_empty,
						'number'     => 50,
						'orderby'    => 'count',
						'order'      => 'DESC',
					)
				);
				if ( is_array( $terms ) && ! empty( $terms ) ) {
					break;
				}
			}
			$term  = is_array( $terms ) ? $pick( array_values( $terms ) ) : null;
			if ( ! is_object( $term ) || empty( $term->term_id ) ) {
				return array();
			}
			$ctx   = array(
				'id'               => (int) $term->term_id,
				'term'             => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
				'term_description' => trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $term->description ?? '' ) ) ) ),
				'count'            => (int) ( $term->count ?? 0 ),
			);
			$label = $ctx['term'];
			$tl    = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
			$link  = is_string( $tl ) ? $tl : '';
		} elseif ( 'author' === $key ) {
			if ( ! function_exists( 'get_users' ) ) {
				return array();
			}
			$user = $pick(
				array_values(
					(array) get_users(
						array(
							'has_published_posts' => true,
							'number'              => 50,
							'fields'              => array( 'ID', 'display_name' ),
						)
					)
				)
			);
			if ( ! is_object( $user ) || empty( $user->ID ) ) {
				return array();
			}
			$ctx   = array(
				'id'   => (int) $user->ID,
				'name' => (string) $user->display_name,
			);
			$label = $ctx['name'];
			$link  = function_exists( 'get_author_posts_url' ) ? (string) get_author_posts_url( (int) $user->ID ) : '';
		} elseif ( '404' === $key ) {
			$label = '不存在的网址';
			$link  = $home;
		} else {
			return array();
		}

		return array(
			'label' => $label,
			'link'  => $link,
			'url'   => self::serp_breadcrumb( $link ),
			'vars'  => $this->preview_vars( $ctx ),
		);
	}

	/**
	 * Google-style display URL: "example.com › blog › post-slug".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function serp_breadcrumb( string $url ): string {
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}
		$segs = array_values( array_filter( explode( '/', rawurldecode( (string) ( $parts['path'] ?? '' ) ) ), 'strlen' ) );
		if ( ! empty( $parts['query'] ) ) {
			$segs[] = '?' . rawurldecode( str_replace( '+', ' ', (string) $parts['query'] ) );
		}
		return implode( ' › ', array_merge( array( (string) $parts['host'] ), $segs ) );
	}

	/**
	 * Default title / description per template group (Rank Math's defaults).
	 *
	 * @return array<string, mixed>
	 */
	public static function template_defaults(): array {
		$out = array();
		foreach ( array_keys( self::template_groups() ) as $key ) {
			if ( 'home' === $key ) {
				$title = '%sitename% %page% %sep% %sitedesc%';
				$desc  = '';
			} elseif ( 0 === strpos( $key, 'pt_' ) ) {
				$title = '%title% %sep% %sitename%';
				$desc  = '%excerpt%';
			} elseif ( 0 === strpos( $key, 'tax_' ) ) {
				$title = '%term% %sep% %sitename%';
				$desc  = '%term_description%';
			} elseif ( 'author' === $key ) {
				$title = '%name% %sep% %sitename% %page%';
				$desc  = '';
			} elseif ( 'date' === $key ) {
				$title = '%date% %page% %sep% %sitename%';
				$desc  = '';
			} elseif ( 'search' === $key ) {
				$title = '%search_query% %page% %sep% %sitename%';
				$desc  = '';
			} else {
				$title = 'Page Not Found %sep% %sitename%';
				$desc  = '';
			}
			$out[ 'title_' . $key ]   = $title;
			$out[ 'desc_' . $key ]    = $desc;
			if ( 0 === strpos( $key, 'pt_' ) || 0 === strpos( $key, 'tax_' ) ) {
				// author / date / search share their noindex switch with the general rules.
				$out[ 'noindex_' . $key ] = false;
				$out[ 'sitemap_' . $key ]  = 'pt_attachment' !== $key;
			}
		}
		// Tags and other thin types: see fresh_site_defaults() (only without Rank Math settings).
		return $out;
	}

	/**
	 * Public post types (label by slug), attachments excluded.
	 *
	 * @return array<string, string>
	 */
	public static function public_post_types(): array {
		$out = array();
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( (array) get_post_types( array( 'public' => true ), 'objects' ) as $slug => $obj ) {
				if ( 'attachment' === $slug ) {
					continue;
				}
				$out[ (string) $slug ] = isset( $obj->labels->name ) ? (string) $obj->labels->name : (string) $slug;
			}
		}
		if ( empty( $out ) ) {
			$out = array( 'post' => '文章', 'page' => '页面' );
		}
		return $out;
	}

	/**
	 * Public taxonomies (label by slug), post_format excluded.
	 *
	 * @return array<string, string>
	 */
	public static function public_taxonomies(): array {
		$out = array();
		if ( function_exists( 'get_taxonomies' ) ) {
			foreach ( (array) get_taxonomies( array( 'public' => true ), 'objects' ) as $slug => $obj ) {
				if ( 'post_format' === $slug ) {
					continue;
				}
				$label = isset( $obj->labels->name ) ? (string) $obj->labels->name : (string) $slug;
				if ( 'category' === $slug ) {
					$label = '文章分类';
				} elseif ( 'post_tag' === $slug ) {
					$label = '文章标签';
				}
				$out[ (string) $slug ] = $label;
			}
		}
		if ( empty( $out ) ) {
			$out = array( 'category' => '文章分类', 'post_tag' => '文章标签' );
		}
		return $out;
	}

	/**
	 * Register front-end and editor hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'pre_get_document_title', array( $this, 'filter_document_title' ), 99 );
		add_filter( 'wp_robots', array( $this, 'filter_wp_robots' ), 99 );
		add_action( 'wp_head', array( $this, 'render_head' ), 1 );
		add_action( 'template_redirect', array( $this, 'maybe_redirect_archives' ), 1 );
		remove_action( 'wp_head', 'rel_canonical' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head' );

		// Primary category: permalinks, WooCommerce product links.
		add_filter( 'post_link_category', array( $this, 'filter_post_link_category' ), 10, 3 );
		add_filter( 'wc_product_post_type_link_product_cat', array( $this, 'filter_product_link_cat' ), 10, 3 );
	}

	// ---------------------------------------------------------------------
	// Rank Math import
	// ---------------------------------------------------------------------

	/**
	 * Whether Rank Math global options exist in the database.
	 *
	 * @return bool
	 */
	public static function rank_math_options_exist(): bool {
		return is_array( get_option( 'rank-math-options-titles', false ) );
	}

	/**
	 * Map Rank Math's global options onto our settings.
	 *
	 * @param array $titles  `rank-math-options-titles`.
	 * @param array $general `rank-math-options-general`.
	 * @return array<string, mixed> Settings to merge.
	 */
	public static function map_rank_math_options( array $titles, array $general, array $sitemap = array() ): array {
		$on  = static fn( $v ): bool => true === $v || 'on' === $v || '1' === $v || 1 === $v;
		$out = array();

		if ( isset( $titles['title_separator'] ) ) {
			$out['separator'] = html_entity_decode( (string) $titles['title_separator'], ENT_QUOTES, 'UTF-8' );
		}
		$copy = array(
			'open_graph_image'      => 'og_default_image',
			'twitter_card_type'     => 'twitter_card_type',
			'social_url_facebook'   => 'facebook_url',
			'facebook_author_urls'  => 'facebook_author',
			'facebook_admin_id'     => 'facebook_admins',
			'facebook_app_id'       => 'facebook_app_id',
			'twitter_author_names'  => 'twitter_username',
		);
		foreach ( $copy as $rm => $ours ) {
			if ( isset( $titles[ $rm ] ) && is_scalar( $titles[ $rm ] ) ) {
				$out[ $ours ] = (string) $titles[ $rm ];
			}
		}
		if ( isset( $titles['social_additional_profiles'] ) ) {
			$out['social_profiles'] = (string) $titles['social_additional_profiles'];
		}
		$flags = array(
			'noindex_search'             => 'noindex_search',
			'noindex_empty_taxonomies'   => 'noindex_empty_tax',
			'noindex_archive_subpages'   => 'noindex_paged',
			'noindex_password_protected' => 'noindex_password',
			'disable_author_archives'    => 'disable_author_archives',
			'disable_date_archives'      => 'disable_date_archives',
		);
		foreach ( $flags as $rm => $ours ) {
			if ( array_key_exists( $rm, $titles ) ) {
				$out[ $ours ] = $on( $titles[ $rm ] );
			}
		}
		if ( isset( $titles['advanced_robots_global'] ) ) {
			$out['advanced_robots'] = ! empty( $titles['advanced_robots_global'] );
		}

		// Templates.
		$tpl = array(
			'homepage_title'           => 'title_home',
			'homepage_description'     => 'desc_home',
			'author_archive_title'     => 'title_author',
			'author_archive_description' => 'desc_author',
			'date_archive_title'       => 'title_date',
			'date_archive_description' => 'desc_date',
			'search_title'             => 'title_search',
			'404_title'                => 'title_404',
		);
		foreach ( $tpl as $rm => $ours ) {
			if ( isset( $titles[ $rm ] ) && is_scalar( $titles[ $rm ] ) ) {
				$out[ $ours ] = (string) $titles[ $rm ];
			}
		}
		foreach ( $titles as $key => $val ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( preg_match( '/^(pt|tax)_(.+)_(title|description)$/', $key, $m ) && is_scalar( $val ) ) {
				$out[ ( 'title' === $m[3] ? 'title_' : 'desc_' ) . $m[1] . '_' . $m[2] ] = (string) $val;
			} elseif ( preg_match( '/^(pt|tax)_(.+)_robots$/', $key, $m ) ) {
				$custom = $titles[ $m[1] . '_' . $m[2] . '_custom_robots' ] ?? 'on';
				$out[ 'noindex_' . $m[1] . '_' . $m[2] ] = $on( $custom ) && is_array( $val ) && in_array( 'noindex', $val, true );
			}
		}
		if ( isset( $titles['author_robots'] ) && is_array( $titles['author_robots'] ) && $on( $titles['author_custom_robots'] ?? 'off' ) ) {
			$out['noindex_author'] = in_array( 'noindex', $titles['author_robots'], true );
		}
		if ( isset( $titles['date_archive_robots'] ) && is_array( $titles['date_archive_robots'] ) ) {
			$out['noindex_date'] = in_array( 'noindex', $titles['date_archive_robots'], true );
		}

		// Webmaster verification.
		$verify = array( 'google' => 'google_verify', 'bing' => 'bing_verify', 'baidu' => 'baidu_verify', 'yandex' => 'yandex_verify', 'pinterest' => 'pinterest_verify', 'norton' => 'norton_verify' );
		foreach ( $verify as $ours => $rm ) {
			if ( ! empty( $general[ $rm ] ) && is_scalar( $general[ $rm ] ) ) {
				$out[ 'verify_' . $ours ] = self::extract_verification( (string) $general[ $rm ] );
			}
		}
		if ( ! empty( $general['custom_webmaster_tags'] ) ) {
			$out['verify_custom'] = (string) $general['custom_webmaster_tags'];
		}

		// Links, images, robots.txt, WooCommerce (rank-math-options-general).
		$general_flags = array(
			'strip_category_base'             => 'strip_category_base',
			'attachment_redirect_urls'        => 'attachment_redirect',
			'nofollow_external_links'         => 'nofollow_external',
			'nofollow_image_links'            => 'nofollow_image',
			'new_window_external_links'       => 'new_window_external',
			'add_img_alt'                     => 'img_alt',
			'add_img_title'                   => 'img_title',
			'wc_remove_product_base'          => 'wc_remove_product_base',
			'wc_remove_category_base'         => 'wc_remove_category_base',
			'wc_remove_category_parent_slugs' => 'wc_remove_parent_slugs',
			'wc_remove_generator'             => 'wc_remove_generator',
			'noindex_hidden_products'         => 'wc_noindex_hidden',
		);
		foreach ( $general_flags as $rm => $ours ) {
			if ( array_key_exists( $rm, $general ) ) {
				$out[ $ours ] = $on( $general[ $rm ] );
			}
		}
		$general_text = array(
			'attachment_redirect_default' => 'attachment_redirect_url',
			'img_alt_format'              => 'img_alt_format',
			'img_title_format'            => 'img_title_format',
			'robots_txt_content'          => 'robots_txt',
		);
		foreach ( $general_text as $rm => $ours ) {
			if ( isset( $general[ $rm ] ) && is_scalar( $general[ $rm ] ) ) {
				$out[ $ours ] = (string) $general[ $rm ];
			}
		}
		if ( isset( $general['nofollow_exclude_domains'] ) ) {
			$domains = is_array( $general['nofollow_exclude_domains'] ) ? $general['nofollow_exclude_domains'] : preg_split( '/[\s,]+/', (string) $general['nofollow_exclude_domains'] );
			$out['nofollow_exclude_domains'] = implode( "\n", array_filter( array_map( 'trim', (array) $domains ) ) );
		}

		// Sitemap (rank-math-options-sitemap).
		foreach ( $sitemap as $key => $val ) {
			if ( is_string( $key ) && preg_match( '/^(pt|tax)_(.+)_sitemap$/', $key, $m ) ) {
				$out[ 'sitemap_' . $m[1] . '_' . $m[2] ] = $on( $val );
			}
		}
		if ( array_key_exists( 'authors_sitemap', $sitemap ) ) {
			$out['sitemap_users'] = $on( $sitemap['authors_sitemap'] );
		}
		if ( isset( $sitemap['exclude_posts'] ) && is_scalar( $sitemap['exclude_posts'] ) ) {
			$out['sitemap_exclude_ids'] = self::id_list( (string) $sitemap['exclude_posts'] );
		}
		if ( isset( $sitemap['exclude_terms'] ) && is_scalar( $sitemap['exclude_terms'] ) ) {
			$out['sitemap_exclude_terms'] = self::id_list( (string) $sitemap['exclude_terms'] );
		}

		// Local SEO / knowledge graph (rank-math-options-titles).
		$local_text = array(
			'knowledgegraph_name'    => 'local_name',
			'website_alternate_name' => 'local_alt_name',
			'knowledgegraph_logo'    => 'local_logo',
			'url'                    => 'local_url',
			'email'                  => 'local_email',
			'phone'                  => 'local_phone',
			'local_business_type'    => 'local_business_type',
			'local_address_format'   => 'local_address_format',
			'price_range'            => 'local_price_range',
		);
		foreach ( $local_text as $rm => $ours ) {
			if ( isset( $titles[ $rm ] ) && is_scalar( $titles[ $rm ] ) ) {
				$out[ $ours ] = (string) $titles[ $rm ];
			}
		}
		if ( isset( $titles['knowledgegraph_type'] ) ) {
			$out['local_type'] = 'person' === $titles['knowledgegraph_type'] ? 'Person' : 'Organization';
		}
		if ( isset( $titles['local_address'] ) && is_array( $titles['local_address'] ) ) {
			$addr = $titles['local_address'];
			foreach ( array( 'streetAddress' => 'local_street', 'addressLocality' => 'local_locality', 'addressRegion' => 'local_region', 'postalCode' => 'local_postal', 'addressCountry' => 'local_country' ) as $rm => $ours ) {
				if ( isset( $addr[ $rm ] ) && is_scalar( $addr[ $rm ] ) ) {
					$out[ $ours ] = (string) $addr[ $rm ];
				}
			}
		}
		if ( isset( $titles['opening_hours'] ) && is_array( $titles['opening_hours'] ) ) {
			$lines = array();
			foreach ( $titles['opening_hours'] as $row ) {
				if ( is_array( $row ) && ! empty( $row['day'] ) && ! empty( $row['time'] ) ) {
					$lines[] = trim( (string) $row['day'] ) . ' ' . trim( (string) $row['time'] );
				}
			}
			$out['local_hours'] = implode( "\n", $lines );
		}
		if ( isset( $titles['phone_numbers'] ) && is_array( $titles['phone_numbers'] ) ) {
			$lines = array();
			foreach ( $titles['phone_numbers'] as $row ) {
				if ( is_array( $row ) && ! empty( $row['number'] ) ) {
					$lines[] = trim( (string) ( $row['type'] ?? 'customer support' ) ) . ' | ' . trim( (string) $row['number'] );
				}
			}
			$out['local_phones'] = implode( "\n", $lines );
		}
		if ( isset( $titles['geo'] ) && is_scalar( $titles['geo'] ) ) {
			$out['local_geo'] = (string) $titles['geo'];
		}
		foreach ( array( 'local_seo_about_page' => 'local_about_page', 'local_seo_contact_page' => 'local_contact_page' ) as $rm => $ours ) {
			if ( isset( $titles[ $rm ] ) ) {
				$out[ $ours ] = (int) $titles[ $rm ];
			}
		}
		if ( isset( $titles['pt_post_default_article_type'] ) && in_array( $titles['pt_post_default_article_type'], array( 'Article', 'BlogPosting', 'NewsArticle' ), true ) ) {
			$out['schema_article_type'] = (string) $titles['pt_post_default_article_type'];
		}

		// Breadcrumbs (rank-math-options-general).
		$crumb_flags = array(
			'breadcrumbs'                     => 'breadcrumbs',
			'breadcrumbs_home'                => 'breadcrumbs_home',
			'breadcrumbs_ancestor_categories' => 'breadcrumbs_ancestors',
			'breadcrumbs_remove_post_title'   => 'breadcrumbs_hide_title',
			'breadcrumbs_hide_taxonomy_name'  => 'breadcrumbs_hide_taxonomy',
			'breadcrumbs_blog_page'           => 'breadcrumbs_blog_page',
		);
		foreach ( $crumb_flags as $rm => $ours ) {
			if ( array_key_exists( $rm, $general ) ) {
				$out[ $ours ] = $on( $general[ $rm ] );
			}
		}
		$crumb_text = array(
			'breadcrumbs_separator'      => 'breadcrumbs_separator',
			'breadcrumbs_home_label'     => 'breadcrumbs_home_label',
			'breadcrumbs_home_link'      => 'breadcrumbs_home_link',
			'breadcrumbs_prefix'         => 'breadcrumbs_prefix',
			'breadcrumbs_archive_format' => 'breadcrumbs_archive_format',
			'breadcrumbs_search_format'  => 'breadcrumbs_search_format',
			'breadcrumbs_404_label'      => 'breadcrumbs_404_label',
		);
		foreach ( $crumb_text as $rm => $ours ) {
			if ( isset( $general[ $rm ] ) && is_scalar( $general[ $rm ] ) ) {
				$out[ $ours ] = html_entity_decode( (string) $general[ $rm ], ENT_QUOTES, 'UTF-8' );
			}
		}

		// WooCommerce brand / GTIN.
		if ( isset( $general['product_brand'] ) && is_scalar( $general['product_brand'] ) ) {
			$out['wc_brand_taxonomy'] = (string) $general['product_brand'];
		}
		if ( isset( $general['gtin'] ) && in_array( $general['gtin'], array( 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'isbn', 'mpn' ), true ) ) {
			$out['wc_gtin_type'] = (string) $general['gtin'];
		}

		return $out;
	}

	/**
	 * Settings keys added by each import version (for upgrades that import only new keys).
	 */
	public const IMPORT_VERSION = 3;

	/**
	 * Local SEO branches (JSON list from the settings form) → clean JSON, '' when empty.
	 *
	 * @param string|array $raw JSON text or decoded list.
	 * @return string
	 */
	public static function branches_json( $raw ): string {
		$list = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		if ( ! is_array( $list ) ) {
			return '';
		}
		$out = array();
		foreach ( $list as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = array();
			foreach ( self::BRANCH_FIELDS as $field ) {
				$value = trim( (string) ( $row[ $field ] ?? '' ) );
				if ( 'hours' === $field ) {
					$lines = preg_split( '/\r\n|\r|\n/', $value ) ?: array();
					$value = implode( "\n", array_filter( array_map( static fn( $l ) => sanitize_text_field( (string) $l ), $lines ) ) );
				} elseif ( 'url' === $field ) {
					$value = esc_url_raw( $value );
				} elseif ( 'type' === $field ) {
					$value = (string) preg_replace( '/[^A-Za-z]/', '', $value );
				} elseif ( 'id' === $field ) {
					$value = strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value ) );
				} else {
					$value = sanitize_text_field( $value );
				}
				if ( '' !== $value ) {
					$clean[ $field ] = $value;
				}
			}
			if ( ! empty( $clean ) ) {
				$out[] = $clean;
			}
		}
		return empty( $out ) ? '' : (string) wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Normalize a comma/space separated list of IDs to "1,2,3".
	 *
	 * @param string $raw Raw list.
	 * @return string
	 */
	public static function id_list( string $raw ): string {
		$ids = array_filter( array_map( 'intval', preg_split( '/[^0-9]+/', $raw ) ?: array() ) );
		return implode( ',', array_values( array_unique( $ids ) ) );
	}

	/**
	 * Import Rank Math's global options into our settings.
	 *
	 * @return int Number of settings imported (0 when Rank Math left nothing).
	 */
	public function import_from_rank_math( bool $only_new = false ): int {
		$titles  = get_option( 'rank-math-options-titles', array() );
		$general = get_option( 'rank-math-options-general', array() );
		$sitemap = get_option( 'rank-math-options-sitemap', array() );
		$mapped  = self::map_rank_math_options( is_array( $titles ) ? $titles : array(), is_array( $general ) ? $general : array(), is_array( $sitemap ) ? $sitemap : array() );
		$saved   = get_option( self::OPTION, array() );
		$saved   = is_array( $saved ) ? $saved : array();
		if ( $only_new ) {
			// Upgrade from an earlier import: add only keys the user has never saved.
			$mapped = array_diff_key( $mapped, $saved );
		}
		$stamp = array( 'import_version' => self::IMPORT_VERSION );
		if ( ! $only_new ) {
			$stamp['imported_at'] = time();
		}
		if ( empty( $mapped ) ) {
			update_option( self::OPTION, array_merge( $saved, $stamp ) );
			$this->flush_settings();
			return 0;
		}
		$saved = array_merge( $saved, $mapped, $stamp );
		update_option( self::OPTION, $saved );
		$this->flush_settings();
		return count( $mapped );
	}

	/**
	 * Accept either the bare code or the whole `<meta ... content="code">` tag.
	 *
	 * @param string $value Raw input.
	 * @return string
	 */
	public static function extract_verification( string $value ): string {
		$value = trim( $value );
		if ( preg_match( '/content\s*=\s*["\']([^"\']*)["\']/i', $value, $m ) ) {
			$value = $m[1];
		}
		return (string) preg_replace( '/[^A-Za-z0-9_\-=.:\/+]/', '', $value );
	}

	// ---------------------------------------------------------------------
	// Variable replacement
	// ---------------------------------------------------------------------

	/**
	 * Replace Rank Math style %variables% in a template.
	 *
	 * Unknown variables are removed rather than printed.
	 *
	 * @param string $template Template.
	 * @param array  $ctx      Values: title, excerpt, term, term_description, name, date, modified,
	 *                         category, categories, tags, search_query, page, pagenumber, pagetotal,
	 *                         pt_single, pt_plural, id, parent_title, focuskw, customfield (callable).
	 * @return string
	 */
	public function replace_vars( string $template, array $ctx = array() ): string {
		if ( false === strpos( $template, '%' ) ) {
			return self::clean_text( $template );
		}
		$s   = $this->get_settings();
		$now = function_exists( 'current_time' ) ? (int) current_time( 'timestamp' ) : time();

		$page = '';
		if ( ! empty( $ctx['pagenumber'] ) && (int) $ctx['pagenumber'] > 1 ) {
			$page = sprintf( '%s 第 %d 页，共 %d 页', (string) $s['separator'], (int) $ctx['pagenumber'], max( (int) $ctx['pagenumber'], (int) ( $ctx['pagetotal'] ?? 0 ) ) );
			if ( ! self::is_chinese_site() ) {
				$page = sprintf( '%s Page %d of %d', (string) $s['separator'], (int) $ctx['pagenumber'], max( (int) $ctx['pagenumber'], (int) ( $ctx['pagetotal'] ?? 0 ) ) );
			}
		}

		$map = array(
			'sep'              => (string) $s['separator'],
			'sitename'         => self::site_name(),
			'sitedesc'         => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'description' ) : '',
			'title'            => (string) ( $ctx['title'] ?? '' ),
			'parent_title'     => (string) ( $ctx['parent_title'] ?? '' ),
			'excerpt'          => (string) ( $ctx['excerpt'] ?? '' ),
			'excerpt_only'     => (string) ( $ctx['excerpt_only'] ?? '' ),
			'seo_title'        => (string) ( $ctx['title'] ?? '' ),
			'seo_description'  => (string) ( $ctx['excerpt'] ?? '' ),
			'term'             => (string) ( $ctx['term'] ?? '' ),
			'term_description' => (string) ( $ctx['term_description'] ?? '' ),
			'category'         => (string) ( $ctx['category'] ?? '' ),
			'primary_category' => (string) ( $ctx['category'] ?? '' ),
			'categories'       => (string) ( $ctx['categories'] ?? '' ),
			'tag'              => (string) ( $ctx['tag'] ?? '' ),
			'tags'             => (string) ( $ctx['tags'] ?? '' ),
			'name'             => (string) ( $ctx['name'] ?? '' ),
			'post_author'      => (string) ( $ctx['name'] ?? '' ),
			'date'             => (string) ( $ctx['date'] ?? '' ),
			'modified'         => (string) ( $ctx['modified'] ?? '' ),
			'search_query'     => (string) ( $ctx['search_query'] ?? '' ),
			'page'             => $page,
			'pagenumber'       => ! empty( $ctx['pagenumber'] ) ? (string) (int) $ctx['pagenumber'] : '',
			'pagetotal'        => ! empty( $ctx['pagetotal'] ) ? (string) (int) $ctx['pagetotal'] : '',
			'pt_single'        => (string) ( $ctx['pt_single'] ?? '' ),
			'pt_plural'        => (string) ( $ctx['pt_plural'] ?? '' ),
			'id'               => isset( $ctx['id'] ) ? (string) (int) $ctx['id'] : '',
			'focuskw'          => (string) ( $ctx['focuskw'] ?? '' ),
			'currentdate'      => self::format_date( $now ),
			'currentday'       => gmdate( 'j', $now ),
			'currentmonth'     => gmdate( 'n', $now ),
			'currentyear'      => gmdate( 'Y', $now ),
			'currenttime'      => gmdate( 'H:i', $now ),
			'org_name'         => self::site_name(),
			'org_url'          => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
			'filename'         => (string) ( $ctx['filename'] ?? '' ),
		);

		$out = (string) preg_replace_callback(
			'/%([a-z_]+)(?:\(([^)%]*)\))?%/',
			static function ( array $m ) use ( $map, $ctx ): string {
				$var = $m[1];
				if ( 'customfield' === $var || 'customterm' === $var ) {
					$cb = $ctx[ $var ] ?? null;
					return is_callable( $cb ) ? (string) $cb( (string) ( $m[2] ?? '' ) ) : '';
				}
				if ( 'count' === $var ) {
					return isset( $ctx['count'] ) ? (string) (int) $ctx['count'] : '';
				}
				return $map[ $var ] ?? '';
			},
			$template
		);

		return self::clean_text( $out, (string) $s['separator'] );
	}

	/**
	 * All variables replace_vars() understands, for the unsupported-variable scan.
	 *
	 * @return string[]
	 */
	public static function supported_vars(): array {
		return array( 'sep', 'sitename', 'sitedesc', 'title', 'parent_title', 'excerpt', 'excerpt_only', 'seo_title', 'seo_description', 'term', 'term_description', 'category', 'primary_category', 'categories', 'tag', 'tags', 'name', 'post_author', 'date', 'modified', 'search_query', 'page', 'pagenumber', 'pagetotal', 'pt_single', 'pt_plural', 'id', 'focuskw', 'currentdate', 'currentday', 'currentmonth', 'currentyear', 'currenttime', 'org_name', 'org_url', 'filename', 'customfield', 'customterm', 'count' );
	}

	/**
	 * Variables in a template that replace_vars() would drop.
	 *
	 * @param string $template Template.
	 * @return string[]
	 */
	public static function unsupported_vars( string $template ): array {
		if ( ! preg_match_all( '/%([a-z_]+)(?:\([^)%]*\))?%/', $template, $m ) ) {
			return array();
		}
		return array_values( array_unique( array_diff( $m[1], self::supported_vars() ) ) );
	}

	/**
	 * Collapse whitespace and dangling separators left by empty variables.
	 *
	 * @param string $text Text.
	 * @param string $sep  Separator.
	 * @return string
	 */
	public static function clean_text( string $text, string $sep = '' ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' !== $sep ) {
			$q    = preg_quote( $sep, '/' );
			$text = (string) preg_replace( '/^(?:' . $q . '\s*)+|(?:\s*' . $q . ')+$/u', '', $text );
			$text = (string) preg_replace( '/(' . $q . ')(?:\s*' . $q . ')+/u', '$1', $text );
			$text = trim( $text );
		}
		return $text;
	}

	/**
	 * Site name used for %sitename%.
	 *
	 * @return string
	 */
	public static function site_name(): string {
		return function_exists( 'get_bloginfo' ) ? html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Whether the site language is Chinese.
	 *
	 * @return bool
	 */
	public static function is_chinese_site(): bool {
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'zh_CN';
		return 0 === strpos( $locale, 'zh' );
	}

	/**
	 * Format a timestamp in the site's date format.
	 *
	 * @param int $ts Timestamp.
	 * @return string
	 */
	public static function format_date( int $ts ): string {
		$fmt = function_exists( 'get_option' ) ? (string) get_option( 'date_format', 'Y-m-d' ) : 'Y-m-d';
		if ( '' === $fmt ) {
			$fmt = 'Y-m-d';
		}
		return function_exists( 'date_i18n' ) ? (string) date_i18n( $fmt, $ts ) : gmdate( $fmt, $ts );
	}

	/**
	 * Plain-text auto description: excerpt, else the first ~160 characters of content.
	 *
	 * @param string $excerpt Post excerpt.
	 * @param string $content Post content.
	 * @return string
	 */
	public static function auto_excerpt( string $excerpt, string $content ): string {
		$text = '' !== trim( $excerpt ) ? $excerpt : $content;
		if ( function_exists( 'strip_shortcodes' ) ) {
			$text = strip_shortcodes( $text );
		} else {
			$text = (string) preg_replace( '/\[[^\]]+\]/', '', $text );
		}
		$text = (string) preg_replace( '/<!--.*?-->/s', '', $text );
		$text = (string) preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' !== trim( $excerpt ) ) {
			return $text;
		}
		if ( mb_strlen( $text, 'UTF-8' ) > 160 ) {
			$cut  = mb_substr( $text, 0, 160, 'UTF-8' );
			$last = max( (int) mb_strrpos( $cut, '。', 0, 'UTF-8' ), (int) mb_strrpos( $cut, '. ', 0, 'UTF-8' ) );
			$text = $last > 80 ? mb_substr( $cut, 0, $last + 1, 'UTF-8' ) : rtrim( $cut ) . '…';
		}
		return $text;
	}

	// ---------------------------------------------------------------------
	// Robots helpers
	// ---------------------------------------------------------------------

	/**
	 * Normalize Rank Math robots meta (array, serialized, or comma string).
	 *
	 * @param mixed $value Raw meta.
	 * @return string[]
	 */
	public static function normalize_robots( $value ): array {
		if ( is_string( $value ) && '' !== $value ) {
			$maybe = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $value ) : $value;
			$value = is_array( $maybe ) ? $maybe : explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$allowed = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' );
		$out     = array();
		foreach ( $value as $v ) {
			$v = strtolower( trim( (string) $v ) );
			if ( in_array( $v, $allowed, true ) ) {
				$out[] = $v;
			}
		}
		return array_values( array_unique( $out ) );
	}

	// ---------------------------------------------------------------------
	// Context resolution
	// ---------------------------------------------------------------------

	/**
	 * Resolve SEO data for a post.
	 *
	 * @param WP_Post|object $post Post.
	 * @param int            $page Page number (paginated posts).
	 * @return array<string, mixed>
	 */
	public function resolve_post( $post, int $page = 1 ): array {
		$s   = $this->get_settings();
		$pid = (int) $post->ID;
		$pt  = (string) ( $post->post_type ?? 'post' );
		$ctx = $this->post_context( $post );
		$ctx['pagenumber'] = $page;

		$is_front = function_exists( 'get_option' ) && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $pid;
		$tpl_key  = $is_front ? 'home' : 'pt_' . $pt;

		$raw_title = (string) get_post_meta( $pid, 'rank_math_title', true );
		$raw_desc  = (string) get_post_meta( $pid, 'rank_math_description', true );
		$title     = $this->replace_vars( '' !== $raw_title ? $raw_title : (string) ( $s[ 'title_' . $tpl_key ] ?? '%title% %sep% %sitename%' ), $ctx );
		if ( '' === $title ) {
			$title = $ctx['title'];
		}
		$desc = $this->replace_vars( '' !== $raw_desc ? $raw_desc : (string) ( $s[ 'desc_' . $tpl_key ] ?? '%excerpt%' ), $ctx );

		$robots = self::normalize_robots( get_post_meta( $pid, 'rank_math_robots', true ) );
		if ( ! in_array( 'noindex', $robots, true ) && ! in_array( 'index', $robots, true ) ) {
			if ( ! empty( $s[ 'noindex_' . $tpl_key ] ) || ( ! empty( $s['noindex_password'] ) && ! empty( $post->post_password ) ) ) {
				$robots[] = 'noindex';
			} elseif ( 'product' === $pt && ! empty( $s['wc_noindex_hidden'] ) && self::is_hidden_product( $post ) ) {
				$robots[] = 'noindex';
			}
		}

		$canonical = (string) get_post_meta( $pid, 'rank_math_canonical_url', true );
		if ( '' === $canonical ) {
			$canonical = (string) get_permalink( $post );
			if ( $page > 1 && function_exists( 'trailingslashit' ) ) {
				$canonical = trailingslashit( $canonical ) . $page . '/';
			}
		}

		$fb_title = (string) get_post_meta( $pid, 'rank_math_facebook_title', true );
		$fb_desc  = (string) get_post_meta( $pid, 'rank_math_facebook_description', true );
		$fb_image = (string) get_post_meta( $pid, 'rank_math_facebook_image', true );
		$image    = '' !== $fb_image ? $fb_image : $this->post_image( $post );

		$tw_same  = get_post_meta( $pid, 'rank_math_twitter_use_facebook', true );
		$tw_same  = '' === $tw_same || 'on' === $tw_same || true === $tw_same;
		$tw_title = $tw_same ? '' : (string) get_post_meta( $pid, 'rank_math_twitter_title', true );
		$tw_desc  = $tw_same ? '' : (string) get_post_meta( $pid, 'rank_math_twitter_description', true );
		$tw_image = $tw_same ? '' : (string) get_post_meta( $pid, 'rank_math_twitter_image', true );
		$tw_card  = (string) get_post_meta( $pid, 'rank_math_twitter_card_type', true );

		$og_title = '' !== $fb_title ? $this->replace_vars( $fb_title, $ctx ) : $title;
		$og_desc  = '' !== $fb_desc ? $this->replace_vars( $fb_desc, $ctx ) : $desc;

		$author_fb = '';
		if ( function_exists( 'get_the_author_meta' ) && ! empty( $post->post_author ) ) {
			$author_fb = (string) get_the_author_meta( 'facebook', (int) $post->post_author );
		}

		return array(
			'type'        => $is_front ? 'website' : 'article',
			'title'       => $title,
			'description' => $desc,
			'robots'      => $robots,
			'canonical'   => $canonical,
			'og_title'    => $og_title,
			'og_desc'     => $og_desc,
			'image'       => $image,
			'tw_title'    => '' !== $tw_title ? $this->replace_vars( $tw_title, $ctx ) : $og_title,
			'tw_desc'     => '' !== $tw_desc ? $this->replace_vars( $tw_desc, $ctx ) : $og_desc,
			'tw_image'    => '' !== $tw_image ? $tw_image : $image,
			'tw_card'     => '' !== $tw_card ? $tw_card : (string) $s['twitter_card_type'],
			'published'   => ! empty( $post->post_date_gmt ) && '0000-00-00 00:00:00' !== $post->post_date_gmt ? gmdate( 'c', (int) strtotime( $post->post_date_gmt . ' UTC' ) ) : '',
			'modified'    => ! empty( $post->post_modified_gmt ) && '0000-00-00 00:00:00' !== $post->post_modified_gmt ? gmdate( 'c', (int) strtotime( $post->post_modified_gmt . ' UTC' ) ) : '',
			'section'     => (string) $ctx['category'],
			'author_fb'   => '' !== $author_fb ? $author_fb : (string) $s['facebook_author'],
		);
	}

	/**
	 * WooCommerce catalog visibility "Hidden" (excluded from both catalog and search).
	 *
	 * @param WP_Post|object $post Product.
	 * @return bool
	 */
	public static function is_hidden_product( $post ): bool {
		if ( ! function_exists( 'has_term' ) ) {
			return false;
		}
		return has_term( 'exclude-from-catalog', 'product_visibility', $post ) && has_term( 'exclude-from-search', 'product_visibility', $post );
	}

	/**
	 * Variable values for a post.
	 *
	 * @param WP_Post|object $post Post.
	 * @return array<string, mixed>
	 */
	public function post_context( $post ): array {
		$pid      = (int) $post->ID;
		$pt       = (string) ( $post->post_type ?? 'post' );
		$primary  = $this->get_primary_term( $post );
		$cats     = array();
		$tags     = array();
		if ( function_exists( 'get_the_terms' ) ) {
			$tax_cat = 'product' === $pt ? 'product_cat' : 'category';
			$tax_tag = 'product' === $pt ? 'product_tag' : 'post_tag';
			foreach ( (array) get_the_terms( $pid, $tax_cat ) as $t ) {
				if ( is_object( $t ) ) {
					$cats[] = (string) $t->name;
				}
			}
			foreach ( (array) get_the_terms( $pid, $tax_tag ) as $t ) {
				if ( is_object( $t ) ) {
					$tags[] = (string) $t->name;
				}
			}
		}
		$pt_obj = function_exists( 'get_post_type_object' ) ? get_post_type_object( $pt ) : null;
		$parent = ! empty( $post->post_parent ) ? get_post( (int) $post->post_parent ) : null;
		$focus     = (string) get_post_meta( $pid, 'rank_math_focus_keyword', true );
		$protected = '' !== (string) ( $post->post_password ?? '' );

		return array(
			'id'               => $pid,
			'title'            => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
			'parent_title'     => is_object( $parent ) ? (string) $parent->post_title : '',
			// A password-protected post never leaks its excerpt or content into meta tags, schema
			// or the REST field (the head is the same for visitors with and without the password).
			'excerpt'          => $protected ? '' : self::auto_excerpt( (string) ( $post->post_excerpt ?? '' ), (string) ( $post->post_content ?? '' ) ),
			'excerpt_only'     => $protected ? '' : trim( wpst_strip_all_tags( (string) ( $post->post_excerpt ?? '' ) ) ),
			'category'         => null !== $primary ? (string) $primary->name : ( $cats[0] ?? '' ),
			'categories'       => implode( ', ', $cats ),
			'tag'              => $tags[0] ?? '',
			'tags'             => implode( ', ', $tags ),
			'name'             => function_exists( 'get_the_author_meta' ) && ! empty( $post->post_author ) ? (string) get_the_author_meta( 'display_name', (int) $post->post_author ) : '',
			'date'             => ! empty( $post->post_date ) ? self::format_date( (int) strtotime( (string) $post->post_date ) ) : '',
			'modified'         => ! empty( $post->post_modified ) ? self::format_date( (int) strtotime( (string) $post->post_modified ) ) : '',
			'pt_single'        => is_object( $pt_obj ) && isset( $pt_obj->labels->singular_name ) ? (string) $pt_obj->labels->singular_name : '',
			'pt_plural'        => is_object( $pt_obj ) && isset( $pt_obj->labels->name ) ? (string) $pt_obj->labels->name : '',
			'focuskw'          => trim( explode( ',', $focus )[0] ),
			'customfield'      => static fn( string $key ): string => is_scalar( $v = get_post_meta( $pid, $key, true ) ) ? (string) $v : '',
		);
	}

	/**
	 * Share image: featured image, else the default share image.
	 *
	 * @param WP_Post|object $post Post.
	 * @return string
	 */
	private function post_image( $post ): string {
		$thumb = (int) get_post_meta( (int) $post->ID, '_thumbnail_id', true );
		if ( $thumb > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
			$url = wp_get_attachment_image_url( $thumb, 'full' );
			if ( $url ) {
				return (string) $url;
			}
		} elseif ( $thumb > 0 && function_exists( 'wp_get_attachment_url' ) ) {
			$url = wp_get_attachment_url( $thumb );
			if ( $url ) {
				return (string) $url;
			}
		}
		return (string) $this->get_settings()['og_default_image'];
	}

	/**
	 * Resolve SEO data for a term archive.
	 *
	 * @param WP_Term|object $term Term.
	 * @param int            $page Page number.
	 * @return array<string, mixed>
	 */
	public function resolve_term( $term, int $page = 1 ): array {
		$s    = $this->get_settings();
		$tid  = (int) $term->term_id;
		$tax  = (string) $term->taxonomy;
		$key  = 'tax_' . $tax;
		$ctx  = array(
			'id'               => $tid,
			'term'             => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
			'term_description' => trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $term->description ?? '' ) ) ) ),
			'pagenumber'       => $page,
			'pagetotal'        => (int) ( $GLOBALS['wp_query']->max_num_pages ?? 0 ),
			'customterm'       => static fn( string $k ): string => function_exists( 'get_term_meta' ) && is_scalar( $v = get_term_meta( $tid, $k, true ) ) ? (string) $v : '',
		);
		$meta = static fn( string $k ) => function_exists( 'get_term_meta' ) ? get_term_meta( $tid, $k, true ) : '';

		$raw_title = (string) $meta( 'rank_math_title' );
		$raw_desc  = (string) $meta( 'rank_math_description' );
		$title     = $this->replace_vars( '' !== $raw_title ? $raw_title : (string) ( $s[ 'title_' . $key ] ?? '%term% %sep% %sitename%' ), $ctx );
		$desc      = $this->replace_vars( '' !== $raw_desc ? $raw_desc : (string) ( $s[ 'desc_' . $key ] ?? '%term_description%' ), $ctx );
		$robots    = self::normalize_robots( $meta( 'rank_math_robots' ) );
		if ( ! in_array( 'noindex', $robots, true ) && ! in_array( 'index', $robots, true ) ) {
			if ( ! empty( $s[ 'noindex_' . $key ] ) || ( ! empty( $s['noindex_empty_tax'] ) && 0 === (int) ( $term->count ?? 1 ) ) ) {
				$robots[] = 'noindex';
			}
		}
		$canonical = (string) $meta( 'rank_math_canonical_url' );
		if ( '' === $canonical && function_exists( 'get_term_link' ) ) {
			$link      = get_term_link( $term );
			$canonical = is_string( $link ) ? $link : '';
			if ( $page > 1 && '' !== $canonical ) {
				$canonical = $this->paged_url( $canonical, $page );
			}
		}
		return array(
			'type'        => 'website',
			'title'       => $title,
			'description' => $desc,
			'robots'      => $robots,
			'canonical'   => $canonical,
			'og_title'    => $title,
			'og_desc'     => $desc,
			'image'       => (string) $s['og_default_image'],
		);
	}

	/**
	 * Whether an author archive is noindex: the user's own Rank Math robots win, else the
	 * "noindex author archives" setting.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function user_noindex( int $user_id ): bool {
		return self::user_is_noindex( $user_id, $this->get_settings() );
	}

	/**
	 * See user_noindex().
	 *
	 * @param int   $user_id  User ID.
	 * @param array $settings Settings.
	 * @return bool
	 */
	public static function user_is_noindex( int $user_id, array $settings ): bool {
		$robots = function_exists( 'get_user_meta' ) ? self::normalize_robots( get_user_meta( $user_id, 'rank_math_robots', true ) ) : array();
		if ( in_array( 'noindex', $robots, true ) ) {
			return true;
		}
		if ( in_array( 'index', $robots, true ) ) {
			return false;
		}
		return ! empty( $settings['noindex_author'] );
	}

	/**
	 * Add %page% to a title template that lacks it: after %title%, else before the first %sep%,
	 * else at the end.
	 *
	 * @param string $tpl Template.
	 * @return string
	 */
	public static function with_page_var( string $tpl ): string {
		if ( false !== strpos( $tpl, '%page%' ) ) {
			return $tpl;
		}
		if ( false !== strpos( $tpl, '%title%' ) ) {
			return (string) preg_replace( '/%title%/', '%title% %page%', $tpl, 1 );
		}
		if ( false !== strpos( $tpl, ' %sep%' ) ) {
			return (string) preg_replace( '/ %sep%/', ' %page% %sep%', $tpl, 1 );
		}
		return $tpl . ' %page%';
	}

	/**
	 * A page that stands in for a post type archive (the WooCommerce shop page): the page's own
	 * rank_math_* fields like Rank Math, empty ones filled from the imported post type archive
	 * template (`pt_{type}_archive_title` / `_description`), archive pagination with a page number.
	 *
	 * @param WP_Post|object $page      The page.
	 * @param string         $post_type Archive post type.
	 * @param int            $paged     Archive page number.
	 * @return array<string, mixed>
	 */
	public function resolve_archive_page( $page, string $post_type, int $paged = 1 ): array {
		$s    = $this->get_settings();
		$pid  = (int) $page->ID;
		$data = $this->resolve_post( $page, $paged );
		$ctx  = $this->post_context( $page );
		$obj  = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post_type ) : null;
		if ( is_object( $obj ) && isset( $obj->labels ) ) {
			$ctx['pt_single'] = (string) ( $obj->labels->singular_name ?? '' );
			$ctx['pt_plural'] = (string) ( $obj->labels->name ?? '' );
		}
		$ctx['pagenumber'] = $paged;
		$ctx['pagetotal']  = (int) ( $GLOBALS['wp_query']->max_num_pages ?? 0 );

		$raw_title = (string) get_post_meta( $pid, 'rank_math_title', true );
		$raw_desc  = (string) get_post_meta( $pid, 'rank_math_description', true );
		$arch_t    = (string) ( $s[ 'title_pt_' . $post_type . '_archive' ] ?? '' );
		$arch_d    = (string) ( $s[ 'desc_pt_' . $post_type . '_archive' ] ?? '' );
		$title_tpl = '' !== $raw_title ? $raw_title : ( '' !== $arch_t ? $arch_t : (string) ( $s[ 'title_pt_' . (string) ( $page->post_type ?? 'page' ) ] ?? '%title% %sep% %sitename%' ) );
		if ( $paged > 1 ) {
			$title_tpl = self::with_page_var( $title_tpl );
		}
		$old_title = (string) $data['title'];
		$old_desc  = (string) $data['description'];
		$title     = trim( $this->replace_vars( $title_tpl, $ctx ) );
		if ( '' !== $title ) {
			$data['title'] = $title;
		}
		if ( '' === $raw_desc && '' !== $arch_d ) {
			$data['description'] = trim( $this->replace_vars( $arch_d, $ctx ) );
		}
		foreach ( array( 'og_title' => $old_title, 'tw_title' => $old_title, 'og_desc' => $old_desc, 'tw_desc' => $old_desc ) as $k => $was ) {
			if ( ! isset( $data[ $k ] ) || $was === $data[ $k ] ) {
				$data[ $k ] = 'og_title' === $k || 'tw_title' === $k ? $data['title'] : $data['description'];
			}
		}
		$data['type'] = 'website';
		if ( '' === trim( (string) get_post_meta( $pid, 'rank_math_canonical_url', true ) ) ) {
			$url               = (string) get_permalink( $page );
			$data['canonical'] = $paged > 1 ? $this->paged_url( $url, $paged ) : $url;
		}
		return $data;
	}

	/**
	 * The posts page (Settings → Reading → Posts page, e.g. /blog/): the page's own SEO fields like
	 * Rank Math, archive-style pagination, and a description that falls back to the homepage
	 * description and then the tagline when the page has none.
	 *
	 * @param WP_Post|object $page  The posts page.
	 * @param int            $paged Archive page number.
	 * @return array<string, mixed>
	 */
	public function resolve_posts_page( $page, int $paged = 1 ): array {
		$data         = $this->resolve_post( $page, $paged );
		$data['type'] = 'website';
		if ( $paged > 1 ) {
			// Archive pages 2+ need the page number even when the page's title template has no %page%.
			$s   = $this->get_settings();
			$tpl = (string) get_post_meta( (int) $page->ID, 'rank_math_title', true );
			$tpl = '' !== $tpl ? $tpl : (string) ( $s[ 'title_pt_' . (string) ( $page->post_type ?? 'page' ) ] ?? '%title% %sep% %sitename%' );
			$tpl = self::with_page_var( $tpl );
			$ctx               = $this->post_context( $page );
			$ctx['pagenumber'] = $paged;
			$ctx['pagetotal']  = (int) ( $GLOBALS['wp_query']->max_num_pages ?? 0 );
			$old_title         = (string) $data['title'];
			$title             = $this->replace_vars( $tpl, $ctx );
			if ( '' !== trim( $title ) ) {
				$data['title'] = $title;
				foreach ( array( 'og_title', 'tw_title' ) as $k ) {
					if ( ! isset( $data[ $k ] ) || $old_title === $data[ $k ] ) {
						$data[ $k ] = $title;
					}
				}
			}
		}
		if ( '' === trim( (string) get_post_meta( (int) $page->ID, 'rank_math_canonical_url', true ) ) ) {
			$url               = (string) get_permalink( $page );
			$data['canonical'] = $paged > 1 ? $this->paged_url( $url, $paged ) : $url;
		}
		if ( '' === trim( (string) $data['description'] ) ) {
			$s    = $this->get_settings();
			$ctx  = array( 'pagenumber' => $paged, 'title' => (string) ( $page->post_title ?? '' ) );
			$desc = trim( $this->replace_vars( (string) ( $s['desc_home'] ?? '' ), $ctx ) );
			if ( '' === $desc && function_exists( 'get_bloginfo' ) ) {
				$desc = trim( (string) get_bloginfo( 'description' ) );
			}
			$data['description'] = $desc;
			foreach ( array( 'og_desc', 'tw_desc' ) as $k ) {
				if ( '' === trim( (string) ( $data[ $k ] ?? '' ) ) ) {
					$data[ $k ] = $desc;
				}
			}
		}
		return $data;
	}

	/**
	 * Resolve SEO data for the current request.
	 *
	 * @return array<string, mixed>
	 */
	public function resolve_current(): array {
		if ( null !== $this->current ) {
			return $this->current;
		}
		$s     = $this->get_settings();
		$paged = max( 1, (int) ( function_exists( 'get_query_var' ) ? get_query_var( 'paged' ) : 1 ), (int) ( function_exists( 'get_query_var' ) ? get_query_var( 'page' ) : 1 ) );
		$total = (int) ( $GLOBALS['wp_query']->max_num_pages ?? 0 );
		$data  = array();
		$url   = '';

		if ( is_singular() && ( $post = get_queried_object() ) && isset( $post->ID ) ) {
			$data = $this->resolve_post( $post, $paged );
		} elseif ( ( is_category() || is_tag() || is_tax() ) && ( $term = get_queried_object() ) && isset( $term->term_id ) ) {
			$data = $this->resolve_term( $term, $paged );
		} elseif ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() && ! is_front_page() && (int) wc_get_page_id( 'shop' ) > 0 && is_object( $shop_page = get_post( (int) wc_get_page_id( 'shop' ) ) ) ) {
			$data = $this->resolve_archive_page( $shop_page, 'product', $paged );
		} elseif ( is_home() && ! is_front_page() && (int) get_option( 'page_for_posts' ) > 0 && is_object( $blog_page = get_post( (int) get_option( 'page_for_posts' ) ) ) ) {
			$data = $this->resolve_posts_page( $blog_page, $paged );
		} else {
			$key = '';
			$ctx = array( 'pagenumber' => $paged, 'pagetotal' => $total );
			if ( is_front_page() || is_home() ) {
				$key = 'home';
				$url = home_url( '/' );
				if ( is_home() && ! is_front_page() ) {
					$page_for_posts = (int) get_option( 'page_for_posts' );
					$url            = $page_for_posts ? (string) get_permalink( $page_for_posts ) : $url;
					$key            = '';
					$ctx['title']   = $page_for_posts ? (string) get_the_title( $page_for_posts ) : '';
				}
			} elseif ( is_author() ) {
				$key        = 'author';
				$author     = get_queried_object();
				$ctx['name'] = is_object( $author ) ? (string) $author->display_name : '';
				$user_noindex = is_object( $author ) && self::user_is_noindex( (int) $author->ID, $s );
				$url        = is_object( $author ) ? (string) get_author_posts_url( (int) $author->ID ) : '';
			} elseif ( is_date() ) {
				$key         = 'date';
				$ctx['date'] = wpst_date_archive_label();
			} elseif ( is_search() ) {
				$key                 = 'search';
				$ctx['search_query'] = (string) get_search_query( false );
			} elseif ( is_404() ) {
				$key = '404';
			} elseif ( is_post_type_archive() ) {
				$obj          = get_queried_object();
				$ctx['title'] = is_object( $obj ) && isset( $obj->labels->name ) ? (string) $obj->labels->name : '';
				$url          = function_exists( 'get_post_type_archive_link' ) && is_object( $obj ) && isset( $obj->name ) ? (string) get_post_type_archive_link( (string) $obj->name ) : '';
				if ( is_object( $obj ) && isset( $obj->name ) ) {
					$ctx['pt_plural'] = $ctx['title'];
					$ctx['pt_single'] = (string) ( $obj->labels->singular_name ?? '' );
					$pta_key          = 'pt_' . (string) $obj->name . '_archive';
				}
			}
			$title_tpl = '' !== $key ? (string) $s[ 'title_' . $key ] : '%title% %page% %sep% %sitename%';
			$desc_tpl  = '' !== $key ? (string) $s[ 'desc_' . $key ] : '';
			if ( ! empty( $pta_key ) ) {
				// Imported Rank Math post type archive templates (pt_{type}_archive_title / _description).
				$title_tpl = '' !== (string) ( $s[ 'title_' . $pta_key ] ?? '' ) ? (string) $s[ 'title_' . $pta_key ] : $title_tpl;
				$desc_tpl  = '' !== (string) ( $s[ 'desc_' . $pta_key ] ?? '' ) ? (string) $s[ 'desc_' . $pta_key ] : $desc_tpl;
			}
			$robots    = array();
			if ( '' !== $key && 'author' !== $key && ! empty( $s[ 'noindex_' . $key ] ) ) {
				$robots[] = 'noindex';
			}
			if ( ( 'search' === $key && ! empty( $s['noindex_search'] ) ) || '404' === $key || ( 'author' === $key && ! empty( $user_noindex ) ) || ( 'date' === $key && ! empty( $s['noindex_date'] ) ) ) {
				$robots[] = 'noindex';
			}
			$title = $this->replace_vars( $title_tpl, $ctx );
			$desc  = $this->replace_vars( $desc_tpl, $ctx );
			$data  = array(
				'type'        => 'website',
				'title'       => $title,
				'description' => $desc,
				'robots'      => array_values( array_unique( $robots ) ),
				'canonical'   => in_array( $key, array( 'search', '404' ), true ) || '' === $url ? '' : ( $paged > 1 ? $this->paged_url( $url, $paged ) : $url ),
				'og_title'    => $title,
				'og_desc'     => $desc,
				'image'       => (string) $s['og_default_image'],
			);
		}

		if ( $paged > 1 && ! empty( $s['noindex_paged'] ) && ! is_singular() && ! in_array( 'noindex', $data['robots'], true ) ) {
			$data['robots'][] = 'noindex';
		}

		$this->current = function_exists( 'apply_filters' ) ? (array) apply_filters( 'wpst_seo_data', $data ) : $data;
		return $this->current;
	}

	/**
	 * Append /page/N/ to an archive URL.
	 *
	 * @param string $url  URL.
	 * @param int    $page Page.
	 * @return string
	 */
	private function paged_url( string $url, int $page ): string {
		if ( function_exists( 'get_option' ) && '' === (string) get_option( 'permalink_structure' ) ) {
			return wpst_add_query_arg( $url, 'paged', $page );
		}
		return rtrim( $url, '/' ) . '/page/' . $page . '/';
	}

	// ---------------------------------------------------------------------
	// Output
	// ---------------------------------------------------------------------

	/**
	 * Document title.
	 *
	 * @param string $title Title from earlier filters.
	 * @return string
	 */
	public function filter_document_title( $title ): string {
		if ( is_feed() ) {
			return (string) $title;
		}
		$data = $this->resolve_current();
		return '' !== (string) ( $data['title'] ?? '' ) ? esc_html( (string) $data['title'] ) : (string) $title;
	}

	/**
	 * Robots directives via core's wp_robots (avoids a duplicate robots tag).
	 *
	 * @param array $robots Core robots.
	 * @return array
	 */
	public function filter_wp_robots( $robots ): array {
		$robots = is_array( $robots ) ? $robots : array();
		// Leave the "discourage search engines" setting and core's own noindex pages alone.
		if ( function_exists( 'get_option' ) && '0' === (string) get_option( 'blog_public' ) ) {
			return $robots;
		}
		$data = $this->resolve_current();
		return self::merge_robots( $robots, (array) ( $data['robots'] ?? array() ), ! empty( $this->get_settings()['advanced_robots'] ) );
	}

	/**
	 * Merge our directives into core's robots array.
	 *
	 * @param array    $robots   Core robots (directive => true|string).
	 * @param string[] $ours     Our directives.
	 * @param bool     $advanced Add max-snippet etc. for indexable pages.
	 * @return array
	 */
	public static function merge_robots( array $robots, array $ours, bool $advanced ): array {
		$noindex = in_array( 'noindex', $ours, true ) || ! empty( $robots['noindex'] );
		unset( $robots['index'], $robots['noindex'], $robots['follow'], $robots['nofollow'] );
		$robots[ $noindex ? 'noindex' : 'index' ]                                   = true;
		$robots[ in_array( 'nofollow', $ours, true ) ? 'nofollow' : 'follow' ]       = true;
		foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $d ) {
			if ( in_array( $d, $ours, true ) ) {
				$robots[ $d ] = true;
			}
		}
		if ( $advanced && ! $noindex ) {
			$robots['max-snippet']       = '-1';
			$robots['max-video-preview'] = '-1';
			$robots['max-image-preview'] = 'large';
		} else {
			unset( $robots['max-snippet'], $robots['max-video-preview'] );
			if ( $noindex ) {
				unset( $robots['max-image-preview'] );
			}
		}
		return $robots;
	}

	/**
	 * Print description, canonical, verification, Open Graph and Twitter tags.
	 *
	 * @return void
	 */
	public function render_head(): void {
		echo $this->build_head( $this->resolve_current(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in build_head().
	}

	/**
	 * Build the meta tag block for resolved data.
	 *
	 * @param array $data     Resolved data.
	 * @param bool  $is_front Whether to include site-wide tags (verification).
	 * @return string
	 */
	public function build_head( array $data, bool $is_front = false ): string {
		$s     = $this->get_settings();
		$lines = array( '<!-- WP Super Toolkit SEO -->' );
		$meta  = static function ( string $attr, string $key, string $val ) use ( &$lines ): void {
			if ( '' !== trim( $val ) ) {
				$lines[] = '<meta ' . $attr . '="' . esc_attr( $key ) . '" content="' . esc_attr( trim( $val ) ) . '" />';
			}
		};

		$meta( 'name', 'description', (string) ( $data['description'] ?? '' ) );
		$noindex = in_array( 'noindex', (array) ( $data['robots'] ?? array() ), true );
		if ( ! empty( $s['canonical'] ) && ! $noindex && '' !== (string) ( $data['canonical'] ?? '' ) ) {
			$lines[] = '<link rel="canonical" href="' . esc_url( (string) $data['canonical'] ) . '" />';
		}

		if ( $is_front ) {
			foreach ( self::VERIFY as $key => $name ) {
				$meta( 'name', $name, (string) ( $s[ 'verify_' . $key ] ?? '' ) );
			}
			foreach ( self::custom_verification_tags( (string) $s['verify_custom'] ) as $tag ) {
				$lines[] = $tag;
			}
		}

		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'zh_CN';
		$meta( 'property', 'og:locale', $locale );
		$meta( 'property', 'og:type', (string) ( $data['type'] ?? 'website' ) );
		$meta( 'property', 'og:title', (string) ( $data['og_title'] ?? $data['title'] ?? '' ) );
		$meta( 'property', 'og:description', (string) ( $data['og_desc'] ?? $data['description'] ?? '' ) );
		if ( '' !== (string) ( $data['canonical'] ?? '' ) ) {
			$lines[] = '<meta property="og:url" content="' . esc_url( (string) $data['canonical'] ) . '" />';
		}
		$meta( 'property', 'og:site_name', self::site_name() );
		if ( 'article' === ( $data['type'] ?? '' ) ) {
			$meta( 'property', 'article:publisher', (string) $s['facebook_url'] );
			$meta( 'property', 'article:author', (string) ( $data['author_fb'] ?? '' ) );
			$meta( 'property', 'article:section', (string) ( $data['section'] ?? '' ) );
		}
		$meta( 'property', 'fb:app_id', (string) $s['facebook_app_id'] );
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $s['facebook_admins'] ) ) ) as $admin ) {
			$meta( 'property', 'fb:admins', $admin );
		}
		if ( '' !== (string) ( $data['image'] ?? '' ) ) {
			$lines[] = '<meta property="og:image" content="' . esc_url( (string) $data['image'] ) . '" />';
			if ( 0 === strpos( (string) $data['image'], 'https://' ) ) {
				$lines[] = '<meta property="og:image:secure_url" content="' . esc_url( (string) $data['image'] ) . '" />';
			}
		}
		if ( 'article' === ( $data['type'] ?? '' ) ) {
			$meta( 'property', 'article:published_time', (string) ( $data['published'] ?? '' ) );
			$meta( 'property', 'article:modified_time', (string) ( $data['modified'] ?? '' ) );
			$meta( 'property', 'og:updated_time', (string) ( $data['modified'] ?? '' ) );
		}

		$meta( 'name', 'twitter:card', (string) ( $data['tw_card'] ?? $s['twitter_card_type'] ) );
		$tw_user = trim( (string) $s['twitter_username'] );
		if ( '' !== $tw_user ) {
			$tw_user = '@' . ltrim( (string) preg_replace( '#^https?://(www\.)?(twitter|x)\.com/#i', '', $tw_user ), '@' );
			$meta( 'name', 'twitter:site', $tw_user );
			$meta( 'name', 'twitter:creator', $tw_user );
		}
		$meta( 'name', 'twitter:title', (string) ( $data['tw_title'] ?? $data['og_title'] ?? $data['title'] ?? '' ) );
		$meta( 'name', 'twitter:description', (string) ( $data['tw_desc'] ?? $data['og_desc'] ?? $data['description'] ?? '' ) );
		$tw_img = (string) ( $data['tw_image'] ?? $data['image'] ?? '' );
		if ( '' !== $tw_img ) {
			$lines[] = '<meta name="twitter:image" content="' . esc_url( $tw_img ) . '" />';
		}
		$lines[] = '<!-- /WP Super Toolkit SEO -->';
		return "\n" . implode( "\n", $lines ) . "\n";
	}

	/**
	 * Only well-formed <meta name|property=... content=...> tags from the custom box.
	 *
	 * @param string $raw Raw textarea.
	 * @return string[]
	 */
	public static function custom_verification_tags( string $raw ): array {
		$out = array();
		if ( preg_match_all( '/<meta\b[^>]*>/i', $raw, $m ) ) {
			foreach ( $m[0] as $tag ) {
				if ( preg_match( '/\b(name|property)\s*=\s*["\']([^"\']+)["\']/i', $tag, $n ) && preg_match( '/\bcontent\s*=\s*["\']([^"\']*)["\']/i', $tag, $c ) ) {
					$out[] = '<meta ' . strtolower( $n[1] ) . '="' . esc_attr( $n[2] ) . '" content="' . esc_attr( $c[1] ) . '" />';
				}
			}
		}
		return $out;
	}

	/**
	 * 301 disabled author/date archives to the homepage (as Rank Math does).
	 *
	 * @return void
	 */
	public function maybe_redirect_archives(): void {
		$s = $this->get_settings();
		if ( ( ! empty( $s['disable_author_archives'] ) && is_author() ) || ( ! empty( $s['disable_date_archives'] ) && is_date() ) ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	// ---------------------------------------------------------------------
	// Primary category
	// ---------------------------------------------------------------------

	/**
	 * Primary category taxonomy for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function primary_taxonomy( string $post_type ): string {
		if ( 'product' === $post_type ) {
			return 'product_cat';
		}
		if ( function_exists( 'is_object_in_taxonomy' ) && ! is_object_in_taxonomy( $post_type, 'category' ) ) {
			return '';
		}
		return 'category';
	}

	/**
	 * The post's primary term (Rank Math `rank_math_primary_{taxonomy}`), if set and still assigned.
	 *
	 * @param WP_Post|object $post Post.
	 * @return WP_Term|object|null
	 */
	public function get_primary_term( $post ) {
		$tax = self::primary_taxonomy( (string) ( $post->post_type ?? 'post' ) );
		if ( '' === $tax ) {
			return null;
		}
		$tid = (int) get_post_meta( (int) $post->ID, 'rank_math_primary_' . $tax, true );
		if ( $tid <= 0 || ! function_exists( 'get_term' ) ) {
			return null;
		}
		$term = get_term( $tid, $tax );
		if ( ! is_object( $term ) || is_wp_error( $term ) ) {
			return null;
		}
		if ( function_exists( 'has_term' ) && ! has_term( $tid, $tax, $post ) ) {
			return null;
		}
		return $term;
	}

	/**
	 * Use the primary category for %category% in permalinks.
	 *
	 * @param WP_Term $cat  Category WordPress picked.
	 * @param array   $cats All categories.
	 * @param WP_Post $post Post.
	 * @return WP_Term
	 */
	public function filter_post_link_category( $cat, $cats = array(), $post = null ) {
		if ( ! is_object( $post ) ) {
			return $cat;
		}
		$primary = $this->get_primary_term( $post );
		if ( null === $primary ) {
			return $cat;
		}
		foreach ( (array) $cats as $c ) {
			if ( is_object( $c ) && (int) $c->term_id === (int) $primary->term_id ) {
				return $c;
			}
		}
		return $cat;
	}

	/**
	 * Use the primary product category in WooCommerce product permalinks.
	 *
	 * @param WP_Term $term  Term WooCommerce picked.
	 * @param array   $terms All terms.
	 * @param WP_Post $post  Product.
	 * @return WP_Term
	 */
	public function filter_product_link_cat( $term, $terms = array(), $post = null ) {
		return $this->filter_post_link_category( $term, $terms, $post );
	}
}

if ( ! function_exists( 'wpst_current_url' ) ) {
	/**
	 * Current request URL (home host + request path).
	 *
	 * @return string
	 */
	function wpst_current_url(): string {
		$path = (string) wp_parse_url( WPST_Request::uri(), PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return esc_url_raw( $home . ( '' !== $path ? $path : '/' ) );
	}
}

if ( ! function_exists( 'wpst_strip_all_tags' ) ) {
	/**
	 * strip_tags that also drops script/style bodies.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	function wpst_strip_all_tags( string $text ): string {
		return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( (string) preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when wp_strip_all_tags() is not loaded.
	}
}

if ( ! function_exists( 'wpst_add_query_arg' ) ) {
	/**
	 * add_query_arg() fallback.
	 *
	 * @param string $url   URL.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return string
	 */
	function wpst_add_query_arg( string $url, string $key, $value ): string {
		return function_exists( 'add_query_arg' ) ? (string) add_query_arg( $key, $value, $url ) : $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( $key ) . '=' . rawurlencode( (string) $value );
	}
}

if ( ! function_exists( 'wpst_date_archive_label' ) ) {
	/**
	 * Human date for the current date archive.
	 *
	 * @return string
	 */
	function wpst_date_archive_label(): string {
		if ( function_exists( 'is_year' ) && is_year() ) {
			return (string) get_the_date( 'Y' );
		}
		if ( function_exists( 'is_month' ) && is_month() ) {
			return (string) get_the_date( 'F Y' );
		}
		return function_exists( 'get_the_date' ) ? (string) get_the_date() : '';
	}
}
