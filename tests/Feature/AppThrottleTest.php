<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AppThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.app_per_minute' => 25]);
    }

    private function exhaust(User $user): void
    {
        $this->actingAs($user);

        for ($i = 0; $i < 25; $i++) {
            $this->getJson('/api/documents')->assertOk();
        }
    }

    public function test_the_default_limit_serves_a_busy_user_interface(): void
    {
        $this->assertSame(300, (require config_path('contexico.php'))['app_per_minute'], 'A document page loads up to 8 lookups; 120/min ran out while clicking through documents (SC-26).');
    }

    public function test_document_api_allows_the_configured_requests_per_minute_per_user_then_returns_429(): void
    {
        $this->exhaust(User::factory()->create());

        $this->getJson('/api/documents')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_limit_is_shared_by_documents_files_lookups_and_writes(): void
    {
        $this->exhaust(User::factory()->create());

        $this->postJson('/api/documents', ['name' => 'X'])->assertTooManyRequests();
        $this->getJson('/api/documents/1')->assertTooManyRequests();
        $this->postJson('/api/documents/1/files')->assertTooManyRequests();
        $this->getJson('/api/users')->assertTooManyRequests();
        $this->getJson('/api/document-types')->assertTooManyRequests();
        $this->getJson('/api/departments')->assertTooManyRequests();
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_limit_is_per_user_and_does_not_block_session_endpoints(): void
    {
        $this->exhaust(User::factory()->create());

        $this->getJson('/api/me')->assertOk();
        $this->getJson('/api/currencies')->assertOk();
        $this->actingAs(User::factory()->create())->getJson('/api/documents')->assertOk();
    }

    public function test_app_and_admin_limits_are_independent(): void
    {
        $admin = User::factory()->admin()->create();
        $this->exhaust($admin);

        $this->postJson('/api/departments', ['name' => 'Finance'])->assertCreated();
    }

    public function test_uploads_have_their_own_stricter_limit_per_user(): void
    {
        Storage::fake('documents');
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        $this->actingAs($user);

        for ($i = 0; $i < 20; $i++) {
            $this->post("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent("f$i.txt", "Text přílohy.\n")], ['Accept' => 'application/json'])->assertCreated();
        }

        $this->post("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent('over.txt', "Text přílohy.\n")], ['Accept' => 'application/json'])->assertTooManyRequests();
        $this->getJson("/api/documents/{$document->id}")->assertOk();
        $this->assertDatabaseCount('document_files', 20);

        $other = User::factory()->create();
        $otherDocument = Document::factory()->ownedBy($other)->create();
        $this->actingAs($other)->post("/api/documents/{$otherDocument->id}/files", ['file' => UploadedFile::fake()->createWithContent('ok.txt', "Text přílohy.\n")], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_upload_limit_comes_from_configuration(): void
    {
        config(['contexico.documents.uploads_per_minute' => 2]);
        Storage::fake('documents');
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        $this->actingAs($user);

        foreach ([201, 201, 429] as $status) {
            $this->post("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent('f.txt', "Text přílohy.\n")], ['Accept' => 'application/json'])->assertStatus($status);
        }
    }

    public function test_guests_stay_401(): void
    {
        for ($i = 0; $i < 125; $i++) {
            $this->getJson('/api/documents')->assertUnauthorized();
        }
    }

    public function test_login_attempts_are_limited_per_email_by_the_configured_value_which_defaults_to_five(): void
    {
        $saved = [getenv('LOGIN_PER_MINUTE'), $_ENV['LOGIN_PER_MINUTE'] ?? null, $_SERVER['LOGIN_PER_MINUTE'] ?? null];
        putenv('LOGIN_PER_MINUTE');
        unset($_ENV['LOGIN_PER_MINUTE'], $_SERVER['LOGIN_PER_MINUTE']);
        try {
            $this->assertSame(5, (require config_path('contexico.php'))['login_per_minute'], 'Production keeps 5 attempts per minute.');
        } finally {
            if ($saved[0] !== false) {
                putenv('LOGIN_PER_MINUTE='.$saved[0]);
            }
            if ($saved[1] !== null) {
                $_ENV['LOGIN_PER_MINUTE'] = $saved[1];
            }
            if ($saved[2] !== null) {
                $_SERVER['LOGIN_PER_MINUTE'] = $saved[2];
            }
        }

        config(['contexico.login_per_minute' => 3]);
        $user = User::factory()->create(['email' => 'limit@example.test']);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'spatne-heslo-123'])->assertUnauthorized();
        }
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'spatne-heslo-123'])->assertTooManyRequests();
        $this->postJson('/api/login', ['email' => 'jiny@example.test', 'password' => 'spatne-heslo-123'])->assertUnauthorized();
    }
}
