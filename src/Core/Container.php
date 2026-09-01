<?php

declare(strict_types=1);

namespace JSTools\Core;

use Closure;
use InvalidArgumentException;

final class Container
{
    /**
     * @var array<string, Closure(self): mixed>
     */
    private array $factories = [];

    /**
     * @var array<string, mixed>
     */
    private array $instances = [];

    public function set(string $id, Closure $factory): void {
        $this->factories[$id] = $factory;

        unset($this->instances[$id]);
    }

    public function instance(string $id, mixed $instance): void {
        $this->instances[$id] = $instance;
    }

    public function has(string $id): bool {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }

    public function get(string $id): mixed {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (! isset($this->factories[$id])) {
            throw new InvalidArgumentException(sprintf('Service "%s" is not registered.', $id));
        }

        $this->instances[$id] = ($this->factories[$id])($this);

        return $this->instances[$id];
    }
}