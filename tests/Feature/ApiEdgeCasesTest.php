<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_api_request_without_accept_header_returns_json_401_not_redirect(): void
    {
        $response = $this->get('/api/me');

        $response->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
    }

    public function test_unknown_api_route_returns_json_404(): void
    {
        $this->get('/api/nonexistent')->assertNotFound()->assertHeader('Content-Type', 'application/json');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function wrongMethods(): array
    {
        return [
            'GET login' => ['GET', '/api/login'],
            'PUT login' => ['PUT', '/api/login'],
            'DELETE login' => ['DELETE', '/api/login'],
            'POST health' => ['POST', '/api/health'],
            'POST me' => ['POST', '/api/me'],
            'GET logout' => ['GET', '/api/logout'],
        ];
    }

    #[DataProvider('wrongMethods')]
    public function test_wrong_http_method_returns_json_405(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertStatus(405);
    }

    public function test_health_ignores_authentication_header(): void
    {
        $this->getJson('/api/health', ['Authorization' => 'Bearer garbage'])->assertOk();
    }

    public function test_malformed_json_body_on_login_is_rejected_with_validation_error(): void
    {
        $this->call('POST', '/api/login', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{not json')
            ->assertUnprocessable();
    }

    public function test_error_responses_do_not_leak_debug_information(): void
    {
        config(['app.debug' => false]);

        $content = (string) $this->getJson('/api/me')->getContent();

        $this->assertStringNotContainsString('vendor/', $content);
        $this->assertStringNotContainsString('trace', $content);
    }

    public function test_laravel_health_endpoint_is_available(): void
    {
        $this->get('/up')->assertOk();
    }
}
