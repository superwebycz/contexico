<?php

namespace Tests\Feature;

use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTarget;
use App\Webhooks\AddressGuard;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsMailImport;
use Tests\Support\ScriptedImapServer;
use Tests\TestCase;

/**
 * H11b (milestone 30, T3): the transport breaks in the middle of LOGIN. Even when the exception is reported to the log
 * and PHP is set to write the first 15 characters of string arguments into call stacks (the default outside
 * php.ini-production), neither the password nor its first 15 characters reach the exception, the log or its events.
 */
class ImapEngineClientLeakTest extends TestCase
{
    use BuildsMailImport;

    private const PASSWORD = 'Tajne-heslo-123-navic';

    private string $log;

    private ?ScriptedImapServer $server = null;

    private string|false $ignoreArgs;

    private string|false $paramLength;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ignoreArgs = ini_get('zend.exception_ignore_args');
        $this->paramLength = ini_get('zend.exception_string_param_max_len');
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');
        $this->log = sys_get_temp_dir().'/contexico-mail-leak-'.bin2hex(random_bytes(6)).'.log';
        config(['logging.default' => 'mail_leak', 'logging.channels.mail_leak' => ['driver' => 'single', 'path' => $this->log, 'level' => 'debug']]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        @unlink($this->log);
        ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
        ini_set('zend.exception_string_param_max_len', (string) $this->paramLength);
        parent::tearDown();
    }

    public function test_a_transport_failure_in_the_middle_of_login_leaks_no_secret(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context).(($event->context['exception'] ?? null) instanceof \Throwable ? $event->context['exception']->getTraceAsString() : '');
        });
        $this->server = ScriptedImapServer::start([
            [['send' => "* OK ready\r\n"], ['read' => true], ['close' => true]],
        ]);
        $client = new ImapEngineClient(new AddressGuard(fn () => ['127.0.0.1']));

        $failures = [];
        try {
            $client->connect(new MailboxTarget('mail.example.test', $this->server->port(), 'none', true, 'probe@example.test', self::PASSWORD), 5, microtime(true) + 5);
            $this->fail('The server closed the connection in the middle of the login.');
        } catch (MailboxException $e) {
            $this->assertSame('connect_failed', $e->error);
            $this->assertNull($e->getPrevious());
            report($e);
            $failures[] = $e->getMessage().$e->getTraceAsString().$e;
        }

        $this->assertSame('1', ini_get('zend.exception_ignore_args'), 'The adapter leaves arguments out of every call stack before it connects.');
        $this->assertCount(1, $logged);
        $this->assertSame(['TAG1 LOGIN "probe@example.test" "'.self::PASSWORD.'"'], $this->server->received(), 'The password really went out before the transport broke.');

        $everything = implode("\n", [...$failures, ...$logged, (string) @file_get_contents($this->log)]);
        $this->assertStringContainsString('connect_failed', (string) @file_get_contents($this->log), 'The log really holds the reported exceptions.');
        foreach ([self::PASSWORD, substr(self::PASSWORD, 0, 15)] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_the_target_hides_its_secret_from_dumps_call_stacks_and_serialization(): void
    {
        $target = new MailboxTarget('mail.example.test', 993, 'ssl', false, 'probe@example.test', self::PASSWORD);

        $this->assertSame(self::PASSWORD, $target->secret());
        $this->assertStringNotContainsString(substr(self::PASSWORD, 0, 15), print_r($target->__debugInfo(), true));
        ob_start();
        var_dump($target);
        $this->assertStringNotContainsString(substr(self::PASSWORD, 0, 15), (string) ob_get_clean());
        try {
            serialize($target);
            $this->fail('A target must never be serialized.');
        } catch (\LogicException $e) {
            $this->assertStringNotContainsString(substr(self::PASSWORD, 0, 15), $e->getTraceAsString());
        }
        try {
            serialize(new ImapEngineClient(new AddressGuard));
            $this->fail('A connection must never be serialized.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }
        try {
            new MailboxTarget('mail.example.test', 993, 'tls', false, 'probe@example.test', self::PASSWORD);
            $this->fail('Unknown encryption.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString(substr(self::PASSWORD, 0, 15), $e->getTraceAsString(), 'The secret is a sensitive parameter.');
        }
    }
}
