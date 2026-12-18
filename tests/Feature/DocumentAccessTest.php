<?php

namespace Tests\Feature;

use App\Documents\DocumentAccess;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentAccessTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $owner;

    private User $stranger;

    private Document $document;

    private DocumentFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        Storage::fake('documents');
        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
        $this->document = $this->makeDocument($this->owner);
        Storage::disk('documents')->put('ab/secret', 'secret content');
        $this->file = $this->document->files()->create(['original_name' => 'secret.txt', 'storage_key' => 'ab/secret', 'sha256' => hash('sha256', 'secret content'), 'size' => 14, 'mime_type' => 'text/plain', 'uploaded_by' => $this->owner->id]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function documentEndpoints(): array
    {
        return [
            'show' => ['GET', '/api/documents/{doc}'],
            'update' => ['PUT', '/api/documents/{doc}'],
            'upload' => ['POST', '/api/documents/{doc}/files'],
            'download' => ['GET', '/api/documents/{doc}/files/{file}'],
            'remove file' => ['DELETE', '/api/documents/{doc}/files/{file}'],
        ];
    }

    private function uri(string $uri, ?int $doc = null, ?int $file = null): string
    {
        return str_replace(['{doc}', '{file}'], [(string) ($doc ?? $this->document->id), (string) ($file ?? $this->file->id)], $uri);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $method): array
    {
        return match ($method) {
            'PUT' => ['name' => 'Hacked', 'department_id' => $this->document->department_id, 'metadata' => ['invoice_number' => 'HACK']],
            'POST' => ['file' => self::upload('sample.pdf')],
            default => [],
        };
    }

    private function assertUntouched(): void
    {
        $this->assertSame($this->document->name, $this->document->fresh()?->name);
        $this->assertNull($this->file->fresh()?->removed_at);
        $this->assertSame(1, $this->document->files()->count());
        $this->assertDatabaseCount('audit_events', 0);
    }

    #[DataProvider('documentEndpoints')]
    public function test_guest_gets_401(string $method, string $uri): void
    {
        $this->json($method, $this->uri($uri), $this->body($method))->assertUnauthorized();
        $this->assertUntouched();
    }

    #[DataProvider('documentEndpoints')]
    public function test_invalid_token_and_token_in_query_string_get_401(string $method, string $uri): void
    {
        $token = $this->owner->createToken('t')->plainTextToken;

        $this->withToken('999|invalid')->json($method, $this->uri($uri), $this->body($method))->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->json($method, $this->uri($uri).'?token='.urlencode($token).'&access_token='.urlencode($token), $this->body($method))->assertUnauthorized();
        $this->assertUntouched();
    }

    #[DataProvider('documentEndpoints')]
    public function test_token_after_logout_is_rejected(string $method, string $uri): void
    {
        $token = $this->owner->createToken('t')->plainTextToken;
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->json($method, $this->uri($uri), $this->body($method))->assertUnauthorized();
        $this->assertUntouched();
    }

    #[DataProvider('documentEndpoints')]
    public function test_token_of_deleted_user_is_rejected(string $method, string $uri): void
    {
        $token = $this->stranger->createToken('t')->plainTextToken;
        $this->stranger->delete();

        $this->withToken($token)->json($method, $this->uri($uri), $this->body($method))->assertUnauthorized();
        $this->withToken($token)->getJson('/api/documents')->assertUnauthorized();
        $this->assertUntouched();
    }

    #[DataProvider('documentEndpoints')]
    public function test_other_user_cannot_learn_that_the_document_exists(string $method, string $uri): void
    {
        Sanctum::actingAs($this->stranger);

        $foreign = $this->json($method, $this->uri($uri), $this->body($method))->assertNotFound();
        $missing = $this->json($method, $this->uri($uri, 999999), $this->body($method))->assertNotFound();

        $this->assertSame(
            str_replace((string) $this->document->id, 'ID', (string) $foreign->json('message')),
            str_replace('999999', 'ID', (string) $missing->json('message')),
        );
        $this->assertStringNotContainsString('secret', (string) $foreign->getContent());
        $this->assertUntouched();
    }

    #[DataProvider('documentEndpoints')]
    public function test_bearer_token_of_other_user_gets_404(string $method, string $uri): void
    {
        $token = $this->stranger->createToken('t')->plainTextToken;

        $this->withToken($token)->json($method, $this->uri($uri), $this->body($method))->assertNotFound();
        $this->assertUntouched();
    }

    public function test_file_of_another_document_cannot_be_reached_through_own_document(): void
    {
        $own = $this->makeDocument($this->stranger);
        Sanctum::actingAs($this->stranger);

        $this->getJson("/api/documents/{$own->id}/files/{$this->file->id}")->assertNotFound();
        $this->deleteJson("/api/documents/{$own->id}/files/{$this->file->id}")->assertNotFound();
        $this->assertUntouched();
    }

    public function test_owner_has_access_to_own_document(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/documents/{$this->document->id}")->assertOk();
        $this->get("/api/documents/{$this->document->id}/files/{$this->file->id}")->assertOk();
        $this->putJson("/api/documents/{$this->document->id}", $this->body('PUT'))->assertOk();
    }

    public function test_admin_sees_and_edits_any_document(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson("/api/documents/{$this->document->id}")->assertOk();
        $this->get("/api/documents/{$this->document->id}/files/{$this->file->id}")->assertOk();
        $this->putJson("/api/documents/{$this->document->id}", $this->body('PUT'))->assertOk()->assertJsonPath('data.author.id', $this->owner->id);
        $this->assertSame('Hacked', $this->document->fresh()?->name);
    }

    public function test_list_returns_only_own_documents_for_user_and_everything_for_admin(): void
    {
        $mine = $this->makeDocument($this->stranger);

        Sanctum::actingAs($this->stranger);
        $this->assertSame([$mine->id], array_column($this->getJson('/api/documents')->json('data'), 'id'));
        $this->assertSame(1, $this->getJson('/api/documents')->json('meta.total'));

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->assertEqualsCanonicalizing([$mine->id, $this->document->id], array_column($this->getJson('/api/documents')->json('data'), 'id'));
    }

    public function test_user_cannot_bypass_the_restriction_with_filters(): void
    {
        Sanctum::actingAs($this->stranger);

        $this->getJson("/api/documents?created_by={$this->owner->id}")->assertUnprocessable()->assertJsonValidationErrors('created_by');
        $this->getJson("/api/documents?document_type_id={$this->document->document_type_id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/documents?department_id={$this->document->department_id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/documents?per_page=100&page=1&created_by[]=1')->assertUnprocessable();
        $this->getJson('/api/documents?per_page=1&created_after='.urlencode(now()->subWeek()->toIso8601String()))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_admin_can_filter_by_author(): void
    {
        $other = $this->makeDocument($this->stranger);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([$other->id], array_column($this->getJson("/api/documents?created_by={$this->stranger->id}")->json('data'), 'id'));
        $this->getJson('/api/documents?created_by=abc')->assertUnprocessable();
    }

    public function test_demoted_admin_loses_access_to_foreign_documents_immediately(): void
    {
        $admin = User::factory()->admin()->create();
        $token = $admin->createToken('t')->plainTextToken;
        $this->withToken($token)->getJson("/api/documents/{$this->document->id}")->assertOk();

        $admin->forceFill(['role_id' => Role::defaultRole()?->id])->save();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson("/api/documents/{$this->document->id}")->assertNotFound();
    }

    public function test_visibility_scope_without_a_user_returns_nothing(): void
    {
        $access = app(DocumentAccess::class);
        $this->assertSame(0, $access->visibleTo(Document::query(), null)->count());
        $this->assertSame(0, $access->listedFor(Document::query(), null)->count());
        $this->assertSame(1, $access->visibleTo(Document::query(), $this->owner)->count());
        $this->assertSame(0, $access->visibleTo(Document::query(), $this->stranger)->count());
    }

    public function test_document_ids_from_the_list_never_include_foreign_documents_across_pages(): void
    {
        foreach (range(1, 3) as $i) {
            $this->makeDocument($this->owner);
        }
        $this->makeDocument($this->stranger);
        Sanctum::actingAs($this->stranger);

        $this->assertSame(1, $this->getJson('/api/documents?per_page=1&page=1')->json('meta.total'));
        $this->assertSame([], $this->getJson('/api/documents?per_page=1&page=2')->json('data'));
    }
}
