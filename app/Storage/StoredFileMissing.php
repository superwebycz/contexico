<?php

namespace App\Storage;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The stored file of an attachment or an incoming item is gone while the storage itself works (milestone 29,
 * decision 4, refinement 6): 410 Gone with the code file_missing, because trying again does not help. A subclass of
 * the outage, so every existing catch of StorageUnavailableException still applies; never reported to the log (the
 * archive check and the indexing page report it).
 */
class StoredFileMissing extends StorageUnavailableException
{
    public const CODE = 'file_missing';

    protected const MESSAGE = 'The stored file is missing.';

    protected const STATUS = 410;

    /**
     * 410 with the code for the web; nothing for the external API, whose error callback renders its envelope.
     */
    public function render(?Request $request = null): ?JsonResponse
    {
        if ($request?->is('api/ext/*')) {
            return null;
        }

        return response()->json(['message' => $this->getMessage(), 'code' => self::CODE], 410);
    }
}
