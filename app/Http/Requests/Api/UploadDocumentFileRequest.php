<?php

namespace App\Http\Requests\Api;

use App\Documents\FileInspector;
use App\Documents\FileName;
use App\Documents\FileTypes;
use App\Models\Document;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadDocumentFileRequest extends FormRequest
{
    private ?string $mimeType = null;

    public function authorize(): bool
    {
        $document = $this->route('document');

        if (! $document instanceof Document || $this->user()?->can('update', $document) !== true) {
            return false;
        }

        abort_unless($document->isEditable(), 409, 'Only draft or rejected documents can be changed.');

        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.config('contexico.documents.max_file_size_kb')],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $file = $this->file('file');

            if (! $file instanceof UploadedFile || $validator->errors()->has('file')) {
                return;
            }

            $error = $this->fileError($file);

            if ($error !== null) {
                $validator->errors()->add('file', __('dms.validation.'.$error));
            }
        }];
    }

    public function uploadedFile(): UploadedFile
    {
        $file = $this->validated('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }

    public function originalName(): string
    {
        return FileName::sanitize($this->uploadedFile()->getClientOriginalName());
    }

    public function mimeType(): string
    {
        return $this->mimeType ??= FileTypes::detectMimeType($this->uploadedFile()->getPathname());
    }

    private function fileError(UploadedFile $file): ?string
    {
        $inspection = app(FileInspector::class)->inspect($file->getPathname(), $file->getClientOriginalName(), (int) $file->getSize());

        if ($inspection['error'] !== null) {
            return $inspection['error'];
        }

        $this->mimeType = $inspection['mime_type'];

        $document = $this->route('document');

        if ($document instanceof Document && $document->activeFiles()->count() >= (int) config('contexico.documents.max_files')) {
            return 'too_many_files';
        }

        return null;
    }
}
