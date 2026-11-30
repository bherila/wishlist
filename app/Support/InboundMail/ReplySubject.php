<?php

namespace App\Support\InboundMail;

/**
 * What a reply posts to: a type the application knows (`item`) and that record's id.
 * Deliberately not a model, so this package does not depend on the domain's tables.
 */
final class ReplySubject
{
    public function __construct(
        public readonly string $type,
        public readonly string $id,
    ) {}

    public function key(): string
    {
        return $this->type.':'.$this->id;
    }
}
