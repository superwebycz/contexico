<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class ExtApiSearchTest extends TestCase
{
    use BuildsSearchData, CommitsFulltextData;

    private const TOKEN = 'ctx_hledaci-token-modulu-0123456789abcdefghijklmnopq';

    private ApiClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        Storage::fake('documents');
        $module = (new Module)->forceFill(['slug' => 'hledac', 'name' => 'Hledač', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        $this->client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Hledač', 'token_prefix' => 'ctx_hledaci', 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => ['search:read']]);
        $this->client->save();
    }

    private function ext(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    public function test_search_covers_the_whole_system_and_pages_by_cursor(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $first = $this->searchable($one, 'Smlouva borůvkovník první');
        $second = $this->searchable($two, 'Smlouva borůvkovník druhá');
        $this->indexedFile($this->searchable($two, 'Doklad bez shody'), 'Text přílohy s borůvkovník uprostřed.');

        $page = $this->ext()->getJson('/api/ext/v1/search?q=borůvkovník&limit=2')->assertOk();
        $this->assertCount(2, $page->json('data'));
        $this->assertSame(['id', 'name', 'status', 'document_type', 'department', 'matched_in', 'snippet'], array_keys($page->json('data.0')));
        $rest = $this->ext()->getJson('/api/ext/v1/search?q=borůvkovník&limit=2&cursor='.$page->json('next_cursor'))->assertOk();
        $this->assertCount(1, $rest->json('data'));
        $this->assertNull($rest->json('next_cursor'));
        $ids = [...array_column($page->json('data'), 'id'), ...array_column($rest->json('data'), 'id')];
        $this->assertContains($first->id, $ids);
        $this->assertContains($second->id, $ids, 'Not limited to one user.');
        $this->assertArrayNotHasKey('meta', $page->json(), 'No total count.');

        Sanctum::actingAs($one);
        $this->withHeader('Authorization', '')->getJson('/api/search?q=borůvkovník')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_search_validates_like_the_web_search_and_needs_its_scope(): void
    {
        $this->ext()->getJson('/api/ext/v1/search')->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['q']]]);
        $this->ext()->getJson('/api/ext/v1/search?q=a')->assertStatus(422);
        $this->ext()->getJson('/api/ext/v1/search?related_to=1')->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['q']]]);
        $this->ext()->getJson('/api/ext/v1/search?q=PO-15')->assertStatus(422);
        $this->ext()->getJson('/api/ext/v1/search?q=smlouva&page=2&per_page=5')->assertOk();
        $this->ext()->getJson('/api/ext/v1/search?q=smlouva&cursor=x')->assertStatus(422)->assertJsonPath('error.code', 'invalid_cursor');

        $this->client->forceFill(['scopes' => ['documents:read']])->save();
        $this->ext()->getJson('/api/ext/v1/search?q=smlouva')->assertForbidden()->assertJsonPath('error.code', 'scope_missing');
    }

    public function test_type_words_of_milestone_19_are_not_read_by_the_external_search(): void
    {
        $owner = User::factory()->create();
        $type = DocumentType::factory()->create(['name' => 'Smlouva']);
        $contract = $this->searchable($owner, 'Smlouva borůvkovník', null, $type);
        $other = $this->searchable($owner, 'Faktura borůvkovník');

        foreach (['', '&type_words=1', '&type_words=1&literal=1', '&type_words=1&only_type='.$type->id] as $params) {
            $response = $this->ext()->getJson('/api/ext/v1/search?q=smlouva+borůvkovník'.$params)->assertOk();
            $this->assertEqualsCanonicalizing([$contract->id, $other->id], array_column($response->json('data'), 'id'), "$params: the type word is one more word");
            $this->assertSame(['data', 'next_cursor'], array_keys($response->json()));
        }
        $this->ext()->getJson('/api/ext/v1/search?q=Smlouva&type_words=1')->assertOk();
        DocumentType::factory()->create(['name' => 'PO']);
        $this->ext()->getJson('/api/ext/v1/search?q=PO&type_words=1')->assertStatus(422);
        Sanctum::actingAs($owner);
        $this->withHeader('Authorization', '')->getJson('/api/search?q=PO&type_words=1')->assertOk()->assertJsonPath('type_chips.0.words', ['PO']);
    }
}
