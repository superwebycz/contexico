<?php

namespace Tests\Feature;

use App\Approvals\DocumentStateMachine;
use App\Enums\DocumentStatus;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

class ApprovalStateMachineTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Storage::fake('documents');
        $this->setUpApprovals();
    }

    private function inState(string $state): Document
    {
        $document = $this->documentIn($this->department);

        if ($state === 'draft') {
            return $document;
        }

        $this->submit($document);
        if ($state === 'rejected') {
            $this->actAs($this->first)->postJson('/api/documents/'.$document->id.'/approval/steps/'.$this->stepId($document).'/reject', ['comment' => 'Zamitnuto'])->assertOk();
        }
        if ($state === 'approved') {
            $this->approve($this->first, 1, $document);
            $this->approve($this->second, 2, $document);
        }

        return $document->refresh();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function matrix(): array
    {
        $rows = [];
        $allowed = [
            'submit' => ['draft' => true, 'in_approval' => false, 'approved' => false, 'rejected' => true],
            'update' => ['draft' => true, 'in_approval' => false, 'approved' => false, 'rejected' => true],
            'upload' => ['draft' => true, 'in_approval' => false, 'approved' => false, 'rejected' => true],
            'remove_file' => ['draft' => true, 'in_approval' => false, 'approved' => false, 'rejected' => true],
            'link' => ['draft' => true, 'in_approval' => true, 'approved' => true, 'rejected' => true],
            'unlink' => ['draft' => true, 'in_approval' => true, 'approved' => true, 'rejected' => true],
        ];
        foreach ($allowed as $action => $states) {
            foreach ($states as $state => $ok) {
                $rows["$action in $state"] = [$state, $action, $ok];
            }
        }

        return $rows;
    }

    #[DataProvider('matrix')]
    public function test_state_by_action_matrix(string $state, string $action, bool $allowed): void
    {
        $document = $this->inState($state);
        $file = null;
        if ($action === 'remove_file') {
            $draftTime = $document->status;
            $document->forceFill(['status' => 'draft'])->save();
            $this->actAs($this->author)->postFile($document, self::upload('sample.txt'))->assertCreated();
            $file = $document->files()->firstOrFail();
            $document->forceFill(['status' => $draftTime])->save();
        }

        $this->actAs($this->author);
        $other = in_array($action, ['link', 'unlink'], true) ? Document::factory()->ownedBy($this->author)->create(['document_type_id' => $document->document_type_id, 'type_version' => $document->type_version, 'department_id' => $document->department_id]) : null;
        if ($action === 'unlink') {
            $this->postJson("/api/documents/{$document->id}/related", ['document_id' => $other?->id])->assertCreated();
        }
        $response = match ($action) {
            'submit' => $this->postJson("/api/documents/{$document->id}/submit"),
            'update' => $this->putJson("/api/documents/{$document->id}", ['name' => 'Zmeneno', 'department_id' => $document->department_id]),
            'upload' => $this->postFile($document, self::upload('sample.txt')),
            'remove_file' => $this->deleteJson("/api/documents/{$document->id}/files/{$file?->id}"),
            'link' => $this->postJson("/api/documents/{$document->id}/related", ['document_id' => $other?->id]),
            'unlink' => $this->deleteJson("/api/documents/{$document->id}/related/{$other?->id}"),
            default => throw new \InvalidArgumentException($action),
        };

        if ($allowed) {
            $this->assertContains($response->getStatusCode(), [200, 201, 204]);
            if ($other !== null) {
                $this->assertSame($state, $document->refresh()->status, 'A link is not the content of the document (milestone 18, decision 2).');
            }

            return;
        }

        $response->assertConflict();
        $document->refresh();
        $this->assertSame($state, $document->status);
        $this->assertNotSame('Zmeneno', $document->name);
        $this->assertSame($action === 'remove_file' ? 1 : 0, $document->activeFiles()->count());
    }

    public function test_admin_is_bound_by_the_same_state_rules(): void
    {
        $document = $this->inState('in_approval');

        $this->actAs($this->admin)->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id])->assertConflict();
        $this->postFile($document, self::upload('sample.txt'))->assertConflict();
        $this->postJson("/api/documents/{$document->id}/submit")->assertConflict();
    }

    public function test_decisions_are_conflicts_on_finished_documents(): void
    {
        foreach (['approved', 'rejected'] as $state) {
            $document = $this->inState($state);

            foreach (['approve' => [], 'reject' => ['comment' => 'Nejaky duvod']] as $action => $body) {
                $this->actAs($this->first)->postJson("/api/documents/{$document->id}/approval/steps/{$this->stepId($document)}/$action", $body)->assertConflict();
            }
            $this->assertSame($state, $document->fresh()?->status);
        }
    }

    public function test_reading_and_downloading_stay_possible_in_every_state(): void
    {
        $document = $this->documentIn($this->department);
        $this->actAs($this->author)->postFile($document, self::upload('sample.txt'))->assertCreated();
        $fileId = $document->files()->firstOrFail()->id;
        $this->submit($document);

        $this->actAs($this->first)->getJson("/api/documents/{$document->id}")->assertOk();
        $this->get("/api/documents/{$document->id}/files/$fileId")->assertOk();
        $this->approve($this->first, 1, $document);
        $this->approve($this->second, 2, $document);
        $this->actAs($this->author)->get("/api/documents/{$document->id}/files/$fileId")->assertOk();
    }

    public function test_status_in_the_request_body_has_no_effect(): void
    {
        $payload = $this->documentPayload($this->makeType(), $this->department, ['status' => 'approved']);

        $id = (int) $this->actAs($this->author)->postJson('/api/documents', $payload)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertSame('draft', Document::findOrFail($id)->status);

        $this->putJson("/api/documents/$id", ['name' => 'X', 'department_id' => $this->department->id, 'status' => 'approved'])->assertUnprocessable();
        $this->assertSame('draft', \DB::table('documents')->where('id', $id)->value('status'));
    }

    public function test_status_is_not_mass_assignable(): void
    {
        $document = new Document(['name' => 'x', 'status' => 'approved']);

        $this->assertNotSame('approved', $document->getAttribute('status'));
        $this->assertNotContains('status', $document->getFillable());
    }

    public function test_the_state_machine_allows_exactly_the_documented_transitions(): void
    {
        $machine = app(DocumentStateMachine::class);
        $allowed = [['draft', 'in_approval'], ['rejected', 'in_approval'], ['in_approval', 'approved'], ['in_approval', 'rejected']];

        foreach (['draft', 'in_approval', 'approved', 'rejected', 'archived'] as $from) {
            foreach (DocumentStatus::cases() as $to) {
                $document = new Document;
                $document->status = $from;

                $this->assertSame(in_array([$from, $to->value], $allowed, true), $machine->can($document, $to), "$from -> {$to->value}");
            }
        }
    }

    public function test_an_illegal_transition_throws_a_conflict_and_does_not_save(): void
    {
        $document = $this->inState('approved');

        $this->expectException(ConflictHttpException::class);
        try {
            app(DocumentStateMachine::class)->transition($document, DocumentStatus::Draft);
        } finally {
            $this->assertSame('approved', $document->fresh()?->status);
        }
    }

    public function test_editable_statuses(): void
    {
        foreach (['draft' => true, 'rejected' => true, 'in_approval' => false, 'approved' => false, 'archived' => false] as $status => $editable) {
            $document = new Document;
            $document->status = $status;
            $this->assertSame($editable, $document->isEditable(), $status);
        }
    }

    public function test_a_state_conflict_wins_over_file_validation_errors(): void
    {
        $document = $this->inState('in_approval');

        $this->actAs($this->author)->post("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->create('a.txt', 1)], ['Accept' => 'application/json'])->assertStatus(409);
        $this->assertSame(0, $document->files()->count());
    }
}
