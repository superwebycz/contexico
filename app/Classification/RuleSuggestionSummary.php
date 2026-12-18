<?php

namespace App\Classification;

use App\Documents\ReferenceExtractor;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Models\InboxItem;

/**
 * What the classification rules suggest for an incoming item, for modules (GET /api/ext/v1/inbox/{id}):
 * the type, the department, which fields the rules fill and how many numbers of other documents the Propojení
 * labels of the type find (milestone 18; a count only, never the numbers or whether a document has them).
 * Read-only — rule statistics are not touched. A module uses it to leave complete rule suggestions alone and to
 * skip excluded departments.
 */
class RuleSuggestionSummary
{
    /**
     * @param  array{type: DocumentType, department: Department|null}|false|null  $winner
     * @return array{document_type: array{id: int, code: string}, department: array{id: int, name: string}|null, fields: list<string>, references: int}|null
     */
    public function for(InboxItem $item, ?string $text, array|false|null $winner = false): ?array
    {
        $winner = $winner === false ? $this->winner($item, $text) : $winner;

        if ($winner === null) {
            return null;
        }

        ['type' => $type, 'department' => $department] = $winner;
        $settings = DocumentTypeLinking::query()->with('targets')->find($type->id);

        return [
            'document_type' => ['id' => $type->id, 'code' => $type->code],
            'department' => $department === null ? null : ['id' => $department->id, 'name' => $department->name],
            'fields' => array_keys(app(FieldExtractor::class)->extract($type, $text, record: false)),
            'references' => $settings === null || $text === null ? 0 : count(app(ReferenceExtractor::class)->cited($text, $settings)),
        ];
    }

    /**
     * The type and the department of the winning rule, without fields and references; null when no rule holds or
     * the type of the winner is not active.
     *
     * @return array{type: DocumentType, department: Department|null}|null
     */
    public function winner(InboxItem $item, ?string $text): ?array
    {
        // fresh instances: the engine keeps the rules it loaded, and rules may have changed since
        $winner = app(RuleEngine::class)->evaluate(RuleSubject::fromItem($item, $text), record: false)['winner'];
        $type = $winner === null ? null : DocumentType::query()->where('active', true)->find($winner->document_type_id);

        if ($winner === null || $type === null) {
            return null;
        }

        return ['type' => $type, 'department' => $winner->department_id === null ? null : Department::query()->find($winner->department_id)];
    }
}
