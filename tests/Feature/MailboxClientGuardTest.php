<?php

namespace Tests\Feature;

use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxClient;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTarget;
use App\MailImport\MessageHeaders;
use App\MailImport\MessagePart;
use App\MailImport\MessageUnusable;
use App\Webhooks\AddressGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\Concerns\BuildsMailImport;
use Tests\Fakes\FakeMailboxClient;
use Tests\TestCase;

/**
 * No test reaches a real mailbox (milestone 30, T4): Tests\TestCase binds a fake that fails on any call, the tests of
 * the import bind a scripted fake, block stray HTTP requests and resolve names only from their own table; the real
 * adapter comes only from the container binding of AppServiceProvider.
 */
class MailboxClientGuardTest extends TestCase
{
    use BuildsMailImport;

    public function test_every_test_starts_with_a_mail_server_that_fails_on_any_call(): void
    {
        $guard = app(MailboxClient::class);
        $this->assertInstanceOf(FakeMailboxClient::class, $guard);

        try {
            $guard->connect(new MailboxTarget('imap.example.test', 993, 'ssl', false, 'probe@example.test', 'Tajne-heslo-123'), 10, microtime(true) + 20);
            $this->fail('The guard must refuse the call.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('bind a FakeMailboxClient', $e->getMessage());
        }
        $guard->close();
        $this->assertSame(['connect', 'close'], $guard->unexpected, 'The call is recorded, so the test fails even when the code under test catches the exception.');
        $guard->unexpected = [];
    }

    public function test_the_tests_of_the_import_script_the_server_and_never_reach_the_network(): void
    {
        $this->mailDns = ['imap.example.test' => ['93.184.216.34']];
        $fake = $this->fakeMailbox();
        $fake->folders = ['INBOX', 'Faktury'];
        $fake->errors['status'] = 'folder_missing';

        $client = app(MailboxClient::class);
        $this->assertSame($fake, $client);
        $this->assertSame('public', $client->connect(new MailboxTarget('imap.example.test', 993, 'ssl', false, 'probe@example.test', 'Tajne-heslo-123'), 10, microtime(true) + 20));
        $this->assertSame('Tajne-heslo-123', $fake->target?->secret());
        $this->assertSame(['INBOX', 'Faktury'], $client->folders());
        $this->assertSame('/', $client->delimiter());
        $this->assertContains('MOVE', $client->capabilities());
        try {
            $client->status('INBOX');
            $this->fail('The scripted error must be thrown.');
        } catch (MailboxException $e) {
            $this->assertSame('folder_missing', $e->error);
        }
        $client->close();
        $this->assertSame(['connect', 'folders', 'delimiter', 'capabilities', 'status', 'close'], $fake->methods());
        $this->expectException(LogicException::class);
        $client->folders();
    }

    public function test_the_scripted_server_answers_the_calls_of_part_b(): void
    {
        $fake = $this->fakeMailbox();
        $fake->uids = ['INBOX' => [3, 7]];
        $fake->sizes = [7 => 2048];
        $headers = new MessageHeaders('invoices@acme.example', 'Acme', 'Invoice', null, '<inv-1@acme.example>');
        $pdf = new MessagePart('2', 'application/pdf', encoding: 'base64', size: 12, disposition: 'attachment', filename: 'faktura.pdf');
        $html = new MessagePart('1.2', 'text/html', 'utf-8', 'quoted-printable', 50);
        $fake->headers = [7 => $headers];
        $fake->structures = [7 => [$html, $pdf]];
        $fake->parts = ['7:2' => '%PDF-1.4', '7:3' => str_repeat('x', 2000)];
        $fake->contentIds = ['7:1.2' => ['logo@acme.example']];
        $fake->unusable = ['8' => MessageUnusable::TOO_DEEP, '7:4' => MessageUnusable::DAMAGED];
        $fake->connect(new MailboxTarget('127.0.0.1', 143, 'none', true, 'probe@example.test', 'Tajne-heslo-123'), 10, microtime(true) + 20);

        $this->assertSame(['uidvalidity' => 1, 'uidnext' => 1], $fake->status('INBOX'));
        try {
            $fake->processedFolder(null);
            $this->fail('The fake needs a selected folder as the adapter.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('No folder is selected', $e->getMessage());
        }
        $this->assertSame([3, 7], $fake->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19')));
        $this->assertSame(2048, $fake->size(7));
        $this->assertNull($fake->size(8));
        $this->assertSame($headers, $fake->headers(7));
        $this->assertSame('inv-1@acme.example', $headers->messageId);
        $this->assertNull($fake->headers(8));
        $this->assertSame([$html, $pdf], $fake->structure(7));
        $this->assertNull($fake->structure(9));
        $this->assertSame(['logo@acme.example'], $fake->referencedContentIds(7, $html, 1024));
        $this->assertSame([], $fake->referencedContentIds(9, $html, 1024));
        $this->assertNull($fake->referencedContentIds(7, $html, 10), 'HTML over the limit is not read.');
        $path = tempnam(sys_get_temp_dir(), 'contexico-part-');
        $this->assertSame(8, $fake->savePart(7, $pdf, (string) $path, 1024));
        $this->assertSame('%PDF-1.4', file_get_contents((string) $path));
        @unlink((string) $path);
        foreach ([[8, MessageUnusable::TOO_DEEP, fn () => $fake->structure(8)], [7, MessageUnusable::DAMAGED, fn () => $fake->savePart(7, new MessagePart('4', 'application/pdf'), (string) $path, 1024)], [7, MessageUnusable::TOO_LARGE, fn () => $fake->savePart(7, new MessagePart('3', 'application/pdf'), (string) $path, 1024)], [7, MessageUnusable::TOO_LARGE, fn () => $fake->savePart(7, new MessagePart('5', 'application/pdf', encoding: 'base64', size: 5000), (string) $path, 1024)]] as [$uid, $code, $call]) {
            try {
                $call();
                $this->fail("The scripted failure $code of message $uid.");
            } catch (MessageUnusable $e) {
                $this->assertSame($code, $e->error);
            }
        }
        $this->assertFileDoesNotExist((string) $path);
        try {
            $fake->referencedContentIds(7, $pdf, 1024);
            $this->fail('Only HTML refers to Content-IDs.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('Contexico/Processed', $fake->processedFolder(null));
        $this->assertSame('Contexico/Processed', $fake->processedFolder(null), 'Found again in the list, created once.');
        $fake->move(7, 'Contexico/Processed');
        $fake->markSeen(3);
        $this->assertContains('Contexico/Processed', $fake->folders);
        $this->assertSame([7, 'Contexico/Processed'], $fake->calls[count($fake->calls) - 2]['arguments']);
        $this->assertSame(1, count(array_filter($fake->calls, fn (array $call) => $call['method'] === 'createFolder')));

        $fake->delimiter = '.';
        $fake->refusedFolders = ['Contexico.Processed', 'Archiv'];
        $this->assertSame('INBOX.Contexico.Processed', $fake->processedFolder(null), 'P0-R3 as the adapter.');
        $fake->refusedFolders[] = 'INBOX.Contexico.Processed';
        $fake->folders = ['INBOX'];
        foreach ([[null, 'action_failed'], ['Archiv', 'action_failed'], ['inbox', 'invalid_folder']] as [$chosen, $code]) {
            try {
                $fake->processedFolder($chosen);
                $this->fail("processedFolder($chosen) must fail with $code.");
            } catch (MailboxException $e) {
                $this->assertSame($code, $e->error);
            }
        }
        $this->assertSame('Faktury', $fake->processedFolder('Faktury'));
        foreach ([['INBOX', 'invalid_folder', ['MOVE']], ['Faktury', 'action_failed', ['IMAP4REV1', 'UIDPLUS']]] as [$folder, $code, $capabilities]) {
            $fake->capabilities = $capabilities;
            try {
                $fake->move(7, $folder);
                $this->fail("move() into $folder must fail with $code.");
            } catch (MailboxException $e) {
                $this->assertSame($code, $e->error);
            }
        }
        try {
            $fake->uidsSince('Missing', CarbonImmutable::now());
            $this->fail('An unknown folder is missing.');
        } catch (MailboxException $e) {
            $this->assertSame('folder_missing', $e->error);
        }
        $fake->errors['connect'] = 'login_failed';
        $fake->addressClass = 'private';
        try {
            $fake->connect(new MailboxTarget('127.0.0.1', 143, 'none', true, 'probe@example.test', 'x'), 10, microtime(true) + 20);
            $this->fail('The scripted login failure must be thrown.');
        } catch (MailboxException $e) {
            $this->assertSame(['login_failed', 'private'], [$e->error, $e->addressClass]);
            $this->assertFalse($fake->connected);
        }
    }

    public function test_stray_http_requests_and_real_dns_are_blocked(): void
    {
        $this->assertSame(['ok' => false, 'error' => 'connect_failed', 'class' => null], app(AddressGuard::class)->checkHost('example.com', 993, false), 'Only the table of the test resolves names.');

        $this->expectException(StrayRequestException::class);
        Http::get('https://example.test/');
    }

    public function test_the_real_adapter_comes_only_from_the_container(): void
    {
        $this->app->forgetInstance(MailboxClient::class);

        $this->assertInstanceOf(ImapEngineClient::class, app(MailboxClient::class));
        $this->assertNotSame(app(MailboxClient::class), app(MailboxClient::class), 'A new adapter for every resolution, so every connection gets a new Mailbox.');
    }
}
