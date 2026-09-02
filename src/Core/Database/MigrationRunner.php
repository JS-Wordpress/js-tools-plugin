<?php

declare(strict_types=1);

namespace JSTools\Core\Database;

final class MigrationRunner
{
    public function __construct(
        private readonly MigrationRegistry $registry, 
        private readonly SchemaVersionStore $versions, 
        private readonly MigrationLock $lock
    ) {}

    public function run(): MigrationResult {
        $pending = $this->registry->pending($this->versions);

        if ($pending === []) {
            return new MigrationResult([]);
        }

        $this->lock->acquire();

        $executed = [];

        try {
            /*
             * Nach dem Lock nochmals prüfen.
             *
             * Ein anderer Prozess könnte die Migrationen zwischen
             * der ersten Prüfung und dem Lock ausgeführt haben.
             */
            $pending = $this->registry->pending($this->versions);

            foreach ($pending as $migration) {
                $migration->up();

                $this->versions->markAsExecuted( $migration->module(), $migration->version());

                $executed[] = sprintf('%s:%d', $migration->module(), $migration->version());
            }
        } finally {
            $this->lock->release();
        }

        return new MigrationResult($executed);
    }
}