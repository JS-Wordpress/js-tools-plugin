<?php
/**
 * Plugin Name:       JS Tools
 * Description:       Account-linked team profiles and a protected team workspace.
 * Version:           0.1.0-dev
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Author:            JS WordPress
 * License:           GPL-2.0-or-later
 * Text Domain:       js-tools
 * Domain Path:       /languages
 */

declare(strict_types=1);

use JSTools\Plugin;

defined('ABSPATH') || exit;

define('JS_TOOLS_VERSION', '0.1.0-dev');
define('JS_TOOLS_FILE', __FILE__);
define('JS_TOOLS_PATH', plugin_dir_path(__FILE__));
define('JS_TOOLS_URL', plugin_dir_url(__FILE__));

$autoload = JS_TOOLS_PATH . 'vendor/autoload.php';
if (!is_readable($autoload)) {
	add_action('admin_notices', static function (): void {
		echo '<div class="notice notice-error"><p>' . esc_html__('JS Tools cannot start: Composer autoload files are missing. Run composer install in the plugin directory.', 'js-tools') . '</p></div>';
	});
	return;
}
require_once $autoload;

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);
add_action('plugins_loaded', [Plugin::class, 'boot']);
