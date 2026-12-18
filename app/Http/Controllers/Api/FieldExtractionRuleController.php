<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\FieldExtractionRulesRequest;
use App\Models\DocumentType;
use App\Models\FieldExtractionRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Rules for finding field values of a document type. They are not part of the type version: replacing
 * them never creates a new version and never changes the field schema.
 */
class FieldExtractionRuleController extends Controller
{
    public function __construct(private readonly AuditLog $audit) {}

    public function show(DocumentType $documentType): JsonResponse
    {
        return $this->rules($documentType);
    }

    public function update(FieldExtractionRulesRequest $request, DocumentType $documentType): JsonResponse
    {
        DB::transaction(function () use ($request, $documentType) {
            DocumentType::query()->lockForUpdate()->findOrFail($documentType->id);
            FieldExtractionRule::query()->where('document_type_id', $documentType->id)->delete();

            foreach ($request->extractionRules() as $index => $rule) {
                (new FieldExtractionRule)->forceFill(['document_type_id' => $documentType->id, 'priority' => $index + 1, ...$rule])->save();
            }

            $this->audit->recordClassification($request, AuditEventType::ExtractionRulesUpdated, $documentType->id, ['document_type_id' => $documentType->id, 'count' => count($request->extractionRules())]);
        });

        return $this->rules($documentType);
    }

    private function rules(DocumentType $type): JsonResponse
    {
        $keys = $type->fieldsAtVersion($type->version)->pluck('key')->all();
        $rules = FieldExtractionRule::query()->where('document_type_id', $type->id)->orderBy('priority')->orderBy('id')->get();

        return response()->json(['data' => [
            'document_type_id' => $type->id,
            'version' => $type->version,
            'rules' => $rules->map(fn (FieldExtractionRule $rule) => [
                'id' => $rule->id,
                'field_key' => $rule->field_key,
                'method' => $rule->method->value,
                'labels' => $rule->labels,
                'read' => $rule->read?->value,
                'occurrence' => $rule->occurrence,
                'scope_after' => $rule->scope_after,
                'scope_before' => $rule->scope_before,
                'pattern' => $rule->pattern,
                'priority' => $rule->priority,
                'field_missing' => ! in_array($rule->field_key, $keys, true),
                'last_error' => $rule->last_error,
            ])->values(),
        ]]);
    }
}
