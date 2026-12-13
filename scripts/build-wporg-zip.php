<?php
/**
 * Build the WordPress.org edition (`dist/xiaxia-site-toolkit.zip`) from this codebase.
 *
 * The GitHub edition (WP Super Toolkit) and the WordPress.org edition (Xiaxia Site Toolkit) share
 * one source tree. Everything that must not ship on WordPress.org sits between
 * wpst-github-only markers and is cut out here:
 *
 *     /* wpst-github-only:start *\/ ... /* wpst-github-only:end *\/              (PHP, JS)
 *     <?php /* wpst-github-only:start *\/ ?> ... <?php /* wpst-github-only:end *\/ ?>  (views)
 *
 * That covers the GitHub updater, the Code Snippets module, functions / classes / shortcodes that
 * reuse other plugins' names (Red_Item, get_the_last_modified_info(), rank_math_the_breadcrumbs(),
 * [lmt-*], [rank_math_*]) and load_plugin_textdomain().
 *
 * The WordPress.org edition is a separate product with its own installs, so it also gets its own
 * prefix: WPST / wpst becomes XIAXSITO / xiaxsito everywhere (classes, functions, constants,
 * options, meta keys, hooks, handles, CSS classes, file names), the text domain becomes the slug,
 * and the REST namespaces and database tables get the prefix too.
 *
 * Usage: php scripts/build-wporg-zip.php [contributor] [tested-up-to]
 */

declare(strict_types=1);

$plugin_root = realpath( dirname( __DIR__ ) );
if ( false === $plugin_root ) {
	fwrite( STDERR, "Could not resolve plugin root.\n" );
	exit( 1 );
}

$args         = array_values( array_filter( array_slice( $argv, 1 ), static fn( $a ) => ! str_starts_with( $a, '--' ) ) );
$contributor  = $args[0] ?? 'xiaxiaseo';
$tested_up_to = $args[1] ?? '6.9';
$slug         = 'xiaxia-site-toolkit';
$name         = 'Xiaxia Site Toolkit';
$dist_dir     = $plugin_root . '/dist';
@mkdir( $dist_dir, 0755, true );

$main_src = (string) file_get_contents( $plugin_root . '/wp-super-toolkit.php' );
if ( ! preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $main_src, $vm ) ) {
	fwrite( STDERR, "Could not read the plugin version.\n" );
	exit( 1 );
}
$version = $vm[1];

$zip_path = $dist_dir . '/' . $slug . '.zip';
if ( file_exists( $zip_path ) ) {
	unlink( $zip_path );
}

/** Files and folders that are not part of the WordPress.org edition. */
$excluded = array(
	'includes/modules/code-snippets/',
	'includes/class-wpst-github-updater.php',
	'includes/modules/redirection/compat-classes.php',
	'includes/modules/last-modified/compat-functions.php',
	'includes/modules/seo/compat-functions.php',
	'tests/',
	'dist/',
	'scripts/',
	'vendor/',
	'node_modules/',
	'.git/',
	'.github/',
	'.gitignore',
	'README.md',
);

/**
 * Remove every wpst-github-only block.
 *
 * @param string $code Source.
 * @return string
 */
function wporg_strip_github_only( string $code ): string {
	$s = '/\* wpst-github-only:start \*/';
	$e = '/\* wpst-github-only:end \*/';
	$patterns = array(
		// Whole lines: view blocks, then PHP / JS blocks.
		'#(?m)^[ \t]*<\?php ' . $s . ' \?>[ \t]*\n.*?^[ \t]*<\?php ' . $e . ' \?>[ \t]*\n#s',
		'#(?m)^[ \t]*' . $s . '[ \t]*\n.*?^[ \t]*' . $e . '[ \t]*\n#s',
		// Inside a line.
		'#<\?php ' . $s . ' \?>.*?<\?php ' . $e . ' \?>#s',
		'#[ \t]*' . $s . '.*?' . $e . '#s',
	);
	foreach ( $patterns as $p ) {
		$code = (string) preg_replace( $p, '', $code );
	}
	return $code;
}

/**
 * Give the WordPress.org edition its own names.
 *
 * @param string $code Source.
 * @param string $slug Plugin slug.
 * @param string $name Plugin name.
 * @return string
 */
function wporg_rename( string $code, string $slug, string $name ): string {
	// Names borrowed from other plugins for drop-in compatibility get the prefix first.
	$code = str_replace(
		array( 'redirection/v1', 'rankmath/v1', "\$wpdb->prefix . 'redirection_", "'redirection_options'", '<code>wp_redirection_*</code>' ),
		array( 'wpst/v1', 'wpst-seo/v1', "\$wpdb->prefix . 'wpst_redirection_", "'wpst_redirection_options'", '<code>wp_wpst_redirection_*</code>' ),
		$code
	);
	return str_replace(
		array( 'wp-super-toolkit', 'WP Super Toolkit', 'WP_Super_Toolkit', 'wp_super_toolkit', 'WPST', 'Wpst', 'wpst' ),
		array( $slug, $name, 'Xiaxia_Site_Toolkit', 'xiaxia_site_toolkit', 'XIAXSITO', 'Xiaxsito', 'xiaxsito' ),
		$code
	);
}

$readme_txt = <<<README
=== {$name} ===
Contributors: {$contributor}
Tags: redirect, cache, webp, seo, spam
Requires at least: 6.2
Tested up to: {$tested_up_to}
Requires PHP: 8.0
Stable tag: {$version}
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted site toolkit: redirects and 404 log, basic SEO, last modified date, auto featured image, WebP/AVIF, page cache, anti-spam and security.

== Description ==

{$name} bundles the everyday tools of a content site into one plugin. Every module can be switched off on its own, and all processing runs on your own server.

= Modules =

* **Redirects and 404 log**: 301/302/307/308/410 rules with exact or regular-expression matching, groups, hit counts, a 404 log, and import / export (CSV, JSON, Apache, Nginx).
* **Basic SEO**: title and description templates, robots, canonical, Open Graph and Twitter tags, schema.org JSON-LD, breadcrumbs, an XML sitemap, an HTML sitemap page for visitors and site verification tags. Password-protected posts never expose their content in meta tags.
* **Last modified date**: shows when a post was last updated (before or after the content, or with the `[xiaxsito-post-modified-info]` shortcode) and outputs `dateModified`.
* **Auto featured image**: uses the first image of a post as its featured image when it has none, with a bulk tool for older posts.
* **Image optimizer**: compresses uploads with the server's Imagick or GD, creates WebP and AVIF copies, keeps a private backup of the original and restores it in one click.
* **Performance and page cache**: static page cache (`advanced-cache.php`), cache preloading from the sitemap, HTML/CSS/JS minification, deferred and delayed JavaScript, lazy loading, image dimensions, Heartbeat control, CDN rewriting and scheduled database cleanup.
* **Anti-spam**: honeypot, minimum fill time, link limits, block lists and rate limits for comments, without an API key.
* **Security**: hides the WordPress version, generic login errors, login attempt limits, security headers and author-enumeration blocking.

= Compatibility with Rank Math data =

The SEO module reads and writes the same post and term meta keys that Rank Math uses (`rank_math_title`, `rank_math_description`, `rank_math_robots` ...). A site that moves from Rank Math keeps every title and description it already has, and can move back the same way. The module switches itself off while Rank Math, Yoast SEO or another SEO plugin is active, so nothing is printed twice.

== External Services ==

The plugin works without any external service. The features below contact a third party only after the site administrator turns them on.

= Google Analytics (Performance > Analytics, off by default) =

Adds the Google Analytics 4 tag for the Measurement ID you enter. Visitors' browsers send page views to Google. To serve the tag from your own domain, the plugin downloads `gtag.js` from `https://www.googletagmanager.com/` once a day; with the "minimal" script type, page views are sent to `https://www.google-analytics.com/g/collect`.

* Terms of Service: https://marketingplatform.google.com/about/analytics/terms/us/
* Privacy Policy: https://policies.google.com/privacy

= Cloudflare cache purge (Performance > Cloudflare, off until you add an API token) =

When posts change, the plugin asks the Cloudflare API (`https://api.cloudflare.com/`) to purge the changed URLs from your zone. It sends your zone ID, your API token and the URLs to purge.

* Terms of Service: https://www.cloudflare.com/website-terms/
* Privacy Policy: https://www.cloudflare.com/privacypolicy/

= YouTube preview (Performance > YouTube facade) =

Replaces YouTube embeds with a preview image loaded from `https://i.ytimg.com/`. The YouTube player (`https://www.youtube-nocookie.com/`) loads only after the visitor clicks Play.

* Terms of Service: https://www.youtube.com/t/terms
* Privacy Policy: https://policies.google.com/privacy

= Self-hosted Google Fonts (Performance > Fonts, off by default) =

Downloads the Google Fonts stylesheets and font files your theme already uses from `https://fonts.googleapis.com/` and `https://fonts.gstatic.com/` to your server, so visitors no longer contact Google for fonts.

* Terms of Service: https://developers.google.com/terms
* Privacy Policy: https://policies.google.com/privacy

= Self-hosted external files and Gravatars (Performance > External assets, off by default) =

Downloads CSS and JavaScript files that your pages already load from public CDNs (for example `cdnjs.cloudflare.com`, `cdn.jsdelivr.net`, `unpkg.com`) and avatar images from `https://gravatar.com/`, and serves local copies. Only the file URLs are requested; no visitor data is sent.

* Gravatar Terms of Service: https://wordpress.com/tos/
* Gravatar Privacy Policy: https://automattic.com/privacy/

= External featured images (Content > Auto featured image, off by default) =

When the first image of a post is hosted on another site, the plugin can download that image into the Media Library to use it as the featured image.

== Installation ==

1. Install the plugin from **Plugins > Add New**, or upload the `{$slug}` folder to `/wp-content/plugins/`.
2. Activate it.
3. Open **{$name}** in the admin menu and switch on the modules you need.

== Frequently Asked Questions ==

= Does the image optimizer need an API key? =

No. Compression and WebP/AVIF conversion run on your server with PHP's Imagick or GD extension.

= Does it replace another cache plugin's advanced-cache.php? =

No. The page cache only writes or removes an `advanced-cache.php` that this plugin created. If another cache plugin owns that file, the page cache stays off and the settings page says so.

= What is removed when I delete the plugin? =

The page cache drop-in, cache files and scheduled tasks are removed. Settings and the redirect tables are kept unless you turn on "Clean up on uninstall" first.

== Changelog ==

= {$version} =
* WordPress.org release.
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
	$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $plugin_root ) + 1 ) );
	if ( '.DS_Store' === $file->getFilename() ) {
		continue;
	}
	foreach ( $excluded as $ex ) {
		if ( $rel === $ex || ( str_ends_with( $ex, '/' ) && str_starts_with( $rel, $ex ) ) ) {
			continue 2;
		}
	}

	$content  = (string) file_get_contents( $file->getPathname() );
	$is_text  = in_array( $file->getExtension(), array( 'php', 'js', 'css', 'txt', 'json', 'html' ), true );
	if ( $is_text ) {
		$content = wporg_rename( wporg_strip_github_only( $content ), $slug, $name );
	}

	if ( 'wp-super-toolkit.php' === $rel ) {
		$content = (string) preg_replace( '/^\s*\*\s*Plugin Name:.*$/m', ' * Plugin Name:       ' . $name, $content );
		$content = (string) preg_replace( '/^\s*\*\s*(Plugin URI|Update URI|Domain Path):.*\n/m', '', $content );
		$content = (string) preg_replace( '/^\s*\*\s*Description:.*$/m', ' * Description:       Redirects and 404 log, basic SEO, last modified date, auto featured image, local WebP/AVIF image optimization, page cache, anti-spam and security in one self-hosted plugin.', $content );
		$content = (string) preg_replace( '/^\s*\*\s*Requires at least:.*$/m', ' * Requires at least: 6.2', $content );
		$content = (string) preg_replace( '/^\s*\*\s*Author:.*$/m', ' * Author:            ' . $contributor, $content );
	}

	$zip->addFromString( $slug . '/' . wporg_rename( $rel, $slug, $name ), $content );
}
$zip->close();

// Verify: every PHP file lints, and nothing of the GitHub edition is left.
$tmp_verify = sys_get_temp_dir() . '/wporg-verify-' . getmypid();
@mkdir( $tmp_verify, 0755, true );
$verify = new ZipArchive();
if ( true !== $verify->open( $zip_path ) ) {
	fwrite( STDERR, "Failed to open {$zip_path} for verification.\n" );
	exit( 1 );
}
$num = $verify->numFiles;
$verify->extractTo( $tmp_verify );
$verify->close();

$forbidden = array(
	'/\beval\s*\(/i'                       => 'eval()',
	'/wpst/i'                              => 'old prefix',
	'/github/i'                            => 'GitHub updater',
	'/code[-_ ]snippets/i'                 => 'Code Snippets',
	'/wpst-github-only/'                   => 'unstripped marker',
	'/(?m)^\s*function\s+(rank_math_|get_the_last_modified|the_last_modified)/' => 'borrowed function name',
	'/class\s+Red_Item\b/'                 => 'borrowed class name',
	"/add_shortcode\(\s*'(lmt-|rank_math)/" => 'borrowed shortcode',
	'/load_plugin_textdomain/'             => 'load_plugin_textdomain()',
);
$problems = 0;
$php      = 0;
$v_iter   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp_verify, FilesystemIterator::SKIP_DOTS ) );
foreach ( $v_iter as $vf ) {
	/** @var SplFileInfo $vf */
	$ext = $vf->getExtension();
	if ( ! in_array( $ext, array( 'php', 'js', 'css', 'txt' ), true ) ) {
		continue;
	}
	$src = (string) file_get_contents( $vf->getPathname() );
	foreach ( $forbidden as $rx => $what ) {
		if ( preg_match( $rx, $src, $m, PREG_OFFSET_CAPTURE ) ) {
			$line = substr_count( substr( $src, 0, (int) $m[0][1] ), "\n" ) + 1;
			fwrite( STDERR, "[{$what}] " . substr( $vf->getPathname(), strlen( $tmp_verify ) + 1 ) . ":{$line}\n" );
			++$problems;
		}
	}
	if ( 'php' === $ext ) {
		++$php;
		$out  = array();
		$code = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $vf->getPathname() ) . ' 2>&1', $out, $code );
		if ( 0 !== $code ) {
			fwrite( STDERR, '[lint] ' . implode( ' ', $out ) . "\n" );
			++$problems;
		}
	}
}

if ( ! in_array( '--keep', $argv, true ) ) {
	$clean = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp_verify, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $clean as $ci ) {
		/** @var SplFileInfo $ci */
		$ci->isDir() ? rmdir( $ci->getPathname() ) : unlink( $ci->getPathname() );
	}
	rmdir( $tmp_verify );
} else {
	echo "Extracted copy kept in {$tmp_verify}\n";
}

if ( $problems > 0 ) {
	fwrite( STDERR, "Verification failed: {$problems} problem(s).\n" );
	exit( 1 );
}
echo "OK: {$zip_path} (v{$version}, {$num} files, {$php} PHP files linted, " . filesize( $zip_path ) . " bytes)\n";
