<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentLinks;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Propojit and Není to ono at a hint (milestone 19, part B2). The hint must be one the detail of the document shows the
 * user (a hint of another document answers 404 like a missing one), checked before the input (422); the candidate and
 * who may link come after it, in the controller.
 */
class HintCandidateRequest extends FormRequest
{
    public function authorize(DocumentLinks $links): bool
    {
        $document = $this->route('document');
        $user = $this->user();
        abort_unless($document instanceof Document && $user instanceof User && $links->shownHint($user, $document, (int) $this->route('hint')) !== null, 404);

        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['document_id' => ['required', 'numeric', 'integer', 'min:1']];
    }
}
