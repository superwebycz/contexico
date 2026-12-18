<?php

namespace App\Http\Controllers\Api;

use App\Documents\Thumbnails;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use Illuminate\Http\Response;

/**
 * Thumbnails of the first page (milestone 17, part F). The route bindings already choose the document through
 * DocumentAccess::visibleTo (P-23) and the incoming item through its own visibility, so a foreign or missing document
 * gets the same 404 as one without a thumbnail. The image comes only from the path stored for the file, never from
 * the request.
 */
class ThumbnailController extends Controller
{
    public function __construct(private readonly Thumbnails $thumbnails) {}

    /**
     * The thumbnail of the document: that of its first active attachment. The same address shows another image when
     * the first attachment is removed, so the browser always asks again; the lists use the address of the file.
     */
    public function document(Document $document): Response
    {
        return $this->image(DocumentFile::query()->where('document_id', $document->id)->whereNull('removed_at')->orderBy('id')->value('thumbnail'), 'private, no-cache');
    }

    public function file(Document $document, DocumentFile $file): Response
    {
        abort_if($file->isRemoved(), 404);

        return $this->image($file->thumbnail);
    }

    public function inbox(InboxItem $inboxItem): Response
    {
        return $this->image($inboxItem->thumbnail);
    }

    private function image(mixed $path, string $cache = 'private, max-age=300'): Response
    {
        $png = $this->thumbnails->read(is_string($path) ? $path : null);
        abort_if($png === null, 404);

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => $cache,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
