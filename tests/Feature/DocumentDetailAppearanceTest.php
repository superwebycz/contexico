<?php

namespace Tests\Feature;

use App\Models\User;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 17, part G: the document detail (header with type icon and chips, sections with icons, approval timeline,
 * attachments with thumbnails, history timeline), incoming items with thumbnails and the origin of a suggestion,
 * confirmation panels with a severity icon and error messages with an icon. Behaviour and texts stay the same.
 */
class DocumentDetailAppearanceTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private function icon(string $name): string
    {
        return basename(Icons::SPRITE).'#'.$name.'"></use>';
    }

    private function squeezed(string $html): string
    {
        return (string) preg_replace('/\s+/', ' ', $html);
    }

    public function test_the_detail_has_a_header_with_type_icon_chips_and_unchanged_actions(): void
    {
        $owner = User::factory()->create();
        $document = $this->makeDocument($owner);

        $response = $this->actingAs($owner)->get("/documents/{$document->id}")->assertOk();

        $response->assertSee('<div class="toolbar doc-header">', false)
            ->assertSee('<span class="type-avatar large" :data-accent="doc.document_type.color" aria-hidden="true">', false)
            ->assertSee('<dl class="details doc-chips">', false)
            ->assertSee('<dt class="visually-hidden">Typ dokumentu</dt>', false)
            ->assertSee('<dt class="visually-hidden">Oddělení</dt>', false)
            ->assertSee('<dt class="visually-hidden">Stav</dt>', false)
            ->assertSee('<dt class="visually-hidden">Autor</dt>', false)
            ->assertSee('<span class="chip author-chip">', false)
            ->assertSee('<a class="btn" x-show="doc && canEdit" :href="editUrl" x-cloak>', false)
            ->assertSee($this->icon('edit').'</svg>Upravit</a>', false)
            ->assertSee('<a class="btn secondary" id="document-back" href="'.route('documents.index').'"', false)
            ->assertSee($this->icon('arrow_back').'</svg>Zpět na seznam</a>', false);
        $this->assertSame(1, substr_count((string) strstr((string) $response->getContent(), 'id="related-panel"', true), 'class="chip status-chip"'), 'The status is shown once, in the header row of chips (the related documents show their own).');
        $this->assertSame(1, substr_count((string) $response->getContent(), 'class="chip author-chip"'), 'The author moved to the header too; the details list keeps the dates.');
        $response->assertDontSee('id="document-audit-open"', false);
        $this->actingAs(User::factory()->admin()->create())->get("/documents/{$document->id}")->assertOk()->assertSee('id="document-audit-open"', false);
    }

    public function test_sections_have_an_icon_and_the_approval_attachments_and_history_are_timelines(): void
    {
        $owner = User::factory()->create();
        $document = $this->makeDocument($owner);

        $response = $this->actingAs($owner)->get("/documents/{$document->id}")->assertOk();

        $html = $this->squeezed((string) $response->getContent());
        foreach (['info' => 'Základní údaje', 'short_text' => 'Shrnutí', 'list' => 'Metadata', 'corporate_fare' => 'Obchodní partner', 'link' => 'Související doklady', 'assignment_turned_in' => 'Schvalování', 'attach_file' => 'Přílohy', 'history' => 'Historie'] as $icon => $title) {
            $this->assertMatchesRegularExpression('~<h3 class="section-title"><svg class="icon" aria-hidden="true" focusable="false"><use href="[^"]*'.preg_quote($this->icon($icon), '~').'</svg>'.preg_quote($title, '~').'</h3>~u', $html);
        }
        $response->assertSee('<ol class="approval-steps" role="list" :style="\'--steps: \' + round.steps.length">', false)
            ->assertSee('<li class="approval-step" role="listitem" :data-status="step.status" :style="\'--step: \' + (si + 1)">', false)
            ->assertSee('<span class="step-track" aria-hidden="true"><span class="step-marker">', false)
            ->assertSee('$dms.icon($dms.stepIcon(step.status))', false)
            ->assertSee('<div class="step-act" x-show="step.can_decide || (approval.permissions.add_approver && step.status === \'active\')" x-cloak>', false)
            ->assertSee('<table class="files-table"', false)
            ->assertSee('$dms.thumbnailUrl(doc.id, file.id)', false)
            ->assertSee('loading="lazy" width="32" height="45"', false)
            ->assertSee('$dms.icon($dms.fileIcon(file.mime_type))', false)
            ->assertSee('<td class="text-status" :data-text-status="file.text_status || \'none\'">', false)
            ->assertSee('$dms.icon(textIcon(file))', false)
            ->assertSee('<ul class="history timeline">', false)
            ->assertSee('$dms.icon($dms.eventIcon(row.event))', false)
            ->assertSee('$dms.initials($dms.actorName(row))', false);
    }

    public function test_every_icon_named_in_template_scripts_exists_in_the_sprite(): void
    {
        $code = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code .= (string) file_get_contents((string) $file);
        }
        preg_match_all('/dms\.icon\(([^()]*(?:\([^()]*\)[^()]*)*)\)/', $code, $calls);
        preg_match_all("/'([a-z_]+)'/", implode(' ', $calls[1]), $literals);
        $base = (string) file_get_contents(resource_path('views/layouts/base.blade.php'));
        $maps = substr($base, (int) strpos($base, 'fileIcon(mime)'), (int) strpos($base, 'systemName:') - (int) strpos($base, 'fileIcon(mime)'));
        preg_match_all("/(?::\s*|return\s+|\|\|\s*)'([a-z_]+)'/", $maps, $mapped);
        $detail = (string) file_get_contents(resource_path('views/documents/show.blade.php'));
        preg_match("/textIcon\(file\) \{(.*?)\n            \}/s", $detail, $textIcon);
        preg_match_all("/(?::\s*|\|\|\s*)'([a-z_]+)'/", $textIcon[1] ?? '', $texts);

        $named = array_values(array_unique([...$literals[1], ...$mapped[1], ...$texts[1]]));
        foreach (['schedule', 'hourglass_empty', 'block', 'note_add', 'picture_as_pdf', 'extension', 'call_split', 'sync'] as $expected) {
            $this->assertContains($expected, $named, 'The scan finds the icon maps.');
        }
        $this->assertSame([], array_values(array_diff($named, Icons::all())), 'Every icon a script asks for is in the sprite.');
    }

    public function test_presentations_have_the_slideshow_icon_from_the_sprite(): void
    {
        $this->assertContains('slideshow', Icons::all());
        $sprite = (string) file_get_contents(public_path(Icons::SPRITE));
        $this->assertMatchesRegularExpression('/<symbol id="slideshow" viewBox="0 0 512 512"><path transform="matrix\(1 0 0 -1 0 512\)" d="M[0-9 .MLQZ]+"\/><\/symbol>/', $sprite, 'Converted from the woff2 font like bookmark_add (milestone 27).');
        $this->assertSame(1, substr_count($sprite, '<symbol id="slideshow"'));

        $base = (string) file_get_contents(resource_path('views/layouts/base.blade.php'));
        $fileIcon = substr($base, (int) strpos($base, 'fileIcon(mime)'), (int) strpos($base, 'thumbnailUrl(') - (int) strpos($base, 'fileIcon(mime)'));
        $this->assertStringContainsString("if (mime.includes('presentation')) return 'slideshow';", $fileIcon, 'PPTX and ODP (T8).');
        $this->assertStringContainsString("if (mime.includes('spreadsheet')) return 'grid_on';", $fileIcon, 'XLSX and ODS.');
        $this->assertStringEndsWith("return 'description';\n        },\n        ", $fileIcon, 'DOCX and ODT keep the document icon.');
    }

    public function test_confirmations_are_a_dialog_of_the_application_with_an_icon_by_severity(): void
    {
        $code = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code .= (string) file_get_contents((string) $file);
        }
        $this->assertDoesNotMatchRegularExpression('/(?<![.\w])confirm\((?!message, severity)/', $code, 'window.confirm() cannot show an icon (spec G).');
        preg_match_all('/dms\.confirm\((.*?), \'(\w+)\'\)/', $code, $calls);
        $this->assertCount(26, $calls[0], 'Every former window.confirm() asks through the dialog, the two of the Propojení settings and removing a related document (milestone 18), Není to ono at a hint of AI and deleting a remembered name (milestone 19)., and switching Protistrany off at a type (milestone 22, part A4), removing an identifier and merging a counterparty (part B2), deleting a personal filter of the Dokumenty list (milestone 26, part B3), starting the full archive check in System status (milestone 29, part C), queueing the missing thumbnails in System status and requeueing the stuck texts in Indexing (part D), deleting a mailbox on the Import page (milestone 30, part A), starting or undoing a bulk change and stopping it (milestone 31, part D)');
        $this->assertSame([], array_values(array_diff(array_unique($calls[2]), ['danger', 'warning'])), 'Each confirmation names its severity.');
        $this->assertContains('danger', $calls[2]);
        $this->assertContains('warning', $calls[2]);

        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('<dialog id="confirm-dialog" class="confirm-dialog" aria-labelledby="confirm-dialog-message" data-severity="danger">', $layout);
        $this->assertStringContainsString('<button type="submit" value="cancel" class="secondary" id="confirm-dialog-cancel">', $layout);
        $base = (string) file_get_contents(resource_path('views/layouts/base.blade.php'));
        $this->assertStringContainsString("{danger: 'error', warning: 'warning'}[severity] || 'help'", $base);
        $this->assertStringContainsString("dialog.querySelector('#confirm-dialog-cancel').focus();", $base, 'The safe choice has the focus.');

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('<dialog id="confirm-dialog"', false)->assertSee('Potvrdit');
    }

    public function test_incoming_items_show_a_thumbnail_and_the_origin_of_the_suggestion(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/inbox')->assertOk()
            ->assertSee('<span class="file-thumb" aria-hidden="true">', false)
            ->assertSee("dms.api + '/inbox/' + id + '/thumbnail'", false)
            ->assertSee('x-on:error="failed[item.id] = true"', false)
            ->assertSee('$dms.icon(item.suggestion && item.suggestion.module_name ? \'extension\' : \'call_split\')', false)
            ->assertSee(':title="origin(item)"', false);
    }

    public function test_confirmation_panels_carry_a_severity_icon_and_error_messages_an_icon(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['/users' => 'danger', '/modules' => 'warning'] as $page => $severity) {
            $html = $this->squeezed((string) $this->actingAs($admin)->get($page)->assertOk()->getContent());
            $this->assertMatchesRegularExpression('~<h3 class="dialog-title" data-severity="'.$severity.'"><svg class="icon" aria-hidden="true" focusable="false"><use href="[^"]*'.preg_quote($this->icon('warning'), '~').'~', $html, $page);
        }

        $css = (string) file_get_contents(public_path('css/app.css'));
        $this->assertStringContainsString('.error::before,.field-error::before{', $css);
        $this->assertMatchesRegularExpression('/\.error::before,\.field-error::before\{[^}]*background:currentColor;[^}]*mask:url\("\.\.\/icons\/error\.svg"\)/', $css, 'The icon takes the colour of the message (P-24); the shape is a local file.');
        preg_match('/<symbol id="error"[^>]*>(<path[^>]+>)<\/symbol>/', (string) file_get_contents(public_path(Icons::SPRITE)), $glyph);
        $this->assertNotSame('', $glyph[1] ?? '');
        $this->assertStringContainsString($glyph[1] ?? '', (string) file_get_contents(public_path('icons/error.svg')), 'The same Material glyph as in the sprite.');
        $this->assertMatchesRegularExpression('/input\[type=checkbox\]:focus-visible,input\[type=radio\]:focus-visible\{outline:2px solid var\(--color-focus\)/', $css, 'A focused check box shows a ring (input:focus removes the default outline).');
    }
}
