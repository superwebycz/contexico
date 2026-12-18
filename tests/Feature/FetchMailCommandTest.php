<?php

namespace Tests\Feature;

use App\MailImport\MailFetcher;
use App\Models\InboxItem;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;

/**
 * Milestone 30, part B (T10, H10): contexico:mail-fetch in the terminal and in the schedule. It fetches the mailboxes
 * that are due, or only the chosen switched-on one, ends with 0 when the run took place (an error of a mailbox is the
 * state of that mailbox) and with 2 when another run holds the lock, the chosen mailbox cannot be fetched or an option
 * is invalid. Output and log carry only counts and the ids of mailboxes; before the migration the schedule does nothing.
 */
class FetchMailCommandTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    /**
     * Runs the command and returns its exit code and output.
     *
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function command(array $options = []): array
    {
        $code = Artisan::call('contexico:mail-fetch', $options);

        return [$code, Artisan::output()];
    }

    public function test_the_mailboxes_that_are_due_are_fetched_and_the_output_and_the_log_carry_only_counts_and_ids(): void
    {
        Queue::fake();
        $account = $this->mailbox(['name' => 'Faktury RUN', 'username' => 'faktury@example.test']);
        $this->deliverPdfs(1, ['faktura-1.pdf', 'faktura-2.pdf'], $this->sender('invoices@acme.example', 'Tajny predmet RUN'));
        $this->deliver(2, [$this->body('1')]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = [$event->level, $event->message, $event->context];
        });

        [$code, $output] = $this->command();

        $this->assertSame(0, $code);
        $this->assertSame("Staženo ze schránek: 1 (č. $account->id). Zprávy s položkami 1, bez použitelné přílohy 1, nové položky 2, chybové položky 0, schránky s chybou 0.\n", $output);
        $this->assertSame([['info', 'Mail fetch finished', ['mailbox_ids' => [$account->id], 'messages' => 1, 'no_attachment' => 1, 'items' => 2, 'failed' => 0, 'errors' => 0]]], $logged);
        foreach (['Faktury RUN', 'faktury@example.test', 'imap.example.test', 'invoices@acme.example', 'Tajny predmet', 'faktura-1.pdf'] as $private) {
            $this->assertStringNotContainsString($private, $output.json_encode($logged), 'Only counts and ids (T10).');
        }
        $this->assertSame(2, InboxItem::query()->where('mail_account_id', $account->id)->count());

        [$code, $output] = $this->command();
        $this->assertSame([0, "Žádná zapnutá schránka není na řadě.\n"], [$code, $output], 'Fetched a moment ago: not due again for fetch_minutes.');
        $this->assertCount(1, $logged, 'A run that took nothing over logs nothing.');

        app()->setLocale('en');
        [$code, $output] = $this->command(['--mailbox' => (string) $account->id]);
        $this->assertSame([0, "Fetched mailboxes: 1 (no. $account->id). Messages with items 0, without a usable attachment 0, new items 0, failed items 0, mailboxes with an error 0.\n"], [$code, $output], 'The chosen mailbox runs whether due or not.');
    }

    public function test_an_error_of_a_mailbox_is_its_state_and_ends_with_zero_also_after_the_app_key_was_lost(): void
    {
        $lost = $this->mailbox();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $broken = $this->mailbox();
        $this->server->errors['connect'] = 'connect_failed';

        [$code, $output] = $this->command();

        $this->assertSame(0, $code, 'An unreadable secret or a server that cannot be reached never stops the command (H10).');
        $this->assertStringContainsString('schránky s chybou 2.', $output);
        $this->assertSame(['secret_unreadable', 'connect_failed'], [$lost->refresh()->last_error, $broken->refresh()->last_error]);
    }

    public function test_a_chosen_mailbox_that_cannot_be_fetched_invalid_options_and_the_lock_of_another_run_end_with_two(): void
    {
        $off = $this->mailbox(['enabled' => false]);
        $deleted = $this->mailbox();
        $deleted->delete();

        foreach ([$off->id, $deleted->id, 999999] as $id) {
            [$code, $output] = $this->command(['--mailbox' => (string) $id]);
            $this->assertSame([2, "Schránka č. $id neexistuje, je smazaná nebo vypnutá.\n"], [$code, $output]);
        }
        foreach ([['--mailbox' => 'abc'], ['--mailbox' => '0'], ['--mailbox' => '-1'], ['--mailbox' => '1 2'], ['--mailbox' => (string) $off->id, '--background' => true]] as $options) {
            [$code, $output] = $this->command($options);
            $this->assertSame([2, "Volba --mailbox potřebuje číslo schránky a nejde spojit s --background.\n"], [$code, $output], (string) json_encode($options));
        }
        $this->assertSame([], $this->server->calls, 'Nothing connects for a refused option.');

        $other = Cache::lock(MailFetcher::LOCK, MailFetcher::LOCK_SECONDS);
        $this->assertTrue($other->get());
        [$code, $output] = $this->command();
        $this->assertSame([2, "Stahování e-mailu už běží. Počkejte, až doběhne.\n"], [$code, $output]);
        $this->assertSame(2, $this->command(['--background' => true])[0]);
        $other->release();
    }

    public function test_the_schedule_starts_it_every_minute_in_the_background_quiet_and_never_before_the_migration(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'contexico:mail-fetch'));
        $this->assertNotNull($event);
        $this->assertStringEndsWith("'artisan' contexico:mail-fetch --background", (string) $event->command);
        $this->assertSame(['* * * * *', true, 15, true], [$event->expression, $event->withoutOverlapping, $event->expiresAt, $event->runInBackground], 'The mutex of the schedule expires with the lock of a run, so a killed run never stops the fetch for a day.');

        $this->assertSame([0, ''], $this->command(['--background' => true]), 'Nothing due: nothing printed.');

        Schema::shouldReceive('hasTable')->andReturn(false);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->assertSame([0, ''], $this->command(['--background' => true]));
        $this->assertSame([0, "Tabulky importu z e-mailu ještě neexistují. Spusťte php artisan migrate.\n"], $this->command());
        $this->assertSame([], $queries, 'Before the migration the schedule reads no table.');
    }
}
