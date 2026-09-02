<?php

declare(strict_types=1);

namespace JSTools\Core;

use JSTools\Core\Database\MigrationLock;
use JSTools\Core\Database\MigrationRegistry;
use JSTools\Core\Database\MigrationRunner;
use JSTools\Core\Database\SchemaVersionStore;
use JSTools\Modules\Team\TeamModule;

final class Application {
    private bool $prepared = false;

    private function __construct(
        private readonly Container $container,
        private readonly ModuleRegistry $modules
    ) {}

    public static function create(): self {
        return new self(new Container(), new ModuleRegistry());
    }

    public function boot(): void {
        $this->prepare();
        $this->runMigrations();
        $this->modules->bootAll();

        do_action('js_tools/booted', $this->container, $this->modules);
    }

    public function activate(): void {
        $this->prepare();
        $this->runMigrations();
    }

    private function prepare(): void {
        if ($this->prepared) {
            return;
        }

        $this->registerCoreServices();
        $this->registerModules();
        $this->modules->registerAll($this->container);

        $this->prepared = true;
    }

    private function registerCoreServices(): void {
        $this->container->instance(Container::class, $this->container);
        $this->container->instance(ModuleRegistry::class, $this->modules);

        $this->container->instance(MigrationRegistry::class, new MigrationRegistry());
        $this->container->instance(SchemaVersionStore::class, new SchemaVersionStore());
        $this->container->instance(MigrationLock::class, new MigrationLock());

        $this->container->set(
            MigrationRunner::class,
            static fn(Container $container): MigrationRunner => new MigrationRunner(
                $container->get(MigrationRegistry::class),
                $container->get(SchemaVersionStore::class),
                $container->get(MigrationLock::class)
            )
        );
    }

    private function registerModules(): void {
        $this->modules->add(new TeamModule($this->container));
    }

    private function runMigrations(): void {
        $runner = $this->container->get(MigrationRunner::class);

        if (!$runner instanceof MigrationRunner) {
            throw new \LogicException('MigrationRunner service has an invalid type.');
        }

        $runner->run();
    }
}