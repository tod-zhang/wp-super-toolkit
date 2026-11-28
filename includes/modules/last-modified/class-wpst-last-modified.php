<?php
/**
 * WP Last Modified Info compatible module.
 *
 * Features:
 * - Auto-insert before/after content, replace published date, or manual mode
 * - Shortcodes: [lmt-post-modified-info], [lmt-page-modified-info], [lmt-site-modified-info]
 * - Editor meta box: freeze modified date (_lmt_disableupdate), hide per-post (_lmt_disable)
 * - Sortable "最后修改" admin column with last editor name + Dashboard widget
 * - SEO JSON-LD `dateModified` schema with automatic Yoast/RankMath/AIOSEO/SEOPress conflict avoidance
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Last_Modified {

	/**
	 * Singleton reference for template tag helpers.
	 *
	 * @var WPST_Last_Modified|null
	 */
	private static ?WPST_Last_Modified $instance = null;

	/**
	 * Return active instance.
	 *
	 * @return WPST_Last_Modified
	 */
	public static function instance(): WPST_Last_Modified {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register WordPress hooks, shortcodes, meta box, columns, and schema output.
	 *
	 * @return void
	 */
	public function init(): void {
		self::$instance = $this;

		// Compatible shortcodes.
		add_shortcode( 'lmt-post-modified-info', array( $this, 'shortcode_post_modified' ) );
		add_shortcode( 'lmt-page-modified-info', array( $this, 'shortcode_post_modified' ) );
		add_shortcode( 'lmt-site-modified-info', array( $this, 'shortcode_site_modified' ) );

		$settings = $this->get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		// Frontend display hooks.
		if ( in_array( $settings['position'], array( 'before_content', 'after_content' ), true ) ) {
			add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		} elseif ( 'replace_date' === $settings['position'] ) {
			add_filter( 'get_the_date', array( $this, 'filter_replace_date' ), 10, 3 );
			add_filter( 'get_the_time', array( $this, 'filter_replace_time' ), 10, 3 );
		}

		// Freeze modified date & editor controls.
		add_filter( 'wp_insert_post_data', array( $this, 'maybe_freeze_modified_date' ), 99, 2 );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta_box' ), 10, 2 );

		// Schema JSON-LD output.
		if ( 'off' !== $settings['schema_mode'] ) {
			add_action( 'wp_head', array( $this, 'output_schema_json_ld' ), 25 );
		}

		// Admin columns & dashboard widget.
		if ( ! empty( $settings['show_admin_column'] ) && is_admin() ) {
			foreach ( (array) $settings['post_types'] as $pt ) {
				$pt = sanitize_key( (string) $pt );
				add_filter( "manage_{$pt}_posts_columns", array( $this, 'add_admin_column' ) );
				add_action( "manage_{$pt}_posts_custom_column", array( $this, 'render_admin_column' ), 10, 2 );
				add_filter( "manage_edit-{$pt}_sortable_columns", array( $this, 'register_sortable_column' ) );
			}
			add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
		}
	}

	/**
	 * Get module settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$defaults = array(
			'enabled'            => true,
			'position'           => 'before_content',
			'post_types'         => array( 'post', 'page' ),
			'template'           => '最后更新于 %post_modified% · 作者：%author_name%',
			'time_format_mode'   => 'default', // default, custom, human
			'custom_date_format' => 'Y年m月d日 H:i',
			'min_gap_minutes'    => 60,
			'schema_mode'        => 'auto', // auto, inline, off
			'show_admin_column'  => true,
			'show_author_link'   => false,
		);
		$saved = get_option( 'wpst_last_modified_settings', array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * Determine if last modified info should be shown for a post.
	 *
	 * @param WP_Post|object $post          Post object.
	 * @param bool           $ignore_gap    Ignore minimum time gap (for manual shortcodes).
	 * @return bool
	 */
	public function should_display( $post, bool $ignore_gap = false ): bool {
		if ( ! $post || empty( $post->ID ) ) {
			return false;
		}

		$settings = $this->get_settings();
		$disabled = get_post_meta( (int) $post->ID, '_lmt_disable', true );
		if ( 'yes' === $disabled || '1' === (string) $disabled ) {
			return false;
		}

		if ( ! $ignore_gap ) {
			$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
			if ( ! in_array( $post->post_type, $post_types, true ) ) {
				return false;
			}

			$min_gap   = max( 0, (int) $settings['min_gap_minutes'] ) * 60;
			$published = strtotime( (string) ( $post->post_date_gmt ?: $post->post_date ) );
			$modified  = strtotime( (string) ( $post->post_modified_gmt ?: $post->post_modified ) );

			if ( $published && $modified && ( $modified - $published ) < $min_gap ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Render formatted last modified HTML block for a post.
	 *
	 * @param int|WP_Post|null $post_or_id Post object or ID (defaults to current global post).
	 * @param bool             $ignore_gap Ignore minimum time gap.
	 * @return string
	 */
	public function get_modified_info_html( $post_or_id = null, bool $ignore_gap = false ): string {
		$post = $post_or_id ? get_post( $post_or_id ) : get_post();
		if ( ! $post || ! $this->should_display( $post, $ignore_gap ) ) {
			return '';
		}

		$settings = $this->get_settings();
		$mod_ts   = strtotime( (string) $post->post_modified );
		$pub_ts   = strtotime( (string) $post->post_date );

		$date_fmt = 'custom' === $settings['time_format_mode'] && ! empty( $settings['custom_date_format'] )
			? (string) $settings['custom_date_format']
			: (string) get_option( 'date_format', 'Y-m-d' );

		if ( 'human' === $settings['time_format_mode'] && function_exists( 'human_time_diff' ) && $mod_ts ) {
			$now          = function_exists( 'current_time' ) ? (int) current_time( 'timestamp' ) : time();
			$modified_str = sprintf( __( '%s前', 'wp-super-toolkit' ), human_time_diff( $mod_ts, $now ) );
		} else {
			$modified_str = $mod_ts ? date_i18n( $date_fmt, $mod_ts ) : (string) $post->post_modified;
		}

		$published_str = $pub_ts ? date_i18n( $date_fmt, $pub_ts ) : (string) $post->post_date;

		// Last editor falls back to post author.
		$editor_id   = (int) get_post_meta( (int) $post->ID, '_edit_last', true );
		if ( $editor_id <= 0 ) {
			$editor_id = (int) $post->post_author;
		}
		$author_name = function_exists( 'get_the_author_meta' ) ? (string) get_the_author_meta( 'display_name', $editor_id ) : '';
		$author_url  = function_exists( 'get_author_posts_url' ) ? (string) get_author_posts_url( $editor_id ) : '';
		if ( '' === $author_name ) {
			$author_name = __( '管理员', 'wp-super-toolkit' );
		}

		$author_html = ! empty( $settings['show_author_link'] ) && '' !== $author_url
			? '<a href="' . esc_url( $author_url ) . '">' . esc_html( $author_name ) . '</a>'
			: esc_html( $author_name );

		$iso_date  = $mod_ts ? gmdate( 'c', $mod_ts ) : '';
		$time_html = '<time class="wpst-modified-time updated" datetime="' . esc_attr( $iso_date ) . '" itemprop="dateModified">' . esc_html( $modified_str ) . '</time>';

		$template = (string) $settings['template'];
		$rendered = str_replace(
			array( '%post_modified%', '%post_published%', '%author_name%', '%author_url%' ),
			array( $time_html, esc_html( $published_str ), $author_html, esc_url( $author_url ) ),
			$template
		);

		return '<div class="wpst-last-modified-info post-last-modified">' . wp_kses_post( $rendered ) . '</div>';
	}

	/**
	 * Filter `the_content` to inject modified info before or after post content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function filter_content( string $content ): string {
		if ( is_admin() || ( function_exists( 'is_feed' ) && is_feed() ) ) {
			return $content;
		}
		if ( function_exists( 'is_singular' ) && ! is_singular() ) {
			return $content;
		}

		$info = $this->get_modified_info_html();
		if ( '' === $info ) {
			return $content;
		}

		$settings = $this->get_settings();
		if ( 'after_content' === $settings['position'] ) {
			return $content . "\n" . $info;
		}
		return $info . "\n" . $content;
	}

	/**
	 * Replace published date with modified date when `replace_date` mode is enabled.
	 *
	 * @param string      $the_date Formatted date.
	 * @param string      $format   Requested format.
	 * @param WP_Post|int $post     Post object or ID.
	 * @return string
	 */
	public function filter_replace_date( string $the_date, string $format = '', $post = null ): string {
		if ( is_admin() ) {
			return $the_date;
		}
		$p = get_post( $post );
		if ( ! $p || ! $this->should_display( $p ) ) {
			return $the_date;
		}
		$fmt = '' !== $format ? $format : (string) get_option( 'date_format', 'Y-m-d' );
		$ts  = strtotime( (string) $p->post_modified );
		return $ts ? date_i18n( $fmt, $ts ) : $the_date;
	}

	/**
	 * Replace published time with modified time when `replace_date` mode is enabled.
	 *
	 * @param string      $the_time Formatted time.
	 * @param string      $format   Requested format.
	 * @param WP_Post|int $post     Post object or ID.
	 * @return string
	 */
	public function filter_replace_time( string $the_time, string $format = '', $post = null ): string {
		if ( is_admin() ) {
			return $the_time;
		}
		$p = get_post( $post );
		if ( ! $p || ! $this->should_display( $p ) ) {
			return $the_time;
		}
		$fmt = '' !== $format ? $format : (string) get_option( 'time_format', 'H:i' );
		$ts  = strtotime( (string) $p->post_modified );
		return $ts ? date_i18n( $fmt, $ts ) : $the_time;
	}

	/**
	 * Shortcode `[lmt-post-modified-info]` & `[lmt-page-modified-info]`.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_post_modified( $atts = array() ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), is_array( $atts ) ? $atts : array() );
		$id   = absint( $atts['id'] );
		return $this->get_modified_info_html( $id > 0 ? $id : null, true );
	}

	/**
	 * Shortcode `[lmt-site-modified-info]` showing latest site-wide modified timestamp.
	 *
	 * @param array<string, mixed>|string $atts Attributes.
	 * @return string
	 */
	public function shortcode_site_modified( $atts = array() ): string {
		global $wpdb;
		$atts   = shortcode_atts( array( 'format' => '' ), is_array( $atts ) ? $atts : array() );
		$latest = $wpdb->get_var( "SELECT MAX(post_modified) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page')" );
		if ( ! $latest ) {
			return '';
		}
		$fmt = ! empty( $atts['format'] ) ? (string) $atts['format'] : (string) get_option( 'date_format', 'Y-m-d' );
		$ts  = strtotime( (string) $latest );
		return '<span class="wpst-site-last-modified">' . esc_html( $ts ? date_i18n( $fmt, $ts ) : (string) $latest ) . '</span>';
	}

	/**
	 * Freeze `post_modified` and `post_modified_gmt` if `_lmt_disableupdate` is enabled.
	 *
	 * @param array<string, mixed> $data    Sanitized post data.
	 * @param array<string, mixed> $postarr Raw post array.
	 * @return array<string, mixed>
	 */
	public function maybe_freeze_modified_date( array $data, array $postarr ): array {
		$post_id = absint( $postarr['ID'] ?? 0 );
		if ( $post_id <= 0 ) {
			return $data;
		}

		// Check POST submission first, fallback to existing meta.
		$freeze = false;
		if ( isset( $_POST['wpst_lmt_nonce'] ) && function_exists( 'wp_verify_nonce' ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpst_lmt_nonce'] ) ), 'wpst_lmt_meta' ) ) {
			$freeze = ! empty( $_POST['wpst_lmt_disableupdate'] );
			if ( ! empty( $_POST['wpst_lmt_custom_modified'] ) ) {
				$custom_ts = strtotime( sanitize_text_field( wp_unslash( $_POST['wpst_lmt_custom_modified'] ) ) );
				if ( $custom_ts ) {
					$data['post_modified']     = gmdate( 'Y-m-d H:i:s', $custom_ts );
					$data['post_modified_gmt'] = function_exists( 'get_gmt_from_date' ) ? get_gmt_from_date( $data['post_modified'] ) : $data['post_modified'];
					return $data;
				}
			}
		} else {
			$meta_val = get_post_meta( $post_id, '_lmt_disableupdate', true );
			$freeze   = ( 'yes' === $meta_val || '1' === (string) $meta_val );
		}

		if ( $freeze ) {
			$orig = get_post( $post_id );
			if ( $orig && ! empty( $orig->post_modified ) ) {
				$data['post_modified']     = $orig->post_modified;
				$data['post_modified_gmt'] = $orig->post_modified_gmt;
			}
		}

		return $data;
	}

	/**
	 * Register post editor meta box.
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		$settings   = $this->get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		foreach ( $post_types as $pt ) {
			add_meta_box(
				'wpst_last_modified_box',
				__( '最后修改时间控制 (WP Super Toolkit)', 'wp-super-toolkit' ),
				array( $this, 'render_meta_box' ),
				(string) $pt,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render post editor meta box HTML.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	public function render_meta_box( $post ): void {
		wp_nonce_field( 'wpst_lmt_meta', 'wpst_lmt_nonce' );
		$freeze = get_post_meta( (int) $post->ID, '_lmt_disableupdate', true );
		$hide   = get_post_meta( (int) $post->ID, '_lmt_disable', true );
		?>
		<p>
			<label>
				<input type="checkbox" name="wpst_lmt_disableupdate" value="yes" <?php checked( 'yes', $freeze ); ?> />
				<?php esc_html_e( '锁定最后修改时间（更新时不刷新）', 'wp-super-toolkit' ); ?>
			</label>
		</p>
		<p>
			<label>
				<input type="checkbox" name="wpst_lmt_disable" value="yes" <?php checked( 'yes', $hide ); ?> />
				<?php esc_html_e( '在此页面隐藏最后修改时间', 'wp-super-toolkit' ); ?>
			</label>
		</p>
		<p>
			<label for="wpst_lmt_custom_modified"><?php esc_html_e( '手动指定修改时间（可选）：', 'wp-super-toolkit' ); ?></label>
			<input type="text" id="wpst_lmt_custom_modified" name="wpst_lmt_custom_modified" class="widefat" placeholder="YYYY-MM-DD HH:MM:SS" value="" />
		</p>
		<?php
	}

	/**
	 * Save meta box fields (`_lmt_disableupdate` & `_lmt_disable`).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function save_meta_box( int $post_id, $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['wpst_lmt_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpst_lmt_nonce'] ) ), 'wpst_lmt_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		update_post_meta( $post_id, '_lmt_disableupdate', ! empty( $_POST['wpst_lmt_disableupdate'] ) ? 'yes' : 'no' );
		update_post_meta( $post_id, '_lmt_disable', ! empty( $_POST['wpst_lmt_disable'] ) ? 'yes' : 'no' );
	}

	/**
	 * Output JSON-LD `dateModified` schema in `<head>` (skipping if major SEO plugins handle it in auto mode).
	 *
	 * @param WP_Post|null $post Optional post for direct testing.
	 * @return string Emitted JSON-LD script block (also echoed when called via hook).
	 */
	public function output_schema_json_ld( $post = null ): string {
		$settings = $this->get_settings();
		if ( 'off' === $settings['schema_mode'] ) {
			return '';
		}

		if ( 'auto' === $settings['schema_mode'] ) {
			if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) ) {
				return '';
			}
			if ( function_exists( 'wpst' ) && ! empty( wpst()->modules['rank_math_frontend'] ) ) {
				return '';
			}
		}

		if ( null === $post ) {
			if ( function_exists( 'is_singular' ) && ! is_singular() ) {
				return '';
			}
			$post = get_post();
		}

		if ( ! $post || empty( $post->ID ) ) {
			return '';
		}

		$pub_ts = strtotime( (string) ( $post->post_date_gmt ?: $post->post_date ) );
		$mod_ts = strtotime( (string) ( $post->post_modified_gmt ?: $post->post_modified ) );

		$schema = array(
			'@context'      => 'https://schema.org',
			'@type'         => 'page' === $post->post_type ? 'WebPage' : 'Article',
			'headline'      => (string) $post->post_title,
			'datePublished' => $pub_ts ? gmdate( 'c', $pub_ts ) : '',
			'dateModified'  => $mod_ts ? gmdate( 'c', $mod_ts ) : '',
			'url'           => function_exists( 'get_permalink' ) ? (string) get_permalink( $post ) : '',
		);

		$html = "\n<script type=\"application/ld+json\" class=\"wpst-last-modified-schema\">" . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
		echo $html;
		return $html;
	}

	/**
	 * Add sortable "最后修改" admin column.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_admin_column( array $columns ): array {
		$columns['wpst_last_modified'] = __( '最后修改', 'wp-super-toolkit' );
		return $columns;
	}

	/**
	 * Render "最后修改" column value.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_admin_column( string $column, int $post_id ): void {
		if ( 'wpst_last_modified' !== $column ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$editor_id = (int) get_post_meta( $post_id, '_edit_last', true );
		$editor    = $editor_id > 0 && function_exists( 'get_the_author_meta' ) ? (string) get_the_author_meta( 'display_name', $editor_id ) : '';
		echo esc_html( (string) $post->post_modified );
		if ( '' !== $editor ) {
			echo '<br><small style="color:#646970;">' . esc_html( sprintf( __( '编辑者：%s', 'wp-super-toolkit' ), $editor ) ) . '</small>';
		}
	}

	/**
	 * Make "最后修改" column sortable by `modified`.
	 *
	 * @param array<string, string> $columns Sortable columns.
	 * @return array<string, string>
	 */
	public function register_sortable_column( array $columns ): array {
		$columns['wpst_last_modified'] = 'modified';
		return $columns;
	}

	/**
	 * Register recently modified posts dashboard widget.
	 *
	 * @return void
	 */
	public function register_dashboard_widget(): void {
		if ( function_exists( 'wp_add_dashboard_widget' ) ) {
			wp_add_dashboard_widget(
				'wpst_recent_modified_widget',
				__( '最近更新的内容 (WP Super Toolkit)', 'wp-super-toolkit' ),
				array( $this, 'render_dashboard_widget' )
			);
		}
	}

	/**
	 * Render recently modified dashboard widget.
	 *
	 * @return void
	 */
	public function render_dashboard_widget(): void {
		$posts = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => 8,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		if ( empty( $posts ) ) {
			echo '<p>' . esc_html__( '暂无已发布内容。', 'wp-super-toolkit' ) . '</p>';
			return;
		}
		echo '<ul style="margin:0;">';
		foreach ( $posts as $p ) {
			$edit = function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( (int) $p->ID ) : '#';
			echo '<li style="display:flex;justify-content:space-between;padding:4px 0;border-bottom:1px solid #f0f0f1;">';
			echo '<a href="' . esc_url( $edit ) . '">' . esc_html( (string) $p->post_title ) . '</a>';
			echo '<span style="color:#646970;font-size:12px;">' . esc_html( (string) $p->post_modified ) . '</span>';
			echo '</li>';
		}
		echo '</ul>';
	}
}
