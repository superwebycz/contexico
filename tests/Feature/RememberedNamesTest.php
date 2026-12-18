<?php

namespace Tests\Feature;

use App\Documents\Counterparties;
use App\Documents\DocumentLinks;
use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Jobs\RecomputeRememberedName;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Document;
use App\Models\DocumentIdentifier;
use App\Models\DocumentLink;
use App\Models\DocumentRelationHint;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\RememberedName;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 19, part B3: Zapamatovat protistranu. The answer of Propojit (by hand or at a hint) offers the person who
 * added the link to remember the name of the counterparty when the document has none and the other one has the
 * counterparty of one company; the author only proposes (the name checked in the text of the document, long enough,
 * new), an administrator approves, adds or deletes names, and only the documents whose text contains the name are
 * recomputed. The reader always stores the identifiers of an approved name found in a text, the counterparty uses them
 * only for a document without an identifier of its own (never over a label or a field), and the audit keeps ids and
 * counts only.
 */
class RememberedNamesTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    private const OURS = "Odběratel: Měřicí odběratel a.s., IČO: 87654321, DIČ: CZ87654321\n";

    private User $admin;

    private User $author;

    private User $colleague;

    private DocumentType $invoice;

    private DocumentType $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $all = Role::query()->create(['name' => 'Vše', 'name_key' => 'vse', 'all_types' => true, 'sees_all_documents' => true]);
        $this->author = User::factory()->create(['name' => 'Jana Autorka', 'role_id' => $all->id]);
        $this->colleague = User::factory()->create(['name' => 'Kolega', 'role_id' => $all->id]);
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($this->invoice, [$this->order->id => ['labels' => ['Číslo objednávky']]], ['Číslo faktury']);
        $this->configureLinking($this->order, ownLabels: ['Objednávka č.']);
        $this->ours('87654321');
    }

    private function ours(string ...$icos): void
    {
        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, array_values(array_map(fn (string $ico) => ['ico' => $ico, 'dic' => null], $icos)));
    }

    private function document(DocumentType $type, string $name, string $text, ?User $owner = null): Document
    {
        $document = $this->linkDocument($owner ?? $this->author, $type, $name);
        $this->indexedFile($document, $text, 'priloha.pdf');
        app(DocumentLinks::class)->refresh($document);

        return $document;
    }

    /**
     * An invoice with only our company and the supplier by name, and the order of the supplier with its IČO.
     *
     * @return array{0: Document, 1: Document}
     */
    private function pair(string $supplier = 'Lambda Facility s.r.o.', string $ico = '49261735'): array
    {
        $invoice = $this->document($this->invoice, 'Faktura revize', "Faktura – daňový doklad\nČíslo faktury: FV-2026-8101\n".self::OURS."Dodavatel: $supplier\nRevize hasicích přístrojů\n");
        $order = $this->document($this->order, 'Objednávka revize', "Objednávka č. OBJ-2026-8101\nDodavatel: $supplier, IČ: $ico\nPředmět: revize hasicích přístrojů\n");

        return [$invoice, $order];
    }

    /**
     * @return list<array{kind: string, value: string}>|null
     */
    private function counterparty(Document $document): ?array
    {
        return app(DocumentLinks::class)->counterparty($document->refresh());
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function propose(User $user, Document $document, Document $other, string $name): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson("/api/documents/{$document->id}/remembered-names", ['document_id' => $other->id, 'name' => $name]);
    }

    /**
     * @return list<int>
     */
    private function recomputedBy(callable $action): array
    {
        $queue = Queue::fake();
        $action();
        $jobs = $queue->pushed(RecomputeRememberedName::class);
        $ids = [];
        foreach ($jobs as $job) {
            array_push($ids, ...$job->documentIds);
            $job->handle(app(DocumentLinks::class));
        }

        return $ids;
    }

    public function test_the_author_is_offered_to_remember_the_name_proposes_it_and_an_administrator_approves_it(): void
    {
        [$invoice, $order] = $this->pair();
        $unrelated = $this->document($this->invoice, 'Faktura jiného dodavatele', "Faktura\n".self::OURS."Dodavatel: Omega Servis s.r.o.\n");
        $nearMisses = [
            $this->document($this->invoice, 'Faktura servisu', "Faktura\n".self::OURS."Dodavatel: Lambda Servis s.r.o.\n"),
            $this->document($this->invoice, 'Faktura správy', "Faktura\n".self::OURS."Dodavatel: Facility Management Lambda s.r.o.\n"),
            $this->document($this->invoice, 'Faktura bez mezery', "Faktura\n".self::OURS."Dodavatel: Lambda Facilitysro\n"),
        ];
        $this->assertSame([], $this->counterparty($invoice), 'Only our company in the text: no counterparty.');
        $this->assertSame([['kind' => 'company', 'value' => '49261735']], $this->counterparty($order));

        Sanctum::actingAs($this->author);
        $answer = $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated()->json('data');
        $this->assertSame(['document_id' => $order->id, 'identifiers' => [['kind' => 'company', 'value' => '49261735']]], $answer['remember'], 'Offered in the answer of Propojit to who added the link.');
        $this->assertArrayNotHasKey('remember', $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data'), 'Only in the answer of the action; nothing is stored for the offer.');
        $this->assertNull($this->postJson("/api/documents/{$order->id}/related", ['document_id' => $invoice->id])->assertCreated()->json('data.remember'), 'From the side with a counterparty there is nothing to remember.');
        Sanctum::actingAs($this->colleague);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertForbidden();

        $proposed = $this->propose($this->author, $invoice, $order, '  Lambda  Facility ')->assertCreated()->json('data');
        $this->assertSame(['name' => 'Lambda Facility', 'identifiers' => [['kind' => 'company', 'value' => '49261735']], 'approved' => false], ['name' => $proposed['name'], 'identifiers' => $proposed['identifiers'], 'approved' => $proposed['approved']]);
        $name = RememberedName::query()->sole();
        $this->assertSame(['lambda facility', '49261735', null, $invoice->id, $order->id, $this->author->id, null], [$name->folded, $name->ico, $name->dic, $name->document_id, $name->source_document_id, $name->proposed_by, $name->approved_at]);
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsRememberedNameProposed->value)->sole();
        $this->assertSame(['settings', ['key' => 'remembered_names', 'remembered_name_id' => $name->id]], [$event->subject_type, $event->context], 'A settings event with ids only.');

        app(DocumentLinks::class)->refresh($invoice);
        $this->assertSame([], $this->counterparty($invoice), 'A proposed name gives nothing until it is approved.');
        $this->assertSame(0, DB::table('document_identifiers')->where('source', DocumentIdentifier::FROM_REMEMBERED)->count());

        Sanctum::actingAs($this->admin);
        $listed = $this->getJson('/api/admin/remembered-names')->assertOk()->json('data');
        $this->assertSame([[$name->id, 'Lambda Facility', false, ['id' => $this->author->id, 'name' => 'Jana Autorka'], ['id' => $invoice->id, 'name' => 'Faktura revize'], ['id' => $order->id, 'name' => 'Objednávka revize'], 2]],
            array_map(fn (array $row) => [$row['id'], $row['name'], $row['approved'], $row['proposed_by'], $row['document'], $row['source_document'], $row['documents']], $listed), 'The documents whose text contains the name.');

        $recomputed = $this->recomputedBy(fn () => $this->postJson("/api/admin/remembered-names/{$name->id}/approve")->assertOk()->assertJsonPath('data.0.approved', true));
        sort($recomputed);
        $this->assertSame([$invoice->id, $order->id], $recomputed, 'Only the documents whose text contains the name are recomputed.');
        $this->assertNotContains($unrelated->id, $recomputed);
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(0, DB::table('document_identifiers')->where('document_id', $nearMiss->id)->where('source', DocumentIdentifier::FROM_REMEMBERED)->count(), 'One word of the name, both words apart or a longer word: neither recomputed nor given the name.');
            $this->assertSame([], $this->counterparty($nearMiss));
        }
        $this->assertSame([['kind' => 'company', 'value' => '49261735']], $this->counterparty($invoice), 'The invoice gets the counterparty by the name.');
        $this->assertSame([['kind' => 'company', 'value' => '49261735']], $this->counterparty($order), 'The order keeps its own IČO.');
        $this->assertSame(DocumentLink::SAME, app(DocumentLinks::class)->activeLink($invoice, $order)?->counterparty_check, 'The check of the link compares it.');
        $this->assertSame(['key' => 'remembered_names', 'remembered_name_id' => $name->id, 'count' => 2], AuditEvent::query()->where('event', AuditEventType::SettingsRememberedNameApproved->value)->sole()->context);
        $this->assertSame([true, 1], [$this->getJson('/api/admin/remembered-names')->json('data.0.approved'), $this->getJson('/api/admin/remembered-names')->json('data.0.documents')],
            'An approved name counts the documents that take their counterparty from it: the invoice, never the order with its own IČO, although its text has the name and the reader stored the identifier.');
        $this->assertSame(1, DB::table('document_identifiers')->where('document_id', $order->id)->where('source', DocumentIdentifier::FROM_REMEMBERED)->count());
        foreach (AuditEvent::query()->where('event', 'like', 'settings.remembered_name%')->get() as $audited) {
            $this->assertStringNotContainsString('Lambda', (string) json_encode($audited->context));
            $this->assertStringNotContainsString('49261735', (string) json_encode($audited->context));
        }
        $feed = array_values(array_filter($this->getJson('/api/activity')->assertOk()->json('data'), fn (array $entry) => str_starts_with((string) $entry['event'], 'settings.remembered_name')));
        $this->assertEqualsCanonicalizing([AuditEventType::SettingsRememberedNameProposed->value, AuditEventType::SettingsRememberedNameApproved->value], array_column($feed, 'event'), 'The administrator sees them as settings events.');
        $this->assertStringNotContainsString('Lambda', (string) json_encode($feed));
        $this->assertStringNotContainsString('49261735', (string) json_encode($feed));
        Sanctum::actingAs($this->author);
        $this->assertSame([], array_values(array_filter(array_column($this->getJson('/api/activity')->assertOk()->json('data'), 'event'), fn (string $event) => str_starts_with($event, 'settings.'))), 'Settings events only for the administrator.');
    }

    public function test_the_offer_comes_with_a_link_accepted_at_a_hint_too(): void
    {
        [$invoice, $order] = $this->pair();
        DB::table('document_dates')->insert(['document_id' => $order->id, 'date' => '2026-04-15']);
        $module = (new Module)->forceFill(['slug' => 'ai', 'name' => 'Modul ai', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest'], 'granted_events' => [], 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai', 'token_prefix' => 'ctx_ai', 'token_hash' => hash('sha256', 'ctx_ai-token'), 'scopes' => ['inbox:suggest']]);
        $client->save();
        $hint = DocumentRelationHint::query()->create(['document_id' => $invoice->id, 'type_id' => $this->order->id, 'quote' => 'objednávky revize hasicích přístrojů ze dne 15. 4. 2026', 'dates' => ['2026-04-15'], 'client_id' => $client->id]);

        Sanctum::actingAs($this->author);
        $this->assertSame([$order->id], array_column($this->getJson("/api/documents/{$invoice->id}/related")->json('data.hints.0.candidates'), 'id'));
        $answer = $this->postJson("/api/documents/{$invoice->id}/hints/{$hint->id}/link", ['document_id' => $order->id])->assertCreated()->json('data');
        $this->assertSame(['document_id' => $order->id, 'identifiers' => [['kind' => 'company', 'value' => '49261735']]], $answer['remember']);
        $this->propose($this->author, $invoice, $order, 'Lambda Facility s.r.o.')->assertCreated();
    }

    public function test_the_candidates_of_a_hint_share_the_counterparty_by_the_name_only_where_a_document_has_none_of_its_own(): void
    {
        Sanctum::actingAs($this->admin);
        $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Lambda Facility', 'ico' => '49261735'])->assertCreated());
        [$invoice, $order] = $this->pair();
        $byName = $this->document($this->order, 'Objednávka jen se jménem', "Objednávka č. OBJ-2026-8104\nDodavatel: Lambda Facility s.r.o.\n");
        $labelled = $this->document($this->order, 'Objednávka jiné Lambdy', "Objednávka č. OBJ-2026-8105\nDodavatel: Lambda Facility s.r.o., IČ: 24681357\n");
        $this->document($this->order, 'Objednávka jiné firmy', "Objednávka č. OBJ-2026-8106\nDodavatel: Omega Servis s.r.o., IČ: 13572468\n");
        foreach (DB::table('documents')->where('document_type_id', $this->order->id)->pluck('id') as $id) {
            DB::table('document_dates')->insert(['document_id' => $id, 'date' => '2026-04-15']);
        }
        $module = (new Module)->forceFill(['slug' => 'ai', 'name' => 'Modul ai', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest'], 'granted_events' => [], 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai', 'token_prefix' => 'ctx_ai', 'token_hash' => hash('sha256', 'ctx_ai-token'), 'scopes' => ['inbox:suggest']]);
        $client->save();
        DocumentRelationHint::query()->create(['document_id' => $invoice->id, 'type_id' => $this->order->id, 'quote' => 'dle objednávky ze dne 15. 4. 2026', 'dates' => ['2026-04-15'], 'client_id' => $client->id]);

        $hint = $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data.hints.0');
        $this->assertFalse($hint['counterparty_unknown'], 'The invoice has the counterparty by the name.');
        $this->assertEqualsCanonicalizing([$order->id, $byName->id], array_column($hint['candidates'], 'id'),
            'The same counterparty and the date: the order with the IČO and the one with only the name; never the order whose label gives another IČO, although its text has the name too.');
        $this->assertNotContains($labelled->id, array_column($hint['candidates'], 'id'));
    }

    public function test_the_name_is_checked_in_the_text_of_the_document_for_its_length_and_once(): void
    {
        [$invoice, $order] = $this->pair('Úklid Zeta s.r.o.', '36925814');
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();

        foreach ([
            'Zeta' => 'short',
            'Ze ta' => 'short',
            'Omega Facility' => 'not_in_text',
            'Úklid Zet' => 'not_in_text',
            'Zeta s.r.o. Dodavatel' => 'not_in_text',
        ] as $name => $problem) {
            $this->propose($this->author, $invoice, $order, $name)->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.settings.remembered_names.errors.'.$problem));
        }
        $this->propose($this->author, $invoice, $order, '')->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->propose($this->author, $invoice, $order, str_repeat('a', 151))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(0, RememberedName::query()->count());

        $this->propose($this->author, $invoice, $order, 'uklid  ZETA')->assertCreated();
        $this->assertSame('uklid ZETA', RememberedName::query()->sole()->name, 'Folded and without diacritics in the text, as whole words.');
        $this->propose($this->author, $invoice, $order, 'Úklid Zeta')->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.settings.remembered_names.errors.taken'));
        $this->assertSame(1, RememberedName::query()->count());
    }

    public function test_a_word_of_six_characters_or_two_words_with_one_the_full_text_indexes_are_long_enough(): void
    {
        Sanctum::actingAs($this->admin);
        foreach (['Brixen', 'Abc D'] as $name) {
            $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => $name, 'ico' => '11223344'])->assertCreated());
        }
        $this->assertSame(['abc d', 'brixen'], RememberedName::query()->orderBy('folded')->pluck('folded')->all());
    }

    /**
     * The full text compares by the collation of the database, which tells ł, ø, đ, ß and a few more apart from their
     * base letter: a name is read where the phrase in the full text finds it, so an approval recomputes every document
     * that gets the identifier.
     */
    public function test_a_name_is_read_where_the_full_text_finds_it_so_every_document_given_the_name_is_recomputed(): void
    {
        $text = fn (string $supplier) => "Faktura\n".self::OURS."Dodavatel: $supplier\n";
        $docs = [
            'lodz' => $this->document($this->invoice, 'Faktura dopravy', $text('ŁÓDŹ TRANS sp. z o.o.')),
            'lodzPlain' => $this->document($this->invoice, 'Faktura dopravy bez háčků', $text('Lodz Trans sp. z o.o.')),
            'lodzStroke' => $this->document($this->invoice, 'Faktura dopravy bez čárek', $text('Łodz Trans sp. z o.o.')),
            'orsted' => $this->document($this->invoice, 'Invoice wind', $text('Ørsted Service A/S')),
            'orstedPlain' => $this->document($this->invoice, 'Invoice wind plain', $text('Orsted Service A/S')),
        ];
        $given = fn (int $nameId) => array_values(array_map('intval', DB::table('document_identifiers')->where('remembered_name_id', $nameId)->orderBy('document_id')->pluck('document_id')->all()));

        Sanctum::actingAs($this->admin);
        foreach ([
            ['Łódź Trans', '11223344', ['lodz', 'lodzStroke']],
            ['Lodz Trans', '22334455', ['lodzPlain']],
            ['Orsted Service', '33445566', ['orstedPlain']],
        ] as [$name, $ico, $expected]) {
            $recomputed = $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => $name, 'ico' => $ico])->assertCreated());
            sort($recomputed);
            $ids = array_map(fn (string $key) => $docs[$key]->id, $expected);
            $this->assertSame($ids, $recomputed, "$name: the documents the full text finds.");
            foreach ($docs as $document) {
                app(DocumentLinks::class)->refresh($document);
            }
            $this->assertSame($ids, $given(RememberedName::query()->where('name', $name)->sole()->id), "$name: the reader gives the name exactly there, also when every document is read again.");
        }
        $this->assertSame([], $this->counterparty($docs['orsted']), 'ø is not o, for the full text nor for the reader.');

        [$invoice, $order] = $this->pair('Ørsted Wind A/S');
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $this->propose($this->author, $invoice, $order, 'Orsted Wind')->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.settings.remembered_names.errors.not_in_text'));
        $this->propose($this->author, $invoice, $order, 'ØRSTED WIND')->assertCreated();
    }

    public function test_who_may_propose_404_before_403_before_422(): void
    {
        [$invoice, $order] = $this->pair();
        $foreign = $this->document($this->order, 'Objednávka jiného autora', "Objednávka č. OBJ-2026-8102\nDodavatel: Lambda Facility s.r.o., IČ: 49261735\n", $this->admin);
        $invoicesOnly = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury', 'sees_all_documents' => true]);
        $invoicesOnly->documentTypes()->sync([$this->invoice->id]);
        $viewer = User::factory()->create(['role_id' => $invoicesOnly->id]);

        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $foreign->id])->assertCreated();

        $this->propose($this->author, $invoice, $foreign, 'Lambda Facility')->assertNotFound();
        $hiddenAnswer = $this->propose($viewer, $invoice, $order, 'Lambda Facility')->assertNotFound()->json('message');
        Sanctum::actingAs($viewer);
        $this->assertSame($hiddenAnswer, $this->postJson("/api/documents/{$invoice->id}/remembered-names", ['document_id' => 999999, 'name' => 'Lambda Facility'])->assertNotFound()->json('message'), 'A hidden document answers exactly like a missing one.');
        $this->assertSame(
            str_replace('999999', 'ID', (string) $this->postJson('/api/documents/999999/remembered-names', ['document_id' => $invoice->id, 'name' => 'Lambda Facility'])->assertNotFound()->json('message')),
            str_replace((string) $order->id, 'ID', (string) $this->postJson("/api/documents/{$order->id}/remembered-names", ['document_id' => $invoice->id, 'name' => 'Lambda Facility'])->assertNotFound()->json('message')),
            'A hidden document proposed at answers like a missing one.');
        $this->propose($this->colleague, $invoice, $order, 'Lambda Facility')->assertNotFound();

        $colleagues = $this->document($this->order, 'Objednávka kolegy', "Objednávka č. OBJ-2026-8104\nDodavatel: Lambda Facility s.r.o., IČ: 49261735\n", $this->colleague);
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $colleagues->id])->assertCreated();
        $role = $this->author->role_id;
        $this->author->forceFill(['role_id' => $invoicesOnly->id])->save();
        $this->assertSame($hiddenAnswer, $this->propose($this->author->refresh(), $invoice, $colleagues, 'Lambda Facility')->assertNotFound()->json('message'),
            'The link the author added to a document the author no longer sees: exactly like a missing one, nothing of its IČO.');
        $this->assertSame(0, RememberedName::query()->count());
        $this->author->forceFill(['role_id' => $role])->save();

        $this->propose($this->author->refresh(), $invoice, $order, 'Lambda Facility')->assertCreated();

        $formerAdmin = User::factory()->admin()->create();
        $other = $this->document($this->order, 'Objednávka druhá', "Objednávka č. OBJ-2026-8103\nDodavatel: Lambda Facility s.r.o., IČ: 49261735\n", $this->colleague);
        Sanctum::actingAs($formerAdmin);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $other->id])->assertCreated();
        $formerAdmin->forceFill(['role_id' => Role::query()->where('name_key', 'vse')->value('id')])->save();
        $this->propose($formerAdmin->refresh(), $invoice, $other, 'Lambda Facility')->assertForbidden();
    }

    public function test_no_offer_when_the_document_has_a_counterparty_the_other_one_has_none_or_two_or_naše_firma_is_empty(): void
    {
        [$invoice, $order] = $this->pair();
        $own = $this->document($this->invoice, 'Faktura s IČO', "Faktura\n".self::OURS."Dodavatel: Lambda Facility s.r.o., IČO: 49261735\n");
        $two = $this->document($this->order, 'Objednávka dvou firem', "Objednávka\nDodavatel: Lambda Facility s.r.o., IČ: 49261735\nPříkazce: Beta Servis s.r.o., IČ: 11223344\n");
        $none = $this->document($this->order, 'Objednávka bez IČO', "Objednávka\nDodavatel: Lambda Facility s.r.o.\n");
        $oursOnly = $this->document($this->order, 'Objednávka s naším IČO', "Objednávka\nDodavatel: Lambda Facility s.r.o.\nObjednatel: Měřicí odběratel a.s., IČO: 87654321\nDIČ: CZ87654321\n");
        $this->assertSame(['87654321', 'CZ87654321'], DB::table('document_identifiers')->where('document_id', $oursOnly->id)->orderBy('id')->pluck('value')->all(), 'Stored, but ours.');
        Sanctum::actingAs($this->author);
        foreach ([[$own, $order], [$invoice, $two], [$invoice, $none], [$invoice, $oursOnly]] as [$from, $to]) {
            $this->assertNull($this->postJson("/api/documents/{$from->id}/related", ['document_id' => $to->id])->assertCreated()->json('data.remember'));
            $this->propose($this->author, $from, $to, 'Lambda Facility')->assertUnprocessable()->assertJsonPath('errors.document_id.0', __('dms.settings.remembered_names.errors.no_offer'));
        }

        Sanctum::actingAs($this->author);
        $this->assertNotNull($this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated()->json('data.remember'));
        $this->ours();
        $this->assertNull($this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated()->json('data.remember'), 'Without Naše firma the counterparty is not known.');
        $this->propose($this->author, $invoice, $order, 'Lambda Facility')->assertUnprocessable()->assertJsonValidationErrors('document_id');
        $this->assertSame(0, RememberedName::query()->count());
    }

    public function test_a_remembered_name_never_overrides_an_identifier_from_a_label_or_a_field_and_does_not_depend_on_naše_firma(): void
    {
        Sanctum::actingAs($this->admin);
        $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Lambda Facility', 'ico' => '4926 1735'])->assertCreated());
        [$invoice, $order] = $this->pair();
        $labelled = $this->document($this->invoice, 'Faktura jiné Lambdy', "Faktura\nČíslo objednávky: OBJ-2026-8101\n".self::OURS."Dodavatel: Lambda Facility s.r.o., IČO: 24681357\n");
        $this->invoice->defineFields([['key' => 'supplier_ico', 'name' => 'IČO dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $field = $this->linkDocument($this->author, $this->invoice, 'Faktura s polem', ['supplier_ico' => '13572468']);
        $this->indexedFile($field, "Faktura\n".self::OURS."Dodavatel: Lambda Facility s.r.o.\n");
        app(DocumentLinks::class)->refresh($field);

        $this->assertSame([['kind' => 'company', 'value' => '49261735']], $this->counterparty($invoice), 'Only our company: the name gives the counterparty.');
        $this->assertSame([['kind' => 'company', 'value' => '24681357']], $this->counterparty($labelled), 'A label wins.');
        $this->assertSame([['kind' => 'company', 'value' => '13572468']], $this->counterparty($field), 'A field wins.');
        $this->assertSame(1, DB::table('document_identifiers')->where('document_id', $labelled->id)->where('source', DocumentIdentifier::FROM_REMEMBERED)->count(), 'The reader stores the identifier of the name whenever the text contains it.');
        $this->assertSame(DocumentLink::DIFFERENT, app(DocumentLinks::class)->activeLink($labelled, $order)?->counterparty_check, 'The comparison uses the label, never the name over it.');

        $stored = DB::table('document_identifiers')->orderBy('id')->get(['document_id', 'kind', 'value', 'source', 'remembered_name_id'])->all();
        $this->ours('87654321', '49261735');
        app(DocumentLinks::class)->recomputeChecks();
        $this->assertEquals($stored, DB::table('document_identifiers')->orderBy('id')->get(['document_id', 'kind', 'value', 'source', 'remembered_name_id'])->all(), 'The stored identifiers never depend on Naše firma.');
        $this->assertSame([], $this->counterparty($invoice), 'Naše firma excluded from the remembered identifiers too.');
        $this->ours('87654321');
        $this->assertSame([['kind' => 'company', 'value' => '49261735']], $this->counterparty($invoice));
    }

    public function test_an_administrator_adds_and_deletes_names_and_nobody_else_may(): void
    {
        [$invoice, $order] = $this->pair();
        Sanctum::actingAs($this->author);
        $this->getJson('/api/admin/remembered-names')->assertForbidden();
        $this->postJson('/api/admin/remembered-names', ['name' => 'Lambda Facility', 'ico' => '49261735'])->assertForbidden();
        $this->postJson('/api/documents/'.$invoice->id.'/related', ['document_id' => $order->id])->assertCreated();
        $this->propose($this->author, $invoice, $order, 'Lambda Facility')->assertCreated();
        $id = RememberedName::query()->value('id');
        $this->postJson("/api/admin/remembered-names/{$id}/approve")->assertForbidden();
        $this->deleteJson("/api/admin/remembered-names/{$id}")->assertForbidden();
        $this->assertNull(RememberedName::query()->value('approved_at'));

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/remembered-names/999999/approve')->assertNotFound();
        $this->deleteJson('/api/admin/remembered-names/999999')->assertNotFound();
        foreach ([
            [['name' => 'Beta Servis'], 'ico', 'identifiers'],
            [['name' => 'Beta Servis', 'ico' => 'abc'], 'ico', null],
            [['name' => 'Beta Servis', 'dic' => '123'], 'dic', null],
            [['name' => 'Beta Servis', 'ico' => '87654321'], 'ico', 'ours'],
            [['name' => 'Beta Servis', 'dic' => 'CZ87654321'], 'dic', 'ours'],
            [['name' => 'Beta Servis', 'ico' => '11223344', 'dic' => 'CZ99999999'], 'dic', 'two_companies'],
            [['name' => 'Beta', 'ico' => '11223344'], 'name', 'short'],
            [['name' => 'Lambd', 'ico' => '11223344'], 'name', 'short'],
            [['name' => 's.r.o.', 'ico' => '11223344'], 'name', 'short'],
            [['name' => 'lambda facility', 'ico' => '11223344'], 'name', 'taken'],
        ] as [$body, $field, $problem]) {
            $response = $this->postJson('/api/admin/remembered-names', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
            if ($problem !== null) {
                $response->assertJsonPath("errors.$field.0", __('dms.settings.remembered_names.errors.'.$problem));
            }
        }
        $this->assertSame(1, RememberedName::query()->count());

        $beta = $this->document($this->invoice, 'Faktura Beta', "Faktura\n".self::OURS."Dodavatel: Beta Servis s.r.o.\n");
        $recomputed = $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Beta Servis s.r.o.', 'dic' => 'cz 11223344'])->assertCreated()->assertJsonCount(2, 'data'));
        $this->assertSame([$beta->id], $recomputed, 'Found as a phrase also with the words the full text does not index (s.r.o.).');
        $created = RememberedName::query()->where('folded', 'beta servis s.r.o.')->sole();
        $this->assertSame([null, 'CZ11223344', $this->admin->id, $this->admin->id, true], [$created->ico, $created->dic, $created->proposed_by, $created->approved_by, $created->approved_at !== null], 'Added by an administrator: approved at once.');
        $this->assertSame([['kind' => 'vat', 'value' => 'CZ11223344']], $this->counterparty($beta));
        $this->assertSame(['key' => 'remembered_names', 'remembered_name_id' => $created->id, 'count' => 1], AuditEvent::query()->where('event', AuditEventType::SettingsRememberedNameCreated->value)->sole()->context);

        $this->assertSame([$beta->id], $this->recomputedBy(fn () => $this->deleteJson("/api/admin/remembered-names/{$created->id}")->assertOk()->assertJsonCount(1, 'data')));
        $this->assertSame(0, DB::table('document_identifiers')->where('document_id', $beta->id)->where('source', DocumentIdentifier::FROM_REMEMBERED)->count(), 'The identifiers of a deleted name go with it.');
        $this->assertSame([], $this->counterparty($beta));
        $this->assertSame(['key' => 'remembered_names', 'remembered_name_id' => $created->id, 'count' => 1], AuditEvent::query()->where('event', AuditEventType::SettingsRememberedNameDeleted->value)->sole()->context);

        $this->assertSame([], $this->recomputedBy(fn () => $this->deleteJson("/api/admin/remembered-names/{$id}")->assertOk()->assertJsonCount(0, 'data')), 'A proposed name gave nothing: nothing to recompute.');
    }

    public function test_an_approval_is_refused_when_the_identifiers_became_ours(): void
    {
        [$invoice, $order] = $this->pair();
        Sanctum::actingAs($this->author);
        $this->postJson('/api/documents/'.$invoice->id.'/related', ['document_id' => $order->id])->assertCreated();
        $this->propose($this->author, $invoice, $order, 'Lambda Facility')->assertCreated();
        $this->ours('87654321', '49261735');

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/remembered-names/'.RememberedName::query()->value('id').'/approve')->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.settings.remembered_names.errors.ours'));
        $this->assertNull(RememberedName::query()->value('approved_at'));
    }

    public function test_the_inbox_reads_remembered_names_in_the_text_of_an_item_like_the_reader(): void
    {
        $order = $this->document($this->order, 'Objednávka Lambda', "Objednávka č. OBJ-2026-8101\nDodavatel: Lambda Facility s.r.o., IČ: 49261735\n");
        $text = "Faktura\nČíslo objednávky: OBJ-2026-8101\n".self::OURS."Dodavatel: Lambda Facility s.r.o.\n";
        $links = app(DocumentLinks::class);
        $check = fn () => $links->preview($this->admin, $text, $this->invoice)[0]['candidates'][0]['checks']['counterparty'] ?? null;
        $this->assertSame([$order->id], array_column($links->preview($this->admin, $text, $this->invoice)[0]['candidates'], 'id'));
        $this->assertSame(DocumentLink::UNKNOWN, $check());

        Sanctum::actingAs($this->admin);
        $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Lambda Facility', 'ico' => '49261735'])->assertCreated());
        $this->assertSame(DocumentLink::SAME, app(DocumentLinks::class)->preview($this->admin, $text, $this->invoice)[0]['candidates'][0]['checks']['counterparty'] ?? null);
    }

    public function test_the_pages_offer_the_name_field_and_the_list_of_names(): void
    {
        [$invoice] = $this->pair();
        $this->actingAs($this->author)->get("/documents/{$invoice->id}")->assertOk()->assertSee('id="related-remember-name"', false)->assertSee(__('dms.related.remember.title'))
            ->assertSee("'/documents/' + documentId + '/remembered-names'", false);
        $html = (string) $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSee('id="setting-remembered-names"', false)->assertSee(__('dms.settings.remembered_names.title'))
            ->assertSee('dms.confirm(t.rememberedNames.confirm_delete', false)->assertSee('t.names[service.key]', false)->getContent();
        $script = preg_match("/const t = JSON\\.parse\\('([^']*)'\\);/", $html, $match) === 1 ? $match[1] : '';
        $t = json_decode((string) json_decode('"'.$script.'"'), true);
        $this->assertIsArray($t);
        $this->assertSame([__('dms.settings.services.names'), __('dms.settings.remembered_names')], [$t['names'], $t['rememberedNames']], 'The names of the startup services and the texts of the remembered names, each under a key of its own.');
    }

    public function test_an_approved_name_gets_its_counterparty_written_by_document_links_and_points_to_the_target_after_a_merge(): void
    {
        Storage::fake('documents');
        [$invoice, $order] = $this->pair();
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $this->propose($this->author, $invoice, $order, 'Lambda Facility')->assertCreated();
        $name = RememberedName::query()->sole();
        $this->assertNull($name->counterparty_id, 'A proposed name has no counterparty.');

        Sanctum::actingAs($this->admin);
        $queue = Queue::fake();
        $this->postJson("/api/admin/remembered-names/{$name->id}/approve")->assertOk();
        $this->assertNotNull(RememberedName::query()->findOrFail($name->id)->counterparty_id, 'Written with the approval, before the queued recomputation.');
        foreach ($queue->pushed(RecomputeRememberedName::class) as $job) {
            $job->handle(app(DocumentLinks::class));
        }
        $counterparty = (int) RememberedName::query()->findOrFail($name->id)->counterparty_id;
        $this->assertSame($counterparty, (int) CounterpartyIdentifier::query()->where('kind', 'company')->where('value', '49261735')->value('counterparty_id'), 'Counterparties::forName() made it from the IČO of the name.');
        $this->assertSame($counterparty, $this->getJson('/api/admin/remembered-names')->assertOk()->json('data.0.counterparty_id'), 'The list of names links the counterparty.');
        $links = app(DocumentLinks::class);
        $this->assertSame([['id' => $name->id, 'name' => 'Lambda Facility']], $links->otherNames($counterparty));

        $target = app(Counterparties::class)->forName([['kind' => 'vat', 'value' => 'GB318407265']]);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->admin);
        $links->mergeCounterparties($request, $this->admin, Counterparty::query()->findOrFail($counterparty), Counterparty::query()->findOrFail($target));
        $this->assertSame($target, RememberedName::query()->findOrFail($name->id)->counterparty_id, 'The merge points the name to the target in the same transaction.');
        $this->assertSame([], $links->otherNames($counterparty));
        $this->assertSame([['id' => $name->id, 'name' => 'Lambda Facility']], $links->otherNames($target));
        $this->assertSame($target, app(Counterparties::class)->visibleFor($this->admin, $counterparty)?->id, 'The merged id leads to the target.');
    }

    public function test_a_name_whose_first_identifier_has_no_counterparty_gets_the_counterparty_of_the_second_and_nothing_is_made_or_merged(): void
    {
        $other = app(Counterparties::class)->forName([['kind' => 'vat', 'value' => 'GB318407265']]);
        $counts = [Counterparty::query()->count(), CounterpartyIdentifier::query()->count()];

        Sanctum::actingAs($this->admin);
        $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Harrowgate Joinery', 'ico' => '11223344', 'dic' => 'GB 318 4072 65'])->assertCreated());

        $this->assertSame($other, RememberedName::query()->sole()->counterparty_id, 'The IČO has no counterparty, the VAT number has one: that one.');
        $this->assertSame($counts, [Counterparty::query()->count(), CounterpartyIdentifier::query()->count()], 'Nothing is made and nothing is added to it.');
        $this->assertSame(['GB318407265'], CounterpartyIdentifier::query()->where('counterparty_id', $other)->pluck('value')->all());
        $this->assertSame(0, Counterparty::query()->whereNotNull('merged_into_id')->count(), 'Nothing is merged.');
    }

    public function test_names_approved_before_the_update_get_their_counterparty_at_the_end_of_a_recomputation_never_one_of_our_company(): void
    {
        Sanctum::actingAs($this->admin);
        $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Gama Servis', 'ico' => '33445566'])->assertCreated());
        $this->recomputedBy(fn () => $this->postJson('/api/admin/remembered-names', ['name' => 'Delta Servis', 'ico' => '44556677'])->assertCreated());
        $this->assertSame(2, RememberedName::query()->whereNotNull('counterparty_id')->count());
        Counterparty::query()->delete();
        $this->assertSame(0, RememberedName::query()->whereNotNull('counterparty_id')->count(), 'As on an archive of version 0.21.');
        $this->ours('87654321', '44556677');

        app(DocumentLinks::class)->refreshMany();

        $gama = RememberedName::query()->where('folded', 'gama servis')->sole();
        $this->assertNotNull($gama->counterparty_id);
        $this->assertSame([(int) $gama->counterparty_id], array_values(array_map('intval', CounterpartyIdentifier::query()->where('value', '33445566')->pluck('counterparty_id')->all())));
        $this->assertNull(RememberedName::query()->where('folded', 'delta servis')->sole()->counterparty_id, 'A name that gives an identifier of Naše firma gets no counterparty.');
        $this->assertSame(0, CounterpartyIdentifier::query()->where('value', '44556677')->count());
    }
}
