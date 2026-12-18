<?php

namespace AiSuggest\Suggestion;

final class ValidationResult
{
    public const MAX_DROPPED = 100;

    /**
     * @param  'suggest'|'skipped'  $status
     * @param  list<array{key: string, value: mixed, evidence: string, confidence: string}>  $fields
     * @param  array<string, string>  $dropped  field key of the type (or "department", or "#n" for anything else) => why it was left out
     * @param  list<array{type_code: string, number: string, evidence: string}>  $references  numbers of other documents the text cites
     * @param  list<string>  $droppedReferences  why references were left out (codes only, for the log and the evaluation; never sent)
     * @param  list<array{type_code: string, quote: string}>  $relations  other documents the text mentions without a number (Contexico 0.19)
     * @param  list<string>  $droppedRelations  why relations were left out (codes only, like $droppedReferences; never sent)
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $reason,
        public readonly ?int $documentTypeId = null,
        public readonly ?string $documentTypeCode = null,
        public readonly ?int $departmentId = null,
        public readonly array $fields = [],
        public readonly array $dropped = [],
        public readonly string $confidence = 'low',
        public readonly string $explanation = '',
        public readonly bool $truncated = false,
        public readonly ?string $summary = null,
        public readonly array $references = [],
        public readonly array $droppedReferences = [],
        public readonly array $relations = [],
        public readonly array $droppedRelations = [],
    ) {}

    public static function skipped(string $reason): self
    {
        return new self('skipped', $reason);
    }

    /**
     * Body of PUT /api/ext/v1/inbox/{id}/suggestion — nothing else is ever sent.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'document_type_id' => $this->documentTypeId,
            'department_id' => $this->departmentId,
            'fields' => $this->fields,
            'confidence' => $this->confidence,
            'reason' => $this->explanation,
            'truncated' => $this->truncated,
            ...($this->dropped === [] ? [] : ['dropped' => array_slice($this->dropped, 0, self::MAX_DROPPED, true)]),
            ...($this->summary === null ? [] : ['summary' => $this->summary]),
            ...($this->references === [] ? [] : ['references' => $this->references]),
            ...($this->relations === [] ? [] : ['relations' => $this->relations]),
        ];
    }
}
