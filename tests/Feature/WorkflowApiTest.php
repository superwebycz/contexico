<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\User;
use App\Models\WorkflowLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

class WorkflowApiTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApprovals();
    }

    private function url(?Department $department = null): string
    {
        return '/api/departments/'.($department ?? $this->department)->id.'/workflow';
    }

    /**
     * @return array<string, mixed>
     */
    private function level(int $order, string $name, User ...$approvers): array
    {
        return ['level_order' => $order, 'name' => $name, 'approvers' => array_map(fn (User $user) => $user->id, $approvers)];
    }

    public function test_admin_reads_the_workflow_with_exact_shape(): void
    {
        $this->actAs($this->admin)->getJson($this->url())->assertOk()->assertExactJson(['data' => [
            'department_id' => $this->department->id,
            'levels' => [
                ['level_order' => 1, 'name' => 'Vedouci', 'approvers' => [['id' => $this->first->id, 'name' => 'Prvni', 'active' => true]]],
                ['level_order' => 2, 'name' => 'Reditel', 'approvers' => [['id' => $this->second->id, 'name' => 'Druhy', 'active' => true]]],
            ],
        ]]);
    }

    public function test_department_without_workflow_has_no_levels(): void
    {
        $this->actAs($this->admin)->getJson($this->url(Department::factory()->create()))->assertOk()->assertJsonPath('data.levels', []);
    }

    public function test_workflow_endpoints_are_admin_only_and_require_authentication(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
        $this->putJson($this->url(), ['levels' => []])->assertUnauthorized();

        $this->actAs($this->author)->getJson($this->url())->assertForbidden();
        $this->putJson($this->url(), ['levels' => []])->assertForbidden();
        $this->assertSame(2, WorkflowLevel::query()->count());
    }

    public function test_unknown_department_and_wrong_methods(): void
    {
        $this->actAs($this->admin)->getJson('/api/departments/999999/workflow')->assertNotFound();
        $this->postJson($this->url(), [])->assertStatus(405);
        $this->deleteJson($this->url())->assertStatus(405);
    }

    public function test_put_replaces_the_whole_workflow_and_returns_it_sorted(): void
    {
        $response = $this->actAs($this->admin)->putJson($this->url(), ['levels' => [
            $this->level(2, 'Druha', $this->author, $this->admin),
            $this->level(1, 'Prvni', $this->first),
        ]])->assertOk();

        $this->assertSame(['Prvni', 'Druha'], array_column($response->json('data.levels'), 'name'));
        $this->assertSame(2, WorkflowLevel::query()->where('department_id', $this->department->id)->count());
        $this->assertSame([1, 2], WorkflowLevel::query()->orderBy('level_order')->pluck('level_order')->all());
    }

    public function test_put_with_empty_levels_removes_the_workflow_and_other_departments_are_untouched(): void
    {
        $other = Department::factory()->create();
        $this->makeWorkflow($other, [['X', [$this->first]]]);

        $this->actAs($this->admin)->putJson($this->url(), ['levels' => []])->assertOk()->assertJsonPath('data.levels', []);

        $this->assertSame(0, WorkflowLevel::query()->where('department_id', $this->department->id)->count());
        $this->assertSame(1, WorkflowLevel::query()->where('department_id', $other->id)->count());
    }

    public function test_admin_and_plain_users_can_both_be_approvers(): void
    {
        $this->actAs($this->admin)->putJson($this->url(), ['levels' => [$this->level(1, 'L', $this->admin, $this->first)]])->assertOk();

        $this->assertCount(2, $this->getJson($this->url())->json('data.levels.0.approvers'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        $ok = ['level_order' => 1, 'name' => 'L', 'approvers' => [1]];

        return [
            'missing levels' => [[], 'levels'],
            'levels not array' => [['levels' => 'x'], 'levels'],
            'name missing' => [['levels' => [['level_order' => 1, 'approvers' => [1]]]], 'levels.0.name'],
            'name empty' => [['levels' => [['name' => '', 'level_order' => 1, 'approvers' => [1]]]], 'levels.0.name'],
            'name too long' => [['levels' => [['name' => str_repeat('a', 256), 'level_order' => 1, 'approvers' => [1]]]], 'levels.0.name'],
            'name array' => [['levels' => [['name' => ['a'], 'level_order' => 1, 'approvers' => [1]]]], 'levels.0.name'],
            'order missing' => [['levels' => [['name' => 'L', 'approvers' => [1]]]], 'levels.0.level_order'],
            'order text' => [['levels' => [['name' => 'L', 'level_order' => 'a', 'approvers' => [1]]]], 'levels.0.level_order'],
            'order starts at 2' => [['levels' => [['name' => 'L', 'level_order' => 2, 'approvers' => [1]]]], 'levels'],
            'order gap' => [['levels' => [$ok, ['name' => 'M', 'level_order' => 3, 'approvers' => [1]]]], 'levels'],
            'order duplicate' => [['levels' => [$ok, $ok]], 'levels'],
            'approvers missing' => [['levels' => [['name' => 'L', 'level_order' => 1]]], 'levels.0.approvers'],
            'approvers empty' => [['levels' => [['name' => 'L', 'level_order' => 1, 'approvers' => []]]], 'levels.0.approvers'],
            'approver not integer' => [['levels' => [['name' => 'L', 'level_order' => 1, 'approvers' => ['a']]]], 'levels.0.approvers.0'],
            'approver unknown' => [['levels' => [['name' => 'L', 'level_order' => 1, 'approvers' => [999999]]]], 'levels.0.approvers.0'],
            'unexpected key' => [['levels' => [['name' => 'L', 'level_order' => 1, 'approvers' => [1], 'x' => 1]]], 'levels.0'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_payloads_are_rejected_and_nothing_changes(array $payload, string $field): void
    {
        foreach (is_array($payload['levels'] ?? null) ? $payload['levels'] : [] as $index => $level) {
            if (is_array($level) && is_array($level['approvers'] ?? null)) {
                $payload['levels'][$index]['approvers'] = array_map(fn (mixed $id) => $id === 1 ? $this->first->id : $id, $level['approvers']);
            }
        }

        $this->actAs($this->admin)->putJson($this->url(), $payload)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(2, WorkflowLevel::query()->count());
    }

    public function test_the_same_approver_twice_in_one_level_is_rejected_but_allowed_across_levels(): void
    {
        $this->actAs($this->admin)->putJson($this->url(), ['levels' => [$this->level(1, 'L', $this->first, $this->first)]])->assertUnprocessable()->assertJsonValidationErrors('levels.0.approvers');

        $this->putJson($this->url(), ['levels' => [$this->level(1, 'L', $this->first), $this->level(2, 'M', $this->first)]])->assertOk();
    }

    public function test_level_and_approver_limits_come_from_configuration(): void
    {
        config(['contexico.workflow.max_levels' => 2, 'contexico.workflow.max_approvers_per_level' => 1]);

        $this->actAs($this->admin)->putJson($this->url(), ['levels' => [$this->level(1, 'A', $this->first), $this->level(2, 'B', $this->first), $this->level(3, 'C', $this->first)]])->assertJsonValidationErrors('levels');
        $this->putJson($this->url(), ['levels' => [$this->level(1, 'A', $this->first, $this->second)]])->assertJsonValidationErrors('levels.0.approvers');
        $this->putJson($this->url(), ['levels' => [$this->level(1, 'A', $this->first), $this->level(2, 'B', $this->second)]])->assertOk();
    }

    public function test_default_limits_are_five_levels_and_ten_approvers(): void
    {
        $this->assertSame(5, config('contexico.workflow.max_levels'));
        $this->assertSame(10, config('contexico.workflow.max_approvers_per_level'));
    }

    public function test_level_name_at_the_boundary_and_markup_are_stored_verbatim(): void
    {
        $name = '<script>alert(1)</script>'.str_repeat('a', 230);

        $this->actAs($this->admin)->putJson($this->url(), ['levels' => [$this->level(1, $name, $this->first)]])->assertOk()->assertJsonPath('data.levels.0.name', $name);
    }

    public function test_sql_injection_in_level_name_is_harmless(): void
    {
        $this->actAs($this->admin)->putJson($this->url(), ['levels' => [$this->level(1, "x'); DROP TABLE users;--", $this->first)]])->assertOk();

        $this->assertSame(1, User::query()->where('id', $this->first->id)->count());
    }

    public function test_workflow_change_is_audited_without_names(): void
    {
        $this->actAs($this->admin)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->putJson($this->url(), ['levels' => [$this->level(1, 'Tajny nazev', $this->first, $this->second)]])->assertOk();

        $event = AuditEvent::query()->latest('id')->firstOrFail();
        $this->assertSame('workflow.updated', $event->event);
        $this->assertSame('department', $event->subject_type);
        $this->assertSame($this->department->id, $event->subject_id);
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame('203.0.113.9', $event->ip_address);
        $this->assertSame(['levels' => 1, 'approvers' => [2]], $event->context);
        $this->assertStringNotContainsString('Tajny', json_encode($event->context, JSON_THROW_ON_ERROR));
    }

    public function test_failed_validation_writes_no_audit_event(): void
    {
        $this->actAs($this->admin)->putJson($this->url(), ['levels' => 'x'])->assertUnprocessable();

        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_inactive_department_workflow_can_still_be_read(): void
    {
        $this->department->update(['active' => false]);

        $this->actAs($this->admin)->getJson($this->url())->assertOk();
    }
}
