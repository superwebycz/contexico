<?php

namespace Tests\Feature;

use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsPackages;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 27, Kvalita / Konzumenti: the six Office and OpenDocument fixtures uploaded through the API and read by the
 * real reader in its subprocess are found in the Dokumenty list (GET /api/documents?q=) by a word inside, in Czech with
 * and without diacritics and in English, with the attachment where the word was found; what the reader leaves out
 * (deleted revisions, comments) is not found, and the date of the workbook is a date of the document.
 */
#[Group('extraction-binaries')]
class PackageTextSearchTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, BuildsPackages, CommitsFulltextData;

    private const FIXTURES = ['package-text.docx', 'package-sheet.xlsx', 'package-slides.pptx', 'package-text.odt', 'package-sheet.ods', 'package-slides.odp'];

    private User $user;

    /**
     * @var array<string, Document> by fixture
     */
    private array $documents = [];

    /**
     * @var array<string, DocumentFile> by fixture
     */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
        Storage::fake('documents');
        $temp = storage_path('framework/testing/package-search-'.getmypid());
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($temp));
        config(['contexico.extraction.temp_dir' => $temp]);
        $this->user = User::factory()->create();
        $type = $this->makeType();
        Sanctum::actingAs($this->user);

        foreach (self::FIXTURES as $fixture) {
            $document = $this->makeDocument($this->user, $type);
            $document->forceFill(['name' => 'Příloha '.strtoupper(pathinfo($fixture, PATHINFO_EXTENSION))])->save();
            $id = (int) $this->postFile($document, self::upload($fixture))->assertCreated()->json('data.id');
            $this->runExtraction($id);
            $this->documents[$fixture] = $document;
            $this->files[$fixture] = DocumentFile::query()->findOrFail($id);
        }
    }

    /**
     * Fixtures of the documents the Dokumenty list finds for the text, in the order of the fixtures.
     *
     * @return list<string>
     */
    private function found(string $q): array
    {
        $ranked = $this->ranked($q);

        return array_values(array_filter(self::FIXTURES, fn (string $fixture) => in_array($fixture, $ranked, true)));
    }

    /**
     * Fixtures of the documents the Dokumenty list finds for the text, best first.
     *
     * @return list<string>
     */
    private function ranked(string $q): array
    {
        $byId = array_flip(array_map(fn (Document $document) => $document->id, $this->documents));

        return array_values(array_map(fn (array $row) => (string) $byId[(int) $row['id']], (array) $this->getJson('/api/documents?'.http_build_query(['q' => $q]))->assertOk()->json('data')));
    }

    /**
     * The row of the document in the list found by the text.
     *
     * @return array<string, mixed>
     */
    private function row(string $q, string $fixture): array
    {
        foreach ((array) $this->getJson('/api/documents?'.http_build_query(['q' => $q]))->assertOk()->json('data') as $row) {
            if ((int) $row['id'] === $this->documents[$fixture]->id) {
                return $row;
            }
        }
        $this->fail("$fixture is not found by $q.");
    }

    public function test_every_office_attachment_is_read_by_the_reader_and_found_by_a_word_inside(): void
    {
        foreach ($this->files as $fixture => $file) {
            $text = $this->textOf($file);
            $this->assertSame([ExtractionStatus::Done, ExtractionMethod::Office, false], [$text->status, $text->method, $text->content_truncated], $fixture);
        }

        $this->assertSame(['package-text.docx', 'package-text.odt'], $this->found('šafránovka'), 'Czech with diacritics.');
        $this->assertSame(['package-text.docx', 'package-text.odt'], $this->found('safranovka'), 'Czech without diacritics.');
        $this->assertSame(['package-slides.pptx', 'package-slides.odp'], $this->found('"Purchase order"'), 'English, from the notes of the speaker, word for word.');
        $this->assertEqualsCanonicalizing(['package-slides.pptx', 'package-slides.odp'], array_slice($this->ranked('Purchase order'), 0, 2), 'Both words first, the Word files with "Order" only after them.');
        $this->assertEqualsCanonicalizing(['package-text.docx', 'package-text.odt'], array_slice($this->ranked('Purchase order'), 2), 'The Word files contain "Order".');
        $this->assertSame(['package-sheet.xlsx', 'package-sheet.ods'], $this->found('jantarek'), 'The second sheet.');
        $this->assertSame(['package-sheet.xlsx', 'package-sheet.ods'], $this->found('skrytovka'), 'The hidden sheet.');
        $this->assertSame(['package-slides.pptx', 'package-slides.odp'], $this->found('skrytoslajd'), 'The hidden slide.');
        $this->assertSame(['package-text.docx', 'package-text.odt'], $this->found('heronvale'), 'The header.');
        $this->assertSame(['package-text.docx', 'package-text.odt'], $this->found('ivorystrand'), 'The inserted revision.');
        foreach (['delquorin', 'remarkova', 'poznamkovec', 'prezkoment'] as $word) {
            $this->assertSame([], $this->found($word), "$word: deleted revisions and comments are not read.");
        }

        foreach (['šafránovka', 'safranovka'] as $q) {
            $row = $this->row($q, 'package-text.docx');
            $this->assertContains(['source' => 'file', 'file_id' => $this->files['package-text.docx']->id, 'name' => 'package-text.docx'], $row['matched_in'], $q);
            $this->assertSame(['šafránovka'], array_values(array_column(array_filter((array) $row['snippet'], fn (array $part) => $part['match']), 'text')), $q);
        }
        $row = $this->row('Purchase order', 'package-slides.pptx');
        $this->assertContains(['source' => 'file', 'file_id' => $this->files['package-slides.pptx']->id, 'name' => 'package-slides.pptx'], $row['matched_in']);
    }

    public function test_the_date_of_a_workbook_is_a_date_of_the_document_and_times_are_not(): void
    {
        $dates = fn (string $fixture) => DB::table('document_dates')->where('document_id', $this->documents[$fixture]->id)->orderBy('date')->pluck('date')->all();

        $this->assertSame(['2026-10-17'], $dates('package-sheet.xlsx'), 'The ISO date and the date with time of the cells; 14:30 and 26:30 are no dates.');
        $this->assertSame(['2026-10-17'], $dates('package-sheet.ods'));
        $this->assertContains('package-sheet.xlsx', $this->found('17. 10. 2026'));
        $this->assertSame([], $this->found('30. 12. 1899'), 'A time is never the date of 1899.');
    }
}
