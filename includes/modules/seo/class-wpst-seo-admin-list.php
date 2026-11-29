<?php
/**
 * Posts list: an "SEO" column (final title, description, noindex) and Quick Edit fields
 * for rank_math_title / rank_math_description / noindex.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_SEO_Admin_List {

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
	 * Register hooks (admin only).
	 *
	 * @return void
	 */
	public function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_init', array( $this, 'register_columns' ) );
		add_action( 'quick_edit_custom_box', array( $this, 'render_quick_edit' ), 10, 2 );
		add_action( 'save_post', array( $this, 'save_quick_edit' ), 20, 1 );
		add_action( 'admin_footer-edit.php', array( $this, 'print_script' ) );
	}

	/**
	 * Column hooks for each public post type.
	 *
	 * @return void
	 */
	public function register_columns(): void {
		foreach ( array_keys( WPST_SEO::public_post_types() ) as $pt ) {
			add_filter( 'manage_' . $pt . '_posts_columns', array( $this, 'add_column' ) );
			add_action( 'manage_' . $pt . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		}
	}

	/**
	 * Add the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ): array {
		$columns             = (array) $columns;
		$columns['wpst_seo'] = 'SEO';
		return $columns;
	}

	/**
	 * Column cell.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_column( $column, $post_id ): void {
		if ( 'wpst_seo' !== $column ) {
			return;
		}
		echo $this->column_html( (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in column_html().
	}

	/**
	 * Column HTML.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function column_html( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! is_object( $post ) ) {
			return '';
		}
		$d       = $this->seo->resolve_post( $post );
		$raw_t   = (string) get_post_meta( $post_id, 'rank_math_title', true );
		$raw_d   = (string) get_post_meta( $post_id, 'rank_math_description', true );
		$robots  = WPST_SEO::normalize_robots( get_post_meta( $post_id, 'rank_math_robots', true ) );
		$noindex = in_array( 'noindex', (array) $d['robots'], true );

		$html  = '<div class="wpst-seo-col">';
		$html .= '<strong>' . esc_html( mb_strimwidth( (string) $d['title'], 0, 70, '…' ) ) . '</strong>';
		if ( '' !== (string) $d['description'] ) {
			$html .= '<br><span style="color:#646970">' . esc_html( mb_strimwidth( (string) $d['description'], 0, 120, '…' ) ) . '</span>';
		}
		if ( $noindex ) {
			$html .= '<br><span style="color:#b32d2e;font-weight:600">noindex</span>';
		}
		$html .= '<div class="hidden wpst-seo-raw" data-title="' . esc_attr( $raw_t ) . '" data-desc="' . esc_attr( $raw_d ) . '" data-noindex="' . ( in_array( 'noindex', $robots, true ) ? '1' : '0' ) . '"></div>';
		$html .= '</div>';
		return $html;
	}

	/**
	 * Quick Edit fields.
	 *
	 * @param string $column    Column.
	 * @param string $post_type Post type.
	 * @return void
	 */
	public function render_quick_edit( $column, $post_type = '' ): void {
		if ( 'wpst_seo' !== $column ) {
			return;
		}
		wp_nonce_field( 'wpst_seo_qe', 'wpst_seo_qe_nonce' );
		?>
		<fieldset class="inline-edit-col-left wpst-seo-qe" style="clear:both">
			<div class="inline-edit-col">
				<span class="title" style="width:auto">SEO</span>
				<label><span class="title">SEO 标题</span><span class="input-text-wrap"><input type="text" name="wpst_seo_qe[title]" class="wpst-seo-qe-title" value="" placeholder="留空使用模板" /></span></label>
				<label><span class="title">SEO 描述</span><span class="input-text-wrap"><textarea name="wpst_seo_qe[desc]" class="wpst-seo-qe-desc" rows="2" placeholder="留空使用模板"></textarea></span></label>
				<label class="alignleft"><input type="checkbox" name="wpst_seo_qe[noindex]" value="1" class="wpst-seo-qe-noindex" /> <span class="checkbox-title">noindex</span></label>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Save Quick Edit values.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function save_quick_edit( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( $_POST['wpst_seo_qe_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['wpst_seo_qe_nonce'] ) ), 'wpst_seo_qe' ) ) {
			return;
		}
		if ( isset( $_POST['wpst_seo_nonce'] ) || ! current_user_can( 'edit_post', $post_id ) || ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) ) {
			return; // The full editor box handles its own save.
		}
		$qe = isset( $_POST['wpst_seo_qe'] ) && is_array( $_POST['wpst_seo_qe'] ) ? wp_unslash( $_POST['wpst_seo_qe'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		self::apply( $post_id, $qe );
	}

	/**
	 * Write Quick Edit values (shared with tests).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $qe      title, desc, noindex.
	 * @return void
	 */
	public static function apply( int $post_id, array $qe ): void {
		WPST_SEO_Meta::write( 'post', $post_id, 'rank_math_title', sanitize_text_field( (string) ( $qe['title'] ?? '' ) ) );
		WPST_SEO_Meta::write( 'post', $post_id, 'rank_math_description', sanitize_text_field( (string) ( $qe['desc'] ?? '' ) ) );
		$robots = WPST_SEO::normalize_robots( get_post_meta( $post_id, 'rank_math_robots', true ) );
		if ( ! empty( $qe['noindex'] ) ) {
			$robots = array_values( array_diff( $robots, array( 'noindex', 'index' ) ) );
			array_unshift( $robots, 'noindex' );
		} else {
			// Keep an explicit "index" (it overrides a noindex template); drop only noindex.
			$robots = array_values( array_diff( $robots, array( 'noindex' ) ) );
		}
		WPST_SEO_Meta::write( 'post', $post_id, 'rank_math_robots', $robots );
	}

	/**
	 * Fill Quick Edit from the hidden column data.
	 *
	 * @return void
	 */
	public function print_script(): void {
		?>
		<script>
		(function ($) {
			if (typeof inlineEditPost === 'undefined') return;
			var orig = inlineEditPost.edit;
			inlineEditPost.edit = function (id) {
				orig.apply(this, arguments);
				var postId = typeof id === 'object' ? parseInt(this.getId(id), 10) : parseInt(id, 10);
				if (!postId) return;
				var raw = $('#post-' + postId).find('.wpst-seo-raw');
				var row = $('#edit-' + postId);
				row.find('.wpst-seo-qe-title').val(raw.attr('data-title') || '');
				row.find('.wpst-seo-qe-desc').val(raw.attr('data-desc') || '');
				row.find('.wpst-seo-qe-noindex').prop('checked', raw.attr('data-noindex') === '1');
			};
		})(jQuery);
		</script>
		<?php
	}
}
