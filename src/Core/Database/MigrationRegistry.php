<?php

declare(strict_types=1);

namespace JSTools\Core\Database;

final class MigrationRegistry {
    /**
     * @var array<string, array<int, MigrationInterface>>
     */
    private array $migrations = [];

    public function add(MigrationInterface $migration): void
    {
        $module = $migration->module();
        $version = $migration->version();

        if ($module === '') {
            throw new \InvalidArgumentException('Migration module must not be empty.');
        }

        if ($version <= 0) {
            throw new \InvalidArgumentException('Migration version must be greater than zero.');
        }

        if (isset($this->migrations[$module][$version])) {
            throw new \LogicException(sprintf('Migration %s:%d is already registered.', $module, $version));
        }

        $this->migrations[$module][$version] = $migration;
    }

    /**
     * @return list<MigrationInterface>
     */
    public function all(): array {
        $migrations = [];

        $modules = array_keys($this->migrations);
        sort($modules, SORT_STRING);

        foreach ($modules as $module) {
            $moduleMigrations = $this->migrations[$module];

            ksort($moduleMigrations, SORT_NUMERIC);

            foreach ($moduleMigrations as $migration) {
                $migrations[] = $migration;
            }
        }

        return $migrations;
    }

    /**
     * @return list<MigrationInterface>
     */
    public function pending(SchemaVersionStore $versions): array {
        return array_values(
            array_filter($this->all(), static fn(MigrationInterface $migration): bool => $migration->version() > $versions->current($migration->module()))
        );
    }
}