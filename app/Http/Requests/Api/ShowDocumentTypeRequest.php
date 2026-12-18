<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentAccess;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;

class ShowDocumentTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $type = $this->route('documentType');
        $user = $this->user();
        if ($type instanceof DocumentType && ! ($user instanceof User && app(DocumentAccess::class)->showsType($user, $type->id))) {
            throw (new ModelNotFoundException)->setModel(DocumentType::class, [$type->id]);
        }

        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['version' => ['nullable', 'integer', 'min:1']];
    }
}
