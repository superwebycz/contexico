<?php

namespace App\Classification;

/**
 * Suggested classification of an incoming item; every attribute is optional except that a provider
 * that suggests anything names itself.
 */
final class ClassificationSuggestion
{
    public function __construct(
        public readonly string $provider,
        public readonly ?int $documentTypeId = null,
        public readonly ?int $departmentId = null,
        public readonly ?int $assignedUserId = null,
        public readonly ?int $ruleId = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->documentTypeId === null && $this->departmentId === null && $this->assignedUserId === null;
    }
}
