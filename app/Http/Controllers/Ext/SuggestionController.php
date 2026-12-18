<?php

namespace App\Http\Controllers\Ext;

use App\Audit\AuditLog;
use App\Documents\MetadataSchema;
use App\Documents\ModuleReferences;
use App\Documents\ReferenceNumbers;
use App\Documents\RelationHints;
use App\Documents\Summary;
use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\ExtApi\ClientContext;
use App\ExtApi\ExtApiException;
use App\ExtApi\InboxExclusions;
use App\Extraction\InboxTextProcessor;
use App\Http\Controllers\Controller;
use App\Jobs\ClassifyInboxItem;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Suggestions of a module for a new incoming item (inbox:suggest). Values are checked and converted by the
 * same rules as when a document is saved; a suggestion never assigns the item nor creates a document. Milestone 19:
 * optional mentions of other documents without a number (relations), checked one by one by the core, stored cleaned
 * and answered with the counts of kept and dropped ones; a client without them gets the same answer as before.
 */
class SuggestionController extends Controller
{
    public function __construct(private readonly AuditLog $audit, private readonly ModuleReferences $references, private readonly InboxTextProcessor $texts, private readonly InboxExclusions $exclusions) {}

    public const CONFIDENCE = ['high', 'medium', 'low'];

    /**
     * Why a module left a value out (milestone 13, diagnostics without content): codes only, keyed by the field
     * key, "department" or "#n" for something that was not a field of the type.
     */
    public const DROPPED = ['invalid_field', 'duplicate_key', 'not_a_field_of_type', 'no_evidence', 'evidence_too_long', 'evidence_not_in_text', 'invalid_value', 'unknown_department'];

    /**
     * A module's explanation is stored as plain text: no tags, no control characters, one line.
     */
    private static function plain(string $reason): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', strip_tags($reason)))), 0, 200);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $client = ClientContext::of($request);
        $item = $this->item($id);
        $text = $this->texts->text($item);
        $refusal = $this->exclusions->refusal(ClientContext::module($request), $item, $text);
        if ($refusal !== null) {
            throw new ExtApiException(403, $refusal, InboxExclusions::MESSAGES[$refusal]);
        }
        $data = $request->validate([
            'document_type_id' => ['nullable', 'integer', Rule::exists('document_types', 'id')->where('active', true)],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'fields' => ['nullable', 'array', 'list', 'max:100'],
            'fields.*' => ['array:key,value,evidence,confidence'],
            'fields.*.key' => ['required', 'string', 'max:64', 'distinct'],
            'fields.*.value' => ['present'],
            'fields.*.evidence' => ['nullable', 'string', 'max:'.config('contexico.ext_api.suggestion_evidence_max')],
            'fields.*.confidence' => ['nullable', Rule::in(self::CONFIDENCE)],
            'confidence' => ['nullable', Rule::in(self::CONFIDENCE)],
            'reason' => ['nullable', 'string', 'max:200'],
            'truncated' => ['nullable', 'boolean'],
            'dropped' => ['nullable', 'array', 'max:100'],
            'dropped.*' => ['string', Rule::in(self::DROPPED)],
            'summary' => ['nullable', 'string', 'max:'.Summary::MAX],
            'references' => ['nullable', 'array', 'list', 'max:'.ModuleReferences::MAX],
            'references.*' => ['array:type_code,number,evidence'],
            'references.*.type_code' => ['required', 'string', 'max:64'],
            'references.*.number' => ['required', 'string', 'max:'.ReferenceNumbers::MAX_LENGTH],
            'references.*.evidence' => ['required', 'string', 'max:'.config('contexico.ext_api.suggestion_evidence_max')],
            'relations' => ['nullable', 'array', 'list', 'max:'.RelationHints::MAX],
            'relations.*' => ['array:type_code,quote'],
            'relations.*.type_code' => ['required', 'string', 'max:64'],
            'relations.*.quote' => ['required', 'string', 'max:'.config('contexico.ext_api.suggestion_evidence_max')],
        ]);
        foreach (array_keys((array) ($data['dropped'] ?? [])) as $droppedKey) {
            if (! is_string($droppedKey) || preg_match('/^([a-z][a-z0-9_]{0,63}|#\d{1,3})$/', $droppedKey) !== 1) {
                throw ValidationException::withMessages(['dropped' => ['Keys of dropped are field keys, "department" or "#n".']]);
            }
        }

        if (($data['fields'] ?? []) !== [] && ($data['document_type_id'] ?? null) === null) {
            throw ValidationException::withMessages(['fields' => [__('dms.classification.errors.fields_need_type')]]);
        }

        $fields = $this->fields($data);
        $given = array_values((array) ($data['references'] ?? []));
        $references = $given === [] ? ['kept' => [], 'dropped' => 0] : $this->references->check(isset($data['document_type_id']) ? (int) $data['document_type_id'] : null, $text, $given);
        $mentioned = array_values((array) ($data['relations'] ?? []));
        $relations = $mentioned === [] ? ['kept' => [], 'dropped' => 0] : $this->references->checkRelations(isset($data['document_type_id']) ? (int) $data['document_type_id'] : null, $text, $mentioned);

        DB::transaction(function () use ($request, $client, $item, $data, $fields, $given, $references, $mentioned, $relations) {
            $locked = InboxItem::query()->lockForUpdate()->findOrFail($item->id);
            abort_unless($locked->status === InboxItemStatus::New, 409, 'Only new incoming items take suggestions.');

            InboxItemExternalSuggestion::query()->updateOrCreate(
                ['inbox_item_id' => $locked->id, 'api_client_id' => $client->id],
                ['document_type_id' => $data['document_type_id'] ?? null, 'department_id' => $data['department_id'] ?? null, 'fields' => $fields === [] ? null : $fields,
                    'confidence' => $data['confidence'] ?? null, 'reason' => isset($data['reason']) ? self::plain((string) $data['reason']) : null, 'truncated' => (bool) ($data['truncated'] ?? false),
                    'dropped' => ($data['dropped'] ?? []) === [] ? null : $data['dropped'], 'summary' => Summary::clean(isset($data['summary']) ? (string) $data['summary'] : null, stripTags: true),
                    'references' => $references['kept'] === [] ? null : $references['kept'], 'relations' => $relations['kept'] === [] ? null : $relations['kept']],
            );
            $this->audit->recordInbox($request, AuditEventType::InboxModuleSuggestionSet, $locked, ['document_type_id' => $data['document_type_id'] ?? null, 'department_id' => $data['department_id'] ?? null, 'fields' => count($fields), 'summary' => Summary::clean(isset($data['summary']) ? (string) $data['summary'] : null, stripTags: true) !== null,
                ...($given === [] ? [] : ['references' => count($references['kept']), 'references_dropped' => $references['dropped']]),
                ...($mentioned === [] ? [] : ['relations' => count($relations['kept']), 'relations_dropped' => $relations['dropped']]),
                ...((bool) ($data['truncated'] ?? false) ? ['truncated' => true] : [])]);
        });

        ClassifyInboxItem::dispatch($item->id, false)->afterCommit();

        return response()->json(['data' => ['inbox_item_id' => $item->id, 'document_type_id' => $data['document_type_id'] ?? null, 'department_id' => $data['department_id'] ?? null, 'fields' => array_map(fn (array $f) => $f['value'], $fields),
            ...($mentioned === [] ? [] : ['relations' => ['kept' => count($relations['kept']), 'dropped' => $relations['dropped']]])]]);
    }

    public function destroy(Request $request, int $id): Response
    {
        $client = ClientContext::of($request);
        $item = $this->item($id);

        $deleted = DB::transaction(function () use ($request, $client, $item) {
            $count = InboxItemExternalSuggestion::query()->where('inbox_item_id', $item->id)->where('api_client_id', $client->id)->delete();
            if ($count > 0) {
                $this->audit->recordInbox($request, AuditEventType::InboxModuleSuggestionDeleted, $item);
            }

            return $count;
        });

        if ($deleted > 0) {
            ClassifyInboxItem::dispatch($item->id, false)->afterCommit();
        }

        return response()->noContent();
    }

    private function item(int $id): InboxItem
    {
        $item = InboxItem::query()->findOrFail($id);

        if ($item->status !== InboxItemStatus::New) {
            throw new ExtApiException(409, 'item_not_new', 'Only new incoming items take suggestions.');
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array{value: mixed, evidence: string}>
     */
    private function fields(array $data): array
    {
        $given = (array) ($data['fields'] ?? []);

        if ($given === []) {
            return [];
        }

        $type = DocumentType::query()->findOrFail((int) $data['document_type_id']);
        $schema = new MetadataSchema($type->fieldsAtVersion($type->version)->get());
        $metadata = [];
        $errors = [];

        foreach ($given as $index => $field) {
            $metadata[(string) $field['key']] = $field['value'];
        }

        $allowed = array_map(fn (string $key) => substr($key, 9), array_filter(array_keys($schema->rules()), fn (string $key) => substr_count($key, '.') === 1));
        foreach (array_keys($metadata) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors["fields.$key"] = [__('dms.classification.errors.unknown_field')];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $rules = array_filter($schema->rules(), fn (string $attribute) => in_array(explode('.', $attribute)[1] ?? '', array_keys($metadata), true), ARRAY_FILTER_USE_KEY);
        $rules = array_map(fn (array $r) => array_map(fn ($rule) => $rule === 'required' ? 'nullable' : $rule, $r), $rules);
        $validator = Validator::make(['metadata' => $metadata], $rules, [], $schema->attributes());

        if ($validator->fails()) {
            throw ValidationException::withMessages(collect($validator->errors()->messages())->mapWithKeys(fn ($messages, $key) => [str_replace('metadata.', 'fields.', (string) $key) => $messages])->all());
        }

        $normalized = $schema->normalize($metadata);
        $evidence = array_column($given, 'evidence', 'key');
        $confidence = array_column($given, 'confidence', 'key');

        return collect($normalized)->map(fn ($value, $key) => ['value' => $value, 'evidence' => (string) ($evidence[$key] ?? ''), 'confidence' => $confidence[$key] ?? null])->all();
    }
}
