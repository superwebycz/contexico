<?php

namespace App\Http\Requests\Api;

use App\Models\MailAccount;
use Illuminate\Validation\Rule;

/**
 * Test connection (milestone 30, T10, T13): the data of the form, checked like saving, optionally with the id of a
 * stored mailbox. With an id the stored settings fill in what the form does not send, and the stored secret is used
 * only while the target stays the same (T3); a changed target needs the secret typed again. Nothing is saved.
 */
class MailAccountTestRequest extends MailAccountRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'id' => ['sometimes', 'nullable', 'integer', Rule::exists('mail_accounts', 'id')->whereNull('deleted_at')]];
    }

    /**
     * {@inheritDoc}
     */
    protected function testing(): bool
    {
        return true;
    }

    /**
     * The stored mailbox named by the field id, never a deleted one.
     */
    protected function resolveMailAccount(): ?MailAccount
    {
        $id = $this->input('id');

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? MailAccount::query()->find((int) $id) : null;
    }
}
