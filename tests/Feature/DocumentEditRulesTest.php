<?php

namespace Tests\Feature;

use App\Documents\DocumentEditRules;
use App\Enums\DocumentStatus;
use App\Models\Currency;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 31, part A (T2): the rules of changing one document live in App\Documents\DocumentEditRules, which the form
 * of the detail (PUT /api/documents/{id}, inherited by the external PUT) and the bulk change share. Who may change a
 * document and in which state, which department it may get, and how the whole metadata is validated and normalized
 * outside a request; the references to an inactive department or user that stay valid come from the stored metadata,
 * never from the metadata after the change. The same values the form refuses are refused here, under the same keys.
 */
class DocumentEditRulesTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $author;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create();
        $this->type = $this->makeType();
    }

    private function rules(): DocumentEditRules
    {
        return app(DocumentEditRules::class);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function document(string $status = 'draft', array $metadata = ['invoice_number' => 'FV-1'], ?User $owner = null): Document
    {
        $document = $this->makeDocument($owner ?? $this->author, $this->type, $metadata);
        $document->forceFill(['status' => $status])->save();

        return $document;
    }

    /**
     * The keys of the errors validateMetadata() gives for the metadata, [] when it passes.
     *
     * @param  array<array-key, mixed>  $metadata
     * @return list<string>
     */
    private function errorsOf(Document $document, array $metadata): array
    {
        try {
            $this->rules()->validateMetadata($document, $metadata);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: string|null}>
     */
    public static function refusals(): array
    {
        return [
            'the author of a draft' => ['draft', false, null],
            'the author of a rejected one' => ['rejected', false, null],
            'the author of one in approval' => ['in_approval', false, DocumentEditRules::STATE],
            'the author of an approved one' => ['approved', false, DocumentEditRules::STATE],
            'another user of a draft' => ['draft', true, DocumentEditRules::FORBIDDEN],
            'another user of an approved one (403 before 409)' => ['approved', true, DocumentEditRules::FORBIDDEN],
        ];
    }

    #[DataProvider('refusals')]
    public function test_the_refusal_is_the_policy_update_first_then_the_state(string $status, bool $other, ?string $refusal): void
    {
        $document = $this->document($status);
        $user = $other ? User::factory()->create() : $this->author;

        $this->assertSame($refusal, $this->rules()->refusal($user, $document));
        $this->assertNull($this->rules()->refusal(User::factory()->admin()->create(), $this->document('draft')), 'The administrator changes any draft.');
        $this->assertSame($document->isEditable() ? null : DocumentEditRules::STATE, $this->rules()->refusal(User::factory()->admin()->create(), $document));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function states(): array
    {
        return array_combine(array_map(fn (DocumentStatus $status) => $status->value, DocumentStatus::cases()), array_map(fn (DocumentStatus $status) => [$status->value], DocumentStatus::cases()));
    }

    #[DataProvider('states')]
    public function test_the_business_partners_need_only_the_policy_counterparty_in_every_state(string $status): void
    {
        $document = $this->document($status);

        $this->assertNull($this->rules()->counterpartyRefusal($this->author, $document));
        $this->assertNull($this->rules()->counterpartyRefusal(User::factory()->admin()->create(), $document));
        $this->assertSame(DocumentEditRules::FORBIDDEN, $this->rules()->counterpartyRefusal(User::factory()->create(), $document));
    }

    /**
     * The answers of PUT /api/documents/{id} follow the refusal: 403 for FORBIDDEN, 409 for STATE, otherwise the change.
     */
    #[DataProvider('refusals')]
    public function test_the_form_answers_as_the_refusal_says(string $status, bool $other, ?string $refusal): void
    {
        $document = $this->document($status);
        Sanctum::actingAs($other ? User::factory()->create() : $this->author);

        $response = $this->putJson("/api/documents/{$document->id}", ['name' => 'Opraveno', 'department_id' => $document->department_id]);

        $response->assertStatus(match ($refusal) {
            DocumentEditRules::FORBIDDEN => 403,
            DocumentEditRules::STATE => 409,
            default => 200,
        });
    }

    public function test_a_department_is_allowed_when_it_is_active_or_the_current_one(): void
    {
        $current = Department::factory()->create();
        $document = Document::factory()->ownedBy($this->author)->create(['document_type_id' => $this->type->id, 'type_version' => $this->type->version, 'department_id' => $current->id, 'metadata' => ['invoice_number' => 'FV-1']]);
        $active = Department::factory()->create();
        $inactive = Department::factory()->inactive()->create();
        $current->update(['active' => false]);

        $this->assertTrue($this->rules()->departmentAllowed($document, $active->id));
        $this->assertTrue($this->rules()->departmentAllowed($document, $current->id), 'The current department stays allowed after it was deactivated.');
        $this->assertFalse($this->rules()->departmentAllowed($document, $inactive->id));
        $this->assertFalse($this->rules()->departmentAllowed($document, 999999));

        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $current->id])->assertOk();
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $active->id])->assertOk();
    }

    public function test_the_whole_metadata_is_validated_and_normalized_outside_a_request(): void
    {
        $department = Department::factory()->create();
        $approver = User::factory()->create();
        $document = $this->document();

        $normalized = $this->rules()->validateMetadata($document, [
            'approver' => $approver->id,
            'amount_total' => ['currency' => 'EUR', 'value' => 1250],
            'quantity' => null,
            'payment_method' => 'cash',
            'cost_department' => $department->id,
            'invoice_number' => 'FV-2',
            'due_date' => '2026-10-31',
        ]);

        $this->assertSame([
            'invoice_number' => 'FV-2',
            'due_date' => '2026-10-31',
            'amount_total' => ['value' => 1250, 'currency' => 'EUR'],
            'payment_method' => 'cash',
            'cost_department' => $department->id,
            'approver' => $approver->id,
        ], $normalized, 'In the order of the fields, an amount as value and currency, an empty value left out.');
        $this->assertSame(['invoice_number' => 'FV-1'], $this->rules()->validateMetadata($document, ['invoice_number' => 'FV-1', 'quantity' => null]));
    }

    /**
     * Every value the form refuses (DocumentMetadataValidationTest) is refused outside a request under the same key, so
     * a bulk change never stores what the detail would not store.
     */
    #[DataProviderExternal(DocumentMetadataValidationTest::class, 'invalidValues')]
    public function test_every_value_the_form_refuses_is_refused_under_the_same_key(string $key, mixed $value, string $error): void
    {
        $document = $this->document();
        $metadata = [$key => $value] + ['invoice_number' => 'FV-1'];

        $this->assertContains($error, $this->errorsOf($document, $metadata));

        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => $metadata])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertSame(['invoice_number' => 'FV-1'], $document->fresh()?->metadata);
    }

    public function test_a_number_as_text_an_unknown_key_and_a_missing_required_field_are_refused(): void
    {
        $document = $this->document();

        $this->assertSame(['metadata.quantity'], $this->errorsOf($document, ['invoice_number' => 'FV-1', 'quantity' => '1250']), 'A number as text is refused like PUT (numeric:strict).');
        $this->assertSame(['metadata.unknown'], $this->errorsOf($document, ['invoice_number' => 'FV-1', 'unknown' => 1]));
        $this->assertSame(['metadata.invoice_number'], $this->errorsOf($document, ['quantity' => 2]));
        $this->assertSame(['metadata.invoice_number'], $this->errorsOf($document, ['invoice_number' => null]), 'Clearing a required field is refused.');
        $this->assertSame(['metadata.invoice_number'], $this->errorsOf($document, []));
    }

    public function test_an_inactive_currency_stored_before_is_refused_like_the_detail_does(): void
    {
        Currency::query()->where('code', 'EUR')->update(['active' => true]);
        $document = $this->document('draft', ['invoice_number' => 'FV-1', 'amount_total' => ['value' => 100, 'currency' => 'EUR']]);
        Currency::query()->where('code', 'EUR')->update(['active' => false]);
        $merged = [...$document->metadata, 'quantity' => 3];

        $this->assertSame(['metadata.amount_total.currency'], $this->errorsOf($document, $merged), 'Another field that is not valid any more blocks the whole metadata (upřesnění 6 B).');
        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => $merged])->assertUnprocessable()->assertJsonValidationErrors('metadata.amount_total.currency');
    }

    public function test_the_errors_name_the_fields_of_the_type(): void
    {
        $document = $this->document();

        try {
            $this->rules()->validateMetadata($document, ['invoice_number' => 'FV-1', 'quantity' => 'mnoho']);
            $this->fail('The metadata is refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Množství', $e->errors()['metadata.quantity'][0]);
        }
        $this->assertSame('Množství', $this->rules()->attributes($document)['metadata.quantity']);
    }

    /**
     * T2: the kept references come from the stored metadata (the row locked before the change), never from the metadata
     * after the change: a new value of a reference field must point to an active department or user, as in the detail.
     */
    public function test_the_references_kept_come_from_the_stored_metadata_never_from_the_merged_one(): void
    {
        $kept = Department::factory()->create();
        $keptUser = User::factory()->create();
        $document = $this->document('draft', ['invoice_number' => 'FV-1', 'cost_department' => $kept->id, 'approver' => $keptUser->id]);
        $kept->update(['active' => false]);
        $keptUser->update(['active' => false]);
        $otherInactive = Department::factory()->inactive()->create();
        $otherUser = User::factory()->inactive()->create();

        $this->assertSame([], $this->errorsOf($document, [...$document->metadata, 'quantity' => 1]), 'Stored references to an inactive department and user stay valid.');
        $this->assertSame(['metadata.cost_department'], $this->errorsOf($document, [...$document->metadata, 'cost_department' => $otherInactive->id]));
        $this->assertSame(['metadata.approver'], $this->errorsOf($document, [...$document->metadata, 'approver' => $otherUser->id]));

        $merged = $document->replicate();
        $merged->metadata = [...$document->metadata, 'cost_department' => $otherInactive->id];
        $this->assertSame([], $this->errorsOf($merged, $merged->metadata), 'Rules built from the merged metadata would keep the new inactive reference: the caller passes the stored row.');
        $this->assertSame(['metadata.cost_department'], $this->errorsOf($document, $merged->metadata));

        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => $merged->metadata])->assertUnprocessable()->assertJsonValidationErrors('metadata.cost_department');
    }

    public function test_the_schema_is_the_one_of_the_documents_type_version_read_once(): void
    {
        $document = $this->document();
        $this->type->replaceFields([...self::invoiceFields(), ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $newer = $this->makeDocument($this->author, $this->type->fresh());

        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            if (str_contains($query->sql, 'from `document_type_fields`')) {
                $reads++;
            }
        });
        $rules = $this->rules();

        $this->assertSame(['metadata.note'], array_keys(array_diff_key($rules->metadataRules($newer), $rules->metadataRules($document))));
        $this->assertSame(['invoice_number' => 'FV-1', 'note' => 'x'], $rules->validateMetadata($newer, ['invoice_number' => 'FV-1', 'note' => 'x']));
        $this->assertSame(['invoice_number' => 'FV-2'], $rules->validateMetadata($document, ['invoice_number' => 'FV-2']));
        $this->assertSame(2, $reads, 'One read of the fields per type version and instance.');
        $this->assertSame(['metadata.note'], $this->errorsOf($document, ['invoice_number' => 'FV-1', 'note' => 'x']), 'A field of a newer version is unknown in the older one.');
    }

    public function test_normalize_keeps_only_the_fields_in_their_order_and_leaves_out_empty_values(): void
    {
        $document = $this->document();

        $this->assertSame(
            ['invoice_number' => 'FV-1', 'quantity' => 1250, 'amount_total' => ['value' => 1250, 'currency' => 'CZK']],
            $this->rules()->normalize($document, ['amount_total' => ['currency' => 'CZK', 'value' => 1250], 'due_date' => null, 'quantity' => 1250, 'invoice_number' => 'FV-1', 'unknown' => 'x']),
        );
    }
}
