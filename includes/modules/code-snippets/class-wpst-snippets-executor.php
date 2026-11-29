<?php
/**
 * Safe, priority-ordered Code Snippets execution engine with Safe Mode and error isolation.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPST_Snippets_Executor {

	/**
	 * Snippets database repository.
	 *
	 * @var WPST_Snippets_DB
	 */
	private WPST_Snippets_DB $db;

	/**
	 * Constructor.
	 *
	 * @param WPST_Snippets_DB $db Repository instance.
	 */
	public function __construct( WPST_Snippets_DB $db ) {
		$this->db = $db;
	}

	/**
	 * Register execution hooks and compatible shortcodes.
	 *
	 * @return void
	 */
	public function init(): void {
		// Shortcode compatible with Code Snippets: [code_snippet id="..." network="..." php="..." format="..."].
		add_shortcode( 'code_snippet', array( $this, 'render_shortcode' ) );

		if ( $this->is_safe_mode() ) {
			add_action( 'admin_notices', array( $this, 'render_safe_mode_notice' ) );
			return;
		}

		// Execute PHP scopes right away (during plugins_loaded) so snippets can hook init/wp/etc.
		$this->execute_php_snippets();

		// Hook asset & HTML injection scopes.
		add_action( 'wp_head', array( $this, 'output_head_assets' ), 20 );
		add_action( 'wp_footer', array( $this, 'output_footer_assets' ), 20 );
		add_action( 'admin_head', array( $this, 'output_admin_css' ), 20 );
	}

	/**
	 * Check whether Code Snippets Safe Mode is active.
	 *
	 * @return bool
	 */
	public function is_safe_mode(): bool {
		if ( defined( 'CODE_SNIPPETS_SAFE_MODE' ) && CODE_SNIPPETS_SAFE_MODE ) {
			return true;
		}
		if ( defined( 'WPST_SNIPPETS_SAFE_MODE' ) && WPST_SNIPPETS_SAFE_MODE ) {
			return true;
		}
		if ( isset( $_REQUEST['snippets-safe-mode'] ) && ! empty( $_REQUEST['snippets-safe-mode'] ) ) {
			if ( ! function_exists( 'current_user_can' ) || current_user_can( 'manage_options' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Display admin notice when Safe Mode is enabled.
	 *
	 * @return void
	 */
	public function render_safe_mode_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p><strong>WP Super Toolkit：</strong>' . esc_html__( '代码片段安全模式（Safe Mode）已开启，所有自定义代码片段当前已暂停执行。', 'wp-super-toolkit' ) . '</p></div>';
	}

	/**
	 * Strip leading `<?php` / `<?` and trailing `?>` tags cleanly for eval().
	 *
	 * @param string $code Raw snippet code.
	 * @return string
	 */
	public function prepare_php_code( string $code ): string {
		$code = trim( $code );
		$code = (string) preg_replace( '/^\s*<\?(?:php)?\s*/i', '', $code );
		$code = (string) preg_replace( '/\s*\?>\s*$/', '', $code );
		return trim( $code );
	}

	/**
	 * Static lexical/token validation for PHP snippets before saving/activating.
	 * Does not execute code and never declares classes/functions.
	 *
	 * @param string $code Raw PHP code.
	 * @return array{valid: bool, message: string, line: int}
	 */
	public function validate_php_syntax( string $code ): array {
		$clean = $this->prepare_php_code( $code );
		if ( '' === $clean ) {
			return array(
				'valid'   => true,
				'message' => '',
				'line'    => 0,
			);
		}

		try {
			$tokens = @token_get_all( "<?php\n" . $clean, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return array(
				'valid'   => false,
				'message' => $e->getMessage(),
				'line'    => max( 1, $e->getLine() - 1 ),
			);
		}

		$stack = array();
		$pairs = array(
			'(' => ')',
			'[' => ']',
			'{' => '}',
		);
		$closers = array_flip( $pairs );
		$line    = 1;

		foreach ( $tokens as $token ) {
			if ( is_array( $token ) ) {
				$id   = $token[0];
				$line = $token[2];
				if ( T_BAD_CHARACTER === $id ) {
					return array(
						'valid'   => false,
						'message' => __( '检测到非法 PHP 语法字符。', 'wp-super-toolkit' ),
						'line'    => max( 1, $line - 1 ),
					);
				}
				if ( T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
					$stack[] = array( '{', $line );
				}
			} else {
				if ( isset( $pairs[ $token ] ) ) {
					$stack[] = array( $token, $line );
				} elseif ( isset( $closers[ $token ] ) ) {
					$last = array_pop( $stack );
					if ( null === $last || $pairs[ $last[0] ] !== $token ) {
						return array(
							'valid'   => false,
							'message' => sprintf( __( '括号不匹配：意外的 "%s"。', 'wp-super-toolkit' ), $token ),
							'line'    => max( 1, $line - 1 ),
						);
					}
				}
			}
		}

		if ( ! empty( $stack ) ) {
			$unclosed = end( $stack );
			return array(
				'valid'   => false,
				'message' => sprintf( __( '存在未闭合的 "%s"。', 'wp-super-toolkit' ), $unclosed[0] ),
				'line'    => max( 1, (int) $unclosed[1] - 1 ),
			);
		}

		return array(
			'valid'   => true,
			'message' => '',
			'line'    => 0,
		);
	}

	/**
	 * Execute a single PHP snippet safely inside an isolated static closure.
	 *
	 * @param array<string, mixed> $snippet          Snippet record.
	 * @param bool                 $auto_deactivate  Deactivate snippet if ParseError/Throwable occurs.
	 * @return array{ok: bool, result: mixed, error: string|null, line: int}
	 */
	public function execute_snippet( array $snippet, bool $auto_deactivate = false ): array {
		$id   = (int) ( $snippet['id'] ?? 0 );
		$code = $this->prepare_php_code( (string) ( $snippet['code'] ?? '' ) );

		if ( '' === $code ) {
			return array(
				'ok'     => true,
				'result' => null,
				'error'  => null,
				'line'   => 0,
			);
		}

		try {
			$result = self::eval_isolated( $code );
			if ( $id > 0 ) {
				$this->db->clear_snippet_error( $id );
			}
			return array(
				'ok'     => true,
				'result' => $result,
				'error'  => null,
				'line'   => 0,
			);
		} catch ( \Throwable $e ) {
			$msg  = $e->getMessage();
			$line = $e->getLine();

			if ( $id > 0 ) {
				$this->db->record_snippet_error( $id, $msg, $line );
				if ( $auto_deactivate ) {
					$this->db->set_active( $id, false, ! empty( $snippet['network'] ) );
				}
			}

			return array(
				'ok'     => false,
				'result' => null,
				'error'  => $msg,
				'line'   => $line,
			);
		}
	}

	/**
	 * Isolated eval helper so snippet code cannot mutate `$this` or local variables.
	 *
	 * @param string $wpst_eval_code Prepared PHP code.
	 * @return mixed
	 */
	private static function eval_isolated( string $wpst_eval_code ) {
		return eval( $wpst_eval_code );
	}

	/**
	 * Execute all active PHP snippets matching the current request context.
	 *
	 * @return array<int, array<string, mixed>> Execution results keyed by snippet ID.
	 */
	public function execute_php_snippets(): array {
		if ( $this->is_safe_mode() ) {
			return array();
		}

		$scopes = array( 'global' );
		if ( is_admin() ) {
			$scopes[] = 'admin';
		} else {
			$scopes[] = 'front-end';
		}

		$snippets = $this->db->get_active_snippets( $scopes, false );
		if ( is_multisite() ) {
			$net_snippets = $this->db->get_active_snippets( $scopes, true );
			$snippets     = array_merge( $net_snippets, $snippets );
			usort(
				$snippets,
				static function ( array $a, array $b ): int {
					$cmp = (int) $a['priority'] <=> (int) $b['priority'];
					return 0 !== $cmp ? $cmp : ( (int) $a['id'] <=> (int) $b['id'] );
				}
			);
		}

		$results = array();
		foreach ( $snippets as $snippet ) {
			$results[ (int) $snippet['id'] ] = $this->execute_snippet( $snippet, false );
		}

		return $results;
	}

	/**
	 * Output head-content, site-css, and site-head-js snippets in wp_head.
	 *
	 * @return void
	 */
	public function output_head_assets(): void {
		if ( $this->is_safe_mode() ) {
			return;
		}

		$snippets = $this->db->get_active_snippets( array( 'head-content', 'site-css', 'site-head-js' ), false );
		foreach ( $snippets as $snippet ) {
			$code = trim( (string) $snippet['code'] );
			if ( '' === $code ) {
				continue;
			}
			$id = (int) $snippet['id'];
			if ( 'site-css' === $snippet['scope'] ) {
				echo "\n<!-- WPST CSS Snippet #{$id} -->\n<style id=\"wpst-snippet-css-{$id}\">\n{$code}\n</style>\n";
			} elseif ( 'site-head-js' === $snippet['scope'] ) {
				echo "\n<!-- WPST Head JS Snippet #{$id} -->\n<script id=\"wpst-snippet-js-{$id}\">\n{$code}\n</script>\n";
			} else {
				echo "\n<!-- WPST Head Content Snippet #{$id} -->\n{$code}\n";
			}
		}
	}

	/**
	 * Output footer-content and site-footer-js snippets in wp_footer.
	 *
	 * @return void
	 */
	public function output_footer_assets(): void {
		if ( $this->is_safe_mode() ) {
			return;
		}

		$snippets = $this->db->get_active_snippets( array( 'footer-content', 'site-footer-js' ), false );
		foreach ( $snippets as $snippet ) {
			$code = trim( (string) $snippet['code'] );
			if ( '' === $code ) {
				continue;
			}
			$id = (int) $snippet['id'];
			if ( 'site-footer-js' === $snippet['scope'] ) {
				echo "\n<!-- WPST Footer JS Snippet #{$id} -->\n<script id=\"wpst-snippet-js-{$id}\">\n{$code}\n</script>\n";
			} else {
				echo "\n<!-- WPST Footer Content Snippet #{$id} -->\n{$code}\n";
			}
		}
	}

	/**
	 * Output admin-css snippets in admin_head.
	 *
	 * @return void
	 */
	public function output_admin_css(): void {
		if ( $this->is_safe_mode() ) {
			return;
		}

		$snippets = $this->db->get_active_snippets( array( 'admin-css' ), false );
		foreach ( $snippets as $snippet ) {
			$code = trim( (string) $snippet['code'] );
			if ( '' === $code ) {
				continue;
			}
			$id = (int) $snippet['id'];
			echo "\n<style id=\"wpst-admin-snippet-css-{$id}\">\n{$code}\n</style>\n";
		}
	}

	/**
	 * Render [code_snippet id="X"] shortcode (compatible with Code Snippets).
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ): string {
		if ( $this->is_safe_mode() ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'id'      => 0,
				'network' => false,
				'php'     => false,
				'format'  => false,
			),
			is_array( $atts ) ? $atts : array(),
			'code_snippet'
		);

		$id      = absint( $atts['id'] );
		$network = filter_var( $atts['network'], FILTER_VALIDATE_BOOLEAN );
		if ( $id <= 0 ) {
			return '';
		}

		$snippet = $this->db->get_snippet( $id, $network );
		if ( ! $snippet || ! $snippet['active'] ) {
			return '';
		}
		// Like Code Snippets: only content snippets can be shown with the shortcode. Anyone who
		// can write a post could otherwise print the source of a PHP snippet (API keys included)
		// or run a functions snippet a second time ("cannot redeclare" is an uncatchable fatal).
		if ( 'content' !== (string) ( $snippet['scope'] ?? '' ) ) {
			return '';
		}

		$code = (string) $snippet['code'];
		if ( filter_var( $atts['php'], FILTER_VALIDATE_BOOLEAN ) ) {
			// HTML content with embedded PHP blocks, evaluated as a template.
			ob_start();
			try {
				self::eval_isolated( "?>\n" . $code . "\n<?php " );
			} catch ( \Throwable $e ) {
				if ( $id > 0 ) {
					$this->db->record_snippet_error( $id, $e->getMessage(), $e->getLine() );
				}
			}
			$output = (string) ob_get_clean();
		} else {
			$output = do_shortcode( $code );
		}

		if ( filter_var( $atts['format'], FILTER_VALIDATE_BOOLEAN ) && function_exists( 'wpautop' ) ) {
			$output = wpautop( $output );
		}

		return $output;
	}
}
