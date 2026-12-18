<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentMetadataValidationTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $user;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->type = $this->makeType();
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @return TestResponse<Response>
     */
    private function storeWith(array $metadata): TestResponse
    {
        return $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => $metadata + ['invoice_number' => 'FV-1']]));
    }

    public function test_all_data_types_accept_valid_values_and_are_stored_with_their_json_types(): void
    {
        $department = Department::factory()->create();
        $approver = User::factory()->create();

        $this->storeWith([
            'quantity' => 12.5,
            'due_date' => '2026-10-31',
            'amount_total' => ['value' => 1250.4, 'currency' => 'EUR'],
            'payment_method' => 'cash',
            'cost_department' => $department->id,
            'approver' => $approver->id,
        ])->assertCreated();

        $this->assertSame([
            'invoice_number' => 'FV-1',
            'quantity' => 12.5,
            'due_date' => '2026-10-31',
            'amount_total' => ['value' => 1250.4, 'currency' => 'EUR'],
            'payment_method' => 'cash',
            'cost_department' => $department->id,
            'approver' => $approver->id,
        ], Document::firstOrFail()->metadata);
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function invalidValues(): array
    {
        return [
            'text as array' => ['invoice_number', ['x'], 'metadata.invoice_number'],
            'text as number' => ['invoice_number', 5, 'metadata.invoice_number'],
            'text too long' => ['invoice_number', str_repeat('a', 1001), 'metadata.invoice_number'],
            'number as string' => ['quantity', '12', 'metadata.quantity'],
            'number as text' => ['quantity', 'twelve', 'metadata.quantity'],
            'number as boolean' => ['quantity', true, 'metadata.quantity'],
            'number as array' => ['quantity', [1], 'metadata.quantity'],
            'number too big' => ['quantity', 1e16, 'metadata.quantity'],
            'date not iso' => ['due_date', '31.10.2026', 'metadata.due_date'],
            'date with time' => ['due_date', '2026-10-31T10:00:00', 'metadata.due_date'],
            'date impossible' => ['due_date', '2026-02-30', 'metadata.due_date'],
            'date as number' => ['due_date', 20261031, 'metadata.due_date'],
            'amount as number' => ['amount_total', 100, 'metadata.amount_total'],
            'amount value as string' => ['amount_total', ['value' => '100', 'currency' => 'CZK'], 'metadata.amount_total.value'],
            'amount without value' => ['amount_total', ['currency' => 'CZK'], 'metadata.amount_total.value'],
            'amount without currency' => ['amount_total', ['value' => 100], 'metadata.amount_total.currency'],
            'amount unknown currency' => ['amount_total', ['value' => 100, 'currency' => 'XXX'], 'metadata.amount_total.currency'],
            'amount lowercase currency' => ['amount_total', ['value' => 100, 'currency' => 'czk'], 'metadata.amount_total.currency'],
            'amount localised currency' => ['amount_total', ['value' => 100, 'currency' => 'Kč'], 'metadata.amount_total.currency'],
            'amount extra key' => ['amount_total', ['value' => 100, 'currency' => 'CZK', 'note' => 'x'], 'metadata.amount_total'],
            'select unknown option' => ['payment_method', 'card', 'metadata.payment_method'],
            'select different case' => ['payment_method', 'Cash', 'metadata.payment_method'],
            'select as array' => ['payment_method', ['cash'], 'metadata.payment_method'],
            'department as string' => ['cost_department', '1', 'metadata.cost_department'],
            'department unknown' => ['cost_department', 999999, 'metadata.cost_department'],
            'user as string' => ['approver', '1', 'metadata.approver'],
            'user unknown' => ['approver', 999999, 'metadata.approver'],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_each_data_type_rejects_invalid_values(string $key, mixed $value, string $error): void
    {
        $this->storeWith([$key => $value])->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_number_boundaries_and_integers_are_accepted(): void
    {
        $this->storeWith(['quantity' => 999999999999999])->assertCreated();
        $this->storeWith(['quantity' => -999999999999999])->assertCreated();
        $this->storeWith(['quantity' => 0])->assertCreated();
        $this->storeWith(['quantity' => 1000000000000000])->assertUnprocessable();
    }

    public function test_text_boundary_length_is_accepted(): void
    {
        $this->storeWith(['invoice_number' => str_repeat('a', 1000)])->assertCreated();
    }

    public function test_inactive_currency_is_rejected(): void
    {
        DB::table('currencies')->where('code', 'USD')->update(['active' => false]);

        $this->storeWith(['amount_total' => ['value' => 1, 'currency' => 'USD']])->assertUnprocessable()->assertJsonValidationErrors('metadata.amount_total.currency');
    }

    public function test_inactive_department_reference_is_rejected_for_a_new_document(): void
    {
        $inactive = Department::factory()->inactive()->create();

        $this->storeWith(['cost_department' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('metadata.cost_department');
    }

    public function test_unknown_keys_are_rejected_and_never_stored(): void
    {
        $response = $this->storeWith(['hacked' => 'x', 'invoice_number.extra' => 'y', '0' => 'z'])->assertUnprocessable();

        $response->assertJsonValidationErrors(['metadata.hacked', 'metadata.0']);
        $this->assertSame(__('dms.validation.unknown_metadata_key'), $response->json('errors')['metadata.hacked'][0]);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_list_instead_of_object_is_rejected(): void
    {
        $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => ['FV-1', 2]]))->assertUnprocessable()->assertJsonValidationErrors(['metadata.0', 'metadata.1']);
    }

    public function test_required_field_is_enforced_including_empty_and_whitespace_values(): void
    {
        foreach ([[], ['invoice_number' => null], ['invoice_number' => ''], ['invoice_number' => '   ']] as $metadata) {
            $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => $metadata]))->assertUnprocessable()->assertJsonValidationErrors('metadata.invoice_number');
        }
    }

    public function test_required_amount_select_and_reference_fields(): void
    {
        $type = $this->makeType([
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => true, 'options' => null],
            ['key' => 'kind', 'name' => 'Druh', 'data_type' => 'select', 'required' => true, 'options' => ['a']],
            ['key' => 'owner', 'name' => 'Vlastník', 'data_type' => 'user_ref', 'required' => true, 'options' => null],
        ]);

        $this->postJson('/api/documents', $this->documentPayload($type, null, ['metadata' => ['total' => ['value' => null, 'currency' => 'CZK']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['metadata.total.value', 'metadata.kind', 'metadata.owner']);
        $this->postJson('/api/documents', $this->documentPayload($type, null, ['metadata' => ['total' => [], 'kind' => 'a', 'owner' => $this->user->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('metadata.total');
        $this->postJson('/api/documents', $this->documentPayload($type, null, ['metadata' => ['total' => ['value' => 0, 'currency' => 'CZK'], 'kind' => 'a', 'owner' => $this->user->id]]))
            ->assertCreated();
    }

    public function test_optional_empty_values_are_not_stored(): void
    {
        $this->storeWith(['quantity' => null, 'due_date' => '', 'amount_total' => null, 'payment_method' => ''])->assertCreated();

        $this->assertSame(['invoice_number' => 'FV-1'], Document::firstOrFail()->metadata);
    }

    public function test_metadata_keys_are_stored_in_field_order(): void
    {
        $this->storeWith(['approver' => $this->user->id, 'quantity' => 1])->assertCreated();

        $this->assertSame(['invoice_number', 'quantity', 'approver'], array_keys(Document::firstOrFail()->metadata));
    }

    public function test_validation_errors_use_the_field_names_defined_by_the_admin(): void
    {
        $response = $this->storeWith(['quantity' => 'x'])->assertUnprocessable();

        $this->assertStringContainsString('Množství', $response->json('errors')['metadata.quantity'][0]);
    }

    public function test_xss_in_select_options_and_values_is_returned_as_data(): void
    {
        $type = $this->makeType([['key' => 'kind', 'name' => '<b>Druh</b>', 'data_type' => 'select', 'required' => true, 'options' => ['<script>x</script>']]]);

        $this->postJson('/api/documents', $this->documentPayload($type, null, ['metadata' => ['kind' => '<script>x</script>']]))
            ->assertCreated()->assertJsonPath('data.metadata.kind', '<script>x</script>');
    }

    public function test_update_validates_metadata_the_same_way(): void
    {
        $document = $this->makeDocument($this->user, $this->type);

        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'FV-1', 'quantity' => '1', 'unknown' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['metadata.quantity', 'metadata.unknown']);
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('metadata.invoice_number');
        $this->assertSame(['invoice_number' => 'FV-1'], $document->fresh()?->metadata);
    }

    public function test_update_keeps_a_deactivated_department_reference_but_rejects_a_new_inactive_one(): void
    {
        $kept = Department::factory()->create();
        $document = $this->makeDocument($this->user, $this->type, ['invoice_number' => 'FV-1', 'cost_department' => $kept->id]);
        $kept->update(['active' => false]);
        $other = Department::factory()->inactive()->create();
        $payload = fn (int $id) => ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'FV-1', 'cost_department' => $id]];

        $this->putJson("/api/documents/{$document->id}", $payload($kept->id))->assertOk();
        $this->putJson("/api/documents/{$document->id}", $payload($other->id))->assertUnprocessable()->assertJsonValidationErrors('metadata.cost_department');
    }
}
