<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchException;
use App\Documents\DocumentBatchSettings;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Milestone 31, part B (T13): the dry run of a bulk change is for every signed-in user, under throttle:app and its own
 * limit document-batches (30 a minute per user, fixed in the configuration), stricter than the limit of the filters
 * of fields, so a filter in the body does not get round it; the limit is counted per user and does not touch the
 * list. A signed-out request answers 401. A refusal of a bulk change is an answer, never an error in the log.
 */
class DocumentBatchApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The body of a dry run of the change of the department of the document.
     *
     * @return array<string, mixed>
     */
    private static function body(Document $document, Department $department): array
    {
        return ['selection' => ['mode' => 'ids', 'ids' => [$document->id]], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $department->id]];
    }

    public function test_the_limit_of_the_bulk_changes_is_thirty_a_minute_per_user_and_leaves_the_list_alone(): void
    {
        $this->assertSame(30, (require config_path('contexico.php'))['document_batches']['per_minute']);
        $this->assertLessThan((require config_path('contexico.php'))['documents']['filter_fields_per_minute'], 30, 'A filter of a field in the body does not get round the limit of the list.');
        config(['contexico.document_batches.per_minute' => 2]);
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        $department = Department::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/document-batches/preview', self::body($document, $department))->assertOk();
        $this->postJson('/api/document-batches/preview', [])->assertUnprocessable();
        $this->postJson('/api/document-batches/preview', self::body($document, $department))->assertTooManyRequests()->assertHeader('Retry-After');
        $this->getJson('/api/documents')->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/document-batches/preview', self::body($document, $department))->assertOk()->assertJsonPath('data.not_found', 0)->assertJsonPath('data.skipped', ['forbidden' => 1]);
    }

    public function test_a_refusal_answers_with_its_code_and_is_never_reported_as_an_error(): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $first = Document::factory()->ownedBy($user)->create();
        $second = Document::factory()->ownedBy($user)->create();
        app(DocumentBatchSettings::class)->setLimit(Request::create('/'), User::factory()->admin()->create(), 1);
        Sanctum::actingAs($user);

        $this->postJson('/api/document-batches/preview', ['selection' => ['mode' => 'ids', 'ids' => [$first->id, $second->id]], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $first->department_id]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'too_many');
        $this->postJson('/api/document-batches/preview', ['selection' => ['mode' => 'ids', 'ids' => [$first->id]], 'action' => DocumentBatch::COUNTERPARTY_RESTORE, 'value' => []])
            ->assertStatus(409)->assertJsonPath('error.code', 'our_company_missing');

        Exceptions::assertNotReported(DocumentBatchException::class);
    }

    public function test_a_signed_out_request_answers_401(): void
    {
        $this->postJson('/api/document-batches/preview', [])->assertUnauthorized();
    }

    public function test_the_limit_of_the_app_holds_for_the_bulk_changes_too(): void
    {
        config(['contexico.app_per_minute' => 1]);
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        $department = Department::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/document-batches/preview', self::body($document, $department))->assertOk()->assertJsonPath('data.change', 1);
        $this->postJson('/api/document-batches/preview', self::body($document, $department))->assertTooManyRequests();
    }
}
