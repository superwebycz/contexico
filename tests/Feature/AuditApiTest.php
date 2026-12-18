<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class AuditApiTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $admin;

    private User $author;

    private User $stranger;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->author = User::factory()->create(['name' => 'Autorka']);
        $this->stranger = User::factory()->create(['name' => 'Cizí']);
        $this->document = $this->makeDocument($this->author);
        $this->document->forceFill(['name' => 'Faktura FV-1'])->save();
        AuditEvent::query()->delete();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function event(string $event, ?User $actor, string $subjectType, int $subjectId, array $context = [], string $at = '2026-10-01 10:00:00', ?string $ip = '10.0.0.1'): int
    {
        return DB::table('audit_events')->insertGetId([
            'actor_id' => $actor?->id, 'event' => $event, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'context' => json_encode($context), 'ip_address' => $ip, 'created_at' => $at,
        ]);
    }

    public function test_overview_and_detail_are_admin_only_and_read_only(): void
    {
        $id = $this->event('document.created', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id);

        Sanctum::actingAs($this->author);
        $this->getJson('/api/audit')->assertForbidden();
        $this->getJson("/api/audit/$id")->assertForbidden();

        Sanctum::actingAs($this->admin);
        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
            $this->{$method}("/api/audit/$id")->assertStatus(405);
            $this->{$method}('/api/audit')->assertStatus(405);
        }
        $this->getJson('/api/audit/999999')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/audit')->assertUnauthorized();
        $this->assertSame(1, AuditEvent::query()->count());
    }

    public function test_list_shows_sentences_and_only_the_detail_has_context_and_ip(): void
    {
        $id = $this->event('approval.step_approved', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, ['level_order' => 2, 'comment' => '<script>alert(1)</script>']);
        Sanctum::actingAs($this->admin);

        $row = $this->getJson('/api/audit')->assertOk()->json('data.0');
        $this->assertSame(['id', 'event', 'sentence', 'actor', 'client', 'document', 'batch', 'created_at'], array_keys($row));
        $this->assertNull($row['batch'], 'An event outside a bulk change has no batch (milestone 31, T15).');
        $this->assertSame('Autorka – schválení 2. úrovně dokladu „Faktura FV-1“', $row['sentence']);
        $this->assertSame(['id' => $this->document->id, 'name' => 'Faktura FV-1'], $row['document']);

        $detail = $this->getJson("/api/audit/$id")->assertOk()->assertHeader('Content-Type', 'application/json')->json('data');
        $this->assertSame('10.0.0.1', $detail['ip_address']);
        $this->assertSame([['key' => 'level_order', 'value' => '2'], ['key' => 'comment', 'value' => '<script>alert(1)</script>']], $detail['context'], 'Pairs of plain text; the client escapes them.');
        $this->assertSame(['document', $this->document->id], [$detail['subject_type'], $detail['subject_id']]);
    }

    public function test_unknown_types_read_as_their_code_and_missing_records_as_deleted(): void
    {
        $this->event('module.something', null, 'module', 1);
        $this->event('user.deactivated', $this->admin, AuditLog::SUBJECT_USER, 999999, [], '2026-10-01 09:00:00');
        Sanctum::actingAs($this->admin);

        $rows = $this->getJson('/api/audit')->json('data');

        $this->assertSame('module.something', $rows[0]['sentence']);
        $this->assertNull($rows[0]['actor']);
        $this->assertSame('Správce – deaktivace uživatele '.__('dms.audit.deleted_record'), $rows[1]['sentence']);
    }

    public function test_filters_narrow_the_list(): void
    {
        $this->event('document.created', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-09-01 08:00:00');
        $this->event('inbox.item_imported', null, AuditLog::SUBJECT_INBOX_ITEM, 5, [], '2026-09-15 08:00:00');
        $this->event('inbox.item_assigned', $this->admin, AuditLog::SUBJECT_INBOX_ITEM, 5, [], '2026-10-02 08:00:00');
        $this->event('user.created', $this->admin, AuditLog::SUBJECT_USER, $this->author->id, [], '2026-10-03 08:00:00');
        Sanctum::actingAs($this->admin);
        $events = fn (string $query) => array_column($this->getJson('/api/audit?'.$query)->assertOk()->json('data'), 'event');

        $this->assertSame(['inbox.item_assigned', 'inbox.item_imported'], $events('event=inbox.'));
        $this->assertSame(['user.created'], $events('event=user.created'));
        $this->assertSame([], $events('event=user.'.'x'));
        $this->assertSame(['user.created', 'inbox.item_assigned'], $events('actor_id='.$this->admin->id));
        $this->assertSame(['document.created'], $events('document_id='.$this->document->id));
        $this->assertSame(['inbox.item_imported'], $events('from=2026-09-02&to=2026-10-01'));
        $this->assertSame(['user.created', 'inbox.item_assigned'], $events('from=2026-10-02'));
    }

    public function test_invalid_input_is_refused(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (['from=2025-01-01&to=2026-01-03' => 'to', 'from=2026-02-01&to=2026-01-01' => 'to', 'from=1.1.2026' => 'from', 'limit=101' => 'limit', 'limit=0' => 'limit', 'event=DROP TABLE' => 'event', 'actor_id=abc' => 'actor_id', 'cursor=nesmysl' => 'cursor', 'cursor='.base64_encode('["2026-01-01 00:00:00","1"]') => 'cursor'] as $query => $field) {
            $this->getJson('/api/audit?'.$query)->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->getJson('/api/audit?from=2025-01-01&to=2026-01-02')->assertOk();
    }

    public function test_cursor_pages_without_duplicates_or_gaps_while_events_are_added(): void
    {
        foreach (range(1, 7) as $i) {
            $this->event('document.updated', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-01 10:00:0'.($i % 3));
        }
        Sanctum::actingAs($this->admin);
        $expected = AuditEvent::query()->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all();

        $seen = [];
        $cursor = null;
        do {
            $page = $this->getJson('/api/audit?limit=2'.($cursor ? '&cursor='.$cursor : ''))->assertOk();
            $seen = [...$seen, ...array_column($page->json('data'), 'id')];
            $cursor = $page->json('next_cursor');
            $this->event('document.updated', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-11 12:00:00');
        } while ($cursor !== null);

        $this->assertSame($expected, $seen);
    }

    public function test_document_history_is_for_whoever_sees_the_document_without_ip_or_context(): void
    {
        $this->event('document.created', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, ['secret' => 'x'], '2026-10-01 08:00:00');
        $this->event('document.submitted', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-01 09:00:00');
        $this->event('document.approved', $this->admin, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-01 10:00:00');
        $other = $this->makeDocument($this->stranger);
        $this->event('document.created', $this->stranger, AuditLog::SUBJECT_DOCUMENT, $other->id);
        $uri = "/api/documents/{$this->document->id}/history";

        Sanctum::actingAs($this->author);
        $first = $this->getJson($uri.'?limit=2')->assertOk();
        $this->assertSame(['document.approved', 'document.submitted'], array_column($first->json('data'), 'event'));
        $this->assertStringNotContainsString('10.0.0.1', (string) $first->getContent());
        $this->assertStringNotContainsString('secret', (string) $first->getContent());
        $this->assertSame(['Správce – doklad „Faktura FV-1“ je schválený', 'Autorka – odeslání dokladu „Faktura FV-1“ ke schválení'], array_column($first->json('data'), 'sentence'));
        $second = $this->getJson($uri.'?limit=2&cursor='.$first->json('next_cursor'))->assertOk();
        $this->assertSame(['document.created'], array_column($second->json('data'), 'event'));
        $this->assertNull($second->json('next_cursor'));
        $this->getJson($uri.'?cursor=x')->assertStatus(422);

        Sanctum::actingAs($this->stranger);
        $this->getJson($uri)->assertNotFound();
        $this->postJson($uri)->assertStatus(405);
    }

    public function test_activity_shows_own_actions_and_visible_documents_but_not_admin_categories(): void
    {
        $this->event('document.created', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-01 08:00:00');
        $this->event('document.approved', $this->admin, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-01 09:00:00');
        $foreign = $this->makeDocument($this->stranger);
        $this->event('document.created', $this->stranger, AuditLog::SUBJECT_DOCUMENT, $foreign->id, [], '2026-10-01 10:00:00');
        $this->event('user.password_changed', $this->author, AuditLog::SUBJECT_USER, $this->author->id, [], '2026-10-01 11:00:00');
        $this->event('settings.updated', $this->admin, AuditLog::SUBJECT_SETTINGS, 0, ['key' => 'four_eyes', 'previous' => true, 'value' => false], '2026-10-01 12:00:00');
        $this->event('inbox.item_converted', $this->author, AuditLog::SUBJECT_INBOX_ITEM, 7, ['document_id' => $foreign->id], '2026-10-01 13:00:00');

        Sanctum::actingAs($this->author);
        $rows = $this->getJson('/api/activity')->assertOk()->json('data');
        $this->assertSame(['inbox.item_converted', 'document.approved', 'document.created'], array_column($rows, 'event'));
        $this->assertNull($rows[0]['document'], 'No link to a document the user cannot see.');
        $this->assertSame($this->document->id, $rows[1]['document']['id']);
        $this->assertStringNotContainsString('10.0.0.1', (string) json_encode($rows));

        Sanctum::actingAs($this->admin);
        $events = array_column($this->getJson('/api/activity')->json('data'), 'event');
        $this->assertSame(['inbox.item_converted', 'settings.updated', 'user.password_changed', 'document.created', 'document.approved', 'document.created'], $events);
        $this->assertSame('Správce – změna nastavení four_eyes z „ano“ na „ne“', $this->getJson('/api/activity')->json('data.1.sentence'));

        foreach (range(1, 12) as $i) {
            $this->event('document.updated', $this->author, AuditLog::SUBJECT_DOCUMENT, $this->document->id, [], '2026-10-02 08:00:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }
        $this->assertCount(10, $this->getJson('/api/activity')->json('data'));
        Sanctum::actingAs($this->author);
        $this->assertCount(10, $this->getJson('/api/activity')->json('data'));
    }

    public function test_every_event_type_has_a_sentence_in_both_languages(): void
    {
        foreach (AuditEventType::cases() as $type) {
            foreach (['cs', 'en'] as $locale) {
                $this->assertTrue(Lang::has('dms.audit.events.'.$type->value, $locale, false), "$type->value lacks a $locale sentence.");
                $this->assertIsString(__('dms.audit.events.'.$type->value, [], $locale));
            }
        }
    }

    public function test_main_queries_use_an_index(): void
    {
        Sanctum::actingAs($this->admin);
        $explain = fn (string $sql, array $bindings) => collect(DB::select('EXPLAIN '.$sql, $bindings))->pluck('key')->filter()->all();
        DB::enableQueryLog();

        foreach (['', '?actor_id=1', '?event=inbox.', '?event=user.created', '?document_id=1', '?from=2026-01-01&to=2026-02-01'] as $query) {
            DB::flushQueryLog();
            $this->getJson('/api/audit'.$query)->assertOk();
            $select = collect(DB::getQueryLog())->first(fn (array $q) => str_contains($q['query'], 'from `audit_events`'));
            $this->assertNotNull($select);
            $this->assertNotEmpty($explain($select['query'], $select['bindings']), "/api/audit$query must use an index.");
            $this->assertStringNotContainsStringIgnoringCase('offset', $select['query']);
            $this->assertStringNotContainsStringIgnoringCase('count(', implode(' ', array_column(DB::getQueryLog(), 'query')), 'No COUNT over the audit table.');
        }

        DB::flushQueryLog();
        Sanctum::actingAs($this->author);
        $this->getJson("/api/documents/{$this->document->id}/history")->assertOk();
        $history = collect(DB::getQueryLog())->first(fn (array $q) => str_contains($q['query'], 'from `audit_events`'));
        $this->assertNotNull($history);
        $this->assertContains('audit_events_subject_created_index', $explain($history['query'], $history['bindings']));
    }

    public function test_settings_change_records_the_previous_and_new_value(): void
    {
        Carbon::setTestNow('2026-10-11 10:00:00');
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/settings', ['four_eyes' => false])->assertOk();

        $this->assertSame(['key' => 'four_eyes', 'previous' => true, 'value' => false], AuditEvent::query()->where('event', 'settings.updated')->sole()->context);
        Carbon::setTestNow();
    }

    public function test_pages_audit_for_admins_history_and_activity_for_everyone(): void
    {
        $this->actingAs($this->author, 'web')->get('/audit')->assertForbidden();
        $this->actingAs($this->admin, 'web')->get('/audit')->assertOk()->assertSee("'/audit?'", false);
        $this->actingAs($this->admin, 'web')->get('/dashboard')->assertSee(__('dms.nav.audit'));
        $this->actingAs($this->author, 'web')->get('/documents/'.$this->document->id)->assertOk()->assertSee('/history', false);
    }
}
