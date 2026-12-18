<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_approvals_page_requires_login(): void
    {
        $this->get('/approvals')->assertRedirect('/login');
    }

    public function test_approvals_page_is_a_shell_for_any_user_and_marks_the_navigation(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/approvals')->assertOk();

        $response->assertSee('Ke schválení')->assertSee('Nic nečeká na vaše schválení.', false)->assertSee('pendingApprovalsPage', false)
            ->assertSee('href="'.route('approvals.index').'" id="nav-approvals" class="active"', false)
            ->assertSee('<small class="count" x-show="approvalsCount > 0"', false);
    }

    public function test_approvals_page_follows_the_locale(): void
    {
        app()->setLocale('en');

        $this->actingAs(User::factory()->create())->get('/approvals')->assertOk()->assertSee('Nothing is waiting for your approval.')->assertDontSee('Nic nečeká');
    }

    public function test_dashboard_has_a_real_approvals_card_and_no_demo_card(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        $response->assertSee('data-card="approvals-pending"', false)->assertSee('/approvals/pending?per_page=1', false)->assertDontSee('>17<', false);
    }

    public function test_document_detail_contains_the_approval_panel_in_both_locales(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/documents/1')->assertOk()->assertSee('Odeslat ke schválení')->assertSee('Historie předchozích kol')->assertSee('Zamítnout');
        app()->setLocale('en');
        $this->get('/documents/1')->assertOk()->assertSee('Submit for approval')->assertSee('History of previous rounds')->assertDontSee('Odeslat ke schválení');
    }

    public function test_department_page_contains_the_workflow_editor_for_admins(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/departments')->assertOk()
            ->assertSee('Změna workflow se týká jen dokladů odeslaných po uložení.')->assertSee('Přidat úroveň')->assertSee('id="workflow-panel"', false);
    }

    public function test_department_page_stays_forbidden_for_plain_users(): void
    {
        $this->actingAs(User::factory()->create())->get('/departments')->assertForbidden();
    }

    public function test_no_page_shows_untranslated_keys(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['cs', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (['/approvals', '/documents/1', '/departments', '/dashboard'] as $uri) {
                $html = (string) preg_replace('/<script\b.*?<\/script>/s', '', (string) $this->actingAs($admin)->get($uri)->getContent());
                $this->assertDoesNotMatchRegularExpression('/\bdms\.[a-z_]+\.[a-z_.]+\b/', strip_tags($html), "$uri ($locale)");
            }
        }
    }

    public function test_status_labels_exist_in_both_locales(): void
    {
        foreach (['cs', 'en'] as $locale) {
            foreach (['draft', 'in_approval', 'approved', 'rejected'] as $status) {
                $this->assertNotSame("dms.documents.statuses.$status", __("dms.documents.statuses.$status", [], $locale));
            }
            foreach (['waiting', 'active', 'approved', 'rejected', 'cancelled'] as $status) {
                $this->assertNotSame("dms.approval.step_statuses.$status", __("dms.approval.step_statuses.$status", [], $locale));
            }
        }
    }

    public function test_document_detail_has_a_preview_panel_with_a_toolbar_in_both_locales(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/documents/1')->assertOk()->assertSee('id="preview-panel"', false)->assertSee('preview-toolbar', false)->assertSee('preview-actions', false)->assertSee('Doklad nemá žádné přílohy, není co zobrazit.');
        app()->setLocale('en');
        $this->get('/documents/1')->assertOk()->assertSee('The document has no attachments to show.')->assertDontSee('není co zobrazit');
    }
}
