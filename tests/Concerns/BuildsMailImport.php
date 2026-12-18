<?php

namespace Tests\Concerns;

use App\MailImport\MailboxClient;
use App\Webhooks\AddressGuard;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeMailboxClient;

/**
 * Shared set-up of the tests of milestone 30 (T4): no HTTP request leaves the test (Http::preventStrayRequests), the
 * address guard resolves names only from $mailDns (never the real DNS), and fakeMailbox() binds a scripted mail server.
 */
trait BuildsMailImport
{
    /**
     * host name => the addresses the guard resolves it to; any other name resolves to nothing.
     *
     * @var array<string, list<string>>
     */
    protected array $mailDns = [];

    /**
     * Runs before every test of a class with this trait.
     */
    protected function setUpBuildsMailImport(): void
    {
        Http::preventStrayRequests();
        $this->app->instance(AddressGuard::class, new AddressGuard(fn (string $host): array => $this->mailDns[$host] ?? []));
    }

    /**
     * Binds a scripted fake mail server for this test and returns it.
     */
    protected function fakeMailbox(): FakeMailboxClient
    {
        $fake = FakeMailboxClient::scripted();
        $this->app->instance(MailboxClient::class, $fake);

        return $fake;
    }
}
