<?php

namespace App\Http\Controllers\Api;

use App\Documents\FilterAssistant;
use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleCapabilities;
use App\Reports\TimeBuckets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/documents/filter-assistant (milestone 23, part C2): filters of the Dokumenty list proposed from a question of
 * the user by the first module (by name) that offers the filter assistant with the switch on, for every user of the list.
 * The question goes in the body, never in the address, and is neither stored, logged nor audited (P-18). The proposal
 * opens nothing: the page applies it only on the user's click, through the same GET /api/documents as a filter set by
 * hand. An error of the module is explained by its code only, never by its message (it may quote the question).
 */
class FilterAssistantController extends Controller
{
    /**
     * Codes the user can correct or that are no error of the module (422); the others are 502.
     */
    private const UNPROCESSABLE = ['unsupported', 'request_too_large', 'invalid_question', 'insecure_remote'];

    public function __construct(private readonly FilterAssistant $assistant) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        /** @var array{question: string, group_id?: int|string|null, document_type_id?: int|string|null, tz?: string|null} $data */
        $data = $request->validate([
            'question' => ['required', 'string', 'max:300'],
            'group_id' => ['nullable', 'integer', 'min:1'],
            'document_type_id' => ['nullable', 'integer', 'min:1'],
            'tz' => ['nullable', 'string', 'max:64'],
        ]);
        $zone = $data['tz'] ?? 'UTC';
        if (! TimeBuckets::validZone($zone)) {
            throw ValidationException::withMessages(['tz' => __('dms.documents.filters.errors.invalid_zone')]);
        }

        $module = ModuleCapabilities::offering(ModuleCapabilities::FILTER_ASSISTANT)[0] ?? null;
        if (! $module instanceof Module) {
            return self::error('unsupported');
        }
        $types = $this->assistant->types($user, isset($data['group_id']) ? (int) $data['group_id'] : null, isset($data['document_type_id']) ? (int) $data['document_type_id'] : null);
        $answer = $this->assistant->propose($module, $user, $data['question'], $types, $zone);
        if (! $answer['ok']) {
            return self::error($answer['error']);
        }
        $proposal = $answer['data'];

        return response()->json(['data' => [
            'params' => $proposal['params'] === [] ? (object) [] : $proposal['params'],
            'partner' => $proposal['partner'],
            'dropped' => $proposal['dropped'],
            'module' => ['slug' => $module->slug, 'name' => $module->displayName()],
        ]]);
    }

    /**
     * The text of the core for the code (the table of part C2); no detail of the module is ever added.
     */
    private static function error(string $code): JsonResponse
    {
        $known = $code === 'insecure_remote' || Lang::has('dms.documents.assistant.errors.'.$code) || Lang::has('dms.modules.client_errors.'.$code);
        $code = $known ? $code : 'module_error';
        $message = match (true) {
            $code === 'insecure_remote' => __('dms.modules.insecure_remote'),
            Lang::has('dms.documents.assistant.errors.'.$code) => __('dms.documents.assistant.errors.'.$code),
            default => __('dms.modules.client_errors.'.$code),
        };

        return response()->json(['error' => ['code' => $code, 'message' => $message]], in_array($code, self::UNPROCESSABLE, true) ? 422 : 502);
    }
}
