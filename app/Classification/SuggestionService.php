<?php

namespace App\Classification;

use App\Models\DocumentType;
use App\Models\InboxItem;

/**
 * Composes the providers in the configured order: per attribute the first non-empty result wins,
 * field values are composed per key.
 */
class SuggestionService
{
    /**
     * @param  list<SuggestionProvider>  $providers
     */
    public function __construct(private readonly array $providers) {}

    public function classification(InboxItem $item, ?string $text): ?ClassificationSuggestion
    {
        $type = null;
        $department = null;
        $user = null;

        foreach ($this->providers as $provider) {
            $suggestion = $provider->suggestClassification($item, $text);

            if ($suggestion === null || $suggestion->isEmpty()) {
                continue;
            }

            $type ??= $suggestion->documentTypeId === null ? null : $suggestion;
            $department ??= $suggestion->departmentId;
            $user ??= $suggestion->assignedUserId;
        }

        if ($type === null && $department === null && $user === null) {
            return null;
        }

        return new ClassificationSuggestion($type->provider ?? $this->providers[0]->key(), $type?->documentTypeId, $department, $user, $type?->ruleId);
    }

    /**
     * @return array<string, array{value: mixed, rule_id: int|null, evidence: string, provider: string, confidence: string|null}>
     */
    public function fields(InboxItem $item, ?string $text, DocumentType $documentType): array
    {
        $fields = [];

        foreach ($this->providers as $provider) {
            foreach ($provider->suggestFields($item, $text, $documentType) as $key => $field) {
                $fields[$key] ??= ['value' => $field['value'], 'rule_id' => $field['rule_id'], 'evidence' => $field['evidence'], 'provider' => $field['provider'] ?? $provider->key(), 'confidence' => $field['confidence'] ?? null];
            }
        }

        return $fields;
    }
}
