<?php

namespace Tests\Feature;

use App\Documents\CounterpartyChange;
use App\Documents\DocumentLinks;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 31, part A (T3): the business partners of one document for the bulk change. chooseWithResult() and
 * restoreWithResult() (and their DocumentLinks counterparts) do what choose() and restore() do, merge the extra
 * context (batch_id, batch_undo_of) into the audit without replacing a key of today, and answer whether the rows
 * changed, the source and the counterparties before (read under the lock) and the event; choose() and restore() still
 * answer the chosen counterparties and their count. manualChoice() and wouldChange() are the one reading and
 * comparison the bulk change uses, the same comparison choose() makes.
 */
class CounterpartyChangeTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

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

    private function document(): Document
    {
        return $this->partyDocument($this->invoice, $this->author, 'Faktura', ['number' => 'FV-1']);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $context
     */
    private function choose(Document $document, array $ids, array $context = []): CounterpartyChange
    {
        return $this->counterparties()->chooseWithResult($this->requestBy($this->author), $this->author, $document, $ids, $context);
    }

    /**
     * @param  list<int>  $previousIds
     * @param  list<int>|null  $ids
     */
    private function assertChange(CounterpartyChange $change, bool $changed, ?string $previousSource, array $previousIds, ?array $ids): void
    {
        $this->assertSame([$changed, $previousSource, $previousIds], [$change->changed, $change->previousSource, $change->previousIds]);
        if ($ids !== null) {
            $this->assertSame($ids, $change->ids);
        }
        $event = AuditEvent::query()->latest('id')->first();
        $this->assertSame($changed ? $event?->id : null, $change->auditEventId);
    }

    public function test_a_choice_answers_the_state_before_and_its_event_with_the_extra_context(): void
    {
        $first = $this->counterpartyOn($this->document(), 'company 41862739');
        $second = $this->counterpartyOn($this->document(), 'company 47290615');
        $bare = $this->document();
        $automatic = $this->document();
        $this->counterparties()->sync([$automatic->id => self::party('company 41862739', 'company 52714069')]);
        $autoIds = array_keys($this->rowsOf($automatic));

        $this->assertChange($this->choose($bare, [$second], ['batch_id' => 5]), true, null, [], [$second]);
        $this->assertSame(['counterparty_ids' => [$second], 'previous_source' => null, 'count' => 1, 'batch_id' => 5], AuditEvent::query()->latest('id')->firstOrFail()->context, 'The keys of today first, the extra context after them.');

        $this->assertChange($this->choose($automatic, [$second, $first], ['batch_id' => 6, 'batch_undo_of' => 2]), true, DocumentCounterparty::AUTO, $autoIds, [$first, $second]);
        $this->assertSame(['counterparty_ids' => [$first, $second], 'previous_source' => DocumentCounterparty::AUTO, 'count' => 2, 'batch_id' => 6, 'batch_undo_of' => 2], AuditEvent::query()->latest('id')->firstOrFail()->context);

        $this->assertChange($this->choose($automatic, [$second], ['count' => 99, 'previous_source' => 'x', 'batch_id' => 7]), true, DocumentCounterparty::MANUAL, [$first, $second], [$second]);
        $this->assertSame(['counterparty_ids' => [$second], 'previous_source' => DocumentCounterparty::MANUAL, 'count' => 1, 'batch_id' => 7], AuditEvent::query()->latest('id')->firstOrFail()->context, 'The extra context never replaces a key of today.');
        $this->assertSame([$second => DocumentCounterparty::MANUAL], $this->rowsOf($automatic));
    }

    public function test_the_same_manual_choice_again_is_no_change_without_an_event(): void
    {
        $first = $this->counterpartyOn($this->document(), 'company 41862739');
        $second = $this->counterpartyOn($this->document(), 'company 47290615');
        $document = $this->document();
        $this->choose($document, [$first, $second]);
        $events = AuditEvent::query()->count();

        $writes = $this->writesOf(fn () => $this->assertChange($this->choose($document, [$second, $first, $second], ['batch_id' => 8]), false, DocumentCounterparty::MANUAL, [$first, $second], [$first, $second]));

        $this->assertSame([], $writes, 'Nothing is written.');
        $this->assertSame($events, AuditEvent::query()->count());
        $this->assertSame([$first, $second], $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$first, $second]), 'choose() still answers the chosen counterparties.');
    }

    public function test_restoring_answers_the_manual_choice_before_and_the_automatic_counterparties_after(): void
    {
        $document = $this->document();
        $this->counterparties()->sync([$document->id => self::party('company 41862739', 'vat GB318407265')]);
        $automatic = array_keys($this->rowsOf($document));
        $chosen = $this->counterpartyOn($this->document(), 'company 47290615');
        $this->choose($document, [$chosen]);

        $change = $this->counterparties()->restoreWithResult($this->requestBy($this->author), $document, self::party('company 41862739', 'vat GB318407265'), [], [], ['batch_id' => 9, 'batch_undo_of' => 4]);

        $this->assertChange($change, true, DocumentCounterparty::MANUAL, [$chosen], $automatic);
        $this->assertSame(array_fill_keys($automatic, DocumentCounterparty::AUTO), $this->rowsOf($document));
        $this->assertSame(['count' => 2, 'batch_id' => 9, 'batch_undo_of' => 4], AuditEvent::query()->where('event', 'document.counterparty_cleared')->sole()->context);
    }

    public function test_restoring_without_a_manual_choice_answers_the_rows_unchanged_without_an_event(): void
    {
        $document = $this->document();
        $this->counterparties()->sync([$document->id => self::party('company 41862739')]);
        $automatic = array_keys($this->rowsOf($document));
        $bare = $this->document();

        $writes = $this->writesOf(function () use ($document, $bare, $automatic) {
            $this->assertChange($this->counterparties()->restoreWithResult($this->requestBy($this->author), $document, self::party('company 41862739'), [], [], ['batch_id' => 1]), false, DocumentCounterparty::AUTO, $automatic, $automatic);
            $this->assertChange($this->counterparties()->restoreWithResult($this->requestBy($this->author), $bare, [], [], [], ['batch_id' => 1]), false, null, [], []);
            $this->assertSame(1, $this->counterparties()->restore($this->requestBy($this->author), $document, self::party('company 41862739')), 'restore() still answers the count.');
        });

        $this->assertSame([], $writes);
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.counterparty_cleared')->count());
    }

    public function test_document_links_pass_the_context_and_answer_the_result_while_the_old_methods_answer_as_before(): void
    {
        $links = app(DocumentLinks::class);
        $chosen = $this->counterpartyOn($this->document(), 'company 41862739');
        $document = $this->document();

        $change = $links->chooseCounterpartiesWithResult($this->requestBy($this->author), $this->author, $document, [$chosen], ['batch_id' => 11]);
        $this->assertChange($change, true, null, [], [$chosen]);
        $this->assertSame(11, AuditEvent::query()->where('event', 'document.counterparty_set')->sole()->context['batch_id']);
        $this->assertSame([$chosen], $links->chooseCounterparties($this->requestBy($this->author), $this->author, $document, [$chosen]));

        $restored = $links->restoreCounterpartiesWithResult($this->requestBy($this->author), $document, ['batch_id' => 12, 'batch_undo_of' => 11]);
        $this->assertChange($restored, true, DocumentCounterparty::MANUAL, [$chosen], []);
        $this->assertSame(['count' => 0, 'batch_id' => 12, 'batch_undo_of' => 11], AuditEvent::query()->where('event', 'document.counterparty_cleared')->sole()->context);
        $this->assertSame(0, $links->restoreCounterparties($this->requestBy($this->author), $document));
        $this->assertSame([], $this->rowsOf($document));
    }

    public function test_the_manual_choice_and_the_comparison_agree_with_choose(): void
    {
        $first = $this->counterpartyOn($this->document(), 'company 41862739');
        $second = $this->counterpartyOn($this->document(), 'company 47290615');
        $bare = $this->document();
        $automatic = $this->document();
        $this->counterparties()->sync([$automatic->id => self::party('company 41862739')]);
        $manual = $this->document();
        $this->choose($manual, [$second, $first]);
        $register = $this->counterparties();

        $this->assertNull($register->manualChoice($bare->id));
        $this->assertNull($register->manualChoice($automatic->id), 'Automatic counterparties are no manual choice.');
        $this->assertSame([$first, $second], $register->manualChoice($manual->id));

        $this->assertTrue($register->wouldChange($bare, [$first]));
        $this->assertTrue($register->wouldChange($automatic, [$first]), 'The automatic counterparty chosen by hand is a change (the source changes).');
        $this->assertFalse($register->wouldChange($manual, [$second, $first]));
        $this->assertTrue($register->wouldChange($manual, [$first]));

        foreach ([[$bare, [$first]], [$automatic, [$first]], [$manual, [$first, $second]], [$manual, [$second]]] as [$document, $ids]) {
            $would = $register->wouldChange($document, $ids);
            $this->assertSame($would, $this->choose($document, $ids)->changed, 'wouldChange() answers what choose() does.');
        }
    }

    public function test_a_merged_counterparty_counts_as_its_target(): void
    {
        $source = $this->counterpartyOn($this->document(), 'company 41862739');
        $target = $this->counterpartyOn($this->document(), 'company 47290615');
        $document = $this->document();
        $this->choose($document, [$target]);
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));

        $this->assertFalse($this->counterparties()->wouldChange($document, [$source]), 'The manual choice of the target already is the merged counterparty.');
        $this->assertFalse($this->counterparties()->wouldChange($document, [$source, $target]));
        $this->assertFalse($this->choose($document, [$source])->changed, 'choose() takes the merged one for its target as well.');
        $this->assertSame([$target], $this->counterparties()->manualChoice($document->id));
    }
}
