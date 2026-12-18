<?php

namespace App\Documents;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A statement of the Dokumenty list with a filter of a field ran out of its time (ListStatementCap): 503 filter_timeout
 * in the shape of the web API errors, in the language of the user.
 */
class FilterTimeoutException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'filter_timeout', 'message' => __('dms.documents.filters.errors.timeout')]], 503);
    }
}
