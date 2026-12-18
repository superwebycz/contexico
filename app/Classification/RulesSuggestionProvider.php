<?php

namespace App\Classification;

use App\Models\DocumentType;
use App\Models\InboxItem;

class RulesSuggestionProvider implements SuggestionProvider
{
    public function __construct(private readonly RuleEngine $engine, private readonly FieldExtractor $fields) {}

    public function key(): string
    {
        return 'rules';
    }

    public function suggestClassification(InboxItem $item, ?string $text): ?ClassificationSuggestion
    {
        $winner = $this->engine->evaluate(RuleSubject::fromItem($item, $text), record: true)['winner'];

        return $winner === null ? null : new ClassificationSuggestion($this->key(), $winner->document_type_id, $winner->department_id, $winner->assign_to_user_id, $winner->id);
    }

    public function suggestFields(InboxItem $item, ?string $text, DocumentType $documentType): array
    {
        return $this->fields->extract($documentType, $text, record: true);
    }
}
