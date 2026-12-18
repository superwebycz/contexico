<?php

namespace Tests\Feature;

use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTarget;
use App\MailImport\MessagePart;
use App\MailImport\MessageUnusable;
use App\Webhooks\AddressGuard;
use Carbon\CarbonImmutable;
use LogicException;
use Tests\Concerns\BuildsMailImport;
use Tests\Support\ScriptedImapServer;
use Tests\TestCase;

/**
 * The adapter reads messages over a real socket against the scripted IMAP server on loopback (milestone 30, part B,
 * T4, T6, T7, T8, P0-T9 to P0-T14, P0-R3): headers and the raw BODYSTRUCTURE with forwarded messages, names in
 * RFC 2047 and RFC 2231, the logo referred to by cid:, single parts read with BODY.PEEK and decoded under the limits,
 * the folder of the action "move", and failures of one message that leave the session open. The server lines are
 * written raw, because a real server may pass RFC 2231 through as it is (P0-T10).
 */
class ImapEngineClientMessagesTest extends TestCase
{
    use BuildsMailImport;

    private const GREETING = "* OK [CAPABILITY IMAP4rev1] ready\r\n";

    /**
     * @var list<ScriptedImapServer>
     */
    private array $servers = [];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/contexico-mail-parts-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_headers_are_read_with_peek_decoded_on_one_line_and_the_message_id_is_normalised(): void
    {
        $head = "Return-Path: <bounce@acme.example>\r\nFrom: =?UTF-8?Q?Acme_Fakturace?= <invoices@acme.example>\r\n"
            ."Subject: =?UTF-8?Q?Faktura_=C4=8D=2E_2026-001?=\r\n =?UTF-8?Q?_=E2=80=93_=C5=BDlu=C5=A5ou=C4=8Dk=C3=BD?=\r\n"
            ."Date: Wed, 25 Nov 2026 09:30:00 +0100\r\nMessage-ID: <inv-2026-001@acme.example>\r\n\r\n";
        $spoofed = "From: \"invoices@acme.example\" <x@evil.test>\r\nSubject: Invoice\r\n INV-1\tnext\r\nDate: not a date\r\n\r\n";
        $client = $this->connected([
            '/^UID FETCH 7 \(INTERNALDATE BODY\.PEEK\[HEADER\]\)$/' => '* 9 FETCH (UID 8 FLAGS (\\Seen))'."\r\n".'* 3 FETCH (UID 7 INTERNALDATE "26-Nov-2026 10:15:00 +0100" BODY[HEADER] {'.strlen($head)."}\r\n$head)\r\n{tag} OK done\r\n",
            '/^UID FETCH 8 \(INTERNALDATE/' => '* 4 FETCH (UID 8 BODY[HEADER] {'.strlen($spoofed)."}\r\n$spoofed)\r\n{tag} OK done\r\n",
            '/^UID FETCH 9 \(INTERNALDATE/' => "* 5 FETCH (UID 9 INTERNALDATE \"garbage\" BODY[HEADER] \"\")\r\n{tag} OK done\r\n",
            '/^UID FETCH 10 \(INTERNALDATE/' => "* 6 FETCH (UID 10 INTERNALDATE \"26-Nov-2026 10:15:00 +0100\")\r\n{tag} OK done\r\n",
            '/^UID FETCH 11 \(INTERNALDATE/' => "{tag} NO [SERVERBUG] the message cannot be read\r\n",
            '/^UID FETCH 12 \(INTERNALDATE/' => "{tag} OK nothing\r\n",
        ]);

        $headers = $client->headers(7);
        $this->assertNotNull($headers);
        $this->assertSame('invoices@acme.example', $headers->fromAddress);
        $this->assertSame('Acme Fakturace', $headers->fromName);
        $this->assertSame('Faktura č. 2026-001 – Žluťoučký', $headers->subject, 'Encoded words of a folded subject are decoded and joined.');
        $this->assertSame('2026-11-25T09:30:00+01:00', $headers->date?->toIso8601String());
        $this->assertSame('inv-2026-001@acme.example', $headers->messageId, 'Without the angle brackets (P0-T16).');
        $this->assertSame(hash('sha256', 'inv-2026-001@acme.example'), $headers->messageIdHash());
        $this->assertSame('2026-11-26T10:15:00+01:00', $headers->receivedAt?->toIso8601String());

        $spoof = $client->headers(8);
        $this->assertNotNull($spoof);
        $this->assertSame(['x@evil.test', 'invoices@acme.example'], [$spoof->fromAddress, $spoof->fromName], 'An address in the display name stays the name (refinement 8).');
        $this->assertSame('Invoice INV-1 next', $spoof->subject, 'Folding and tabs become one space (H9).');
        $this->assertNull($spoof->date);
        $this->assertNull($spoof->messageId);
        $this->assertNull($spoof->messageIdHash());
        $this->assertNull($spoof->receivedAt);

        $empty = $client->headers(9);
        $this->assertNotNull($empty);
        $this->assertSame([null, null, null, null, null], [$empty->fromAddress, $empty->fromName, $empty->subject, $empty->date, $empty->receivedAt], 'An empty header and a broken INTERNALDATE give nothing.');

        $this->assertUnusable('unreadable', fn () => $client->headers(10), 'The answer lacks the header.');
        $this->assertUnusable('unreadable', fn () => $client->headers(11), 'The server refused the message.');
        $this->assertNull($client->headers(12), 'The server no longer has the UID.');
        $this->assertSame(['INBOX'], $client->folders(), 'Failures of one message keep the session.');
        $client->close();

        $this->assertNoMarking();
    }

    public function test_the_structure_walks_forwarded_messages_with_rfc3501_numbers_and_the_envelope_of_the_nearest_message(): void
    {
        $delivery = self::message(
            self::envelope('Fri, 20 Nov 2026 08:00:00 +0000 (UTC)', '=?UTF-8?Q?Dodac=C3=AD_list_DN-77?=', 'Carrier', 'logistics', 'carrier.example', '<dn-77@carrier.example>'),
            self::multipart([self::text('plain', 40), self::leaf('APPLICATION', 'PDF', ['NAME' => '=?UTF-8?Q?dodac=C3=AD_list_=C4=8D=2E_77=2Epdf?='], 'BASE64', 282, ['ATTACHMENT', []])], 'MIXED'),
            900,
        );
        $invoice = self::message(
            self::envelope('Thu, 19 Nov 2026 10:00:00 +0100', 'Invoice INV-2026-001', '=?UTF-8?Q?Acme_=C3=9A=C4=8Dtov=C3=A1n=C3=AD?=', 'invoices', 'acme.example', '<inv-1@acme.example>'),
            self::multipart([self::text('plain', 30), self::leaf('APPLICATION', 'PDF', ['NAME' => 'INV-2026-001.pdf'], 'BASE64', 282, ['ATTACHMENT', ['FILENAME' => 'INV-2026-001.pdf']]), $delivery], 'MIXED'),
            2400,
            ['ATTACHMENT', ['FILENAME' => 'Invoice INV-2026-001.eml']],
        );
        $single = self::message(self::envelope('garbage', 'Scan', 'NIL', 'scanner', 'example.test', null, 'NIL'), self::leaf('APPLICATION', 'PDF', ['NAME' => 'scan.pdf'], 'BASE64', 1000), 1500);
        $client = $this->connected([
            '/^UID FETCH 7 \(BODYSTRUCTURE\)$/' => self::fetched(7, self::multipart([self::text('plain', 25), $invoice, $single], 'MIXED')),
            '/^UID FETCH 8 \(BODYSTRUCTURE\)$/' => self::fetched(8, self::text('plain', 12)),
        ]);

        $parts = $client->structure(7);
        $this->assertNotNull($parts);
        $this->assertSame(['1', '2', '2.1', '2.2', '2.3', '2.3.1', '2.3.2', '3', '3.1'], array_map(fn (MessagePart $part) => $part->number, $parts), 'RFC 3501: a forwarded multipart has no number of its own, a forwarded single part is <n>.1.');
        $this->assertSame(['text/plain', 'message/rfc822', 'text/plain', 'application/pdf', 'message/rfc822', 'text/plain', 'application/pdf', 'message/rfc822', 'application/pdf'], array_map(fn (MessagePart $part) => $part->type, $parts));
        $this->assertSame([0, 0, 1, 1, 1, 2, 2, 0, 1], array_map(fn (MessagePart $part) => $part->depth, $parts), 'The depth counts forwarded messages, not levels of MIME (P0-T10).');
        $this->assertSame([null, null, '2', '2', '2', '2.3', '2.3', null, '3'], array_map(fn (MessagePart $part) => $part->parent, $parts));

        [$body, $forward, , $pdf, $inner, , $nested, $scan, $scanned] = $parts;
        $this->assertNull($body->envelope, 'A part of the delivered message has the sender of the delivered message.');
        $this->assertSame(['utf-8', '7bit', 25, null, null], [strtolower((string) $body->charset), $body->encoding, $body->size, $body->filename, $body->disposition]);
        $this->assertSame(['Invoice INV-2026-001.eml', 'attachment', 2400], [$forward->filename, $forward->disposition, $forward->size]);
        $this->assertTrue($forward->isMessage());
        $this->assertSame(['invoices@acme.example', 'Acme Účtování', 'Invoice INV-2026-001', 'inv-1@acme.example', '2026-11-19T10:00:00+01:00'], [$forward->forwarded?->fromAddress, $forward->forwarded?->fromName, $forward->forwarded?->subject, $forward->forwarded?->messageId, $forward->forwarded?->date?->toIso8601String()]);
        $this->assertSame(['INV-2026-001.pdf', 'base64', 282, 'attachment'], [$pdf->filename, $pdf->encoding, $pdf->size, $pdf->disposition]);
        $this->assertSame(['invoices@acme.example', 'Invoice INV-2026-001'], [$pdf->envelope?->fromAddress, $pdf->envelope?->subject], 'The attachment of the forwarded invoice has the sender and subject of the invoice (refinement 7).');
        $this->assertSame('logistics@carrier.example', $inner->forwarded?->fromAddress);
        $this->assertNull($inner->filename, 'A forwarded message without a name.');
        $this->assertSame(['dodací list č. 77.pdf', 'logistics@carrier.example', 'Dodací list DN-77', '2026-11-20T08:00:00+00:00'], [$nested->filename, $nested->envelope?->fromAddress, $nested->envelope?->subject, $nested->envelope?->date?->toIso8601String()], 'The nearest message counts, with its subject decoded and the comment of its date left out.');
        $this->assertSame(['scanner@example.test', null, null, null], [$scan->forwarded?->fromAddress, $scan->forwarded?->fromName, $scan->forwarded?->date, $scan->forwarded?->messageId]);
        $this->assertSame(['3.1', 'scan.pdf', 'scanner@example.test'], [$scanned->number, $scanned->filename, $scanned->envelope?->fromAddress]);

        $this->assertSame(['1'], array_map(fn (MessagePart $part) => $part->number, $client->structure(8) ?? []), 'A message of one part is part 1.');
        $client->close();
        $this->assertNoMarking();
    }

    public function test_names_in_rfc2047_and_rfc2231_with_czech_charsets_are_decoded_and_the_logo_is_found_by_its_content_id(): void
    {
        $names = self::multipart([
            self::text('plain', 12),
            '("APPLICATION" "PDF" ("NAME*" "UTF-8\'\'%C4%8Dtvrtletn%C3%AD%20v%C3%BDkaz%20%C4%8D.%203.pdf") NIL NIL "BASE64" 278 NIL ("ATTACHMENT" ("FILENAME*" "UTF-8\'\'%C4%8Dtvrtletn%C3%AD%20v%C3%BDkaz%20%C4%8D.%203.pdf")) NIL)',
            '("APPLICATION" "PDF" NIL NIL NIL "BASE64" 278 NIL ("ATTACHMENT" ("FILENAME*0*" "UTF-8\'\'P%C5%99%C3%ADloha%20s%20velmi" "FILENAME*1*" "%20dlouh%C3%BDm%20n%C3%A1zvem" "FILENAME*2*" "%20%E2%80%93%20%C4%8D%C3%A1st" "FILENAME*3*" "%202.pdf")) NIL)',
            '("APPLICATION" "PDF" NIL NIL NIL "BASE64" 278 NIL ("ATTACHMENT" ("FILENAME*" "windows-1250\'\'%E8tvrtletn%ED%20v%FDkaz.pdf")) NIL)',
            '("APPLICATION" "PDF" ("NAME" "=?ISO-8859-2?Q?=DA=E8tenka_=E8=2E_5=2Epdf?=") NIL NIL "BASE64" 278 NIL ("ATTACHMENT" ("FILENAME" "=?ISO-8859-2?Q?=DA=E8tenka_=E8=2E_5=2Epdf?=")) NIL)',
            '("APPLICATION" "PDF" ("NAME" "=?UTF-8?B?'.base64_encode('Faktura č. 2026-001 – Žluťoučký kůň.pdf').'?=") NIL NIL "BASE64" 278 NIL NIL NIL)',
        ], 'MIXED');
        $html = '<p>Dobr=C3=BD den</p><img src=3D"cid:logo123%40acme.example.test"><img src=3D"cid:logo123@acme.example.test">='."\r\n".'<div style=3D"background:url(cid:&lt;bg@acme.example.test&gt;)"></div><a href=3D"xcid:no">x</a>';
        $related = self::multipart([
            self::multipart([
                self::multipart([self::text('plain', 20), self::leaf('TEXT', 'HTML', ['CHARSET' => 'utf-8'], 'QUOTED-PRINTABLE', strlen($html), null, 3)], 'ALTERNATIVE'),
                self::leaf('IMAGE', 'PNG', ['NAME' => 'logo.png'], 'BASE64', 4000, ['INLINE', ['FILENAME' => 'logo.png']], null, '<logo123@acme.example.test>'),
            ], 'RELATED'),
            self::leaf('IMAGE', 'JPEG', ['NAME' => 'sken-dokladu.jpg'], 'BASE64', 90000, ['INLINE', ['FILENAME' => 'sken-dokladu.jpg']]),
            self::leaf('APPLICATION', 'PDF', ['NAME' => 'invoice-2026-17.pdf'], 'BASE64', 50000, ['ATTACHMENT', ['FILENAME' => 'invoice-2026-17.pdf']]),
        ], 'MIXED');
        $client = $this->connected([
            '/^UID FETCH 2 \(BODYSTRUCTURE\)$/' => self::fetched(2, $names),
            '/^UID FETCH 3 \(BODYSTRUCTURE\)$/' => self::fetched(3, $related),
            '/^UID FETCH 3 \(BODY\.PEEK\[1\.1\.2\]\)$/' => '* 3 FETCH (UID 3 BODY[1.1.2] {'.strlen($html)."}\r\n$html)\r\n{tag} OK done\r\n",
        ]);

        $this->assertSame([null, 'čtvrtletní výkaz č. 3.pdf', 'Příloha s velmi dlouhým názvem – část 2.pdf', 'čtvrtletní výkaz.pdf', 'Účtenka č. 5.pdf', 'Faktura č. 2026-001 – Žluťoučký kůň.pdf'], array_map(fn (MessagePart $part) => $part->filename, $client->structure(2) ?? []), 'RFC 2231 with continuations and windows-1250, RFC 2047 in ISO-8859-2 and UTF-8 (P0 result 7).');

        $parts = $client->structure(3) ?? [];
        $this->assertSame(['1.1.1', '1.1.2', '1.2', '2', '3'], array_map(fn (MessagePart $part) => $part->number, $parts));
        [, $htmlPart, $logo, $photo, $pdf] = $parts;
        $this->assertSame(['image/png', 'inline', 'logo123@acme.example.test', 'logo.png'], [$logo->type, $logo->disposition, $logo->contentId, $logo->filename], 'The Content-ID without its angle brackets (P0-T11).');
        $this->assertSame(['inline', null], [$photo->disposition, $photo->contentId], 'An inline scan without a Content-ID is no logo.');
        $this->assertSame(['attachment', null], [$pdf->disposition, $pdf->contentId]);
        $this->assertSame(['text/html', 'utf-8', 'quoted-printable'], [$htmlPart->type, $htmlPart->charset, $htmlPart->encoding]);

        $this->assertSame(['logo123@acme.example.test', 'bg@acme.example.test'], $client->referencedContentIds(3, $htmlPart, 1024), 'Percent-decoded, entities decoded, without brackets and only once; xcid: is no reference.');
        $client->close();

        $this->assertContains('TAG6 UID FETCH 3 (BODY.PEEK[1.1.2])', $this->servers[0]->received(), 'One BODY.PEEK of the HTML by its number.');
        $this->assertNoMarking();
    }

    public function test_forwarded_messages_nest_to_depth_eleven_and_a_structure_nested_past_the_parser_fails_for_that_message_only(): void
    {
        $nest = function (int $levels): string {
            $body = self::multipart([self::text('plain', 10), self::leaf('APPLICATION', 'PDF', ['NAME' => 'deep.pdf'], 'BASE64', 300, ['ATTACHMENT', []])], 'MIXED');
            for ($level = $levels; $level >= 1; $level--) {
                $body = self::multipart([self::text('plain', 10), self::message(self::envelope('Thu, 19 Abc 2026 10:00:00 +0100', "Level $level", 'Fwd', "level$level", 'example.test', "<level$level@example.test>"), $body, 1000)], 'MIXED');
            }

            return $body;
        };
        $tooDeep = $nest(70);
        $this->assertGreaterThan(2 * ImapEngineClient::MAX_NESTING, substr_count($tooDeep, '('), 'Far past the nesting the parser follows.');
        $answer = "* 1 FETCH (UID 9 BODYSTRUCTURE $tooDeep)\r\n";
        preg_match_all('/\("MESSAGE"/', $answer, $levels, PREG_OFFSET_CAPTURE);
        $this->assertCount(70, $levels[0], 'The last forwarded message opens level 141, past the nesting the parser follows.');
        $cut = $levels[0][69][1] + 1;
        $server = $this->server([
            [['send' => self::GREETING], self::imapSession([
                '/^UID FETCH 7 \(BODYSTRUCTURE\)$/' => self::fetched(7, $nest(11)),
                '/^UID FETCH 8 \(BODYSTRUCTURE\)$/' => "* 1 FETCH (UID 8 BODYSTRUCTURE $tooDeep)\r\n* 3 FETCH (UID 7 FLAGS ())\r\n{tag} OK done\r\n",
            ])],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"], ['read' => true, 'reply' => "{tag} OK [READ-WRITE] selected\r\n"],
                ['read' => true, 'reply' => "* SEARCH 9\r\n{tag} OK searched\r\n"], ['read' => true, 'reply' => substr($answer, 0, $cut)], ['close' => true]],
        ]);
        $client = $this->client();
        $client->connect($this->target($server->port()), 5, microtime(true) + 10);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));

        $parts = $client->structure(7) ?? [];
        $this->assertSame(range(0, 11), array_values(array_unique(array_map(fn (MessagePart $part) => $part->depth, $parts))));
        $deepest = $parts[count($parts) - 1];
        $this->assertSame(['application/pdf', 'deep.pdf', 11, 'level11@example.test'], [$deepest->type, $deepest->filename, $deepest->depth, $deepest->envelope?->fromAddress], 'Eleven forwarded messages are listed; the fetcher refuses what lies deeper than ten (R6).');
        $this->assertSame(['Level 11', null], [$deepest->envelope?->subject, $deepest->envelope?->date], 'A date of the form of RFC 5322 with an unknown month is no date.');
        $tenth = array_values(array_filter($parts, fn (MessagePart $part) => $part->isMessage() && $part->depth === 10));
        $this->assertCount(1, $tenth, 'The forwarded message in depth 10 carries the message of depth 11.');
        $this->assertSame('level11@example.test', $tenth[0]->forwarded?->fromAddress);
        $this->assertSame(str_repeat('2.', 11).'2', $deepest->number);

        $this->assertUnusable('message_too_deep', fn () => $client->structure(8), 'Past MAX_NESTING the structure of this message is left out, not the session.');
        $this->assertSame(['INBOX'], $client->folders(), 'The session goes on after the answer nested too deep.');
        $this->assertCount(24, $client->structure(7) ?? [], 'The next structure is read whole.');
        $client->close();

        $client->connect($this->target($server->port()), 5, microtime(true) + 10);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        $this->assertFailure('server_error', fn () => $client->structure(9), 'The connection ends in the middle of the answer nested too deep.');
        $this->assertNoConnection($client);
    }

    public function test_an_unreadable_structure_fails_for_that_message_only(): void
    {
        $client = $this->connected([
            '/^UID FETCH 2 \(BODYSTRUCTURE\)$/' => "* 2 FETCH (UID 2 BODYSTRUCTURE NIL)\r\n{tag} OK done\r\n",
            '/^UID FETCH 3 \(BODYSTRUCTURE\)$/' => "* 3 FETCH (UID 3 FLAGS ())\r\n{tag} OK done\r\n",
            '/^UID FETCH 4 \(BODYSTRUCTURE\)$/' => self::fetched(4, '("TEXT" "PLAIN" NIL)'),
            '/^UID FETCH 5 \(BODYSTRUCTURE\)$/' => self::fetched(5, self::multipart(['("APPLICATION" "PDF" (("NAME" "x") "y") NIL NIL "BASE64" 10 NIL NIL NIL)'], 'MIXED')),
            '/^UID FETCH 6 \(BODYSTRUCTURE\)$/' => self::fetched(6, '(("TEXT" "PLAIN" NIL NIL NIL "7BIT" 1 1) "MIXED" ("BOUNDARY" "b"))'),
            '/^UID FETCH 7 \(BODYSTRUCTURE\)$/' => self::fetched(7, '((("TEXT" "PLAIN") ("TEXT" "HTML")) "MIXED")'),
            '/^UID FETCH 8 \(BODYSTRUCTURE\)$/' => "{tag} NO [UNAVAILABLE] message damaged\r\n",
            '/^UID FETCH 9 \(BODYSTRUCTURE\)$/' => "{tag} OK nothing\r\n",
            '/^UID FETCH 10 \(BODYSTRUCTURE\)$/' => self::fetched(10, '(NIL "PDF" NIL NIL NIL "BASE64" 10 NIL NIL NIL)'),
        ]);

        foreach ([2 => 'NIL', 3 => 'no BODYSTRUCTURE in the answer', 4 => 'a part without its fields', 5 => 'parameters that are no pairs', 7 => 'parts without fields', 8 => 'NO', 10 => 'a part without a type'] as $uid => $case) {
            $this->assertUnusable('unreadable', fn () => $client->structure($uid), $case);
        }
        $this->assertSame(['1'], array_map(fn (MessagePart $part) => $part->number, $client->structure(6) ?? []), 'A multipart with one child.');
        $this->assertNull($client->structure(9), 'The server no longer has the UID.');
        $this->assertSame(['INBOX'], $client->folders());
        $client->close();
    }

    public function test_a_part_is_read_with_peek_decoded_and_checked_by_its_size_before_and_after_the_download(): void
    {
        $pdf = '%PDF-1.4 '.str_repeat('obsah faktury ', 20);
        $encoded = chunk_split(base64_encode($pdf), 76, "\r\n");
        $text = "Řádek s =\r\nrovnítkem a\r\ndruhý řádek";
        $fetchPart = fn (int $uid, string $number, string $content, int $sequence = 3): string => "* $sequence FETCH (UID $uid BODY[$number] {".strlen($content)."}\r\n$content)\r\n";
        $client = $this->connected([
            '/^UID FETCH 7 \(BODY\.PEEK\[2\]\)$/' => '* 9 FETCH (UID 8 BODY[2] {3}'."\r\nxyz)\r\n".$fetchPart(7, '2', $encoded)."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[2\.3\.2\]\)$/' => $fetchPart(7, '2.3.2', base64_encode('nested'))."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[3\]\)$/' => $fetchPart(7, '3', quoted_printable_encode($text))."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[4\]\)$/' => $fetchPart(7, '4', '')."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[5\]\)$/' => $fetchPart(7, '5', "\r\n")."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[6\]\)$/' => $fetchPart(7, '6', base64_encode(str_repeat('a', 12)))."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[7\]\)$/' => $fetchPart(7, '7', str_repeat('b', 11))."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[8\]\)$/' => $fetchPart(7, '8', "begin 644 x\r\ngarbage\r\n")."{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[9\]\)$/' => "* 3 FETCH (UID 7 BODY[9] NIL)\r\n{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[10\]\)$/' => "* 3 FETCH (UID 7 FLAGS ())\r\n{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[11\]\)$/' => "{tag} NO [UNAVAILABLE] cannot read the part\r\n",
            '/^UID FETCH 8 \(BODY\.PEEK\[2\]\)$/' => "{tag} OK nothing\r\n",
        ]);
        $path = $this->dir.'/'.bin2hex(random_bytes(8));

        $this->assertSame(strlen($pdf), $client->savePart(7, new MessagePart('2', 'application/pdf', encoding: 'BASE64', size: strlen($encoded)), $path, 10000));
        $this->assertSame($pdf, file_get_contents($path), 'Decoded by the library; an answer about another message is ignored.');
        $this->assertSame(6, $client->savePart(7, new MessagePart('2.3.2', 'application/pdf', encoding: 'base64', size: 8, depth: 2), $path, 10000));
        $this->assertSame('nested', file_get_contents($path), 'A part inside a forwarded message by its number.');
        $this->assertSame(strlen($text), $client->savePart(7, new MessagePart('3', 'text/plain', 'utf-8', 'quoted-printable', 100), $path, 10000));
        $this->assertSame($text, file_get_contents($path), 'Quoted-printable decoded, the charset kept as it is.');
        foreach (['4', '5'] as $number) {
            $this->assertSame(0, $client->savePart(7, new MessagePart($number, 'application/pdf', encoding: 'base64'), $path, 10000), 'An empty part is an empty file for FileInspector.');
            $this->assertSame('', file_get_contents($path));
        }
        @unlink($path);

        $this->assertUnusable('too_large', fn () => $client->savePart(7, new MessagePart('12', 'application/pdf', encoding: 'base64', size: MessagePart::encodedLimit('base64', 1000) + 1), $path, 1000), 'Larger than the encoded limit by the structure: nothing is fetched.');
        $this->assertUnusable('too_large', fn () => $client->savePart(7, new MessagePart('6', 'application/pdf', encoding: 'base64', size: 16), $path, 10), 'Decoded larger than the limit.');
        $this->assertUnusable('too_large', fn () => $client->savePart(7, new MessagePart('7', 'application/pdf', encoding: '7bit', size: 5), $path, 10), 'The server sends more than the structure said.');
        $this->assertUnusable('damaged_attachment', fn () => $client->savePart(7, new MessagePart('8', 'application/pdf', encoding: 'x-uuencode', size: 30), $path, 10000));
        $this->assertUnusable('unreadable', fn () => $client->savePart(7, new MessagePart('9', 'application/pdf', encoding: 'base64'), $path, 10000), 'NIL instead of the part.');
        $this->assertUnusable('unreadable', fn () => $client->savePart(7, new MessagePart('10', 'application/pdf', encoding: 'base64'), $path, 10000), 'The answer lacks the part.');
        $this->assertUnusable('unreadable', fn () => $client->savePart(7, new MessagePart('11', 'application/pdf', encoding: 'base64'), $path, 10000), 'The server refused the part.');
        $this->assertUnusable('message_gone', fn () => $client->savePart(8, new MessagePart('2', 'application/pdf', encoding: 'base64'), $path, 10000));
        $this->assertFileDoesNotExist($path, 'A refused part writes no file.');
        $this->assertFailure('storage_unavailable', fn () => $client->savePart(7, new MessagePart('2', 'application/pdf', encoding: 'base64', size: strlen($encoded)), $this->dir.'/missing/'.bin2hex(random_bytes(8)), 10000));
        $this->assertSame(['INBOX'], $client->folders(), 'Every failure of a part keeps the session.');
        $client->close();

        $this->assertSame([], array_filter($this->servers[0]->received(), fn (string $line) => str_contains($line, 'BODY.PEEK[12]')), 'Nothing is fetched for a part larger than the limit by its structure.');
        $this->assertNoMarking();
    }

    public function test_a_large_part_gets_room_in_memory_before_and_after_the_read_and_the_limit_is_never_lowered(): void
    {
        $file = random_bytes(6 * 1024 * 1024);
        $content = base64_encode($file);
        $client = $this->connected([
            '/^UID FETCH 7 \(BODY\.PEEK\[2\]\)$/' => '* 3 FETCH (UID 7 BODY[2] {'.strlen($content)."}\r\n$content)\r\n{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODY\.PEEK\[3\]\)$/' => "* 3 FETCH (UID 7 BODY[3] {4}\r\nYWJj)\r\n{tag} OK done\r\n",
        ]);
        $path = $this->dir.'/'.bin2hex(random_bytes(8));
        $memoryLimit = (string) ini_get('memory_limit');

        try {
            $limit = memory_get_usage(true) + 32 * 1024 * 1024;
            ini_set('memory_limit', (string) $limit);
            $this->assertSame(strlen($file), $client->savePart(7, new MessagePart('2', 'application/pdf', encoding: 'base64', size: strlen($content)), $path, 7 * 1024 * 1024));
            $raised = ini_parse_quantity((string) ini_get('memory_limit'));
            $this->assertGreaterThanOrEqual($limit + 3 * strlen($content) - 32 * 1024 * 1024, $raised, 'Room for the read and three copies in the decoder of the library.');
            $this->assertSame(hash('sha256', $file), hash_file('sha256', $path));
            unset($file, $content);

            $this->assertSame(3, $client->savePart(7, new MessagePart('3', 'application/pdf', encoding: 'base64', size: 4), $path, 1024));
            $this->assertSame($raised, ini_parse_quantity((string) ini_get('memory_limit')), 'A small part never lowers the limit.');
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
        $client->close();
    }

    public function test_the_html_for_the_logo_is_read_only_when_it_fits_and_any_failure_means_no_references(): void
    {
        $html = fn (string $charset, int $size = 100): MessagePart => new MessagePart('1.2', 'text/html', $charset, 'quoted-printable', $size);
        $answer = fn (int $uid, string $content): string => "* 3 FETCH (UID $uid BODY[1.2] {".strlen($content)."}\r\n$content)\r\n{tag} OK done\r\n";
        $client = $this->connected([
            '/^UID FETCH 7 \(BODY\.PEEK\[1\.2\]\)$/' => $answer(7, '<p>text</p>'),
            '/^UID FETCH 8 \(BODY\.PEEK\[1\.2\]\)$/' => $answer(8, '<img src=3D"cid:a@b">=E8=E8=E8'),
            '/^UID FETCH 9 \(BODY\.PEEK\[1\.2\]\)$/' => "{tag} OK nothing\r\n",
            '/^UID FETCH 10 \(BODY\.PEEK\[1\.2\]\)$/' => "{tag} NO cannot\r\n",
            '/^UID FETCH 11 \(BODY\.PEEK\[1\.2\]\)$/' => $answer(11, "begin 644 x\r\ngarbage"),
        ]);

        $this->assertSame([], $client->referencedContentIds(7, $html('utf-8'), 1000), 'HTML without references.');
        $this->assertSame(['a@b'], $client->referencedContentIds(8, $html('windows-1250'), 1000));
        $this->assertSame(['a@b'], $client->referencedContentIds(8, $html('x-nonexistent-charset'), 1000), 'A charset the decoder does not know still gives the references in ASCII.');
        $this->assertNull($client->referencedContentIds(9, $html('utf-8'), 1000), 'The server no longer has the message.');
        $this->assertNull($client->referencedContentIds(10, $html('utf-8'), 1000), 'The server refused the part.');
        $this->assertNull($client->referencedContentIds(11, new MessagePart('1.2', 'text/html', 'utf-8', 'x-uuencode', 100), 1000), 'Content that cannot be decoded.');
        $this->assertNull($client->referencedContentIds(7, $html('utf-8', 2000), 1000), 'HTML larger than the limit is not read (P0-T11).');
        try {
            $client->referencedContentIds(7, new MessagePart('2', 'image/png', encoding: 'base64'), 1000);
            $this->fail('Only HTML refers to Content-IDs.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('text/html', $e->getMessage());
        }
        $this->assertSame(['INBOX'], $client->folders());
        $client->close();

        $fetches = array_values(array_filter($this->servers[0]->received(), fn (string $line) => str_contains($line, 'FETCH')));
        $this->assertCount(6, $fetches, 'Nothing is fetched for HTML over the limit or for a part that is no HTML.');
    }

    public function test_the_folder_of_the_action_move_is_the_choice_of_the_administrator_or_the_default_with_one_retry_below_inbox(): void
    {
        $slash = "* LIST (\\Noselect) \"/\" \"\"\r\n{tag} OK done\r\n";
        $dot = "* LIST (\\Noselect) \".\" \"\"\r\n{tag} OK done\r\n";
        $listed = fn (string $delimiter, string ...$names): string => implode('', array_map(fn (string $name) => "* LIST () \"$delimiter\" \"$name\"\r\n", ['INBOX', ...$names]))."{tag} OK done\r\n";
        $server = $this->server([
            [['send' => self::GREETING], self::imapSession(['/^LIST "" ""$/' => $slash, '/^LIST "" "\*"$/' => $listed('/', 'Faktury', 'Contexico/Processed')])],
            [['send' => self::GREETING], self::imapSession(['/^LIST "" ""$/' => $dot, '/^LIST "" "\*"$/' => $listed('.', 'inbox.Contexico.Processed')])],
            [['send' => self::GREETING], self::imapSession(['/^LIST "" ""$/' => $dot, '/^LIST "" "\*"$/' => $listed('.'), '/^CREATE "Contexico\.Processed"$/' => "{tag} NO [CANNOT] only below INBOX\r\n", '/^CREATE "INBOX\.Contexico\.Processed"$/' => "{tag} OK created\r\n"])],
            [['send' => self::GREETING], self::imapSession(['/^LIST "" ""$/' => $slash, '/^LIST "" "\*"$/' => $listed('/'), '/^CREATE "Contexico\/Processed"$/' => "{tag} OK created\r\n", '/^CREATE "Archiv"$/' => "{tag} NO [NOPERM] not allowed\r\n"])],
            [['send' => self::GREETING], self::imapSession(['/^LIST "" ""$/' => "* LIST () NIL \"\"\r\n{tag} OK done\r\n", '/^LIST "" "\*"$/' => $listed('/'), '/^CREATE "Contexico\.Processed"$/' => "{tag} NO no\r\n", '/^CREATE "INBOX\.Contexico\.Processed"$/' => "{tag} NO no\r\n"])],
            [['send' => self::GREETING], self::imapSession(['/^LIST "" ""$/' => $slash, '/^LIST "" "\*"$/' => $listed('/'), '/^CREATE /' => "{tag} BAD broken\r\n"])],
        ]);
        $client = $this->client();
        $open = function () use ($client, $server): void {
            $client->connect($this->target($server->port()), 5, microtime(true) + 10);
            $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        };

        $client->connect($this->target($server->port()), 5, microtime(true) + 10);
        try {
            $client->processedFolder(null);
            $this->fail('The folder of the action needs the watched folder.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('No folder is selected', $e->getMessage());
        }
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        $this->assertSame('Contexico/Processed', $client->processedFolder(null), 'The default the server lists.');
        $this->assertSame('Faktury', $client->processedFolder('Faktury'), 'The listed choice of the administrator.');
        $this->assertFailure('invalid_folder', fn () => $client->processedFolder('inbox'), 'Never the watched folder.');
        $this->assertFailure('invalid_folder', fn () => $client->processedFolder("a\r\nb"));
        $client->close();

        $open();
        $this->assertSame('inbox.Contexico.Processed', $client->processedFolder(null), 'The default found below INBOX by the next run, as the server spells it.');
        $client->close();

        $open();
        $this->assertSame('INBOX.Contexico.Processed', $client->processedFolder(null), 'A refused CREATE of the default is tried once below INBOX (P0-R3).');
        $client->close();

        $open();
        $this->assertSame('Contexico/Processed', $client->processedFolder(null), 'The default is created when missing.');
        $this->assertFailure('action_failed', fn () => $client->processedFolder('Archiv'), 'The choice of the administrator is created once and never renamed.');
        $client->close();

        $open();
        $this->assertFailure('action_failed', fn () => $client->processedFolder(null), 'Both names refused; without a delimiter the default joins with a dot.');
        $client->close();

        $open();
        $this->assertFailure('invalid_folder', fn () => $client->processedFolder(null), 'A rejected CREATE (BAD) fails only the action and is not retried.');
        $this->assertSame(['INBOX'], $client->folders(), 'The session goes on.');
        $client->close();

        $creates = array_values(array_filter($server->received(), fn (string $line) => str_contains($line, 'CREATE')));
        $this->assertSame([
            'TAG6 CREATE "Contexico.Processed"', 'TAG7 CREATE "INBOX.Contexico.Processed"',
            'TAG6 CREATE "Contexico/Processed"', 'TAG8 CREATE "Archiv"',
            'TAG6 CREATE "Contexico.Processed"', 'TAG7 CREATE "INBOX.Contexico.Processed"',
            'TAG6 CREATE "Contexico/Processed"',
        ], $creates);
    }

    public function test_a_select_whose_uidvalidity_differs_from_the_status_of_this_session_selects_nothing(): void
    {
        $client = $this->connected([
            '/^STATUS "INBOX"/' => "* STATUS \"INBOX\" (UIDNEXT 9 UIDVALIDITY 5)\r\n{tag} OK status\r\n",
            '/^SELECT "INBOX"/' => "* OK [UIDVALIDITY 6] renumbered\r\n{tag} OK [READ-WRITE] selected\r\n",
            '/^STATUS "Archiv"/' => "* STATUS \"Archiv\" (UIDNEXT 3 UIDVALIDITY 4)\r\n{tag} OK status\r\n",
            '/^SELECT "Archiv"/' => "* 2 EXISTS\r\n* OK [UIDVALIDITY 4] ok\r\n{tag} OK [READ-WRITE] selected\r\n",
            '/^UID SEARCH SINCE/' => "* SEARCH 2 1\r\n{tag} OK searched\r\n",
        ], select: false);

        $this->assertSame(['uidvalidity' => 5, 'uidnext' => 9], $client->status('INBOX'));
        $this->assertFailure('server_error', fn () => $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19')), 'The server renumbered the folder between STATUS and SELECT (T8).');
        try {
            $client->size(1);
            $this->fail('Nothing is selected after the mismatch.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('No folder is selected', $e->getMessage());
        }
        $this->assertSame(['uidvalidity' => 4, 'uidnext' => 3], $client->status('Archiv'));
        $this->assertSame([1, 2], $client->uidsSince('Archiv', CarbonImmutable::parse('2026-11-19')));
        $this->assertUnusable('unreadable', fn () => $client->size(1), 'A refused FETCH of the size concerns this message only.');
        $client->close();
    }

    public function test_an_action_the_server_rejects_fails_only_that_action_and_the_session_goes_on(): void
    {
        $client = $this->connected([
            '/^UID MOVE 7 /' => "{tag} BAD command unknown\r\n",
            '/^UID STORE 7 /' => "{tag} BAD invalid arguments\r\n",
            '/^CREATE "Archiv"$/' => "{tag} BAD invalid mailbox name\r\n",
            '/^UID MOVE 8 "Contexico\/Processed"$/' => "* OK [COPYUID 1 8 1] moved\r\n* 2 EXPUNGE\r\n{tag} OK moved\r\n",
        ]);

        $this->assertFailure('action_failed', fn () => $client->move(7, 'Contexico/Processed'), 'A rejected UID MOVE (BAD) is the failure of this action: every run would otherwise end at it before any new message (T8).');
        $this->assertFailure('action_failed', fn () => $client->markSeen(7));
        $this->assertFailure('invalid_folder', fn () => $client->createFolder('Archiv'), 'A rejected CREATE is a name the server does not take.');
        $client->move(8, 'Contexico/Processed');
        $this->assertSame(['INBOX'], $client->folders(), 'The session goes on after every rejected action.');
        $client->close();

        $this->assertSame(['TAG4 CAPABILITY', 'TAG5 UID MOVE 7 "Contexico/Processed"', 'TAG6 UID STORE 7 +FLAGS.SILENT (\\Seen)', 'TAG7 CREATE "Archiv"', 'TAG8 UID MOVE 8 "Contexico/Processed"', 'TAG9 LIST "" "*"', 'TAG10 LOGOUT'], array_slice($this->servers[0]->received(), 3));
    }

    public function test_a_chosen_folder_the_server_lists_in_another_case_is_kept_as_typed_and_never_the_watched_one(): void
    {
        $listed = "* LIST () \"/\" \"INBOX\"\r\n* LIST () \"/\" \"Archiv\"\r\n* LIST () \"/\" \"Faktury\"\r\n* LIST () \"/\" \"Zpracov&AOE-no\"\r\n{tag} OK done\r\n";
        $server = $this->server([
            [['send' => self::GREETING], self::imapSession(['/^LIST "" "\*"$/' => $listed, '/^CREATE "archiv"$/' => "{tag} NO [ALREADYEXISTS] Mailbox exists\r\n", '/^CREATE "ZPRACOV&AME-NO"$/' => "{tag} NO [ALREADYEXISTS] Mailbox exists\r\n", '/^CREATE "Jine"$/' => "{tag} NO [NOPERM] not allowed\r\n"])],
            [['send' => self::GREETING], self::imapSession(['/^LIST "" "\*"$/' => $listed, '/^SELECT "Faktury"$/' => "* OK [UIDVALIDITY 3] ok\r\n{tag} OK [READ-WRITE] selected\r\n", '/^CREATE "FAKTURY"$/' => "{tag} NO [ALREADYEXISTS] Mailbox exists\r\n"])],
        ]);
        $client = $this->client();
        $client->connect($this->target($server->port()), 5, microtime(true) + 10);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));

        $this->assertSame('archiv', $client->processedFolder('archiv'), 'A server that compares names without case refuses to create its Archiv again: the choice stays as typed and is never renamed (P0-R3).');
        $this->assertSame('ZPRACOVÁNO', $client->processedFolder('ZPRACOVÁNO'), 'Also with letters outside ASCII.');
        $this->assertFailure('action_failed', fn () => $client->processedFolder('Jine'), 'A refusal without such a folder stays the failure of the action.');
        $client->close();

        $client->connect($this->target($server->port()), 5, microtime(true) + 10);
        $client->uidsSince('Faktury', CarbonImmutable::parse('2026-11-19'));
        $this->assertFailure('invalid_folder', fn () => $client->processedFolder('FAKTURY'), 'The watched folder in another case is never the target: the moved message would come back at every run (P0-T14).');
        $client->close();

        $commands = implode("\n", [...$this->servers[0]->received()]);
        $this->assertSame(1, substr_count($commands, 'CREATE "archiv"'), 'Created once, never under another name.');
        $this->assertDoesNotMatchRegularExpression('/CREATE "Archiv"|MOVE|RENAME/', $commands);
    }

    public function test_a_broken_connection_while_the_html_is_read_is_the_failure_of_the_run_never_an_html_without_references(): void
    {
        $session = fn (array $end): array => [
            ['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"],
            ['read' => true, 'reply' => "* OK [UIDVALIDITY 1] ok\r\n{tag} OK [READ-WRITE] selected\r\n"], ['read' => true, 'reply' => "* SEARCH 7\r\n{tag} OK searched\r\n"],
            ['read' => true, 'reply' => "* 3 FETCH (UID 7 BODY[1.2] {200}\r\n<p><img src=\"cid:logo"], $end,
        ];
        $server = $this->server([$session(['sleep' => 5]), $session(['close' => true])]);
        $html = new MessagePart('1.2', 'text/html', 'utf-8', '7bit', 200);
        $client = $this->client();

        $client->connect($this->target($server->port()), 5, microtime(true) + 2.5);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        $this->assertFailure('timeout', fn () => $client->referencedContentIds(7, $html, 1000), 'The end of the deadline is no HTML without references: the logo would become an item of Příchozí.');
        $this->assertNoConnection($client);

        $client->connect($this->target($server->port()), 5, microtime(true) + 10);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        $this->assertFailure('server_error', fn () => $client->referencedContentIds(7, $html, 1000), 'A connection cut in the middle of the HTML.');
        $this->assertNoConnection($client);
    }

    public function test_a_part_is_decoded_into_its_file_without_a_temporary_file_of_the_system(): void
    {
        $file = random_bytes(3 * 1024 * 1024);
        file_put_contents($this->dir.'/raw', chunk_split(base64_encode($file), 76, "\r\n"));
        $missing = $this->dir.'/no-system-temp-dir';
        $code = 'require $argv[1]; echo App\MailImport\ImapEngineClient::decodeInto("base64", (string) file_get_contents($argv[2]), $argv[3], 4 * 1024 * 1024);';

        $process = proc_open([PHP_BINARY, '-d', 'sys_temp_dir='.$missing, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $code, base_path('vendor/autoload.php'), $this->dir.'/raw', $this->dir.'/decoded'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);

        $this->assertSame('', $errors, 'Not even a warning about a temporary file: the parser of the library keeps a decoded part over 2 MB in one of the system, which a killed run would leave behind outside temp_dir (T7).');
        $this->assertSame((string) strlen($file), $output);
        $this->assertSame(hash('sha256', $file), hash_file('sha256', $this->dir.'/decoded'));
        $this->assertDirectoryDoesNotExist($missing);

        $html = '<p>'.str_repeat('Faktura za služby. ', 200_000).'</p><img src="cid:logo@acme.example">';
        file_put_contents($this->dir.'/html', quoted_printable_encode($html));
        $code = 'require $argv[1]; echo json_encode(App\MailImport\ImapEngineClient::contentIdsIn(new App\MailImport\MessagePart("1.2", "text/html", "windows-1250", "quoted-printable", 100), (string) file_get_contents($argv[2])));';
        $process = proc_open([PHP_BINARY, '-d', 'sys_temp_dir='.$missing, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $code, base_path('vendor/autoload.php'), $this->dir.'/html'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame(['', '["logo@acme.example"]'], [$errors, $output], 'The HTML of more than 2 MB (P0-T11) is decoded and converted from its charset in memory as well.');
        $this->assertDirectoryDoesNotExist($missing);

        $full = new class
        {
            /** @var resource|null */
            public $context;

            public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
            {
                return true;
            }

            public function stream_write(string $data): int
            {
                return 0;
            }
        };
        stream_wrapper_register('contexico-full', $full::class);
        try {
            $this->assertFailure('storage_unavailable', fn () => ImapEngineClient::decodeInto('base64', base64_encode('%PDF-1.4'), 'contexico-full://part', 100), 'A disk that takes no byte.');
        } finally {
            stream_wrapper_unregister('contexico-full');
        }
    }

    /**
     * The usual answers of a logged-in session; $rules come first.
     *
     * @param  array<string, string>  $rules
     * @return array{serve: array<string, string>}
     */
    private static function imapSession(array $rules = []): array
    {
        return ['serve' => $rules + [
            '/^LOGIN /i' => "{tag} OK logged in\r\n",
            '/^CAPABILITY/i' => "* CAPABILITY IMAP4rev1 MOVE UIDPLUS\r\n{tag} OK done\r\n",
            '/^LIST "" "\*"$/' => "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n{tag} OK done\r\n",
            '/^SELECT "INBOX"$/' => "* OK [UIDVALIDITY 1700000000] ok\r\n{tag} OK [READ-WRITE] selected\r\n",
            '/^UID SEARCH SINCE 19-Nov-2026$/' => "* SEARCH 7\r\n{tag} OK searched\r\n",
            '/^UID FETCH \d+ \(RFC822\.SIZE\)$/' => "{tag} NO [UNAVAILABLE] cannot\r\n",
        ]];
    }

    /**
     * The answer to UID FETCH (BODYSTRUCTURE) about $uid.
     */
    private static function fetched(int $uid, string $structure): string
    {
        return "* 1 FETCH (UID $uid BODYSTRUCTURE $structure)\r\n{tag} OK done\r\n";
    }

    /**
     * A part of a BODYSTRUCTURE that is no text and no message (RFC 3501 body-type-basic).
     *
     * @param  array<string, string>  $parameters
     * @param  array{0: string, 1: array<string, string>}|null  $disposition
     */
    private static function leaf(string $type, string $subtype, array $parameters, string $encoding, int $size, ?array $disposition = null, ?int $lines = null, ?string $id = null): string
    {
        return sprintf('("%s" "%s" %s %s NIL "%s" %d%s NIL %s NIL NIL)', $type, $subtype, self::parameters($parameters), $id === null ? 'NIL' : self::quoted($id), $encoding, $size, $lines === null ? '' : ' '.$lines, $disposition === null ? 'NIL' : '("'.$disposition[0].'" '.self::parameters($disposition[1]).')');
    }

    /**
     * A part text/<subtype> in UTF-8 without a name (the body of a message).
     */
    private static function text(string $subtype, int $size): string
    {
        return sprintf('("TEXT" "%s" ("CHARSET" "UTF-8") NIL NIL "7BIT" %d 1 NIL NIL NIL NIL)', strtoupper($subtype), $size);
    }

    /**
     * A forwarded message (message/rfc822) with its ENVELOPE and the body it carries.
     *
     * @param  array{0: string, 1: array<string, string>}|null  $disposition
     */
    private static function message(string $envelope, string $body, int $size, ?array $disposition = null): string
    {
        return sprintf('("MESSAGE" "RFC822" NIL NIL NIL "7BIT" %d %s %s 20 NIL %s NIL NIL)', $size, $envelope, $body, $disposition === null ? 'NIL' : '("'.$disposition[0].'" '.self::parameters($disposition[1]).')');
    }

    /**
     * A multipart of the given parts.
     *
     * @param  list<string>  $parts
     */
    private static function multipart(array $parts, string $subtype): string
    {
        return '('.implode('', $parts).' "'.$subtype.'" ("BOUNDARY" "b-'.strtolower($subtype).'") NIL NIL NIL)';
    }

    /**
     * An ENVELOPE with one sender; $name is NIL or a quoted name, $messageId null for NIL.
     */
    private static function envelope(string $date, string $subject, string $name, string $mailbox, string $host, ?string $messageId, string $from = ''): string
    {
        $address = '(('.($name === 'NIL' ? 'NIL' : self::quoted($name)).' NIL '.self::quoted($mailbox).' '.self::quoted($host).'))';

        return sprintf('(%s %s %s %s NIL ((NIL NIL "faktury" "example.test")) NIL NIL NIL %s)', self::quoted($date), self::quoted($subject), $from === 'NIL' ? 'NIL' : $address, $address, $messageId === null ? 'NIL' : self::quoted($messageId));
    }

    /**
     * A list of parameters, NIL without any.
     *
     * @param  array<string, string>  $parameters
     */
    private static function parameters(array $parameters): string
    {
        if ($parameters === []) {
            return 'NIL';
        }

        return '('.implode(' ', array_map(fn (string $name, string $value) => '"'.$name.'" '.self::quoted($value), array_keys($parameters), $parameters)).')';
    }

    /**
     * An IMAP quoted string.
     */
    private static function quoted(string $value): string
    {
        return '"'.addcslashes($value, '"\\').'"';
    }

    /**
     * Starts a scripted server that tearDown() stops.
     *
     * @param  list<list<array<string, mixed>>>  $connections
     */
    private function server(array $connections): ScriptedImapServer
    {
        $server = ScriptedImapServer::start($connections);
        $this->servers[] = $server;

        return $server;
    }

    /**
     * A client logged in to a scripted server of one connection that answers $rules, with INBOX selected.
     *
     * @param  array<string, string>  $rules
     */
    private function connected(array $rules, bool $select = true): ImapEngineClient
    {
        $server = $this->server([[['send' => self::GREETING], self::imapSession($rules)]]);
        $client = $this->client();
        $client->connect($this->target($server->port()), 5, microtime(true) + 20);
        if ($select) {
            $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        }

        return $client;
    }

    /**
     * The real adapter; every name resolves to this machine.
     */
    private function client(): ImapEngineClient
    {
        return new ImapEngineClient(new AddressGuard(fn (string $host): array => ['127.0.0.1']));
    }

    /**
     * An unencrypted target on the scripted server of this machine.
     */
    private function target(int $port): MailboxTarget
    {
        return new MailboxTarget('mail.example.test', $port, 'none', true, 'probe@example.test', 'Tajne-heslo-123');
    }

    /**
     * Asserts that $call fails for one message with the MessageUnusable $code.
     */
    private function assertUnusable(string $code, callable $call, string $message = ''): void
    {
        try {
            $call();
            $this->fail("Expected the failure $code of one message. $message");
        } catch (MessageUnusable $e) {
            $this->assertSame($code, $e->error, $message);
            $this->assertSame($code, $e->getMessage(), 'The message is only the code.');
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * Asserts that $call fails with the MailboxException $code.
     */
    private function assertFailure(string $code, callable $call, string $message = ''): void
    {
        try {
            $call();
            $this->fail("Expected the failure $code. $message");
        } catch (MailboxException $e) {
            $this->assertSame($code, $e->error, $message);
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * Asserts that the client has no open connection.
     */
    private function assertNoConnection(ImapEngineClient $client): void
    {
        try {
            $client->folders();
            $this->fail('The client still has a connection.');
        } catch (LogicException $e) {
            $this->assertSame('The mailbox is not connected.', $e->getMessage());
        }
    }

    /**
     * Asserts that no server of the test got a command that marks, copies, moves or reads without PEEK.
     */
    private function assertNoMarking(): void
    {
        foreach ($this->servers as $server) {
            $commands = implode("\n", $server->received());
            $this->assertDoesNotMatchRegularExpression('/STORE|COPY|MOVE|EXPUNGE|\bBODY\[|RFC822(?!\.SIZE)/i', $commands, 'Reading never sets \Seen: only BODY.PEEK (T4, P0-T12).');
        }
    }
}
