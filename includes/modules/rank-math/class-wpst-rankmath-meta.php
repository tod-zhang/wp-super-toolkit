<?php
/**
 * Rank Math SEO compatible Meta Manager, Settings, Local 0-100 SEO Score Analyzer,
 * Editor Meta Box, and legacy `wp_rank_math_redirections` importer.
 *
 * Directly reads/writes `rank_math_*` post/term/user meta and inherits global
 * `rank-math-options-*` defaults for zero-migration takeover.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_RankMath_Meta {

	/**
	 * Core Rank Math post meta keys exposed to REST `/wp/v2/*` and managed securely.
	 *
	 * @var array<int, string>
	 */
	public const CORE_META_KEYS = array(
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_canonical_url',
		'rank_math_robots',
		'rank_math_advanced_robots',
		'rank_math_primary_category',
		'rank_math_pillar_content',
		'rank_math_seo_score',
		'rank_math_breadcrumb_title',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_facebook_image',
		'rank_math_facebook_image_id',
		'rank_math_twitter_use_facebook',
		'rank_math_twitter_card_type',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
		'rank_math_twitter_image',
		'rank_math_rich_snippet',
		'rank_math_snippet_article_type',
	);

	/**
	 * Register hooks for REST meta exposure, editor meta box, save handler, and admin column.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_rest_meta' ), 20 );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta_box' ), 15, 2 );

		if ( is_admin() ) {
			foreach ( array( 'post', 'page' ) as $pt ) {
				add_filter( "manage_{$pt}_posts_columns", array( $this, 'add_score_column' ) );
				add_action( "manage_{$pt}_posts_custom_column", array( $this, 'render_score_column' ), 10, 2 );
			}
		}
	}

	/**
	 * Return Rank Math module settings merged with defaults and legacy `rank-math-options-*` fallbacks.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$legacy_titles  = get_option( 'rank-math-options-titles', array() );
		$legacy_general = get_option( 'rank-math-options-general', array() );

		$defaults = array(
			'headless_support'     => true,
			'sitemap_enabled'      => true,
			'breadcrumbs_enabled'  => true,
			'breadcrumb_sep'       => is_array( $legacy_general ) && ! empty( $legacy_general['breadcrumbs_separator'] ) ? (string) $legacy_general['breadcrumbs_separator'] : '»',
			'breadcrumb_home'      => is_array( $legacy_general ) && ! empty( $legacy_general['breadcrumbs_home_label'] ) ? (string) $legacy_general['breadcrumbs_home_label'] : __( '首页', 'wp-super-toolkit' ),
			'image_auto_alt'       => true,
			'image_auto_title'     => false,
			'ext_links_nofollow'   => false,
			'ext_links_new_tab'    => false,
			'ext_links_whitelist'  => '',
			'indexnow_enabled'     => false,
			'indexnow_key'         => '',
			'title_separator'      => is_array( $legacy_titles ) && ! empty( $legacy_titles['title_separator'] ) ? (string) $legacy_titles['title_separator'] : '-',
			'homepage_title'       => is_array( $legacy_titles ) && ! empty( $legacy_titles['homepage_title'] ) ? (string) $legacy_titles['homepage_title'] : '%sitename% %sep% %sitedesc%',
			'homepage_description' => is_array( $legacy_titles ) && ! empty( $legacy_titles['homepage_description'] ) ? (string) $legacy_titles['homepage_description'] : '%sitedesc%',
			'post_title_tpl'       => is_array( $legacy_titles ) && ! empty( $legacy_titles['pt_post_title'] ) ? (string) $legacy_titles['pt_post_title'] : '%title% %sep% %sitename%',
			'page_title_tpl'       => is_array( $legacy_titles ) && ! empty( $legacy_titles['pt_page_title'] ) ? (string) $legacy_titles['pt_page_title'] : '%title% %sep% %sitename%',
			'default_robots'       => array( 'index' ),
			'schema_org_type'      => 'Organization',
			'schema_org_name'      => '',
			'schema_org_logo'      => '',
			'default_og_image'     => is_array( $legacy_titles ) && ! empty( $legacy_titles['open_graph_image'] ) ? (string) $legacy_titles['open_graph_image'] : '',
			'custom_robots_txt'    => '',
		);

		$saved = get_option( 'wpst_rankmath_settings', array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * Register all `rank_math_*` post meta keys with `show_in_rest => true` so `/wp/v2/posts` works seamlessly.
	 *
	 * @return void
	 */
	public function register_rest_meta(): void {
		if ( ! function_exists( 'register_post_meta' ) ) {
			return;
		}

		foreach ( self::CORE_META_KEYS as $key ) {
			$is_array = in_array( $key, array( 'rank_math_robots', 'rank_math_advanced_robots' ), true );
			register_post_meta(
				'',
				$key,
				array(
					'single'        => true,
					'type'          => $is_array ? 'array' : 'string',
					'show_in_rest'  => $is_array
						? array(
							'schema' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						)
						: true,
					'auth_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				)
			);
		}
	}

	/**
	 * Validate whether a meta key is an allowed `rank_math_*` key (blocks arbitrary meta escalation).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public function is_allowed_meta_key( string $key ): bool {
		return str_starts_with( $key, 'rank_math_' ) && (bool) preg_match( '/^rank_math_[a-zA-Z0-9_-]+$/', $key );
	}

	/**
	 * Normalize robots directive into an array of lowercase tokens matching Rank Math format.
	 *
	 * @param mixed $robots Raw robots string or array.
	 * @return array<int, string>
	 */
	public function normalize_robots( $robots ): array {
		if ( is_string( $robots ) ) {
			$robots = array_filter( array_map( 'trim', explode( ',', $robots ) ) );
		}
		if ( ! is_array( $robots ) ) {
			return array();
		}

		$allowed = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' );
		$out     = array();
		foreach ( $robots as $val ) {
			$v = strtolower( trim( (string) $val ) );
			if ( in_array( $v, $allowed, true ) ) {
				$out[] = $v;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Securely update `rank_math_*` meta for a post, term, or user.
	 *
	 * Rejects any non-`rank_math_*` meta key to prevent privilege escalation.
	 *
	 * @param string               $object_type 'post', 'page', CPT slug, 'term', or 'user'.
	 * @param int                  $object_id   Object ID.
	 * @param array<string, mixed> $meta        Key-value pairs of `rank_math_*` metadata.
	 * @return array{updated: array<int, string>, rejected: array<int, string>}
	 */
	public function update_object_meta( string $object_type, int $object_id, array $meta ): array {
		$updated  = array();
		$rejected = array();

		$target_type = in_array( $object_type, array( 'term', 'user' ), true ) ? $object_type : 'post';

		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			if ( ! $this->is_allowed_meta_key( $key ) ) {
				$rejected[] = $key;
				continue;
			}

			$is_empty = ( '' === $value || null === $value || ( is_array( $value ) && empty( $value ) ) );

			if ( 'rank_math_robots' === $key && ! $is_empty ) {
				$value = $this->normalize_robots( $value );
			} elseif ( is_string( $value ) && ! str_starts_with( $key, 'rank_math_schema_' ) ) {
				$value = 'rank_math_canonical_url' === $key || str_ends_with( $key, '_image' )
					? esc_url_raw( $value )
					: sanitize_text_field( $value );
			}

			if ( 'term' === $target_type ) {
				if ( $is_empty ) {
					if ( function_exists( 'delete_term_meta' ) ) {
						delete_term_meta( $object_id, $key );
					}
				} elseif ( function_exists( 'update_term_meta' ) ) {
					update_term_meta( $object_id, $key, $value );
				}
			} elseif ( 'user' === $target_type ) {
				if ( $is_empty ) {
					if ( function_exists( 'delete_user_meta' ) ) {
						delete_user_meta( $object_id, $key );
					}
				} elseif ( function_exists( 'update_user_meta' ) ) {
					update_user_meta( $object_id, $key, $value );
				}
			} else {
				if ( $is_empty ) {
					delete_post_meta( $object_id, $key );
				} else {
					update_post_meta( $object_id, $key, $value );
				}
			}

			$updated[] = $key;
		}

		// Recompute local SEO score when post SEO fields change.
		if ( 'post' === $target_type && ! empty( $updated ) ) {
			$post = get_post( $object_id );
			if ( $post ) {
				$analysis = $this->calculate_seo_score( $post );
				update_post_meta( $object_id, 'rank_math_seo_score', (string) $analysis['score'] );
			}
		}

		return array(
			'updated'  => $updated,
			'rejected' => $rejected,
		);
	}

	/**
	 * Retrieve all stored `rank_math_schema_*` schema objects for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array<string, mixed>>
	 */
	public function get_post_schemas( int $post_id ): array {
		global $wpdb;
		$schemas = array();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
				$post_id,
				'rank_math_schema_%'
			),
			ARRAY_A
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$val = maybe_unserialize( $row['meta_value'] );
				if ( is_string( $val ) && '' !== $val && ( '{' === $val[0] || '[' === $val[0] ) ) {
					$decoded = json_decode( $val, true );
					if ( is_array( $decoded ) ) {
						$val = $decoded;
					}
				}
				if ( is_array( $val ) && ! empty( $val ) ) {
					$id             = 'schema-' . (int) ( $row['meta_id'] ?? count( $schemas ) );
					$schemas[ $id ] = $val;
				}
			}
		}

		return $schemas;
	}

	/**
	 * Save Rank Math Schema objects for a post (`updateSchemas` endpoint).
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $schemas Associative map of schema payloads.
	 * @return array<string, array<string, mixed>> Saved schema map.
	 */
	public function save_post_schemas( int $post_id, array $schemas ): array {
		global $wpdb;

		// Remove previous `rank_math_schema_*` rows for clean replacement.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
				$post_id,
				'rank_math_schema_%'
			)
		);

		$saved      = array();
		$first_type = '';

		foreach ( $schemas as $schema_key => $schema ) {
			if ( ! is_array( $schema ) || empty( $schema ) ) {
				continue;
			}
			$type = sanitize_key( (string) ( $schema['@type'] ?? 'Article' ) );
			if ( '' === $type ) {
				$type = 'Article';
			}
			// Preserve PascalCase for standard Schema.org types.
			$raw_type = (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) ( $schema['@type'] ?? 'Article' ) );
			$raw_type = '' !== $raw_type ? $raw_type : 'Article';
			if ( '' === $first_type ) {
				$first_type = strtolower( $raw_type );
			}

			$meta_key = 'rank_math_schema_' . $raw_type;
			update_post_meta( $post_id, $meta_key, $schema );
			$saved[ (string) $schema_key ] = $schema;
		}

		if ( '' !== $first_type ) {
			update_post_meta( $post_id, 'rank_math_rich_snippet', $first_type );
		} else {
			delete_post_meta( $post_id, 'rank_math_rich_snippet' );
		}

		return $saved;
	}

	/**
	 * Local 0-100 SEO Score Analyzer evaluating Rank Math's key on-page SEO signals.
	 *
	 * @param WP_Post|object $post Post object.
	 * @return array{score: int, checks: array<int, array{key: string, label: string, pass: bool, points: int}>}
	 */
	public function calculate_seo_score( $post ): array {
		$post_id = (int) ( $post->ID ?? 0 );
		$kw_raw  = (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		$kw_list = array_values( array_filter( array_map( 'trim', explode( ',', $kw_raw ) ) ) );
		$primary = isset( $kw_list[0] ) ? mb_strtolower( $kw_list[0] ) : '';

		$seo_title = (string) get_post_meta( $post_id, 'rank_math_title', true );
		if ( '' === $seo_title ) {
			$seo_title = (string) ( $post->post_title ?? '' );
		} elseif ( class_exists( 'WPST_RankMath_Frontend' ) ) {
			$seo_title = WPST_RankMath_Frontend::instance()->replace_vars( $seo_title, $post );
		}
		$seo_desc = (string) get_post_meta( $post_id, 'rank_math_description', true );
		if ( '' !== $seo_desc && class_exists( 'WPST_RankMath_Frontend' ) ) {
			$seo_desc = WPST_RankMath_Frontend::instance()->replace_vars( $seo_desc, $post );
		}
		$content  = (string) ( $post->post_content ?? '' );
		$plain    = trim( strip_tags( $content ) );
		$slug     = mb_strtolower( (string) ( $post->post_name ?? '' ) );

		$checks = array();

		// 1. Focus keyword set (15 pts).
		$checks[] = array(
			'key'    => 'has_keyword',
			'label'  => __( '已设置核心聚焦关键词', 'wp-super-toolkit' ),
			'pass'   => '' !== $primary,
			'points' => 15,
		);

		// 2. Keyword in SEO Title (15 pts).
		$checks[] = array(
			'key'    => 'kw_in_title',
			'label'  => __( 'SEO 标题中包含聚焦关键词', 'wp-super-toolkit' ),
			'pass'   => '' !== $primary && mb_stripos( $seo_title, $primary ) !== false,
			'points' => 15,
		);

		// 3. Keyword in Meta Description (12 pts).
		$checks[] = array(
			'key'    => 'kw_in_desc',
			'label'  => __( 'SEO 描述 (Meta Description) 中包含聚焦关键词', 'wp-super-toolkit' ),
			'pass'   => '' !== $primary && mb_stripos( $seo_desc, $primary ) !== false,
			'points' => 12,
		);

		// 4. Keyword in URL slug (10 pts).
		$kw_slug  = str_replace( ' ', '-', $primary );
		$checks[] = array(
			'key'    => 'kw_in_url',
			'label'  => __( 'URL 别名中包含关键词', 'wp-super-toolkit' ),
			'pass'   => '' !== $primary && ( str_contains( $slug, $primary ) || str_contains( $slug, $kw_slug ) ),
			'points' => 10,
		);

		// 5. Keyword in opening 20% of content (12 pts).
		$intro_len = max( 150, (int) ( mb_strlen( $plain ) * 0.2 ) );
		$intro     = mb_substr( $plain, 0, $intro_len );
		$checks[]  = array(
			'key'    => 'kw_in_intro',
			'label'  => __( '正文开头部分自然出现聚焦关键词', 'wp-super-toolkit' ),
			'pass'   => '' !== $primary && mb_stripos( $intro, $primary ) !== false,
			'points' => 12,
		);

		// 6. Keyword in H2/H3 subheadings (10 pts).
		$has_h_kw = false;
		if ( '' !== $primary && preg_match_all( '#<h[2-4]\b[^>]*>(.*?)</h[2-4]>#is', $content, $hm ) ) {
			foreach ( $hm[1] as $heading ) {
				if ( mb_stripos( strip_tags( $heading ), $primary ) !== false ) {
					$has_h_kw = true;
					break;
				}
			}
		}
		$checks[] = array(
			'key'    => 'kw_in_headings',
			'label'  => __( 'H2/H3 子标题中包含聚焦关键词', 'wp-super-toolkit' ),
			'pass'   => $has_h_kw,
			'points' => 10,
		);

		// 7. Content length >= 300 chars/words (10 pts).
		$checks[] = array(
			'key'    => 'content_length',
			'label'  => __( '正文内容充足（≥ 300 字符）', 'wp-super-toolkit' ),
			'pass'   => mb_strlen( $plain ) >= 300,
			'points' => 10,
		);

		// 8. Contains links (8 pts).
		$checks[] = array(
			'key'    => 'has_links',
			'label'  => __( '正文包含内部或外部参考链接', 'wp-super-toolkit' ),
			'pass'   => (bool) preg_match( '/<a\b[^>]*href=["\']https?:\/\/|href=["\']\//i', $content ),
			'points' => 8,
		);

		// 9. Contains image with alt attribute (8 pts).
		$checks[] = array(
			'key'    => 'has_image_alt',
			'label'  => __( '正文包含配图且带有 Alt 属性', 'wp-super-toolkit' ),
			'pass'   => (bool) preg_match( '/<img\b[^>]*\balt=["\'][^"\']+["\']/i', $content ),
			'points' => 8,
		);

		$score = 0;
		foreach ( $checks as $chk ) {
			if ( $chk['pass'] ) {
				$score += $chk['points'];
			}
		}

		return array(
			'score'  => min( 100, $score ),
			'checks' => $checks,
		);
	}

	/**
	 * Register Post/Page SEO Meta Box (Rank Math compatible fields).
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		$post_types = function_exists( 'get_post_types' ) ? get_post_types( array( 'public' => true ) ) : array( 'post', 'page' );
		unset( $post_types['attachment'] );

		foreach ( $post_types as $pt ) {
			add_meta_box(
				'wpst_rankmath_seo_box',
				__( 'SEO 优化设置与评分 (Rank Math 兼容 - WP Super Toolkit)', 'wp-super-toolkit' ),
				array( $this, 'render_meta_box' ),
				(string) $pt,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Render SEO Meta Box inside post editor.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	public function render_meta_box( $post ): void {
		wp_nonce_field( 'wpst_rm_meta', 'wpst_rm_nonce' );
		$id        = (int) $post->ID;
		$title     = (string) get_post_meta( $id, 'rank_math_title', true );
		$desc      = (string) get_post_meta( $id, 'rank_math_description', true );
		$keyword   = (string) get_post_meta( $id, 'rank_math_focus_keyword', true );
		$canonical = (string) get_post_meta( $id, 'rank_math_canonical_url', true );
		$robots    = $this->normalize_robots( get_post_meta( $id, 'rank_math_robots', true ) );
		$snippet   = (string) get_post_meta( $id, 'rank_math_rich_snippet', true );
		$og_title  = (string) get_post_meta( $id, 'rank_math_facebook_title', true );
		$og_desc   = (string) get_post_meta( $id, 'rank_math_facebook_description', true );
		$og_img    = (string) get_post_meta( $id, 'rank_math_facebook_image', true );
		$analysis  = $this->calculate_seo_score( $post );
		$score     = (int) $analysis['score'];
		$color     = $score >= 80 ? '#00a32a' : ( $score >= 50 ? '#dba617' : '#d63638' );
		?>
		<div style="display:grid;grid-template-columns:2fr 1fr;gap:18px;">
			<div>
				<p>
					<label><strong><?php esc_html_e( '聚焦关键词 (rank_math_focus_keyword，逗号分隔)：', 'wp-super-toolkit' ); ?></strong></label><br>
					<input type="text" name="wpst_rm[rank_math_focus_keyword]" class="large-text" value="<?php echo esc_attr( $keyword ); ?>" />
				</p>
				<p>
					<label><strong><?php esc_html_e( 'SEO 标题 (rank_math_title，支持 %title% %sep% %sitename%)：', 'wp-super-toolkit' ); ?></strong></label><br>
					<input type="text" name="wpst_rm[rank_math_title]" class="large-text" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php echo esc_attr( (string) $post->post_title ); ?>" />
				</p>
				<p>
					<label><strong><?php esc_html_e( 'SEO 描述 (rank_math_description)：', 'wp-super-toolkit' ); ?></strong></label><br>
					<textarea name="wpst_rm[rank_math_description]" rows="3" class="large-text"><?php echo esc_textarea( $desc ); ?></textarea>
				</p>
				<p>
					<label><strong><?php esc_html_e( '规范链接 Canonical URL (rank_math_canonical_url)：', 'wp-super-toolkit' ); ?></strong></label><br>
					<input type="url" name="wpst_rm[rank_math_canonical_url]" class="large-text" value="<?php echo esc_attr( $canonical ); ?>" />
				</p>
				<p>
					<strong><?php esc_html_e( 'Robots 指令：', 'wp-super-toolkit' ); ?></strong>
					<?php foreach ( array( 'noindex' => 'No Index', 'nofollow' => 'No Follow', 'noarchive' => 'No Archive', 'nosnippet' => 'No Snippet' ) as $rk => $rl ) : ?>
						<label style="margin-right:12px;">
							<input type="checkbox" name="wpst_rm_robots[]" value="<?php echo esc_attr( $rk ); ?>" <?php checked( in_array( $rk, $robots, true ) ); ?> />
							<?php echo esc_html( $rl ); ?>
						</label>
					<?php endforeach; ?>
				</p>
				<p>
					<label><strong><?php esc_html_e( 'Schema 结构化数据类型：', 'wp-super-toolkit' ); ?></strong></label>
					<select name="wpst_rm[rank_math_rich_snippet]">
						<option value="" <?php selected( $snippet, '' ); ?>>自动默认 (Article / WebPage)</option>
						<option value="article" <?php selected( $snippet, 'article' ); ?>>Article (文章)</option>
						<option value="blogposting" <?php selected( $snippet, 'blogposting' ); ?>>BlogPosting (博客文章)</option>
						<option value="newsarticle" <?php selected( $snippet, 'newsarticle' ); ?>>NewsArticle (新闻)</option>
						<option value="product" <?php selected( $snippet, 'product' ); ?>>Product (产品)</option>
						<option value="faqpage" <?php selected( $snippet, 'faqpage' ); ?>>FAQPage (问答)</option>
						<option value="off" <?php selected( $snippet, 'off' ); ?>>关闭 Schema</option>
					</select>
				</p>
				<details style="margin-top:10px;">
					<summary style="cursor:pointer;font-weight:600;"><?php esc_html_e( '社交分享卡片 (OpenGraph / Twitter) 覆盖设置', 'wp-super-toolkit' ); ?></summary>
					<p><label>OG 标题</label><input type="text" name="wpst_rm[rank_math_facebook_title]" class="large-text" value="<?php echo esc_attr( $og_title ); ?>" /></p>
					<p><label>OG 描述</label><textarea name="wpst_rm[rank_math_facebook_description]" rows="2" class="large-text"><?php echo esc_textarea( $og_desc ); ?></textarea></p>
					<p><label>OG 图片 URL</label><input type="url" name="wpst_rm[rank_math_facebook_image]" class="large-text" value="<?php echo esc_attr( $og_img ); ?>" /></p>
				</details>
			</div>
			<div style="background:#f9f9fb;border:1px solid #e2e4e7;border-radius:8px;padding:14px;">
				<div style="font-size:13px;color:#646970;">本地 SEO 评分</div>
				<div style="font-size:28px;font-weight:700;color:<?php echo esc_attr( $color ); ?>;margin:4px 0 10px;"><?php echo esc_html( (string) $score ); ?> / 100</div>
				<ul style="margin:0;padding-left:0;list-style:none;font-size:12px;">
					<?php foreach ( $analysis['checks'] as $chk ) : ?>
						<li style="margin:5px 0;color:<?php echo $chk['pass'] ? '#007a1f' : '#8c2f39'; ?>;">
							<?php echo $chk['pass'] ? '✓ ' : '✗ '; ?><?php echo esc_html( $chk['label'] ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
	}

	/**
	 * Save SEO Meta Box fields into `rank_math_*` post meta.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function save_meta_box( int $post_id, $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['wpst_rm_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpst_rm_nonce'] ) ), 'wpst_rm_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$fields = isset( $_POST['wpst_rm'] ) && is_array( $_POST['wpst_rm'] ) ? wp_unslash( $_POST['wpst_rm'] ) : array();
		$robots = isset( $_POST['wpst_rm_robots'] ) && is_array( $_POST['wpst_rm_robots'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['wpst_rm_robots'] ) )
			: array( 'index' );

		$fields['rank_math_robots'] = $robots;
		$this->update_object_meta( 'post', $post_id, $fields );
	}

	/**
	 * Add SEO Score column to Posts & Pages list.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_score_column( array $columns ): array {
		$columns['wpst_seo_score'] = __( 'SEO 评分', 'wp-super-toolkit' );
		return $columns;
	}

	/**
	 * Render SEO Score badge in Posts & Pages list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_score_column( string $column, int $post_id ): void {
		if ( 'wpst_seo_score' !== $column ) {
			return;
		}
		$score = (int) get_post_meta( $post_id, 'rank_math_seo_score', true );
		$kw    = (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		$bg    = $score >= 80 ? '#e7f6ea' : ( $score >= 50 ? '#fcf3cf' : '#fde8e8' );
		$fg    = $score >= 80 ? '#007a1f' : ( $score >= 50 ? '#9a6700' : '#b42318' );
		echo '<span style="display:inline-block;padding:2px 8px;border-radius:999px;font-weight:600;background:' . esc_attr( $bg ) . ';color:' . esc_attr( $fg ) . ';">' . esc_html( (string) $score ) . ' / 100</span>';
		if ( '' !== $kw ) {
			echo '<br><small style="color:#646970;">' . esc_html( $kw ) . '</small>';
		}
	}

	/**
	 * Import redirect rules from legacy `{$wpdb->prefix}rank_math_redirections` table into Module 2 Redirection DB.
	 *
	 * @param WPST_Redirection_DB $redir_db Redirection DB instance.
	 * @return int Number of imported rules.
	 */
	public function import_rankmath_redirections( WPST_Redirection_DB $redir_db ): int {
		global $wpdb;
		$rm_table = $wpdb->prefix . 'rank_math_redirections';
		$exists   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rm_table ) );
		if ( $exists !== $rm_table ) {
			return 0;
		}

		$rows = $wpdb->get_results( "SELECT * FROM {$rm_table}", ARRAY_A );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return 0;
		}

		$imported = 0;
		foreach ( $rows as $row ) {
			$sources = maybe_unserialize( $row['sources'] ?? '' );
			if ( ! is_array( $sources ) ) {
				continue;
			}
			$target = (string) ( $row['url_to'] ?? '' );
			$code   = absint( $row['header_code'] ?? 301 );
			$status = ( (string) ( $row['status'] ?? 'active' ) ) === 'active' ? 'enabled' : 'disabled';

			foreach ( $sources as $src ) {
				$pattern = (string) ( $src['pattern'] ?? '' );
				if ( '' === $pattern ) {
					continue;
				}
				$comparison = (string) ( $src['comparison'] ?? 'exact' );
				$is_regex   = ( 'regex' === $comparison );
				$url        = $is_regex ? $pattern : '/' . ltrim( $pattern, '/' );

				$saved = $redir_db->save_item(
					array(
						'url'         => $url,
						'regex'       => $is_regex,
						'action_type' => in_array( $code, array( 410, 451 ), true ) ? 'error' : 'url',
						'action_code' => $code > 0 ? $code : 301,
						'action_data' => array( 'url' => $target ),
						'match_type'  => 'url',
						'status'      => $status,
						'group_id'    => 1,
						'title'       => __( '从 Rank Math 重定向导入', 'wp-super-toolkit' ),
					)
				);
				if ( ! is_wp_error( $saved ) ) {
					++$imported;
				}
			}
		}

		return $imported;
	}
}
