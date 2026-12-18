<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    /**
     * @param  list<string>  $proxies
     */
    private function createDocumentVia(array $proxies, string $remoteAddress): AuditEvent
    {
        config(['contexico.trusted_proxies' => $proxies]);
        (new AppServiceProvider($this->app))->boot();
        Sanctum::actingAs(User::factory()->create());

        $this->withServerVariables(['REMOTE_ADDR' => $remoteAddress])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->postJson('/api/documents', $this->documentPayload($this->makeType()))
            ->assertCreated();

        return AuditEvent::query()->latest('id')->firstOrFail();
    }

    public function test_no_proxy_is_trusted_by_default_so_forwarded_ip_cannot_be_spoofed(): void
    {
        $this->assertSame([], config('contexico.trusted_proxies'));

        $this->assertSame('198.51.100.20', $this->createDocumentVia([], '198.51.100.20')->ip_address);
    }

    public function test_configured_proxy_passes_the_client_ip_to_the_audit_log(): void
    {
        $this->assertSame('203.0.113.9', $this->createDocumentVia(['10.0.0.5'], '10.0.0.5')->ip_address);
    }

    public function test_request_from_an_untrusted_address_cannot_spoof_the_ip(): void
    {
        $this->assertSame('198.51.100.20', $this->createDocumentVia(['10.0.0.5'], '198.51.100.20')->ip_address);
    }
}
