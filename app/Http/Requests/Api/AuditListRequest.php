<?php

namespace App\Http\Requests\Api;

use App\Audit\AuditFeed;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class AuditListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'actor_id' => ['nullable', 'integer', 'min:1'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'event' => ['nullable', 'string', 'max:100', 'regex:/^[a-z_]+(\.[a-z_]*)?$/'],
            'document_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.audit.page_max')],
            'cursor' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('cursor') && ! $validator->errors()->has('cursor') && AuditFeed::decodeCursor((string) $this->input('cursor')) === null) {
                $validator->errors()->add('cursor', __('dms.audit.errors.cursor'));
            }

            if ($this->filled('from') && $this->filled('to') && ! $validator->errors()->hasAny(['from', 'to'])
                && Carbon::parse((string) $this->input('from'))->diffInDays(Carbon::parse((string) $this->input('to'))) > (int) config('contexico.audit.max_range_days')) {
                $validator->errors()->add('to', __('dms.audit.errors.range', ['days' => config('contexico.audit.max_range_days')]));
            }
        }];
    }

    /**
     * @return array{from: string|null, to: string|null, actor_id: int|null, client_id: int|null, event: string|null, document_id: int|null}
     */
    public function filters(): array
    {
        return [
            'from' => $this->filled('from') ? (string) $this->validated('from') : null,
            'to' => $this->filled('to') ? (string) $this->validated('to') : null,
            'actor_id' => $this->filled('actor_id') ? (int) $this->validated('actor_id') : null,
            'client_id' => $this->filled('client_id') ? (int) $this->validated('client_id') : null,
            'event' => $this->filled('event') ? (string) $this->validated('event') : null,
            'document_id' => $this->filled('document_id') ? (int) $this->validated('document_id') : null,
        ];
    }
}
