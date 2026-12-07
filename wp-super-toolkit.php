<?php
/**
 * Plugin Name:       WP Super Toolkit (WordPress 超级多合一工具箱)
 * Plugin URI:        https://github.com/tod-zhang/wp-super-toolkit
 * Update URI:        https://github.com/tod-zhang/wp-super-toolkit
 * Description:       集成了 Code Snippets（完整数据库与 REST API 兼容）、Redirection（完整数据库与 REST API 兼容）、WP Last Modified Info、自动提取首图为特色图片、类 Imagify 本地智能自适应 WebP/AVIF 图片压缩优化、以及类 WP Rocket 全套页面缓存与前端性能加速的一站式 WordPress 插件。
 * Version:           1.4.29
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            WP Super Toolkit
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-super-toolkit
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPST_VERSION', '1.4.29' );
define( 'WPST_PLUGIN_FILE', __FILE__ );
define( 'WPST_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WPST_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPST_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// A half-written plugin folder (an update still copying, or one that stopped midway) must not
// fatal every request: skip loading and say so in the admin until the files are complete.
foreach ( array( 'class-wpst-request.php', 'class-wpst-paths.php', 'class-wpst-installer.php', 'class-wpst-update-emails.php', 'class-wpst-loader.php' ) as $wpst_core_file ) {
	if ( ! is_readable( WPST_PLUGIN_DIR . 'includes/' . $wpst_core_file ) ) {
		add_action(
			'admin_notices',
			static function () use ( $wpst_core_file ): void {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-error"><p><strong>WP Super Toolkit：</strong>' . esc_html( '插件文件不完整（缺少 includes/' . $wpst_core_file . '），插件已暂停运行。请到「插件」页重新安装或更新本插件。' ) . '</p></div>';
				}
			}
		);
		return;
	}
}
unset( $wpst_core_file );

require_once WPST_PLUGIN_DIR . 'includes/class-wpst-request.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-paths.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-installer.php';
/* wpst-github-only:start */
if ( is_readable( WPST_PLUGIN_DIR . 'includes/class-wpst-github-updater.php' ) ) {
	require_once WPST_PLUGIN_DIR . 'includes/class-wpst-github-updater.php';
}
/* wpst-github-only:end */
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-update-emails.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-loader.php';

register_activation_hook( __FILE__, array( 'WPST_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPST_Installer', 'deactivate' ) );

/**
 * Return the singleton plugin loader instance.
 *
 * @return WPST_Loader
 */
function wpst(): WPST_Loader {
	return WPST_Loader::instance();
}

// Bootstrap early on plugins_loaded so the modules are ready before other plugins' default-priority hooks.
add_action( 'plugins_loaded', array( 'WPST_Loader', 'bootstrap' ), 5 );
