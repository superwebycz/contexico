<?php

namespace App\Extraction;

use App\Enums\ExtractionError;
use App\Storage\DocumentStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Common core of text extraction for attachments (milestone 5) and incoming items (milestone 7): copies
 * the stored file into a random temporary directory that is always removed, runs the extractor and
 * normalizes the text with the same limits.
 */
class StoredFileExtraction
{
    public function __construct(
        private readonly TextExtractor $extractor,
        private readonly DocumentStorage $storage,
        private readonly TextNormalizer $normalizer,
    ) {}

    /**
     * @return array{result: ExtractionResult, content: string|null, truncated: bool}
     *
     * @throws ExtractionException
     */
    public function extract(string $storageKey, string $mimeType): array
    {
        if (! $this->extractor->supports($mimeType)) {
            throw new ExtractionException(ExtractionError::UnsupportedType);
        }

        $directory = rtrim((string) config('contexico.extraction.temp_dir'), '/').'/'.Str::uuid();
        File::ensureDirectoryExists($directory, 0700);

        try {
            $local = $directory.'/'.bin2hex(random_bytes(8));
            $source = $this->storage->readStream($storageKey);
            $target = fopen($local, 'wb');

            if ($target === false) {
                throw new ExtractionException(ExtractionError::Unexpected);
            }

            stream_copy_to_stream($source, $target);
            fclose($target);
            fclose($source);

            $result = $this->extractor->extract($local, $mimeType);
        } finally {
            File::deleteDirectory($directory);
        }

        [$content, $truncated] = $this->normalizer->normalize($result->text, (int) config('contexico.extraction.max_text_bytes'));

        return ['result' => $result, 'content' => $content, 'truncated' => $truncated || $result->truncated];
    }
}
