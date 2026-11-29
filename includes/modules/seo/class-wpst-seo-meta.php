<?php
/**
 * SEO fields in the post editor and term edit screens, and REST registration
 * of the shared `rank_math_*` meta keys.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Meta {

	/**
	 * SEO engine.
	 *
	 * @var WPST_SEO
	 */
	private WPST_SEO $seo;

	/**
	 * Constructor.
	 *
	 * @param WPST_SEO $seo Engine.
	 */
	public function __construct( WPST_SEO $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_meta' ), 20 );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_post' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'register_term_hooks' ) );
		add_filter( 'user_contactmethods', array( $this, 'user_contact_methods' ) );
	}

	/**
	 * Sanitize a single meta value by key.
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	public static function sanitize_value( string $key, $value ) {
		if ( 'rank_math_robots' === $key ) {
			return WPST_SEO::normalize_robots( $value );
		}
		if ( in_array( $key, array( 'rank_math_canonical_url', 'rank_math_facebook_image', 'rank_math_twitter_image' ), true ) ) {
			return esc_url_raw( trim( (string) $value ) );
		}
		if ( 'rank_math_twitter_card_type' === $key ) {
			return in_array( $value, array( 'summary', 'summary_large_image' ), true ) ? $value : '';
		}
		if ( 'rank_math_twitter_use_facebook' === $key ) {
			return in_array( $value, array( 'on', 'off' ), true ) ? $value : 'on';
		}
		if ( 0 === strpos( $key, 'rank_math_primary_' ) ) {
			return absint( $value );
		}
		return sanitize_text_field( (string) $value );
	}

	/**
	 * Expose the shared meta keys on /wp/v2/{type} and /wp/v2/{taxonomy}.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		if ( ! function_exists( 'register_post_meta' ) ) {
			return;
		}
		foreach ( WPST_SEO::META_KEYS as $key ) {
			$is_array = 'rank_math_robots' === $key;
			$args     = array(
				'type'              => $is_array ? 'array' : 'string',
				'single'            => true,
				'show_in_rest'      => $is_array ? array( 'schema' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) ) : true,
				'sanitize_callback' => static fn( $v ) => self::sanitize_value( $key, $v ),
			);
			foreach ( array_keys( WPST_SEO::public_post_types() ) as $pt ) {
				register_post_meta(
					$pt,
					$key,
					$args + array(
						'auth_callback' => static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_post', (int) $object_id ),
					)
				);
			}
			if ( function_exists( 'register_term_meta' ) && ! in_array( $key, array( 'rank_math_twitter_card_type', 'rank_math_twitter_use_facebook' ), true ) ) {
				foreach ( array_keys( WPST_SEO::public_taxonomies() ) as $tax ) {
					register_term_meta(
						$tax,
						$key,
						$args + array(
							'auth_callback' => static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_term', (int) $object_id ),
						)
					);
				}
			}
		}
		foreach ( array( 'post' => 'category', 'product' => 'product_cat' ) as $pt => $tax ) {
			register_post_meta(
				$pt,
				'rank_math_primary_' . $tax,
				array(
					'type'              => 'integer',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'absint',
					'auth_callback'     => static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_post', (int) $object_id ),
				)
			);
		}
	}

	// ---------------------------------------------------------------------
	// Post editor
	// ---------------------------------------------------------------------

	/**
	 * Add the SEO box to every public post type.
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		foreach ( array_keys( WPST_SEO::public_post_types() ) as $pt ) {
			add_meta_box( 'wpst-seo', 'SEO', array( $this, 'render_meta_box' ), $pt, 'normal', 'high' );
		}
	}

	/**
	 * Render the SEO box.
	 *
	 * @param WP_Post $post Post.
	 * @return void
	 */
	public function render_meta_box( $post ): void {
		$s       = $this->seo->get_settings();
		$m       = static fn( string $k ): string => is_scalar( $v = get_post_meta( (int) $post->ID, $k, true ) ) ? (string) $v : '';
		$robots  = WPST_SEO::normalize_robots( get_post_meta( (int) $post->ID, 'rank_math_robots', true ) );
		$tpl_t   = (string) ( $s[ 'title_pt_' . $post->post_type ] ?? '%title% %sep% %sitename%' );
		$tpl_d   = (string) ( $s[ 'desc_pt_' . $post->post_type ] ?? '%excerpt%' );
		$preview = 'publish' === $post->post_status || 'future' === $post->post_status ? $this->seo->resolve_post( $post ) : null;
		$tax     = WPST_SEO::primary_taxonomy( (string) $post->post_type );
		$terms   = '' !== $tax && function_exists( 'get_the_terms' ) ? get_the_terms( $post, $tax ) : array();
		$primary = '' !== $tax ? (int) $m( 'rank_math_primary_' . $tax ) : 0;
		$tw_same = 'off' !== $m( 'rank_math_twitter_use_facebook' );
		$url     = (string) get_permalink( $post );

		wp_nonce_field( 'wpst_seo_save', 'wpst_seo_nonce' );
		?>
		<style>
			.wpst-seo-box{display:grid;gap:14px}.wpst-seo-box label{font-weight:600;display:flex;justify-content:space-between;gap:8px}
			.wpst-seo-box input[type=text],.wpst-seo-box input[type=url],.wpst-seo-box textarea,.wpst-seo-box select{width:100%}
			.wpst-seo-count{font-weight:400;color:#646970;font-variant-numeric:tabular-nums}.wpst-seo-count.is-over{color:#b32d2e}
			.wpst-seo-serp{border:1px solid #dcdcde;border-radius:8px;padding:12px 14px;font-family:Arial,sans-serif;max-width:640px}
			.wpst-seo-serp .u{color:#202124;font-size:12px;overflow-wrap:anywhere}.wpst-seo-serp .t{color:#1a0dab;font-size:19px;line-height:1.3;margin:3px 0}.wpst-seo-serp .d{color:#4d5156;font-size:13.5px}
			.wpst-seo-tabs{display:flex;gap:4px;border-bottom:1px solid #dcdcde}.wpst-seo-tabs button{background:none;border:0;border-bottom:2px solid transparent;padding:6px 10px;cursor:pointer;margin-bottom:-1px}
			.wpst-seo-tabs button.is-on{border-color:#2271b1;color:#2271b1;font-weight:600}.wpst-seo-pane[hidden]{display:none}.wpst-seo-hint{color:#646970;font-size:12px;margin:2px 0 0}
		</style>
		<div class="wpst-seo-box">
			<div class="wpst-seo-tabs" role="tablist">
				<button type="button" class="is-on" data-pane="general">常规</button>
				<button type="button" data-pane="advanced">高级</button>
				<button type="button" data-pane="social">社交分享</button>
			</div>

			<div class="wpst-seo-pane" data-pane="general">
				<div class="wpst-seo-serp" aria-label="搜索结果预览">
					<div class="u"><?php echo esc_html( $url ); ?></div>
					<div class="t" id="wpst-seo-pv-title"><?php echo esc_html( $preview['title'] ?? (string) $post->post_title ); ?></div>
					<div class="d" id="wpst-seo-pv-desc"><?php echo esc_html( $preview['description'] ?? '' ); ?></div>
				</div>
				<p>
					<label for="wpst-seo-title">SEO 标题 <span class="wpst-seo-count" data-for="wpst-seo-title" data-max="60"></span></label>
					<input type="text" id="wpst-seo-title" name="wpst_seo[rank_math_title]" value="<?php echo esc_attr( $m( 'rank_math_title' ) ); ?>" placeholder="<?php echo esc_attr( '留空使用模板：' . $tpl_t ); ?>" />
					<span class="wpst-seo-hint">可用变量：%title% %sitename% %sep% %category% %excerpt% %currentyear%</span>
				</p>
				<p>
					<label for="wpst-seo-desc">SEO 描述 <span class="wpst-seo-count" data-for="wpst-seo-desc" data-max="160"></span></label>
					<textarea id="wpst-seo-desc" name="wpst_seo[rank_math_description]" rows="3" placeholder="<?php echo esc_attr( '留空使用模板：' . $tpl_d ); ?>"><?php echo esc_textarea( $m( 'rank_math_description' ) ); ?></textarea>
				</p>
				<?php if ( '' !== $tax && is_array( $terms ) && count( $terms ) > 1 ) : ?>
				<p>
					<label for="wpst-seo-primary">主分类</label>
					<select id="wpst-seo-primary" name="wpst_seo[rank_math_primary_<?php echo esc_attr( $tax ); ?>]">
						<option value="0">自动（WordPress 默认）</option>
						<?php foreach ( $terms as $t ) : ?>
							<option value="<?php echo esc_attr( (string) $t->term_id ); ?>" <?php selected( $primary, (int) $t->term_id ); ?>><?php echo esc_html( $t->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="wpst-seo-hint">用于网址里的 %category%、面包屑和标题里的 %category%。修改分类后请先保存一次再选择。</span>
				</p>
				<?php endif; ?>
			</div>

			<div class="wpst-seo-pane" data-pane="advanced" hidden>
				<p>
					<label>Robots</label>
					<label style="font-weight:400;justify-content:flex-start"><input type="checkbox" name="wpst_seo_robots[]" value="noindex" <?php checked( in_array( 'noindex', $robots, true ) ); ?> /> noindex（不让搜索引擎收录，也不进 sitemap）</label>
					<label style="font-weight:400;justify-content:flex-start"><input type="checkbox" name="wpst_seo_robots[]" value="nofollow" <?php checked( in_array( 'nofollow', $robots, true ) ); ?> /> nofollow</label>
					<label style="font-weight:400;justify-content:flex-start"><input type="checkbox" name="wpst_seo_robots[]" value="noarchive" <?php checked( in_array( 'noarchive', $robots, true ) ); ?> /> noarchive</label>
					<label style="font-weight:400;justify-content:flex-start"><input type="checkbox" name="wpst_seo_robots[]" value="noimageindex" <?php checked( in_array( 'noimageindex', $robots, true ) ); ?> /> noimageindex</label>
				</p>
				<p>
					<label for="wpst-seo-canon">Canonical URL</label>
					<input type="url" id="wpst-seo-canon" name="wpst_seo[rank_math_canonical_url]" value="<?php echo esc_attr( $m( 'rank_math_canonical_url' ) ); ?>" placeholder="<?php echo esc_attr( $url ); ?>" />
					<span class="wpst-seo-hint">留空自动使用本文地址。只有转载或重复内容才需要填写。</span>
				</p>
			</div>

			<div class="wpst-seo-pane" data-pane="social" hidden>
				<p>
					<label for="wpst-seo-fbt">分享标题</label>
					<input type="text" id="wpst-seo-fbt" name="wpst_seo[rank_math_facebook_title]" value="<?php echo esc_attr( $m( 'rank_math_facebook_title' ) ); ?>" placeholder="留空使用 SEO 标题" />
				</p>
				<p>
					<label for="wpst-seo-fbd">分享描述</label>
					<textarea id="wpst-seo-fbd" name="wpst_seo[rank_math_facebook_description]" rows="2" placeholder="留空使用 SEO 描述"><?php echo esc_textarea( $m( 'rank_math_facebook_description' ) ); ?></textarea>
				</p>
				<p>
					<label for="wpst-seo-fbi">分享图片网址</label>
					<input type="url" id="wpst-seo-fbi" name="wpst_seo[rank_math_facebook_image]" value="<?php echo esc_attr( $m( 'rank_math_facebook_image' ) ); ?>" placeholder="留空使用特色图，没有特色图时用默认分享图" />
				</p>
				<p>
					<label for="wpst-seo-twc">Twitter 卡片类型</label>
					<select id="wpst-seo-twc" name="wpst_seo[rank_math_twitter_card_type]">
						<option value="">默认（<?php echo esc_html( (string) $s['twitter_card_type'] ); ?>）</option>
						<option value="summary_large_image" <?php selected( $m( 'rank_math_twitter_card_type' ), 'summary_large_image' ); ?>>大图 summary_large_image</option>
						<option value="summary" <?php selected( $m( 'rank_math_twitter_card_type' ), 'summary' ); ?>>小图 summary</option>
					</select>
				</p>
				<p>
					<label style="font-weight:400;justify-content:flex-start"><input type="checkbox" name="wpst_seo_tw_same" value="1" <?php checked( $tw_same ); ?> /> Twitter 使用和上面相同的标题、描述、图片</label>
				</p>
				<div data-wpst-tw <?php echo $tw_same ? 'hidden' : ''; ?>>
					<p><label for="wpst-seo-twt">Twitter 标题</label><input type="text" id="wpst-seo-twt" name="wpst_seo[rank_math_twitter_title]" value="<?php echo esc_attr( $m( 'rank_math_twitter_title' ) ); ?>" /></p>
					<p><label for="wpst-seo-twd">Twitter 描述</label><textarea id="wpst-seo-twd" name="wpst_seo[rank_math_twitter_description]" rows="2"><?php echo esc_textarea( $m( 'rank_math_twitter_description' ) ); ?></textarea></p>
					<p><label for="wpst-seo-twi">Twitter 图片网址</label><input type="url" id="wpst-seo-twi" name="wpst_seo[rank_math_twitter_image]" value="<?php echo esc_attr( $m( 'rank_math_twitter_image' ) ); ?>" /></p>
				</div>
			</div>
		</div>
		<script>
		(function () {
			var box = document.getElementById('wpst-seo');
			if (!box) return;
			box.querySelectorAll('.wpst-seo-tabs button').forEach(function (b) {
				b.addEventListener('click', function () {
					box.querySelectorAll('.wpst-seo-tabs button').forEach(function (x) { x.classList.toggle('is-on', x === b); });
					box.querySelectorAll('.wpst-seo-pane').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== b.getAttribute('data-pane'); });
				});
			});
			var pvT = document.getElementById('wpst-seo-pv-title'), pvD = document.getElementById('wpst-seo-pv-desc');
			var baseT = pvT.textContent, baseD = pvD.textContent;
			function upd() {
				box.querySelectorAll('.wpst-seo-count').forEach(function (c) {
					var f = document.getElementById(c.getAttribute('data-for')), n = f.value.length, max = +c.getAttribute('data-max');
					c.textContent = n ? n + ' / ' + max : '';
					c.classList.toggle('is-over', n > max);
				});
				var t = document.getElementById('wpst-seo-title').value, d = document.getElementById('wpst-seo-desc').value;
				pvT.textContent = t && t.indexOf('%') < 0 ? t : baseT;
				pvD.textContent = d && d.indexOf('%') < 0 ? d : baseD;
			}
			box.addEventListener('input', upd);
			var same = box.querySelector('[name="wpst_seo_tw_same"]'), tw = box.querySelector('[data-wpst-tw]');
			same.addEventListener('change', function () { tw.hidden = same.checked; });
			upd();
		})();
		</script>
		<?php
	}

	/**
	 * Save the SEO box.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 * @return void
	 */
	public function save_post( int $post_id, $post ): void {
		if ( ! isset( $_POST['wpst_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['wpst_seo_nonce'] ) ), 'wpst_seo_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$fields = isset( $_POST['wpst_seo'] ) && is_array( $_POST['wpst_seo'] ) ? wp_unslash( $_POST['wpst_seo'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per key below.
		$allowed = array_merge( WPST_SEO::META_KEYS, array( 'rank_math_primary_category', 'rank_math_primary_product_cat' ) );
		foreach ( $fields as $key => $value ) {
			$key = (string) $key;
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}
			self::write( 'post', $post_id, $key, self::sanitize_value( $key, $value ) );
		}
		$robots = isset( $_POST['wpst_seo_robots'] ) ? (array) wp_unslash( $_POST['wpst_seo_robots'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$robots = WPST_SEO::normalize_robots( $robots );
		// Keep an explicit "index" only when Rank Math had stored one; empty means "use defaults".
		self::write( 'post', $post_id, 'rank_math_robots', $robots );
		self::write( 'post', $post_id, 'rank_math_twitter_use_facebook', empty( $_POST['wpst_seo_tw_same'] ) ? 'off' : 'on' );
	}

	/**
	 * Update or delete (when empty) a post/term meta value.
	 *
	 * @param string $type  post|term.
	 * @param int    $id    Object ID.
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	public static function write( string $type, int $id, string $key, $value ): void {
		$empty = ( is_array( $value ) && empty( $value ) ) || '' === $value || 0 === $value || null === $value;
		if ( 'term' === $type ) {
			$empty ? delete_term_meta( $id, $key ) : update_term_meta( $id, $key, $value );
			return;
		}
		$empty ? delete_post_meta( $id, $key ) : update_post_meta( $id, $key, $value );
	}

	// ---------------------------------------------------------------------
	// Terms
	// ---------------------------------------------------------------------

	/**
	 * Hook term edit screens for every public taxonomy.
	 *
	 * @return void
	 */
	public function register_term_hooks(): void {
		foreach ( array_keys( WPST_SEO::public_taxonomies() ) as $tax ) {
			add_action( $tax . '_edit_form_fields', array( $this, 'render_term_fields' ), 20 );
			add_action( 'edited_' . $tax, array( $this, 'save_term' ) );
		}
	}

	/**
	 * Render SEO rows on the term edit screen.
	 *
	 * @param WP_Term $term Term.
	 * @return void
	 */
	public function render_term_fields( $term ): void {
		$s      = $this->seo->get_settings();
		$m      = static fn( string $k ): string => is_scalar( $v = get_term_meta( (int) $term->term_id, $k, true ) ) ? (string) $v : '';
		$robots = WPST_SEO::normalize_robots( get_term_meta( (int) $term->term_id, 'rank_math_robots', true ) );
		wp_nonce_field( 'wpst_seo_term', 'wpst_seo_term_nonce' );
		?>
		<tr class="form-field"><th colspan="2"><h2 style="margin:0">SEO</h2></th></tr>
		<tr class="form-field">
			<th scope="row"><label for="wpst-seo-ttitle">SEO 标题</label></th>
			<td><input type="text" id="wpst-seo-ttitle" name="wpst_seo[rank_math_title]" value="<?php echo esc_attr( $m( 'rank_math_title' ) ); ?>" placeholder="<?php echo esc_attr( '留空使用模板：' . (string) ( $s[ 'title_tax_' . $term->taxonomy ] ?? '' ) ); ?>" /></td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="wpst-seo-tdesc">SEO 描述</label></th>
			<td><textarea id="wpst-seo-tdesc" name="wpst_seo[rank_math_description]" rows="3" placeholder="留空使用分类描述"><?php echo esc_textarea( $m( 'rank_math_description' ) ); ?></textarea></td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="wpst-seo-tcanon">Canonical URL</label></th>
			<td><input type="url" id="wpst-seo-tcanon" name="wpst_seo[rank_math_canonical_url]" value="<?php echo esc_attr( $m( 'rank_math_canonical_url' ) ); ?>" /></td>
		</tr>
		<tr class="form-field">
			<th scope="row">Robots</th>
			<td>
				<label><input type="checkbox" name="wpst_seo_robots[]" value="noindex" <?php checked( in_array( 'noindex', $robots, true ) ); ?> /> noindex（同时移出 sitemap）</label><br />
				<label><input type="checkbox" name="wpst_seo_robots[]" value="nofollow" <?php checked( in_array( 'nofollow', $robots, true ) ); ?> /> nofollow</label>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save term SEO rows.
	 *
	 * @param int $term_id Term ID.
	 * @return void
	 */
	public function save_term( int $term_id ): void {
		if ( ! isset( $_POST['wpst_seo_term_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['wpst_seo_term_nonce'] ) ), 'wpst_seo_term' ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		$fields = isset( $_POST['wpst_seo'] ) && is_array( $_POST['wpst_seo'] ) ? wp_unslash( $_POST['wpst_seo'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_canonical_url' ) as $key ) {
			if ( array_key_exists( $key, $fields ) ) {
				self::write( 'term', $term_id, $key, self::sanitize_value( $key, $fields[ $key ] ) );
			}
		}
		$robots = isset( $_POST['wpst_seo_robots'] ) ? (array) wp_unslash( $_POST['wpst_seo_robots'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		self::write( 'term', $term_id, 'rank_math_robots', WPST_SEO::normalize_robots( $robots ) );
	}

	// ---------------------------------------------------------------------
	// User profile (Facebook authorship, stored where Rank Math stores it)
	// ---------------------------------------------------------------------

	/**
	 * Add Facebook / Twitter to the profile contact fields (user meta `facebook`, `twitter`).
	 *
	 * @param array $methods Contact methods.
	 * @return array
	 */
	public function user_contact_methods( $methods ): array {
		$methods             = is_array( $methods ) ? $methods : array();
		$methods['facebook'] = $methods['facebook'] ?? 'Facebook 个人主页';
		$methods['twitter']  = $methods['twitter'] ?? 'Twitter 账号';
		return $methods;
	}
}
