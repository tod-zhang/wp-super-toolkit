<?php
/**
 * Structured data: one JSON-LD @graph per page.
 * - Front page: Organization / LocalBusiness / Person (Local SEO) + WebSite with SearchAction.
 * - Singular: WebPage + Article (posts) with author, image, publisher, sameAs.
 * - BreadcrumbList when breadcrumbs are on.
 * Also `[rank_math_contact_info]` and WooCommerce brand / GTIN in WooCommerce's own Product data.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Schema {

	/**
	 * Set when the module prints Article schema, so the Last Modified module skips its own.
	 *
	 * @var bool
	 */
	public static bool $active = false;

	/**
	 * SEO engine.
	 *
	 * @var WPST_SEO
	 */
	private WPST_SEO $seo;

	/**
	 * Breadcrumbs.
	 *
	 * @var WPST_SEO_Breadcrumbs|null
	 */
	private ?WPST_SEO_Breadcrumbs $crumbs;

	/**
	 * Constructor.
	 *
	 * @param WPST_SEO                  $seo    Engine.
	 * @param WPST_SEO_Breadcrumbs|null $crumbs Breadcrumbs.
	 */
	public function __construct( WPST_SEO $seo, ?WPST_SEO_Breadcrumbs $crumbs = null ) {
		$this->seo    = $seo;
		$this->crumbs = $crumbs;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$s = $this->seo->get_settings();
		if ( ! empty( $s['schema'] ) ) {
			self::$active = true;
			add_action( 'wp_head', array( $this, 'print_graph' ), 5 );
		}
		add_shortcode( 'wpst_contact_info', array( $this, 'contact_info_shortcode' ) );
		/* wpst-github-only:start */
		add_shortcode( 'rank_math_contact_info', array( $this, 'contact_info_shortcode' ) );
		/* wpst-github-only:end */

		// WooCommerce.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'filter_wc_product_data' ), 20, 2 );
		add_action( 'woocommerce_product_options_sku', array( $this, 'render_gtin_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_gtin_field' ) );
	}

	/**
	 * Print the graph.
	 *
	 * @return void
	 */
	public function print_graph(): void {
		$graph = $this->current_graph();
		if ( empty( $graph ) ) {
			return;
		}
		wp_print_inline_script_tag( self::json( $graph ), array( 'type' => 'application/ld+json', 'class' => 'wpst-seo-schema' ) );
	}

	/**
	 * JSON-LD script tag.
	 *
	 * @param array $graph Nodes.
	 * @return string
	 */
	public static function script( array $graph ): string {
		return wp_get_inline_script_tag( self::json( $graph ), array( 'type' => 'application/ld+json', 'class' => 'wpst-seo-schema' ) );
	}

	/**
	 * JSON-LD document for a graph. Slashes stay escaped and <, >, & are hex-escaped, so text
	 * such as a post title containing "</script>" can never close the script element.
	 *
	 * @param array $graph Nodes.
	 * @return string
	 */
	public static function json( array $graph ): string {
		$data = array(
			'@context' => 'https://schema.org',
			'@graph'   => array_values( $graph ),
		);
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
	}

	/**
	 * Graph for the current request.
	 *
	 * @return array
	 */
	public function current_graph(): array {
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return array();
		}
		$home  = trailingslashit( home_url( '/' ) );
		$graph = array();
		$front = function_exists( 'is_front_page' ) && is_front_page();

		$graph[] = $this->publisher_node( $front );
		if ( $front ) {
			$graph = array_merge( $graph, $this->branch_nodes() );
		}
		$graph[] = $this->website_node( $front );

		if ( ! $front && is_singular() ) {
			$post = get_queried_object();
			if ( is_object( $post ) ) {
				$graph = array_merge( $graph, $this->post_nodes( $post ) );
			}
		}
		if ( ! $front && null !== $this->crumbs ) {
			$node = $this->crumbs->schema_node( wpst_current_url() . '#breadcrumb' );
			if ( null !== $node ) {
				$graph[] = $node;
			}
		}
		/**
		 * Filter the JSON-LD graph.
		 *
		 * @param array $graph Nodes.
		 */
		return (array) apply_filters( 'wpst_seo_schema_graph', array_values( array_filter( $graph ) ), $home );
	}

	/**
	 * Organization / LocalBusiness / Person node. Full Local SEO details on the front page only.
	 *
	 * @param bool $full Include address, hours, phones, geo.
	 * @return array
	 */
	public function publisher_node( bool $full ): array {
		$s    = $this->seo->get_settings();
		$home = trailingslashit( home_url( '/' ) );
		$type = 'Person' === $s['local_type'] ? 'Person' : ( '' !== trim( (string) $s['local_business_type'] ) ? (string) $s['local_business_type'] : 'Organization' );
		$name = '' !== trim( (string) $s['local_name'] ) ? (string) $s['local_name'] : WPST_SEO::site_name();
		$url  = '' !== trim( (string) $s['local_url'] ) ? (string) $s['local_url'] : $home;

		$node = array(
			'@type' => $type,
			'@id'   => $home . '#' . ( 'Person' === $type ? 'person' : 'organization' ),
			'name'  => $name,
			'url'   => $url,
		);
		$alt = self::alternate_names( $s );
		if ( ! empty( $alt ) ) {
			$node['alternateName'] = 1 === count( $alt ) ? $alt[0] : $alt;
		}
		$same = self::same_as( $s );
		if ( ! empty( $same ) ) {
			$node['sameAs'] = $same;
		}
		if ( '' !== trim( (string) $s['local_logo'] ) ) {
			$logo = array(
				'@type' => 'ImageObject',
				'@id'   => $home . '#logo',
				'url'   => (string) $s['local_logo'],
			);
			if ( 'Person' === $type ) {
				$node['image'] = $logo;
			} else {
				$node['logo']  = $logo;
				$node['image'] = array( '@id' => $home . '#logo' );
			}
		}
		if ( ! $full ) {
			return $node;
		}
		if ( '' !== trim( (string) $s['local_email'] ) ) {
			$node['email'] = (string) $s['local_email'];
		}
		if ( '' !== trim( (string) $s['local_phone'] ) ) {
			$node['telephone'] = (string) $s['local_phone'];
		}
		$address = self::address_node( $s );
		if ( null !== $address ) {
			$node['address'] = $address;
		}
		if ( '' !== trim( (string) ( $s['local_description'] ?? '' ) ) ) {
			$node['description'] = trim( (string) $s['local_description'] );
		}
		if ( 'Person' === $type ) {
			return $node;
		}
		if ( '' !== trim( (string) ( $s['local_legal_name'] ?? '' ) ) ) {
			$node['legalName'] = trim( (string) $s['local_legal_name'] );
		}
		$tax = trim( (string) ( $s['local_tax_id'] ?? '' ) );
		if ( '' !== $tax ) {
			$node['taxID'] = $tax;
			$label         = trim( (string) ( $s['local_tax_id_label'] ?? '' ) );
			if ( '' !== $label ) {
				$node['identifier'] = array(
					'@type'      => 'PropertyValue',
					'propertyID' => $label,
					'value'      => $tax,
				);
			}
		}
		if ( preg_match( '/^\d{4}(-\d{2}(-\d{2})?)?$/', trim( (string) ( $s['local_founding_date'] ?? '' ) ) ) ) {
			$node['foundingDate'] = trim( (string) $s['local_founding_date'] );
		}
		if ( '' !== trim( (string) ( $s['local_slogan'] ?? '' ) ) ) {
			$node['slogan'] = trim( (string) $s['local_slogan'] );
		}
		$area = self::area_served( (string) ( $s['local_area_served'] ?? '' ) );
		if ( null !== $area ) {
			$node['areaServed'] = $area;
		}
		$points = self::contact_points( (string) $s['local_phones'] );
		$main   = self::main_contact_point( $s );
		if ( null !== $main ) {
			array_unshift( $points, $main );
		}
		if ( ! empty( $points ) ) {
			$node['contactPoint'] = 1 === count( $points ) && null !== $main ? $main : $points;
		}
		$branches = self::branches( $s );
		if ( ! empty( $branches ) ) {
			$node['location'] = array();
			foreach ( array_keys( $branches ) as $i ) {
				$node['location'][] = array( '@id' => $home . '#' . self::branch_anchor( $branches[ $i ], $i ) );
			}
		}
		if ( 'Organization' !== $type ) {
			$hours = self::opening_hours( (string) $s['local_hours'] );
			if ( ! empty( $hours ) ) {
				$node['openingHoursSpecification'] = $hours;
			}
			if ( '' !== trim( (string) $s['local_price_range'] ) ) {
				$node['priceRange'] = (string) $s['local_price_range'];
			}
			$geo = self::geo( (string) $s['local_geo'] );
			if ( null !== $geo ) {
				$node['geo'] = $geo;
			}
		}
		return $node;
	}

	/**
	 * One LocalBusiness node per Local SEO branch, linked to the organization (front page).
	 *
	 * @return array
	 */
	public function branch_nodes(): array {
		$s = $this->seo->get_settings();
		if ( 'Person' === $s['local_type'] ) {
			return array();
		}
		$home  = trailingslashit( home_url( '/' ) );
		$url   = '' !== trim( (string) $s['local_url'] ) ? (string) $s['local_url'] : $home;
		$nodes = array();
		foreach ( self::branches( $s ) as $i => $b ) {
			$node = array(
				'@type'              => '' !== ( $b['type'] ?? '' ) ? $b['type'] : 'LocalBusiness',
				'@id'                => $home . '#' . self::branch_anchor( $b, $i ),
				'name'               => '' !== ( $b['name'] ?? '' ) ? $b['name'] : ( '' !== trim( (string) $s['local_name'] ) ? (string) $s['local_name'] : WPST_SEO::site_name() ),
				'url'                => '' !== ( $b['url'] ?? '' ) ? $b['url'] : $url,
				'parentOrganization' => array( '@id' => $home . '#organization' ),
			);
			$phone = '' !== ( $b['phone'] ?? '' ) ? $b['phone'] : trim( (string) $s['local_phone'] );
			if ( '' !== $phone ) {
				$node['telephone'] = $phone;
			}
			$address = self::address_node(
				array(
					'local_street'   => $b['street'] ?? '',
					'local_locality' => $b['locality'] ?? '',
					'local_region'   => $b['region'] ?? '',
					'local_postal'   => $b['postal'] ?? '',
					'local_country'  => $b['country'] ?? '',
				)
			);
			if ( null !== $address ) {
				$node['address'] = $address;
			}
			$geo = self::geo( (string) ( $b['geo'] ?? '' ) );
			if ( null !== $geo ) {
				$node['geo'] = $geo;
			}
			$hours = self::opening_hours( (string) ( $b['hours'] ?? '' ) );
			if ( ! empty( $hours ) ) {
				$node['openingHoursSpecification'] = $hours;
			}
			$area = self::area_served( (string) ( $b['area'] ?? '' ) );
			if ( null !== $area ) {
				$node['areaServed'] = $area;
			}
			if ( '' !== trim( (string) $s['local_logo'] ) ) {
				$node['image'] = array( '@id' => $home . '#logo' );
			}
			$nodes[] = $node;
		}
		return $nodes;
	}

	/**
	 * WebSite node (+ SearchAction on the front page).
	 *
	 * @param bool $front Front page.
	 * @return array
	 */
	public function website_node( bool $front ): array {
		$s    = $this->seo->get_settings();
		$home = trailingslashit( home_url( '/' ) );
		$node = array(
			'@type'     => 'WebSite',
			'@id'       => $home . '#website',
			'url'       => $home,
			'name'      => WPST_SEO::site_name(),
			'publisher' => array( '@id' => $home . '#' . ( 'Person' === $s['local_type'] ? 'person' : 'organization' ) ),
			'inLanguage' => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'language' ) : 'zh-CN',
		);
		if ( '' !== trim( (string) $s['local_alt_name'] ) ) {
			$node['alternateName'] = (string) $s['local_alt_name'];
		}
		if ( $front ) {
			$node['potentialAction'] = array(
				'@type'       => 'SearchAction',
				'target'      => $home . '?s={search_term_string}',
				'query-input' => 'required name=search_term_string',
			);
		}
		return $node;
	}

	/**
	 * WebPage (+ Article for posts) nodes.
	 *
	 * @param WP_Post|object $post Post.
	 * @return array
	 */
	public function post_nodes( $post ): array {
		$s     = $this->seo->get_settings();
		$home  = trailingslashit( home_url( '/' ) );
		$d     = $this->seo->resolve_post( $post );
		$url   = (string) get_permalink( $post );
		$pubid = $home . '#' . ( 'Person' === $s['local_type'] ? 'person' : 'organization' );
		$nodes = array();

		$page = array(
			'@type'      => 'WebPage',
			'@id'        => $url . '#webpage',
			'url'        => $url,
			'name'       => (string) $d['title'],
			'isPartOf'   => array( '@id' => $home . '#website' ),
			'inLanguage' => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'language' ) : 'zh-CN',
		);
		if ( '' !== (string) $d['description'] ) {
			$page['description'] = (string) $d['description'];
		}
		if ( '' !== (string) $d['published'] ) {
			$page['datePublished'] = (string) $d['published'];
		}
		if ( '' !== (string) $d['modified'] ) {
			$page['dateModified'] = (string) $d['modified'];
		}
		if ( '' !== (string) $d['image'] ) {
			$page['primaryImageOfPage'] = array( '@id' => $url . '#primaryimage' );
			$nodes[]                    = array(
				'@type' => 'ImageObject',
				'@id'   => $url . '#primaryimage',
				'url'   => (string) $d['image'],
			);
		}
		if ( null !== $this->crumbs && $this->crumbs->enabled() && ! empty( $s['breadcrumbs_schema'] ) ) {
			$page['breadcrumb'] = array( '@id' => wpst_current_url() . '#breadcrumb' );
		}
		$nodes[] = $page;

		$pt = (string) ( $post->post_type ?? 'post' );
		if ( 'page' === $pt || 'product' === $pt || in_array( 'noindex', (array) $d['robots'], true ) ) {
			return $nodes;
		}

		$author_id = (int) ( $post->post_author ?? 0 );
		$article   = array(
			'@type'            => in_array( $s['schema_article_type'], array( 'Article', 'BlogPosting', 'NewsArticle' ), true ) ? (string) $s['schema_article_type'] : 'BlogPosting',
			'@id'              => $url . '#article',
			'headline'         => mb_substr( html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ), 0, 110 ),
			'mainEntityOfPage' => array( '@id' => $url . '#webpage' ),
			'isPartOf'         => array( '@id' => $url . '#webpage' ),
			'publisher'        => array( '@id' => $pubid ),
			'inLanguage'       => $page['inLanguage'],
		);
		if ( '' !== (string) $d['description'] ) {
			$article['description'] = (string) $d['description'];
		}
		if ( '' !== (string) $d['published'] ) {
			$article['datePublished'] = (string) $d['published'];
		}
		if ( '' !== (string) $d['modified'] ) {
			$article['dateModified'] = (string) $d['modified'];
		}
		if ( '' !== (string) $d['image'] ) {
			$article['image'] = array( '@id' => $url . '#primaryimage' );
		}
		if ( '' !== (string) $d['section'] ) {
			$article['articleSection'] = (string) $d['section'];
		}
		$kw = trim( (string) get_post_meta( (int) $post->ID, 'rank_math_focus_keyword', true ) );
		if ( '' !== $kw ) {
			$article['keywords'] = $kw;
		}
		if ( $author_id > 0 && function_exists( 'get_the_author_meta' ) ) {
			$author = array(
				'@type' => 'Person',
				'@id'   => $home . '#author-' . $author_id,
				'name'  => (string) get_the_author_meta( 'display_name', $author_id ),
			);
			if ( function_exists( 'get_author_posts_url' ) && empty( $s['disable_author_archives'] ) ) {
				$author['url'] = (string) get_author_posts_url( $author_id );
			}
			$same = array_values( array_filter( array( (string) get_the_author_meta( 'facebook', $author_id ), self::twitter_url( (string) get_the_author_meta( 'twitter', $author_id ) ) ) ) );
			if ( ! empty( $same ) ) {
				$author['sameAs'] = $same;
			}
			$article['author'] = $author;
		}
		$nodes[] = $article;
		return $nodes;
	}

	// ---------------------------------------------------------------------
	// Pure helpers
	// ---------------------------------------------------------------------

	/**
	 * sameAs: Facebook page, Twitter, additional profiles.
	 *
	 * @param array $s Settings.
	 * @return string[]
	 */
	public static function same_as( array $s ): array {
		$out = array();
		if ( '' !== trim( (string) $s['facebook_url'] ) ) {
			$out[] = trim( (string) $s['facebook_url'] );
		}
		$tw = self::twitter_url( (string) $s['twitter_username'] );
		if ( '' !== $tw ) {
			$out[] = $tw;
		}
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $s['social_profiles'] ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * alternateName list: the main alias plus "other aliases" (one per line), without duplicates.
	 *
	 * @param array $s Settings.
	 * @return string[]
	 */
	public static function alternate_names( array $s ): array {
		$out = array( trim( (string) ( $s['local_alt_name'] ?? '' ) ) );
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $s['local_alt_names'] ?? '' ) ) ?: array() as $line ) {
			$out[] = trim( $line );
		}
		return array_values( array_unique( array_filter( $out, static fn( $v ) => '' !== $v ) ) );
	}

	/**
	 * areaServed: one area per line, "Type | name" (Country, State, City, AdministrativeArea, Place) or a plain name.
	 * One area → that value; several → a list; none → null.
	 *
	 * @param string $raw Lines.
	 * @return array|string|null
	 */
	public static function area_served( string $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: array() as $line ) {
			$parts = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( 2 === count( $parts ) && '' !== $parts[1] ) {
				$type  = (string) preg_replace( '/[^A-Za-z]/', '', $parts[0] );
				$out[] = '' !== $type ? array( '@type' => $type, 'name' => $parts[1] ) : $parts[1];
			} elseif ( '' !== $parts[0] ) {
				$out[] = $parts[0];
			}
		}
		if ( empty( $out ) ) {
			return null;
		}
		return 1 === count( $out ) ? $out[0] : $out;
	}

	/**
	 * Main ContactPoint with option, languages, area and hours; null without a phone.
	 *
	 * @param array $s Settings.
	 * @return array|null
	 */
	public static function main_contact_point( array $s ): ?array {
		$phone = trim( (string) ( $s['local_contact_phone'] ?? '' ) );
		if ( '' === $phone ) {
			return null;
		}
		$type  = trim( (string) ( $s['local_contact_type'] ?? '' ) );
		$point = array(
			'@type'       => 'ContactPoint',
			'telephone'   => $phone,
			'contactType' => '' !== $type ? $type : 'customer service',
		);
		$option = (string) ( $s['local_contact_option'] ?? '' );
		if ( in_array( $option, array( 'TollFree', 'HearingImpairedSupported' ), true ) ) {
			$point['contactOption'] = 'https://schema.org/' . $option;
		}
		$langs = array_values( array_filter( array_map( 'trim', preg_split( '/[,，、\s]+/u', (string) ( $s['local_contact_languages'] ?? '' ) ) ?: array() ) ) );
		if ( ! empty( $langs ) ) {
			$point['availableLanguage'] = $langs;
		}
		$area = self::area_served( (string) ( $s['local_contact_area'] ?? '' ) );
		if ( null !== $area ) {
			$point['areaServed'] = $area;
		}
		$hours = self::opening_hours( (string) ( $s['local_contact_hours'] ?? '' ) );
		if ( ! empty( $hours ) ) {
			$point['hoursAvailable'] = 1 === count( $hours ) ? $hours[0] : $hours;
		}
		return $point;
	}

	/**
	 * Saved branches (decoded list).
	 *
	 * @param array $s Settings.
	 * @return array<int, array<string, string>>
	 */
	public static function branches( array $s ): array {
		$list = json_decode( (string) ( $s['local_branches'] ?? '' ), true );
		if ( ! is_array( $list ) ) {
			return array();
		}
		return array_values( array_filter( $list, static fn( $b ) => is_array( $b ) && ( '' !== (string) ( $b['name'] ?? '' ) || '' !== (string) ( $b['street'] ?? '' ) ) ) );
	}

	/**
	 * Anchor of a branch @id: its own id, else location-N.
	 *
	 * @param array $branch Branch.
	 * @param int   $index  Position.
	 * @return string
	 */
	public static function branch_anchor( array $branch, int $index ): string {
		$id = strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $branch['id'] ?? '' ) ) );
		return '' !== $id ? $id : 'location-' . ( $index + 1 );
	}

	/**
	 * Twitter handle or URL → https://twitter.com/handle.
	 *
	 * @param string $value Handle.
	 * @return string
	 */
	public static function twitter_url( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $value ) ) {
			return $value;
		}
		return 'https://twitter.com/' . ltrim( $value, '@' );
	}

	/**
	 * PostalAddress or null.
	 *
	 * @param array $s Settings.
	 * @return array|null
	 */
	public static function address_node( array $s ): ?array {
		$map  = array(
			'streetAddress'   => 'local_street',
			'addressLocality' => 'local_locality',
			'addressRegion'   => 'local_region',
			'postalCode'      => 'local_postal',
			'addressCountry'  => 'local_country',
		);
		$node = array( '@type' => 'PostalAddress' );
		foreach ( $map as $prop => $key ) {
			if ( '' !== trim( (string) ( $s[ $key ] ?? '' ) ) ) {
				$node[ $prop ] = trim( (string) $s[ $key ] );
			}
		}
		return count( $node ) > 1 ? $node : null;
	}

	/**
	 * "Monday 09:00-17:00" or "Monday-Friday 09:00-17:00" lines → OpeningHoursSpecification (days with the same hours grouped).
	 *
	 * @param string $raw Lines.
	 * @return array
	 */
	public static function opening_hours( string $raw ): array {
		$groups = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: array() as $line ) {
			if ( ! preg_match( '/^\s*([A-Za-z]+)(?:\s*[-–~]\s*([A-Za-z]+))?\s+(\d{1,2}:\d{2})\s*[-–~]\s*(\d{1,2}:\d{2})\s*$/u', $line, $m ) ) {
				continue;
			}
			$week  = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );
			$first = array_search( ucfirst( strtolower( $m[1] ) ), $week, true );
			$last  = '' !== $m[2] ? array_search( ucfirst( strtolower( $m[2] ) ), $week, true ) : $first;
			if ( false === $first || false === $last ) {
				continue;
			}
			// "Monday-Sunday" covers every day in between; "Saturday-Monday" wraps around the week.
			$days = array();
			for ( $i = $first; ; $i = ( $i + 1 ) % 7 ) {
				$days[] = $week[ $i ];
				if ( $i === $last ) {
					break;
				}
			}
			$key                      = $m[3] . '-' . $m[4];
			$groups[ $key ]['opens']  = $m[3];
			$groups[ $key ]['closes'] = $m[4];
			foreach ( $days as $day ) {
				$groups[ $key ]['days'][] = $day;
			}
		}
		$out = array();
		foreach ( $groups as $g ) {
			$out[] = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => array_values( array_unique( $g['days'] ) ),
				'opens'     => $g['opens'],
				'closes'    => $g['closes'],
			);
		}
		return $out;
	}

	/**
	 * "type | number" lines → ContactPoint list.
	 *
	 * @param string $raw Lines.
	 * @return array
	 */
	public static function contact_points( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: array() as $line ) {
			$parts = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( 2 === count( $parts ) && '' !== $parts[1] ) {
				$out[] = array(
					'@type'       => 'ContactPoint',
					'telephone'   => $parts[1],
					'contactType' => '' !== $parts[0] ? $parts[0] : 'customer support',
				);
			} elseif ( 1 === count( $parts ) && '' !== $parts[0] ) {
				$out[] = array(
					'@type'       => 'ContactPoint',
					'telephone'   => $parts[0],
					'contactType' => 'customer support',
				);
			}
		}
		return $out;
	}

	/**
	 * "lat,long" → GeoCoordinates.
	 *
	 * @param string $raw Text.
	 * @return array|null
	 */
	public static function geo( string $raw ): ?array {
		if ( ! preg_match( '/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $raw, $m ) ) {
			return null;
		}
		return array(
			'@type'     => 'GeoCoordinates',
			'latitude'  => $m[1],
			'longitude' => $m[2],
		);
	}

	/**
	 * Address in the configured format: {address} {locality}, {region} {postalcode} {country}.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	public static function format_address( array $s ): string {
		$text = strtr(
			(string) $s['local_address_format'],
			array(
				'{address}'    => (string) $s['local_street'],
				'{locality}'   => (string) $s['local_locality'],
				'{region}'     => (string) $s['local_region'],
				'{postalcode}' => (string) $s['local_postal'],
				'{country}'    => (string) $s['local_country'],
			)
		);
		$text = (string) preg_replace( '/\s*,\s*(,\s*)+/', ', ', $text );
		return trim( (string) preg_replace( '/\s+/', ' ', $text ), " ,\t\n" );
	}

	// ---------------------------------------------------------------------
	// [rank_math_contact_info]
	// ---------------------------------------------------------------------

	/**
	 * Contact info shortcode: show="all|name|address|hours|phone|email|social", class="".
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function contact_info_shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'show'  => 'all',
				'class' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'rank_math_contact_info'
		);
		return self::contact_info_html( $this->seo->get_settings(), (string) $atts['show'], (string) $atts['class'] );
	}

	/**
	 * Contact info HTML (pure function for tests).
	 *
	 * @param array  $s     Settings.
	 * @param string $show  Parts.
	 * @param string $class Extra class.
	 * @return string
	 */
	public static function contact_info_html( array $s, string $show = 'all', string $class = '' ): string {
		$parts = array_map( 'trim', explode( ',', strtolower( $show ) ) );
		$all   = in_array( 'all', $parts, true );
		$want  = static fn( string $p ): bool => $all || in_array( $p, $parts, true );
		$html  = array();

		$name = '' !== trim( (string) $s['local_name'] ) ? (string) $s['local_name'] : WPST_SEO::site_name();
		if ( $want( 'name' ) && '' !== $name ) {
			$html[] = '<div class="rank-math-contact-name"><strong>' . esc_html( $name ) . '</strong></div>';
		}
		$addr = self::format_address( $s );
		if ( $want( 'address' ) && '' !== $addr ) {
			$html[] = '<div class="rank-math-contact-address"><address>' . esc_html( $addr ) . '</address></div>';
		}
		if ( $want( 'hours' ) && '' !== trim( (string) $s['local_hours'] ) ) {
			$rows = '';
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $s['local_hours'] ) ?: array() as $line ) {
				if ( preg_match( '/^\s*(\S+)\s+(.+)$/u', $line, $m ) ) {
					$rows .= '<div class="rank-math-opening-hours"><span class="rank-math-opening-days">' . esc_html( $m[1] ) . '</span> <span class="rank-math-opening-time">' . esc_html( trim( $m[2] ) ) . '</span></div>';
				}
			}
			if ( '' !== $rows ) {
				$html[] = '<div class="rank-math-contact-hours">' . $rows . '</div>';
			}
		}
		if ( $want( 'phone' ) ) {
			$phones = array();
			if ( '' !== trim( (string) $s['local_phone'] ) ) {
				$phones[] = trim( (string) $s['local_phone'] );
			}
			foreach ( self::contact_points( (string) $s['local_phones'] ) as $p ) {
				$phones[] = $p['telephone'];
			}
			$items = '';
			foreach ( array_unique( $phones ) as $p ) {
				$items .= '<a href="tel:' . esc_attr( (string) preg_replace( '/[^0-9+]/', '', $p ) ) . '">' . esc_html( $p ) . '</a> ';
			}
			if ( '' !== $items ) {
				$html[] = '<div class="rank-math-phone-number">' . trim( $items ) . '</div>';
			}
		}
		if ( $want( 'email' ) && '' !== trim( (string) $s['local_email'] ) ) {
			$email  = trim( (string) $s['local_email'] );
			$html[] = '<div class="rank-math-email"><a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a></div>';
		}
		if ( $want( 'social' ) ) {
			$links = '';
			foreach ( self::same_as( $s ) as $url ) {
				$host   = (string) preg_replace( '/^www\./', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
				$links .= '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( '' !== $host ? $host : $url ) . '</a> ';
			}
			if ( '' !== $links ) {
				$html[] = '<div class="rank-math-social-icons">' . trim( $links ) . '</div>';
			}
		}
		if ( empty( $html ) ) {
			return '';
		}
		$cls = trim( 'rank-math-contact-info ' . (string) preg_replace( '/[^A-Za-z0-9_ -]/', '', $class ) );
		return '<div class="' . esc_attr( $cls ) . '">' . implode( '', $html ) . '</div>';
	}

	// ---------------------------------------------------------------------
	// WooCommerce brand / GTIN
	// ---------------------------------------------------------------------

	/**
	 * Add brand and GTIN to WooCommerce's Product structured data.
	 *
	 * @param array             $markup  Product markup.
	 * @param WC_Product|object $product Product.
	 * @return array
	 */
	public function filter_wc_product_data( $markup, $product ): array {
		$markup = (array) $markup;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return $markup;
		}
		$s     = $this->seo->get_settings();
		$id    = (int) $product->get_id();
		$brand = self::product_brand( $id, (string) $s['wc_brand_taxonomy'], (string) $s['wc_brand_default'] );
		if ( '' !== $brand && empty( $markup['brand'] ) ) {
			$markup['brand'] = array(
				'@type' => 'Brand',
				'name'  => $brand,
			);
		}
		$gtin = trim( (string) get_post_meta( $id, '_rank_math_gtin_code', true ) );
		if ( '' === $gtin && method_exists( $product, 'get_global_unique_id' ) ) {
			$gtin = trim( (string) $product->get_global_unique_id() );
		}
		if ( '' !== $gtin ) {
			$type            = in_array( $s['wc_gtin_type'], array( 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'isbn', 'mpn' ), true ) ? (string) $s['wc_gtin_type'] : 'gtin';
			$markup[ $type ] = $gtin;
		}
		return $markup;
	}

	/**
	 * Brand name: first term of the brand taxonomy (auto: product_brand, pwb-brand, yith_product_brand, pa_brand), else the default.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $taxonomy   Configured taxonomy ('' = auto).
	 * @param string $default    Fallback brand.
	 * @return string
	 */
	public static function product_brand( int $product_id, string $taxonomy, string $default ): string {
		$taxes = '' !== $taxonomy ? array( $taxonomy ) : array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_brand' );
		foreach ( $taxes as $tax ) {
			if ( function_exists( 'taxonomy_exists' ) && ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$terms = function_exists( 'get_the_terms' ) ? get_the_terms( $product_id, $tax ) : false;
			if ( is_array( $terms ) && ! empty( $terms ) && is_object( $terms[0] ) ) {
				return html_entity_decode( (string) $terms[0]->name, ENT_QUOTES, 'UTF-8' );
			}
		}
		return trim( $default );
	}

	/**
	 * GTIN field in the product's Inventory tab (same meta key as Rank Math).
	 *
	 * @return void
	 */
	public function render_gtin_field(): void {
		if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
			return;
		}
		woocommerce_wp_text_input(
			array(
				'id'          => '_rank_math_gtin_code',
				'label'       => 'GTIN / ISBN / MPN',
				'desc_tip'    => true,
				'description' => '输出到产品结构化数据。',
			)
		);
	}

	/**
	 * Save the GTIN field.
	 *
	 * @param WC_Product|object $product Product.
	 * @return void
	 */
	public function save_gtin_field( $product ): void {
		if ( ! is_object( $product ) || ! method_exists( $product, 'update_meta_data' ) || ! isset( $_POST['_rank_math_gtin_code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the product save.
			return;
		}
		$product->update_meta_data( '_rank_math_gtin_code', sanitize_text_field( wp_unslash( (string) $_POST['_rank_math_gtin_code'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}
}
