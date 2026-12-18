<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ExtractInboxItemText;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentRelationHint;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Modules\ModuleActivation;
use App\Search\DocumentSearch;
use App\Search\SearchFilters;
use App\Search\SearchQuery;
use App\Settings\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Milestone 19, part B2: a module may name other documents an incoming item mentions without a number (a type and a
 * literal quote). The core checks every mention itself, copies the checked ones of active modules for the targets of the
 * chosen type to the document at filing, and looks for the candidates on read, for the viewer only, among the documents
 * the viewer may see (with the counterparty and a date, or without one by a date and every subject word). A hint never
 * creates a link: Propojit adds a link of the person with the stored quote, Není to ono rejects the pair for good; a hidden
 * candidate reads exactly like a missing one.
 */
class RelationHintsTest extends TestCase
{
    use BuildsDocuments, BuildsInbox, BuildsLinks, CommitsFulltextData;

    private const TEXT = "Faktura – daňový doklad\nČíslo faktury: FV-2026-7001\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\n"
        ."Dodávka skříní do archivu dle smlouvy ze dne 15. 6. 2026.\nNavazuje na rámcovou smlouvu o dodávkách nábytku.\nCelkem k úhradě: 96 800,00 Kč\n";

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    private Department $department;

    private int $items = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->department = Department::factory()->create();
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->contract = $this->linkType('Smlouva', 'sml');
        $this->configureLinking($this->invoice, [$this->order->id => ['labels' => ['Číslo objednávky']], $this->contract->id => ['labels' => ['smlouvy č.']]], ['Číslo faktury'], words: ['faktura', 'faktury']);
        $this->configureLinking($this->order, [$this->contract->id => ['labels' => ['smlouvy č.']]], words: ['objednávka']);
        $this->configureLinking($this->contract, words: ['smlouva', 'smlouvy', 'smlouvě', 'smlouvu', 'contract', 'agreement']);
        $this->ours('87654321');
    }

    private function ours(string ...$icos): void
    {
        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, array_values(array_map(fn (string $ico) => ['ico' => $ico, 'dic' => null], $icos)));
    }

    private function client(string $slug, string $activatedAt = '2026-10-01 10:00:00'): ApiClient
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest', 'inbox:read', 'catalog:read'], 'granted_events' => [], 'activated_at' => $activatedAt]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.$slug, 'token_hash' => hash('sha256', 'ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz'), 'scopes' => ['inbox:suggest', 'inbox:read', 'catalog:read']]);
        $client->save();

        return $client;
    }

    private function as(string $slug): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz');
    }

    private function arrive(string $text = self::TEXT): InboxItem
    {
        $this->fakeExtractor((new FakeTextExtractor)->returns($text));
        $queue = Queue::fake();
        $name = 'polozka-'.(++$this->items).'.txt';
        $this->drop($name, "položka {$this->items}\n".$text);
        $this->scan();
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            $job->handle($this->app->make(InboxTextProcessor::class));
        }

        return InboxItem::query()->where('original_name', $name)->sole();
    }

    /**
     * @param  array<mixed>  $relations  any shape: the API decides
     * @return TestResponse<JsonResponse>
     */
    private function suggest(InboxItem $item, array $relations, ?int $typeId = null, string $slug = 'ai'): TestResponse
    {
        return $this->as($slug)->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $typeId ?? $this->invoice->id, 'relations' => $relations]);
    }

    private function file(InboxItem $item, ?DocumentType $type = null): Document
    {
        Queue::fake();
        Sanctum::actingAs($this->admin);
        $id = (int) $this->postJson("/api/inbox/{$item->id}/convert", $this->documentPayload($type ?? $this->invoice, $this->department, ['name' => 'Doklad z Příchozích '.$item->id, 'metadata' => []]))->assertCreated()->json('data.document_id');
        app(DocumentLinks::class)->refreshId($id);

        return Document::query()->findOrFail($id);
    }

    private function contract(string $name, string $text, ?User $owner = null): Document
    {
        $document = $this->linkDocument($owner ?? $this->admin, $this->contract, $name);
        $this->indexedFile($document, $text, 'smlouva.pdf');
        app(DocumentLinks::class)->refresh($document);

        return $document;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hints(User $user, Document $document): array
    {
        Sanctum::actingAs($user);

        return $this->getJson("/api/documents/{$document->id}/related")->assertOk()->json('data.hints');
    }

    /**
     * @param  list<array<string, mixed>>  $hints
     * @return list<list<int>>
     */
    private static function candidateIds(array $hints): array
    {
        return array_map(fn (array $hint) => array_values(array_map(fn (array $candidate) => (int) $candidate['id'], $hint['candidates'])), $hints);
    }

    public function test_the_key_is_additive_and_the_core_checks_every_mention_itself(): void
    {
        $this->client('ai');
        $item = $this->arrive(str_replace('rámcovou smlouvu', "rámcovou\u{202E} smlouvu", self::TEXT));

        $plain = $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $this->invoice->id])->assertOk()->json('data');
        $this->assertSame(['inbox_item_id', 'document_type_id', 'department_id', 'fields'], array_keys($plain), 'A client without relations gets the answer it always got.');
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->relations);

        $answer = $this->suggest($item, [
            ['type_code' => 'sml', 'quote' => "dle  smlouvy\n ze dne 15. 6. 2026"],
            ['type_code' => 'sml', 'quote' => "rámcovou\u{202E} smlouvu o dodávkách nábytku"],
            ['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'],
            ['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 16. 6. 2026'],
            ['type_code' => 'obj', 'quote' => 'Celkem k úhradě'],
        ])->assertOk()->json('data');
        $this->assertSame(['kept' => 3, 'dropped' => 2], $answer['relations']);

        $this->assertSame([
            ['type_id' => $this->contract->id, 'quote' => 'dle smlouvy ze dne 15. 6. 2026', 'dates' => ['2026-06-15']],
            ['type_id' => $this->contract->id, 'quote' => 'rámcovou smlouvu o dodávkách nábytku', 'dates' => []],
            ['type_id' => $this->order->id, 'quote' => 'Celkem k úhradě', 'dates' => []],
        ], InboxItemExternalSuggestion::query()->sole()->relations, 'Kept cleaned (no bidi character), with its dates; a duplicate and a quote not in the text are dropped one by one.');
        $context = AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->latest('id')->firstOrFail()->context;
        $this->assertSame([3, 2], [$context['relations'] ?? null, $context['relations_dropped'] ?? null], 'Counts only, never a quote.');
        $this->assertStringNotContainsString('smlouvy', (string) json_encode($context));

        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy']])->assertOk()->assertJsonPath('data.relations', ['kept' => 0, 'dropped' => 1]);
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->relations, 'Neither a date nor a subject word: only the type and a connecting word.');
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']], $this->contract->id)->assertOk()->assertJsonPath('data.relations.kept', 0);
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->relations, 'A contract has no link targets.');
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['relations' => [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']]])->assertOk()->assertJsonPath('data.relations.kept', 0);

        $valid = ['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'];
        foreach ([
            'not a list' => ['first' => $valid],
            'no quote' => [['type_code' => 'sml']],
            'an unknown key' => [[...$valid, 'document_id' => 1]],
            'too many' => array_fill(0, 6, $valid),
            'a long quote' => [[...$valid, 'quote' => str_repeat('smlouva ', 30)]],
        ] as $case => $relations) {
            $this->suggest($item, $relations)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
            $this->assertNull(InboxItemExternalSuggestion::query()->sole()->relations, $case);
        }
    }

    public function test_filing_copies_the_mentions_of_active_modules_for_the_targets_of_the_chosen_type_and_never_links(): void
    {
        $first = $this->client('ai');
        $this->client('later', '2026-10-02 10:00:00');
        $this->client('gone', '2026-09-01 10:00:00');
        $item = $this->arrive();
        $relations = [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'], ['type_code' => 'obj', 'quote' => 'Dodávka skříní do archivu']];
        $this->suggest($item, $relations)->assertOk();
        $this->suggest($item, [...$relations, ['type_code' => 'sml', 'quote' => 'rámcovou smlouvu o dodávkách nábytku']], slug: 'later')->assertOk();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'Navazuje na rámcovou smlouvu']], slug: 'gone')->assertOk();
        Module::query()->where('slug', 'gone')->update(['status' => ModuleStatus::Inactive->value]);
        $links = DocumentLink::query()->count();

        $order = $this->file($item, $this->order);

        $stored = DocumentRelationHint::query()->where('document_id', $order->id)->orderBy('id')->get();
        $this->assertSame([[$this->contract->id, 'dle smlouvy ze dne 15. 6. 2026', ['2026-06-15'], $first->id], [$this->contract->id, 'rámcovou smlouvu o dodávkách nábytku', [], ApiClient::query()->where('name', 'later')->value('id')]],
            $stored->map(fn (DocumentRelationHint $hint) => [$hint->type_id, $hint->quote, $hint->dates, $hint->client_id])->all(),
            'An order links only contracts; the same mention of the second module is not copied twice; an inactive module gives nothing.');
        $this->assertSame([$order->files()->value('id')], $stored->pluck('document_file_id')->unique()->values()->all());
        $context = AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole()->context;
        $this->assertSame([2, 3], [$context['relation_hints'] ?? null, $context['relation_hints_dropped'] ?? null], 'Counts only.');
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());
        $this->assertSame($links, DocumentLink::query()->count(), 'A hint never creates a link.');

        $other = $this->arrive();
        $this->suggest($other, $relations, $this->order->id)->assertOk();
        $contract = $this->file($other, $this->contract);
        $this->assertSame(0, DocumentRelationHint::query()->where('document_id', $contract->id)->count(), 'Filed as a type without targets: nothing is copied.');
    }

    public function test_with_a_counterparty_the_candidates_share_it_and_a_date_and_are_shown_only_to_who_may_open_them(): void
    {
        $this->client('ai');
        $target = $this->contract('Kupní smlouva Hint', "Kupní smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\nUzavřeno dne 15. 6. 2026.\n");
        $this->contract('Rámcová smlouva Hint', "Rámcová smlouva o dodávkách nábytku\nDodavatel: Nábytek Hint s.r.o., DIČ: CZ61835297\nUzavřeno dne 3. 2. 2026.\n");
        $this->contract('Smlouva jiné firmy', "Smlouva\nDodavatel: Jiná firma s.r.o., IČO: 24681357\nUzavřeno dne 15. 6. 2026.\n");
        $viaVat = $this->contract('Dodatek Hint', "Dodatek\nDodavatel: Nábytek Hint s.r.o., DIČ: CZ61835297\nPodepsáno 15. 6. 2026.\n");
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'], ['type_code' => 'sml', 'quote' => 'rámcovou smlouvu o dodávkách nábytku']])->assertOk();
        $invoice = $this->file($item);

        $hints = $this->hints($this->admin, $invoice);
        $this->assertCount(2, $hints);
        $this->assertSame([[$viaVat->id, $target->id], [Document::query()->where('name', 'Rámcová smlouva Hint')->value('id')]], self::candidateIds($hints),
            'The same counterparty (an IČO or the Czech VAT number of it) and the date; newer first. Without a date every subject word with its stem (rámcovou → Rámcová).');
        $this->assertSame(['candidates', false, 'dle smlouvy ze dne 15. 6. 2026', 'Modul ai', false], [$hints[0]['state'], $hints[0]['counterparty_unknown'], $hints[0]['quote'], $hints[0]['module'], $hints[0]['more']]);
        $this->assertSame(['id' => $target->id, 'name' => 'Kupní smlouva Hint', 'own_number' => null, 'date' => '2026-06-15', 'can_link' => true, 'type' => $this->contract->id],
            ['id' => $hints[0]['candidates'][1]['id'], 'name' => $hints[0]['candidates'][1]['name'], 'own_number' => $hints[0]['candidates'][1]['own_number'], 'date' => $hints[0]['candidates'][1]['date'], 'can_link' => $hints[0]['candidates'][1]['can_link'], 'type' => $hints[0]['candidates'][1]['document_type']['id']]);
        $this->assertSame(0, DocumentLink::query()->count(), 'No automatic link.');

        $invoicesOnly = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury', 'can_process_inbox' => true]);
        $invoicesOnly->documentTypes()->sync([$this->invoice->id]);
        $reader = User::factory()->create(['role_id' => $invoicesOnly->id]);
        $this->assertSame([], $this->hints($reader, $invoice), 'A hint for a type the role does not allow is never shown.');
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hints[0]['id']}/link", ['document_id' => $target->id])->assertNotFound();
    }

    public function test_without_a_counterparty_the_candidates_need_the_date_and_every_subject_word(): void
    {
        $this->client('ai');
        $this->ours();
        $target = $this->contract('Smlouva o servisu tiskáren', "Smlouva o servisu tiskáren\nUzavřena dne 12. 5. 2026.\n");
        $this->contract('Smlouva o servisu tiskáren 2025', "Smlouva o servisu tiskáren\nUzavřena dne 12. 5. 2025.\n");
        $this->contract('Smlouva o dodávce vody', "Smlouva o dodávce vody\nUzavřena dne 12. 5. 2026.\n");
        $item = $this->arrive("Faktura\nČíslo faktury: FV-2026-7002\nServis podle smlouvy o servisu tiskáren ze dne 12. 5. 2026.\n");
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'smlouvy o servisu tiskáren ze dne 12. 5. 2026'], ['type_code' => 'sml', 'quote' => 'Servis podle smlouvy o servisu tiskáren']])->assertOk();
        $invoice = $this->file($item);

        $hints = $this->hints($this->admin, $invoice);
        $this->assertSame([[$target->id], []], self::candidateIds($hints), 'Naše firma empty: the date and every subject word; without a date nothing can be looked for.');
        $this->assertSame([true, 'candidates', 'not_found'], [$hints[0]['counterparty_unknown'], $hints[0]['state'], $hints[1]['state']]);

        $this->actingAs($this->admin)->get("/documents/{$invoice->id}")->assertOk()->assertSee(__('dms.related.hints.title'))->assertSee('x-text="$dms.fill(t.hints.quote, \'quote\', hint.quote)"', false);
    }

    public function test_without_a_counterparty_a_date_alone_names_no_candidate_in_the_inbox_or_in_the_detail(): void
    {
        $this->client('ai');
        $this->ours();
        $hint = $this->contract('Smlouva Hint', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nUzavřeno dne 15. 6. 2026.\n");
        $this->contract('Smlouva jiné firmy', "Smlouva\nDodavatel: Jiná firma s.r.o., IČO: 24681357\nUzavřeno dne 15. 6. 2026.\n");
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']])->assertOk()->assertJsonPath('data.relations.kept', 1);
        $state = fn (array $hints) => array_map(fn (array $row) => [$row['state'], $row['candidates'], $row['counterparty_unknown']], $hints);

        Sanctum::actingAs($this->admin);
        $this->assertSame([['not_found', [], true]], $state($this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.hints')),
            'Naše firma empty: a date with no subject word names no contract (never every contract of that day, whoever signed it).');
        $invoice = $this->file($item);
        $this->assertSame([['not_found', [], true]], $state($this->hints($this->admin, $invoice)));

        $this->ours('87654321');
        $this->assertSame([[$hint->id]], self::candidateIds($this->hints($this->admin, $invoice)), 'Once the counterparty is known, the date is enough among its contracts.');
    }

    public function test_a_candidate_whose_identifiers_are_not_computed_yet_counts_as_one_without_a_counterparty(): void
    {
        $this->client('ai');
        $sharing = $this->contract('Smlouva Hint', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n");
        $unknown = $this->contract('Smlouva na skříně', "Smlouva na dodávku skříní do archivu\nze dne 15. 6. 2026\n");
        $unknownOther = $this->contract('Smlouva o vodě', "Smlouva o dodávce vody\nze dne 15. 6. 2026\n");
        $unknownWithoutDate = $this->contract('Rámcová smlouva', "Rámcová smlouva o dodávkách nábytku\n");
        $this->contract('Smlouva na skříně jiné firmy', "Smlouva na dodávku skříní do archivu\nDodavatel: Jiná firma s.r.o., IČO: 24681357\nze dne 15. 6. 2026\n");
        $uncomputed = [$unknown->id, $unknownOther->id, $unknownWithoutDate->id];
        DB::table('document_identifiers')->whereIn('document_id', $uncomputed)->delete();
        DB::table('documents')->whereIn('id', $uncomputed)->update(['identifiers_refreshed_at' => null]);
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'Dodávka skříní do archivu dle smlouvy ze dne 15. 6. 2026'], ['type_code' => 'sml', 'quote' => 'rámcovou smlouvu o dodávkách nábytku']])->assertOk();
        $invoice = $this->file($item);

        $hints = $this->hints($this->admin, $invoice);
        $this->assertSame([[$unknown->id, $sharing->id], []], self::candidateIds($hints),
            'Not computed yet (unknown, never "none"): only with the date and every subject word; another known counterparty never; without a date the counterparty is needed.');
        $this->assertSame([false, 'not_found'], [$hints[0]['counterparty_unknown'], $hints[1]['state']]);
    }

    public function test_the_subject_words_are_looked_for_among_all_documents_before_the_date_narrows_them(): void
    {
        $this->client('ai');
        $this->ours();
        $target = $this->contract('Smlouva o servisu tiskáren', "Uzavřena dne 12. 5. 2026.\n");
        DB::table('documents')->where('id', $target->id)->update(['created_at' => '2020-01-01 10:00:00']);
        $now = now();
        DB::table('documents')->insert(array_map(fn (int $i) => ['document_type_id' => $this->contract->id, 'type_version' => $this->contract->version, 'department_id' => $target->department_id, 'name' => 'Smlouva o servisu tiskáren',
            'status' => $target->status, 'metadata' => '[]', 'created_by' => $this->admin->id, 'created_at' => $now, 'updated_at' => $now], range(1, 501)));
        $subject = SearchQuery::parse('servisu tiskáren', DocumentSearch::minTokenSize());
        $this->assertNotContains($target->id, app(DocumentSearch::class)->rankedIds($this->admin, $subject, new SearchFilters(documentTypeId: $this->contract->id), 500), 'The right contract is beyond the first 500 by relevance.');
        $item = $this->arrive("Faktura\nČíslo faktury: FV-2026-7003\nServis podle smlouvy o servisu tiskáren ze dne 12. 5. 2026.\n");
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'smlouvy o servisu tiskáren ze dne 12. 5. 2026']])->assertOk();

        Sanctum::actingAs($this->admin);
        $this->assertSame([[$target->id]], self::candidateIds($this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.hints')));
        $this->assertSame([[$target->id]], self::candidateIds($this->hints($this->admin, $this->file($item))), 'Found although 501 newer contracts contain the same words.');
    }

    public function test_at_most_ten_candidates_best_first_and_the_rest_is_announced(): void
    {
        $this->client('ai');
        $this->ours();
        foreach (range(1, 11) as $i) {
            $this->contract("Smlouva o úklidu $i", "Smlouva o úklidu kanceláří\nze dne 1. 4. 2026\n");
        }
        $item = $this->arrive("Faktura\nÚklid kanceláří a oken dle smlouvy o úklidu ze dne 1. 4. 2026.\n");
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'smlouvy o úklidu ze dne 1. 4. 2026']])->assertOk();
        $invoice = $this->file($item);

        $hint = $this->hints($this->admin, $invoice)[0];
        $this->assertCount(10, $hint['candidates']);
        $this->assertTrue($hint['more']);
        $names = array_column($hint['candidates'], 'name');
        $this->assertSame('Smlouva o úklidu 11', $names[0], 'Newer first among the same number of matching words.');
        $this->assertNotContains('Smlouva o úklidu 1', $names, 'The oldest one is beyond the ten shown.');
    }

    public function test_a_matching_date_and_more_subject_words_come_first_then_newer_documents(): void
    {
        $this->client('ai');
        $party = "Dodavatel: Nábytek Hint s.r.o., IČO: 61835297\n";
        $words = $this->contract('Smlouva na dodávku skříní', "Smlouva na dodávku skříní do archivu\n{$party}ze dne 15. 6. 2026\n");
        $plain = $this->contract('Smlouva bez předmětu', "Smlouva\n{$party}ze dne 15. 6. 2026\n");
        $this->contract('Smlouva o skříních jiného dne', "Smlouva na dodávku skříní do archivu\n{$party}ze dne 16. 6. 2026\n");
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'Dodávka skříní do archivu dle smlouvy ze dne 15. 6. 2026']])->assertOk();
        $invoice = $this->file($item);

        $this->assertSame([[$words->id, $plain->id]], self::candidateIds($this->hints($this->admin, $invoice)), 'With the counterparty and a date the subject words only order the candidates: more of them first, then newer.');
    }

    public function test_propojit_links_with_the_stored_quote_and_ne_to_ono_rejects_the_pair_for_good(): void
    {
        $this->client('ai');
        $author = User::factory()->create();
        $first = $this->contract('Smlouva A', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n");
        $second = $this->contract('Smlouva B', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n");
        $item = $this->arrive(str_replace('dle smlouvy ze dne', "dle smlouvy\u{2067} ze dne", self::TEXT));
        $this->suggest($item, [['type_code' => 'sml', 'quote' => "dle smlouvy\u{2067} ze dne 15. 6. 2026"]])->assertOk();
        $invoice = $this->file($item);
        $invoice->forceFill(['created_by' => $author->id])->saveQuietly();
        $hint = $this->hints($this->admin, $invoice)[0];
        $this->assertSame([$second->id, $first->id], self::candidateIds([$hint])[0]);
        $this->assertSame('dle smlouvy ze dne 15. 6. 2026', $hint['quote'], 'The hint of the document keeps the cleaned quote (no bidi character).');

        Sanctum::actingAs($author);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hint['id']}/reject", ['document_id' => $second->id])->assertOk()->assertJsonPath('data.hints.0.candidates.0.id', $first->id);
        $this->assertSame([[$first->id]], self::candidateIds($this->hints($author, $invoice)), 'Rejected for good, also on the next read.');
        $rejected = AuditEvent::query()->where('event', AuditEventType::DocumentHintRejected->value)->sole();
        $this->assertSame([$invoice->id, ['related_document_id' => $second->id, 'hint_id' => $hint['id']]], [$rejected->subject_id, $rejected->context], 'Ids only, never the quote.');

        Sanctum::actingAs($author);
        $answer = $this->postJson("/api/documents/{$invoice->id}/hints/{$hint['id']}/link", ['document_id' => $first->id, 'quote' => 'podvržený citát'])->assertCreated()->json('data');
        $this->assertSame([], $answer['hints'], 'The block disappears once the document is linked with one of its candidates.');
        $link = DocumentLink::query()->sole();
        $this->assertSame(['manual', 'hint', 'dle smlouvy ze dne 15. 6. 2026', $author->id], [$link->origin, $link->basis, $link->basis_quote, $link->created_by], 'The quote of the stored hint, never of the request.');
        $this->assertSame(['kind' => 'hint', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'], $answer['links'][0]['basis']);

        $this->deleteJson("/api/documents/{$invoice->id}/related/{$first->id}")->assertOk();
        $this->assertSame([[$first->id]], self::candidateIds($this->hints($author, $invoice)), 'A removed link brings the hint back with the candidates left.');
        Sanctum::actingAs($author);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hint['id']}/reject", ['document_id' => $first->id])->assertOk()->assertJsonPath('data.hints', []);
        $this->assertSame([], $this->hints($this->admin, $invoice), 'Every candidate rejected: the block disappears for everybody.');
    }

    public function test_spoofed_hints_and_candidates_answer_404_before_403(): void
    {
        $this->client('ai');
        $stranger = User::factory()->create();
        $target = $this->contract('Smlouva A', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n");
        $notCandidate = $this->contract('Smlouva jiné firmy', "Smlouva\nDodavatel: Jiná firma s.r.o., IČO: 24681357\nze dne 15. 6. 2026\n");
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']])->assertOk();
        $invoice = $this->file($item);
        $otherItem = $this->arrive();
        $this->suggest($otherItem, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']])->assertOk();
        $otherInvoice = $this->file($otherItem);
        $hint = $this->hints($this->admin, $invoice)[0]['id'];
        $foreign = $this->hints($this->admin, $otherInvoice)[0]['id'];

        Sanctum::actingAs($this->admin);
        foreach (['link', 'reject'] as $action) {
            $this->postJson("/api/documents/{$invoice->id}/hints/{$foreign}/$action", ['document_id' => $target->id])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/999999/$action", ['document_id' => $target->id])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/$action", ['document_id' => $notCandidate->id])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/$action", ['document_id' => $invoice->id])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/$action", ['document_id' => 999999])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/$action", [])->assertUnprocessable();
            $this->postJson("/api/documents/{$invoice->id}/hints/{$foreign}/$action", [])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/999999/$action", ['document_id' => 'x'])->assertNotFound();
        }
        Sanctum::actingAs($stranger);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/link", ['document_id' => $target->id])->assertForbidden();
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/reject", ['document_id' => $target->id])->assertForbidden();
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/link", [])->assertUnprocessable();
        $this->assertFalse($this->hints($stranger, $invoice)[0]['candidates'][0]['can_link']);
        $own = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $own->id]));
        foreach (['link', 'reject'] as $action) {
            $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/$action", ['document_id' => $target->id])->assertNotFound();
            $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/$action", [])->assertNotFound();
        }
        $this->assertSame([0, 0], [DocumentLink::query()->count(), DB::table('document_hint_rejections')->count()]);
    }

    public function test_a_hidden_candidate_reads_exactly_like_a_missing_one_even_when_it_was_accepted(): void
    {
        $this->client('ai');
        $own = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $author = User::factory()->create(['role_id' => $own->id]);
        $text = "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n";
        $visible = $this->contract('Viditelná smlouva', $text, $author);
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'], ['type_code' => 'sml', 'quote' => 'rámcovou smlouvu o dodávkách nábytku']])->assertOk();
        $invoice = $this->file($item);
        $invoice->forceFill(['created_by' => $author->id])->saveQuietly();
        $answer = function () use ($author, $invoice): array {
            Sanctum::actingAs($author);
            $data = $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data');

            return [$data['links'], $data['references'], $data['hints']];
        };

        $without = $answer();
        $this->assertSame([[$visible->id], []], self::candidateIds($without[2]));
        $this->assertSame('not_found', $without[2][1]['state'], 'No candidate the author may open: the neutral sentence.');

        $hidden = $this->contract('Skrytá rámcová smlouva o dodávkách nábytku', $text.'Rámcová smlouva o dodávkách nábytku'."\n");
        $this->assertSame($without, $answer(), 'A hidden candidate changes nothing.');
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$without[2][1]['id']}/link", ['document_id' => $hidden->id])->assertCreated();
        $this->assertSame($without, $answer(), 'Accepted with a hidden candidate: the author still reads the state without it.');
        $this->assertSame(1, DocumentLink::query()->count());
        Sanctum::actingAs($author);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$without[2][0]['id']}/link", ['document_id' => $hidden->id])->assertNotFound();
    }

    public function test_deactivating_the_module_removes_its_hints_and_keeps_the_accepted_links_and_a_removed_attachment_takes_its_hints(): void
    {
        $client = $this->client('ai');
        $second = $this->client('ai2', '2026-10-02 10:00:00');
        $target = $this->contract('Smlouva A', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n");
        $this->contract('Rámcová smlouva Hint', "Rámcová smlouva o dodávkách nábytku\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\n");
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']])->assertOk();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'rámcovou smlouvu o dodávkách nábytku']], slug: 'ai2')->assertOk();
        $invoice = $this->file($item);
        $client->forceFill(['revoked_at' => now()])->save();
        $this->assertSame(['rámcovou smlouvu o dodávkách nábytku'], array_column($this->hints($this->admin, $invoice), 'quote'), 'A revoked client is not shown.');
        $this->assertSame(2, DocumentRelationHint::query()->count());
        $client->forceFill(['revoked_at' => null])->save();
        $hint = $this->hints($this->admin, $invoice)[0]['id'];
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hint}/link", ['document_id' => $target->id])->assertCreated();

        $module = Module::query()->findOrFail($client->module_id);
        $this->app->make(ModuleActivation::class)->deactivate(Request::create('/'), $module);
        $this->assertSame([$second->id], DocumentRelationHint::query()->pluck('client_id')->all(), 'Its hints go with the module; those of another module stay.');
        $this->assertSame(['manual', 'hint'], [DocumentLink::query()->sole()->origin, DocumentLink::query()->sole()->basis], 'The accepted link stays.');

        foreach ([ModuleStatus::Inactive->value => 0, ModuleStatus::NeedsReview->value => 1, ModuleStatus::Missing->value => 1, ModuleStatus::Active->value => 1] as $status => $shown) {
            Module::query()->whereKey($second->module_id)->update(['status' => $status]);
            $this->assertCount($shown, $this->hints($this->admin, $invoice), "A module $status: its hints count as its suggestions do (ExternalSuggestionProvider::stored).");
        }

        $other = $this->arrive();
        $this->suggest($other, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']], slug: 'ai2')->assertOk();
        $filed = $this->file($other);
        $removed = (int) $invoice->files()->value('id');
        $kept = $this->indexedFile($invoice, "Příloha\ndle smlouvy ze dne 15. 6. 2026\n", 'priloha.pdf');
        DocumentRelationHint::query()->create(['document_id' => $invoice->id, 'type_id' => $this->contract->id, 'quote' => 'dle smlouvy ze dne 15. 6. 2026', 'dates' => ['2026-06-15'], 'document_file_id' => $kept->id, 'client_id' => $second->id]);
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/documents/{$invoice->id}/files/{$removed}")->assertNoContent();
        $this->assertSame([[$invoice->id, $kept->id], [$filed->id, (int) $filed->files()->value('id')]],
            DocumentRelationHint::query()->orderBy('document_id')->get()->map(fn (DocumentRelationHint $row) => [$row->document_id, $row->document_file_id])->all(),
            'The hints of the removed attachment go with it; those of another attachment and of another document stay.');
    }

    public function test_a_rejection_holds_for_the_pair_whatever_hint_offered_it_and_the_author_of_a_candidate_may_act_too(): void
    {
        $this->client('ai');
        $owner = User::factory()->create();
        $party = "Dodavatel: Nábytek Hint s.r.o., IČO: 61835297\n";
        $first = $this->contract('Smlouva na skříně', "Smlouva na dodávku skříní do archivu\n{$party}ze dne 15. 6. 2026\n", $owner);
        $second = $this->contract('Smlouva B', "Smlouva\n{$party}ze dne 15. 6. 2026\n", $owner);
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'], ['type_code' => 'sml', 'quote' => 'Dodávka skříní do archivu dle smlouvy ze dne 15. 6. 2026']])->assertOk();
        $invoice = $this->file($item);
        $hints = $this->hints($owner, $invoice);
        $this->assertSame([[$second->id, $first->id], [$first->id, $second->id]], self::candidateIds($hints));
        $this->assertTrue($hints[0]['candidates'][0]['can_link'], 'The author of a candidate may link it.');

        Sanctum::actingAs($owner);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hints[0]['id']}/reject", ['document_id' => $second->id])->assertOk();
        $this->assertSame([[$first->id], [$first->id]], self::candidateIds($this->hints($owner, $invoice)), 'Rejected under one hint, gone under the other too.');
        Sanctum::actingAs($owner);
        $this->postJson("/api/documents/{$invoice->id}/hints/{$hints[1]['id']}/link", ['document_id' => $first->id])->assertCreated();
        $this->assertSame([$owner->id, 'hint', 'Dodávka skříní do archivu dle smlouvy ze dne 15. 6. 2026'], [DocumentLink::query()->sole()->created_by, DocumentLink::query()->sole()->basis, DocumentLink::query()->sole()->basis_quote]);
        $this->assertSame([], $this->hints($owner, $invoice), 'Linked with a candidate of both: both settled.');
        $this->assertSame([$invoice->id, $second->id, $owner->id], array_values((array) DB::table('document_hint_rejections')->sole(['document_id', 'candidate_id', 'rejected_by'])));
    }

    public function test_the_pages_put_a_quote_into_their_sentences_as_it_is(): void
    {
        foreach (['documents/_related.blade.php', 'documents/show.blade.php', 'inbox/show.blade.php'] as $view) {
            $source = (string) file_get_contents(resource_path('views/'.$view));
            $this->assertDoesNotMatchRegularExpression("/\\.replace\\(':(quote|candidates)',\\s*+(?!\\(\\) =>)/", $source, "$view: a quote is put in with a function, so \\$& or \\$' in it are never read as patterns.");
        }
        $this->assertStringContainsString('.replace(/:(type|quote|candidates)\\b/g, (placeholder, key) => values[key])', (string) file_get_contents(resource_path('views/inbox/show.blade.php')), 'Příchozí fills every placeholder in one pass: a quote with ":candidates" stays as it is.');
    }

    public function test_the_inbox_shows_the_mentions_with_candidates_the_filing_user_finds_in_lists(): void
    {
        $this->client('ai');
        $target = $this->contract('Kupní smlouva Hint', "Kupní smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nUzavřeno dne 15. 6. 2026.\n");
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'], ['type_code' => 'obj', 'quote' => 'Dodávka skříní do archivu']])->assertOk();

        Sanctum::actingAs($this->admin);
        $hints = $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.hints');
        $this->assertSame([[$target->id], []], self::candidateIds($hints), 'The counterparty read from the text of the item; an order without a date has none.');
        $this->assertSame(['Smlouva', 'dle smlouvy ze dne 15. 6. 2026', false, '2026-06-15'], [$hints[0]['document_type']['name'], $hints[0]['quote'], $hints[0]['counterparty_unknown'], $hints[0]['candidates'][0]['date']]);
        $this->assertSame([], $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->contract->id}")->assertOk()->json('data.hints'), 'Only the targets of the chosen type.');

        $invoicesOnly = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury', 'can_process_inbox' => true]);
        $invoicesOnly->documentTypes()->sync([$this->invoice->id]);
        $clerk = User::factory()->create(['role_id' => $invoicesOnly->id]);
        $item->forceFill(['assigned_to' => $clerk->id])->save();
        Sanctum::actingAs($clerk);
        $this->assertSame([], $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.related'));
        $this->assertSame([], $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.hints'), 'Never a mention of a type the role does not allow.');
    }

    public function test_in_the_inbox_a_hidden_candidate_reads_exactly_like_a_missing_one(): void
    {
        $this->client('ai');
        $own = Role::query()->create(['name' => 'Vlastní doklady', 'name_key' => 'vlastni doklady', 'all_types' => true, 'sees_all_documents' => false, 'can_process_inbox' => true]);
        $clerk = User::factory()->create(['role_id' => $own->id]);
        $item = $this->arrive();
        $this->suggest($item, [['type_code' => 'sml', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']])->assertOk();
        $item->forceFill(['assigned_to' => $clerk->id])->save();
        $answer = function () use ($clerk, $item): array {
            Sanctum::actingAs($clerk);

            return $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.hints');
        };

        $without = $answer();
        $this->assertSame([['not_found', []]], array_map(fn (array $row) => [$row['state'], $row['candidates']], $without));
        $hidden = $this->contract('Smlouva Hint', "Smlouva\nDodavatel: Nábytek Hint s.r.o., IČO: 61835297\nze dne 15. 6. 2026\n");
        $this->assertSame($without, $answer(), 'A matching contract the clerk does not find in lists changes nothing.');
        Sanctum::actingAs($this->admin);
        $this->assertSame([[$hidden->id]], self::candidateIds($this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.hints')));
    }
}
