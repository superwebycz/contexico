<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditFeed;
use App\Audit\AuditPresenter;
use App\Audit\DocumentAuditTrail;
use App\Documents\DocumentAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AuditListRequest;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only views of the audit log (P-16): the administrator's overview and detail, the history of a
 * document for whoever sees it, and the dashboard activity. Nothing here changes or deletes an event.
 */
class AuditController extends Controller
{
    public function __construct(private readonly AuditFeed $feed, private readonly AuditPresenter $presenter, private readonly DocumentAccess $access) {}

    public function index(AuditListRequest $request): JsonResponse
    {
        $page = $this->feed->page($request->filters(), (int) ($request->validated('limit') ?? config('contexico.audit.page_default')), $request->validated('cursor'));

        return response()->json(['data' => $this->presenter->present($page['events']), 'next_cursor' => $page['next_cursor']]);
    }

    public function show(AuditEvent $auditEvent): JsonResponse
    {
        return response()->json(['data' => $this->presenter->present(collect([$auditEvent]), details: true)[0]]);
    }

    public function history(Request $request, Document $document): JsonResponse
    {
        $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.audit.page_max')],
            'cursor' => ['nullable', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail) {
                if (AuditFeed::decodeCursor((string) $value) === null) {
                    $fail(__('dms.audit.errors.cursor'));
                }
            }],
        ]);
        $user = $request->user();
        $page = $this->feed->history($document, (int) ($request->input('limit') ?? config('contexico.audit.history_default')), $request->input('cursor'), $user instanceof User ? $user : null);

        return response()->json(['data' => $this->presenter->present($page['events'], visibleDocumentIds: [$document->id]), 'next_cursor' => $page['next_cursor']]);
    }

    /**
     * The administrator's audit of one document: details, IP and every value change.
     */
    public function document(Request $request, Document $document, DocumentAuditTrail $trail): JsonResponse
    {
        $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.audit.page_max')],
            'cursor' => ['nullable', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail) {
                if (AuditFeed::decodeCursor((string) $value) === null) {
                    $fail(__('dms.audit.errors.cursor'));
                }
            }],
        ]);

        return response()->json($trail->page($document, (int) ($request->input('limit') ?? config('contexico.audit.page_default')), $request->input('cursor')));
    }

    public function activity(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $events = $this->feed->activity($user, (int) config('contexico.audit.activity'));
        $visible = $user->isAdmin() ? null : $this->access->visibleTo(Document::query(), $user)->whereIn('id', $events->where('subject_type', 'document')->pluck('subject_id'))->pluck('id')->all();

        return response()->json(['data' => $this->presenter->present($events, visibleDocumentIds: $visible)]);
    }
}
