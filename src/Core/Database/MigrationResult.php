<?php

declare(strict_types=1);

namespace JSTools\Core\Database;

final class MigrationResult
{
    /**
     * @param list<string> $executed
     */
    public function __construct(private readonly array $executed) { }

    /**
     * @return list<string>
     */
    public function executed(): array {
        return $this->executed;
    }

    public function count(): int {
        return count($this->executed);
    }

    public function changed(): bool {
        return $this->executed !== [];
    }
}