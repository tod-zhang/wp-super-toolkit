<?php
/**
 * Breadcrumbs with Rank Math's markup, so `rank_math_the_breadcrumbs()`, `[rank_math_breadcrumb]`
 * and theme CSS for `.rank-math-breadcrumb` keep working. Also `[wpst_breadcrumb]`.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Breadcrumbs {

	/**
	 * Current instance (for the compat functions).
	 *
	 * @var WPST_SEO_Breadcrumbs|null
	 */
	public static ?WPST_SEO_Breadcrumbs $instance = null;

	/**
	 * SEO engine.
	 *
	 * @var WPST_SEO
	 */
	private WPST_SEO $seo;

	/**
	 * Trail cache for the current request.
	 *
	 * @var array|null
	 */
	private ?array $trail = null;

	/**
	 * Constructor.
	 *
	 * @param WPST_SEO $seo Engine.
	 */
	public function __construct( WPST_SEO $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Register shortcodes and the compat functions.
	 *
	 * @return void
	 */
	public function init(): void {
		self::$instance = $this;
		add_shortcode( 'wpst_breadcrumb', array( $this, 'shortcode' ) );
		/* wpst-github-only:start */
		add_shortcode( 'rank_math_breadcrumb', array( $this, 'shortcode' ) );
		require_once __DIR__ . '/compat-functions.php';
		/* wpst-github-only:end */
	}

	/**
	 * Whether breadcrumbs are switched on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return ! empty( $this->seo->get_settings()['breadcrumbs'] );
	}

	/**
	 * Shortcode handler.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function shortcode( $atts = array() ): string {
		return $this->render( is_array( $atts ) ? $atts : array() );
	}

	/**
	 * Breadcrumb HTML (empty when off or on the front page).
	 *
	 * @param array $args wrap_before, wrap_after, before, after, delimiter (Rank Math's args).
	 * @return string
	 */
	public function render( array $args = array() ): string {
		if ( ! $this->enabled() ) {
			return '';
		}
		return self::to_html( $this->get_trail(), $this->seo->get_settings(), $args );
	}

	/**
	 * Build the HTML for a trail (pure function for tests).
	 *
	 * @param array<int, array{0: string, 1: string}> $trail    [label, url] items; the last is the current page.
	 * @param array                                    $settings SEO settings.
	 * @param array                                    $args     Overrides.
	 * @return string
	 */
	public static function to_html( array $trail, array $settings, array $args = array() ): string {
		if ( count( $trail ) < 1 ) {
			return '';
		}
		$sep  = (string) ( $args['delimiter'] ?? ( '<span class="separator"> ' . esc_html( (string) $settings['breadcrumbs_separator'] ) . ' </span>' ) );
		$wrap_before = (string) ( $args['wrap_before'] ?? '<nav aria-label="breadcrumbs" class="rank-math-breadcrumb"><p>' );
		$wrap_after  = (string) ( $args['wrap_after'] ?? '</p></nav>' );
		$before      = (string) ( $args['before'] ?? '' );
		$after       = (string) ( $args['after'] ?? '' );

		$parts = array();
		$last  = count( $trail ) - 1;
		foreach ( array_values( $trail ) as $i => $item ) {
			$label = esc_html( (string) $item[0] );
			if ( $i === $last || '' === (string) $item[1] ) {
				$parts[] = $before . '<span class="last">' . $label . '</span>' . $after;
			} else {
				$parts[] = $before . '<a href="' . esc_url( (string) $item[1] ) . '">' . $label . '</a>' . $after;
			}
		}
		$prefix = trim( (string) $settings['breadcrumbs_prefix'] );
		return $wrap_before . ( '' !== $prefix ? '<span class="label">' . esc_html( $prefix ) . '</span> ' : '' ) . implode( $sep, $parts ) . $wrap_after;
	}

	/**
	 * Trail for the current request: list of [label, url].
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public function get_trail(): array {
		if ( null !== $this->trail ) {
			return $this->trail;
		}
		$s     = $this->seo->get_settings();
		$trail = array();
		$home  = '' !== trim( (string) $s['breadcrumbs_home_link'] ) ? (string) $s['breadcrumbs_home_link'] : home_url( '/' );

		if ( function_exists( 'is_front_page' ) && is_front_page() ) {
			$this->trail = array();
			return $this->trail;
		}
		if ( ! empty( $s['breadcrumbs_home'] ) ) {
			$trail[] = array( (string) $s['breadcrumbs_home_label'], $home );
		}

		if ( is_singular() ) {
			$post = get_queried_object();
			if ( is_object( $post ) ) {
				$trail = array_merge( $trail, $this->post_trail( $post ) );
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( is_object( $term ) ) {
				if ( 'product_cat' === $term->taxonomy || 'product_tag' === $term->taxonomy ) {
					$trail = array_merge( $trail, $this->shop_crumb() );
				}
				$trail = array_merge( $trail, $this->term_ancestors( $term ) );
				$trail[] = array( self::crumb_title_term( $term ), '' );
			}
		} elseif ( is_search() ) {
			$trail[] = array( sprintf( (string) $s['breadcrumbs_search_format'], (string) get_search_query( false ) ), '' );
		} elseif ( is_404() ) {
			$trail[] = array( (string) $s['breadcrumbs_404_label'], '' );
		} elseif ( function_exists( 'is_author' ) && is_author() ) {
			$author  = get_queried_object();
			$trail[] = array( sprintf( (string) $s['breadcrumbs_archive_format'], is_object( $author ) ? (string) $author->display_name : '' ), '' );
		} elseif ( function_exists( 'is_date' ) && is_date() ) {
			$trail[] = array( sprintf( (string) $s['breadcrumbs_archive_format'], wpst_date_archive_label() ), '' );
		} elseif ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() ) {
			$obj     = get_queried_object();
			$trail[] = array( is_object( $obj ) && isset( $obj->labels->name ) ? (string) $obj->labels->name : '', '' );
		} elseif ( function_exists( 'is_home' ) && is_home() ) {
			$page_for_posts = (int) get_option( 'page_for_posts' );
			$trail[]        = array( $page_for_posts > 0 ? (string) get_the_title( $page_for_posts ) : '', '' );
		}

		$this->trail = array_values(
			array_filter(
				$trail,
				static fn( $c ) => '' !== trim( (string) $c[0] )
			)
		);
		return $this->trail;
	}

	/**
	 * Crumbs for a single post / page / product (without home).
	 *
	 * @param WP_Post|object $post Post.
	 * @return array
	 */
	public function post_trail( $post ): array {
		$s     = $this->seo->get_settings();
		$trail = array();
		$pt    = (string) ( $post->post_type ?? 'post' );

		if ( 'page' === $pt ) {
			$ancestors = function_exists( 'get_post_ancestors' ) ? array_reverse( (array) get_post_ancestors( $post ) ) : array();
			foreach ( $ancestors as $aid ) {
				$trail[] = array( self::crumb_title_post( get_post( (int) $aid ) ), (string) get_permalink( (int) $aid ) );
			}
		} else {
			if ( 'product' === $pt ) {
				$trail = array_merge( $trail, $this->shop_crumb() );
			} elseif ( 'post' === $pt && ! empty( $s['breadcrumbs_blog_page'] ) ) {
				$blog = (int) get_option( 'page_for_posts' );
				if ( $blog > 0 ) {
					$trail[] = array( (string) get_the_title( $blog ), (string) get_permalink( $blog ) );
				}
			} elseif ( 'post' !== $pt ) {
				$obj = function_exists( 'get_post_type_object' ) ? get_post_type_object( $pt ) : null;
				if ( is_object( $obj ) && ! empty( $obj->has_archive ) && function_exists( 'get_post_type_archive_link' ) ) {
					$trail[] = array( (string) ( $obj->labels->name ?? $pt ), (string) get_post_type_archive_link( $pt ) );
				}
			}
			if ( empty( $s['breadcrumbs_hide_taxonomy'] ) ) {
				$term = $this->seo->get_primary_term( $post );
				if ( null === $term ) {
					$tax = WPST_SEO::primary_taxonomy( $pt );
					if ( '' !== $tax && function_exists( 'get_the_terms' ) ) {
						$terms = get_the_terms( (int) $post->ID, $tax );
						$term  = is_array( $terms ) && ! empty( $terms ) ? $terms[0] : null;
					}
				}
				if ( is_object( $term ) ) {
					if ( ! empty( $s['breadcrumbs_ancestors'] ) ) {
						$trail = array_merge( $trail, $this->term_ancestors( $term ) );
					}
					$link    = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
					$trail[] = array( self::crumb_title_term( $term ), is_string( $link ) ? $link : '' );
				}
			}
		}
		if ( empty( $s['breadcrumbs_hide_title'] ) ) {
			$trail[] = array( self::crumb_title_post( $post ), (string) get_permalink( $post ) );
		}
		return $trail;
	}

	/**
	 * Parent terms, top first.
	 *
	 * @param WP_Term|object $term Term.
	 * @return array
	 */
	private function term_ancestors( $term ): array {
		$out = array();
		if ( empty( $term->parent ) || ! function_exists( 'get_ancestors' ) ) {
			return $out;
		}
		foreach ( array_reverse( (array) get_ancestors( (int) $term->term_id, (string) $term->taxonomy, 'taxonomy' ) ) as $tid ) {
			$t = get_term( (int) $tid, (string) $term->taxonomy );
			if ( is_object( $t ) && ! is_wp_error( $t ) ) {
				$link  = get_term_link( $t );
				$out[] = array( self::crumb_title_term( $t ), is_string( $link ) ? $link : '' );
			}
		}
		return $out;
	}

	/**
	 * WooCommerce shop page crumb.
	 *
	 * @return array
	 */
	private function shop_crumb(): array {
		$shop = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		if ( $shop <= 0 || (int) get_option( 'page_on_front' ) === $shop ) {
			return array();
		}
		return array( array( (string) get_the_title( $shop ), (string) get_permalink( $shop ) ) );
	}

	/**
	 * Post crumb label: `rank_math_breadcrumb_title` meta, else the title.
	 *
	 * @param WP_Post|object|null $post Post.
	 * @return string
	 */
	public static function crumb_title_post( $post ): string {
		if ( ! is_object( $post ) ) {
			return '';
		}
		$custom = (string) get_post_meta( (int) $post->ID, 'rank_math_breadcrumb_title', true );
		return '' !== $custom ? $custom : html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Term crumb label: `rank_math_breadcrumb_title` term meta, else the name.
	 *
	 * @param WP_Term|object $term Term.
	 * @return string
	 */
	public static function crumb_title_term( $term ): string {
		$custom = function_exists( 'get_term_meta' ) ? (string) get_term_meta( (int) $term->term_id, 'rank_math_breadcrumb_title', true ) : '';
		return '' !== $custom ? $custom : html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * BreadcrumbList node for the schema graph (null when off or too short).
	 *
	 * @param string $id Node @id.
	 * @return array|null
	 */
	public function schema_node( string $id ): ?array {
		$s = $this->seo->get_settings();
		if ( ! $this->enabled() || empty( $s['breadcrumbs_schema'] ) ) {
			return null;
		}
		return self::schema_from_trail( $this->get_trail(), $id, function_exists( 'wpst_current_url' ) ? wpst_current_url() : '' );
	}

	/**
	 * BreadcrumbList from a trail (pure function for tests).
	 *
	 * @param array  $trail   Trail.
	 * @param string $id      @id.
	 * @param string $current URL of the current page (for the last crumb).
	 * @return array|null
	 */
	public static function schema_from_trail( array $trail, string $id, string $current = '' ): ?array {
		if ( count( $trail ) < 2 ) {
			return null;
		}
		$items = array();
		$last  = count( $trail ) - 1;
		foreach ( array_values( $trail ) as $i => $c ) {
			$url = '' !== (string) $c[1] ? (string) $c[1] : ( $i === $last ? $current : '' );
			$el  = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => (string) $c[0],
			);
			if ( '' !== $url ) {
				$el['item'] = $url;
			}
			$items[] = $el;
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $id,
			'itemListElement' => $items,
		);
	}
}
