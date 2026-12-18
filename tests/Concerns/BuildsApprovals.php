<?php

namespace Tests\Concerns;

use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\Department;
use App\Models\Document;
use App\Models\User;
use App\Models\WorkflowLevel;
use Laravel\Sanctum\Sanctum;

trait BuildsApprovals
{
    use BuildsDocuments;

    protected User $admin;

    protected User $author;

    protected User $first;

    protected User $second;

    protected Department $department;

    protected Document $document;

    protected function setUpApprovals(): void
    {
        $this->admin = User::factory()->admin()->create(['name' => 'Admin']);
        $this->author = User::factory()->create(['name' => 'Autor']);
        $this->first = User::factory()->create(['name' => 'Prvni']);
        $this->second = User::factory()->create(['name' => 'Druhy']);
        $this->department = Department::factory()->create(['name' => 'Finance']);
        $this->makeWorkflow($this->department, [['Vedouci', [$this->first]], ['Reditel', [$this->second]]]);
        $this->document = $this->documentIn($this->department);
    }

    /**
     * @param  list<array{0: string, 1: list<User>}>  $levels
     */
    protected function makeWorkflow(Department $department, array $levels): void
    {
        WorkflowLevel::query()->where('department_id', $department->id)->delete();

        foreach ($levels as $index => [$name, $approvers]) {
            $level = WorkflowLevel::create(['department_id' => $department->id, 'level_order' => $index + 1, 'name' => $name]);
            $level->approvers()->attach(array_map(fn (User $user) => $user->id, $approvers));
        }
    }

    protected function documentIn(Department $department, ?User $owner = null): Document
    {
        $document = $this->makeDocument($owner ?? $this->author);
        $document->forceFill(['department_id' => $department->id])->save();

        return $document;
    }

    protected function actAs(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    protected function submit(?Document $document = null, ?User $by = null): void
    {
        $this->actAs($by ?? $this->author)->postJson('/api/documents/'.($document ?? $this->document)->id.'/submit')->assertOk();
    }

    protected function stepId(?Document $document = null, int $level = 1): int
    {
        $document ??= $this->document;

        return (int) ApprovalStep::query()
            ->whereIn('approval_instance_id', ApprovalInstance::query()->select('id')->where('document_id', $document->id))
            ->where('level_order', $level)
            ->orderByDesc('id')
            ->value('id');
    }

    protected function approve(User $user, int $level = 1, ?Document $document = null): void
    {
        $this->actAs($user)->postJson('/api/documents/'.($document ?? $this->document)->id.'/approval/steps/'.$this->stepId($document, $level).'/approve')->assertOk();
    }
}
