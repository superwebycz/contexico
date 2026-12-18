<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\DocumentLinks;
use App\Enums\DocumentStatus;
use App\Jobs\SyncCounterpartyDocuments;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Department;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\RememberedName;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A6: POST /api/admin/counterparties/{counterparty}/merge with {into_id}, administrator only. The
 * answer taken of an identifier leads the administrator to the other counterparty, also one without documents, and the
 * merge finishes there; the merge goes through DocumentLinks, which points the remembered names of the source to the
 * target (P-26). Neither side may be merged already (merged), never a counterparty with itself (same), never a target
 * that does not exist (not_found); irreversible, audited with counts only, and above DocumentLinks::AT_ONCE documents
 * the recheck of their links goes to the queue (meta.queued).
 */
class CounterpartyMergeTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->ours();
    }

    private function invoiceParty(string ...$written): int
    {
        return $this->counterpartyOn($this->partyDocument($this->invoice, $this->admin), ...$written);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function postAs(User $user, string $url, array $body): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson($url, $body);
    }

    private function rememberedName(string $name, ?string $ico, ?string $dic = null): RememberedName
    {
        $remembered = app(DocumentLinks::class)->createName($this->requestBy($this->admin), $this->admin, $name, $ico, $dic);
        $this->assertInstanceOf(RememberedName::class, $remembered);

        return $remembered->fresh() ?? $remembered;
    }

    public function test_taken_leads_the_administrator_to_a_counterparty_without_documents_and_the_merge_finishes_there(): void
    {
        $alfa = $this->invoiceParty('company 41862739');
        $holding = $this->rememberedName('Alfa Holding s.r.o.', '47290615');
        $w = (int) $holding->counterparty_id;
        $this->assertSame([], $this->documentsOf($w), 'The counterparty of the remembered name has no documents.');

        $taken = $this->postAs($this->admin, "/api/admin/counterparties/$alfa/identifiers", ['kind' => 'company', 'value' => '472 90 615'])->assertUnprocessable();
        $this->assertSame(['code' => 'taken', 'message' => __('dms.counterparties.errors.taken'), 'counterparty_id' => $w], $taken->json('error'), 'The answer names the other counterparty.');
        Sanctum::actingAs($this->admin);
        $this->assertSame([$w => 0], array_column($this->getJson('/api/counterparties?without_documents=1')->assertOk()->json('data'), 'documents_count', 'id'), 'The administrator finds it among those without documents.');
        $this->assertSame(['company 47290615'], array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], $this->getJson("/api/counterparties/$w")->assertOk()->json('data.identifiers')));

        $merged = $this->postAs($this->admin, "/api/admin/counterparties/$w/merge", ['into_id' => $alfa])->assertOk();
        $this->assertSame([$alfa, ['requested_id' => $w, 'queued' => false]], [$merged->json('data.id'), $merged->json('meta')], 'The answer is the page of the target.');
        $this->assertSame(['company 41862739', 'company 47290615'], array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], $merged->json('data.identifiers')));
        $this->assertSame([['id' => $holding->id, 'name' => 'Alfa Holding s.r.o.']], $merged->json('data.other_names'), 'The remembered name went with it.');
        $this->assertSame($alfa, RememberedName::query()->findOrFail($holding->id)->counterparty_id, 'remembered_names.counterparty_id points to the target.');
        $this->assertSame([$alfa, $w], [$this->getJson("/api/counterparties/$w")->assertOk()->json('data.id'), $this->getJson("/api/counterparties/$w")->json('meta.requested_id')]);
        $this->assertSame([$alfa], array_column($this->getJson('/api/counterparties')->json('data'), 'id'));

        $this->postAs($this->admin, "/api/admin/counterparties/$alfa/identifiers", ['kind' => 'company', 'value' => '47290615'])->assertUnprocessable()
            ->assertExactJson(['error' => ['code' => 'taken', 'message' => __('dms.counterparties.errors.taken')]]);
        $this->assertSame([['counterparty.merged', ['into_id' => $alfa, 'count' => 0, 'identifiers' => 1, 'merges' => 0], $this->admin->id]],
            array_values(array_map(fn (AuditEvent $event) => [$event->event, $event->context, $event->actor_id], AuditEvent::query()->where('event', 'counterparty.merged')->where('subject_type', AuditLog::SUBJECT_COUNTERPARTY)->where('subject_id', $w)->get()->all())),
            'Counts only, never a name or an identifier.');
    }

    public function test_the_merge_refuses_the_same_a_merged_or_a_missing_counterparty_and_a_user(): void
    {
        $x = $this->invoiceParty('company 41862739');
        $y = $this->invoiceParty('vat GB318407265');
        $z = $this->invoiceParty('company 52714069');
        $named = $this->rememberedName('Ypsilon Joinery Ltd', null, 'GB318407265');
        $this->assertSame($y, $named->counterparty_id);
        $user = $this->userOfTypes($this->invoice);

        $this->postAs($user, "/api/admin/counterparties/$y/merge", ['into_id' => $x])->assertForbidden();
        $this->postAs($this->admin, '/api/admin/counterparties/999999/merge', ['into_id' => $x])->assertNotFound();
        $this->postAs($this->admin, '/api/admin/counterparties/0/merge', ['into_id' => $x])->assertNotFound();
        foreach ([[], ['into_id' => 'abc'], ['into_id' => 0], ['into_id' => [1]], ['into_id' => '99999999999999999999']] as $body) {
            $this->postAs($this->admin, "/api/admin/counterparties/$y/merge", $body)->assertUnprocessable()->assertJsonValidationErrors('into_id');
        }
        $refusal = fn (int $source, int $into) => $this->postAs($this->admin, "/api/admin/counterparties/$source/merge", ['into_id' => $into])->assertUnprocessable()->json('error');
        $this->assertSame(['code' => 'same', 'message' => __('dms.counterparties.errors.same')], $refusal($y, $y));
        $this->assertSame(['code' => 'not_found', 'message' => __('dms.counterparties.errors.not_found')], $refusal($y, 999999));
        $this->assertSame(0, AuditEvent::query()->where('event', 'counterparty.merged')->count());

        $this->postAs($this->admin, "/api/admin/counterparties/$y/merge", ['into_id' => $x])->assertOk();
        $this->assertSame($x, RememberedName::query()->findOrFail($named->id)->counterparty_id);
        $this->assertSame('merged', $refusal($y, $z)['code'], 'A merged source, also by a page that is out of date.');
        $this->assertSame('merged', $refusal($z, $y)['code'], 'A merged target.');
        $this->assertSame('merged', $refusal($y, $x)['code'], 'A merged source into its own target.');
        $this->assertSame('merged', $refusal($x, $y)['code'], 'A target merged into the source itself.');
        $this->assertSame([null, $x], [Counterparty::query()->findOrFail($z)->merged_into_id, Counterparty::query()->findOrFail($y)->merged_into_id], 'Nothing else merged.');
        $this->assertSame(1, AuditEvent::query()->where('event', 'counterparty.merged')->count());

        $this->postAs($this->admin, "/api/admin/counterparties/$x/merge", ['into_id' => $z])->assertOk()->assertJsonPath('data.id', $z);
        $this->assertSame([$z, $z], [Counterparty::query()->findOrFail($x)->merged_into_id, Counterparty::query()->findOrFail($y)->merged_into_id], 'The earlier merge follows to the new target.');
        $this->assertSame($z, RememberedName::query()->findOrFail($named->id)->counterparty_id, 'The remembered names of the source point to the target (rewritten by DocumentLinks).');

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/admin/counterparties/$z/merge", ['into_id' => $x])->assertUnauthorized();
    }

    public function test_the_merge_answers_queued_when_the_links_of_more_than_five_hundred_documents_are_rechecked_in_the_queue(): void
    {
        $x = $this->invoiceParty('company 41862739');
        $y = $this->invoiceParty('vat GB318407265');
        $department = Department::query()->value('id');
        $now = Carbon::now();
        DB::table('documents')->insert(array_map(fn (int $n) => ['document_type_id' => $this->invoice->id, 'type_version' => $this->invoice->version, 'department_id' => $department, 'name' => "Hromadný doklad $n",
            'status' => DocumentStatus::Draft->value, 'metadata' => '[]', 'created_by' => $this->admin->id, 'created_at' => $now, 'updated_at' => $now], range(1, DocumentLinks::AT_ONCE + 1)));
        $many = array_map('intval', DB::table('documents')->where('name', 'like', 'Hromadný doklad %')->pluck('id')->all());
        foreach (array_chunk($many, 200) as $chunk) {
            DocumentCounterparty::query()->insert(array_map(fn (int $id) => ['document_id' => $id, 'counterparty_id' => $y, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $this->admin->id, 'created_at' => $now], $chunk));
        }
        $queue = Queue::fake();

        $merged = $this->postAs($this->admin, "/api/admin/counterparties/$y/merge", ['into_id' => $x])->assertOk();
        $this->assertSame([$x, DocumentLinks::AT_ONCE + 3, ['requested_id' => $y, 'queued' => true]], [$merged->json('data.id'), $merged->json('data.documents_count'), $merged->json('meta')]);
        $this->assertCount(1, $queue->pushed(SyncCounterpartyDocuments::class));
        $this->assertSame(['source' => DocumentCounterparty::MANUAL], Arr::only((array) DocumentCounterparty::query()->where('document_id', $many[0])->sole()->toArray(), ['source']), 'A manual row stays manual.');
    }
}
