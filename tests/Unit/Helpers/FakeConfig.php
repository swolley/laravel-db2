<?php

namespace Tests\Unit\Helpers;

use ArrayAccess;
use Illuminate\Support\Arr;

/**
 * Minimal stand-in for Illuminate\Config\Repository, which this package does not require.
 *
 * @implements ArrayAccess<string, mixed>
 */
class FakeConfig implements ArrayAccess
{
    /**
     * @param array<string, mixed> $items
     */
    public function __construct(private array $items = [])
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->items, $key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        Arr::set($this->items, $key, $value);
    }

    public function offsetExists(mixed $key): bool
    {
        return Arr::has($this->items, $key);
    }

    public function offsetGet(mixed $key): mixed
    {
        return $this->get($key);
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        $this->set($key, $value);
    }

    public function offsetUnset(mixed $key): void
    {
        $this->set($key, null);
    }
}
