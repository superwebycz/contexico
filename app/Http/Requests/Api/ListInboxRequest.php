<?php

namespace App\Http\Requests\Api;

use App\Enums\InboxItemStatus;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListInboxRequest extends FormRequest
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
        $user = $this->user();

        return [
            'status' => ['nullable', Rule::enum(InboxItemStatus::class)],
            'assigned_to' => $user instanceof User && $user->isAdmin() ? ['nullable', 'integer'] : ['prohibited'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.inbox.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * The default list shows only new items; discarded or converted ones are found through the filter.
     */
    public function status(): InboxItemStatus
    {
        return $this->filled('status') ? InboxItemStatus::from($this->string('status')->toString()) : InboxItemStatus::New;
    }

    public function perPage(): int
    {
        return $this->filled('per_page') ? $this->integer('per_page') : (int) config('contexico.inbox.per_page');
    }
}
