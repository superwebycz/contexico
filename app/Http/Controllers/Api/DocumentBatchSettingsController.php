<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentBatchSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DocumentBatchSettingsRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * The limit of the bulk changes of documents for administrators (milestone 31, T14): read with its default and its
 * highest value, and changed; audited only on a real change. Everybody else reads the limit from the meta of
 * GET /api/document-batches (T10), never here.
 */
class DocumentBatchSettingsController extends Controller
{
    /**
     * The limit of the settings.
     */
    public function __construct(private readonly DocumentBatchSettings $settings) {}

    /**
     * The limit in effect, its default and its highest value.
     */
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->overview()]);
    }

    /**
     * Changes the limit and answers as show().
     */
    public function update(DocumentBatchSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $this->settings->setLimit($request, $user, $request->limit());

        return $this->show();
    }
}
