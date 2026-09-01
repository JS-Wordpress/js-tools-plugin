<?php

declare(strict_types=1);

namespace JSTools\Core;

final class PluginDeactivator
{
    public static function deactivate(): void
    {
        /*
         * Nur temporäre Daten entfernen.
         * Keine Benutzer- oder Moduldaten löschen.
         */

        wp_clear_scheduled_hook('js_tools/process_jobs');
        
        flush_rewrite_rules();
    }
}