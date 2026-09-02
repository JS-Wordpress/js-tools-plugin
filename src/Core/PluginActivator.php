<?php

declare(strict_types=1);

namespace JSTools\Core;

final class PluginActivator
{
    public static function activate(): void
    {
        if (version_compare(PHP_VERSION, '8.2', '<')) {
            deactivate_plugins(plugin_basename(JS_TOOLS_FILE));

            wp_die(
                esc_html__(
                    'JS Tools benötigt mindestens PHP 8.2.',
                    'js-tools'
                )
            );
        }

        Application::create()->activate();

        update_option(
            'js_tools_version',
            JS_TOOLS_VERSION,
            false
        );

        /*
         * Später:
         * - Migration Runner ausführen
         * - Rollen und Capabilities registrieren
         * - Rewrite Rules registrieren
         */

        flush_rewrite_rules();
    }
}