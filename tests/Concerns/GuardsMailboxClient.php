<?php

namespace Tests\Concerns;

use App\MailImport\MailboxClient;
use Tests\Fakes\FakeMailboxClient;

/**
 * No test ever connects to a real mailbox (milestone 30, T4): every test starts with a fake mail server that fails on
 * any call. A test of the import binds its own scripted fake (Tests\Concerns\BuildsMailImport::fakeMailbox()); a test
 * that forgets it fails, also when the code under test catches the exception of the guard.
 */
trait GuardsMailboxClient
{
    /**
     * Binds the guard before the traits of the test class run and checks after the test that nobody called it.
     */
    protected function setUpGuardsMailboxClient(): void
    {
        $guard = FakeMailboxClient::unexpected();
        $this->app->instance(MailboxClient::class, $guard);
        $this->beforeApplicationDestroyed(fn () => $this->assertSame([], $guard->unexpected, 'The test reached the mailbox without a FakeMailboxClient (milestone 30, T4).'));
    }
}
