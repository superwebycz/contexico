<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Documents\TypeWords;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Jobs\RecomputeTypeLinks;
use App\Models\DocumentType;
use App\Models\Module;
use App\Modules\ModuleCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;

/**
 * Administrace → Typy dokumentů, Propojení (milestone 18, part C), administrator only: the recommended settings of the
 * recognised types (shown first, saved only on confirmation) and the explicit recomputation of a type's existing
 * documents in the queue. Milestone 19, part B1: the modules that propose words and labels for a type, and their
 * proposals — returned to the form, saved only when the administrator saves the Propojení.
 */
class LinkingController extends Controller
{
    public function __construct(private readonly LinkingSettings $settings, private readonly DocumentLinks $links, private readonly AuditLog $audit, private readonly TypeWords $words) {}

    public function recommended(): JsonResponse
    {
        return response()->json(['data' => $this->recommendations()]);
    }

    public function apply(Request $request): JsonResponse
    {
        $request->validate([
            'type_ids' => ['required', 'array', 'min:1', 'max:100'],
            'type_ids.*' => ['numeric', 'integer', 'distinct', Rule::exists('document_types', 'id')],
        ]);
        $chosen = array_map('intval', (array) $request->input('type_ids'));

        DB::transaction(function () use ($request, $chosen) {
            $types = DocumentType::query()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'code', 'version']);
            foreach ($types->whereIn('id', $chosen) as $type) {
                $recommendation = $this->settings->recommend($type, $types);
                if ($recommendation !== null) {
                    $this->settings->save($request, $type, LinkingSettings::asSettings($recommendation));
                }
            }
        });

        return response()->json(['data' => $this->recommendations()]);
    }

    public function recompute(Request $request, DocumentType $documentType): JsonResponse
    {
        $count = $this->links->countOfType($documentType->id);
        RecomputeTypeLinks::dispatch($documentType->id);
        $this->audit->recordDocumentType($request, AuditEventType::DocumentTypeLinksRecomputeRequested, $documentType, ['name' => $documentType->name, 'count' => $count]);

        return response()->json(['data' => ['queued' => true, 'documents' => $count]], 202);
    }

    /**
     * Active modules that offer proposals of words with the switch on (none = no button).
     */
    public function wordModules(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (Module $module) => ['slug' => $module->slug, 'name' => $module->displayName()], ModuleCapabilities::offering(ModuleCapabilities::LINKING_WORDS))]);
    }

    /**
     * Proposals of search words and labels from the chosen module for the form as it is now (unsaved); nothing is saved.
     */
    public function words(Request $request, DocumentType $documentType): JsonResponse
    {
        $data = $request->validate([
            'module' => ['required', 'string', 'max:40'],
            'linking' => ['sometimes', 'nullable', 'array'],
            'linking.search_words' => ['sometimes', 'array', 'max:100'],
            'linking.search_words.*' => ['nullable', 'string', 'max:200'],
            'linking.own_labels' => ['sometimes', 'array', 'max:100'],
            'linking.own_labels.*' => ['nullable', 'string', 'max:200'],
            'linking.targets' => ['sometimes', 'array', 'max:20'],
            'linking.targets.*' => ['array'],
            'linking.targets.*.target_type_id' => ['nullable', 'integer', Rule::exists('document_types', 'id')],
            'linking.targets.*.labels' => ['sometimes', 'array', 'max:100'],
            'linking.targets.*.labels.*' => ['nullable', 'string', 'max:200'],
        ]);
        $module = collect(ModuleCapabilities::offering(ModuleCapabilities::LINKING_WORDS))->firstWhere('slug', $data['module']);
        if (! $module instanceof Module) {
            return self::wordsError('unsupported', null, 422);
        }

        /** @var array{search_words?: array<int, string|null>, own_labels?: array<int, string|null>, targets?: array<int, array{target_type_id?: int|null, labels?: array<int, string|null>}>}|null $current */
        $current = $data['linking'] ?? null;
        $answer = $this->words->propose($module, $documentType, $current);
        if (! $answer['ok']) {
            return self::wordsError($answer['error'], $answer['message'], in_array($answer['error'], ['unsupported', 'insecure_remote', 'request_too_large'], true) ? 422 : 502);
        }

        return response()->json(['data' => ['module' => ['slug' => $module->slug, 'name' => $module->displayName()], ...$answer['data']]]);
    }

    private static function wordsError(string $code, ?string $detail, int $status): JsonResponse
    {
        $message = match (true) {
            $code === 'insecure_remote' => __('dms.modules.insecure_remote'),
            Lang::has('dms.document_types.linking.words_errors.'.$code) => __('dms.document_types.linking.words_errors.'.$code, ['seconds' => (int) config('contexico.modules.linking_words_timeout_seconds')]),
            default => __('dms.modules.client_errors.'.$code),
        };

        return response()->json(['error' => ['code' => $code, 'message' => $code !== 'module_error' || $detail === null || $detail === '' ? $message : $message.' '.$detail]], $status);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recommendations(): array
    {
        $types = DocumentType::query()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'code', 'version', 'color', 'icon']);
        $rows = [];
        foreach ($types as $type) {
            $recommendation = $this->settings->recommend($type, $types);
            if ($recommendation !== null) {
                $rows[] = [
                    'document_type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon],
                    'configured' => $this->settings->present($type) !== null,
                    'recommendation' => $recommendation,
                ];
            }
        }

        return $rows;
    }
}
