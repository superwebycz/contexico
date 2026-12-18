<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Milestone 30, part A (T2, T3): the models of the import from email. The secret of a mailbox is stored encrypted,
 * never leaves an array or JSON, and is read only through secretState() and plainSecret(), which answer also when
 * APP_KEY was lost; a secret typed again then saves. A deleted mailbox stays readable through its items and records.
 */
class MailImportModelsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A new APP_KEY with the learned encrypter forgotten (the encrypter is a singleton, H10).
     */
    private function loseAppKey(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    /**
     * An item that came by email from the given mailbox and message.
     */
    private static function mailItem(MailAccount $account, ?MailMessage $message = null): InboxItem
    {
        $item = (new InboxItem)->forceFill([
            'status' => InboxItemStatus::Importing, 'original_name' => 'faktura.pdf', 'source_name' => "mail:{$account->id}/1/1/2",
            'source_fingerprint' => hash('sha256', "mail\0{$account->id}\0INBOX\0".'1'."\0".'1'."\0".'2'), 'attempts' => 0,
            'source_kind' => InboxItem::SOURCE_MAIL, 'mail_account_id' => $account->id, 'mail_message_id' => $message?->id,
            'mail_from_address' => 'invoices@acme.example', 'mail_from_name' => 'Acme', 'mail_subject' => 'Invoice INV-2026-001', 'mail_date' => '2026-11-20 08:30:00',
        ]);
        $item->save();

        return $item;
    }

    public function test_the_secret_is_stored_encrypted_and_never_leaves_an_array_or_json(): void
    {
        $account = MailAccount::factory()->create();
        $stored = (string) DB::table('mail_accounts')->where('id', $account->id)->value('secret');

        $this->assertStringNotContainsString(MailAccountFactory::SECRET, $stored);
        $this->assertSame(MailAccountFactory::SECRET, Crypt::decryptString($stored), 'Encrypted with APP_KEY like the cast of modules.');
        $this->assertSame(MailAccount::SECRET_SET, $account->secretState());
        $this->assertSame(MailAccountFactory::SECRET, $account->plainSecret());

        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertArrayNotHasKey('secret', $fresh->toArray());
        $this->assertStringNotContainsString(MailAccountFactory::SECRET, $fresh->toJson());
        $this->assertStringNotContainsString($stored, $fresh->toJson());
    }

    public function test_a_mailbox_without_a_secret_says_none(): void
    {
        $account = MailAccount::factory()->withoutSecret()->create();

        $this->assertSame(MailAccount::SECRET_NONE, $account->secretState());
        $this->assertNull($account->plainSecret());
    }

    public function test_after_app_key_is_lost_the_secret_is_unreadable_without_an_error_and_a_new_one_saves(): void
    {
        $account = MailAccount::factory()->create();
        $other = MailAccount::factory()->withoutSecret()->create();
        $this->loseAppKey();
        $account = MailAccount::query()->findOrFail($account->id);

        $this->assertSame(MailAccount::SECRET_UNREADABLE, $account->secretState());
        $this->assertNull($account->plainSecret());
        $this->assertArrayNotHasKey('secret', $account->toArray(), 'The list of mailboxes serializes without decrypting.');
        $this->assertSame(MailAccount::SECRET_NONE, MailAccount::query()->findOrFail($other->id)->secretState());

        $account->forceFill(['name' => 'Přejmenovaná'])->save();
        $this->assertSame(MailAccount::SECRET_UNREADABLE, $account->fresh()?->secretState(), 'Changing other fields keeps the unreadable secret.');

        $account->forceFill(['secret' => 'Nove-heslo-456'])->save();
        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertSame(MailAccount::SECRET_SET, $fresh->secretState(), 'The repair is to type the secret again (T3).');
        $this->assertSame('Nove-heslo-456', $fresh->plainSecret());
    }

    public function test_whether_a_secret_has_characters_outside_ascii_is_only_a_yes_or_no(): void
    {
        $this->assertTrue(MailAccount::hasNonAscii('Heslo-čšř'));
        $this->assertTrue(MailAccount::hasNonAscii("Heslo-\xFF"), 'Any byte above 0x7F counts, valid UTF-8 or not.');
        $this->assertFalse(MailAccount::hasNonAscii(MailAccountFactory::SECRET));
        $this->assertFalse(MailAccount::hasNonAscii("~!@#$%^&*()_+{}|:\"<>?`-=[]\\;',./ \x7F"));

        $this->assertTrue(MailAccount::factory()->create(['secret' => 'Heslo-čšř'])->secretHasNonAscii());
        $this->assertFalse(MailAccount::factory()->create()->secretHasNonAscii());
        $this->assertFalse(MailAccount::factory()->withoutSecret()->create()->secretHasNonAscii(), 'No secret is no.');

        $unreadable = MailAccount::factory()->create(['secret' => 'Heslo-čšř']);
        $this->loseAppKey();
        $this->assertFalse(MailAccount::query()->findOrFail($unreadable->id)->secretHasNonAscii(), 'An unreadable secret is no, without an error.');
    }

    public function test_a_secret_typed_again_is_saved_and_removing_it_leaves_none(): void
    {
        $account = MailAccount::factory()->create();
        $before = DB::table('mail_accounts')->where('id', $account->id)->value('secret');

        $account->forceFill(['secret' => MailAccountFactory::SECRET])->save();
        $this->assertNotSame($before, DB::table('mail_accounts')->where('id', $account->id)->value('secret'), 'The same secret typed again is written, never compared decrypted.');
        $this->assertSame(MailAccountFactory::SECRET, $account->fresh()?->plainSecret());

        $account->forceFill(['secret' => null])->save();
        $this->assertSame(MailAccount::SECRET_NONE, $account->fresh()?->secretState());
        $this->assertNull(DB::table('mail_accounts')->where('id', $account->id)->value('secret'));
    }

    public function test_casts_relations_and_the_enabled_scope(): void
    {
        $on = MailAccount::factory()->enabled()->create(['last_summary' => ['messages' => 1, 'no_attachment' => 2, 'items' => 3, 'failed' => 0]]);
        MailAccount::factory()->create();
        $message = MailMessage::factory()->for($on, 'mailAccount')->create(['uid' => 42, 'uidvalidity' => 4294967295]);
        $item = self::mailItem($on, $message);

        $this->assertSame([$on->id], MailAccount::query()->enabled()->pluck('id')->all());
        $fresh = MailAccount::query()->findOrFail($on->id);
        $this->assertTrue($fresh->enabled);
        $this->assertFalse($fresh->private_network);
        $this->assertSame(993, $fresh->port);
        $this->assertSame(['messages' => 1, 'no_attachment' => 2, 'items' => 3, 'failed' => 0], $fresh->last_summary);
        $this->assertSame(MailAccount::SUMMARY_KEYS, array_keys($fresh->last_summary ?? []));
        $this->assertInstanceOf(Carbon::class, $fresh->fetch_from);
        $this->assertSame(now()->subDays(7)->toDateString(), $fresh->fetch_from->toDateString(), 'The fixed lower bound is the day of adding minus 7 days (R4).');
        $this->assertSame($on->created_by, $fresh->creator?->id);

        $this->assertSame([$message->id], $fresh->messages()->pluck('id')->all());
        $this->assertSame([$item->id], $fresh->inboxItems()->pluck('id')->all());
        $this->assertSame([$item->id], $message->inboxItems()->pluck('id')->all());
        $this->assertSame(4294967295, MailMessage::query()->findOrFail($message->id)->uidvalidity);
        $this->assertSame($message->id, $item->mailMessage?->id);

        $item = InboxItem::query()->findOrFail($item->id);
        $this->assertSame(InboxItem::SOURCE_MAIL, $item->source_kind);
        $this->assertEquals(Carbon::parse('2026-11-20 08:30:00'), $item->mail_date, 'The date of the message reads as a date.');
        foreach (['mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject', 'source_name', 'source_fingerprint'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $item->toArray(), "$hidden: the sender and subject reach a response only through its resource (refinement 6).");
        }
    }

    public function test_a_deleted_mailbox_is_hidden_from_queries_but_still_named_on_its_items_and_records(): void
    {
        $account = MailAccount::factory()->create(['name' => 'Faktury']);
        $message = MailMessage::factory()->for($account, 'mailAccount')->create();
        $item = self::mailItem($account, $message);

        $account->delete();
        $again = MailAccount::factory()->create(['name' => 'Faktury']);

        $this->assertNotNull(DB::table('mail_accounts')->where('id', $account->id)->value('deleted_at'));
        $this->assertNull(MailAccount::query()->find($account->id));
        $this->assertSame([$again->id], MailAccount::query()->where('name', 'Faktury')->pluck('id')->all(), 'The same name can be added again (refinement 11).');
        $this->assertSame('Faktury', InboxItem::query()->findOrFail($item->id)->mailAccount?->name, 'The label keeps the name of a deleted mailbox (T2).');
        $this->assertSame($account->id, InboxItem::query()->with('mailAccount')->findOrFail($item->id)->mailAccount?->id, 'Also when loaded eagerly.');
        $this->assertSame($account->id, MailMessage::query()->findOrFail($message->id)->mailAccount?->id);
        $this->assertSame($message->id, InboxItem::query()->findOrFail($item->id)->mail_message_id, 'The item keeps its record.');
    }

    public function test_an_item_of_the_watched_folder_has_no_mailbox(): void
    {
        $item = (new InboxItem)->forceFill(['status' => InboxItemStatus::New, 'original_name' => 'a.pdf', 'source_name' => 'a.pdf', 'source_fingerprint' => str_repeat('a', 64), 'attempts' => 0]);
        $item->save();
        $item = InboxItem::query()->findOrFail($item->id);

        $this->assertSame(InboxItem::SOURCE_FOLDER, $item->source_kind);
        $this->assertNull($item->mailAccount);
        $this->assertNull($item->mailMessage);
        $this->assertNull($item->mail_date);
    }
}
