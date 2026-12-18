<?php

namespace Tests\Unit;

use App\Enums\InboxError;
use App\MailImport\MessageHeaders;
use App\MailImport\MessagePart;
use App\MailImport\MessagePlan;
use App\MailImport\PlannedItem;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Which items one message gives, decided from its structure before anything is downloaded (milestone 30, R5, R6, T7,
 * P0-T10, P0-T11, refinements 7 and 15): attachments by name or disposition, a logo in the signature only when the HTML
 * of the same message refers to it, silent invitations, signatures and business cards, forwarded messages to depth 10,
 * at most 20 attachments, names decoded and sanitised.
 */
class MessagePlanTest extends TestCase
{
    private const DEPTH = 10;

    public function test_two_pdfs_and_a_logo_the_html_refers_to_give_two_attachments(): void
    {
        $parts = [
            new MessagePart('1.1.1', 'text/plain', 'utf-8', '7bit', 100),
            new MessagePart('1.1.2', 'text/html', 'utf-8', 'quoted-printable', 300),
            new MessagePart('1.2', 'image/png', encoding: 'base64', size: 900, disposition: 'inline', filename: 'logo.png', contentId: 'logo@acme.example'),
            new MessagePart('2', 'application/pdf', encoding: 'base64', size: 4000, disposition: 'attachment', filename: 'faktura-1.pdf'),
            new MessagePart('3', 'application/pdf', encoding: 'base64', size: 4000, disposition: 'attachment', filename: 'faktura-2.pdf'),
        ];

        $this->assertSame(['1.1.2'], array_map(fn (MessagePart $part) => $part->number, MessagePlan::htmlToRead($parts, self::DEPTH)), 'The HTML is read only because an inline part with a Content-ID would otherwise be an attachment.');
        $plan = MessagePlan::forParts($this->headers(), $parts, ['' => ['logo@acme.example']], 20, self::DEPTH);
        $this->assertSame([['2', 'faktura-1.pdf', null], ['3', 'faktura-2.pdf', null]], $this->summary($plan));

        $unread = MessagePlan::forParts($this->headers(), $parts, ['' => null], 20, self::DEPTH);
        $this->assertSame(['1.2', '2', '3'], array_column($this->summary($unread), 0), 'An HTML that could not be read leaves every inline part an attachment.');
        $other = MessagePlan::forParts($this->headers(), $parts, ['' => ['jine@acme.example']], 20, self::DEPTH);
        $this->assertSame(['1.2', '2', '3'], array_column($this->summary($other), 0), 'A logo nobody refers to is an attachment.');
        $this->assertSame(['1.2', '2', '3'], array_column($this->summary(MessagePlan::forParts($this->headers(), $parts, [], 20, self::DEPTH)), 0));

        $scan = [new MessagePart('1', 'text/html', 'utf-8', '7bit', 50), new MessagePart('2', 'image/jpeg', encoding: 'base64', size: 900, disposition: 'inline', filename: 'sken.jpg')];
        $this->assertSame([], MessagePlan::htmlToRead($scan, self::DEPTH), 'An inline scan without a Content-ID needs no HTML.');
        $this->assertSame([['2', 'sken.jpg', null]], $this->summary(MessagePlan::forParts($this->headers(), $scan, [], 20, self::DEPTH)), 'An inline scan without a Content-ID is an attachment (P0-T11).');

        $explicit = [new MessagePart('1', 'text/html', 'utf-8', '7bit', 50), new MessagePart('2', 'image/png', encoding: 'base64', size: 9, disposition: 'attachment', filename: 'logo.png', contentId: 'logo@acme.example')];
        $this->assertSame([], MessagePlan::htmlToRead($explicit, self::DEPTH));
        $this->assertSame(['2'], array_column($this->summary(MessagePlan::forParts($this->headers(), $explicit, ['' => ['logo@acme.example']], 20, self::DEPTH)), 0), 'A part marked as attachment stays an attachment even when the HTML shows it.');
    }

    public function test_invitations_signatures_business_cards_bodies_and_forwarded_messages_give_no_item(): void
    {
        $parts = [
            new MessagePart('1', 'text/plain', 'utf-8', '7bit', 100),
            new MessagePart('2', 'text/html', 'utf-8', '7bit', 100),
            new MessagePart('3', 'text/calendar', 'utf-8', '7bit', 100, 'attachment', 'invite.ics'),
            new MessagePart('4', 'application/ics', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'pozvanka.ics'),
            new MessagePart('5', 'application/pkcs7-signature', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'smime.p7s'),
            new MessagePart('6', 'application/x-pkcs7-signature', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'podpis.p7s'),
            new MessagePart('7', 'application/pgp-signature', encoding: '7bit', size: 100, filename: 'signature.asc'),
            new MessagePart('8', 'application/octet-stream', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'SMIME.P7S'),
            new MessagePart('9', 'text/vcard', 'utf-8', '7bit', 100, 'attachment', 'jan.vcf'),
            new MessagePart('10', 'text/x-vcard', 'utf-8', '7bit', 100, 'attachment', 'jan.vcf'),
            new MessagePart('11', 'text/x-amp-html', 'utf-8', '7bit', 100),
            new MessagePart('12', 'message/rfc822', size: 100, disposition: 'attachment', filename: 'preposlano.eml'),
        ];

        $this->assertTrue(MessagePlan::forParts($this->headers(), $parts, [], 20, self::DEPTH)->isEmpty());
        $this->assertSame([], MessagePlan::htmlToRead($parts, self::DEPTH));
    }

    public function test_a_part_with_a_name_or_the_disposition_attachment_is_an_attachment_and_an_encrypted_message_always(): void
    {
        $parts = [
            new MessagePart('1', 'text/plain', 'utf-8', '7bit', 100),
            new MessagePart('2', 'application/pdf', encoding: 'base64', size: 100, filename: 'jen-jmeno.pdf'),
            new MessagePart('3', 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment'),
            new MessagePart('4', 'text/plain', 'utf-8', '7bit', 100, 'attachment'),
            new MessagePart('5', 'application/x-unknown', encoding: 'base64', size: 100, disposition: 'attachment'),
            new MessagePart('6', 'image/png', encoding: 'base64', size: 100, disposition: 'inline'),
            new MessagePart('7', 'text/plain', 'utf-8', '7bit', 100, 'inline', 'poznamky.txt'),
            new MessagePart('8', 'application/zip', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'faktury.zip'),
        ];

        $this->assertSame([['2', 'jen-jmeno.pdf', null], ['3', 'priloha-2.pdf', null], ['4', 'priloha-3.txt', null], ['5', 'priloha-4', null], ['7', 'poznamky.txt', null], ['8', 'faktury.zip', null]], $this->summary(MessagePlan::forParts($this->headers(), $parts, [], 20, self::DEPTH)), 'An inline part without a name is no attachment; a ZIP is one, and its checks refuse it.');

        $encrypted = MessagePlan::forParts($this->headers(), [new MessagePart('1', 'application/pkcs7-mime', encoding: 'base64', size: 100)], [], 20, self::DEPTH);
        $this->assertSame([['1', 'priloha-1', null]], $this->summary($encrypted), 'An encrypted message is an attachment the checks refuse as unsupported_type (T7).');
    }

    public function test_names_are_decoded_already_and_sanitised_like_every_file_name(): void
    {
        $parts = [
            new MessagePart('2', 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'Faktura č. 1/2026.pdf'),
            new MessagePart('3', 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: '..\\..\\etc\\passwd.pdf'),
            new MessagePart('4', 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: str_repeat('ř', 300).'.pdf'),
            new MessagePart('5', 'image/jpeg', encoding: 'base64', size: 100, disposition: 'attachment'),
        ];

        $names = array_column($this->summary(MessagePlan::forParts($this->headers(), $parts, [], 20, self::DEPTH)), 1);
        $this->assertSame(['2026.pdf', 'passwd.pdf', str_repeat('ř', 251).'.pdf', 'priloha-4.jpg'], $names, 'The name never carries a path (FileName::sanitize, as for files of the folder).');
    }

    public function test_forwarded_messages_count_to_depth_ten_and_a_deeper_one_gives_one_failed_item(): void
    {
        $outer = new MessageHeaders('kolega@example.test', 'Kolega', 'Fwd: Faktura', null, '<fwd@example.test>', CarbonImmutable::parse('2026-11-20 08:00:00'));
        $inner = new MessageHeaders('invoices@acme.example', 'Acme', 'Invoice INV-2026-001', CarbonImmutable::parse('2026-11-19 10:00:00'), '<inv@acme.example>');
        $deep = new MessageHeaders('hluboko@example.test', null, 'Hluboko', null, null);
        $parts = [new MessagePart('1', 'text/plain', 'utf-8', '7bit', 10)];
        $number = '2';
        for ($depth = 0; $depth < 10; $depth++) {
            $parts[] = new MessagePart($number, 'message/rfc822', size: 100, depth: $depth, parent: $depth === 0 ? null : substr($number, 0, -2), envelope: $depth === 0 ? null : $inner, forwarded: $inner);
            $number .= '.2';
        }
        $parent = substr($number, 0, -2);
        $parts[] = new MessagePart($number, 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'v-hloubce-10.pdf', depth: 10, parent: $parent, envelope: $inner);
        $parts[] = new MessagePart($parent.'.3', 'message/rfc822', size: 100, disposition: 'attachment', filename: 'jeste-hloubeji.eml', depth: 10, parent: $parent, envelope: $inner, forwarded: $deep);
        $parts[] = new MessagePart($parent.'.3.2', 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'v-hloubce-11.pdf', depth: 11, parent: $parent.'.3', envelope: $deep);
        $parts[] = new MessagePart($parent.'.3.2.1', 'message/rfc822', size: 100, depth: 11, parent: $parent.'.3', envelope: $deep, forwarded: $deep);
        $parts[] = new MessagePart('3', 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: 'v-obalce.pdf');

        $plan = MessagePlan::forParts($outer, $parts, [], 20, self::DEPTH);

        $this->assertSame([[$number, 'v-hloubce-10.pdf', null], ['deep:'.$parent.'.3', 'jeste-hloubeji.eml', InboxError::MessageTooDeep], ['3', 'v-obalce.pdf', null]], $this->summary($plan), 'Depth 10 is taken, the message in depth 11 is one failed item and none of its parts.');
        [$forwarded, $tooDeep, $direct] = $plan->items;
        $this->assertSame(['invoices@acme.example', 'Acme', 'Invoice INV-2026-001', '2026-11-19 10:00:00', 'kolega@example.test'], [$forwarded->fromAddress, $forwarded->fromName, $forwarded->subject, $forwarded->date?->toDateTimeString(), $forwarded->forwardedBy], 'The sender and subject of the message the attachment lies in, and who forwarded it (refinement 7).');
        $this->assertSame(['hluboko@example.test', 'Hluboko', '2026-11-20 08:00:00', 'kolega@example.test'], [$tooDeep->fromAddress, $tooDeep->subject, $tooDeep->date?->toDateTimeString(), $tooDeep->forwardedBy], 'The failed item names the message nested too deep; without its Date the date the server received the mail.');
        $this->assertSame(['kolega@example.test', 'Kolega', 'Fwd: Faktura', '2026-11-20 08:00:00', null], [$direct->fromAddress, $direct->fromName, $direct->subject, $direct->date?->toDateTimeString(), $direct->forwardedBy], 'An attachment of the delivered message has its envelope.');

        $named = MessagePlan::forParts($outer, [new MessagePart('2', 'message/rfc822', size: 100, depth: 10, forwarded: $deep), new MessagePart('3', 'message/rfc822', size: 100, depth: 10, forwarded: new MessageHeaders(null, null, null, null, null))], [], 20, self::DEPTH);
        $this->assertSame(['Hluboko', 'zprava-3'], array_column($this->summary($named), 1), 'Without a file name the subject, without a subject the part.');
    }

    public function test_at_most_twenty_attachments_and_one_failed_item_for_the_rest(): void
    {
        $parts = [new MessagePart('1', 'text/plain', 'utf-8', '7bit', 10)];
        for ($index = 2; $index <= 24; $index++) {
            $parts[] = new MessagePart((string) $index, 'application/pdf', encoding: 'base64', size: 100, disposition: 'attachment', filename: "f$index.pdf");
        }

        $items = $this->summary(MessagePlan::forParts($this->headers(), $parts, [], 20, self::DEPTH));

        $this->assertCount(21, $items);
        $this->assertSame(['21', 'f21.pdf', null], $items[19]);
        $this->assertSame(['many', 'f22.pdf', InboxError::TooManyAttachments], $items[20], 'Named by the first attachment that was not taken.');
        $this->assertCount(20, MessagePlan::forParts($this->headers(), array_slice($parts, 0, 21), [], 20, self::DEPTH)->items, 'Exactly twenty give no failed item.');
    }

    public function test_a_message_that_cannot_be_taken_as_a_whole_is_one_failed_item_named_by_its_first_attachment_or_its_subject(): void
    {
        $parts = [new MessagePart('1', 'text/plain', 'utf-8', '7bit', 10), new MessagePart('2', 'application/pdf', encoding: 'base64', size: 9000, disposition: 'attachment', filename: 'velka-faktura.pdf')];

        $this->assertSame([['msg', 'velka-faktura.pdf', InboxError::MessageTooLarge]], $this->summary(MessagePlan::failedMessage($this->headers(), $parts, InboxError::MessageTooLarge, 7, self::DEPTH)));
        $this->assertSame([['msg', 'Faktura 2026-11', InboxError::MessageTooDeep]], $this->summary(MessagePlan::failedMessage($this->headers('Faktura 2026/11'), null, InboxError::MessageTooDeep, 7, self::DEPTH)), 'A slash of the subject never makes a path.');
        $this->assertSame([['msg', 'zprava-7', InboxError::Unreadable]], $this->summary(MessagePlan::failedMessage(new MessageHeaders(null, null, null, null, null), null, InboxError::Unreadable, 7, self::DEPTH)));
        $failed = MessagePlan::failedMessage($this->headers(), [new MessagePart('1', 'text/plain', 'utf-8', '7bit', 10)], InboxError::MessageTooLarge, 7, self::DEPTH)->items[0];
        $this->assertSame(['Faktura', 'invoices@acme.example', null, null], [$failed->name, $failed->fromAddress, $failed->forwardedBy, $failed->part], 'Without an attachment the subject; the item about the message has its envelope and nothing to download.');
        $this->assertFalse($failed->isAttachment());
    }

    public function test_the_failed_item_of_a_whole_message_is_named_by_its_first_real_attachment_never_by_a_logo_of_the_signature(): void
    {
        $outlook = [
            new MessagePart('1.1.1', 'text/plain', 'utf-8', '7bit', 100),
            new MessagePart('1.1.2', 'text/html', 'utf-8', 'quoted-printable', 300),
            new MessagePart('1.2', 'image/png', encoding: 'base64', size: 900, disposition: 'inline', filename: 'image001.png', contentId: 'image001.png@01DB'),
            new MessagePart('2', 'application/pdf', encoding: 'base64', size: 40_000_000, disposition: 'attachment', filename: 'faktura.pdf'),
        ];
        $onlyLogo = array_slice($outlook, 0, 3);

        $plan = MessagePlan::failedMessage($this->headers(), $outlook, InboxError::MessageTooLarge, 7, self::DEPTH);
        $this->assertSame([['msg', 'faktura.pdf', InboxError::MessageTooLarge]], $this->summary($plan), 'The HTML of a message over the limit is never read, so a part the HTML may show through cid: does not name the lost document.');
        $this->assertSame([['msg', 'Faktura', InboxError::MessageTooLarge]], $this->summary(MessagePlan::failedMessage($this->headers(), $onlyLogo, InboxError::MessageTooLarge, 7, self::DEPTH)), 'Without another attachment the subject.');
        $this->assertSame(InboxError::MessageTooLarge, $plan->messageError());
        $this->assertNull(MessagePlan::forParts($this->headers(), $outlook, [], 20, self::DEPTH)->messageError(), 'A plan of attachments is no failure of the whole message.');
        $this->assertNull(MessagePlan::forParts($this->headers(), [new MessagePart('1', 'text/plain', 'utf-8', '7bit', 10)], [], 20, self::DEPTH)->messageError());
    }

    public function test_the_html_of_a_forwarded_message_decides_only_about_its_own_logo(): void
    {
        $inner = new MessageHeaders('invoices@acme.example', null, 'Invoice', null, null);
        $parts = [
            new MessagePart('1', 'text/html', 'utf-8', '7bit', 100),
            new MessagePart('2', 'message/rfc822', size: 100, forwarded: $inner),
            new MessagePart('2.1', 'text/html', 'utf-8', '7bit', 100, depth: 1, parent: '2', envelope: $inner),
            new MessagePart('2.2', 'image/png', encoding: 'base64', size: 100, disposition: 'inline', filename: 'logo.png', contentId: 'logo@acme.example', depth: 1, parent: '2', envelope: $inner),
            new MessagePart('3', 'image/png', encoding: 'base64', size: 100, disposition: 'inline', filename: 'jine-logo.png', contentId: 'logo@acme.example'),
            new MessagePart('4', 'text/html', 'utf-8', '7bit', 100, 'attachment', 'stranka.html'),
        ];

        $this->assertSame(['1', '2.1'], array_map(fn (MessagePart $part) => $part->number, MessagePlan::htmlToRead($parts, self::DEPTH)), 'An attached HTML file is no body.');
        $this->assertSame(['3', '4'], array_column($this->summary(MessagePlan::forParts($this->headers(), $parts, ['2' => ['logo@acme.example'], '' => []], 20, self::DEPTH)), 0));
        $this->assertSame(['2.2', '4'], array_column($this->summary(MessagePlan::forParts($this->headers(), $parts, ['2' => null, '' => ['logo@acme.example']], 20, self::DEPTH)), 0));
    }

    /**
     * The delivered message from a supplier.
     */
    private function headers(string $subject = 'Faktura'): MessageHeaders
    {
        return new MessageHeaders('invoices@acme.example', 'Acme', $subject, null, '<inv-1@acme.example>', CarbonImmutable::parse('2026-11-20 08:00:00'));
    }

    /**
     * The key, the name and the error of every item of a plan.
     *
     * @return list<array{0: string, 1: string, 2: InboxError|null}>
     */
    private function summary(MessagePlan $plan): array
    {
        return array_map(fn (PlannedItem $item): array => [$item->key, $item->name, $item->error], $plan->items);
    }
}
