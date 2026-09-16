<?php

namespace App\Imports\Support;

/**
 * Collects the figures a report prints on its own subtotal rows.
 *
 * Rows are streamed, so the totals are only complete once the caller has
 * consumed the whole row iterator. Keeping them in a mutable object lets the
 * parser fill them in while the caller walks the sheet.
 */
final class Totals
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function put(string $key, string $subKey, mixed $value): void
    {
        $this->data[$key] ??= [];
        $this->data[$key][$subKey] = $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }
}
