<?php

namespace Tests\Feature;

use App\Audit\AuditFeed;
use App\Audit\AuditLog;
use App\Documents\CounterpartyException;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A2: the decisions of people in App\Documents\Counterparties (service level; the routes come with
 * parts A5 and A6). A manual choice replaces the counterparties of a document (at most five, visible, never ours, a
 * merged one as its target) and restore() brings the automatic ones back, both in the history of the document and
 * neither saving the document; whoever sees an unnamed counterparty names it, only the administrator renames, merges
 * and edits identifiers; every refusal has its code; the audit keeps ids, kinds and counts, never a name or a value.
 */
class CounterpartiesDecisionsTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private const NAME = 'Truhlářství Javor s.r.o.';

    private User $admin;

    private User $author;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->author = User::factory()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->ours();
    }

    private function document(?User $owner = null, ?DocumentType $type = null): Document
    {
        return $this->partyDocument($type ?? $this->invoice, $owner ?? $this->author, 'Faktura', ['number' => 'FV-1']);
    }

    private function refusal(callable $action): CounterpartyException
    {
        try {
            $action();
        } catch (CounterpartyException $e) {
            return $e;
        }
        $this->fail('The action is refused.');
    }

    /**
     * @param  list<int>  $chosen
     * @return list<int>
     */
    private function chooseAs(User $user, Document $document, array $chosen): array
    {
        return $this->counterparties()->choose($this->requestBy($user), $user, $document, $chosen);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertEvent(string $event, string $subject, int $subjectId, array $context, ?User $actor): void
    {
        $audit = AuditEvent::query()->where('event', $event)->latest('id')->firstOrFail();
        $this->assertSame([$subject, $subjectId, $actor?->id], [$audit->subject_type, (int) $audit->subject_id, $audit->actor_id === null ? null : (int) $audit->actor_id], $event);
        $this->assertSame($context, $audit->context, "$event keeps ids, kinds and counts only.");
    }

    public function test_choose_replaces_the_rows_of_the_document_with_manual_ones_and_never_saves_the_document(): void
    {
        $document = $this->document();
        $automatic = $this->counterpartyOn($document, 'company 41862739');
        $first = $this->counterpartyOn($this->document(), 'company 47290615');
        $second = $this->counterpartyOn($this->document(), 'vat GB318407265');
        DB::table('documents')->where('id', $document->id)->update(['updated_at' => '2026-01-02 03:04:05']);
        $before = DB::table('documents')->where('id', $document->id)->first();

        $writes = $this->writesOf(fn () => $this->assertSame([$first, $second], $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$second, $first, $second])));

        $this->assertSame([$first => DocumentCounterparty::MANUAL, $second => DocumentCounterparty::MANUAL], $this->rowsOf($document));
        $this->assertSame([$this->author->id], array_values(array_unique(array_map('intval', DocumentCounterparty::query()->where('document_id', $document->id)->pluck('set_by')->all()))));
        $this->assertNotNull(Counterparty::query()->find($automatic), 'The counterparty the document had stays (only the synchronization deletes orphans).');
        $this->assertEquals($before, DB::table('documents')->where('id', $document->id)->first(), 'Metadata, updated_at, version and state stay.');
        $this->assertSame([], preg_grep('/^update `documents`/', $writes), 'The document is never saved.');
        $this->assertEvent('document.counterparty_set', AuditLog::SUBJECT_DOCUMENT, $document->id, ['counterparty_ids' => [$first, $second], 'previous_source' => 'auto', 'count' => 2], $this->author);

        $this->assertSame([], $this->writesOf(fn () => $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$first, $second])), 'The same choice again changes nothing.');
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $document, [$first]);
        $this->assertEvent('document.counterparty_set', AuditLog::SUBJECT_DOCUMENT, $document->id, ['counterparty_ids' => [$first], 'previous_source' => 'manual', 'count' => 1], $this->admin);
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.counterparty_set')->count());

        $empty = $this->document();
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $empty, [$second]);
        $this->assertEvent('document.counterparty_set', AuditLog::SUBJECT_DOCUMENT, $empty->id, ['counterparty_ids' => [$second], 'previous_source' => null, 'count' => 1], $this->author);
    }

    public function test_choose_takes_at_most_five_visible_counterparties_never_ours_and_a_merged_one_as_its_target(): void
    {
        $order = $this->partyType('Objednávka');
        $document = $this->document();
        $ids = [];
        foreach (range(1, 6) as $i) {
            $ids[] = $this->counterpartyOn($this->document(), 'company 4186273'.$i);
        }
        $hidden = $this->counterpartyOn($this->document($this->admin, $order), 'company 52714069');
        $ours = Counterparty::query()->create([]);
        CounterpartyIdentifier::query()->create(['counterparty_id' => $ours->id, 'kind' => 'vat', 'value' => 'CZ87654321']);
        $this->counterpartyOn($this->document(), 'company 63195728');
        $source = (int) $this->holder('company 63195728');
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($ids[0]));
        $invoicesOnly = $this->userOfTypes($this->invoice);
        $mine = $this->document($invoicesOnly);

        $max = $this->refusal(fn () => $this->chooseAs($invoicesOnly, $mine, $ids));
        $this->assertSame(['max', 422], [$max->errorCode, $max->status]);
        $missing = $this->refusal(fn () => $this->chooseAs($invoicesOnly, $mine, [$ids[1], 999999]));
        $invisible = $this->refusal(fn () => $this->chooseAs($invoicesOnly, $mine, [$ids[1], $hidden]));
        $this->assertSame(['not_found', 422], [$invisible->errorCode, $invisible->status], 'A counterparty only of documents the user does not find is refused…');
        $this->assertEquals([$missing->errorCode, $missing->status, $missing->counterpartyId, $missing->getMessage()], [$invisible->errorCode, $invisible->status, $invisible->counterpartyId, $invisible->getMessage()], '…exactly like a missing one.');
        $this->assertSame('ours', $this->refusal(fn () => $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $document, [$ids[1], $ours->id]))->errorCode);
        $this->assertSame([], $this->rowsOf($mine), 'A refused choice changes nothing.');

        $this->assertSame([$ids[0], $ids[1]], $this->chooseAs($invoicesOnly, $mine, [$source, $ids[1], $ids[0]]), 'A merged id stands for its target, once.');
        $this->assertSame([$ids[0] => 'manual', $ids[1] => 'manual'], $this->rowsOf($mine));
        $this->assertSame([$hidden], $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $document, [$hidden]), 'The administrator sees every counterparty.');

        $this->expectException(InvalidArgumentException::class);
        $this->chooseAs($invoicesOnly, $mine, []);
    }

    public function test_a_counterparty_merged_while_it_is_being_chosen_is_refused_like_a_missing_one(): void
    {
        $document = $this->document();
        $chosen = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 41862739'));
        $target = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 47290615'));
        $merged = false;
        DB::listen(function (QueryExecuted $query) use (&$merged, $chosen, $target) {
            if (! $merged && preg_match('/^select `id` from `documents` .* for update$/', $query->sql) === 1) {
                $merged = true;
                $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, $chosen, $target);
            }
        });

        $refused = $this->refusal(fn () => $this->chooseAs($this->author, $document, [$chosen->id]));

        $this->assertTrue($merged, 'The administrator merged it after the check of visibility, before the rows.');
        $this->assertSame(['not_found', 422], [$refused->errorCode, $refused->status]);
        $this->assertSame([], $this->rowsOf($document), 'No manual row points to a merged counterparty.');
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.counterparty_set')->count());
    }

    public function test_a_manual_choice_needs_the_switch_of_the_type_and_our_company(): void
    {
        $document = $this->document();
        $chosen = $this->counterpartyOn($this->document(), 'company 41862739');

        $this->invoice->forceFill(['counterparties' => false])->save();
        $off = $this->refusal(fn () => $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$chosen]));
        $this->assertSame(['counterparties_off', 409], [$off->errorCode, $off->status]);
        $this->assertSame('counterparties_off', $this->refusal(fn () => $this->counterparties()->restore($this->requestBy($this->author), $document, []))->errorCode);

        $this->invoice->forceFill(['counterparties' => true])->save();
        $this->noOurs();
        $missing = $this->refusal(fn () => $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$chosen]));
        $this->assertSame(['our_company_missing', 409], [$missing->errorCode, $missing->status]);
        $this->assertSame([], $this->rowsOf($document));
    }

    public function test_restore_ends_the_manual_choice_and_brings_the_automatic_counterparties_back(): void
    {
        $document = $this->document();
        $automatic = $this->counterpartyOn($document, 'company 41862739', 'vat GB318407265');
        $chosen = $this->counterpartyOn($this->document(), 'company 47290615');
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$chosen]);
        $before = DB::table('documents')->where('id', $document->id)->first();

        $writes = $this->writesOf(fn () => $this->assertSame(2, $this->counterparties()->restore($this->requestBy($this->author), $document, self::party('company 41862739', 'vat GB318407265'))));

        $this->assertSame([$automatic => 'auto', (int) $this->holder('vat GB318407265') => 'auto'], $this->rowsOf($document));
        $this->assertEquals($before, DB::table('documents')->where('id', $document->id)->first());
        $this->assertSame([], preg_grep('/^update `documents`/', $writes), 'The document is never saved.');
        $this->assertEvent('document.counterparty_cleared', AuditLog::SUBJECT_DOCUMENT, $document->id, ['count' => 2], $this->author);

        $this->assertSame([], $this->writesOf(fn () => $this->assertSame(2, $this->counterparties()->restore($this->requestBy($this->author), $document, self::party('company 41862739')))), 'Without a manual choice nothing happens.');
        $this->assertSame(1, AuditEvent::query()->where('event', 'document.counterparty_cleared')->count());

        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$chosen]);
        $this->assertSame(0, $this->counterparties()->restore($this->requestBy($this->admin), $document, null), 'Unknown identifiers: none until the next recomputation.');
        $this->assertSame([], $this->rowsOf($document));
        $this->assertEvent('document.counterparty_cleared', AuditLog::SUBJECT_DOCUMENT, $document->id, ['count' => 0], $this->admin);
    }

    public function test_whoever_sees_an_unnamed_counterparty_names_it_only_the_administrator_renames_it(): void
    {
        $order = $this->partyType('Objednávka');
        $counterparty = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 41862739'));
        $foreign = Counterparty::query()->findOrFail($this->counterpartyOn($this->document($this->admin, $order), 'company 52714069'));
        $invoicesOnly = $this->userOfTypes($this->invoice);
        $participant = $this->userOfTypes($this->invoice);
        $authored = $this->partyDocument($order, $participant);
        $this->counterparties()->sync([$authored->id => self::party('company 52714069')]);

        $hidden = $this->refusal(fn () => $this->counterparties()->name($this->requestBy($participant), $participant, $foreign, 'Elektro Rybník'));
        $this->assertSame(['not_found', 404], [$hidden->errorCode, $hidden->status], 'An author sees the document of a type the role does not allow (visibleTo), but never names its counterparty.');
        $this->assertSame('name', $this->refusal(fn () => $this->counterparties()->name($this->requestBy($invoicesOnly), $invoicesOnly, $counterparty, " \u{200B}J\u{202E} "))->errorCode, 'Two characters at least after the cleaning.');
        $this->assertSame('name', $this->refusal(fn () => $this->counterparties()->name($this->requestBy($invoicesOnly), $invoicesOnly, $counterparty, '– –'))->errorCode, 'A letter or a digit.');

        $named = $this->counterparties()->name($this->requestBy($invoicesOnly), $invoicesOnly, $counterparty, "  <b>Truhlářství</b>\n Javor\u{200B} s.r.o.  ");
        $this->assertSame(self::NAME, $named->name);
        $this->assertSame($invoicesOnly->id, $named->named_by);
        $this->assertEvent('counterparty.named', AuditLog::SUBJECT_COUNTERPARTY, $counterparty->id, [], $invoicesOnly);

        $renaming = $this->refusal(fn () => $this->counterparties()->name($this->requestBy($invoicesOnly), $invoicesOnly, $named, 'Javor a syn'));
        $this->assertSame(['not_allowed', 403], [$renaming->errorCode, $renaming->status]);
        $this->assertSame([], $this->writesOf(fn () => $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $named, self::NAME)), 'The same name again changes nothing.');
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $named, str_repeat('Javor ', 40));
        $this->assertSame(Counterparty::MAX, mb_strlen((string) $named->refresh()->name) + 1, 'Cut to 150 characters, then trimmed.');
        $this->assertEvent('counterparty.renamed', AuditLog::SUBJECT_COUNTERPARTY, $counterparty->id, [], $this->admin);
        $this->assertStringNotContainsString('Javor', (string) json_encode(AuditEvent::query()->get()->map->context), 'The audit never keeps a name.');
    }

    public function test_the_demo_data_name_the_counterparty_of_an_identifier_as_the_system(): void
    {
        $found = $this->counterpartyOn($this->document(), 'vat CZ41862739');

        $this->assertSame($found, $this->counterparties()->nameByIdentifier('company', '418 62 739', self::NAME), 'Found through the twin of the IČO.');
        $this->assertSame(self::NAME, Counterparty::query()->findOrFail($found)->name);
        $this->assertEvent('counterparty.named', AuditLog::SUBJECT_COUNTERPARTY, $found, [], null);

        $made = $this->counterparties()->nameByIdentifier('company', '12345678', 'Ukázková dodávka s.r.o.');
        $this->assertSame(['company 12345678'], $this->identifiersOf($made));
        $this->assertSame([null, 'Ukázková dodávka s.r.o.'], [Counterparty::query()->findOrFail($made)->named_by, Counterparty::query()->findOrFail($made)->name]);
        $this->assertSame([], $this->writesOf(fn () => $this->counterparties()->nameByIdentifier('company', '12345678', 'Ukázková dodávka s.r.o.')), 'Again, nothing changes.');

        $this->expectException(InvalidArgumentException::class);
        $this->counterparties()->nameByIdentifier('iban', 'CZ42 0300', 'Banka');
    }

    public function test_merge_moves_identifiers_rows_and_earlier_merges_and_a_manual_row_stays_manual(): void
    {
        $shared = $this->document();
        $onlySource = $this->document();
        $manual = $this->document();
        $both = $this->document();
        $source = $this->counterpartyOn($shared, 'company 41862739', 'vat CZ41862739');
        $this->counterparties()->sync([$onlySource->id => self::party('company 41862739')]);
        $target = $this->counterpartyOn($this->document(), 'vat GB318407265');
        $this->counterparties()->sync([$shared->id => self::party('company 41862739', 'vat CZ41862739', 'vat GB318407265')]);
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $manual, [$source]);
        DB::table('document_counterparties')->insert([
            ['document_id' => $both->id, 'counterparty_id' => $source, 'source' => 'manual', 'set_by' => $this->author->id, 'created_at' => now()],
            ['document_id' => $both->id, 'counterparty_id' => $target, 'source' => 'auto', 'set_by' => null, 'created_at' => now()],
        ]);
        $earlier = $this->counterpartyOn($earlierDocument = $this->document(), 'company 47290615');
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($earlier), Counterparty::query()->findOrFail($source));
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), self::NAME);

        $manualDocuments = $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));

        $this->assertSame([$manual->id, $both->id], $manualDocuments, 'The documents whose manual rows are the target\'s now.');
        $this->assertSame(['company 41862739', 'company 47290615', 'vat CZ41862739', 'vat GB318407265'], $this->identifiersOf($target));
        $this->assertSame([], $this->identifiersOf($source));
        $this->assertSame([$target => 'auto'], $this->rowsOf($shared), 'A document with both keeps one row.');
        $this->assertSame([$target => 'auto'], $this->rowsOf($onlySource));
        $this->assertSame([$target => 'manual'], $this->rowsOf($manual));
        $this->assertSame([$target => 'auto'], $this->rowsOf($earlierDocument), 'The documents of the earlier merge too.');
        $this->assertSame([$target => 'manual'], $this->rowsOf($both), 'A manual row stays manual.');
        $this->assertSame($this->author->id, DocumentCounterparty::query()->where('document_id', $both->id)->value('set_by'));
        $merged = Counterparty::query()->findOrFail($source);
        $this->assertSame([$target, $this->admin->id], [$merged->merged_into_id, $merged->merged_by]);
        $this->assertNotNull($merged->merged_at);
        $this->assertSame($target, Counterparty::query()->findOrFail($earlier)->merged_into_id, 'An earlier merge into the source points to the target.');
        $this->assertSame(self::NAME, Counterparty::query()->findOrFail($target)->name, 'An unnamed target takes the name of the source.');
        $this->assertSame($target, $this->counterparties()->visibleFor($this->admin, $earlier)?->id);
        $this->assertEvent('counterparty.merged', AuditLog::SUBJECT_COUNTERPARTY, $source, ['into_id' => $target, 'count' => 5, 'identifiers' => 3, 'merges' => 1], $this->admin);

        $kept = $this->counterpartyOn($this->document(), 'company 52714069');
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($kept), 'Úklidová firma Lesk s.r.o.');
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($target), Counterparty::query()->findOrFail($kept));
        $this->assertSame('Úklidová firma Lesk s.r.o.', Counterparty::query()->findOrFail($kept)->name, 'A named target keeps its name.');
        $this->assertSame($kept, Counterparty::query()->findOrFail($source)->merged_into_id, 'Every earlier merge follows: one step to the counterparty that is left.');
    }

    public function test_merge_is_refused_for_the_same_or_a_merged_counterparty_and_for_a_user(): void
    {
        $a = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 41862739'));
        $b = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 47290615'));
        $c = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 52714069'));
        $request = $this->requestBy($this->admin);

        $user = $this->refusal(fn () => $this->counterparties()->merge($this->requestBy($this->author), $this->author, $a, $b));
        $this->assertSame(['not_allowed', 403], [$user->errorCode, $user->status]);
        $this->assertSame('same', $this->refusal(fn () => $this->counterparties()->merge($request, $this->admin, $a, $a))->errorCode);
        $this->counterparties()->merge($request, $this->admin, $a, $b);
        $this->assertSame('merged', $this->refusal(fn () => $this->counterparties()->merge($request, $this->admin, $a, $c))->errorCode);
        $this->assertSame('merged', $this->refusal(fn () => $this->counterparties()->merge($request, $this->admin, $c, $a))->errorCode);
        $this->assertSame(1, AuditEvent::query()->where('event', 'counterparty.merged')->count());
    }

    public function test_an_administrator_adds_an_identifier_normalized_never_invalid_ours_or_taken(): void
    {
        $counterparty = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 41862739'));
        $other = $this->counterpartyOn($this->document(), 'company 52714069');
        $manual = $this->document();
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $manual, [$counterparty->id]);
        $request = $this->requestBy($this->admin);
        $add = fn (string $kind, string $value) => $this->counterparties()->addIdentifier($request, $this->admin, $counterparty, $kind, $value);

        $this->assertSame([$manual->id], $add('vat', 'gb 318 4072 65'), 'The documents with manual rows of the counterparty.');
        $added = CounterpartyIdentifier::query()->where('value', 'GB318407265')->sole();
        $this->assertSame([$counterparty->id, 'vat', $this->admin->id], [$added->counterparty_id, $added->kind, $added->added_by]);
        $this->assertEvent('counterparty.identifier_added', AuditLog::SUBJECT_COUNTERPARTY, $counterparty->id, ['kind' => 'vat'], $this->admin);
        $add('vat', 'CZ41862739');
        $this->assertSame(['company 41862739', 'vat CZ41862739', 'vat GB318407265'], $this->identifiersOf($counterparty->id), 'The twin of its own IČO is welcome.');

        foreach ([['company', '123-45-6789'], ['vat', '12345678'], ['iban', 'CZ4203000000000273194105']] as [$kind, $value]) {
            $invalid = $this->refusal(fn () => $add($kind, $value));
            $this->assertSame(['invalid', 422], [$invalid->errorCode, $invalid->status], "$kind $value");
        }
        $this->assertSame('ours', $this->refusal(fn () => $add('company', '87654321'))->errorCode);
        $this->assertSame('ours', $this->refusal(fn () => $add('vat', 'cz 876 54 321'))->errorCode);
        foreach ([['company', '52714069'], ['vat', 'CZ52714069']] as [$kind, $value]) {
            $taken = $this->refusal(fn () => $add($kind, $value));
            $this->assertSame(['taken', 422, $other], [$taken->errorCode, $taken->status, $taken->counterpartyId], "$kind $value or its twin belongs to the other counterparty.");
        }
        foreach ([['company', '41862739'], ['vat', 'cz 418 627 39']] as [$kind, $value]) {
            $own = $this->refusal(fn () => $add($kind, $value));
            $this->assertSame(['taken', 422, null], [$own->errorCode, $own->status, $own->counterpartyId], "$kind $value: it holds the identifier already, there is no other counterparty to merge with.");
        }
        $user = $this->refusal(fn () => $this->counterparties()->addIdentifier($this->requestBy($this->author), $this->author, $counterparty, 'vat', 'DE274961538'));
        $this->assertSame(['not_allowed', 403], [$user->errorCode, $user->status]);
        $this->assertSame(2, AuditEvent::query()->where('event', 'counterparty.identifier_added')->count());
        $this->assertStringNotContainsString('318407265', (string) json_encode(AuditEvent::query()->get()->map->context), 'The audit never keeps a value.');
    }

    public function test_an_administrator_removes_an_identifier_never_the_last_one_or_a_twin_of_one_it_keeps(): void
    {
        $automatic = $this->document();
        $counterparty = Counterparty::query()->findOrFail($this->counterpartyOn($automatic, 'company 41862739', 'vat CZ41862739'));
        $manual = $this->document();
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $manual, [$counterparty->id]);
        $request = $this->requestBy($this->admin);
        $this->counterparties()->addIdentifier($request, $this->admin, $counterparty, 'vat', 'GB318407265');
        $id = fn (string $value) => (int) CounterpartyIdentifier::query()->where('value', $value)->value('id');
        $remove = fn (int $identifierId) => $this->counterparties()->removeIdentifier($request, $this->admin, $counterparty, $identifierId);

        $this->assertSame('same_company', $this->refusal(fn () => $remove($id('41862739')))->errorCode, 'The synchronization would find the documents through the DIČ again.');
        $this->assertSame('same_company', $this->refusal(fn () => $remove($id('CZ41862739')))->errorCode);
        $other = $this->counterpartyOn($this->document(), 'company 52714069');
        $foreign = $this->refusal(fn () => $remove($id('52714069')));
        $this->assertSame(['not_found', 404], [$foreign->errorCode, $foreign->status]);
        $user = $this->refusal(fn () => $this->counterparties()->removeIdentifier($this->requestBy($this->author), $this->author, $counterparty, $id('GB318407265')));
        $this->assertSame(['not_allowed', 403], [$user->errorCode, $user->status]);

        $this->assertSame(['manual' => [$manual->id], 'auto' => [$automatic->id]], $remove($id('GB318407265')));
        $this->assertEvent('counterparty.identifier_removed', AuditLog::SUBJECT_COUNTERPARTY, $counterparty->id, ['kind' => 'vat'], $this->admin);
        $this->assertSame(['company 41862739', 'vat CZ41862739'], $this->identifiersOf($counterparty->id));

        $single = Counterparty::query()->findOrFail($other);
        $last = $this->refusal(fn () => $this->counterparties()->removeIdentifier($request, $this->admin, $single, $id('52714069')));
        $this->assertSame(['last_identifier', 422], [$last->errorCode, $last->status]);
        $this->assertSame(['company 52714069'], $this->identifiersOf($other));
    }

    public function test_the_events_of_counterparties_are_for_the_administrator_and_have_sentences(): void
    {
        $counterparty = Counterparty::query()->findOrFail($this->counterpartyOn($this->document(), 'company 41862739'));
        $this->counterparties()->name($this->requestBy($this->author), $this->author, $counterparty, self::NAME);

        foreach (['counterparty.named', 'counterparty.renamed', 'counterparty.merged', 'counterparty.identifier_added', 'counterparty.identifier_removed'] as $event) {
            $this->assertTrue(AuditFeed::isAdminOnly($event), $event);
        }
        foreach (['document.counterparty_set', 'document.counterparty_cleared'] as $event) {
            $this->assertFalse(AuditFeed::isAdminOnly($event), "$event is in the history of the document.");
        }
        $this->assertSame([], preg_grep('/^counterparty\./', array_column(app(AuditFeed::class)->activity($this->author, 10)->all(), 'event')), 'The author does not see even the own naming in the activity.');
        $this->assertSame(['counterparty.named'], array_values(array_unique(array_column(app(AuditFeed::class)->activity($this->admin, 10)->filter(fn (AuditEvent $event) => $event->subject_type === AuditLog::SUBJECT_COUNTERPARTY)->all(), 'event'))));
    }
}
