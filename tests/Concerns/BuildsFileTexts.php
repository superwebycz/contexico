<?php

namespace Tests\Concerns;

use App\Enums\ExtractionStatus;
use App\Extraction\FileTextProcessor;
use App\Extraction\TextExtractor;
use App\Jobs\ExtractFileText;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\FakeTextExtractor;

trait BuildsFileTexts
{
    protected function storedFile(Document $document, string $content = 'content', string $mime = 'application/pdf', string $name = 'priloha.pdf'): DocumentFile
    {
        $key = substr((string) Str::uuid(), 0, 2).'/'.Str::uuid();
        Storage::disk('documents')->put($key, $content);

        $file = new DocumentFile([
            'original_name' => $name,
            'storage_key' => $key,
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'mime_type' => $mime,
            'uploaded_by' => $document->created_by,
        ]);
        $file->forceFill(['document_id' => $document->id])->save();

        return $file;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function textFor(DocumentFile $file, array $attributes = []): DocumentFileText
    {
        return DocumentFileText::query()->create($attributes + [
            'document_file_id' => $file->id,
            'status' => ExtractionStatus::Pending,
            'attempts' => 0,
            'content_truncated' => false,
        ]);
    }

    /**
     * Attachment with already extracted text, as the search sees it.
     */
    protected function indexedFile(Document $document, ?string $content, string $name = 'priloha.pdf', ExtractionStatus $status = ExtractionStatus::Done): DocumentFile
    {
        $file = $this->storedFile($document, 'binary', 'application/pdf', $name);
        $this->textFor($file, ['status' => $status, 'content' => $content, 'method' => 'text_layer', 'pages' => 1, 'attempts' => 1]);

        return $file;
    }

    protected function fakeExtractor(?FakeTextExtractor $fake = null): FakeTextExtractor
    {
        $fake ??= new FakeTextExtractor;
        $this->app->instance(TextExtractor::class, $fake);

        return $fake;
    }

    protected function runExtraction(DocumentFile|int $file): void
    {
        (new ExtractFileText($file instanceof DocumentFile ? $file->id : $file))->handle($this->app->make(FileTextProcessor::class));
    }

    protected function textOf(DocumentFile $file): DocumentFileText
    {
        return DocumentFileText::query()->where('document_file_id', $file->id)->sole();
    }
}
