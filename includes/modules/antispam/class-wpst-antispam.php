<?php
/**
 * Self-hosted anti-spam for comments, login/registration and common form plugins.
 *
 * Works entirely on the local server (no cloud API, no key). Only checks that can
 * never block a real visitor are on by default; everything else is opt-in.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Antispam {

	public const OPTION       = 'wpst_antispam_settings';

	/**
	 * Keys of removed rules (1.3.3: "must contain Chinese" and "block Cyrillic").
	 *
	 * @var string[]
	 */
	public const LEGACY_KEYS = array( 'require_cjk', 'block_cyrillic' );
	public const STATS_OPTION = 'wpst_antispam_stats';

	/** Honeypot field name: looks like a normal field to bots, hidden from people. */
	public const HP_FIELD = 'wpst_hp_website';

	/** Signed render-time field. */
	public const TIME_FIELD = 'wpst_hp_ts';

	/** Field filled in by JavaScript. */
	public const JS_FIELD = 'wpst_js_token';

	/**
	 * Verdict for the comment currently being processed: '', 'spam', 'hold' or 'reject'.
	 *
	 * @var string
	 */
	private string $verdict = '';

	/**
	 * Reason for the current verdict (stored in comment meta for review).
	 *
	 * @var string
	 */
	private string $reason = '';

	/**
	 * Default settings. Anything that could possibly block a real person ships off.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'honeypot'          => true,
			'disable_pingbacks' => true,
			'spam_action'       => 'spam', // spam = move to Spam queue, discard = reject outright.
			'min_time'          => false,
			'min_time_seconds'  => 3,
			'js_token'          => false,
			'max_links'         => false,
			'max_links_count'   => 3,
			'blocklist'         => false,
			'blocklist_terms'   => '',
			'block_chinese'     => false,
			'rate_limit'        => false,
			'rate_limit_seconds' => 60,
			'protect_login'     => false,
			'protect_forms'     => false,
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		// Drop settings of removed rules so they never come back to life.
		$legacy = array_intersect_key( $saved, array_flip( self::LEGACY_KEYS ) );
		if ( $legacy ) {
			$saved = array_diff_key( $saved, $legacy );
			update_option( self::OPTION, $saved );
		}

		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$s = $this->get_settings();

		// Comment form fields + checks.
		add_action( 'comment_form', array( $this, 'render_comment_fields' ) );
		add_filter( 'preprocess_comment', array( $this, 'check_comment' ), 1 );
		add_filter( 'pre_comment_approved', array( $this, 'filter_approved' ), 99, 2 );
		add_action( 'comment_post', array( $this, 'after_comment_post' ), 10, 3 );

		if ( ! empty( $s['js_token'] ) ) {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_js_token_script' ) );
		}

		if ( ! empty( $s['disable_pingbacks'] ) ) {
			add_filter( 'pings_open', '__return_false', 99 );
			add_filter( 'xmlrpc_methods', array( $this, 'remove_pingback_methods' ) );
			add_filter( 'wp_headers', array( $this, 'remove_pingback_header' ) );
		}

		if ( ! empty( $s['protect_login'] ) ) {
			add_action( 'login_form', array( $this, 'render_honeypot_only' ) );
			add_action( 'register_form', array( $this, 'render_honeypot_only' ) );
			add_filter( 'authenticate', array( $this, 'check_login' ), 30, 1 );
			add_filter( 'registration_errors', array( $this, 'check_registration' ), 10, 1 );
		}

		if ( ! empty( $s['protect_forms'] ) ) {
			// Contact Form 7.
			add_filter( 'wpcf7_form_elements', array( $this, 'cf7_add_honeypot' ) );
			add_filter( 'wpcf7_spam', array( $this, 'cf7_is_spam' ), 10, 1 );
			// WPForms.
			add_action( 'wpforms_display_submit_before', array( $this, 'render_honeypot_only' ) );
			add_action( 'wpforms_process_before', array( $this, 'wpforms_check' ), 10, 2 );
		}
	}

	// ---------------------------------------------------------------------
	// Rendering
	// ---------------------------------------------------------------------

	/**
	 * Hidden honeypot markup. Off-screen (not display:none, which some bots detect),
	 * skipped by keyboard and screen readers, and with autofill disabled.
	 *
	 * @return string
	 */
	public function honeypot_html(): string {
		return '<p class="wpst-hp" aria-hidden="true" style="position:absolute!important;left:-9999px!important;top:auto;width:1px;height:1px;overflow:hidden;">'
			. '<label for="' . esc_attr( self::HP_FIELD ) . '">' . esc_html__( '请勿填写此项', 'wp-super-toolkit' ) . '</label>'
			. '<input type="text" id="' . esc_attr( self::HP_FIELD ) . '" name="' . esc_attr( self::HP_FIELD ) . '" value="" tabindex="-1" autocomplete="off" />'
			. '</p>';
	}

	/**
	 * Echo honeypot only (login, register, WPForms).
	 *
	 * @return void
	 */
	public function render_honeypot_only(): void {
		printf(
			'<p class="wpst-hp" aria-hidden="true" style="position:absolute!important;left:-9999px!important;top:auto;width:1px;height:1px;overflow:hidden;"><label for="%1$s">%2$s</label><input type="text" id="%1$s" name="%1$s" value="" tabindex="-1" autocomplete="off" /></p>',
			esc_attr( self::HP_FIELD ),
			esc_html__( '请勿填写此项', 'wp-super-toolkit' )
		);
	}

	/**
	 * Echo honeypot + signed timestamp into the comment form.
	 *
	 * @return void
	 */
	public function render_comment_fields(): void {
		$s = $this->get_settings();
		if ( ! empty( $s['honeypot'] ) ) {
			$this->render_honeypot_only();
		}
		if ( ! empty( $s['min_time'] ) ) {
			$ts = (string) time();
			echo '<input type="hidden" name="' . esc_attr( self::TIME_FIELD ) . '" value="' . esc_attr( $ts . '.' . $this->sign( $ts ) ) . '" />';
		}
	}

	/**
	 * Enqueue the script that adds the JS token to every comment form on submit.
	 * The token is static per site so it survives page caching.
	 *
	 * @return void
	 */
	public function enqueue_js_token_script(): void {
		if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return;
		}
		wp_enqueue_script( 'wpst-antispam', WPST_PLUGIN_URL . 'includes/modules/antispam/assets/wpst-antispam.js', array(), WPST_VERSION, true );
		wp_add_inline_script(
			'wpst-antispam',
			'window.wpstAntispam=' . wp_json_encode(
				array(
					't' => $this->js_token(),
					'n' => self::JS_FIELD,
				)
			) . ';',
			'before'
		);
	}

	// ---------------------------------------------------------------------
	// Comment checks
	// ---------------------------------------------------------------------

	/**
	 * Inspect an incoming comment and record a verdict.
	 *
	 * @param array<string, mixed> $commentdata Comment data.
	 * @return array<string, mixed>
	 */
	public function check_comment( $commentdata ) {
		$this->verdict = '';
		$this->reason  = '';

		if ( ! is_array( $commentdata ) ) {
			return $commentdata;
		}

		// Only our own hidden fields are read; comment forms carry no nonce (core does not add one).
		$fields = array();
		foreach ( array( self::HP_FIELD, self::TIME_FIELD, self::JS_FIELD ) as $field ) {
			if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$fields[ $field ] = sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}
		$result = $this->evaluate( $commentdata, $fields, $this->get_client_ip() );

		if ( '' === $result['verdict'] ) {
			return $commentdata;
		}

		$this->verdict = $result['verdict'];
		$this->reason  = $result['reason'];

		if ( 'hold' !== $this->verdict ) {
			$this->record_block();
		}

		if ( 'rate' === $this->verdict ) {
			$this->verdict = '';
			wp_die(
				esc_html__( '评论提交过于频繁，请稍后再试。', 'wp-super-toolkit' ),
				esc_html__( '请稍后再试', 'wp-super-toolkit' ),
				array( 'response' => 429, 'back_link' => true )
			);
		}

		if ( 'reject' === $this->verdict ) {
			$this->verdict = '';
			wp_die(
				esc_html__( '您的评论被反垃圾规则拦截。如果您是真人访客，请返回后重试。', 'wp-super-toolkit' ),
				esc_html__( '评论未提交', 'wp-super-toolkit' ),
				array( 'response' => 403, 'back_link' => true )
			);
		}

		return $commentdata;
	}

	/**
	 * Pure decision logic (no side effects) so it can be unit-tested.
	 *
	 * @param array<string, mixed> $commentdata Comment data.
	 * @param array<string, mixed> $post        Raw POST data.
	 * @param string               $ip          Client IP.
	 * @return array{verdict: string, reason: string}
	 */
	public function evaluate( array $commentdata, array $post, string $ip ): array {
		$s    = $this->get_settings();
		$none = array( 'verdict' => '', 'reason' => '' );

		// Never second-guess logged-in users (admins replying from the dashboard, members).
		if ( ! empty( $commentdata['user_id'] ) || ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) ) {
			return $none;
		}

		$type = (string) ( $commentdata['comment_type'] ?? '' );
		if ( in_array( $type, array( 'pingback', 'trackback' ), true ) ) {
			return ! empty( $s['disable_pingbacks'] ) ? array( 'verdict' => 'reject', 'reason' => 'pingback' ) : $none;
		}

		$bad = 'discard' === ( $s['spam_action'] ?? 'spam' ) ? 'reject' : 'spam';

		// 1. Honeypot: only bots fill an invisible field. Missing field = no verdict.
		if ( ! empty( $s['honeypot'] ) && isset( $post[ self::HP_FIELD ] ) && '' !== trim( (string) $post[ self::HP_FIELD ] ) ) {
			return array( 'verdict' => $bad, 'reason' => 'honeypot' );
		}

		// 2. Minimum time between form render and submit.
		if ( ! empty( $s['min_time'] ) && isset( $post[ self::TIME_FIELD ] ) ) {
			$parts = explode( '.', (string) $post[ self::TIME_FIELD ], 2 );
			$ts    = $parts[0];
			$sig   = $parts[1] ?? '';
			$min   = max( 1, (int) $s['min_time_seconds'] );
			if ( ! ctype_digit( $ts ) || ! hash_equals( $this->sign( $ts ), $sig ) ) {
				return array( 'verdict' => $bad, 'reason' => 'time_forged' );
			}
			if ( time() - (int) $ts < $min ) {
				return array( 'verdict' => $bad, 'reason' => 'too_fast' );
			}
		}

		// 3. JavaScript token.
		if ( ! empty( $s['js_token'] ) ) {
			$sent = (string) ( $post[ self::JS_FIELD ] ?? '' );
			if ( ! hash_equals( strrev( $this->js_token() ), $sent ) ) {
				return array( 'verdict' => $bad, 'reason' => 'no_js' );
			}
		}

		$author  = (string) ( $commentdata['comment_author'] ?? '' );
		$email   = (string) ( $commentdata['comment_author_email'] ?? '' );
		$url     = (string) ( $commentdata['comment_author_url'] ?? '' );
		$content = (string) ( $commentdata['comment_content'] ?? '' );

		// 4. Blocklist (keywords, emails, IPs; one per line, case-insensitive substring).
		if ( ! empty( $s['blocklist'] ) ) {
			$haystack = implode( "\n", array( $author, $email, $url, $content, $ip ) );
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $s['blocklist_terms'] ) ?: array() as $term ) {
				$term = trim( $term );
				if ( '' !== $term && false !== mb_stripos( $haystack, $term ) ) {
					return array( 'verdict' => $bad, 'reason' => 'blocklist' );
				}
			}
		}

		// 5. Language rule: any Chinese character in the name or content is spam.
		if ( ! empty( $s['block_chinese'] ) && preg_match( '/\p{Han}/u', $author . ' ' . $content ) ) {
			return array( 'verdict' => $bad, 'reason' => 'chinese' );
		}

		// 6. Too many links: hold for moderation instead of marking spam.
		if ( ! empty( $s['max_links'] ) ) {
			$links = preg_match_all( '#https?://|www\.#i', $content );
			if ( (int) $links > max( 0, (int) $s['max_links_count'] ) ) {
				return array( 'verdict' => 'hold', 'reason' => 'links' );
			}
		}

		// 7. Per-IP rate limit.
		if ( ! empty( $s['rate_limit'] ) && '' !== $ip && function_exists( 'get_transient' ) ) {
			if ( false !== get_transient( $this->rate_key( $ip ) ) ) {
				return array( 'verdict' => 'rate', 'reason' => 'rate_limit' );
			}
		}

		return $none;
	}

	/**
	 * Apply the recorded verdict to the comment's approval status.
	 *
	 * @param int|string|WP_Error $approved    Current approval status.
	 * @param array<string, mixed> $commentdata Comment data.
	 * @return int|string|WP_Error
	 */
	public function filter_approved( $approved, $commentdata = array() ) {
		if ( 'spam' === $this->verdict ) {
			return 'spam';
		}
		if ( 'hold' === $this->verdict && 'spam' !== $approved && 'trash' !== $approved ) {
			return 0;
		}
		return $approved;
	}

	/**
	 * Record reason meta and start the rate-limit window once a comment is saved.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param int|string $approved   Approval status.
	 * @param array      $data       Comment data.
	 * @return void
	 */
	public function after_comment_post( $comment_id, $approved = 0, $data = array() ): void {
		if ( '' !== $this->reason && function_exists( 'add_comment_meta' ) ) {
			add_comment_meta( (int) $comment_id, '_wpst_antispam_reason', $this->reason, true );
		}
		$s = $this->get_settings();
		if ( ! empty( $s['rate_limit'] ) && 'spam' !== $approved && function_exists( 'set_transient' ) ) {
			$ip = $this->get_client_ip();
			if ( '' !== $ip ) {
				set_transient( $this->rate_key( $ip ), 1, max( 5, (int) $s['rate_limit_seconds'] ) );
			}
		}
		$this->verdict = '';
		$this->reason  = '';
	}

	// ---------------------------------------------------------------------
	// Pingbacks
	// ---------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $methods XML-RPC methods.
	 * @return array<string, mixed>
	 */
	public function remove_pingback_methods( $methods ) {
		if ( is_array( $methods ) ) {
			unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
		}
		return $methods;
	}

	/**
	 * @param array<string, string> $headers Response headers.
	 * @return array<string, string>
	 */
	public function remove_pingback_header( $headers ) {
		if ( is_array( $headers ) ) {
			unset( $headers['X-Pingback'] );
		}
		return $headers;
	}

	// ---------------------------------------------------------------------
	// Login / registration / forms
	// ---------------------------------------------------------------------

	/**
	 * Whether the current request filled the honeypot.
	 *
	 * @return bool
	 */
	public function honeypot_tripped(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ self::HP_FIELD ] ) && '' !== trim( sanitize_text_field( wp_unslash( (string) $_POST[ self::HP_FIELD ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- honeypot check on public comment/login forms, which carry no nonce.
	}

	/**
	 * @param WP_User|WP_Error|null $user Authentication result.
	 * @return WP_User|WP_Error|null
	 */
	public function check_login( $user ) {
		if ( 'POST' === WPST_Request::method() && $this->honeypot_tripped() ) {
			$this->record_block();
			return new WP_Error( 'wpst_spam', __( '登录请求被反垃圾规则拦截。', 'wp-super-toolkit' ) );
		}
		return $user;
	}

	/**
	 * @param WP_Error $errors Registration errors.
	 * @return WP_Error
	 */
	public function check_registration( $errors ) {
		if ( $this->honeypot_tripped() && $errors instanceof WP_Error ) {
			$this->record_block();
			$errors->add( 'wpst_spam', __( '注册请求被反垃圾规则拦截。', 'wp-super-toolkit' ) );
		}
		return $errors;
	}

	/**
	 * @param string $html CF7 form elements.
	 * @return string
	 */
	public function cf7_add_honeypot( $html ) {
		return (string) $html . $this->honeypot_html();
	}

	/**
	 * @param bool $spam Current spam flag.
	 * @return bool
	 */
	public function cf7_is_spam( $spam ) {
		if ( ! $spam && $this->honeypot_tripped() ) {
			$this->record_block();
			return true;
		}
		return (bool) $spam;
	}

	/**
	 * @param array $entry     Submitted entry.
	 * @param array $form_data Form data.
	 * @return void
	 */
	public function wpforms_check( $entry, $form_data ): void {
		if ( ! $this->honeypot_tripped() || ! function_exists( 'wpforms' ) ) {
			return;
		}
		$this->record_block();
		$form_id = (int) ( $form_data['id'] ?? 0 );
		wpforms()->process->errors[ $form_id ]['header'] = __( '提交被反垃圾规则拦截。', 'wp-super-toolkit' );
	}

	// ---------------------------------------------------------------------
	// Stats & helpers
	// ---------------------------------------------------------------------

	/**
	 * Increment block counters.
	 *
	 * @return void
	 */
	public function record_block(): void {
		$stats = $this->get_stats();
		++$stats['total'];
		++$stats['today'];
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Block counters with "today" rolled over on date change (site time).
	 *
	 * @return array{total: int, today: int, date: string}
	 */
	public function get_stats(): array {
		$raw   = get_option( self::STATS_OPTION, array() );
		$raw   = is_array( $raw ) ? $raw : array();
		$today = function_exists( 'current_time' ) ? substr( (string) current_time( 'mysql' ), 0, 10 ) : gmdate( 'Y-m-d' );
		$stats = array(
			'total' => (int) ( $raw['total'] ?? 0 ),
			'today' => (int) ( $raw['today'] ?? 0 ),
			'date'  => (string) ( $raw['date'] ?? $today ),
		);
		if ( $stats['date'] !== $today ) {
			$stats['today'] = 0;
			$stats['date']  = $today;
		}
		return $stats;
	}

	/**
	 * Site secret used for signing.
	 *
	 * @return string
	 */
	private function secret(): string {
		if ( function_exists( 'wp_salt' ) ) {
			return (string) wp_salt( 'nonce' );
		}
		return defined( 'ABSPATH' ) ? ABSPATH . 'wpst-antispam' : 'wpst-antispam';
	}

	/**
	 * @param string $value Value to sign.
	 * @return string
	 */
	private function sign( string $value ): string {
		return substr( hash_hmac( 'sha256', $value, $this->secret() ), 0, 16 );
	}

	/**
	 * Static per-site JS token (cache-safe).
	 *
	 * @return string
	 */
	public function js_token(): string {
		return $this->sign( 'js-token' );
	}

	/**
	 * @param string $ip Client IP.
	 * @return string
	 */
	private function rate_key( string $ip ): string {
		return 'wpst_as_rl_' . md5( $ip );
	}

	/**
	 * Client IP for rate limiting, from the "visitor IP source" setting of the Security
	 * module (REMOTE_ADDR by default), so a site behind Cloudflare or a proxy does not
	 * rate-limit every commenter as one IP.
	 *
	 * @return string
	 */
	public function get_client_ip(): string {
		if ( ! class_exists( 'WPST_Security' ) ) {
			$file = dirname( __DIR__ ) . '/security/class-wpst-security.php';
			if ( ! is_readable( $file ) ) {
				$ip = WPST_Request::ip( 'REMOTE_ADDR' );
				return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
			}
			require_once $file;
		}
		$saved  = function_exists( 'get_option' ) ? get_option( WPST_Security::OPTION, array() ) : array();
		$source = is_array( $saved ) && isset( $saved['ip_source'] ) ? (string) $saved['ip_source'] : 'remote_addr';
		return WPST_Security::client_ip_for_source( $source );
	}
}
