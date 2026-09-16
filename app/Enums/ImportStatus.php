<?php

namespace App\Enums;

/**
 * Lifecycle of an uploaded file.
 *
 * queued -> parsing -> parsed -> imported, with failed and superseded as
 * terminal states. Only "imported" rows are ever shown to a client.
 */
enum ImportStatus: string
{
    case Queued = 'queued';
    case Parsing = 'parsing';
    case Parsed = 'parsed';
    case Imported = 'imported';
    case Failed = 'failed';
    case Superseded = 'superseded';

    public function label(): string
    {
        return __('imports.status.'.$this->value);
    }

    public function isVisibleToClient(): bool
    {
        return $this === self::Imported;
    }
}
