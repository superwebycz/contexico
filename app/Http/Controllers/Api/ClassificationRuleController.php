<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ClassificationRuleRequest;
use App\Http\Requests\Api\ReorderClassificationRulesRequest;
use App\Http\Resources\ClassificationRuleResource;
use App\Models\ClassificationRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Classification rules (admin). Changing rules never recomputes stored suggestions by itself.
 */
class ClassificationRuleController extends Controller
{
    private const RELATIONS = ['conditions', 'documentType:id,name,active', 'department:id,name,active', 'assignee:id,name'];

    public function __construct(private readonly AuditLog $audit) {}

    public function index(): AnonymousResourceCollection
    {
        return ClassificationRuleResource::collection(ClassificationRule::query()->with(self::RELATIONS)->orderBy('priority')->orderBy('id')->get());
    }

    public function show(ClassificationRule $classificationRule): ClassificationRuleResource
    {
        return new ClassificationRuleResource($classificationRule->load(self::RELATIONS));
    }

    public function store(ClassificationRuleRequest $request): JsonResponse
    {
        $rule = DB::transaction(function () use ($request) {
            $count = ClassificationRule::query()->lockForUpdate()->count();

            if ($count >= (int) config('contexico.classification.max_rules')) {
                throw ValidationException::withMessages(['name' => __('dms.classification.errors.too_many_rules', ['max' => config('contexico.classification.max_rules')])]);
            }

            $rule = new ClassificationRule;
            $this->fill($rule, $request);
            $rule->forceFill(['priority' => (int) ClassificationRule::query()->max('priority') + 1])->save();
            $this->replaceConditions($rule, $request);
            $this->audit->recordClassification($request, AuditEventType::ClassificationRuleCreated, $rule->id, ['name' => $rule->name]);

            return $rule;
        });

        return (new ClassificationRuleResource($rule->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(ClassificationRuleRequest $request, ClassificationRule $classificationRule): ClassificationRuleResource
    {
        DB::transaction(function () use ($request, $classificationRule) {
            $locked = ClassificationRule::query()->lockForUpdate()->findOrFail($classificationRule->id);
            $this->fill($locked, $request);
            $locked->forceFill(['last_error' => null, 'last_error_at' => null])->save();
            $this->replaceConditions($locked, $request);
            $this->audit->recordClassification($request, AuditEventType::ClassificationRuleUpdated, $locked->id, ['name' => $locked->name]);
        });

        return new ClassificationRuleResource($classificationRule->refresh()->load(self::RELATIONS));
    }

    public function destroy(Request $request, ClassificationRule $classificationRule): Response
    {
        DB::transaction(function () use ($request, $classificationRule) {
            $locked = ClassificationRule::query()->lockForUpdate()->findOrFail($classificationRule->id);
            $this->audit->recordClassification($request, AuditEventType::ClassificationRuleDeleted, $locked->id, ['name' => $locked->name]);
            $locked->delete();
        });

        return response()->noContent();
    }

    public function reorder(ReorderClassificationRulesRequest $request): AnonymousResourceCollection
    {
        DB::transaction(function () use ($request) {
            $existing = ClassificationRule::query()->lockForUpdate()->pluck('id')->map(fn (mixed $id) => (int) $id)->sort()->values()->all();
            $ids = $request->ids();
            $sorted = $ids;
            sort($sorted);

            if ($sorted !== $existing) {
                throw ValidationException::withMessages(['ids' => __('dms.classification.errors.reorder_incomplete')]);
            }

            foreach ($ids as $index => $id) {
                ClassificationRule::query()->whereKey($id)->update(['priority' => $index + 1]);
            }

            $this->audit->recordClassification($request, AuditEventType::ClassificationRulesReordered, 0, ['ids' => $ids]);
        });

        return $this->index();
    }

    private function fill(ClassificationRule $rule, ClassificationRuleRequest $request): void
    {
        $rule->forceFill([
            'name' => $request->validated('name'),
            'enabled' => (bool) $request->validated('enabled'),
            'document_type_id' => $request->integer('document_type_id'),
            'department_id' => $request->filled('department_id') ? $request->integer('department_id') : null,
            'assign_to_user_id' => $request->filled('assign_to_user_id') ? $request->integer('assign_to_user_id') : null,
        ]);
    }

    private function replaceConditions(ClassificationRule $rule, ClassificationRuleRequest $request): void
    {
        $rule->conditions()->delete();

        foreach ($request->conditions() as $position => $condition) {
            $rule->conditions()->make()->forceFill(['position' => $position + 1, ...$condition])->save();
        }
    }
}
