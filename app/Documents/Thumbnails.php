<?php

namespace App\Documents;

use App\Extraction\ExtractionException;
use App\Extraction\ToolRunner;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use App\Storage\ThumbnailStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Thumbnails of the first page of attachments and incoming items (milestone 17, part F). A PDF is rendered with
 * pdftoppm, a PNG or JPEG image is scaled with ImageMagick convert; both run with an argument array (never a shell),
 * a time limit and a cap of their memory (prlimit, THUMBNAILS_MEMORY_MB; convert also gets its own -limit values).
 * Other types (text, Office) get no thumbnail: the interface shows a file icon. A missing tool, a failure or
 * THUMBNAILS_ENABLED=false only mean "no thumbnail", never an error for the user; a failed new attempt keeps an
 * existing thumbnail.
 * Thumbnails live on their own private disk (storage/app/thumbnails) and are served only through routes that check
 * the visibility of the document or incoming item.
 */
class Thumbnails
{
    public const MIME_TYPES = ['application/pdf', 'image/png', 'image/jpeg'];

    public function __construct(private readonly DocumentStorage $storage, private readonly ThumbnailStorage $thumbnails) {}

    public static function enabled(): bool
    {
        return (bool) config('contexico.thumbnails.enabled');
    }

    public static function supports(?string $mimeType): bool
    {
        return in_array($mimeType, self::MIME_TYPES, true);
    }

    public function forFile(DocumentFile $file): bool
    {
        if ($file->isRemoved()) {
            return false;
        }
        $path = $this->generate($file->storage_key, $file->mime_type, 'files/'.$file->id.'.png');
        if ($path === false) {
            $this->forgetLost($file);

            return false;
        }
        $saved = DB::transaction(function () use ($file, $path) {
            $active = DocumentFile::query()->whereKey($file->id)->whereNull('removed_at')->lockForUpdate()->exists();
            if ($active) {
                $file->forceFill(['thumbnail' => $path])->save();
            }

            return $active;
        });
        if (! $saved) {
            $this->delete($path);

            return false;
        }

        return $path !== null;
    }

    public function forInboxItem(InboxItem $item): bool
    {
        if ($item->storage_key === null) {
            return false;
        }
        $path = $this->generate($item->storage_key, $item->mime_type, 'inbox/'.$item->id.'.png');
        if ($path === false) {
            $this->forgetLost($item);

            return false;
        }
        $item->forceFill(['thumbnail' => $path])->save();

        return $path !== null;
    }

    /**
     * Whether the stored thumbnail is really on the disk (the command renders lost ones again).
     */
    public function exists(?string $path): bool
    {
        return $path !== null && $this->thumbnails->exists($path);
    }

    /**
     * The PNG of a thumbnail, or null when there is none (never generated, failed or deleted from the disk).
     */
    public function read(?string $path): ?string
    {
        return $path === null || ! self::enabled() ? null : $this->thumbnails->get($path);
    }

    public function delete(?string $path): void
    {
        if ($path !== null) {
            rescue(fn () => $this->thumbnails->delete($path), report: false);
        }
    }

    /**
     * After a failed attempt the existing thumbnail stays, unless its image is gone from the disk.
     */
    private function forgetLost(DocumentFile|InboxItem $model): void
    {
        if ($model->thumbnail !== null && ! $this->exists($model->thumbnail)) {
            $model->forceFill(['thumbnail' => null])->save();
        }
    }

    /**
     * Renders the thumbnail of a stored file into the thumbnails disk and returns its path; null when the type gets
     * no thumbnail (an old one is deleted), false when rendering failed.
     */
    private function generate(string $storageKey, ?string $mimeType, string $target): string|false|null
    {
        if (! self::enabled() || ! self::supports($mimeType)) {
            $this->delete($target);

            return null;
        }

        $directory = rtrim((string) config('contexico.extraction.temp_dir'), '/').'/thumbnail-'.Str::uuid();
        File::ensureDirectoryExists($directory, 0700);

        try {
            $input = $directory.'/source';
            $source = $this->storage->readStream($storageKey);
            $copy = fopen($input, 'wb');
            if ($copy === false) {
                return false;
            }
            stream_copy_to_stream($source, $copy);
            fclose($copy);
            fclose($source);

            $output = $mimeType === 'application/pdf' ? $this->fromPdf($input, $directory) : $this->fromImage($input, (string) $mimeType, $directory);
            if ($output === null || ! is_file($output) || @getimagesize($output) === false) {
                return false;
            }
            $this->thumbnails->put($target, (string) file_get_contents($output));

            return $target;
        } catch (ExtractionException|StorageUnavailableException) {
            return false;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * @throws ExtractionException
     */
    private function fromPdf(string $input, string $directory): ?string
    {
        $prefix = $directory.'/page';
        $result = $this->runner()->run((string) config('contexico.extraction.pdftoppm'), [
            '-png', '-f', '1', '-l', '1', '-singlefile', '-scale-to', (string) config('contexico.thumbnails.height'), $input, $prefix,
        ]);

        return $result['exit'] === 0 ? $prefix.'.png' : null;
    }

    /**
     * @throws ExtractionException
     */
    private function fromImage(string $input, string $mimeType, string $directory): ?string
    {
        $size = @getimagesize($input);
        if ($size === false || (int) config('contexico.extraction.ocr_max_pixels') < $size[0] * $size[1]) {
            return null;
        }
        $output = $directory.'/thumbnail.png';
        $format = $mimeType === 'image/png' ? 'png' : 'jpeg';
        $box = config('contexico.thumbnails.width').'x'.config('contexico.thumbnails.height');
        $result = $this->runner()->run((string) config('contexico.thumbnails.convert'), [
            '-limit', 'memory', '128MiB', '-limit', 'map', '256MiB', '-limit', 'time', (string) config('contexico.thumbnails.timeout'),
            $format.':'.$input.'[0]', '-auto-orient', '-thumbnail', $box.'>', '-strip', 'png:'.$output,
        ]);

        return $result['exit'] === 0 ? $output : null;
    }

    private function runner(): ToolRunner
    {
        return new ToolRunner((int) config('contexico.thumbnails.timeout'), max(0, (int) config('contexico.thumbnails.memory_mb')) * 1024 * 1024, (int) config('contexico.thumbnails.nice'), (int) config('contexico.extraction.threads'));
    }
}
