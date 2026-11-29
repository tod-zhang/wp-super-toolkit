<?php
/**
 * Plugin Name:       WP Super Toolkit (WordPress 超级多合一工具箱)
 * Plugin URI:        https://github.com/tod-zhang/wp-super-toolkit
 * Update URI:        https://github.com/tod-zhang/wp-super-toolkit
 * Description:       集成了 Code Snippets（完整数据库与 REST API 兼容）、Redirection（完整数据库与 REST API 兼容）、WP Last Modified Info、自动提取首图为特色图片、类 Imagify 本地智能自适应 WebP/AVIF 图片压缩优化、以及类 WP Rocket 全套页面缓存与前端性能加速的一站式 WordPress 插件。
 * Version:           1.4.10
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

define( 'WPST_VERSION', '1.4.10' );
define( 'WPST_PLUGIN_FILE', __FILE__ );
define( 'WPST_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WPST_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPST_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once WPST_PLUGIN_DIR . 'includes/class-wpst-installer.php';
require_once WPST_PLUGIN_DIR . 'includes/class-wpst-github-updater.php';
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

// Bootstrap plugin early on plugins_loaded so Code Snippets & Redirection run at standard priority.
add_action( 'plugins_loaded', array( 'WPST_Loader', 'bootstrap' ), 5 );
