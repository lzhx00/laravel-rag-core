<?php

namespace Lzhx00\RagCore\Exceptions;

/** A question was asked of, or a document removed from, a collection that does not exist. */
class CollectionNotFoundException extends RagException
{
    public static function named(string $collection): self
    {
        return new self("Collection '{$collection}' does not exist: nothing has been ingested into it. Check the name.");
    }
}
