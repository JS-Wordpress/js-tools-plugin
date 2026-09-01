<?php

declare(strict_types=1);

namespace JSTools\Core;

use LogicException;

final class ModuleRegistry
{
    /**
     * @var array<string, ModuleInterface>
     */
    private array $modules = [];

    public function add(ModuleInterface $module): void {
        $id = $module->id();

        if (isset($this->modules[$id])) {
            throw new LogicException(sprintf('Module "%s" is already registered.', $id));
        }

        $this->modules[$id] = $module;
    }

    public function registerAll(Container $container): void {
        foreach ($this->modules as $module) {
            $module->register($container);
        }
    }

    public function bootAll(): void {
        foreach ($this->modules as $module) {
            $module->boot();
        }
    }

    public function has(string $id): bool {
        return isset($this->modules[$id]);
    }

    public function get(string $id): ModuleInterface {
        if (! isset($this->modules[$id])) {
            throw new LogicException(sprintf('Module "%s" is not registered.', $id));
        }

        return $this->modules[$id];
    }

    /**
     * @return array<string, ModuleInterface>
     */
    public function all(): array {
        return $this->modules;
    }
}