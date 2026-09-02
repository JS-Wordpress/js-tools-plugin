<?php

declare(strict_types=1);

namespace JSTools\Core\Database;

final class MigrationLock {
    private const OPTION_NAME = 'js_tools_migration_lock';
    private const TIMEOUT_SECONDS = 300;
    private ?string $token = null;

    public function acquire(): void {
        $existing = get_option(self::OPTION_NAME);

        if (is_array($existing)) {
            $createdAt = isset($existing['created_at']) ? (int) $existing['created_at'] : 0;

            $isExpired = $createdAt < time() - self::TIMEOUT_SECONDS;

            if (! $isExpired) {
                throw new \RuntimeException('JS Tools migrations are already running.');
            }

            delete_option(self::OPTION_NAME);
        }

        $token = wp_generate_uuid4();

        $acquired = add_option(self::OPTION_NAME, ['token' => $token, 'created_at' => time()], '', false);

        if (!$acquired) {
            throw new \RuntimeException('Could not acquire the JS Tools migration lock.');
        }

        $this->token = $token;
    }

    public function release(): void {
        if ($this->token === null) {
            return;
        }

        $existing = get_option(self::OPTION_NAME);

        if (is_array($existing) && ($existing['token'] ?? null) === $this->token) {
            delete_option(self::OPTION_NAME);
        }

        $this->token = null;
    }
}