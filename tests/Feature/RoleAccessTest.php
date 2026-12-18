<?php

namespace Tests\Feature;

use App\Documents\DocumentAccess;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

/**
 * Milestone 14, part C: the role decides which document types a user sees, on top of the rules of milestones
 * 3–8; a participant sees a document of another type only in its detail, history, Ke schválení and activity.
 */
class RoleAccessTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    private User $franta;

    private User $pepa;

    private User $cizi;

    private DocumentType $invoice;

    private DocumentType $contract;

    private Role $referent;

    private int $invoices;

    private int $contracts;

    private Document $frantaInvoice;

    private Document $frantaContract;

    private Document $pepaContract;

    private Document $toApprove;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->invoice = $this->namedType('Faktura');
        $this->contract = $this->namedType('Smlouva');
        $this->invoices = DocumentGroup::query()->create(['name' => 'Faktury', 'name_key' => 'faktury', 'sort_order' => 1])->id;
        $this->contracts = DocumentGroup::query()->create(['name' => 'Smlouvy', 'name_key' => 'smlouvy', 'sort_order' => 2])->id;
        $this->invoice->forceFill(['group_id' => $this->invoices])->save();
        $this->contract->forceFill(['group_id' => $this->contracts])->save();
        $this->referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent']);
        $this->referent->documentTypes()->sync([$this->invoice->id]);
        $vedouci = Role::query()->create(['name' => 'Vedoucí', 'name_key' => 'vedouci']);
        $vedouci->documentTypes()->sync([$this->invoice->id, $this->contract->id]);
        $this->franta = User::factory()->create(['name' => 'Franta Omáčka', 'role_id' => $this->referent->id]);
        $this->pepa = User::factory()->create(['name' => 'Pepa Novák', 'role_id' => $vedouci->id]);
        $this->cizi = User::factory()->create(['name' => 'Cizí']);

        $finance = Department::factory()->create(['name' => 'Finance']);
        $this->makeWorkflow($finance, [['Referent', [$this->franta]], ['Vedoucí', [$this->pepa]]]);
        $this->frantaInvoice = $this->documentOf($this->franta, $this->invoice, $finance, 'Faktura Franty');
        $this->frantaContract = $this->documentOf($this->franta, $this->contract, $finance, 'Smlouva Franty z doby, kdy ji směl');
        $this->pepaContract = $this->documentOf($this->pepa, $this->contract, $finance, 'Smlouva Pepy');
        $this->toApprove = $this->documentOf($this->cizi, $this->contract, $finance, 'Smlouva ke schválení');
        $this->actAs($this->cizi)->postJson("/api/documents/{$this->toApprove->id}/submit")->assertOk();
        $this->onlyOwnDocuments();
    }

    private function namedType(string $name): DocumentType
    {
        $type = $this->makeType();
        $type->forceFill(['name' => $name])->save();

        return $type;
    }

    private function documentOf(User $owner, DocumentType $type, Department $department, string $name): Document
    {
        $document = $this->makeDocument($owner, $type);
        $document->forceFill(['department_id' => $department->id, 'name' => $name])->save();

        return $document;
    }

    /**
     * @return list<string>
     */
    private function listed(User $user, string $query = ''): array
    {
        Sanctum::actingAs($user->refresh());

        return array_column((array) $this->getJson('/api/documents'.$query)->assertOk()->json('data'), 'name');
    }

    public function test_lists_follow_the_role_and_the_rules_of_the_earlier_milestones(): void
    {
        $this->assertSame(['Faktura Franty'], $this->listed($this->franta), 'Own contract and the contract to approve are not listed: the role does not allow contracts.');
        $this->assertEqualsCanonicalizing(['Smlouva Pepy', 'Smlouva ke schválení'], $this->listed($this->pepa), 'Vedoucí sees contracts, but only his own and those in his approval chain (M4).');
        $this->assertEqualsCanonicalizing(['Smlouva ke schválení'], $this->listed($this->cizi));
        $this->assertCount(4, $this->listed($this->admin));

        Sanctum::actingAs($this->franta);
        $this->assertSame(1, $this->getJson('/api/documents?per_page=1')->json('meta.total'), 'The count of the dashboard tile follows the same rule.');
        $this->getJson("/api/documents?document_type_id={$this->contract->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_detail_attachments_and_history_open_for_the_role_or_a_participant_only(): void
    {
        Storage::fake('thumbnails');
        $files = [];
        foreach ([$this->frantaInvoice, $this->frantaContract, $this->toApprove, $this->pepaContract] as $document) {
            $file = $document->files()->create(['original_name' => 'priloha.pdf', 'storage_key' => 'ab/'.$document->id, 'sha256' => str_repeat('a', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $document->created_by]);
            $file->forceFill(['thumbnail' => "files/{$file->id}.png"])->save();
            Storage::disk('thumbnails')->put("files/{$file->id}.png", 'png');
            $files[$document->id] = $file->id;
        }
        $matrix = [
            [$this->franta, $this->frantaInvoice, 200, 'role allows, author'],
            [$this->franta, $this->frantaContract, 200, 'author is a participant'],
            [$this->franta, $this->toApprove, 200, 'approver of the active step is a participant'],
            [$this->franta, $this->pepaContract, 404, 'neither role nor participant'],
            [$this->pepa, $this->toApprove, 200, 'approver of a later level with a type the role allows (rules of M4)'],
            [$this->pepa, $this->frantaInvoice, 404, 'role allows, but not his document'],
            [$this->cizi, $this->frantaInvoice, 404, 'a stranger'],
            [$this->admin, $this->pepaContract, 200, 'the administrator'],
        ];

        foreach ($matrix as [$user, $document, $status, $why]) {
            Sanctum::actingAs($user->refresh());
            foreach (['', '/files', '/history', '/approval', '/thumbnail', "/files/{$files[$document->id]}/thumbnail"] as $path) {
                $this->assertSame($status, $this->getJson("/api/documents/{$document->id}$path")->getStatusCode(), "$why: $path");
            }
            $this->assertSame($status === 200, app(DocumentAccess::class)->canView($user, $document), $why);
        }

        Sanctum::actingAs($this->franta->refresh());
        $this->assertSame(
            str_replace('999999', 'ID', (string) $this->getJson('/api/documents/999999')->assertNotFound()->json('message')),
            str_replace((string) $this->pepaContract->id, 'ID', (string) $this->getJson("/api/documents/{$this->pepaContract->id}")->assertNotFound()->json('message')),
            'An invisible document answers exactly like a missing one.',
        );
        $this->assertStringNotContainsString('Smlouva Pepy', (string) $this->getJson("/api/documents/{$this->pepaContract->id}/history")->getContent());
    }

    public function test_a_participant_approves_a_document_of_another_type_but_does_not_find_it_in_lists(): void
    {
        Sanctum::actingAs($this->franta->refresh());
        $pending = $this->getJson('/api/approvals/pending')->assertOk()->json('data');
        $this->assertSame([$this->toApprove->id], array_column(array_column($pending, 'document'), 'id'));

        $this->postJson("/api/documents/{$this->toApprove->id}/approval/steps/{$this->stepId($this->toApprove)}/approve", ['comment' => 'Souhlas'])->assertOk();
        $this->getJson("/api/documents/{$this->toApprove->id}")->assertOk();
        $this->assertNotContains('Smlouva ke schválení', $this->listed($this->franta));
        $this->assertContains('Smlouva ke schválení', array_column((array) $this->getJson('/api/activity')->json('data.*.document'), 'name'), 'The activity shows documents the user may open.');
        $this->assertNotContains('Smlouva Pepy', array_column(array_filter((array) $this->getJson('/api/activity')->json('data.*.document')), 'name'));
    }

    public function test_documents_are_created_only_of_a_type_the_role_allows_and_type_lists_show_only_those(): void
    {
        Sanctum::actingAs($this->franta->refresh());
        $department = Department::factory()->create();

        $this->postJson('/api/documents', $this->documentPayload($this->contract, $department))->assertUnprocessable()
            ->assertJsonPath('errors.document_type_id.0', __('dms.validation.type_not_allowed'));
        $this->postJson('/api/documents', $this->documentPayload($this->invoice, $department))->assertCreated();
        $this->assertSame(['Faktura'], array_column((array) $this->getJson('/api/document-types')->json('data'), 'name'));
        $this->getJson("/api/document-types/{$this->contract->id}")->assertOk();

        Sanctum::actingAs($this->admin);
        $this->assertSame(['Faktura', 'Smlouva'], array_column((array) $this->getJson('/api/document-types')->json('data'), 'name'));
    }

    public function test_creating_a_document_of_a_type_outside_the_role_names_no_field_and_answers_like_a_missing_type(): void
    {
        $department = Department::factory()->create();
        $metadata = [
            'a required field missing' => [],
            'a choice of no version' => ['invoice_number' => 'FV-1', 'payment_method' => 'barter'],
            'an unknown key' => ['invoice_number' => 'FV-1', 'penalty' => 'x'],
            'a known key' => ['invoice_number' => 'FV-1', 'quantity' => 'abc'],
            'valid' => ['invoice_number' => 'FV-1'],
        ];
        $notAllowed = ['document_type_id' => [__('dms.validation.type_not_allowed')]];
        $post = fn (int $type, array $fields) => $this->postJson('/api/documents', $this->documentPayload($this->invoice, $department, ['document_type_id' => $type, 'metadata' => $fields]));

        Sanctum::actingAs($this->franta->refresh());
        foreach ([$this->contract->id, 999999] as $type) {
            foreach ($metadata as $name => $fields) {
                $this->assertSame($notAllowed, $post($type, $fields)->assertUnprocessable()->json('errors'), "$name, type $type");
            }
        }
        $this->assertSame(['metadata.invoice_number'], array_keys((array) $post($this->invoice->id, [])->assertUnprocessable()->json('errors')), 'A type of the role keeps the messages of its fields.');
        $this->assertSame(['metadata.payment_method'], array_keys((array) $post($this->invoice->id, $metadata['a choice of no version'])->assertUnprocessable()->json('errors')));

        Sanctum::actingAs($this->pepa->refresh());
        $this->assertSame(['metadata.invoice_number'], array_keys((array) $post($this->contract->id, [])->assertUnprocessable()->json('errors')));
        $post($this->contract->id, $metadata['valid'])->assertCreated();

        Sanctum::actingAs($this->admin);
        $this->assertSame(['document_type_id' => [__('validation.exists', ['attribute' => __('validation.attributes.document_type_id')])]], $post(999999, $metadata['valid'])->assertUnprocessable()->json('errors'));
        $this->assertSame(['metadata.invoice_number'], array_keys((array) $post($this->contract->id, [])->assertUnprocessable()->json('errors')));
        $this->assertSame(0, Document::query()->where('created_by', $this->franta->id)->where('document_type_id', $this->contract->id)->where('name', 'Faktura FV-1')->count());
    }

    public function test_the_detail_of_a_type_opens_for_its_role_or_a_participant_and_otherwise_answers_like_a_missing_type(): void
    {
        $novy = User::factory()->create(['name' => 'Nový referent', 'role_id' => $this->referent->id]);
        $matrix = [
            [$novy, $this->invoice, 200, 'the role allows the type'],
            [$novy, $this->contract, 404, 'neither the role nor a participant'],
            [$this->franta, $this->contract, 200, 'the author of one contract and the approver of another'],
            [$this->pepa, $this->contract, 200, 'the role allows the type'],
            [$this->admin, $this->contract, 200, 'the administrator'],
        ];
        foreach ($matrix as [$user, $type, $status, $why]) {
            Sanctum::actingAs($user->refresh());
            foreach (['', '?version=1'] as $query) {
                $this->assertSame($status, $this->getJson("/api/document-types/{$type->id}$query")->getStatusCode(), "$why $query");
            }
        }

        Sanctum::actingAs($novy->refresh());
        $missing = $this->getJson('/api/document-types/999999')->assertNotFound();
        $outside = $this->getJson("/api/document-types/{$this->contract->id}")->assertNotFound();
        $this->assertSame(str_replace('999999', 'ID', (string) $missing->json('message')), str_replace((string) $this->contract->id, 'ID', (string) $outside->json('message')), 'A type outside the role answers exactly like a missing one.');
        $this->assertNull($outside->json('data'));
        $this->getJson("/api/document-types/{$this->contract->id}?version=abc")->assertNotFound();
        $this->getJson('/api/document-types/999999?version=abc')->assertNotFound();

        $this->referent->documentTypes()->sync([$this->invoice->id, $this->contract->id]);
        Sanctum::actingAs($novy->refresh());
        $this->getJson("/api/document-types/{$this->contract->id}")->assertOk()->assertJsonPath('data.name', 'Smlouva');
    }

    public function test_the_screen_of_a_group_lists_its_allowed_types_and_a_foreign_group_answers_like_a_missing_one(): void
    {
        $this->assertSame(['Faktura Franty'], $this->listed($this->franta, "?group_id={$this->invoices}"));
        Sanctum::actingAs($this->franta);
        $this->getJson("/api/documents?group_id={$this->contracts}")->assertNotFound();
        $this->getJson('/api/documents?group_id=999999')->assertNotFound();
        $this->getJson('/api/documents?group_id=abc')->assertUnprocessable();

        $this->assertEqualsCanonicalizing(['Smlouva Pepy', 'Smlouva ke schválení'], $this->listed($this->pepa, "?group_id={$this->contracts}"));
        $this->assertSame([], $this->listed($this->pepa, "?group_id={$this->invoices}"), 'A group of an allowed type, nothing of his in it.');

        Sanctum::actingAs($this->franta);
        $this->getJson("/api/document-groups/{$this->invoices}")->assertOk()->assertExactJson(['data' => ['id' => $this->invoices, 'name' => 'Faktury', 'document_types' => [['id' => $this->invoice->id, 'name' => 'Faktura', 'active' => true]]]]);
        $this->getJson("/api/document-groups/{$this->contracts}")->assertNotFound();
        $this->getJson('/api/document-groups/999999')->assertNotFound();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/document-groups/{$this->contracts}")->assertOk()->assertJsonPath('data.document_types.0.name', 'Smlouva');

        $page = $this->actingAs($this->franta, 'web')->get('/documents?group='.$this->invoices)->assertOk();
        $page->assertSee("'/document-groups/' + digits(groupId)", false)->assertSee("api.push(['group_id', String(this.group.id)])", false)->assertSee('group.document_types.length > 1', false);
        $this->actingAs($this->franta, 'web')->get('/documents/create?group='.$this->invoices)->assertOk()->assertSee('limitToGroup()', false);
    }

    public function test_a_role_that_sees_all_documents_shows_earlier_documents_of_its_types_but_only_the_author_edits(): void
    {
        Role::query()->where('is_admin', false)->update(['sees_all_documents' => true]);
        $novy = User::factory()->create(['name' => 'Úplně nový']);
        $pepaInvoice = $this->documentOf($this->pepa, $this->invoice, Department::query()->firstOrFail(), 'Faktura Pepy');

        $this->assertEqualsCanonicalizing(['Faktura Franty', 'Smlouva Franty z doby, kdy ji směl', 'Smlouva Pepy', 'Smlouva ke schválení', 'Faktura Pepy'], $this->listed($novy), 'A new user of Uživatel sees every earlier document.');
        $this->assertEqualsCanonicalizing(['Faktura Franty', 'Faktura Pepy'], $this->listed($this->franta), 'Referent: all invoices, whoever created them.');
        $this->assertEqualsCanonicalizing(['Faktura Franty', 'Faktura Pepy'], $this->listed($this->franta, "?group_id={$this->invoices}"));
        $this->assertNotContains('Smlouva Pepy', $this->listed($this->franta), 'Still only the types of the role.');

        Sanctum::actingAs($novy->refresh());
        $this->getJson("/api/documents/{$this->pepaContract->id}")->assertOk();
        $this->getJson("/api/documents/{$this->pepaContract->id}/files")->assertOk();
        $this->putJson("/api/documents/{$this->pepaContract->id}", ['name' => 'Přepsáno', 'department_id' => $this->pepaContract->department_id, 'metadata' => ['invoice_number' => 'X']])->assertForbidden();
        $this->assertSame('Smlouva Pepy', $this->pepaContract->refresh()->name, 'Only the author and the administrator edit.');
        Sanctum::actingAs($this->franta->refresh());
        $this->getJson("/api/documents/{$this->pepaContract->id}")->assertNotFound();

        $this->referent->forceFill(['sees_all_documents' => false])->save();
        $this->assertSame(['Faktura Franty'], $this->listed($this->franta), 'Switched off: back to own and to approve, at once.');
    }

    public function test_with_sees_all_on_every_entry_point_opens_foreign_documents_of_allowed_types_and_actions_stay_with_the_author(): void
    {
        Storage::fake('documents');
        Role::query()->where('is_admin', false)->update(['sees_all_documents' => true]);
        $pepaInvoice = $this->documentOf($this->pepa, $this->invoice, Department::query()->firstOrFail(), 'Faktura Pepy');
        $file = (int) $this->actAs($this->pepa->refresh())->postFile($pepaInvoice, self::upload('sample.txt'))->assertCreated()->json('data.id');
        $pepaFile = (int) $this->actAs($this->pepa)->postFile($this->pepaContract, self::upload('sample.txt'))->assertCreated()->json('data.id');

        $this->assertEqualsCanonicalizing(['Faktura Franty', 'Faktura Pepy'], $this->listed($this->franta));
        $this->assertEqualsCanonicalizing(['Faktura Franty', 'Faktura Pepy'], $this->listed($this->franta, "?group_id={$this->invoices}"));
        $this->getJson("/api/documents?group_id={$this->contracts}")->assertNotFound();
        $this->assertSame(2, $this->getJson('/api/documents?per_page=1')->json('meta.total'), 'The count of the dashboard tile follows the same rule.');

        $matrix = [
            [$pepaInvoice, $file, 200, 'a foreign document of an allowed type'],
            [$this->pepaContract, $pepaFile, 404, 'a foreign document of a type the role does not allow'],
        ];
        foreach ($matrix as [$document, $fileId, $status, $why]) {
            foreach (['', '/files', "/files/$fileId", '/history', '/approval'] as $path) {
                $this->assertSame($status, $this->getJson("/api/documents/{$document->id}$path")->getStatusCode(), "$why: $path");
            }
            $this->assertSame($status === 200, app(DocumentAccess::class)->canView($this->franta, $document), $why);
            $denied = $status === 200 ? 403 : 404;
            $this->assertSame($denied, $this->putJson("/api/documents/{$document->id}", ['name' => 'Přepsáno', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'X']])->status(), "$why: edit");
            $this->assertSame($denied, $this->postJson("/api/documents/{$document->id}/submit")->status(), "$why: submit");
            $this->assertSame($denied, $this->postFile($document, self::upload('sample.txt'))->status(), "$why: upload");
            $this->assertSame($denied, $this->deleteJson("/api/documents/{$document->id}/files/$fileId")->status(), "$why: delete an attachment");
        }
        $this->assertSame(['Faktura Pepy', 'Smlouva Pepy'], [$pepaInvoice->refresh()->name, $this->pepaContract->refresh()->name]);
        $this->assertSame('draft', $pepaInvoice->status);

        $activity = array_column(array_filter((array) $this->getJson('/api/activity')->json('data.*.document')), 'name');
        $this->assertContains('Faktura Pepy', $activity, 'The activity shows the foreign document of an allowed type.');
        $this->assertNotContains('Smlouva Pepy', $activity);
        $this->assertSame([$this->toApprove->id], array_column(array_column((array) $this->getJson('/api/approvals/pending')->json('data'), 'document'), 'id'), 'Ke schválení stays only the steps of the user.');
        $this->postJson('/api/documents', $this->documentPayload($this->contract, Department::factory()->create()))->assertUnprocessable()->assertJsonPath('errors.document_type_id.0', __('dms.validation.type_not_allowed'));
        $this->postJson('/api/documents', $this->documentPayload($this->invoice, Department::factory()->create()))->assertCreated();

        $this->referent->forceFill(['sees_all_documents' => false])->save();
        Sanctum::actingAs($this->franta->refresh());
        $this->getJson("/api/documents/{$pepaInvoice->id}")->assertNotFound();
        $this->assertNotContains('Faktura Pepy', array_column(array_filter((array) $this->getJson('/api/activity')->json('data.*.document')), 'name'));
    }

    public function test_the_types_of_a_role_are_read_once_per_request_and_a_change_applies_to_the_next_one(): void
    {
        foreach (range(1, 12) as $i) {
            $this->documentOf($this->franta, $this->invoice, Department::query()->firstOrFail(), "Faktura $i");
        }
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            $queries += str_contains($query->sql, 'role_document_types') ? 1 : 0;
        });

        foreach (['/api/documents?per_page=100', '/api/activity', '/api/me', '/api/document-types'] as $uri) {
            $queries = 0;
            Sanctum::actingAs(User::query()->findOrFail($this->franta->id));
            $this->getJson($uri)->assertOk();
            $this->assertLessThanOrEqual(1, $queries, "$uri reads the types of the role at most once.");
        }

        $this->actAs($this->admin)->putJson("/api/admin/roles/{$this->referent->id}", ['name' => 'Referent', 'all_types' => false, 'document_type_ids' => [$this->contract->id]])->assertOk();
        $this->assertSame([$this->contract->id], $this->referent->refresh()->typeIds());
        $this->assertEqualsCanonicalizing(['Smlouva Franty z doby, kdy ji směl', 'Smlouva ke schválení'], $this->listed($this->franta), 'The next request uses the new types.');
    }

    public function test_a_change_of_role_applies_to_the_next_request(): void
    {
        $this->assertSame(['Faktura Franty'], $this->listed($this->franta));

        $this->franta->forceFill(['role_id' => $this->pepa->role_id])->save();
        $this->assertEqualsCanonicalizing(['Faktura Franty', 'Smlouva Franty z doby, kdy ji směl', 'Smlouva ke schválení'], $this->listed($this->franta));

        $this->referent->documentTypes()->sync([]);
        $this->franta->forceFill(['role_id' => $this->referent->id])->save();
        $this->assertSame([], $this->listed($this->franta));
        Sanctum::actingAs($this->franta->refresh());
        $this->getJson("/api/documents/{$this->frantaInvoice->id}")->assertOk();
        $this->assertSame([], $this->getJson('/api/me')->json('data.navigation.document_groups'));
    }
}
