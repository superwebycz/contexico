<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 10, part F: security headers, the Content-Security-Policy with a nonce, cookie attributes and the
 * rule that the interface loads nothing from other servers.
 */
class SecurityHeadersTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    public function test_web_pages_get_security_headers_and_a_csp_whose_nonce_matches_every_script(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create(), 'web')->get('/system')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')->assertHeader('Permissions-Policy', SecurityHeaders::PERMISSIONS);

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/(?:^|; )script-src 'self' 'nonce-([A-Za-z0-9+\\/=]+)'(?:;|$)/", $csp, $match), 'Scripts only from this origin or with the nonce.');
        $nonce = $match[1] ?? '';
        $this->assertStringNotContainsString('unsafe-eval', $csp, 'Alpine.js runs in its CSP build (milestone 34).');
        $this->assertStringContainsString("script-src 'self' 'nonce-abc'; style-src", SecurityHeaders::policy('abc'));
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline\'; img', str_replace("style-src 'self' 'unsafe-inline'", '', $csp), 'Only styles may be inline.');
        $this->assertStringNotContainsString('Strict-Transport-Security', (string) $response->headers);

        preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $scripts);
        $this->assertNotEmpty($scripts[0]);
        foreach ($scripts[0] as $tag) {
            $this->assertStringContainsString('nonce="'.$nonce.'"', $tag);
        }

        $this->assertNotSame($csp, (string) $this->get('/dashboard')->assertOk()->headers->get('Content-Security-Policy'), 'A new nonce for every response.');
    }

    public function test_api_responses_get_headers_without_a_csp_and_downloads_keep_their_protection(): void
    {
        Storage::fake('documents');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $api = $this->getJson('/api/me')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY');
        $this->assertFalse($api->headers->has('Content-Security-Policy'));

        $document = $this->makeDocument($user);
        $fileId = (int) $this->post("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent('a.txt', 'Contexico')], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $download = $this->get("/api/documents/{$document->id}/files/{$fileId}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_session_cookies_are_http_only_lax_and_secure_when_configured(): void
    {
        $cookie = fn () => collect($this->get('/login')->headers->getCookies())->first(fn ($c) => $c->getName() === config('session.cookie'));

        config(['session.driver' => 'array', 'session.secure' => false]);
        $plain = $cookie();
        $this->assertNotNull($plain);
        $this->assertTrue($plain->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $plain->getSameSite()));
        $this->assertFalse($plain->isSecure());

        config(['session.secure' => true]);
        $this->assertTrue($cookie()?->isSecure(), 'SESSION_SECURE_COOKIE=true behind HTTPS in production.');
    }

    public function test_templates_and_public_assets_reference_no_other_server(): void
    {
        $allowed = '#^https?://(localhost|127\.0\.0\.1)(:\d+)?(/|$)#';
        $found = [];

        $files = [...glob(resource_path('views/**/*.blade.php')) ?: [], ...glob(resource_path('views/*.blade.php')) ?: [], ...glob(public_path('css/*.css')) ?: [], ...glob(public_path('js/*.js')) ?: [], public_path('index.php')];
        foreach ($files as $file) {
            preg_match_all('#https?://[a-z0-9.-]+(?::\d+)?[^\s"\'<>)`$]*#i', (string) file_get_contents($file), $matches);
            foreach ($matches[0] as $url) {
                // Alpine prints this documentation link in a console warning; it is never requested.
                if (preg_match($allowed, $url) === 1 || (basename($file) === 'alpine-csp-3.17.6.min.js' && str_starts_with($url, 'https://alpinejs.dev/plugins/'))) {
                    continue;
                }
                $found[] = basename($file).': '.$url;
            }
        }

        $this->assertSame([], $found);
        $this->assertGreaterThan(20, count($files));
    }
}
