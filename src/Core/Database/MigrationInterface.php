<?php

declare(strict_types=1);

namespace JSTools\Core\Database;

interface MigrationInterface {
    /**
     * Stabile ID des besitzenden Moduls.
     *
     * Beispiele:
     * - core
     * - team
     * - forms
     * - schedule
     */
    public function module(): string;

    /**
     * Fortlaufende Migrationsversion innerhalb des Moduls.
     *
     * Beispiel:
     * 202609010001
     */
    public function version(): int;

    /**
     * Führt die Migration aus.
     *
     * Bei einem Fehler muss eine Exception ausgelöst werden.
     */
    public function up(): void;
}