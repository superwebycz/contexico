<?php

namespace App\Storage;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class StorageUnavailableException extends RuntimeException
{
    protected const MESSAGE = 'File storage is unavailable.';

    protected const STATUS = 503;

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(static::MESSAGE, static::STATUS, $previous);
    }

    /**
     * The web answer; the external API renders its own envelope (ExtApiErrors), so its requests get null here
     * (milestone 29, T3): Laravel renders the exception before the registered callbacks.
     */
    public function render(?Request $request = null): ?JsonResponse
    {
        if ($request?->is('api/ext/*')) {
            return null;
        }

        return response()->json(['message' => $this->getMessage()], 503);
    }
}
