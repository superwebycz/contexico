<?php

namespace App\Http\Controllers\Api;

use App\Classification\FieldExtractor;
use App\Classification\RuleEngine;
use App\Classification\RuleSubject;
use App\Extraction\InboxTextProcessor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ClassificationTestRequest;
use App\Models\DocumentType;
use App\Models\InboxItem;
use Illuminate\Http\JsonResponse;

/**
 * "Try it" tool for the rule administration: evaluates every rule without changing statistics or
 * stored suggestions. The text preview is the only place where extracted text leaves the server
 * (admin only, incoming items only); a pasted sample text is never stored, logged or audited.
 */
class ClassificationTestController extends Controller
{
    public function __construct(private readonly RuleEngine $engine, private readonly FieldExtractor $fields, private readonly InboxTextProcessor $texts) {}

    public function __invoke(ClassificationTestRequest $request): JsonResponse
    {
        $item = $request->filled('inbox_item_id') ? InboxItem::query()->findOrFail($request->integer('inbox_item_id')) : null;
        $text = $item === null ? (string) $request->validated('text') : $this->texts->text($item);
        $filename = $item->original_name ?? (string) ($request->validated('filename') ?? '');
        $sample = fn (string $key): ?string => is_string($value = $request->validated($key)) ? $value : null;
        $evaluation = $this->engine->evaluate($item === null ? RuleSubject::fromSample($filename, $text, $sample('sender'), $sample('subject'), $sample('mailbox')) : RuleSubject::fromItem($item, $text));
        $type = $request->filled('document_type_id') ? DocumentType::query()->findOrFail($request->integer('document_type_id')) : $evaluation['winner']?->documentType;
        $fields = $type === null ? collect() : $type->fieldsAtVersion($type->version)->get()->keyBy('key');

        return response()->json(['data' => [
            'winner' => $evaluation['winner'] === null ? null : ['id' => $evaluation['winner']->id, 'name' => $evaluation['winner']->name],
            'rules' => array_map(fn (array $r) => [
                'id' => $r['rule']->id,
                'name' => $r['rule']->name,
                'priority' => $r['rule']->priority,
                'result' => $r['result'],
                'reason' => $r['reason'],
                'winner' => $evaluation['winner']?->id === $r['rule']->id,
            ], $evaluation['results']),
            'document_type' => $type === null ? null : ['id' => $type->id, 'name' => $type->name],
            'fields' => collect($type === null ? [] : $this->fields->extract($type, $text))->map(fn (array $f, string $key) => [
                'key' => $key,
                'name' => $fields->get($key)->name ?? $key,
                'value' => $f['value'],
                'evidence' => $f['evidence'],
                'rule_id' => $f['rule_id'],
                'label' => $f['label'],
                'occurrence' => $f['occurrence'],
                'scope' => $f['scope'],
            ])->values(),
            'text_status' => $item === null ? null : $this->texts->status($item)?->value,
            'text_preview' => $item === null || $text === null ? null : mb_substr($text, 0, (int) config('contexico.classification.preview_chars')),
        ]]);
    }
}
