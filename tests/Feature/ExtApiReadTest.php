<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\ExtApi\ExtApiException;
use App\Models\ApiClient;
use App\Models\Department;
use App\Models\Document;
use App\Models\Module;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class ExtApiReadTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private const TOKEN = 'ctx_testovaci-token-modulu-0123456789abcdefghijklmn';

    private ApiClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $module = (new Module)->forceFill(['slug' => 'ctenar', 'name' => 'Čtenář', 'version' => '1.0.0', 'status' => ModuleStatus::Active, 'manifest' => ['scopes' => ['catalog:read', 'documents:read']], 'granted_scopes' => ['catalog:read', 'documents:read'], 'granted_events' => []]);
        $module->save();
        $this->client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Čtenář', 'token_prefix' => substr(self::TOKEN, 0, 12), 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => ['catalog:read', 'documents:read']]);
        $this->client->save();
    }

    private function ext(string $token = self::TOKEN): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_me_identifies_the_client_and_records_the_last_use_at_most_once_a_minute(): void
    {
        Carbon::setTestNow('2026-10-15 10:00:00');
        $this->ext()->getJson('/api/ext/v1/me')->assertOk()->assertExactJson(['data' => [
            'client_id' => $this->client->id, 'module' => ['id' => 'ctenar', 'name' => 'Čtenář', 'version' => '1.0.0'],
            'scopes' => ['catalog:read', 'documents:read'], 'events' => [], 'api_version' => 'v1',
        ]]);
        $this->assertSame('2026-10-15 10:00:00', $this->client->refresh()->last_used_at?->format('Y-m-d H:i:s'));

        Carbon::setTestNow('2026-10-15 10:00:30');
        $this->ext()->getJson('/api/ext/v1/me')->assertOk();
        $this->assertEquals(Carbon::parse('2026-10-15 10:00:00'), $this->client->refresh()->last_used_at, 'Not written again within a minute.');
        Carbon::setTestNow();
    }

    public function test_tokens_are_never_interchangeable_between_the_internal_and_the_external_api(): void
    {
        $user = User::factory()->create();
        $userToken = $user->createToken('web')->plainTextToken;

        $this->ext($userToken)->getJson('/api/ext/v1/me')->assertUnauthorized()->assertExactJson(['error' => ['code' => 'unauthenticated', 'message' => 'A valid client token is required.']]);
        $this->ext()->getJson('/api/documents')->assertUnauthorized();
        $this->ext()->getJson('/api/me')->assertUnauthorized();
        Sanctum::actingAs($user);
        $this->withHeader('Authorization', '')->getJson('/api/ext/v1/me')->assertUnauthorized();
        $this->ext('ctx_neexistujici')->getJson('/api/ext/v1/me')->assertUnauthorized();
    }

    public function test_a_revoked_client_or_an_inactive_module_is_refused(): void
    {
        $this->client->forceFill(['revoked_at' => Carbon::now()])->save();
        $this->ext()->getJson('/api/ext/v1/me')->assertUnauthorized();

        $this->client->forceFill(['revoked_at' => null])->save();
        $this->client->module?->forceFill(['status' => ModuleStatus::Inactive])->save();
        $this->ext()->getJson('/api/ext/v1/me')->assertUnauthorized();

        $this->client->module?->forceFill(['status' => ModuleStatus::Missing])->save();
        $this->ext()->getJson('/api/ext/v1/me')->assertOk();
    }

    public function test_a_missing_scope_is_403_and_errors_have_one_shape(): void
    {
        Exceptions::fake();
        $this->client->forceFill(['scopes' => ['catalog:read']])->save();

        $this->ext()->getJson('/api/ext/v1/documents')->assertForbidden()->assertExactJson(['error' => ['code' => 'scope_missing', 'message' => 'The client lacks the scope documents:read.']]);
        $this->ext()->getJson('/api/ext/v1/neexistuje')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->ext()->postJson('/api/ext/v1/me')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
        $this->client->forceFill(['scopes' => ['catalog:read', 'documents:read']])->save();
        $this->ext()->getJson('/api/ext/v1/documents?limit=500')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['code', 'message', 'fields' => ['limit']]]);
        $this->ext()->getJson('/api/ext/v1/documents?cursor=nesmysl')->assertStatus(422)->assertJsonPath('error.code', 'invalid_cursor');
        $this->ext()->getJson('/api/ext/v1/documents/999999')->assertNotFound()->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'Not found.']]);
        Exceptions::assertNotReported(ExtApiException::class);
    }

    public function test_requests_are_limited_per_client(): void
    {
        config(['contexico.ext_api.per_minute' => 2]);

        $this->ext()->getJson('/api/ext/v1/me')->assertOk();
        $this->ext()->getJson('/api/ext/v1/me')->assertOk();
        $this->ext()->getJson('/api/ext/v1/me')->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    }

    public function test_catalog_lists_active_types_with_current_fields_and_active_departments(): void
    {
        $type = $this->makeType();
        $this->makeType(active: false);
        Department::factory()->create(['name' => 'Aktivní']);
        Department::factory()->create(['name' => 'Zrušené', 'active' => false]);

        $types = $this->ext()->getJson('/api/ext/v1/catalog/document-types')->assertOk()->json('data');
        $this->assertSame([$type->id], array_column($types, 'id'));
        $this->assertSame(['key', 'name', 'data_type', 'required', 'options'], array_keys($types[0]['fields'][0]));
        $this->assertSame(['Aktivní'], array_column($this->ext()->getJson('/api/ext/v1/catalog/departments')->json('data'), 'name'));
    }

    public function test_documents_of_the_whole_system_are_listed_with_filters_and_a_cursor(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $first = $this->makeDocument($one);
        $second = $this->makeDocument($two);
        $third = $this->makeDocument($one);
        $third->forceFill(['status' => 'approved'])->saveQuietly();

        $page = $this->ext()->getJson('/api/ext/v1/documents?limit=2')->assertOk();
        $this->assertSame([$third->id, $second->id], array_column($page->json('data'), 'id'), 'Not limited to one user: a client is not a user.');
        $this->assertSame([$first->id], array_column($this->ext()->getJson('/api/ext/v1/documents?limit=2&cursor='.$page->json('next_cursor'))->json('data'), 'id'));
        $this->assertSame([$third->id], array_column($this->ext()->getJson('/api/ext/v1/documents?status=approved')->json('data'), 'id'));
        $this->assertSame(['id', 'name', 'status', 'document_type', 'type_version', 'department', 'author', 'created_via_client', 'created_at', 'updated_at'], array_keys($page->json('data.0')));
        $this->assertNull($this->ext()->getJson('/api/ext/v1/documents')->json('next_cursor'));
    }

    public function test_document_detail_has_metadata_and_files_without_paths_or_e_mails(): void
    {
        $author = User::factory()->create(['email' => 'tajny@example.test']);
        $document = $this->makeDocument($author);

        $response = $this->ext()->getJson("/api/ext/v1/documents/{$document->id}")->assertOk();

        $this->assertSame(['invoice_number' => 'FV-1'], $response->json('data.metadata'));
        $this->assertSame([], $response->json('data.files'));
        $this->assertStringNotContainsString('tajny@example.test', (string) $response->getContent());
        $this->assertStringNotContainsString('storage_key', (string) $response->getContent());
        $this->assertInstanceOf(Document::class, $document);
    }
}
