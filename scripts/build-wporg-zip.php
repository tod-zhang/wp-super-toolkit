<?php
/**
 * Build a WordPress.org Plugin Directory compliant 6-in-1 Store Edition ZIP
 * (`dist/xiaxia-site-toolkit.zip`) from the WP Super Toolkit codebase.
 *
 * Key WordPress.org compliance steps applied ONLY inside the generated Store ZIP
 * (never modifying the full 7-in-1 GitHub source files):
 * 1. Trademark-safe name & slug: `Xiaxia Site Toolkit` / `xiaxia-site-toolkit` (author `xiaxiaseo`)
 * 2. Completely excludes the `code-snippets` arbitrary PHP/JS execution module (zero `eval()`)
 * 3. Excludes third-party compat classes/namespaces (`Red_Item`, `namespace RankMath`)
 * 4. Uses own REST namespaces (`xiaxia-toolkit/v1`, `xiaxia-seo/v1`) and cleans competitor brand names
 * 5. Includes full WordPress.org `readme.txt` with `== External Services ==` disclosure
 * 6. Runs `php -l` syntax check + `eval(` zero-occurrence audit across every packaged PHP file
 */

declare(strict_types=1);

$plugin_root = realpath( dirname( __DIR__ ) );
if ( false === $plugin_root ) {
	fwrite( STDERR, "Could not resolve plugin root.\n" );
	exit( 1 );
}

$contributor  = $argv[1] ?? 'xiaxiaseo';
$tested_up_to = $argv[2] ?? '7.1';
$slug         = 'xiaxia-site-toolkit';
$dist_dir     = $plugin_root . '/dist';
@mkdir( $dist_dir, 0755, true );

// Remove any earlier draft ZIP name.
if ( file_exists( $dist_dir . '/omni-site-toolkit.zip' ) ) {
	@unlink( $dist_dir . '/omni-site-toolkit.zip' );
}

$zip_path = $dist_dir . '/' . $slug . '.zip';
if ( file_exists( $zip_path ) ) {
	@unlink( $zip_path );
}

$readme_txt = <<<README
=== Xiaxia Site Toolkit ===
Contributors: {$contributor}
Tags: redirect, seo, webp, cache, featured-image
Requires at least: 6.2
Tested up to: {$tested_up_to}
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All-in-one self-hosted toolkit: redirects & 404 monitor, SEO & sitemaps, last modified info, auto featured image, local WebP/AVIF & page cache.

== Description ==

Xiaxia Site Toolkit consolidates six essential WordPress site management, SEO, media optimization, and performance caching modules into a single lightweight, self-hosted plugin with zero paid cloud API dependencies.

= Included Modules =

1. **Redirection & 404 Monitor** — High-speed indexed path and regex redirection engine (`301`, `302`, `307`, `308`, `410`), query parameter handling (`exact`, `ignore`, `pass`), conditional matchers, automatic post/page slug-change monitoring, 404 error logging, and CSV/JSON/Apache/Nginx export.
2. **SEO Metadata, Schema & XML Sitemaps** — Custom SEO titles and meta descriptions with template variables, OpenGraph and Twitter cards, JSON-LD `@graph` structured data, `/sitemap_index.xml` with image sitemap support, virtual `robots.txt`, breadcrumbs, local 0-100 SEO score analyzer, missing image `alt` auto-fill, headless `/wp-json/xiaxia-seo/v1/getHead` endpoint, and optional IndexNow notifications.
3. **Last Modified Info** — Automatically display post and page last modified dates before or after content, replace publish dates, freeze modified dates during minor edits, sortable admin column, and shortcodes (`[lmt-post-modified-info]`).
4. **Auto Featured Image from First Image** — Automatically extracts and assigns the first image from Gutenberg blocks, classic HTML, galleries, or builder content as the featured image for posts and pages lacking a thumbnail, plus a bulk backfill tool.
5. **Smart Local Image Optimizer (WebP & AVIF)** — Uses local PHP Imagick or GD to inspect image color complexity, alpha transparency, and texture entropy to apply adaptive compression per image while generating WebP and AVIF versions, complete with original backup, one-click restore, `<picture>` delivery, and Apache/Nginx rewrite rule snippets.
6. **Performance & Static Page Cache Suite** — Static HTML and Gzip disk page caching (`advanced-cache.php`), sitemap preloading, hover link prefetching, HTML/CSS/JS minification, Defer and Delay JS execution, optional local Unused CSS filtering with safelist, LCP-aware native LazyLoad, YouTube thumbnail facade, missing image dimensions, Heartbeat control, CDN URL rewrite, and scheduled database cleanup.

== External Services ==

This plugin runs almost entirely locally on your WordPress server. Two optional, opt-in features interact with third-party services only when explicitly enabled by the site administrator:

1. **IndexNow API (`https://api.indexnow.org/indexnow`)** — Disabled by default. When enabled in **Xiaxia Site Toolkit > SEO**, the plugin sends your published or updated post URL and your site's IndexNow key to the IndexNow endpoint to notify participating search engines of content updates.
   * Service information & terms: https://www.indexnow.org/terms
   * Privacy notice: https://www.indexnow.org/privacy
2. **YouTube Preview Facade (`https://i.ytimg.com/` and `https://www.youtube-nocookie.com/`)** — Only active when a post already contains a YouTube embed iframe and the YouTube preview optimization is enabled. Loads the video thumbnail from `i.ytimg.com` and loads the privacy-enhanced `youtube-nocookie.com` player only after a visitor clicks Play.
   * Terms of Service: https://www.youtube.com/t/terms
   * Privacy Policy: https://policies.google.com/privacy

== Installation ==

1. Upload the `xiaxia-site-toolkit` folder to `/wp-content/plugins/` or upload `xiaxia-site-toolkit.zip` via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Open **超级工具箱 (Xiaxia Site Toolkit)** in your WordPress dashboard to configure the six modules.

== Frequently Asked Questions ==

= Does image optimization require an external API key or paid account? =

No. All image compression and WebP/AVIF conversions run locally using your server's PHP Imagick or GD extension.

= Will uninstalling remove my database tables or SEO metadata? =

No. By default, uninstalling leaves your redirects, SEO metadata, and settings intact unless you explicitly opt in to cleaning plugin options.

== Changelog ==

= 1.0.0 =
* Initial public release for the WordPress.org Plugin Directory featuring six integrated modules: Redirection & 404 Monitor, SEO & Sitemaps, Last Modified Info, Auto Featured Image, Local Smart WebP/AVIF Image Optimizer, and Static Page Cache & Performance Suite.
README;

$zip = new ZipArchive();
if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fwrite( STDERR, "Failed to open {$zip_path}\n" );
	exit( 1 );
}

$zip->addFromString( $slug . '/readme.txt', $readme_txt );

$iter = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::LEAVES_ONLY
);

foreach ( $iter as $file ) {
	/** @var SplFileInfo $file */
	$abs = $file->getPathname();
	$rel = substr( $abs, strlen( $plugin_root ) + 1 );

	if (
		str_starts_with( $rel, 'includes/modules/code-snippets/' ) ||
		'includes/class-wpst-github-updater.php' === $rel ||
		'includes/modules/redirection/compat-classes.php' === $rel ||
		'includes/modules/rank-math/compat-functions.php' === $rel ||
		str_starts_with( $rel, 'tests/' ) ||
		str_starts_with( $rel, 'dist/' ) ||
		str_starts_with( $rel, 'scripts/' ) ||
		str_starts_with( $rel, '.git/' ) ||
		str_starts_with( $rel, '.github/' ) ||
		'.gitignore' === $file->getFilename() ||
		'.DS_Store' === $file->getFilename() ||
		'README.md' === $rel
	) {
		continue;
	}

	$content = (string) file_get_contents( $abs );
	$dest_rel = $rel;

	if ( str_starts_with( $dest_rel, 'includes/modules/rank-math/' ) ) {
		$dest_rel = 'includes/modules/seo/' . substr( $dest_rel, strlen( 'includes/modules/rank-math/' ) );
	}

	if ( 'wp-super-toolkit.php' === $rel ) {
		$dest_rel = $slug . '.php';
		$content  = (string) preg_replace( '/^\s*\*\s*Plugin Name:.*$/m', ' * Plugin Name:       Xiaxia Site Toolkit', $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Plugin URI:.*(?:\r?\n)/m', '', $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Update URI:.*(?:\r?\n)/m', '', $content );
		$content  = str_replace( "require_once WPST_PLUGIN_DIR . 'includes/class-wpst-github-updater.php';\n", '', $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Description:.*$/m', ' * Description:       All-in-one self-hosted toolkit featuring redirection and 404 monitor, SEO metadata and XML sitemaps, last modified info, auto featured image, local WebP/AVIF image optimization, and static page caching.', $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Requires at least:.*$/m', ' * Requires at least: 6.2', $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Author:.*$/m', ' * Author:            ' . $contributor, $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Text Domain:.*$/m', ' * Text Domain:       ' . $slug, $content );
		$content  = (string) preg_replace( '/^\s*\*\s*Domain Path:.*(?:\r?\n)/m', '', $content );
	}

	if ( 'includes/class-wpst-loader.php' === $rel ) {
		// Remove load_plugin_textdomain().
		$content = (string) preg_replace(
			'/\s*if\s*\(\s*function_exists\(\s*\'load_plugin_textdomain\'\s*\)\s*\)\s*\{\s*load_plugin_textdomain\([^;]+;\s*\}\s*/s',
			"\n\t\t",
			$content
		);
		// Remove Code Snippets module block.
		$content = (string) preg_replace(
			'#// 1\. Code Snippets module.*?// 2\. Redirection module\.#s',
			'// 1. Redirection module.',
			$content
		);
		// Remove GitHub auto-updater block (WordPress.org Guideline 8).
		$content = (string) preg_replace(
			'#// Native GitHub Releases One-Click Auto-Updater\..*?// Admin Dashboard & Notices\.#s',
			'// Admin Dashboard & Notices.',
			$content
		);
		// Remove compat-classes.php & compat-functions.php require lines for Redirection & Rank Math.
		$content = str_replace( "require_once WPST_PLUGIN_DIR . 'includes/modules/redirection/compat-classes.php';", '', $content );
		$content = str_replace( "require_once WPST_PLUGIN_DIR . 'includes/modules/rank-math/compat-functions.php';", '', $content );
		// Point rank-math module path to seo/.
		$content = str_replace( 'includes/modules/rank-math/', 'includes/modules/seo/', $content );
		// Remove code_snippets switch & conflict notice.
		$content = str_replace( "'code_snippets'       => true,\n", '', $content );
		$content = (string) preg_replace(
			'#if\s*\(\s*defined\(\s*\'CODE_SNIPPETS_VERSION\'\s*\).*?\}\s*#s',
			'',
			$content
		);
	}

	if ( 'includes/class-wpst-installer.php' === $rel ) {
		$content = str_replace( "'code_snippets'       => true,\n", '', $content );
		$content = (string) preg_replace( '#// 1\. Code Snippets compatible table:.*?// 2\. Redirection compatible tables\.#s', '// 1. Redirection tables.', $content );
		$content = str_replace( "\t\t\t\$snippets_table => \$sql_snippets,\n", '', $content );
		$content = (string) preg_replace( '#if\s*\(\s*is_multisite\(\)\s*&&\s*\$network_wide\s*\)\s*\{.*?\}\s*#s', '', $content );
	}

	if ( 'includes/modules/redirection/class-wpst-redirection-rest.php' === $rel ) {
		$content = str_replace( "public const NAMESPACE = 'redirection/v1';", "public const NAMESPACE = 'xiaxia-toolkit/v1';", $content );
	}

	if ( 'includes/modules/rank-math/class-wpst-rankmath-rest.php' === $rel ) {
		$content = str_replace( "public const NAMESPACE = 'rankmath/v1';", "public const NAMESPACE = 'xiaxia-seo/v1';", $content );
	}

	if ( 'admin/class-wpst-admin.php' === $rel ) {
		$content = (string) preg_replace( "/\t*'wp-super-toolkit-snippets'\s*=>[^\n]+\n/", '', $content );
		$content = (string) preg_replace( '#\$wp_admin_bar->add_node\(\s*array\(\s*\'id\'\s*=>\s*\'wpst-safe-mode\'.*?\)\s*\);\s*#s', '', $content );
		$content = str_replace( 'WP Super Toolkit', 'Xiaxia Site Toolkit', $content );
	}

	if ( 'admin/views/dashboard.php' === $rel ) {
		$content = (string) preg_replace( "/\t*'snippets'\s*=>[^\n]+\n/", '', $content );
		$content = (string) preg_replace( "/\t*'code_snippets'\s*=>[^\n]+\n/", '', $content );
		$content = (string) preg_replace( '#<!-- WPST_GH_UPDATER_UI_START -->.*?<!-- WPST_GH_UPDATER_UI_END -->#s', '', $content );
		$content = (string) preg_replace( '#<!-- WPST_GH_UPDATER_BTN_START -->.*?<!-- WPST_GH_UPDATER_BTN_END -->#s', '', $content );
		$content = str_replace(
			array(
				'WP Super Toolkit',
				'Code Snippets · ',
				'Rank Math SEO',
				'Rank Math',
				'WP Rocket',
				'Imagify',
				'redirection/v1',
				'rankmath/v1',
			),
			array(
				'Xiaxia Site Toolkit',
				'',
				'SEO 优化',
				'SEO',
				'静态缓存与性能',
				'本机智能',
				'xiaxia-toolkit/v1',
				'xiaxia-seo/v1',
			),
			$content
		);
	}

	if ( 'admin/assets/js/admin.js' === $rel ) {
		$content = str_replace( 'redirection/v1/', 'xiaxia-toolkit/v1/', $content );
	}

	if ( 'php' === $file->getExtension() ) {
		$content = str_replace( ", 'wp-super-toolkit'", ", '{$slug}'", $content );
		$content = str_replace( 'WP Super Toolkit', 'Xiaxia Site Toolkit', $content );
	}

	$zip->addFromString( $slug . '/' . $dest_rel, $content );
}

$zip->close();

// Extract to temporary folder and verify EVERY PHP file passes `php -l` and has ZERO `eval(` calls!
$tmp_verify = sys_get_temp_dir() . '/wpst-wporg-verify-' . getmypid();
@mkdir( $tmp_verify, 0755, true );

$verify = new ZipArchive();
if ( true !== $verify->open( $zip_path ) ) {
	fwrite( STDERR, "Failed to open {$zip_path} for verification.\n" );
	exit( 1 );
}
$num = $verify->numFiles;
$verify->extractTo( $tmp_verify );
$verify->close();

$v_iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp_verify, FilesystemIterator::SKIP_DOTS ) );
$php_checked = 0;
$lint_errors = 0;
$eval_hits   = 0;

foreach ( $v_iter as $vf ) {
	/** @var SplFileInfo $vf */
	if ( $vf->isFile() && 'php' === $vf->getExtension() ) {
		++$php_checked;
		$out  = array();
		$code = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' -d error_reporting=E_ALL -l ' . escapeshellarg( $vf->getPathname() ) . ' 2>&1', $out, $code );
		if ( 0 !== $code ) {
			++$lint_errors;
			fwrite( STDERR, "[LINT FAIL] {$vf->getPathname()}: " . implode( ' ', $out ) . "\n" );
		}
		$src = (string) file_get_contents( $vf->getPathname() );
		if ( preg_match( '/\beval\s*\(/i', $src ) ) {
			++$eval_hits;
			fwrite( STDERR, "[SECURITY FAIL] eval() found in {$vf->getPathname()}\n" );
		}
	}
}

// Cleanup temp verify dir.
$clean = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $tmp_verify, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::CHILD_FIRST
);
foreach ( $clean as $ci ) {
	/** @var SplFileInfo $ci */
	$ci->isDir() ? @rmdir( $ci->getPathname() ) : @unlink( $ci->getPathname() );
}
@rmdir( $tmp_verify );

if ( $lint_errors > 0 || $eval_hits > 0 ) {
	fwrite( STDERR, "Verification failed: lint_errors={$lint_errors}, eval_hits={$eval_hits}\n" );
	exit( 1 );
}

echo "OK: Built {$zip_path} ({$num} files, {$php_checked} PHP files linted, 0 errors, 0 eval(), " . filesize( $zip_path ) . " bytes)\n";
