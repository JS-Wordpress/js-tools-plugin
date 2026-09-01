<?php
/**
 * Plugin Name:       JS Tools
 * Plugin URI:        https://github.com/JS-Wordpress/js-tools
 * Description:       Modulare Planungs- und Verwaltungslösung für Jungscharen.
 * Version:           0.1.0-dev
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Author:            JS WordPress
 * License:           GPL-2.0-or-later
 * Text Domain:       js-tools
 */

declare(strict_types=1);

use JSTools\Core\Application;
use JSTools\Core\PluginActivator;
use JSTools\Core\PluginDeactivator;

defined('ABSPATH') || exit;

$autoload = __DIR__ . '/vendor/autoload.php';

if (! file_exists($autoload)) {
    add_action(
        'admin_notices',
        static function (): void {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__(
                'JS Tools konnte nicht gestartet werden. Bitte führe composer install aus.',
                'js-tools'
            );
            echo '</p></div>';
        }
    );

    return;
}

require_once $autoload;

define('JS_TOOLS_VERSION', '0.1.0-dev');
define('JS_TOOLS_FILE', __FILE__);
define('JS_TOOLS_PATH', plugin_dir_path(__FILE__));
define('JS_TOOLS_URL', plugin_dir_url(__FILE__));

register_activation_hook(
    __FILE__,
    [PluginActivator::class, 'activate']
);

register_deactivation_hook(
    __FILE__,
    [PluginDeactivator::class, 'deactivate']
);

add_action(
    'plugins_loaded',
    static function (): void {
        Application::create()->boot();
    }
);