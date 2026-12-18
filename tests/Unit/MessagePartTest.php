<?php

namespace Tests\Unit;

use App\MailImport\MessageHeaders;
use App\MailImport\MessagePart;
use App\MailImport\MessageUnusable;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The description of one message and of its parts as the adapter hands them to the fetcher (milestone 30, T4, T7,
 * P0-T10, P0-T16): values from a server are cleaned, only RFC 3501 part numbers exist, and the size of a part is
 * judged by its encoded size before anything is downloaded.
 */
class MessagePartTest extends TestCase
{
    public function test_only_rfc3501_part_numbers_exist(): void
    {
        foreach (['1', '2.3.2', '10.1', str_repeat('2.', 100).'1'] as $valid) {
            $this->assertSame($valid, (new MessagePart($valid, 'application/pdf'))->number);
        }
        foreach (['', '0', '1.0', '01', '1..2', '1.2.', '.1', 'a', '1 2', "1\r\n", '2]', 'HEADER', '1234567890'] as $invalid) {
            try {
                new MessagePart($invalid, 'application/pdf');
                $this->fail('A part number of RFC 3501 only: '.json_encode($invalid));
            } catch (InvalidArgumentException $e) {
                $this->assertSame('A part number of RFC 3501 has only digits and dots.', $e->getMessage());
            }
        }
    }

    public function test_the_values_of_a_server_are_cleaned(): void
    {
        $part = new MessagePart('2', 'Application/PDF', 'UTF-8', 'BASE64', -5, 'ATTACHMENT', "Faktura\r\n\t2026.pdf", ' <logo@acme.example> ');
        $this->assertSame(['application/pdf', 'UTF-8', 'base64', 0, 'attachment', 'Faktura 2026.pdf', 'logo@acme.example'], [$part->type, $part->charset, $part->encoding, $part->size, $part->disposition, $part->filename, $part->contentId]);

        $odd = new MessagePart('3', 'garbage', 'utf-8"; name=x', 'bad encoding', 10, 'form-data', " \x01 ", '<>');
        $this->assertSame([MessagePart::UNKNOWN_TYPE, null, null, null, null, null], [$odd->type, $odd->charset, $odd->encoding, $odd->disposition, $odd->filename, $odd->contentId]);
        $this->assertSame([MessagePart::UNKNOWN_TYPE, 'n?zev.pdf', 'a@b'], [(new MessagePart('4', "text/pl\r\nain"))->type, (new MessagePart('4', 'image/png', filename: "n\xE1zev.pdf"))->filename, (new MessagePart('4', 'image/png', contentId: "<a\r\n@b>"))->contentId]);
        $this->assertSame('a@b', (new MessagePart('5', 'image/png', contentId: 'a@b'))->contentId, 'A Content-ID without brackets stays.');

        $this->assertTrue((new MessagePart('2', 'message/rfc822'))->isMessage());
        $this->assertTrue((new MessagePart('2', 'MESSAGE/GLOBAL'))->isMessage(), 'A forwarded message with UTF-8 headers (RFC 6532).');
        $this->assertFalse((new MessagePart('2', 'message/delivery-status'))->isMessage());
    }

    public function test_the_size_before_a_download_is_judged_by_the_encoded_size_of_the_limit(): void
    {
        $limit = 20 * 1024 * 1024;
        $file = 20 * 1024 * 1024 - 1;
        $base64 = strlen(chunk_split(str_repeat('A', intdiv($file + 2, 3) * 4), 76, "\r\n"));
        $this->assertTrue((new MessagePart('2', 'application/pdf', encoding: 'base64', size: $base64))->mayFit($limit), 'A file just below 20 MiB in base64 (about 27 MiB) passes (T7).');
        $this->assertTrue((new MessagePart('2', 'application/pdf', encoding: 'base64', size: MessagePart::encodedLimit('base64', $limit)))->mayFit($limit));
        $this->assertFalse((new MessagePart('2', 'application/pdf', encoding: 'base64', size: MessagePart::encodedLimit('base64', $limit) + 1))->mayFit($limit), 'Past the encoded size of the limit nothing is downloaded.');
        $this->assertFalse((new MessagePart('2', 'application/pdf', encoding: 'base64', size: (int) ($limit * 1.1 * 4 / 3)))->mayFit($limit), 'A file 10 % over the limit.');

        $this->assertSame(28835842, MessagePart::encodedLimit('base64', $limit), 'Four characters for three bytes and a line break after every 64 characters.');
        $this->assertSame([0, 0, 6, 10, 10, 0], [MessagePart::encodedLimit('base64', 0), MessagePart::encodedLimit('base64', -3), MessagePart::encodedLimit('base64', 1), MessagePart::encodedLimit('quoted-printable', 10), MessagePart::encodedLimit(null, 10), MessagePart::encodedLimit('7bit', -1)]);
        $this->assertTrue((new MessagePart('3', 'text/plain', encoding: '7bit', size: 10))->mayFit(10));
        $this->assertFalse((new MessagePart('3', 'text/plain', encoding: 'quoted-printable', size: 11))->mayFit(10), 'Every other encoding as it is (T7).');
    }

    public function test_headers_are_one_line_texts_that_fit_the_columns_and_a_normalised_message_id(): void
    {
        $headers = new MessageHeaders(" invoices@acme.example\r\n", "Acme\u{2028}Invoices\x00", str_repeat('ř', 600)."\n", new DateTimeImmutable('2026-11-25 09:30:00+01:00'), "\r\n <inv 1@acme.example>\t", new DateTimeImmutable('2026-11-26 10:15:00+01:00'));

        $this->assertSame('invoices@acme.example', $headers->fromAddress);
        $this->assertSame('Acme Invoices', $headers->fromName, 'Line separators and control characters become one space (H9).');
        $this->assertSame(str_repeat('ř', MessageHeaders::SUBJECT_MAX), $headers->subject, 'Cut to the column mail_subject.');
        $this->assertSame('inv1@acme.example', $headers->messageId, 'Without the angle brackets and white space (P0-T16).');
        $this->assertSame(hash('sha256', 'inv1@acme.example'), $headers->messageIdHash());
        $this->assertInstanceOf(CarbonImmutable::class, $headers->date);
        $this->assertSame('2026-11-26T10:15:00+01:00', $headers->receivedAt?->toIso8601String());

        $empty = new MessageHeaders(" \r\n", null, "\x7F", null, '<>');
        $this->assertSame([null, null, null, null, null, null, null], [$empty->fromAddress, $empty->fromName, $empty->subject, $empty->date, $empty->messageId, $empty->messageIdHash(), $empty->receivedAt]);
        $this->assertSame('<half', (new MessageHeaders(null, null, null, null, '<half'))->messageId, 'Only a pair of brackets is taken away.');
        $this->assertSame('na?e', MessageHeaders::line("na\xE8e", 10), 'Valid UTF-8.');
        $this->assertSame(str_repeat('x', MessageHeaders::ADDRESS_MAX), (new MessageHeaders(str_repeat('x', 400), str_repeat('y', 300), null, null, null))->fromAddress);
        $this->assertSame(MessageHeaders::NAME_MAX, mb_strlen((string) (new MessageHeaders(null, str_repeat('y', 300), null, null, null))->fromName));
    }

    public function test_the_codes_of_a_failed_message_are_values_of_inbox_errors(): void
    {
        $this->assertSame(['message_too_deep', 'unreadable', 'too_large', 'damaged_attachment', 'message_gone'], MessageUnusable::CODES);
        $failure = new MessageUnusable(MessageUnusable::GONE);
        $this->assertSame(['message_gone', 'message_gone', null], [$failure->error, $failure->getMessage(), $failure->getPrevious()]);
    }
}
