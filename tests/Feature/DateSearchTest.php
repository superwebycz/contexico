<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 16, part C: a date written differently in the query and in the document still finds it. The dates
 * of a document live in document_dates and follow its name, metadata, summary and attachment texts.
 */
class DateSearchTest extends TestCase
{
    use BuildsDocuments, BuildsSearchData, CommitsFulltextData;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create();
    }

    public function test_a_date_written_differently_finds_the_document_and_the_snippet_marks_it(): void
    {
        $document = $this->searchable($this->user, 'Faktura Alza');
        $file = $this->indexedFile($document, 'Datum vystavení: 17. října 2026, splatnost 31. 10. 2026');
        $this->indexedFile($this->searchable($this->user, 'Faktura Datart'), 'Datum vystavení: 18. října 2026');

        foreach (['17.10.2026', '17. 10. 2026', '17. října 2026', '2026-10-17', 'October 17, 2026', '17 Oct 2026', '17 October 2026', '10/17/2026'] as $query) {
            $hit = $this->search($query, [], $this->user)->assertOk()->assertJsonPath('meta.total', 1)->json('data.0');
            $this->assertSame($document->id, $hit['id'], $query);
            $this->assertSame([['source' => 'file', 'file_id' => $file->id, 'name' => $file->original_name]], $hit['matched_in'], $query);
            $this->assertSame(['17. října 2026'], self::marked($hit['snippet']), $query);
        }

        $this->assertSame([], $this->ids($this->search('19.10.2026', [], $this->user)), 'Another date finds nothing.');
    }

    public function test_an_ambiguous_slash_date_is_found_by_both_readings_only(): void
    {
        $document = $this->searchable($this->user, 'Nájemní smlouva');
        $this->indexedFile($document, 'Podepsáno 03/04/2026');

        foreach (['3. 4. 2026', '4. 3. 2026', '2026-03-04', 'April 3, 2026', '03/04/2026'] as $query) {
            $this->assertSame([$document->id], $this->ids($this->search($query, [], $this->user)), $query);
        }
        $this->assertSame([], $this->ids($this->search('5. 4. 2026', [], $this->user)));
    }

    public function test_a_query_with_a_date_and_words_needs_the_date_and_ranks_by_the_words(): void
    {
        $match = $this->searchable($this->user, 'Faktura za elektřinu');
        $file = $this->indexedFile($match, 'vystaveno 17. 10. 2026');
        $this->indexedFile($this->searchable($this->user, 'Faktura za elektřinu'), 'vystaveno 18. 10. 2026');
        $plain = $this->searchable($this->user, 'Dobropis 17. 10. 2026');

        $this->assertSame([$match->id, $plain->id], $this->ids($this->search('elektřina 17. října 2026', [], $this->user)), 'The same words with another date are not found.');
        $this->assertSame([$plain->id, $match->id], $this->ids($this->search('dobropis 2026-10-17', [], $this->user)), 'The words rank, the date is required.');
        $this->assertSame([['source' => 'name'], ['source' => 'file', 'file_id' => $file->id, 'name' => $file->original_name]], $this->search('elektřina 17.10.2026', [], $this->user)->json('data.0.matched_in'));
    }

    public function test_a_date_field_is_found_the_same_way(): void
    {
        $type = $this->makeType(self::invoiceFields());
        Sanctum::actingAs($this->user);
        $id = (int) $this->postJson('/api/documents', $this->documentPayload($type, Department::factory()->create(), ['metadata' => ['invoice_number' => 'FV-7', 'due_date' => '2026-10-17']]))->assertCreated()->json('data.id');

        $hit = $this->search('splatnost 17. října 2026', [], $this->user)->assertJsonPath('meta.total', 1)->json('data.0');
        $this->assertSame($id, $hit['id']);
        $this->assertSame([['source' => 'metadata']], $hit['matched_in']);
        $this->assertSame(['2026-10-17'], self::marked($hit['snippet']));

        $this->putJson("/api/documents/$id", ['name' => 'Faktura FV-7', 'department_id' => Document::query()->findOrFail($id)->department_id, 'metadata' => ['invoice_number' => 'FV-7', 'due_date' => '2026-11-30']])->assertOk();
        $this->assertSame([], $this->ids($this->search('17.10.2026', [], $this->user)), 'A changed date field takes the old date away.');
        $this->assertSame([$id], $this->ids($this->search('November 30, 2026', [], $this->user)));
    }

    public function test_dates_follow_the_attachments_and_the_rebuild_is_idempotent(): void
    {
        $document = $this->searchable($this->user, 'Smlouva');
        $file = $this->indexedFile($document, 'účinnost od 1. ledna 2027');
        $this->assertSame([$document->id], $this->ids($this->search('2027-01-01', [], $this->user)));

        $this->deleteJson("/api/documents/{$document->id}/files/{$file->id}")->assertNoContent();
        $this->assertSame([], $this->ids($this->search('2027-01-01', [], $this->user)), 'A removed attachment takes its dates away.');

        $document->forceFill(['name' => 'Smlouva ze dne 2. 1. 2027', 'summary' => 'Platí do 31. prosince 2027.'])->save();
        $this->assertSame([$document->id], $this->ids($this->search('January 2, 2027', [], $this->user)));
        $this->assertSame([['source' => 'summary']], $this->search('2027-12-31', [], $this->user)->json('data.0.matched_in'));

        $before = DB::table('document_dates')->orderBy('document_id')->orderBy('date')->get()->map(fn (object $row) => (array) $row)->all();
        DB::table('document_dates')->delete();
        $this->assertSame(0, Artisan::call('contexico:index-files', ['--dates' => true]));
        $this->assertStringContainsString('Rebuilt the dates of 1 document(s).', Artisan::output());
        $this->assertSame(0, Artisan::call('contexico:index-files', ['--dates' => true]));
        $this->assertSame($before, DB::table('document_dates')->orderBy('document_id')->orderBy('date')->get()->map(fn (object $row) => (array) $row)->all(), 'The rebuild gives the same dates every time.');
        $this->assertSame(2, count($before));
    }
}
