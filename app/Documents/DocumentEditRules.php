<?php

namespace App\Documents;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator as Validation;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

/**
 * The rules of changing one document (milestone 31, part A, T2), in one place for the form of the detail
 * (UpdateDocumentRequest, which the external PUT inherits) and for the bulk change of documents, so that a bulk change
 * never stores what the detail would refuse and no copy of the rules or own conversion of values arises: who may change
 * the document and in which state (403 before 409), which department it may get (an active one or its current one), and
 * how its metadata is validated and normalized with the schema of its type version. The references to an inactive
 * department or user that stay valid always come from the stored metadata of the document, never from the metadata
 * after the change. The schema of a type version is read once per instance.
 */
class DocumentEditRules
{
    /**
     * The user may not change the document (DocumentPolicy::update, for its business partners DocumentPolicy::counterparty): 403.
     */
    public const FORBIDDEN = 'forbidden';

    /**
     * The document is neither a draft nor a rejected one (Document::isEditable): 409.
     */
    public const STATE = 'state';

    /**
     * @var array<string, MetadataSchema>
     */
    private array $schemas = [];

    /**
     * The fields of the schemas by type and version.
     *
     * @var array<string, Collection<int, DocumentTypeField>>
     */
    private array $fields = [];

    /**
     * Why the user may not change the name, department or metadata of the document: FORBIDDEN when the policy update
     * refuses it, STATE when it is not a draft or a rejected one, null when the change may go on. The order is the
     * order of the answers of PUT /api/documents/{id}: 403 before 409.
     */
    public function refusal(User $user, Document $document): ?string
    {
        if (! $user->can('update', $document)) {
            return self::FORBIDDEN;
        }

        return $document->isEditable() ? null : self::STATE;
    }

    /**
     * Why the user may not choose the business partners of the document or restore the automatic ones: FORBIDDEN when
     * the policy counterparty refuses it, otherwise null. The state of the document does not matter (milestone 22).
     */
    public function counterpartyRefusal(User $user, Document $document): ?string
    {
        return $user->can('counterparty', $document) ? null : self::FORBIDDEN;
    }

    /**
     * The rule of the department of a changed document: an active department, or the current department of the
     * document even when it is inactive now (no document without one).
     */
    public function departmentRule(?Document $document): Exists
    {
        return Rule::exists('departments', 'id')->where(
            fn (Builder $query) => $query->where('active', true)->orWhere('id', $document->department_id ?? 0),
        );
    }

    /**
     * Whether the document may get the department outside a request, by departmentRule().
     */
    public function departmentAllowed(Document $document, int $departmentId): bool
    {
        return Validation::make(['department_id' => $departmentId], ['department_id' => [$this->departmentRule($document)]])->passes();
    }

    /**
     * The rules of the metadata of the document (keys metadata.<key>), by the fields of its type version. A reference to
     * an inactive department or user stays valid only when the stored metadata of the document already holds it; pass
     * the document as it is stored (the row locked before the change), never with the metadata after the change.
     *
     * @return array<string, array<int, mixed>>
     */
    public function metadataRules(Document $document): array
    {
        $schema = $this->schema($document);

        return $schema->rules($schema->referencedDepartmentIds($document->metadata), $schema->referencedUserIds($document->metadata));
    }

    /**
     * The names of the fields of the document's type version for the messages of the validation.
     *
     * @return array<string, string>
     */
    public function attributes(Document $document): array
    {
        return $this->schema($document)->attributes();
    }

    /**
     * Adds an error for every key of the metadata that is not a field of the document's type version.
     */
    public function rejectUnknownKeys(Document $document, Validator $validator, mixed $metadata): void
    {
        $this->schema($document)->rejectUnknownKeys($validator, $metadata);
    }

    /**
     * The validated metadata in its stored form: only the fields of the document's type version, in their order, an
     * amount as value and currency, an empty value (null) left out.
     *
     * @param  array<array-key, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function normalize(Document $document, array $metadata): array
    {
        return $this->schema($document)->normalize($metadata);
    }

    /**
     * Validates the whole metadata of the document outside a request (the bulk change of a field validates the
     * metadata after the change as the detail does) with the rules, field names and unknown keys of the form, and
     * returns it normalized; a ValidationException with errors under metadata.<key> otherwise. $document is the
     * document as it is stored (the row locked before the change): its metadata gives the references that stay valid.
     *
     * @param  array<array-key, mixed>  $metadata  the metadata after the change
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validateMetadata(Document $document, array $metadata): array
    {
        $validator = Validation::make(['metadata' => $metadata], ['metadata' => ['sometimes', 'array'], ...$this->metadataRules($document)], [], $this->attributes($document));
        $validator->after(fn (Validator $validator) => $this->rejectUnknownKeys($document, $validator, $metadata));
        $validated = $validator->validate()['metadata'] ?? [];

        return $this->normalize($document, is_array($validated) ? $validated : []);
    }

    /**
     * The field of the document's type version under the key, null when its version has no such field (milestone 31,
     * T5: the bulk change of a field skips such a document, or one whose field has another data type).
     */
    public function fieldOf(Document $document, string $key): ?DocumentTypeField
    {
        $this->schema($document);

        return $this->fields[$document->document_type_id.'/'.$document->type_version]->firstWhere('key', $key);
    }

    /**
     * The field of the current version of the type under the key, null without one (milestone 31, T5: a bulk change
     * of a field names a field of the current version).
     */
    public function currentField(DocumentType $type, string $key): ?DocumentTypeField
    {
        $this->schemaAt($type, $type->version);

        return $this->fields[$type->id.'/'.$type->version]->firstWhere('key', $key);
    }

    /**
     * The field under the key in the newest version of the type that has it (milestone 31, T9: a part of a bulk change
     * in the queue rebuilds the action of a field from its stored value): the field of the current version, unless a
     * newer version dropped it while the change waited; null when no version of the type has the key.
     */
    public function newestField(DocumentType $type, string $key): ?DocumentTypeField
    {
        return $this->currentField($type, $key) ?? DocumentTypeField::query()->where('document_type_id', $type->id)->where('key', $key)->orderByDesc('version')->first();
    }

    /**
     * Validates one value of a field of the current version of the type by itself (milestone 31, T5: the value of a
     * bulk change before any document) with the rules of the form for that field: a required field refuses an empty
     * value, a number given as text ("1250") is refused (numeric:strict), a reference must point to an active
     * department or user, a currency must be active. Returns the value in its stored form (an amount as value and
     * currency, null for an empty value); a ValidationException with errors under metadata.<key> otherwise.
     *
     * @throws ValidationException
     */
    public function validateValue(DocumentType $type, string $key, mixed $value): mixed
    {
        $schema = $this->schemaAt($type, $type->version);
        $attribute = 'metadata.'.$key;
        $rules = array_filter($schema->rules(), fn (string $name) => $name === $attribute || str_starts_with($name, $attribute.'.'), ARRAY_FILTER_USE_KEY);
        $validated = Validation::make(['metadata' => [$key => $value]], $rules, [], $schema->attributes())->validate()['metadata'] ?? [];

        return $schema->normalize(is_array($validated) ? $validated : [])[$key] ?? null;
    }

    /**
     * Validates the whole metadata of the document with the value of one field changed (milestone 31, T5, refinement
     * 6: as the detail validates the metadata it sends, the other fields too), null removing the key as the detail
     * does; returns the metadata normalized. $document is the document as it is stored (the row locked before the
     * change): its metadata gives the references that stay valid, never the metadata after the change.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validateChange(Document $document, string $key, mixed $value): array
    {
        $metadata = $document->metadata;
        if ($value === null) {
            unset($metadata[$key]);
        } else {
            $metadata[$key] = $value;
        }

        return $this->validateMetadata($document, $metadata);
    }

    /**
     * Whether the stored metadata of the document holds exactly this value under the key (milestone 31, T5, T12): the
     * comparison of the detail, MetadataSchema::changedKeys (strict, a missing key is null).
     */
    public function holds(Document $document, string $key, mixed $value): bool
    {
        return MetadataSchema::changedKeys([$key => $document->metadata[$key] ?? null], [$key => $value]) === [];
    }

    /**
     * Whether the department exists and is active (milestone 31, T5: the target of a bulk change), by the rule of
     * departmentRule() without a current department.
     */
    public function activeDepartment(int $departmentId): bool
    {
        return Validation::make(['department_id' => $departmentId], ['department_id' => [$this->departmentRule(null)]])->passes();
    }

    /**
     * The schema of the fields of the document's type version, read once per type and version.
     */
    private function schema(Document $document): MetadataSchema
    {
        $at = $document->document_type_id.'/'.$document->type_version;
        if (! isset($this->schemas[$at])) {
            $this->fields[$at] = $document->type()->firstOrFail()->fieldsAtVersion($document->type_version)->get();
            $this->schemas[$at] = new MetadataSchema($this->fields[$at]);
        }

        return $this->schemas[$at];
    }

    /**
     * The schema of the fields of a version of the type, read once per type and version like schema().
     */
    private function schemaAt(DocumentType $type, int $version): MetadataSchema
    {
        $at = $type->id.'/'.$version;
        if (! isset($this->schemas[$at])) {
            $this->fields[$at] = $type->fieldsAtVersion($version)->get();
            $this->schemas[$at] = new MetadataSchema($this->fields[$at]);
        }

        return $this->schemas[$at];
    }
}
