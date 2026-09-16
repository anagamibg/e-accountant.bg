<?php

namespace App\Imports\Validation;

/**
 * One validation result shown in the upload preview.
 *
 * A blocking check stops the import from being confirmed; a warning is shown
 * but the accountant may proceed.
 */
final readonly class Check
{
    public const LEVEL_OK = 'ok';

    public const LEVEL_WARNING = 'warning';

    public const LEVEL_BLOCKING = 'blocking';

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $key,
        public string $level,
        public string $message,
        public array $context = [],
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public static function ok(string $key, string $message, array $context = []): self
    {
        return new self($key, self::LEVEL_OK, $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function warning(string $key, string $message, array $context = []): self
    {
        return new self($key, self::LEVEL_WARNING, $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function blocking(string $key, string $message, array $context = []): self
    {
        return new self($key, self::LEVEL_BLOCKING, $message, $context);
    }

    public function isBlocking(): bool
    {
        return $this->level === self::LEVEL_BLOCKING;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'level' => $this->level,
            'message' => $this->message,
            'context' => $this->context,
        ];
    }
}
