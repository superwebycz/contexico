<?php

namespace App\Documents;

use App\Enums\DocumentBatchReason;

/**
 * What the check of one document (DocumentBatchRules::check, milestone 31, T5) found: the document changes, it already
 * holds the value (unchanged: nothing is written, it is no skip), or it is skipped with its reason. A change carries the
 * value before and the value to write for the item of the change (the department, the value of the field in its
 * stored form; null for the business partners, whose state before the services read under the lock of the document)
 * and, for a field, the whole metadata after the change, validated and normalized, which DocumentUpdater stores.
 * Immutable.
 */
final class DocumentBatchVerdict
{
    public const CHANGE = 'change';

    public const UNCHANGED = 'unchanged';

    public const SKIPPED = 'skipped';

    /**
     * @param  array<string, mixed>|null  $metadata  the metadata after a change of a field
     */
    private function __construct(
        public readonly string $outcome,
        public readonly ?DocumentBatchReason $reason = null,
        public readonly mixed $previous = null,
        public readonly mixed $written = null,
        public readonly ?array $metadata = null,
    ) {}

    /**
     * The document changes from the value before to the value written.
     *
     * @param  array<string, mixed>|null  $metadata  the metadata after a change of a field
     */
    public static function change(mixed $previous = null, mixed $written = null, ?array $metadata = null): self
    {
        return new self(self::CHANGE, previous: $previous, written: $written, metadata: $metadata);
    }

    /**
     * The document already holds the value.
     */
    public static function unchanged(): self
    {
        return new self(self::UNCHANGED);
    }

    /**
     * The document is skipped for the reason.
     */
    public static function skipped(DocumentBatchReason $reason): self
    {
        return new self(self::SKIPPED, $reason);
    }
}
