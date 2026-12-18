<?php

namespace App\Classification;

use App\Models\DocumentType;
use App\Models\InboxItem;

/**
 * Source of suggestions for incoming items. This milestone has one implementation (deterministic rules);
 * a later provider (e.g. AI as a module) is just another implementation registered in
 * contexico.classification.providers. A provider must never call the network.
 */
interface SuggestionProvider
{
    public function key(): string;

    public function suggestClassification(InboxItem $item, ?string $text): ?ClassificationSuggestion;

    /**
     * @return array<string, array{value: mixed, rule_id: int|null, evidence: string, provider?: string, confidence?: string|null}> by field key (provider overrides key())
     */
    public function suggestFields(InboxItem $item, ?string $text, DocumentType $documentType): array;
}
