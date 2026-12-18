<?php

namespace App\Http\Requests\Api;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WorkflowRequest extends FormRequest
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
            'levels' => ['present', 'array', 'max:'.config('contexico.workflow.max_levels')],
            'levels.*' => ['array:level_order,name,approvers'],
            'levels.*.level_order' => ['required', 'integer'],
            'levels.*.name' => ['required', 'string', 'max:'.config('contexico.workflow.level_name_max')],
            'levels.*.approvers' => ['required', 'array', 'min:1', 'max:'.config('contexico.workflow.max_approvers_per_level')],
            'levels.*.approvers.*' => ['required', 'integer', Rule::exists('users', 'id')],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $levels = $this->input('levels');
            $orders = array_column($levels, 'level_order');
            sort($orders);

            if ($orders !== range(1, count($levels)) && $levels !== []) {
                $validator->errors()->add('levels', __('dms.approval.errors.levels_not_contiguous'));
            }

            foreach ($levels as $index => $level) {
                if (count($level['approvers']) !== count(array_unique($level['approvers']))) {
                    $validator->errors()->add("levels.$index.approvers", __('dms.approval.errors.duplicate_approver'));
                }

                $inactive = User::query()->whereIn('id', $level['approvers'])->where('active', false)->orderBy('name')->pluck('name');

                if ($inactive->isNotEmpty()) {
                    $validator->errors()->add("levels.$index.approvers", __('dms.users.errors.inactive_users', ['names' => $inactive->implode(', ')]));
                }
            }
        }];
    }

    /**
     * @return list<array{level_order: int, name: string, approvers: list<int>}>
     */
    public function levels(): array
    {
        /** @var list<array{level_order: int|string, name: string, approvers: list<int|string>}> $levels */
        $levels = $this->validated('levels');

        $levels = array_map(fn (array $level) => [
            'level_order' => (int) $level['level_order'],
            'name' => $level['name'],
            'approvers' => array_map('intval', $level['approvers']),
        ], $levels);

        usort($levels, fn (array $a, array $b) => $a['level_order'] <=> $b['level_order']);

        return $levels;
    }
}
