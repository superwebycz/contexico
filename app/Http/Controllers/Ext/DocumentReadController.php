<?php

namespace App\Http\Controllers\Ext;

use App\ExtApi\Cursor;
use App\ExtApi\DocumentPresenter;
use App\Http\Controllers\Controller;
use App\Models\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Documents for modules with documents:read cover the whole system: a client is not a user and has no
 * per-user visibility, which is why the scope is marked high risk at activation.
 */
class DocumentReadController extends Controller
{
    private const RELATIONS = ['type:id,name,code', 'department:id,name', 'author:id,name'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type_id' => ['nullable', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'in_approval', 'approved', 'rejected'])],
            'created_after' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.ext_api.page_max')],
            'cursor' => ['nullable', 'string', 'max:40'],
        ]);
        $limit = (int) ($data['limit'] ?? config('contexico.ext_api.page_default'));
        $before = Cursor::decode($data['cursor'] ?? null);

        $documents = Document::query()->with(self::RELATIONS)
            ->when($data['type_id'] ?? null, fn (Builder $q, $id) => $q->where('document_type_id', (int) $id))
            ->when($data['department_id'] ?? null, fn (Builder $q, $id) => $q->where('department_id', (int) $id))
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($data['created_after'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '>', $date))
            ->when($before !== null, fn (Builder $q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit($limit + 1)->get();

        $page = $documents->take($limit);
        $last = $page->last();
        $next = $documents->count() > $limit && $last !== null ? Cursor::encode($last->id) : null;

        return response()->json(['data' => $page->map(DocumentPresenter::summary(...))->values(), 'next_cursor' => $next]);
    }

    public function show(int $id): JsonResponse
    {
        $document = Document::query()->with([...self::RELATIONS, 'activeFiles.text'])->findOrFail($id);

        return response()->json(['data' => DocumentPresenter::detail($document)]);
    }
}
