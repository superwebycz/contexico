<?php

namespace App\Http\Controllers\Ext;

use App\Classification\RuleSuggestionSummary;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\ExtApi\ClientContext;
use App\ExtApi\Cursor;
use App\ExtApi\ExtApiException;
use App\ExtApi\InboxExclusions;
use App\Extraction\InboxTextProcessor;
use App\Http\Controllers\Controller;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\InboxItemText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * New incoming items for modules: inbox:read without content and without paths; inbox:text the extracted text.
 */
class InboxController extends Controller
{
    public function __construct(private readonly InboxTextProcessor $texts, private readonly RuleSuggestionSummary $rules, private readonly InboxExclusions $exclusions) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.ext_api.page_max')],
            'cursor' => ['nullable', 'string', 'max:40'],
        ]);
        $limit = (int) ($data['limit'] ?? config('contexico.ext_api.page_default'));
        $before = Cursor::decode($data['cursor'] ?? null);

        $items = InboxItem::query()->where('status', InboxItemStatus::New->value)
            ->when($before !== null, fn (Builder $q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit($limit + 1)->get();
        $page = $items->take($limit);
        $statuses = InboxItemText::query()->whereIn('inbox_item_id', $page->pluck('id'))->pluck('status', 'inbox_item_id');
        $last = $page->last();

        return response()->json([
            'data' => $page->map(fn (InboxItem $item) => self::present($item, $statuses[$item->id] ?? null))->values(),
            'next_cursor' => $items->count() > $limit && $last !== null ? Cursor::encode($last->id) : null,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $item = InboxItem::query()->where('status', InboxItemStatus::New->value)->findOrFail($id);
        $summary = InboxItemExternalSuggestion::query()->where('inbox_item_id', $item->id)->where('api_client_id', ClientContext::of($request)->id)->value('summary');
        $text = $this->texts->text($item);
        $winner = $this->rules->winner($item, $text);
        $refusal = $this->exclusions->refusalFor(ClientContext::module($request), $winner);

        return response()->json(['data' => [...self::present($item, $this->texts->status($item)), 'rule_suggestion' => $this->rules->for($item, $refusal === null ? $text : null, $winner), 'summary' => is_string($summary) ? $summary : null]]);
    }

    public function text(Request $request, int $id): JsonResponse
    {
        $item = InboxItem::query()->where('status', InboxItemStatus::New->value)->findOrFail($id);
        $text = $this->texts->text($item);

        if ($text === null) {
            throw new ExtApiException(409, 'text_not_ready', 'The text of the item is not ready.');
        }

        $refusal = $this->exclusions->refusal(ClientContext::module($request), $item, $text);
        if ($refusal !== null) {
            throw new ExtApiException(403, $refusal, InboxExclusions::MESSAGES[$refusal]);
        }

        return response()->json(['data' => ['inbox_item_id' => $item->id, 'text' => $text]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(InboxItem $item, ExtractionStatus|string|null $status): array
    {
        return [
            'id' => $item->id,
            'name' => $item->original_name,
            'size' => $item->size_bytes,
            'mime_type' => $item->mime_type,
            'status' => $item->status->value,
            'text_status' => $status instanceof ExtractionStatus ? $status->value : $status,
            'received_at' => $item->created_at?->toJSON(),
            'source' => ['kind' => $item->source_kind === InboxItem::SOURCE_MAIL ? InboxItem::SOURCE_MAIL : InboxItem::SOURCE_FOLDER],
        ];
    }
}
