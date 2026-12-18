<?php

namespace App\Http\Controllers\Ext;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\DocumentTypeLinkTarget;
use Illuminate\Http\JsonResponse;

class CatalogController extends Controller
{
    public function documentTypes(): JsonResponse
    {
        $types = DocumentType::query()->where('active', true)->orderBy('name')->orderBy('id')->get();
        $codes = $types->pluck('code', 'id');
        $targets = [];
        foreach (DocumentTypeLinkTarget::query()->whereIn('document_type_id', $types->pluck('id'))->orderBy('id')->get(['document_type_id', 'target_type_id']) as $target) {
            if (isset($codes[$target->target_type_id])) {
                $targets[$target->document_type_id][] = (string) $codes[$target->target_type_id];
            }
        }

        return response()->json(['data' => $types->map(fn (DocumentType $type) => [
            'id' => $type->id,
            'name' => $type->name,
            'code' => $type->code,
            'version' => $type->version,
            'fields' => $type->fieldsAtVersion($type->version)->get()->map(fn (DocumentTypeField $field) => [
                'key' => $field->key,
                'name' => $field->name,
                'data_type' => $field->data_type->value,
                'required' => $field->required,
                'options' => $field->options,
            ])->values(),
            'linking' => $targets[$type->id] ?? [],
        ])->values()]);
    }

    public function departments(): JsonResponse
    {
        return response()->json(['data' => Department::query()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name])->values()]);
    }
}
