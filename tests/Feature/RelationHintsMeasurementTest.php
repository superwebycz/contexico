<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Documents\RelationHints;
use App\Enums\ModuleStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ExtractInboxItemText;
use App\Models\ApiClient;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\InboxItem;
use App\Models\Module;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Milestone 19, part B2 measured on the set in tests/Fixtures/linking (relations_without_number): every mention of a
 * document without a number (Czech and English, with and without a counterparty) arrives as a new incoming item with the
 * text of its document; the module answers what its evaluation case expects (the fake provider of the module), the core
 * checks it, copies it at filing as to the document of the set and finds the candidates. The right document is among
 * them in every case, the candidates are exactly the expected ones, the distractors never, and nothing links by itself.
 */
class RelationHintsMeasurementTest extends TestCase
{
    use BuildsInbox, BuildsLinks, CommitsFulltextData;

    public function test_the_right_document_is_among_the_candidates_of_every_mention_and_no_link_is_made(): void
    {
        ['types' => $types, 'documents' => $documents, 'expected' => $expected] = $this->loadMeasurementSet($admin = User::factory()->admin()->create());
        $ours = $expected['our_company'][0];
        app(AppSettings::class)->set(Request::create('/'), $admin, AppSettings::OUR_COMPANY, [['ico' => $ours['ico'], 'dic' => $ours['dic']]]);
        $keys = array_flip(array_map(fn (Document $document) => $document->id, $documents));
        $module = (new Module)->forceFill(['slug' => 'ai-mereni', 'name' => 'AI měření', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest'], 'granted_events' => [], 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai-mereni', 'token_prefix' => 'ctx_ai-merei', 'token_hash' => hash('sha256', 'ctx_ai-mereni-token-0123456789abcdefghijklmnopqrstuvwxyz'), 'scopes' => ['inbox:suggest']])->save();
        $codes = ['faktura' => 'invoice', 'objednavka' => 'order', 'smlouva' => 'contract'];
        $before = $this->activeLinks();

        /** @var list<array{document: string, language: string, type: string, quote: string, dates: list<string>, subject_words: list<string>, counterparty_known: bool, target: string, candidates: list<string>, distractors: array<string, string>}> $cases */
        $cases = $expected['relations_without_number'];
        $cell = fn (array $case) => $case['language'].($case['counterparty_known'] ? ' with' : ' without').' a counterparty';
        $this->assertEquals(['cs with a counterparty' => 3, 'cs without a counterparty' => 3, 'en with a counterparty' => 3, 'en without a counterparty' => 3], array_count_values(array_map($cell, $cases)), 'At least three cases in Czech and English, with and without a counterparty.');
        $right = [];
        foreach ($cases as $index => $case) {
            $this->assertSame($case['subject_words'], app(RelationHints::class)->subjectWords($case['quote']), $case['document'].': the subject words');
            $evaluation = glob(base_path('modules/ai-suggest/eval/fixtures/*-link-'.$case['document'].'/expected.json')) ?: [];
            $this->assertCount(1, $evaluation, $case['document']);
            $answer = json_decode((string) file_get_contents($evaluation[0]), true)['relations'];
            $this->assertSame([$case['quote']], array_column($answer, 'quote'), $case['document'].': the module quotes what the set expects');

            $text = (string) file_get_contents(base_path('tests/Fixtures/linking/'.$expected['documents'][$case['document']]['file']));
            $item = $this->arrive($text, $index);
            $document = $documents[$case['document']];
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', 'Bearer ctx_ai-mereni-token-0123456789abcdefghijklmnopqrstuvwxyz')
                ->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $document->document_type_id, 'relations' => array_map(fn (array $relation) => ['type_code' => $codes[$relation['type_code']], 'quote' => $relation['quote']], $answer)])
                ->assertOk()->assertJsonPath('data.relations', ['kept' => 1, 'dropped' => 0]);

            Sanctum::actingAs($admin);
            $preview = $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$document->document_type_id}")->assertOk()->json('data.hints');
            $this->assertContains($documents[$case['target']]->id, array_column($preview[0]['candidates'] ?? [], 'id'), $case['document'].': Příchozí offers the right document before filing');

            app(DocumentLinks::class)->copyHints($item, $document->files()->firstOrFail(), $document->document_type_id);
            Sanctum::actingAs($admin);
            $hints = $this->getJson("/api/documents/{$document->id}/related")->assertOk()->json('data.hints');
            $this->assertCount(1, $hints, $case['document']);
            $this->assertSame($types[$case['type']]->id, $hints[0]['document_type']['id']);
            $found = array_map(fn (array $candidate) => $keys[(int) $candidate['id']], $hints[0]['candidates']);
            $this->assertContains($case['target'], $found, $case['document'].': the right document is among the candidates');
            $right[$cell($case)][] = $case['target'];
            $this->assertEqualsCanonicalizing($case['candidates'], $found, $case['document'].': exactly the expected candidates');
            $this->assertSame([], array_values(array_intersect(array_keys($case['distractors']), $found)), $case['document'].': no distractor');
            $this->assertSame(! $case['counterparty_known'], $hints[0]['counterparty_unknown'], $case['document']);
        }

        $this->assertEquals(array_fill_keys(array_keys(array_count_values(array_map($cell, $cases))), 3), array_map('count', $right), 'The right document in every case of every group (the brief asks for at least 90 % of each).');
        $this->assertSame($before, $this->activeLinks(), 'Not one automatic link from a hint.');
        $this->assertSame(0, DocumentLink::query()->where('basis', DocumentLink::BASIS_HINT)->count());
    }

    private function arrive(string $text, int $index): InboxItem
    {
        $this->fakeExtractor((new FakeTextExtractor)->returns($text));
        $queue = Queue::fake();
        $name = "mereni-$index.txt";
        $this->drop($name, "měření $index\n".$text);
        $this->scan();
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            $job->handle($this->app->make(InboxTextProcessor::class));
        }

        return InboxItem::query()->where('original_name', $name)->sole();
    }
}
