<?php

declare(strict_types=1);

namespace JSTools\Core;

use JSTools\Modules\Team\TeamModule;

final class Application {
    private function __construct(private readonly Container $container, private readonly ModuleRegistry $modules) {}

    public static function create(): self {
        return new self(new Container(), new ModuleRegistry());
    }

    public function boot(): void {
        $this->registerCoreServices();
        $this->registerModules();

        $this->modules->registerAll($this->container);
        $this->modules->bootAll();

        /**
         * Ermöglicht später Erweiterungen durch andere Plugins.
         */
        do_action(
            'js_tools/booted',
            $this->container,
            $this->modules
        );
    }

    private function registerCoreServices(): void {
        $this->container->instance(Container::class, $this->container);
        $this->container->instance(ModuleRegistry::class, $this->modules);
    }

    private function registerModules(): void {
        $this->modules->add(new TeamModule($this->container));
    }
}