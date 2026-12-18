<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 14: search follows the role alone — the filter is in SQL, so the totals and pages never count a
 * document the role does not allow, not even one the user takes part in.
 */
class RoleSearchAccessTest extends TestCase
{
    use BuildsApprovals, BuildsSearchData, CommitsFulltextData;

    public function test_search_finds_only_types_the_role_allows_and_counts_only_them(): void
    {
        Storage::fake('documents');
        $invoice = $this->makeType();
        $contract = $this->makeType();
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent']);
        $referent->documentTypes()->sync([$invoice->id]);
        $franta = User::factory()->create(['role_id' => $referent->id]);
        $department = Department::factory()->create();
        $this->makeWorkflow($department, [['Referent', [$franta]]]);

        $own = $this->searchable($franta, 'Borůvková faktura', 'BOR-1', $invoice, $department);
        $ownContract = $this->searchable($franta, 'Borůvková smlouva vlastní', 'BOR-2', $contract, $department);
        $foreign = $this->searchable(User::factory()->create(), 'Borůvková smlouva ke schválení', 'BOR-3', $contract, $department);
        $this->indexedFile($foreign, 'příloha s borůvkovým textem ze dne 17. 10. 2026');
        $foreign->forceFill(['metadata' => ['invoice_number' => 'FV-3']])->save();
        $this->actAs(User::query()->findOrFail($foreign->created_by))->postJson("/api/documents/{$foreign->id}/submit")->assertOk();

        foreach (['borůvková', 'BOR', 'borůvkovým', 'smlouva', 'textem', '2026-10-17', 'textem 17. října 2026'] as $query) {
            $response = $this->search($query, ['per_page' => 1], $franta)->assertOk();
            $this->assertNotContains($ownContract->id, $this->ids($response), $query);
            $this->assertNotContains($foreign->id, $this->ids($response), "$query: a participant does not find it in search");
            $this->assertSame(in_array($query, ['borůvková', 'BOR', 'borůvkovým'], true) ? 1 : 0, $response->json('meta.total'), "$query: the total counts only allowed types");
        }
        $this->search('borůvková', [], $franta)->assertJsonPath('data.0.id', $own->id)->assertJsonPath('meta.last_page', 1);
        $this->search('borůvková', ['document_type_id' => $contract->id], $franta)->assertJsonPath('meta.total', 0);
        $this->actAs($franta)->getJson("/api/documents/{$foreign->id}")->assertOk();

        $franta->forceFill(['role_id' => Role::defaultRole()?->id])->save();
        $this->assertEqualsCanonicalizing([$own->id, $ownContract->id, $foreign->id], $this->ids($this->search('borůvková', [], $franta->refresh())), 'All types again, at once.');
    }

    public function test_with_sees_all_search_finds_and_counts_foreign_documents_of_allowed_types_only(): void
    {
        Storage::fake('documents');
        $invoice = $this->makeType();
        $contract = $this->makeType();
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent', 'sees_all_documents' => true]);
        $referent->documentTypes()->sync([$invoice->id]);
        $franta = User::factory()->create(['role_id' => $referent->id]);
        $pepa = User::factory()->create();
        $department = Department::factory()->create();

        $own = $this->searchable($franta, 'Ostružinová faktura vlastní', 'OST-1', $invoice, $department);
        $foreignInvoice = $this->searchable($pepa, 'Ostružinová faktura Pepy', 'OST-2', $invoice, $department);
        $foreignContract = $this->searchable($pepa, 'Ostružinová smlouva Pepy', 'OST-3', $contract, $department);
        $this->indexedFile($foreignInvoice, 'příloha s ostružinovým textem ze dne 17. 10. 2026');
        $this->indexedFile($foreignContract, 'příloha s ostružinovým textem ze dne 17. 10. 2026');

        foreach (['ostružinová' => [$own->id, $foreignInvoice->id], 'OST' => [$own->id, $foreignInvoice->id], 'ostružinovým' => [$own->id, $foreignInvoice->id], 'smlouva' => [], 'textem' => [$foreignInvoice->id], 'October 17, 2026' => [$foreignInvoice->id], 'textem 17.10.2026' => [$foreignInvoice->id]] as $query => $expected) {
            $this->assertEqualsCanonicalizing($expected, $this->ids($this->search($query, [], $franta)->assertOk()), $query);
            $this->assertSame(count($expected), $this->search($query, ['per_page' => 1], $franta)->json('meta.total'), "$query: the total counts the foreign documents of allowed types");
        }
        $this->search('ostružinová', ['document_type_id' => $contract->id], $franta)->assertJsonPath('meta.total', 0);

        $referent->forceFill(['sees_all_documents' => false])->save();
        $this->assertSame([$own->id], $this->ids($this->search('ostružinová', [], $franta->refresh())), 'Switched off: only own documents again.');
        $this->assertSame(1, $this->search('ostružinová', ['per_page' => 1], $franta)->json('meta.total'));
    }
}
