<?php

namespace Tests\Feature;

use App\Documents\TypeAppearance;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Milestone 17, part D: a document type has a colour (one of eight accent tokens) and an icon from a fixed list.
 * Presentation only: changing them never creates a new version of the type; the external API is unchanged.
 */
class DocumentTypeAppearanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fields(): array
    {
        return [['name' => 'Částka', 'key' => 'amount', 'data_type' => 'amount', 'required' => true]];
    }

    public function test_a_new_type_gets_the_next_colour_and_an_icon_matching_its_name_unless_chosen(): void
    {
        $this->postJson('/api/document-types', ['name' => 'Faktura přijatá', 'code' => 'faktura'])->assertCreated()->assertJsonPath('data.color', 1)->assertJsonPath('data.icon', 'receipt');
        $this->postJson('/api/document-types', ['name' => 'Rental contract', 'code' => 'contract'])->assertCreated()->assertJsonPath('data.color', 2)->assertJsonPath('data.icon', 'assignment');
        $this->postJson('/api/document-types', ['name' => 'Ostatní', 'code' => 'ostatni'])->assertCreated()->assertJsonPath('data.color', 3)->assertJsonPath('data.icon', 'description');
        $this->postJson('/api/document-types', ['name' => 'Pošta', 'code' => 'posta', 'color' => 7, 'icon' => 'mail'])->assertCreated()->assertJsonPath('data.color', 7)->assertJsonPath('data.icon', 'mail');

        foreach (['Objednávka' => 'shopping_cart', 'Dodací list' => 'local_shipping', 'Výpis z banky' => 'account_balance', 'Mzdy' => 'attach_money', 'Soudní spis' => 'gavel'] as $name => $icon) {
            $this->assertSame($icon, TypeAppearance::defaultIcon($name), $name);
        }
        $this->assertContains(TypeAppearance::defaultIcon('cokoli'), Icons::DOCUMENT_TYPE);
    }

    public function test_changing_colour_or_icon_keeps_the_type_version_and_is_audited_with_values(): void
    {
        $id = $this->postJson('/api/document-types', ['name' => 'Smlouva', 'code' => 'smlouva', 'fields' => $this->fields()])->assertCreated()->json('data.id');
        $this->assertIsInt($id);
        $version = DocumentType::query()->findOrFail($id)->version;

        $this->putJson("/api/document-types/$id", ['name' => 'Smlouva', 'color' => 5, 'icon' => 'gavel'])->assertOk()->assertJsonPath('data.color', 5)->assertJsonPath('data.icon', 'gavel')->assertJsonPath('data.version', $version);
        $this->putJson("/api/document-types/$id", ['name' => 'Smlouva', 'color' => 6, 'fields' => $this->fields()])->assertOk()->assertJsonPath('data.version', $version);

        $type = DocumentType::query()->findOrFail($id);
        $this->assertSame([$version, 6, 'gavel'], [$type->version, $type->color, $type->icon]);
        $events = AuditEvent::query()->where('event', AuditEventType::DocumentTypeUpdated->value)->orderBy('id')->get();
        $this->assertSame([
            ['color' => ['from' => 1, 'to' => 5], 'icon' => ['from' => 'assignment', 'to' => 'gavel']],
            ['color' => ['from' => 5, 'to' => 6]],
        ], $events->map(fn (AuditEvent $event) => $event->context['changes'])->all());

        $this->putJson("/api/document-types/$id", ['name' => 'Smlouva', 'fields' => [...$this->fields(), ['name' => 'Strana', 'key' => 'party', 'data_type' => 'text']]])->assertOk()->assertJsonPath('data.version', $version + 1);
        $this->assertSame(6, DocumentType::query()->findOrFail($id)->color, 'A new version of the fields keeps the colour.');
    }

    public function test_colour_and_icon_are_validated_against_the_fixed_lists(): void
    {
        $id = DocumentType::factory()->create()->id;
        foreach ([0, 9, -1, '3a', 2.5, null, true, false, 'red', '#ff0000'] as $color) {
            $this->putJson("/api/document-types/$id", ['name' => 'X', 'color' => $color])->assertStatus(422)->assertJsonValidationErrors('color');
        }
        foreach (['', 'delete', 'unknown', 'Receipt', null, ['receipt'], 'settings'] as $icon) {
            $this->putJson("/api/document-types/$id", ['name' => 'X', 'icon' => $icon])->assertStatus(422)->assertJsonValidationErrors('icon');
        }
        $this->postJson('/api/document-types', ['name' => 'Y', 'code' => 'y', 'icon' => 'exit_to_app'])->assertStatus(422)->assertJsonValidationErrors('icon');
        $this->assertSame([1, 'description'], [DocumentType::query()->findOrFail($id)->color, DocumentType::query()->findOrFail($id)->icon]);
        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/document-types/$id", ['name' => 'X', 'color' => 2])->assertForbidden();
    }

    public function test_documents_carry_the_type_colour_and_icon_but_the_external_api_does_not(): void
    {
        $type = DocumentType::factory()->create(['color' => 4, 'icon' => 'mail']);
        $document = Document::factory()->create(['document_type_id' => $type->id, 'department_id' => Department::factory()->create()->id, 'created_by' => $this->admin->id]);

        $this->getJson("/api/documents/{$document->id}")->assertOk()->assertJsonPath('data.document_type.color', 4)->assertJsonPath('data.document_type.icon', 'mail');
        $this->getJson('/api/document-types/'.$type->id)->assertOk()->assertJsonPath('data.color', 4)->assertJsonPath('data.icon', 'mail');
        $presenter = (string) file_get_contents(app_path('ExtApi/DocumentPresenter.php'));
        $this->assertStringNotContainsString("'color'", $presenter, 'The external API /api/ext/v1 does not change (spec D).');
        $this->assertStringNotContainsString("'icon'", $presenter);
    }

    public function test_the_type_form_offers_the_palette_and_the_icons_with_a_preview(): void
    {
        $html = (string) $this->actingAs($this->admin)->get('/document-types/create')->assertOk()->getContent();
        foreach (TypeAppearance::COLORS as $color) {
            $this->assertStringContainsString('<label class="swatch" data-accent="'.$color.'"', $html);
        }
        foreach (Icons::DOCUMENT_TYPE as $icon) {
            $this->assertStringContainsString('<input type="radio" name="type-icon" value="'.$icon.'"', $html);
        }
        $this->assertStringContainsString('id="type-preview-chip"', $html);
        $this->assertStringContainsString('aria-label="tyrkysová"', $html, 'Every colour has a name for screen readers.');
    }
}
