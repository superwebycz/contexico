<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentAssistant;
use App\Documents\DocumentAssistantText;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The document assistant of the detail of a document (milestone 25, part A3): POST /api/documents/{document}/summary-proposal
 * (the administrator or the author, DocumentPolicy::summary) and POST /api/documents/{document}/questions (whoever sees
 * the document). The document comes through the route binding (DocumentAccess::visibleTo): the order of the answers is
 * 429 (throttle:document-assistant runs before the binding), 404, 403, 422, 502. The question and the history go in the
 * body, never in the address, and are neither stored, logged nor audited; an error of the module is explained by its code
 * only, never by its message. A summary proposal saves nothing: PUT /api/documents/{document}/summary saves it on a click.
 */
class DocumentAssistantController extends Controller
{
    /**
     * Codes the user or the administrator can correct, or that are no error of the module (422); the others are 502.
     */
    private const UNPROCESSABLE = ['unsupported', 'excluded', 'no_text', 'text_pending', 'invalid_question', 'request_too_large', 'insecure_remote'];

    public function __construct(private readonly DocumentAssistant $assistant) {}

    public function summary(Request $request, Document $document): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($user->can('summary', $document), 403);

        return self::answer($this->assistant->summary($request, $user, $document));
    }

    public function question(Request $request, Document $document): JsonResponse
    {
        $user = $this->user($request);
        /** @var array{question: string, history?: list<array{question: string, answer: string|null}>|null} $data */
        $data = $request->validate([
            'question' => ['required', 'string', 'max:'.DocumentAssistant::MAX_QUESTION],
            'history' => ['nullable', 'array', 'list', 'max:'.DocumentAssistant::MAX_HISTORY],
            'history.*' => ['required', 'array:question,answer'],
            'history.*.question' => ['required', 'string', 'max:'.DocumentAssistant::MAX_QUESTION],
            'history.*.answer' => ['present', 'nullable', 'string', 'max:'.DocumentAssistant::MAX_HISTORY_ANSWER],
        ]);
        $question = DocumentAssistantText::clean($data['question']);
        if ($question === '') {
            throw ValidationException::withMessages(['question' => __('validation.required', ['attribute' => __('validation.attributes.question')])]);
        }
        $history = array_map(fn (array $exchange) => ['question' => DocumentAssistantText::clean($exchange['question']), 'answer' => DocumentAssistantText::clean($exchange['answer'] ?? '')], $data['history'] ?? []);
        Validator::make(['history' => $history], ['history.*.question' => ['required']])->validate();

        return self::answer($this->assistant->question($request, $user, $document, $question, $history));
    }

    /**
     * @param  array{ok: true, data: array<string, mixed>}|array{ok: false, error: string}  $result
     */
    private static function answer(array $result): JsonResponse
    {
        if ($result['ok']) {
            return response()->json(['data' => $result['data']]);
        }
        $code = $result['error'];

        return response()->json(['error' => ['code' => $code, 'message' => __('dms.documents.document_assistant.errors.'.$code)]], in_array($code, self::UNPROCESSABLE, true) ? 422 : 502);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
