<?php
/**
 * WP Rocket-like Single-Pass Frontend HTML/CSS/JS/Media Optimizer Pipeline.
 *
 * Pipeline execution order:
 * 1. CDN URL Rewrite
 * 2. Image <picture> WebP/AVIF rewrite (delegated to WPST_Image_Optimizer)
 * 3. Add missing width/height dimensions on <img> tags (prevents CLS)
 * 4. YouTube iframe thumbnail preview facade
 * 5. Native LazyLoad (skipping first N LCP images + optional hero fetchpriority="high")
 * 6. CSS Optimization: Minify local CSS, Experimental Local RUCSS (Unused CSS) analyzer, Async CSS, Critical CSS
 * 7. JS Optimization: Minify local JS, Defer JS, Delay JS Execution until user interaction
 * 8. DNS Prefetch / Preconnect / Font Preload / Hover Link Prefetcher injection
 * 9. Safe HTML Minification (protecting <script>, <style>, <pre>, <textarea>, <code>)
 * 10. Static HTML + Gzip Page Cache storage via WPST_Page_Cache
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_HTML_Optimizer {

	/**
	 * Page cache instance.
	 *
	 * @var WPST_Page_Cache
	 */
	private WPST_Page_Cache $page_cache;

	/**
	 * Optional image optimizer instance.
	 *
	 * @var WPST_Image_Optimizer|null
	 */
	private ?WPST_Image_Optimizer $image_optimizer;

	/**
	 * Optional preloader instance.
	 *
	 * @var WPST_Preloader|null
	 */
	private ?WPST_Preloader $preloader;

	/**
	 * Optional minified asset cache dir override (for tests).
	 *
	 * @var string
	 */
	private string $min_dir_override = '';

	/**
	 * Optional Google Fonts self-hosting helper.
	 *
	 * @var WPST_Google_Fonts|null
	 */
	private ?WPST_Google_Fonts $google_fonts = null;

	/**
	 * Optional external CSS / JS / Gravatar self-hosting helper.
	 *
	 * @var WPST_External_Assets|null
	 */
	private ?WPST_External_Assets $external_assets = null;

	/**
	 * Constructor.
	 *
	 * @param WPST_Page_Cache           $page_cache      Page cache controller.
	 * @param WPST_Image_Optimizer|null $image_optimizer Image optimizer.
	 * @param WPST_Preloader|null       $preloader       Preloader.
	 * @param string                    $min_dir_override Optional cache dir override.
	 */
	public function __construct(
		WPST_Page_Cache $page_cache,
		?WPST_Image_Optimizer $image_optimizer = null,
		?WPST_Preloader $preloader = null,
		string $min_dir_override = ''
	) {
		$this->page_cache       = $page_cache;
		$this->image_optimizer  = $image_optimizer;
		$this->preloader        = $preloader;
		$this->min_dir_override = $min_dir_override;
	}

	/**
	 * Attach the Google Fonts self-hosting helper.
	 *
	 * @param WPST_Google_Fonts|null $google_fonts Helper.
	 * @return void
	 */
	public function set_google_fonts( ?WPST_Google_Fonts $google_fonts ): void {
		$this->google_fonts = $google_fonts;
	}

	/**
	 * Attach the external asset self-hosting helper.
	 *
	 * @param WPST_External_Assets|null $external_assets Helper.
	 * @return void
	 */
	public function set_external_assets( ?WPST_External_Assets $external_assets ): void {
		$this->external_assets = $external_assets;
	}

	/**
	 * Hook frontend output buffering and WP asset cleanup (emojis / embeds).
	 *
	 * @return void
	 */
	public function init(): void {
		$settings = $this->get_settings();

		if ( ! empty( $settings['disable_emojis'] ) ) {
			add_action( 'init', array( $this, 'disable_wp_emojis' ) );
		}
		if ( ! empty( $settings['disable_embeds'] ) ) {
			add_action( 'wp_footer', array( $this, 'disable_wp_embeds' ) );
		}

		if ( ! is_admin() ) {
			add_action( 'template_redirect', array( $this, 'start_buffer' ), 2 );
		}
	}

	/**
	 * Get performance settings.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( 'wpst_performance_settings', array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Disable WordPress built-in emoji scripts/styles.
	 *
	 * @return void
	 */
	public function disable_wp_emojis(): void {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'admin_print_styles', 'print_emoji_styles' );
		remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
		remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
		remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
	}

	/**
	 * Deregister wp-embed script.
	 *
	 * @return void
	 */
	public function disable_wp_embeds(): void {
		if ( function_exists( 'wp_deregister_script' ) ) {
			wp_deregister_script( 'wp-embed' );
		}
	}

	/**
	 * Start output buffering on eligible frontend HTML requests.
	 *
	 * @return void
	 */
	public function start_buffer(): void {
		if ( ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return;
		}
		if ( ! empty( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) {
			return;
		}

		ob_start( array( $this, 'process_buffer' ) );
	}

	/**
	 * Output buffer callback: runs full HTML pipeline and caches page if cacheable.
	 *
	 * @param string $html Raw HTML output.
	 * @return string
	 */
	public function process_buffer( string $html ): string {
		if ( '' === trim( $html ) || stripos( $html, '<html' ) === false ) {
			return $html;
		}

		// This runs while PHP shuts the request down: an uncaught error here would turn a fully
		// rendered page into an HTTP 500, so any failure serves the untouched HTML instead.
		// Large inline scripts (product variation data, page builder JSON) need more PCRE
		// backtracking than the 1M default; every regex step also falls back to its input.
		$limit = (string) ini_get( 'pcre.backtrack_limit' );
		if ( (int) $limit < 10000000 ) {
			@ini_set( 'pcre.backtrack_limit', '10000000' ); // phpcs:ignore WordPress.PHP.IniSet
		}
		try {
			return $this->process_buffer_unsafe( $html );
		} catch ( \Throwable $e ) {
			error_log( '[WP Super Toolkit] page buffer: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $html;
		} finally {
			if ( '' !== $limit && (int) $limit < 10000000 ) {
				@ini_set( 'pcre.backtrack_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet
			}
		}
	}

	/**
	 * Optimize and cache the buffered page.
	 *
	 * @param string $html Raw HTML output.
	 * @return string
	 */
	private function process_buffer_unsafe( string $html ): string {

		// Logged-in users never get cached pages, so skip the CPU-heavy CSS/JS/minify stages for them
		// (also avoids breaking the admin bar and front-end editors with deferred/delayed scripts).
		$light     = function_exists( 'is_user_logged_in' ) && is_user_logged_in();
		$optimized = $this->optimize_html( $html, array( 'light' => $light ) );

		if ( $this->page_cache->is_cacheable_request() ) {
			$this->page_cache->store( $optimized );
		}

		return $optimized;
	}

	/**
	 * Execute the full ordered HTML optimization pipeline (directly testable).
	 *
	 * @param string                    $html    HTML document.
	 * @param array<string, mixed>|null $context Optional path context (`site_url`, `abspath`, `uploads`).
	 * @return string
	 */
	public function optimize_html( string $html, ?array $context = null ): string {
		$settings = $this->get_settings();
		$site_url = rtrim( (string) ( $context['site_url'] ?? home_url() ), '/' );
		$abspath  = rtrim( (string) ( $context['abspath'] ?? ABSPATH ), '/\\' );
		$uploads  = $context['uploads'] ?? null;
		$light    = ! empty( $context['light'] );
		// NitroPack / WP Rocket / Perfmatters already rewrite scripts and styles.
		if ( class_exists( 'WPST_Loader', false ) && '' !== WPST_Loader::active_optimizer_plugin() ) {
			$light = true;
		}

		// 0. Self-host Google Fonts (before CDN so the local copies follow the CDN rewrite too).
		$self_host_fonts = null !== $this->google_fonts && class_exists( 'WPST_Google_Fonts', false ) && WPST_Google_Fonts::is_active( $settings );
		if ( $self_host_fonts ) {
			$html = $this->google_fonts->rewrite_html( $html );
		}

		// 0b. Self-host library CDN CSS / JS and Gravatar images.
		$self_host_assets  = ! empty( $settings['self_host_assets'] ) && ! $light;
		$self_host_avatars = ! empty( $settings['self_host_gravatars'] );
		if ( null !== $this->external_assets && ( $self_host_assets || $self_host_avatars ) ) {
			$asset_excl = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['self_host_assets_exclude'] ?? '' ) ) ?: array() ) ) );
			$html       = $this->external_assets->rewrite_html( $html, $self_host_assets, $self_host_avatars, $asset_excl );
		}

		// 0c. Fonts: font-display: swap everywhere ("system fonts first") and automatic preload.
		if ( ! $light && class_exists( 'WPST_Font_Optimizer', false ) && ( ! empty( $settings['font_display_swap'] ) || ! empty( $settings['preload_fonts_auto'] ) ) ) {
			$min_dir = '' !== $this->min_dir_override ? $this->min_dir_override : WP_CONTENT_DIR . '/cache/wpst-min';
			$fonts   = new WPST_Font_Optimizer( rtrim( $min_dir, '/\\' ) . '/css', $site_url . '/wp-content/cache/wpst-min/css' );
			if ( ! empty( $settings['font_display_swap'] ) ) {
				$html = $fonts->apply_font_display( $html, $site_url, $abspath );
			}
			if ( ! empty( $settings['preload_fonts_auto'] ) ) {
				$manual = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['preload_fonts'] ?? '' ) ) ?: array() ) ) );
				$html   = $fonts->inject_preloads( $html, $site_url, $abspath, $manual );
			}
		}

		// 1. CDN URL Rewrite.
		if ( ! empty( $settings['cdn_enabled'] ) && ! empty( $settings['cdn_cname'] ) ) {
			$html = $this->apply_cdn_rewrite( $html, $site_url, (string) $settings['cdn_cname'], (string) ( $settings['cdn_dirs'] ?? 'wp-content,wp-includes' ) );
		}

		// 2. Image <picture> WebP/AVIF rewrite.
		if ( $this->image_optimizer ) {
			$html = $this->image_optimizer->rewrite_html_to_picture( $html, is_array( $uploads ) ? $uploads : null );
		}

		// 3. Add missing width/height dimensions on <img> tags.
		if ( ! empty( $settings['add_image_dims'] ) ) {
			$html = $this->add_missing_image_dimensions( $html, $site_url, $abspath );
		}

		// 4. YouTube iframe thumbnail facade.
		if ( ! empty( $settings['youtube_facade'] ) ) {
			$html = $this->apply_youtube_facade( $html );
		}

		// 5. Native LazyLoad for images & iframes (skipping first N LCP images).
		if ( ! empty( $settings['lazyload_images'] ) || ! empty( $settings['lazyload_iframes'] ) ) {
			$html = $this->apply_lazyload(
				$html,
				! empty( $settings['lazyload_images'] ),
				! empty( $settings['lazyload_iframes'] ),
				max( 0, (int) ( $settings['lazyload_skip_first'] ?? 2 ) ),
				! empty( $settings['hero_fetchpriority'] )
			);
		}

		// 6. CSS Optimization: Minify local CSS, Optional RUCSS Unused CSS stripper, Async CSS, Critical CSS.
		if ( ! $light && ( ! empty( $settings['minify_css'] ) || ! empty( $settings['rucss_enabled'] ) || ! empty( $settings['async_css'] ) || ! empty( $settings['critical_css'] ) ) ) {
			$html = $this->optimize_css( $html, $settings, $site_url, $abspath );
		}

		// 7. JS Optimization: Minify local JS, Defer JS, Delay JS Execution.
		if ( ! $light && ( ! empty( $settings['minify_js'] ) || ! empty( $settings['defer_js'] ) || ! empty( $settings['delay_js'] ) ) ) {
			$html = $this->optimize_js( $html, $settings, $site_url, $abspath );
		}

		// 8. Resource hints (DNS Prefetch, Preconnect, Font Preload) & Hover Link Prefetcher.
		if ( $this->preloader ) {
			$head_hints = $this->preloader->build_head_resource_hints();
			if ( '' !== $head_hints && stripos( $html, '</head>' ) !== false ) {
				$html = self::rx( '#</head>#i', $head_hints . "\n</head>", $html, 1 );
			}
			$hover_js = $this->preloader->build_hover_prefetch_script();
			if ( '' !== $hover_js && stripos( $html, '</body>' ) !== false ) {
				$html = self::rx( '#</body>#i', $hover_js . "\n</body>", $html, 1 );
			}
		}

		// Our own resource hints (step 8) may preload a Google font or list the Google hosts: localize / drop them too.
		if ( $self_host_fonts ) {
			$html = $this->google_fonts->rewrite_html( $html );
		}

		// 9. Safe HTML Minification.
		if ( ! $light && ! empty( $settings['minify_html'] ) ) {
			$html = $this->minify_html( $html );
		}

		return $html;
	}

	/**
	 * Rewrite static asset URLs to configured CDN CNAME.
	 *
	 * @param string $html     HTML content.
	 * @param string $site_url Site base URL.
	 * @param string $cname    CDN URL (e.g. https://cdn.example.com).
	 * @param string $dirs_csv Comma-separated included directories.
	 * @return string
	 */
	public function apply_cdn_rewrite( string $html, string $site_url, string $cname, string $dirs_csv ): string {
		$cname = rtrim( trim( $cname ), '/' );
		if ( '' === $cname || '' === $site_url ) {
			return $html;
		}
		if ( ! preg_match( '#^https?://#i', $cname ) ) {
			$cname = 'https://' . $cname;
		}

		$dirs = array_filter( array_map( static fn( $d ) => trim( $d, "/ \t" ), explode( ',', $dirs_csv ) ) );
		if ( empty( $dirs ) ) {
			return $html;
		}

		$dirs_pat  = implode( '|', array_map( static fn( $d ) => preg_quote( $d, '#' ), $dirs ) );
		$site_host = preg_quote( $site_url, '#' );
		$pattern   = '#(' . $site_host . ')(/(?:' . $dirs_pat . ')/[^"\'\s)>]+)#i';

		return self::rx( $pattern, $cname . '$2', $html );
	}

	/**
	 * Add missing `width` and `height` attributes to local <img> tags to eliminate CLS.
	 *
	 * @param string $html     HTML document.
	 * @param string $site_url Site URL.
	 * @param string $abspath  Absolute site root path.
	 * @return string
	 */
	public function add_missing_image_dimensions( string $html, string $site_url, string $abspath ): string {
		if ( stripos( $html, '<img' ) === false ) {
			return $html;
		}

		return self::rx_cb(
			'#<img\b[^>]*>#i',
			function ( array $m ) use ( $site_url, $abspath ): string {
				$tag = $m[0];
				if ( preg_match( '/\bwidth=/i', $tag ) && preg_match( '/\bheight=/i', $tag ) ) {
					return $tag;
				}
				if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $tag, $sm ) ) {
					return $tag;
				}
				$src = strtok( $sm[1], '?' ) ?: $sm[1];
				if ( str_starts_with( $src, $site_url ) ) {
					$rel = substr( $src, strlen( $site_url ) );
				} elseif ( str_starts_with( $src, '/' ) && ! str_starts_with( $src, '//' ) ) {
					$rel = $src;
				} else {
					return $tag;
				}

				$info = $this->get_image_dimensions( $abspath . $rel );
				if ( null === $info ) {
					return $tag;
				}

				$inject = '';
				if ( ! preg_match( '/\bwidth=/i', $tag ) ) {
					$inject .= ' width="' . (int) $info[0] . '"';
				}
				if ( ! preg_match( '/\bheight=/i', $tag ) ) {
					$inject .= ' height="' . (int) $info[1] . '"';
				}

				return self::rx( '#\s*/?>$#', $inject . '$0', $tag, 1 );
			},
			$html
		);
	}

	/**
	 * Resolve an image's pixel size with layered caching.
	 *
	 * 1. Per-request memo (the same image often appears several times per page).
	 * 2. WordPress object cache (persistent when Redis/Memcached is installed).
	 * 3. getimagesize() on disk as the last resort.
	 *
	 * @param string $file Absolute file path.
	 * @return array{0: int, 1: int}|null
	 */
	private function get_image_dimensions( string $file ): ?array {
		static $memo = array();
		if ( array_key_exists( $file, $memo ) ) {
			return $memo[ $file ];
		}

		$key = md5( $file . '|' . (string) @filemtime( $file ) );
		if ( function_exists( 'wp_cache_get' ) ) {
			$hit = wp_cache_get( $key, 'wpst_img_dims' );
			if ( is_array( $hit ) ) {
				return $memo[ $file ] = $hit;
			}
		}

		$dims = null;
		if ( is_readable( $file ) ) {
			$info = @getimagesize( $file );
			if ( is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) ) {
				$dims = array( (int) $info[0], (int) $info[1] );
			}
		}

		if ( null !== $dims && function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $key, $dims, 'wpst_img_dims', DAY_IN_SECONDS );
		}
		return $memo[ $file ] = $dims;
	}

	/**
	 * Replace YouTube <iframe> embeds with lightweight preview thumbnail facade.
	 *
	 * @param string $html HTML content.
	 * @return string
	 */
	public function apply_youtube_facade( string $html ): string {
		if ( stripos( $html, 'youtube.com/embed/' ) === false && stripos( $html, 'youtube-nocookie.com/embed/' ) === false ) {
			return $html;
		}

		$replaced = false;
		$html     = self::rx_cb(
			'#<iframe\b[^>]*\bsrc=["\']https?://(?:www\.)?(?:youtube\.com|youtube-nocookie\.com)/embed/([a-zA-Z0-9_-]{11})[^"\']*["\'][^>]*>\s*</iframe>#i',
			static function ( array $m ) use ( &$replaced ): string {
				$replaced = true;
				$vid      = $m[1];
				$thumb    = 'https://i.ytimg.com/vi/' . rawurlencode( $vid ) . '/hqdefault.jpg';
				$embed    = 'https://www.youtube-nocookie.com/embed/' . rawurlencode( $vid ) . '?autoplay=1&rel=0';
				return '<div class="wpst-yt-facade" data-src="' . esc_attr( $embed ) . '" style="position:relative;cursor:pointer;background:#000;aspect-ratio:16/9;overflow:hidden;">'
					. '<img src="' . esc_url( $thumb ) . '" alt="YouTube Video" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block;">'
					. '<button type="button" aria-label="Play YouTube video" style="position:absolute;inset:0;margin:auto;width:68px;height:48px;background:rgba(33,33,33,.85);border:none;border-radius:12px;cursor:pointer;display:flex;align-items:center;justify-content:center;">'
					. '<svg width="24" height="24" viewBox="0 0 24 24" fill="#fff"><path d="M8 5v14l11-7z"/></svg>'
					. '</button></div>';
			},
			$html
		);

		if ( $replaced && stripos( $html, '</body>' ) !== false ) {
			$script = '<script data-wpst-no-delay="1">(function(){document.addEventListener("click",function(e){var box=e.target.closest&&e.target.closest(".wpst-yt-facade");if(!box)return;var f=document.createElement("iframe");f.src=box.getAttribute("data-src");f.setAttribute("frameborder","0");f.setAttribute("allow","accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture");f.setAttribute("allowfullscreen","1");f.style.cssText="position:absolute;inset:0;width:100%;height:100%;border:0;";box.innerHTML="";box.appendChild(f);});})();</script>';
			$html   = self::rx( '#</body>#i', $script . "\n</body>", $html, 1 );
		}

		return $html;
	}

	/**
	 * Apply native LazyLoad to images & iframes while protecting first N LCP above-the-fold images.
	 *
	 * @param string $html               HTML content.
	 * @param bool   $lazy_images        Enable image lazyload.
	 * @param bool   $lazy_iframes       Enable iframe lazyload.
	 * @param int    $skip_first_images  Number of initial images to skip for LCP.
	 * @param bool   $hero_fetchpriority Add fetchpriority="high" to first image.
	 * @return string
	 */
	public function apply_lazyload(
		string $html,
		bool $lazy_images = true,
		bool $lazy_iframes = true,
		int $skip_first_images = 2,
		bool $hero_fetchpriority = true
	): string {
		if ( $lazy_images && stripos( $html, '<img' ) !== false ) {
			$img_index = 0;
			$html      = self::rx_cb(
				'#<img\b[^>]*>#i',
				static function ( array $m ) use ( &$img_index, $skip_first_images, $hero_fetchpriority ): string {
					$tag = $m[0];
					++$img_index;

					if ( stripos( $tag, 'skip-lazy' ) !== false || stripos( $tag, 'data-no-lazy' ) !== false ) {
						return $tag;
					}

					if ( $img_index <= $skip_first_images ) {
						if ( 1 === $img_index && $hero_fetchpriority && stripos( $tag, 'fetchpriority=' ) === false ) {
							$tag = self::rx( '#\s*/?>$#', ' fetchpriority="high"$0', $tag, 1 );
						}
						return $tag;
					}

					$add = '';
					if ( stripos( $tag, 'loading=' ) === false ) {
						$add .= ' loading="lazy"';
					}
					if ( stripos( $tag, 'decoding=' ) === false ) {
						$add .= ' decoding="async"';
					}
					return '' !== $add ? self::rx( '#\s*/?>$#', $add . '$0', $tag, 1 ) : $tag;
				},
				$html
			);
		}

		if ( $lazy_iframes && stripos( $html, '<iframe' ) !== false ) {
			$html = self::rx_cb(
				'#<iframe\b[^>]*>#i',
				static function ( array $m ): string {
					$tag = $m[0];
					if ( stripos( $tag, 'loading=' ) !== false || stripos( $tag, 'skip-lazy' ) !== false ) {
						return $tag;
					}
					return self::rx( '#>$#', ' loading="lazy">', $tag, 1 );
				},
				$html
			);
		}

		return $html;
	}

	/**
	 * Minify CSS string while rewriting relative `url(...)` paths against original stylesheet URL.
	 *
	 * @param string $css         Raw CSS text.
	 * @param string $css_dir_url Optional base URL of original CSS directory for relative url() fix.
	 * @return string
	 */
	public function minify_css_string( string $css, string $css_dir_url = '' ): string {
		// Strip comments except /*! important licenses */.
		$css = self::rx( '#/\*(?!!).*?\*/#s', '', $css );

		// Rewrite relative url(...) references when stylesheet moves into cache directory.
		if ( '' !== $css_dir_url ) {
			$base = rtrim( $css_dir_url, '/' ) . '/';
			$css  = self::rx_cb(
				'#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#i',
				static function ( array $m ) use ( $base ): string {
					$url = trim( $m[2] );
					if ( '' === $url || str_starts_with( $url, 'data:' ) || str_starts_with( $url, 'http://' ) || str_starts_with( $url, 'https://' ) || str_starts_with( $url, '//' ) || str_starts_with( $url, '/' ) || str_starts_with( $url, '#' ) ) {
						return $m[0];
					}
					return 'url(' . $m[1] . $base . $url . $m[1] . ')';
				},
				$css
			);
		}

		$css = self::rx( '/\s+/', ' ', $css );
		// Leave spaces around `+`/`-` (required inside calc()) and before `:`
		// (`.a :hover` is a descendant selector, unlike `.a:hover`).
		$css = self::rx( '/\s*([{};,>~])\s*/', '$1', $css );
		$css = self::rx( '/:\s+/', ':', $css );
		$css = str_replace( ';}', '}', $css );
		return trim( $css );
	}

	/**
	 * Experimental Local Unused CSS (RUCSS) Analyzer.
	 *
	 * Extracts all HTML tags, IDs, and class names present in the rendered document,
	 * then parses CSS rule blocks (supporting nested @media / @supports) and removes rules
	 * whose selectors never appear in the HTML and don't match the safelist regexes.
	 * Always preserves `@font-face`, `@keyframes`, `@charset`, `@import`, and `:root` / `html` / `body`.
	 *
	 * @param string             $css      CSS string.
	 * @param string             $html     Rendered HTML document.
	 * @param array<int, string> $safelist Regex patterns of classes/selectors to always keep.
	 * @return string Trimmed CSS.
	 */
	public function filter_unused_css( string $css, string $html, array $safelist = array(), ?array $used = null ): string {
		$used = $used ?? $this->extract_used_selectors( $html );
		$css  = self::rx( '#/\*.*?\*/#s', '', $css );
		return $this->filter_css_block( $css, $used['tags'], $used['ids'], $used['classes'], $safelist );
	}

	/**
	 * Collect tag names, IDs and classes used in an HTML document (ignoring <script>/<style> bodies).
	 *
	 * Computed once per page and shared by every stylesheet RUCSS processes.
	 *
	 * @param string $html Rendered HTML document.
	 * @return array{tags: array<string, bool>, ids: array<string, bool>, classes: array<string, bool>}
	 */
	public function extract_used_selectors( string $html ): array {
		$clean_html = self::rx( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );

		$used_tags    = array( 'html' => true, 'body' => true, '*' => true );
		$used_ids     = array();
		$used_classes = array();

		$n_tags = preg_match_all( '/<([a-z][a-z0-9-]*)\b/i', $clean_html, $tm );
		if ( $n_tags ) {
			foreach ( $tm[1] as $t ) {
				$used_tags[ strtolower( $t ) ] = true;
			}
		}
		$n_ids = preg_match_all( '/\bid=["\']([^"\']+)["\']/i', $clean_html, $im );
		if ( $n_ids ) {
			foreach ( $im[1] as $id ) {
				$used_ids[ trim( $id ) ] = true;
			}
		}
		$n_cls = preg_match_all( '/\bclass=["\']([^"\']+)["\']/i', $clean_html, $cm );
		if ( $n_cls ) {
			foreach ( $cm[1] as $cls_attr ) {
				foreach ( preg_split( '/\s+/', trim( $cls_attr ) ) ?: array() as $c ) {
					if ( '' !== $c ) {
						$used_classes[ $c ] = true;
					}
				}
			}
		}

		// A failed scan would look like "nothing is used" and strip every rule: give up instead
		// (the page buffer then serves the page untouched and does not cache it).
		if ( false === $n_tags || false === $n_ids || false === $n_cls ) {
			throw new \RuntimeException( 'RUCSS: could not scan the page (' . preg_last_error_msg() . ')' );
		}

		ksort( $used_tags );
		ksort( $used_ids );
		ksort( $used_classes );

		return array(
			'tags'    => $used_tags,
			'ids'     => $used_ids,
			'classes' => $used_classes,
		);
	}

	/**
	 * Read a cached RUCSS result, or compute and store it.
	 *
	 * @param string   $key     Cache key (already unique for input CSS + used selectors + safelist).
	 * @param callable $compute Produces the trimmed CSS on a miss.
	 * @return string
	 */
	private function rucss_cached( string $key, callable $compute ): string {
		$dir  = ( '' !== $this->min_dir_override ? rtrim( $this->min_dir_override, '/\\' ) : WP_CONTENT_DIR . '/cache/wpst-min' ) . '/rucss';
		$file = $dir . '/' . md5( $key ) . '.css';
		if ( is_readable( $file ) ) {
			return (string) file_get_contents( $file );
		}
		$out = (string) $compute();
		if ( is_dir( $dir ) || @mkdir( $dir, 0755, true ) ) {
			$tmp = $file . '.tmp.' . uniqid( '', true );
			if ( false !== @file_put_contents( $tmp, $out ) && ! @rename( $tmp, $file ) ) {
				@unlink( $tmp );
			}
		}
		return $out;
	}

	/**
	 * Recursively filter CSS rules and nested at-rules (`@media`, `@supports`).
	 *
	 * @param string              $css          CSS block content.
	 * @param array<string, bool> $used_tags    Tags map.
	 * @param array<string, bool> $used_ids     IDs map.
	 * @param array<string, bool> $used_classes Classes map.
	 * @param array<int, string>  $safelist     Safelist regex list.
	 * @return string
	 */
	private function filter_css_block( string $css, array $used_tags, array $used_ids, array $used_classes, array $safelist ): string {
		$len = strlen( $css );
		$pos = 0;
		$out = '';

		while ( $pos < $len ) {
			// Skip leading whitespace.
			while ( $pos < $len && ctype_space( $css[ $pos ] ) ) {
				++$pos;
			}
			if ( $pos >= $len ) {
				break;
			}

			// Handle single-line @import / @charset / @layer statements ending with `;`.
			if ( '@' === $css[ $pos ] ) {
				$semi  = strpos( $css, ';', $pos );
				$brace = strpos( $css, '{', $pos );
				if ( false !== $semi && ( false === $brace || $semi < $brace ) ) {
					$out .= substr( $css, $pos, $semi - $pos + 1 );
					$pos  = $semi + 1;
					continue;
				}
			}

			$brace = strpos( $css, '{', $pos );
			if ( false === $brace ) {
				break;
			}

			$prelude = trim( substr( $css, $pos, $brace - $pos ) );

			// Find matching closing brace accounting for nesting.
			$depth = 1;
			$i     = $brace + 1;
			while ( $i < $len && $depth > 0 ) {
				if ( '{' === $css[ $i ] ) {
					++$depth;
				} elseif ( '}' === $css[ $i ] ) {
					--$depth;
				}
				++$i;
			}
			$body = substr( $css, $brace + 1, max( 0, $i - $brace - 2 ) );
			$pos  = $i;

			if ( str_starts_with( $prelude, '@' ) ) {
				$lower_p = strtolower( $prelude );
				if ( str_starts_with( $lower_p, '@media' ) || str_starts_with( $lower_p, '@supports' ) || str_starts_with( $lower_p, '@layer' ) ) {
					$inner = $this->filter_css_block( $body, $used_tags, $used_ids, $used_classes, $safelist );
					if ( '' !== trim( $inner ) ) {
						$out .= $prelude . '{' . $inner . '}';
					}
				} else {
					// Always preserve @font-face, @keyframes, @property, @page, etc.
					$out .= $prelude . '{' . $body . '}';
				}
				continue;
			}

			// Evaluate comma-separated selectors.
			$selectors = array_map( 'trim', explode( ',', $prelude ) );
			$kept      = array();
			foreach ( $selectors as $sel ) {
				if ( '' !== $sel && $this->selector_matches_html( $sel, $used_tags, $used_ids, $used_classes, $safelist ) ) {
					$kept[] = $sel;
				}
			}
			if ( ! empty( $kept ) ) {
				$out .= implode( ',', $kept ) . '{' . trim( $body ) . '}';
			}
		}

		return $out;
	}

	/**
	 * Check whether a CSS selector could match elements present in the HTML or matches safelist.
	 *
	 * @param string              $selector     Single CSS selector.
	 * @param array<string, bool> $used_tags    Tags map.
	 * @param array<string, bool> $used_ids     IDs map.
	 * @param array<string, bool> $used_classes Classes map.
	 * @param array<int, string>  $safelist     Safelist regex patterns.
	 * @return bool
	 */
	private function selector_matches_html( string $selector, array $used_tags, array $used_ids, array $used_classes, array $safelist ): bool {
		if ( str_contains( $selector, ':root' ) || '*' === $selector || str_starts_with( $selector, 'html' ) || str_starts_with( $selector, 'body' ) ) {
			return true;
		}

		foreach ( $safelist as $pat ) {
			$pat = trim( $pat );
			if ( '' !== $pat && @preg_match( '/' . str_replace( '/', '\/', $pat ) . '/i', $selector ) === 1 ) {
				return true;
			}
		}

		// Strip pseudo-classes/elements (`:hover`, `::before`, `:nth-child(...)`) and attribute selectors `[...]`.
		$stripped = self::rx( '/::?[a-zA-Z0-9_-]+(?:\([^)]*\))?/', '', $selector );
		$stripped = self::rx( '/\[[^\]]*\]/', '', $stripped );

		// Every class mentioned in the selector must exist in the HTML.
		if ( preg_match_all( '/\.([a-zA-Z0-9_-]+)/', $stripped, $cm ) ) {
			foreach ( $cm[1] as $cls ) {
				if ( ! isset( $used_classes[ $cls ] ) ) {
					return false;
				}
			}
		}

		// Every ID mentioned in the selector must exist in the HTML.
		if ( preg_match_all( '/#([a-zA-Z0-9_-]+)/', $stripped, $im ) ) {
			foreach ( $im[1] as $id ) {
				if ( ! isset( $used_ids[ $id ] ) ) {
					return false;
				}
			}
		}

		// Every tag mentioned must exist in the HTML.
		$no_id_cls = self::rx( '/[.#][a-zA-Z0-9_-]+/', '', $stripped );
		if ( preg_match_all( '/\b([a-z][a-z0-9-]*)\b/i', $no_id_cls, $tm ) ) {
			foreach ( $tm[1] as $tag ) {
				if ( ! isset( $used_tags[ strtolower( $tag ) ] ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Optimize local CSS `<link rel="stylesheet">` and inline `<style>` tags.
	 *
	 * @param string               $html     HTML document.
	 * @param array<string, mixed> $settings Performance settings.
	 * @param string               $site_url Site URL.
	 * @param string               $abspath  Site root path.
	 * @return string
	 */
	public function optimize_css( string $html, array $settings, string $site_url, string $abspath ): string {
		$minify_css = ! empty( $settings['minify_css'] );
		$rucss      = ! empty( $settings['rucss_enabled'] );
		$async_css  = ! empty( $settings['async_css'] );
		$safelist   = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['rucss_safelist'] ?? '' ) ) ?: array() ) ) );
		$used       = $rucss ? $this->extract_used_selectors( $html ) : null;
		$used_hash  = null !== $used ? md5( serialize( $used ) . '|' . implode( "\n", $safelist ) ) : '';

		// Apply RUCSS / minification to inline <style> tags when enabled.
		if ( $rucss || $minify_css ) {
			$html = self::rx_cb(
				'#<style\b([^>]*)>(.*?)</style>#is',
				function ( array $m ) use ( $rucss, $minify_css, $safelist, $used, $used_hash ): string {
					$attrs = $m[1];
					$css   = $m[2];
					if ( stripos( $attrs, 'wpst-critical-css' ) !== false ) {
						return $m[0];
					}
					if ( $rucss ) {
						$css = $this->rucss_cached(
							'inline|' . md5( $css ) . '|' . $used_hash . '|' . ( $minify_css ? 1 : 0 ),
							function () use ( $css, $safelist, $used, $minify_css ): string {
								$out = $this->filter_unused_css( $css, '', $safelist, $used );
								return $minify_css ? $this->minify_css_string( $out ) : $out;
							}
						);
					} elseif ( $minify_css ) {
						$css = $this->minify_css_string( $css );
					}
					return '<style' . $attrs . '>' . $css . '</style>';
				},
				$html
			);
		}

		// Optimize external local <link rel="stylesheet"> tags.
		if ( ( $minify_css || $rucss || $async_css ) && stripos( $html, '<link' ) !== false ) {
			$min_dir  = '' !== $this->min_dir_override ? $this->min_dir_override : WP_CONTENT_DIR . '/cache/wpst-min';
			$css_dir  = rtrim( $min_dir, '/\\' ) . '/css';
			$css_url  = $site_url . '/wp-content/cache/wpst-min/css';

			$html = self::rx_cb(
				'#<link\b[^>]*rel=["\']stylesheet["\'][^>]*>#i',
				function ( array $m ) use ( $site_url, $abspath, $minify_css, $rucss, $async_css, $safelist, $css_dir, $css_url, $used, $used_hash ): string {
					$tag = $m[0];
					if ( ! preg_match( '/\bhref=["\']([^"\']+)["\']/i', $tag, $hm ) ) {
						return $tag;
					}
					$href  = html_entity_decode( $hm[1], ENT_QUOTES );
					$clean = strtok( $href, '?' ) ?: $href;

					// Handle local files for minify / RUCSS.
					$local_file = '';
					if ( str_starts_with( $clean, $site_url ) ) {
						$local_file = $abspath . substr( $clean, strlen( $site_url ) );
					} elseif ( str_starts_with( $clean, '/' ) && ! str_starts_with( $clean, '//' ) ) {
						$local_file = $abspath . $clean;
					}

					if ( '' !== $local_file && is_readable( $local_file ) && str_ends_with( strtolower( $local_file ), '.css' ) ) {
						if ( $rucss ) {
							$trimmed = $this->rucss_cached(
								'file|' . $local_file . '|' . (string) @filemtime( $local_file ) . '|' . $used_hash,
								function () use ( $local_file, $safelist, $used, $clean ): string {
									$raw = (string) file_get_contents( $local_file );
									return $this->minify_css_string( $this->filter_unused_css( $raw, '', $safelist, $used ), dirname( $clean ) );
								}
							);
							return '<style class="wpst-rucss" data-orig="' . esc_attr( basename( $local_file ) ) . '">' . $trimmed . '</style>';
						}

						if ( $minify_css && ! str_ends_with( strtolower( $local_file ), '.min.css' ) ) {
							if ( ! is_dir( $css_dir ) ) {
								@mkdir( $css_dir, 0755, true );
							}
							$hash       = md5( $local_file . '|' . (string) @filemtime( $local_file ) );
							$cached     = $css_dir . '/' . $hash . '.min.css';
							if ( ! file_exists( $cached ) ) {
								$raw = (string) file_get_contents( $local_file );
								@file_put_contents( $cached, $this->minify_css_string( $raw, dirname( $clean ) ) );
							}
							if ( file_exists( $cached ) ) {
								$tag = str_replace( $hm[1], $css_url . '/' . $hash . '.min.css', $tag );
							}
						}
					}

					if ( $async_css && stripos( $tag, 'media="print"' ) === false && stripos( $tag, 'onload=' ) === false ) {
						$noscript = '<noscript>' . $tag . '</noscript>';
						if ( preg_match( '/\bmedia=["\'][^"\']*["\']/i', $tag ) ) {
							$tag = self::rx( '/\bmedia=["\'][^"\']*["\']/i', 'media="print" onload="this.media=\'all\'"', $tag, 1 );
						} else {
							$tag = self::rx( '#\s*/?>$#', ' media="print" onload="this.media=\'all\'"$0', $tag, 1 );
						}
						return $tag . $noscript;
					}

					return $tag;
				},
				$html
			);
		}

		// Inject Critical CSS into <head> if provided.
		$critical = trim( (string) ( $settings['critical_css'] ?? '' ) );
		if ( '' !== $critical && stripos( $html, '</head>' ) !== false ) {
			$critical_min = $this->minify_css_string( $critical );
			$html         = self::rx( '#</head>#i', '<style id="wpst-critical-css">' . $critical_min . '</style></head>', $html, 1 );
		}

		return $html;
	}

	/**
	 * Minify JavaScript safely (preserving string literals, template literals, and regexes).
	 *
	 * @param string $js Raw JS code.
	 * @return string
	 */
	public function minify_js_string( string $js ): string {
		$out     = '';
		$len     = strlen( $js );
		$i       = 0;
		$in_str  = '';
		$escaped = false;

		while ( $i < $len ) {
			$ch   = $js[ $i ];
			$next = ( $i + 1 < $len ) ? $js[ $i + 1 ] : '';

			if ( '' !== $in_str ) {
				$out .= $ch;
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $ch ) {
					$escaped = true;
				} elseif ( $ch === $in_str ) {
					$in_str = '';
				}
				++$i;
				continue;
			}

			// Enter string / template literal.
			if ( '"' === $ch || "'" === $ch || '`' === $ch ) {
				$in_str = $ch;
				$out   .= $ch;
				++$i;
				continue;
			}

			// Multi-line comment `/* ... */`.
			if ( '/' === $ch && '*' === $next ) {
				$end = strpos( $js, '*/', $i + 2 );
				if ( false === $end ) {
					break;
				}
				$i = $end + 2;
				continue;
			}

			// Single-line comment `// ...` (only when preceded by whitespace/start/delimiter, not `http://`).
			if ( '/' === $ch && '/' === $next ) {
				$prev = $i > 0 ? $js[ $i - 1 ] : "\n";
				if ( ':' !== $prev ) {
					$nl = strpos( $js, "\n", $i + 2 );
					if ( false === $nl ) {
						break;
					}
					$i    = $nl;
					$out .= "\n";
					continue;
				}
			}

			$out .= $ch;
			++$i;
		}

		// Collapse redundant blank lines and leading/trailing line indentation while keeping newlines for ASI safety.
		$lines = preg_split( '/\r\n|\r|\n/', $out ) ?: array();
		$clean = array();
		foreach ( $lines as $line ) {
			$t = trim( $line );
			if ( '' !== $t ) {
				$clean[] = $t;
			}
		}

		return implode( "\n", $clean );
	}

	/**
	 * Optimize `<script>` tags: local JS minification, Defer JS, and WP Rocket-style Delay JS Execution.
	 *
	 * @param string               $html     HTML document.
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $site_url Site URL.
	 * @param string               $abspath  Site root path.
	 * @return string
	 */
	public function optimize_js( string $html, array $settings, string $site_url, string $abspath ): string {
		if ( stripos( $html, '<script' ) === false ) {
			return $html;
		}

		$minify_js     = ! empty( $settings['minify_js'] );
		$defer_js      = ! empty( $settings['defer_js'] );
		$delay_js      = ! empty( $settings['delay_js'] );
		$delay_timeout = max( 0, (int) ( $settings['delay_js_timeout'] ?? 10 ) );
		$delay_idle    = 'idle' === ( $settings['delay_js_mode'] ?? 'interaction' );
		// Scope "third_party": only scripts from other domains (plus known tracker snippets) are delayed.
		$third_only  = 'third_party' === ( $settings['delay_js_scope'] ?? 'all' );
		$first_hosts = $third_only ? self::first_party_hosts( $site_url, $settings ) : array();

		$defer_excl = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['defer_js_exclude'] ?? '' ) ) ?: array() ) );
		$delay_excl = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $settings['delay_js_exclude'] ?? '' ) ) ?: array() ) );

		$min_dir = '' !== $this->min_dir_override ? $this->min_dir_override : WP_CONTENT_DIR . '/cache/wpst-min';
		$js_dir  = rtrim( $min_dir, '/\\' ) . '/js';
		$js_url  = $site_url . '/wp-content/cache/wpst-min/js';

		$has_delayed = false;

		// WordPress prints a handle's data/inline code as separate tags (`{handle}-js-extra`,
		// `-js-before`, `-js-after`). When the main script is excluded from Delay JS, keep
		// those companions un-delayed too, or the excluded script runs without its config.
		// The decision is made per handle from the main script, so a companion whose body happens
		// to match an exclusion keyword cannot run before (or without) its delayed main script.
		$delay_handle_map = $delay_js ? $this->find_script_handle_decisions( $html, $delay_excl, $third_only ? $first_hosts : null ) : array();

		// A handle's inline `-js-after` companion must run after its main script. When Defer JS
		// adds `defer` to the main script, the companion is deferred too (as a data: URL script,
		// which keeps document order). With the `wpst_defer_js_inline_after` filter set to false,
		// such main scripts are left blocking instead, like WordPress core's own defer strategy.
		$after_handles = array();
		if ( $defer_js && preg_match_all( '/<script\b[^>]*\bid=["\']([^"\']+)-js-after["\']/i', $html, $am ) ) {
			$after_handles = array_fill_keys( $am[1], true );
		}
		$defer_inline_after = $defer_js && ! empty( $after_handles ) && self::filter_bool( 'wpst_defer_js_inline_after', true );
		$deferred_handles   = array();

		$html = self::rx_cb(
			'#<script\b([^>]*)>(.*?)</script>#is',
			function ( array $m ) use (
				$site_url,
				$abspath,
				$minify_js,
				$defer_js,
				$delay_js,
				$defer_excl,
				$delay_excl,
				$delay_handle_map,
				$third_only,
				$first_hosts,
				$js_dir,
				$js_url,
				$after_handles,
				$defer_inline_after,
				&$has_delayed,
				&$deferred_handles
			): string {
				$attrs = $m[1];
				$body  = $m[2];

				// Skip non-JS types (application/ld+json, importmap, template, etc.) or explicit no-delay markers.
				$type = '';
				if ( preg_match( '/\btype=["\']([^"\']*)["\']/i', $attrs, $tm ) ) {
					$type = strtolower( trim( $tm[1] ) );
					if ( ! in_array( $type, array( 'text/javascript', 'application/javascript', 'module', '' ), true ) ) {
						return $m[0];
					}
				}
				if ( self::has_no_delay_marker( $attrs ) ) {
					return $m[0];
				}

				$src = '';
				if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $attrs, $sm ) ) {
					$src = html_entity_decode( $sm[1], ENT_QUOTES );
				}

				// 1. Minify local external JS file when enabled.
				if ( $minify_js && '' !== $src ) {
					$clean      = strtok( $src, '?' ) ?: $src;
					$local_file = '';
					if ( str_starts_with( $clean, $site_url ) ) {
						$local_file = $abspath . substr( $clean, strlen( $site_url ) );
					} elseif ( str_starts_with( $clean, '/' ) && ! str_starts_with( $clean, '//' ) ) {
						$local_file = $abspath . $clean;
					}

					if ( '' !== $local_file && is_readable( $local_file ) && str_ends_with( strtolower( $local_file ), '.js' ) && ! str_ends_with( strtolower( $local_file ), '.min.js' ) ) {
						if ( ! is_dir( $js_dir ) ) {
							@mkdir( $js_dir, 0755, true );
						}
						$hash   = md5( $local_file . '|' . (string) @filemtime( $local_file ) );
						$cached = $js_dir . '/' . $hash . '.min.js';
						if ( ! file_exists( $cached ) ) {
							@file_put_contents( $cached, $this->minify_js_string( (string) file_get_contents( $local_file ) ) );
						}
						if ( file_exists( $cached ) ) {
							$attrs = str_replace( $sm[1], $js_url . '/' . $hash . '.min.js', $attrs );
							$src   = $js_url . '/' . $hash . '.min.js';
						}
					}
				}

				// 2. Delay JS Execution (WP Rocket signature feature).
				if ( $delay_js ) {
					$script_id = preg_match( '/\bid=["\']([^"\']+)["\']/i', $attrs, $im ) ? $im[1] : '';
					$handle    = self::script_handle( $script_id );
					if ( null !== $handle && isset( $delay_handle_map[ $handle ] ) ) {
						// Main script and its -js-extra/-before/-after companions share one decision.
						$excluded = $delay_handle_map[ $handle ];
					} else {
						$excluded = self::matches_exclusion( $src . "\n" . $script_id . "\n" . $body, $delay_excl )
							|| ( $third_only && ! self::is_third_party_script( $src, $body, $first_hosts ) );
					}
					if ( ! $excluded ) {
						$has_delayed = true;
						$new_attrs   = self::rx( '/\btype=["\'][^"\']*["\']/i', '', $attrs );
						if ( 'module' === $type ) {
							// Keep the module type so the loader can restore it (import/export need it).
							$new_attrs = ' data-wpst-type="module"' . $new_attrs;
						}
						if ( '' !== $src ) {
							$new_attrs = self::rx( '/\bsrc=(["\'][^"\']+["\'])/i', 'data-wpst-src=$1', $new_attrs, 1 );
						}
						return '<script type="wpstlazyloadscript"' . $new_attrs . '>' . $body . '</script>';
					}
				}

				// 3. Defer external JS.
				if ( $defer_js ) {
					$script_id = preg_match( '/\bid=["\']([^"\']+)["\']/i', $attrs, $im ) ? $im[1] : '';
					$handle    = self::script_handle( $script_id );

					if ( '' !== $src ) {
						$is_main   = null !== $handle && $script_id === $handle . '-js';
						$has_after = $is_main && isset( $after_handles[ $handle ] );
						if (
							! preg_match( '/(?:^|\s)(?:defer|async)(?=[\s=\/>]|$)/i', $attrs )
							&& ! self::matches_exclusion( $src . "\n" . $script_id, $defer_excl )
							&& ( ! $has_after || $defer_inline_after )
						) {
							$attrs .= ' defer';
							if ( $has_after ) {
								$deferred_handles[ $handle ] = true;
							}
						}
					} elseif ( null !== $handle && $script_id === $handle . '-js-after' && isset( $deferred_handles[ $handle ] ) && 'module' !== $type ) {
						// Inline scripts ignore `defer`, so `wp-i18n-js-after` would run before its
						// deferred `wp-i18n-js` ("wp is not defined"). A data: URL script with `defer`
						// runs right after it instead.
						$attrs = self::rx( '/\s*\btype=["\'][^"\']*["\']/i', '', $attrs );
						return '<script' . $attrs . ' src="data:text/javascript;base64,' . base64_encode( $body ) . '" defer></script>';
					}
				}

				return '<script' . $attrs . '>' . $body . '</script>';
			},
			$html
		);

		// Inject compact interaction-driven Delay JS bootstrapper before </body>.
		if ( $has_delayed && stripos( $html, '</body>' ) !== false ) {
			$ms     = $delay_timeout * 1000;
			$loader = '<script data-wpst-no-delay="1">' . $this->delay_js_loader( $ms, $delay_idle ) . '</script>';
			$html   = self::rx( '#</body>#i', $loader . "\n</body>", $html, 1 );
		}

		return $html;
	}

	/**
	 * Whether a script tag opts out of Delay JS: `data-wpst-no-delay`, or WP Rocket's
	 * `nowprocket` / `data-nowprocket` markers that themes already ship with.
	 *
	 * @param string $attrs Raw attribute string of the `<script>` tag.
	 * @return bool
	 */
	private static function has_no_delay_marker( string $attrs ): bool {
		return (bool) preg_match( '/(?:^|\s)(?:data-wpst-no-delay|data-nowprocket|nowprocket)(?=[\s=\/>]|$)/i', $attrs );
	}

	/**
	 * `apply_filters()` for a boolean when WordPress is loaded (the optimizer also runs from tests).
	 *
	 * @param string $hook    Filter name.
	 * @param bool   $default Default value.
	 * @return bool
	 */
	private static function filter_bool( string $hook, bool $default ): bool {
		return function_exists( 'apply_filters' ) ? (bool) apply_filters( $hook, $default ) : $default;
	}

	/**
	 * WordPress script handle from a tag id (`foo` for `foo-js`, `foo-js-extra`, `foo-js-before`, `foo-js-after`).
	 *
	 * @param string $script_id Tag id.
	 * @return string|null
	 */
	private static function script_handle( string $script_id ): ?string {
		return ( '' !== $script_id && preg_match( '/^(.+)-js(?:-extra|-before|-after)?$/', $script_id, $hm ) ) ? $hm[1] : null;
	}

	/**
	 * Whether a haystack contains any Delay JS exclusion keyword.
	 *
	 * @param string   $haystack   Text to search.
	 * @param string[] $delay_excl Exclusion keywords.
	 * @return bool
	 */
	private static function matches_exclusion( string $haystack, array $delay_excl ): bool {
		foreach ( $delay_excl as $ex ) {
			if ( '' !== $ex && stripos( $haystack, $ex ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hosts whose scripts count as the site's own for the "third-party only" Delay JS scope:
	 * the site host (with and without `www.`) and the CDN host. Extend with `wpst_delay_js_first_party_hosts`.
	 *
	 * @param string               $site_url Site URL.
	 * @param array<string, mixed> $settings Settings.
	 * @return string[]
	 */
	public static function first_party_hosts( string $site_url, array $settings = array() ): array {
		$hosts = array();
		foreach ( array( $site_url, ! empty( $settings['cdn_enabled'] ) ? (string) ( $settings['cdn_cname'] ?? '' ) : '' ) as $url ) {
			$url = trim( $url );
			if ( '' === $url ) {
				continue;
			}
			if ( ! preg_match( '#^(?:https?:)?//#i', $url ) ) {
				$url = 'https://' . $url;
			}
			$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$bare    = preg_replace( '/^www\./', '', $host );
				$hosts[] = $bare;
				$hosts[] = 'www.' . $bare;
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			$hosts = (array) apply_filters( 'wpst_delay_js_first_party_hosts', $hosts, $site_url );
		}
		return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) ) );
	}

	/**
	 * Inline snippets that load a third-party service (matched as keywords in the inline code).
	 * Extend with `wpst_delay_js_third_party_inline`.
	 *
	 * @return string[]
	 */
	public static function third_party_inline_keywords(): array {
		$keys = array(
			'googletagmanager.com',
			'google-analytics.com',
			'googlesyndication.com',
			'googleadservices.com',
			'doubleclick.net',
			'connect.facebook.net',
			'fbq(',
			'static.hotjar.com',
			'clarity.ms',
			'snap.licdn.com',
			'analytics.tiktok.com',
			'ttq.',
			'static.ads-twitter.com',
			's.pinimg.com',
			'sc-static.net',
			'mc.yandex.ru',
			'hm.baidu.com',
			'embed.tawk.to',
			'widget.intercom.io',
			'js.hs-scripts.com',
			'client.crisp.chat',
			'code.tidio.co',
			'static.zdassets.com',
			'js.driftt.com',
		);
		if ( function_exists( 'apply_filters' ) ) {
			$keys = (array) apply_filters( 'wpst_delay_js_third_party_inline', $keys );
		}
		return array_values( array_filter( array_map( 'strval', $keys ) ) );
	}

	/**
	 * Whether a script counts as third-party: an external `src` on another domain, or an inline
	 * snippet that loads a known third-party service.
	 *
	 * @param string   $src         Script src ('' for inline).
	 * @param string   $body        Inline code.
	 * @param string[] $first_hosts First-party hosts.
	 * @return bool
	 */
	public static function is_third_party_script( string $src, string $body, array $first_hosts ): bool {
		$src = trim( $src );
		if ( '' !== $src ) {
			if ( ! preg_match( '#^(?:https?:)?//([^/?\#:]+)#i', $src, $hm ) ) {
				return false; // Relative, data: or blob: URL.
			}
			return ! in_array( strtolower( $hm[1] ), $first_hosts, true );
		}
		return '' !== trim( $body ) && self::matches_exclusion( $body, self::third_party_inline_keywords() );
	}

	/**
	 * Delay JS decision per handle that has a main external script (`<script id="foo-js" src=...>`).
	 *
	 * `true` = keep the handle (main + companions) un-delayed, `false` = delay all of them.
	 * The main script decides: it is excluded when its src or id matches an exclusion keyword
	 * or it carries a no-delay marker. Handles without a main external script are not listed,
	 * so their inline tags are judged one by one.
	 *
	 * @param string        $html        HTML document.
	 * @param string[]      $delay_excl  Exclusion keywords.
	 * @param string[]|null $first_hosts First-party hosts when only third-party scripts are delayed (null = all scripts).
	 * @return array<string, bool>
	 */
	private function find_script_handle_decisions( string $html, array $delay_excl, ?array $first_hosts = null ): array {
		$handles = array();
		if ( ! preg_match_all( '#<script\b([^>]*)>#i', $html, $tags ) ) {
			return $handles;
		}
		foreach ( $tags[1] as $attrs ) {
			if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $attrs, $sm ) || ! preg_match( '/\bid=["\']([^"\']+)-js["\']/i', $attrs, $im ) ) {
				continue;
			}
			$haystack            = html_entity_decode( $sm[1], ENT_QUOTES ) . "\n" . $im[1] . '-js';
			$handles[ $im[1] ] = self::has_no_delay_marker( $attrs ) || self::matches_exclusion( $haystack, $delay_excl )
				|| ( null !== $first_hosts && ! self::is_third_party_script( html_entity_decode( $sm[1], ENT_QUOTES ), '', $first_hosts ) );
		}
		return $handles;
	}

	/**
	 * Interaction-driven Delay JS bootstrapper (inline JS, no wrapper tag).
	 *
	 * - Any first interaction (scroll, pointer, touch, key, mouse move) runs the delayed
	 *   scripts immediately and in document order; `$ms` > 0 adds a no-interaction fallback.
	 *   Chrome fires a synthetic zero-movement `mousemove` after load (also in Lighthouse),
	 *   which is ignored so it does not count as an interaction.
	 * - Delayed scripts usually run after `DOMContentLoaded`/`load` already fired. Handlers
	 *   they register for those events would never run, so while they execute, such
	 *   registrations are captured and invoked once all delayed scripts have finished.
	 *   Events that have not fired yet are left to fire normally (no double calls).
	 *
	 * - Idle mode (`$idle`): the scripts also start once the page has loaded and the browser is
	 *   idle (`requestIdleCallback`), without waiting for an interaction; an earlier interaction
	 *   still starts them right away.
	 *
	 * @param int  $ms   Fallback timeout in milliseconds (0 = interaction only).
	 * @param bool $idle Run when the browser is idle after load.
	 * @return string
	 */
	private function delay_js_loader( int $ms, bool $idle = false ): string {
		$js = <<<'JS'
(function(){var loaded=false,winLoaded=document.readyState==="complete",ev=["keydown","mousedown","mousemove","pointerdown","touchmove","touchstart","touchend","wheel","scroll"],queue=[],patched=[];
window.addEventListener("load",function(){winLoaded=true;});
function fired(t,n){if(n==="DOMContentLoaded")return document.readyState!=="loading";if(n==="load"&&t===window)return winLoaded;return false;}
function patch(t){var orig=t.addEventListener;patched.push([t,orig]);t.addEventListener=function(n,f,o){if(f&&fired(t,n)){queue.push([t,n,f]);return;}return orig.call(this,n,f,o);};}
function unpatch(){patched.forEach(function(p){p[0].addEventListener=p[1];});}
function flush(){for(var i=0;i<queue.length;i++){var q=queue[i];try{var e=new Event(q[1]);if(typeof q[2]==="function"){q[2].call(q[0],e);}else if(q[2].handleEvent){q[2].handleEvent(e);}}catch(err){setTimeout(function(){throw err;});}}queue=[];unpatch();window.dispatchEvent(new Event("wpst-scripts-loaded"));}
function trigger(e){if(e&&e.type==="mousemove"&&!e.movementX&&!e.movementY)return;run();}
function run(){if(loaded)return;loaded=true;ev.forEach(function(e){window.removeEventListener(e,trigger,{passive:true});});patch(document);patch(window);var list=Array.prototype.slice.call(document.querySelectorAll("script[type='wpstlazyloadscript']"));(function next(i){if(i>=list.length){flush();return;}var old=list[i],s=document.createElement("script");Array.prototype.forEach.call(old.attributes,function(a){if(a.name==="type")return;if(a.name==="data-wpst-type"){s.type=a.value;return;}if(a.name==="data-wpst-src"){s.src=a.value;}else{s.setAttribute(a.name,a.value);}});if(s.src){s.async=false;s.onload=s.onerror=function(){next(i+1);};old.parentNode.replaceChild(s,old);}else{s.text=old.textContent;old.parentNode.replaceChild(s,old);next(i+1);}})(0);}
ev.forEach(function(e){window.addEventListener(e,trigger,{passive:true});});
JS;
		$js = str_replace( "\n", '', $js );
		if ( $idle ) {
			$js .= 'function idle(){(window.requestIdleCallback||function(f){setTimeout(f,1);})(run,{timeout:3000});}if(winLoaded){idle();}else{window.addEventListener("load",idle);}';
		} elseif ( $ms > 0 ) {
			$js .= 'setTimeout(run,' . $ms . ');';
		}
		return $js . '})();';
	}

	/**
	 * Regex patterns (matched against the text between `<!--` and `-->`) of HTML comments
	 * that Minify HTML keeps.
	 *
	 * Defaults: conditional comments, the page-cache marker and Cloudflare directives
	 * (`email_off`, `sse`, and their closing `/` forms). Extend with the
	 * `wpst_minify_html_keep_comments` filter.
	 *
	 * @return string[]
	 */
	public static function kept_comment_patterns(): array {
		$patterns = array(
			'/^\[if\b/i',
			'/^<!\[endif\]/i',
			'/^\s*Cached by WP Super Toolkit/',
			'/^\s*\/?\s*(?:email_off|sse)\s*$/i',
		);
		if ( function_exists( 'apply_filters' ) ) {
			$patterns = (array) apply_filters( 'wpst_minify_html_keep_comments', $patterns );
		}
		return $patterns;
	}

	/**
	 * Minify HTML safely while preserving `<pre>`, `<textarea>`, `<script>`, `<style>`, `<code>`.
	 *
	 * @param string $html HTML document.
	 * @return string
	 */
	public function minify_html( string $html ): string {
		$protected = array();
		$shielded  = preg_replace_callback(
			'#<(pre|textarea|script|style|code)\b[^>]*>.*?</\1>#is',
			static function ( array $m ) use ( &$protected ): string {
				$key               = '___WPST_PROTECT_' . count( $protected ) . '___';
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		// Scripts and <pre> blocks could not be set aside (PCRE limit on a huge inline block):
		// collapsing whitespace inside them would break the page, so leave it unminified.
		if ( null === $shielded ) {
			return $html;
		}
		$html = $shielded;

		// Strip regular HTML comments, except the ones on the keep list (conditional comments,
		// our cache marker, Cloudflare directives such as <!--email_off--> and <!--sse-->).
		$keep = self::kept_comment_patterns();
		$html = self::rx_cb(
			'/<!--(.*?)-->/s',
			static function ( array $m ) use ( $keep ): string {
				foreach ( $keep as $pattern ) {
					if ( is_string( $pattern ) && '' !== $pattern && @preg_match( $pattern, $m[1] ) ) {
						return $m[0];
					}
				}
				return '';
			},
			$html
		);
		// Collapse whitespace between tags and redundant spaces.
		$html = self::rx( '/>\s+</', '> <', $html );
		$html = self::rx( '/[ \t\r\n]+/', ' ', $html );

		if ( ! empty( $protected ) ) {
			$html = strtr( $html, $protected );
		}

		return trim( $html );
	}

	/**
	 * preg_replace() that hands back the input unchanged when PCRE gives up (backtrack or JIT
	 * limit on a very large inline script/style): an empty string here would be a blank page.
	 *
	 * @param string|array<int, string> $pattern     Pattern(s).
	 * @param string|array<int, string> $replacement Replacement(s).
	 * @param string                    $subject     Subject.
	 * @param int                       $limit       Limit.
	 * @return string
	 */
	private static function rx( $pattern, $replacement, $subject, int $limit = -1 ): string {
		$subject = (string) $subject;
		$out     = preg_replace( $pattern, $replacement, $subject, $limit );
		return null === $out ? $subject : $out;
	}

	/**
	 * preg_replace_callback() with the same fail-safe as rx().
	 *
	 * @param string   $pattern  Pattern.
	 * @param callable $callback Callback.
	 * @param string   $subject  Subject.
	 * @param int      $limit    Limit.
	 * @return string
	 */
	private static function rx_cb( string $pattern, callable $callback, $subject, int $limit = -1 ): string {
		$subject = (string) $subject;
		$out     = preg_replace_callback( $pattern, $callback, $subject, $limit );
		return null === $out ? $subject : $out;
	}
}
