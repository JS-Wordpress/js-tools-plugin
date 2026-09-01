<?php

declare(strict_types=1);

namespace JSTools\Core;

interface ModuleInterface {
    /**
     * Stabile technische Modul-ID.
     */
    public function id(): string;

    /**
     * Registriert Services und Abhängigkeiten.
     *
     * Hier sollten möglichst noch keine WordPress-Hooks
     * ausgeführt werden.
     */
    public function register(Container $container): void;

    /**
     * Registriert Hooks, REST-Routen, Blöcke und UI.
     */
    public function boot(): void;
}