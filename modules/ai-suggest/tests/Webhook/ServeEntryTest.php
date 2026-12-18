<?php

namespace AiSuggest\Tests\Webhook;

use AiSuggest\Queue\JobStore;
use AiSuggest\Webhook\Receiver;
use AiSuggest\Webhook\Signature;
use PHPUnit\Framework\TestCase;

/**
 * public/index.php as "serve" runs it (php -S): the real entry with its own .env, the questions of Contexico reach
 * their handlers through the Receiver.
 */
final class ServeEntryTest extends TestCase
{
    private const SECRET = 'whsec_serve';

    private string $root;

    private string $url;

    /**
     * @var resource
     */
    private $process;

    protected function setUp(): void
    {
        $module = dirname(__DIR__, 2);
        $this->root = sys_get_temp_dir().'/ai-suggest-serve-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/public', 0700, true);
        copy($module.'/public/index.php', $this->root.'/public/index.php');
        symlink($module.'/vendor', $this->root.'/vendor');
        file_put_contents($this->root.'/fake.json', (string) json_encode(['filter_assistant' => ['rules' => [['contains' => 'Netkraj', 'output' => ['document_type_id' => 3, 'department_id' => 0, 'status' => '', 'partner' => 'Netkraj', 'without_partner' => false, 'created' => ['period' => 'this_year', 'from' => '', 'to' => ''], 'fields' => []]]]]]));
        file_put_contents($this->root.'/.env', implode("\n", ['CONTEXICO_WEBHOOK_SECRET='.self::SECRET, 'AI_PROVIDER=fake', 'AI_ENV=testing', 'AI_DATA_DIR='.$this->root.'/data', 'AI_FAKE_FIXTURE='.$this->root.'/fake.json', '']));

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $this->root.'/public/index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->root, ['PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($process);
        $this->process = $process;
        $this->url = 'http://127.0.0.1:'.$port;
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function request(string $method, string $path, string $body = '', ?string $signature = null): array
    {
        $headers = ['Content-Type: application/json', ...($signature === null ? [] : ['X-Contexico-Signature: '.$signature])];
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
        $answer = (string) file_get_contents($this->url.$path, false, $context);
        $status = (int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0);

        return [$status, $answer];
    }

    public function test_a_signed_question_about_words_is_answered_by_the_handler_and_counted(): void
    {
        $body = (string) json_encode([
            'document_type' => ['name' => 'Přijatá faktura', 'code' => 'prijata_faktura', 'fields' => []],
            'search_words' => [], 'own_labels' => [], 'targets' => [['name' => 'Objednávka', 'code' => 'objednavka', 'labels' => []]],
            'limits' => ['seconds' => 30, 'bytes' => 65536], 'settings' => ['linking_words' => true],
        ]);

        [$status, $answer] = $this->request('POST', '/linking-words', $body, Signature::sign(self::SECRET, time(), $body));
        $this->assertSame(200, $status, $answer);
        $this->assertSame(['status' => 'ok', 'search_words' => ['přijatá faktura', 'prijata_faktura'], 'own_labels' => ['Přijatá faktura č.', 'Přijatá faktura No.'], 'targets' => [['code' => 'objednavka', 'labels' => ['Objednávka č.']]]], json_decode($answer, true));
        $this->assertSame([['fake', 1]], array_map(fn (array $row) => [$row['provider'], $row['succeeded']], JobStore::inDirectory($this->root.'/data')->usageSince('2000-01-01')), 'Counted in the store of the .env.');

        $this->assertSame(401, $this->request('POST', '/linking-words', $body)[0], 'Unsigned questions are refused.');
        $this->assertSame(405, $this->request('GET', '/linking-words')[0]);
        [$status, $check] = $this->request('POST', '/check', '{"group":null,"settings":{}}', Signature::sign(self::SECRET, time(), '{"group":null,"settings":{}}'));
        $this->assertSame([200, 'connected'], [$status, json_decode($check, true)['status'] ?? null], 'The settings questions keep their handler.');
    }

    public function test_a_signed_question_for_the_filter_assistant_is_answered_by_the_handler_and_counted(): void
    {
        $question = [
            'question' => 'faktury od Netkraje za letošek', 'locale' => 'cs', 'today' => '2026-11-18',
            'catalog' => ['document_types' => [['id' => 3, 'name' => 'Faktura', 'partners' => true, 'fields' => []]], 'departments' => [], 'statuses' => [], 'periods' => ['this_year'], 'currencies' => ['CZK']],
            'limits' => ['seconds' => 20, 'bytes' => 65536], 'settings' => ['filter_assistant' => true],
        ];
        $body = (string) json_encode($question);

        [$status, $answer] = $this->request('POST', '/filter-assistant', $body, Signature::sign(self::SECRET, time(), $body));
        $this->assertSame(200, $status, $answer);
        $this->assertSame(['status' => 'ok', 'filters' => ['document_type_id' => 3, 'department_id' => null, 'status' => null, 'partner' => 'Netkraj', 'without_partner' => false,
            'created' => ['period' => 'this_year', 'from' => null, 'to' => null], 'fields' => []], 'dropped' => 0], json_decode($answer, true));
        $this->assertSame([['fake', 1]], array_map(fn (array $row) => [$row['provider'], $row['succeeded']], JobStore::inDirectory($this->root.'/data')->usageSince('2000-01-01')), 'Counted in the store of the .env.');

        $off = (string) json_encode([...$question, 'settings' => [], 'locale' => 'en']);
        [$status, $answer] = $this->request('POST', '/filter-assistant', $off, Signature::sign(self::SECRET, time(), $off));
        $this->assertSame([200, ['status' => 'error', 'error' => 'disabled', 'message' => 'The filter assistant is switched off in the module settings.']], [$status, json_decode($answer, true)], 'Off unless the administrator switched it on.');
        $this->assertSame(401, $this->request('POST', '/filter-assistant', $body)[0], 'Unsigned questions are refused.');
        $this->assertSame(405, $this->request('GET', '/filter-assistant')[0]);
        $this->assertSame(1, JobStore::inDirectory($this->root.'/data')->usage(time())['day'], 'Only the one model call.');
    }

    public function test_a_signed_question_about_a_document_is_answered_by_the_handler_and_its_route_takes_a_larger_body(): void
    {
        $answer = ['answer' => 'Výpovědní lhůta je tři měsíce.', 'found' => true, 'citations' => [['file_id' => 7, 'quote' => 'Výpovědní lhůta činí tři měsíce.']]];
        file_put_contents($this->root.'/fake.json', (string) json_encode(['document_question' => ['rules' => [['question_contains' => 'výpovědní', 'text_contains' => 'tři měsíce', 'output' => $answer]]]]));
        $question = [
            'task' => 'question', 'locale' => 'cs', 'question' => 'Jaká je výpovědní lhůta?', 'history' => [],
            'document' => ['department' => 'Právní oddělení', 'type_code' => 'smlouva', 'data' => 'Název: Kupní smlouva'],
            'files' => [['id' => 7, 'name' => 'smlouva.pdf', 'text' => 'Výpovědní lhůta činí tři měsíce.']],
            'complete' => true, 'limits' => ['seconds' => 60, 'bytes' => 65536, 'deadline' => time() + 60], 'settings' => ['document_assistant' => true],
        ];
        $body = (string) json_encode($question, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        [$status, $text] = $this->request('POST', '/document-assistant', $body, Signature::sign(self::SECRET, time(), $body));
        $this->assertSame(200, $status, $text);
        $this->assertSame(['status' => 'ok', ...$answer, 'complete' => true, 'leaves' => 'fake'], json_decode($text, true));
        $this->assertSame([['fake', 1]], array_map(fn (array $row) => [$row['provider'], $row['succeeded']], JobStore::inDirectory($this->root.'/data')->usageSince('2000-01-01')), 'Counted in the store of the .env.');

        $largest = str_pad($body, Receiver::DOCUMENT_BODY);
        [$status, $text] = $this->request('POST', '/document-assistant', $largest, Signature::sign(self::SECRET, time(), $largest));
        $this->assertSame([200, 'ok'], [$status, json_decode($text, true)['status'] ?? null], 'Exactly 256 KB reaches the handler.');
        $this->assertSame(413, $this->request('POST', '/document-assistant', $largest.' ', Signature::sign(self::SECRET, time(), $largest.' '))[0]);
        $this->assertSame(413, $this->request('POST', '/document-assistant', str_repeat(' ', 300000))[0], 'A larger body is read only up to the limit.');

        $filters = str_pad('{}', Receiver::MAX_BODY);
        [$status, $text] = $this->request('POST', '/filter-assistant', $filters, Signature::sign(self::SECRET, time(), $filters));
        $this->assertSame([200, 'disabled'], [$status, json_decode($text, true)['error'] ?? null], 'Exactly 64 KB reaches the filter assistant.');
        $this->assertSame(413, $this->request('POST', '/filter-assistant', $filters.' ', Signature::sign(self::SECRET, time(), $filters.' '))[0], 'The other routes keep 64 KB.');
        $this->assertSame(413, $this->request('POST', '/webhook', $filters.' ', Signature::sign(self::SECRET, time(), $filters.' '))[0]);
        $this->assertSame(204, $this->request('POST', '/webhook', $filters, Signature::sign(self::SECRET, time(), $filters))[0]);

        $off = (string) json_encode([...$question, 'settings' => [], 'locale' => 'en']);
        [$status, $text] = $this->request('POST', '/document-assistant', $off, Signature::sign(self::SECRET, time(), $off));
        $this->assertSame([200, ['status' => 'error', 'error' => 'disabled', 'message' => 'AI for documents is switched off in the module settings.']], [$status, json_decode($text, true)], 'Off unless the administrator switched it on.');
        $this->assertSame(401, $this->request('POST', '/document-assistant', $body)[0], 'Unsigned questions are refused.');
        $this->assertSame(405, $this->request('GET', '/document-assistant')[0]);
        $this->assertSame(2, JobStore::inDirectory($this->root.'/data')->usage(time())['day'], 'Only the two model calls.');
    }
}
