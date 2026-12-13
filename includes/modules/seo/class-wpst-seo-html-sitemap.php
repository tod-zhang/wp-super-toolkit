<?php
/**
 * HTML sitemap for visitors: a page that lists the site's pages, posts and categories as links.
 * Shown with `[wpst_html_sitemap]` and on the page picked in the settings (created automatically).
 * It lists exactly what the XML sitemap lists: the same ticked post types / taxonomies, excluded
 * IDs, noindex and password-protected content are left out.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_HTML_Sitemap {

	/**
	 * Shortcode tag.
	 */
	public const SHORTCODE = 'wpst_html_sitemap';

	/**
	 * Option flag: the sitemap page was created once (so deleting it does not bring it back).
	 */
	public const CREATED_FLAG = 'wpst_html_sitemap_page_created';

	/**
	 * Transient prefix for the rendered sections.
	 */
	public const CACHE = 'wpst_html_sitemap_';

	/**
	 * SEO engine.
	 *
	 * @var WPST_SEO
	 */
	private WPST_SEO $seo;

	/**
	 * Site-wide SEO parts (sitemap selection and query filters).
	 *
	 * @var WPST_SEO_Site
	 */
	private WPST_SEO_Site $site;

	/**
	 * Constructor.
	 *
	 * @param WPST_SEO      $seo  Engine.
	 * @param WPST_SEO_Site $site Site parts.
	 */
	public function __construct( WPST_SEO $seo, WPST_SEO_Site $site ) {
		$this->seo  = $seo;
		$this->site = $site;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( ! $this->enabled() ) {
			return;
		}
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		/* wpst-github-only:start */
		// Pages made with Rank Math's HTML sitemap keep working after switching over.
		add_shortcode( 'rank_math_html_sitemap', array( $this, 'shortcode' ) );
		/* wpst-github-only:end */
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		add_action( 'admin_init', array( $this, 'maybe_create_page' ) );
		add_filter( 'wpst_post_purge_tree_urls', array( $this, 'add_purge_urls' ) );
		foreach ( array( 'save_post', 'deleted_post', 'trashed_post', 'created_term', 'edited_term', 'delete_term', 'update_option_' . WPST_SEO::OPTION ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_cache' ) );
		}
	}

	/**
	 * Whether the HTML sitemap is switched on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return ! empty( $this->seo->get_settings()['html_sitemap'] );
	}

	/**
	 * The page that shows the sitemap (0 when none or it is not published).
	 *
	 * @return int
	 */
	public function page_id(): int {
		$id = (int) ( $this->seo->get_settings()['html_sitemap_page'] ?? 0 );
		if ( $id <= 0 || ! function_exists( 'get_post' ) ) {
			return 0;
		}
		$post = get_post( $id );
		return is_object( $post ) && 'page' === ( $post->post_type ?? '' ) && 'publish' === ( $post->post_status ?? '' ) ? $id : 0;
	}

	/**
	 * Shortcode callback.
	 *
	 * @return string
	 */
	public function shortcode(): string {
		return $this->render();
	}

	/**
	 * On the sitemap page, add the sitemap after the content unless the page already has the shortcode.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function filter_content( $content ): string {
		$content = (string) $content;
		$page    = $this->page_id();
		if ( $page <= 0 || ! function_exists( 'is_page' ) || ! is_page( $page ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( self::has_shortcode( $content ) || false !== strpos( $content, 'class="wpst-html-sitemap"' ) ) {
			return $content;
		}
		return $content . $this->render();
	}

	/**
	 * Whether content already holds one of the sitemap shortcodes (pure function for tests).
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	public static function has_shortcode( string $content ): bool {
		$tags = self::SHORTCODE;
		/* wpst-github-only:start */
		$tags .= '|rank_math_html_sitemap';
		/* wpst-github-only:end */
		return (bool) preg_match( '/\[(' . $tags . ')[\s\]\/]/', $content );
	}

	/**
	 * Create the sitemap page once, the first time an editor opens the admin after this is enabled.
	 *
	 * @return void
	 */
	public function maybe_create_page(): void {
		if ( get_option( self::CREATED_FLAG ) || $this->page_id() > 0 || ! current_user_can( 'publish_pages' ) ) {
			return;
		}
		$id = $this->create_page();
		update_option( self::CREATED_FLAG, $id > 0 ? $id : 1, false );
	}

	/**
	 * Use the site's existing /sitemap/ page when it already shows a sitemap, otherwise create one,
	 * and save it as the sitemap page.
	 *
	 * @return int Page ID, 0 on failure.
	 */
	public function create_page(): int {
		$id = 0;
		if ( function_exists( 'get_page_by_path' ) ) {
			foreach ( array( 'sitemap', 'site-map', 'html-sitemap' ) as $slug ) {
				$found = get_page_by_path( $slug, OBJECT, 'page' );
				if ( is_object( $found ) && 'publish' === $found->post_status && self::has_shortcode( (string) $found->post_content ) ) {
					$id = (int) $found->ID;
					break;
				}
			}
		}
		if ( 0 === $id ) {
			$zh = WPST_SEO::is_chinese_site();
			$id = (int) wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $zh ? '网站地图' : 'Sitemap',
					'post_name'    => 'sitemap',
					'post_content' => '<!-- wp:shortcode -->[' . self::SHORTCODE . ']<!-- /wp:shortcode -->',
					'comment_status' => 'closed',
					'ping_status'  => 'closed',
				)
			);
		}
		if ( $id > 0 ) {
			$saved                      = get_option( WPST_SEO::OPTION, array() );
			$saved                      = is_array( $saved ) ? $saved : array();
			$saved['html_sitemap_page'] = $id;
			update_option( WPST_SEO::OPTION, $saved );
			$this->seo->flush_settings();
		}
		return $id;
	}

	/**
	 * Purge the sitemap page from the page cache along with a changed post.
	 *
	 * @param array $urls URLs.
	 * @return array
	 */
	public function add_purge_urls( $urls ): array {
		$urls = (array) $urls;
		$page = $this->page_id();
		if ( $page > 0 ) {
			$urls[] = (string) get_permalink( $page );
		}
		return $urls;
	}

	/**
	 * Drop cached sitemap HTML.
	 *
	 * @return void
	 */
	public static function flush_cache(): void {
		if ( function_exists( 'get_locale' ) ) {
			delete_transient( self::CACHE . md5( (string) get_locale() ) );
		}
		delete_transient( self::CACHE . md5( '' ) );
	}

	/**
	 * Sitemap HTML (cached until content or settings change).
	 *
	 * @return string
	 */
	public function render(): string {
		$key  = self::CACHE . md5( function_exists( 'get_locale' ) ? (string) get_locale() : '' );
		$html = get_transient( $key );
		if ( ! is_string( $html ) || '' === $html ) {
			$html = self::sections_html( $this->sections() );
			set_transient( $key, $html, DAY_IN_SECONDS );
		}
		return $html;
	}

	/**
	 * Sections in the order visitors expect: pages, then posts and other types, then taxonomies.
	 *
	 * @return array<int, array{key: string, label: string, items: array}>
	 */
	public function sections(): array {
		$limit = (int) apply_filters( 'wpst_html_sitemap_limit', 1000 );
		$pts   = array_keys( WPST_SEO::public_post_types() );
		usort(
			$pts,
			static function ( $a, $b ): int {
				return ( 'page' === $b ) <=> ( 'page' === $a );
			}
		);
		$s    = $this->seo->get_settings();
		$self = $this->page_id();
		$out  = array();
		foreach ( $pts as $pt ) {
			$pt = (string) $pt;
			if ( ! $this->site->sitemap_wants( 'pt', $pt ) ) {
				continue;
			}
			$hier = function_exists( 'is_post_type_hierarchical' ) && is_post_type_hierarchical( $pt );
			$args = $this->site->filter_sitemap_posts_query(
				array(
					'post_type'           => $pt,
					'post_status'         => 'publish',
					'posts_per_page'      => $limit,
					'orderby'             => $hier ? array( 'menu_order' => 'ASC', 'title' => 'ASC' ) : array( 'date' => 'DESC' ),
					'no_found_rows'       => true,
					'ignore_sticky_posts' => true,
					'post__not_in'        => $self > 0 ? array( $self ) : array(),
				),
				$pt
			);
			$items = array();
			foreach ( (array) get_posts( $args ) as $post ) {
				if ( 'product' === $pt && ! empty( $s['wc_noindex_hidden'] ) && WPST_SEO::is_hidden_product( $post ) ) {
					continue;
				}
				$items[] = array(
					'id'     => (int) $post->ID,
					'parent' => $hier ? (int) $post->post_parent : 0,
					'title'  => self::plain( (string) get_the_title( $post ) ),
					'url'    => (string) get_permalink( $post ),
				);
			}
			if ( ! empty( $items ) ) {
				$obj   = get_post_type_object( $pt );
				$out[] = array(
					'key'   => 'pt-' . $pt,
					'label' => is_object( $obj ) && isset( $obj->labels->name ) ? (string) $obj->labels->name : $pt,
					'items' => $items,
				);
			}
		}
		foreach ( array_keys( WPST_SEO::public_taxonomies() ) as $tax ) {
			$tax = (string) $tax;
			if ( ! $this->site->sitemap_wants( 'tax', $tax ) ) {
				continue;
			}
			$terms = get_terms(
				$this->site->filter_sitemap_terms_query(
					array(
						'taxonomy'   => $tax,
						'hide_empty' => true,
						'number'     => $limit,
						'orderby'    => 'name',
					),
					$tax
				)
			);
			if ( ! is_array( $terms ) || empty( $terms ) ) {
				continue;
			}
			$items = array();
			foreach ( $terms as $term ) {
				$link = get_term_link( $term );
				if ( ! is_string( $link ) ) {
					continue;
				}
				$items[] = array(
					'id'     => (int) $term->term_id,
					'parent' => (int) $term->parent,
					'title'  => self::plain( (string) $term->name ),
					'url'    => $link,
				);
			}
			if ( ! empty( $items ) ) {
				$obj   = get_taxonomy( $tax );
				$out[] = array(
					'key'   => 'tax-' . $tax,
					'label' => is_object( $obj ) && isset( $obj->labels->name ) ? (string) $obj->labels->name : $tax,
					'items' => $items,
				);
			}
		}
		return (array) apply_filters( 'wpst_html_sitemap_sections', $out );
	}

	/**
	 * Sitemap markup (pure function for tests).
	 *
	 * @param array $sections From sections().
	 * @return string
	 */
	public static function sections_html( array $sections ): string {
		$html = '';
		foreach ( $sections as $sec ) {
			if ( empty( $sec['items'] ) ) {
				continue;
			}
			$key   = (string) preg_replace( '/[^a-z0-9_-]/i', '', (string) ( $sec['key'] ?? '' ) );
			$html .= '<section class="wpst-html-sitemap-section wpst-html-sitemap-' . $key . '">';
			$html .= '<h2>' . self::e( (string) ( $sec['label'] ?? '' ) ) . '</h2>';
			$html .= self::tree_html( (array) $sec['items'] );
			$html .= '</section>';
		}
		return '<div class="wpst-html-sitemap">' . $html . '</div>';
	}

	/**
	 * Nested list; an item whose parent is not listed goes to the top level (pure function for tests).
	 *
	 * @param array $items id, parent, title, url.
	 * @return string
	 */
	public static function tree_html( array $items ): string {
		$ids = array();
		foreach ( $items as $it ) {
			$ids[ (int) $it['id'] ] = true;
		}
		$children = array();
		foreach ( $items as $it ) {
			$parent                = (int) ( $it['parent'] ?? 0 );
			$parent                = isset( $ids[ $parent ] ) && $parent !== (int) $it['id'] ? $parent : 0;
			$children[ $parent ][] = $it;
		}
		$seen  = array();
		$build = static function ( int $parent ) use ( &$build, &$children, &$seen ): string {
			if ( empty( $children[ $parent ] ) ) {
				return '';
			}
			$out = '<ul>';
			foreach ( $children[ $parent ] as $it ) {
				$id = (int) $it['id'];
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$title       = '' !== trim( (string) $it['title'] ) ? (string) $it['title'] : (string) $it['url'];
				$out        .= '<li><a href="' . self::e( (string) $it['url'] ) . '">' . self::e( $title ) . '</a>' . $build( $id ) . '</li>';
			}
			return $out . '</ul>';
		};
		return $build( 0 );
	}

	/**
	 * Stored titles hold entities (&amp;, &#8217;) and sometimes tags: back to plain text.
	 *
	 * @param string $s Title.
	 * @return string
	 */
	public static function plain( string $s ): string {
		return trim( html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * HTML-escape.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function e( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
	}
}
