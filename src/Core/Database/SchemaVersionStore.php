<?php

declare(strict_types=1);

namespace JSTools\Core\Database;

final class SchemaVersionStore {
    private const OPTION_NAME = 'js_tools_schema_versions';

    public function current(string $module): int {
        $versions = $this->versions();
        return $versions[$module] ?? 0;
    }

    public function markAsExecuted(string $module, int $version): void {
        $versions = $this->versions();

        $currentVersion = $versions[$module] ?? 0;

        if ($version < $currentVersion) {
            throw new \LogicException(sprintf('Cannot move module "%s" from schema version %d back to %d.', $module, $currentVersion, $version));
        }

        $versions[$module] = $version;

        $updated = update_option(self::OPTION_NAME, $versions, false);

        /*
         * update_option() liefert ebenfalls false, wenn der Wert
         * bereits identisch ist. Darum nicht nur $updated prüfen.
         */
        if (!$updated && $this->current($module) !== $version) {
            throw new \RuntimeException(sprintf('Could not persist schema version %d for module "%s".', $version,$module));
        }
    }

    /**
     * @return array<string, int>
     */
    public function all(): array {
        return $this->versions();
    }

    /**
     * @return array<string, int>
     */
    private function versions(): array {
        $value = get_option(self::OPTION_NAME, []);

        if (!is_array($value)) {
            return [];
        }

        $versions = [];

        foreach ($value as $module => $version) {
            if (!is_string($module) || !is_numeric($version)) {
                continue;
            }

            $versions[$module] = (int) $version;
        }

        return $versions;
    }
}