<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class RejectStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['comment' => ['required', 'string', 'min:'.config('contexico.workflow.reject_comment_min'), 'max:'.config('contexico.workflow.comment_max')]];
    }

    public function comment(): string
    {
        return (string) $this->validated('comment');
    }
}
