<?php
/**
 * Rank Math-format sitemap URLs: /sitemap_index.xml, /{type}-sitemap.xml, /{type}-sitemap2.xml …
 * and /main-sitemap.xsl. Data comes from core's sitemap providers (so every wp_sitemaps_* filter,
 * including this module's exclusions and lastmod, still applies); only the URLs and markup are
 * Rank Math's. Core /wp-sitemap*.xml URLs 301 to the matching Rank Math URL.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Sitemap {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'parse_request', array( $this, 'handle_request' ), 1 );
		// Clear cached sitemap copies (page cache, SiteGround, Cloudflare) when content changes.
		add_filter( 'wpst_post_purge_tree_urls', array( $this, 'add_purge_urls' ), 10, 2 );
		if ( ! class_exists( 'WPST_Page_Cache' ) ) {
			// Performance module off: still tell SiteGround / Cloudflare.
			foreach ( array( 'save_post', 'wp_trash_post', 'before_delete_post' ) as $hook ) {
				add_action( $hook, array( $this, 'purge_upstream' ), 30 );
			}
		}
	}

	/**
	 * Append the sitemaps a post change affects to the page cache's purge list.
	 *
	 * @param array $urls    URLs.
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	public function add_purge_urls( $urls, $post_id = 0 ): array {
		return array_merge( (array) $urls, $this->sitemap_urls_for_post( (int) $post_id ) );
	}

	/**
	 * Purge the affected sitemaps on SiteGround and Cloudflare when the page cache is not loaded.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function purge_upstream( $post_id ): void {
		$urls = $this->sitemap_urls_for_post( (int) $post_id );
		if ( empty( $urls ) || ! defined( 'WPST_PLUGIN_DIR' ) || ! is_readable( WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-siteground.php' ) || ! is_readable( WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-cloudflare.php' ) ) {
			return;
		}
		require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-siteground.php';
		require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-cloudflare.php';
		$sg = new WPST_SiteGround_Cache();
		$cf = new WPST_Cloudflare_Cache();
		foreach ( $urls as $u ) {
			$sg->queue_tree( $u );
			$cf->queue_tree( $u );
		}
		// SiteGround first so Cloudflare never refills from a stale SiteGround copy.
		$sg->flush();
		$cf->flush();
	}

	/**
	 * Prefixes to purge when the sitemap settings change (pure function for tests): the index and
	 * every page of every sitemap that could appear or disappear.
	 *
	 * @param array<int, string> $names Post types, taxonomies and "author".
	 * @return array<int, string> Paths; each is purged with everything after it.
	 */
	public static function settings_purge_paths( array $names ): array {
		$out = array( 'sitemap_index.xml' );
		foreach ( array_unique( array_map( 'strval', $names ) ) as $name ) {
			if ( '' !== $name ) {
				$out[] = $name . '-sitemap';
			}
		}
		return $out;
	}

	/**
	 * Sitemap settings saved: drop every sitemap copy SiteGround / Cloudflare may still hold, so a
	 * newly ticked type shows up in sitemap_index.xml right away.
	 *
	 * @return void
	 */
	public static function purge_all_upstream(): void {
		if ( ! defined( 'WPST_PLUGIN_DIR' ) || ! class_exists( 'WPST_SEO' ) || ! is_readable( WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-siteground.php' ) || ! is_readable( WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-cloudflare.php' ) ) {
			return;
		}
		require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-siteground.php';
		require_once WPST_PLUGIN_DIR . 'includes/modules/performance/class-wpst-cloudflare.php';
		$names = array_merge( array_keys( WPST_SEO::public_post_types() ), array_keys( WPST_SEO::public_taxonomies() ), array( 'author' ) );
		$sg    = new WPST_SiteGround_Cache();
		$cf    = new WPST_Cloudflare_Cache();
		foreach ( self::settings_purge_paths( $names ) as $path ) {
			$sg->queue_tree( home_url( '/' . $path ) );
			$cf->queue_tree( home_url( '/' . $path ) );
		}
		// SiteGround first so Cloudflare never refills from a stale SiteGround copy.
		$sg->flush();
		$cf->flush();
	}

	/**
	 * Sitemap URLs that list a post: the index, its post type's pages, its taxonomies' pages
	 * and the author sitemap.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, string>
	 */
	public function sitemap_urls_for_post( int $post_id ): array {
		$post = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! is_object( $post ) || empty( $post->post_type ) || 'revision' === $post->post_type || 'auto-draft' === ( $post->post_status ?? '' ) || ! function_exists( 'wp_sitemaps_get_server' ) ) {
			return array();
		}
		$server = wp_sitemaps_get_server();
		if ( ! $server->sitemaps_enabled() ) {
			return array();
		}
		$names = array_merge( array( (string) $post->post_type ), function_exists( 'get_object_taxonomies' ) ? (array) get_object_taxonomies( (string) $post->post_type ) : array(), array( 'author' ) );
		$pages = array();
		foreach ( $this->catalog( $server ) as $name => $entry ) {
			if ( in_array( $name, $names, true ) ) {
				$pages[ $name ] = (int) $entry[0]->get_max_num_pages( $entry[1] );
			}
		}
		return array_map(
			static function ( string $path ): string {
				return home_url( '/' . $path );
			},
			self::purge_paths( $pages )
		);
	}

	/**
	 * Paths to purge (pure function for tests): the index plus every page of each sitemap and one
	 * more, in case the change removed the last entry of a page.
	 *
	 * @param array<string, int> $pages Sitemap name → page count.
	 * @return array<int, string>
	 */
	public static function purge_paths( array $pages ): array {
		$out = array( 'sitemap_index.xml' );
		foreach ( $pages as $name => $count ) {
			for ( $p = 1; $p <= max( 1, (int) $count + 1 ); $p++ ) {
				$out[] = self::sitemap_path( (string) $name, $p );
			}
		}
		return $out;
	}

	/**
	 * What a request path asks for (pure function for tests).
	 *
	 * @param string $path Path relative to the site root.
	 * @return array{kind: string, name?: string, page?: int, target?: string}
	 *         kind: index | sitemap | xsl | redirect | none. redirect carries target (path).
	 */
	public static function parse_path( string $path ): array {
		$path = trim( $path, '/' );
		if ( 'sitemap_index.xml' === $path ) {
			return array( 'kind' => 'index' );
		}
		if ( 'main-sitemap.xsl' === $path ) {
			return array( 'kind' => 'xsl' );
		}
		if ( 'wp-sitemap.xml' === $path || 'sitemap.xml' === $path || 'sitemap.xsl' === $path ) {
			return array( 'kind' => 'redirect', 'target' => 'sitemap_index.xml' );
		}
		if ( preg_match( '#^wp-sitemap-([a-z]+?)-([a-z\d_-]+?)-(\d+)\.xml$#', $path, $m ) ) {
			return array( 'kind' => 'redirect', 'target' => self::sitemap_path( $m[2], (int) $m[3] ) );
		}
		if ( preg_match( '#^wp-sitemap-users-(\d+)\.xml$#', $path, $m ) ) {
			return array( 'kind' => 'redirect', 'target' => self::sitemap_path( 'author', (int) $m[1] ) );
		}
		if ( 0 !== strpos( $path, 'wp-sitemap' ) && preg_match( '#^([a-z0-9_-]+?)-sitemap([0-9]*)\.xml$#i', $path, $m ) ) {
			$page = '' === $m[2] ? 1 : (int) $m[2];
			return array( 'kind' => 'sitemap', 'name' => strtolower( $m[1] ), 'page' => max( 1, $page ) );
		}
		return array( 'kind' => 'none' );
	}

	/**
	 * Rank Math sitemap path: page 1 has no number.
	 *
	 * @param string $name Sitemap name (post type, taxonomy or "author").
	 * @param int    $page Page.
	 * @return string
	 */
	public static function sitemap_path( string $name, int $page = 1 ): string {
		return $name . '-sitemap' . ( $page > 1 ? (string) $page : '' ) . '.xml';
	}

	/**
	 * Serve the Rank Math-format URLs.
	 *
	 * @return void
	 */
	public function handle_request(): void {
		$path = WPST_SEO_Site::request_path();
		if ( '' === $path || false === stripos( $path, 'sitemap' ) ) {
			return;
		}
		$req = self::parse_path( $path );
		if ( 'none' === $req['kind'] || ! function_exists( 'wp_sitemaps_get_server' ) ) {
			return;
		}
		$server = wp_sitemaps_get_server();
		if ( ! $server->sitemaps_enabled() ) {
			return;
		}
		if ( 'redirect' === $req['kind'] ) {
			wp_safe_redirect( home_url( '/' . $req['target'] ), 301 );
			exit;
		}
		if ( 'xsl' === $req['kind'] ) {
			$this->send( self::xsl(), 'text/xsl' );
		}
		$xsl     = home_url( '/main-sitemap.xsl' );
		$catalog = $this->catalog( $server );
		if ( 'index' === $req['kind'] ) {
			$this->send( self::index_xml( $this->index_entries( $catalog ), $xsl ) );
		}
		$name = (string) $req['name'];
		$page = (int) $req['page'];
		if ( ! isset( $catalog[ $name ] ) ) {
			// Sitemaps this site does not have (Yoast/Rank Math extras, switched-off types): go to the index.
			wp_safe_redirect( home_url( '/sitemap_index.xml' ), 301 );
			exit;
		}
		list( $provider, $subtype ) = $catalog[ $name ];
		$urls                       = $page <= (int) $provider->get_max_num_pages( $subtype ) ? (array) $provider->get_url_list( $page, $subtype ) : array();
		if ( empty( $urls ) ) {
			wp_safe_redirect( home_url( '/sitemap_index.xml' ), 302 );
			exit;
		}
		$this->send( self::urlset_xml( $urls, $xsl ) );
	}

	/**
	 * Sitemap name → [provider, subtype]. Post types first, then taxonomies, then authors.
	 *
	 * @param WP_Sitemaps $server Core sitemap server.
	 * @return array<string, array{0: WP_Sitemaps_Provider, 1: string}>
	 */
	private function catalog( $server ): array {
		$map = array();
		foreach ( (array) $server->registry->get_providers() as $pname => $provider ) {
			if ( 'users' === $pname ) {
				$map['author'] = $map['author'] ?? array( $provider, '' );
				continue;
			}
			$subs = (array) $provider->get_object_subtypes();
			if ( empty( $subs ) ) {
				$map[ (string) $pname ] = $map[ (string) $pname ] ?? array( $provider, '' );
				continue;
			}
			foreach ( array_keys( $subs ) as $sub ) {
				$sub         = strtolower( (string) $sub );
				$map[ $sub ] = $map[ $sub ] ?? array( $provider, $sub );
			}
		}
		return $map;
	}

	/**
	 * Index entries: one per sitemap page, with lastmod for post types.
	 *
	 * @param array $catalog From catalog().
	 * @return array<int, array{loc: string, lastmod?: string}>
	 */
	private function index_entries( array $catalog ): array {
		global $wpdb;
		$out = array();
		foreach ( $catalog as $name => $entry ) {
			list( $provider, $subtype ) = $entry;
			$pages                      = (int) $provider->get_max_num_pages( $subtype );
			$lastmod                    = '';
			if ( $provider instanceof WP_Sitemaps_Posts && '' !== $subtype ) {
				$gmt = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $subtype ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
					$lastmod = gmdate( 'c', (int) strtotime( $gmt . ' UTC' ) );
				}
			}
			for ( $p = 1; $p <= $pages; $p++ ) {
				$row = array( 'loc' => home_url( '/' . self::sitemap_path( (string) $name, $p ) ) );
				if ( '' !== $lastmod ) {
					$row['lastmod'] = $lastmod;
				}
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Print and stop.
	 *
	 * @param string $body Body.
	 * @param string $type Content type.
	 * @return void
	 */
	private function send( string $body, string $type = 'application/xml' ): void {
		status_header( 200 );
		// Never let SiteGround / Cloudflare / browsers keep a copy: a stale sitemap hides new posts.
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0, private', true );
		header( 'Content-Type: ' . $type . '; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow', true );
		if ( 'application/xml' === $type ) {
			// Shows whether a copy is fresh or came out of a cache (SiteGround, Cloudflare, a CDN).
			$body .= '<!-- Generated ' . gmdate( 'Y-m-d H:i:s' ) . " UTC -->\n";
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builders.
		exit;
	}

	/**
	 * XML-escape.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function x( string $s ): string {
		return htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Sitemap index XML (pure function for tests).
	 *
	 * @param array  $entries loc / lastmod.
	 * @param string $xsl     Stylesheet URL.
	 * @return string
	 */
	public static function index_xml( array $entries, string $xsl ): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<?xml-stylesheet type="text/xsl" href="' . self::x( $xsl ) . '"?>' . "\n";
		$xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( $entries as $e ) {
			$xml .= "\t<sitemap>\n\t\t<loc>" . self::x( (string) ( $e['loc'] ?? '' ) ) . "</loc>\n";
			if ( ! empty( $e['lastmod'] ) ) {
				$xml .= "\t\t<lastmod>" . self::x( (string) $e['lastmod'] ) . "</lastmod>\n";
			}
			$xml .= "\t</sitemap>\n";
		}
		return $xml . "</sitemapindex>\n<!-- XML Sitemap generated by WP Super Toolkit -->\n";
	}

	/**
	 * URL set XML (pure function for tests).
	 *
	 * @param array  $urls Core provider rows (loc, lastmod, changefreq, priority).
	 * @param string $xsl  Stylesheet URL.
	 * @return string
	 */
	public static function urlset_xml( array $urls, string $xsl ): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<?xml-stylesheet type="text/xsl" href="' . self::x( $xsl ) . '"?>' . "\n";
		$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( $urls as $u ) {
			$u = (array) $u;
			if ( empty( $u['loc'] ) ) {
				continue;
			}
			$xml .= "\t<url>\n\t\t<loc>" . self::x( (string) $u['loc'] ) . "</loc>\n";
			foreach ( array( 'lastmod', 'changefreq', 'priority' ) as $k ) {
				if ( isset( $u[ $k ] ) && '' !== (string) $u[ $k ] ) {
					$xml .= "\t\t<{$k}>" . self::x( (string) $u[ $k ] ) . "</{$k}>\n";
				}
			}
			$xml .= "\t</url>\n";
		}
		return $xml . "</urlset>\n<!-- XML Sitemap generated by WP Super Toolkit -->\n";
	}

	/**
	 * Stylesheet that renders the index and URL sets as a table in browsers.
	 *
	 * @return string
	 */
	public static function xsl(): string {
		return <<<'XSL'
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="2.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9">
<xsl:output method="html" version="1.0" encoding="UTF-8" indent="yes"/>
<xsl:template match="/">
<html>
<head>
<title>XML Sitemap</title>
<meta name="robots" content="noindex,follow"/>
<style>
body{font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d2327;margin:0;padding:24px;}
h1{font-size:20px;margin:0 0 4px;}p{color:#646970;margin:0 0 16px;}
table{border-collapse:collapse;width:100%;max-width:1100px;}
th,td{text-align:left;padding:8px 10px;border-bottom:1px solid #dcdcde;word-break:break-all;}
th{background:#f6f7f7;font-weight:600;}a{color:#2271b1;text-decoration:none;}a:hover{text-decoration:underline;}
</style>
</head>
<body>
<h1>XML Sitemap</h1>
<xsl:choose>
<xsl:when test="count(sitemap:sitemapindex/sitemap:sitemap) &gt; 0">
<p>This index contains <xsl:value-of select="count(sitemap:sitemapindex/sitemap:sitemap)"/> sitemaps.</p>
<table><tr><th>Sitemap</th><th>Last modified</th></tr>
<xsl:for-each select="sitemap:sitemapindex/sitemap:sitemap">
<tr><td><a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc"/></a></td><td><xsl:value-of select="concat(substring(sitemap:lastmod,0,11),' ',substring(sitemap:lastmod,12,5))"/></td></tr>
</xsl:for-each>
</table>
</xsl:when>
<xsl:otherwise>
<p>This sitemap contains <xsl:value-of select="count(sitemap:urlset/sitemap:url)"/> URLs. <a href="sitemap_index.xml">Back to the index</a></p>
<table><tr><th>URL</th><th>Last modified</th></tr>
<xsl:for-each select="sitemap:urlset/sitemap:url">
<tr><td><a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc"/></a></td><td><xsl:value-of select="concat(substring(sitemap:lastmod,0,11),' ',substring(sitemap:lastmod,12,5))"/></td></tr>
</xsl:for-each>
</table>
</xsl:otherwise>
</xsl:choose>
</body>
</html>
</xsl:template>
</xsl:stylesheet>
XSL;
	}
}
