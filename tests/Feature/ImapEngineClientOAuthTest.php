<?php

namespace Tests\Feature;

use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTarget;
use App\Webhooks\AddressGuard;
use LogicException;
use Tests\Concerns\BuildsMailImport;
use Tests\Support\ScriptedImapServer;
use Tests\TestCase;

class ImapEngineClientOAuthTest extends TestCase
{
    use BuildsMailImport;

    private const TOKEN = 'eyJ0eXAiOiJKV1QifakeAccessTokenM33.A2-adapter';

    private const USER = 'faktury@contoso.test';

    private const GREETING = "* OK [CAPABILITY IMAP4rev1 SASL-IR AUTH=XOAUTH2] ready\r\n";

    private const CHALLENGE = "+ eyJzdGF0dXMiOiI0MDEiLCJzY2hlbWVzIjoiQmVhcmVyIiwic2NvcGUiOiJodHRwczovL291dGxvb2sub2ZmaWNlLmNvbS8ifQ==\r\n";

    /**
     * @var list<ScriptedImapServer>
     */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        parent::tearDown();
    }

    public function test_an_access_token_signs_in_with_authenticate_and_the_session_goes_on(): void
    {
        $server = $this->server([[['send' => self::GREETING], ['serve' => [
            '/^AUTHENTICATE XOAUTH2 /' => "{tag} OK [CAPABILITY IMAP4rev1 MOVE UIDPLUS] authenticated\r\n",
            '/^LIST "" "\*"$/' => "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n{tag} OK done\r\n",
            '/^STATUS "INBOX" \(UIDNEXT UIDVALIDITY\)$/' => "* STATUS \"INBOX\" (UIDNEXT 5 UIDVALIDITY 9)\r\n{tag} OK status\r\n",
        ]]]]);

        $client = $this->client();
        $this->assertSame('loopback', $client->connect(MailboxTarget::microsoftTest('127.0.0.1', $server->port(), self::USER, self::TOKEN), 5, microtime(true) + 10));
        $this->assertSame(['INBOX'], $client->folders());
        $this->assertSame(['uidvalidity' => 9, 'uidnext' => 5], $client->status('INBOX'));
        $client->close();

        $received = $server->received();
        $this->assertSame('TAG1 AUTHENTICATE XOAUTH2 '.base64_encode('user='.self::USER."\x01auth=Bearer ".self::TOKEN."\x01\x01"), $received[0], 'The library sends the token with the mailbox address as the user (SASL-IR).');
        $this->assertSame([], array_values(array_filter($received, fn (string $line): bool => str_contains($line, 'LOGIN'))), 'An access token never goes out as a password.');
        $this->assertSame('TAG4 LOGOUT', end($received));
    }

    public function test_a_refused_token_answers_the_challenge_with_an_empty_line_and_ends_at_once_with_ms_access_denied(): void
    {
        $server = $this->server([
            [['send' => self::GREETING], ['read' => true, 'reply' => self::CHALLENGE], ['read' => true, 'reply' => "{previous} NO [AUTHENTICATIONFAILED] AUTHENTICATE failed.\r\n"]],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} NO AUTHENTICATE failed.\r\n"]],
        ]);
        $client = $this->client();

        foreach (['a challenge first', 'NO at once'] as $case) {
            $started = microtime(true);
            $this->assertFailure('ms_access_denied', fn () => $client->connect(MailboxTarget::microsoftTest('127.0.0.1', $server->port(), self::USER, self::TOKEN), 5, microtime(true) + 60), $case);
            $this->assertLessThan(5.0, microtime(true) - $started, "$case: the refusal never waits for the deadline (H9 point 3).");
            $this->assertNoConnection($client);
        }

        $received = $server->received();
        $this->assertCount(3, $received);
        $this->assertStringStartsWith('TAG1 AUTHENTICATE XOAUTH2 ', $received[0]);
        $this->assertSame('', $received[1], 'The empty line ends the exchange of the challenge (RFC 7628).');
        $this->assertStringStartsWith('TAG1 AUTHENTICATE XOAUTH2 ', $received[2]);
    }

    public function test_a_password_still_signs_in_with_login(): void
    {
        $server = $this->server([[['send' => self::GREETING], ['serve' => ['/^LOGIN /' => "{tag} OK logged in\r\n"]]]]);

        $client = $this->client();
        $client->connect(new MailboxTarget('127.0.0.1', $server->port(), 'none', true, self::USER, 'Tajne-heslo-123'), 5, microtime(true) + 10);
        $client->close();

        $this->assertSame(['TAG1 LOGIN "'.self::USER.'" "Tajne-heslo-123"', 'TAG2 LOGOUT'], $server->received());
    }

    public function test_only_the_two_factories_make_a_target_of_an_access_token(): void
    {
        $microsoft = MailboxTarget::microsoft(self::USER, self::TOKEN);
        $this->assertSame(['outlook.office365.com', 993, 'ssl', false, self::USER, true], [$microsoft->host, $microsoft->port, $microsoft->encryption, $microsoft->allowPrivate, $microsoft->username, $microsoft->oauth()]);
        $this->assertSame(self::TOKEN, $microsoft->secret());

        $test = MailboxTarget::microsoftTest('127.0.0.1', 47102, self::USER, self::TOKEN);
        $this->assertSame(['127.0.0.1', 47102, 'none', true, true], [$test->host, $test->port, $test->encryption, $test->allowPrivate, $test->oauth()]);

        $password = new MailboxTarget('outlook.office365.com', 993, 'ssl', false, self::USER, self::TOKEN);
        $this->assertFalse($password->oauth(), 'A target of the constructor always signs in with LOGIN.');

        foreach ([$microsoft, $test] as $target) {
            $this->assertStringNotContainsString(substr(self::TOKEN, 0, 15), print_r($target->__debugInfo(), true));
            $this->assertTrue($target->__debugInfo()['oauth']);
            try {
                serialize($target);
                $this->fail('A target of an access token was serialized.');
            } catch (LogicException) {
            }
        }
    }

    public function test_the_test_target_without_encryption_never_leaves_this_machine(): void
    {
        $this->assertFailure('insecure_remote', fn () => (new ImapEngineClient(new AddressGuard(fn (string $host): array => ['93.184.216.34'])))
            ->connect(MailboxTarget::microsoftTest('mail.example.test', 143, self::USER, self::TOKEN), 5, microtime(true) + 10));
    }

    /**
     * @param  list<list<array<string, mixed>>>  $connections
     */
    private function server(array $connections): ScriptedImapServer
    {
        $server = ScriptedImapServer::start($connections);
        $this->servers[] = $server;

        return $server;
    }

    private function client(): ImapEngineClient
    {
        return new ImapEngineClient(new AddressGuard(fn (string $host): array => []));
    }

    private function assertFailure(string $code, callable $call, string $message = ''): void
    {
        try {
            $call();
            $this->fail("Expected the failure $code. $message");
        } catch (MailboxException $e) {
            $this->assertSame($code, $e->error, $message);
            $this->assertSame($code, $e->getMessage(), 'The message is only the code.');
            $this->assertNull($e->getPrevious(), 'The exception of the library is never kept.');
        }
    }

    private function assertNoConnection(ImapEngineClient $client): void
    {
        try {
            $client->folders();
            $this->fail('The client still has a connection.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }
}
