<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Classification\RuleEngine;
use App\Classification\RuleSubject;
use App\Enums\ConditionSource;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\RecomputeSuggestions;
use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxTarget;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use App\Models\MailAccount;
use App\Models\Module;
use App\Models\User;
use App\Webhooks\AddressGuard;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsMailImport;
use Tests\Support\ScriptedImapServer;
use Tests\TestCase;

/**
 * Milestone 30, part C (T12, T13, refinements 6 to 9): the rule sources Sender, Subject and Mailbox, the subject of the
 * rules (RuleSubject) at every caller of the engine, the source of an item in the API of the application and only its
 * kind in the external API.
 */
class MailRuleSourcesTest extends TestCase
{
    use BuildsClassification, BuildsMailImport, RefreshDatabase;

    private const TOKEN = 'ctx_zdroje-testovaci-token-0123456789abcdefghijklmnop';

    private const FILE_TEXT = 'Od: Acme <invoices@acme.example>, předmět Invoice INV-2026-001, schránka Faktury Acme faktury@example.test';

    private MailAccount $account;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->admin = User::factory()->admin()->create();
        $this->account = MailAccount::factory()->create(['name' => 'Faktury Acme', 'username' => 'faktury@example.test', 'created_by' => $this->admin->id]);
    }

    /**
     * A new item that came by email from the mailbox of the test, stored as MailboxFetch stores it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function mailItem(array $attributes = [], ?string $text = null): InboxItem
    {
        $part = (string) random_int(1, 999999);

        return $this->item([
            'original_name' => "faktura-$part.pdf", 'source_name' => "mail:{$this->account->id}/1/1/1/$part", 'source_fingerprint' => hash('sha256', "mail\0$part"),
            'source_kind' => InboxItem::SOURCE_MAIL, 'mail_account_id' => $this->account->id,
            'mail_from_address' => 'invoices@acme.example', 'mail_from_name' => 'Acme', 'mail_subject' => 'Invoice INV-2026-001',
            'mail_date' => '2026-11-24 15:00:00', 'mail_forwarded_by' => null,
            ...$attributes,
        ], $text);
    }

    /**
     * A new item from the watched folder (the default source of the column).
     */
    private function folderItem(?string $text = null): InboxItem
    {
        $part = (string) random_int(1, 999999);

        return $this->item(['original_name' => "sken-$part.pdf", 'source_name' => "sken-$part.pdf", 'source_fingerprint' => hash('sha256', $part)], $text);
    }

    /**
     * A new item with the given columns and, when given, its extracted text.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function item(array $attributes, ?string $text): InboxItem
    {
        $item = (new InboxItem)->forceFill(['status' => InboxItemStatus::New, 'attempts' => 0, 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'imported_at' => now(), ...$attributes]);
        $item->save();

        if ($text !== null) {
            InboxItemText::query()->updateOrCreate(['inbox_item_id' => $item->id], ['status' => ExtractionStatus::Done, 'content' => $text]);
        }

        return $item->refresh();
    }

    /**
     * The result of every rule (by name) for an item, as the rules provider evaluates it.
     *
     * @return array<string, string>
     */
    private function results(InboxItem $item, ?string $text = null): array
    {
        return collect(app(RuleEngine::class)->evaluate(RuleSubject::fromItem($item->refresh(), $text))['results'])->mapWithKeys(fn (array $r) => [$r['rule']->name => $r['result']])->all();
    }

    /**
     * The next request as the module client of the test (external API).
     */
    private function ext(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    /**
     * An active module with a client that may read the Inbox (inbox:read).
     */
    private function client(): void
    {
        $module = (new Module)->forceFill(['slug' => 'zdroje', 'name' => 'Zdroje', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:read'], 'granted_events' => []]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Zdroje', 'token_prefix' => 'ctx_zdroje-t', 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => ['inbox:read']])->save();
    }

    public function test_every_caller_of_the_engine_hands_over_a_rule_subject(): void
    {
        $callers = [];

        foreach ([app_path(), base_path('scripts'), base_path('tests')] as $root) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                $code = $file->getExtension() === 'php' && $file->getRealPath() !== __FILE__ ? (string) file_get_contents($file->getPathname()) : '';

                if (! str_contains($code, 'RuleEngine')) {
                    continue;
                }

                foreach (preg_split('/\R/', $code) ?: [] as $line) {
                    if (preg_match('/(?<!\$this)->evaluate\(/', $line) === 1) {
                        $relative = substr($file->getPathname(), strlen(base_path()) + 1);
                        $callers[] = $relative;
                        $this->assertStringContainsString('RuleSubject', $line, "$relative must pass a RuleSubject to RuleEngine::evaluate (T12).");
                    }
                }
            }
        }

        sort($callers);
        $this->assertSame([
            'app/Classification/RuleSuggestionSummary.php',
            'app/Classification/RulesSuggestionProvider.php',
            'app/Http/Controllers/Api/ClassificationTestController.php',
            'scripts/classification-benchmark.php',
            'tests/Feature/ColumnGapTest.php',
            'tests/Feature/DeactivationEffectsTest.php',
            'tests/Feature/RuleEngineTest.php',
        ], $callers, 'The seven calls of the brief (T12).');

        $this->assertStringContainsString('RuleSubject::fromItem($item, $text)', (string) file_get_contents(app_path('Classification/RulesSuggestionProvider.php')));
        $this->assertStringContainsString('RuleSubject::fromItem($item, $text)', (string) file_get_contents(app_path('Classification/RuleSuggestionSummary.php')), 'The external API sees the same values as the application.');
    }

    public function test_the_application_the_external_api_and_the_test_tool_suggest_the_same_by_each_source_of_a_message(): void
    {
        $this->client();
        $second = MailAccount::factory()->create(['name' => 'Druhá schránka', 'username' => 'druha@example.test']);
        $other = ['mail_from_address' => 'jiny@example.test', 'mail_from_name' => 'Jiný', 'mail_subject' => 'Dopis'];
        $cases = [
            'sender' => ['invoices@acme.example', []],
            'subject' => ['Objednávka OBJ-7', [...$other, 'mail_subject' => 'Objednávka OBJ-7']],
            'mail_account' => ['Druhá schránka', [...$other, 'mail_account_id' => $second->id]],
        ];
        $rules = [];
        foreach ($cases as $source => [$value, $attributes]) {
            $rules[] = [$source, $this->classificationRule("Podle $source", [[$source, 'contains_any', $value]], ['document_type_id' => DocumentType::factory()->create()->id]), $attributes];
        }
        $folder = $this->folderItem(self::FILE_TEXT.' Objednávka OBJ-7 Druhá schránka druha@example.test');

        foreach ($rules as [$source, $rule, $attributes]) {
            $item = $this->mailItem($attributes, self::FILE_TEXT);

            $stored = app(InboxClassifier::class)->classify($item);
            $this->assertSame([$rule->id, $rule->document_type_id], [$stored?->rule_id, $stored?->document_type_id], "$source: the rules provider sees the message.");
            Sanctum::actingAs($this->admin);
            $this->assertSame($rule->document_type_id, $this->getJson("/api/inbox/{$item->id}")->assertOk()->json('data.suggestion.document_type.id'));
            $this->assertSame($rule->id, $this->postJson('/api/classification/test', ['inbox_item_id' => $item->id, 'sender' => 'jiny@evil.test', 'subject' => 'Jiný', 'mailbox' => 'Jiná'])->assertOk()->json('data.winner.id'), "$source: the test tool takes the values of the chosen item, not the typed ones.");
            $this->assertSame($rule->document_type_id, $this->ext()->getJson("/api/ext/v1/inbox/{$item->id}")->assertOk()->json('data.rule_suggestion.document_type.id'), "$source: the external API shows the suggestion of the application.");
        }

        $this->assertNull(app(InboxClassifier::class)->classify($folder)?->rule_id, 'An item from the folder has no message, even when its text has the same words.');
        $this->assertNull($this->ext()->getJson("/api/ext/v1/inbox/{$folder->id}")->assertOk()->json('data.rule_suggestion'));
        Sanctum::actingAs($this->admin);
        $this->assertNull($this->postJson('/api/classification/test', ['inbox_item_id' => $folder->id])->assertOk()->json('data.winner'));
    }

    public function test_sources_of_a_message_are_never_evaluated_over_the_file_text(): void
    {
        $this->classificationRule('odesilatel', [['sender', 'contains_any', 'invoices@acme.example']]);
        $this->classificationRule('odesilatel slovem', [['sender', 'contains_any', 'Acme']]);
        $this->classificationRule('odesilatel vyrazem', [['sender', 'regex', 'invoices@acme']]);
        $this->classificationRule('predmet', [['subject', 'contains_all', "Invoice\nINV-2026-001"]]);
        $this->classificationRule('predmet vyrazem', [['subject', 'regex', 'INV-\d+']]);
        $this->classificationRule('schranka', [['mail_account', 'contains_any', "Faktury Acme\nfaktury@example.test"]]);
        $this->classificationRule('text', [['text', 'contains_any', 'invoices@acme.example']]);

        $this->assertSame([
            'odesilatel' => 'not_matched', 'odesilatel slovem' => 'not_matched', 'odesilatel vyrazem' => 'not_matched', 'predmet' => 'not_matched',
            'predmet vyrazem' => 'not_matched', 'schranka' => 'not_matched', 'text' => 'matched',
        ], $this->results($this->folderItem(), self::FILE_TEXT), 'A file from the folder whose text names the sender, the subject and the mailbox.');

        $other = MailAccount::factory()->create(['name' => 'Jiná schránka', 'username' => 'jina@example.test']);
        $this->assertSame([
            'odesilatel' => 'not_matched', 'odesilatel slovem' => 'not_matched', 'odesilatel vyrazem' => 'not_matched', 'predmet' => 'not_matched',
            'predmet vyrazem' => 'not_matched', 'schranka' => 'not_matched', 'text' => 'matched',
        ], $this->results($this->mailItem(['mail_account_id' => $other->id, 'mail_from_address' => 'jiny@example.test', 'mail_from_name' => 'Jiný', 'mail_subject' => 'Dopis']), self::FILE_TEXT), 'A message of another sender whose attachment names them.');
    }

    /**
     * Refinement 8 as a table: expression, name of the sender, address of the sender, whether the condition holds.
     *
     * @return array<string, array{0: string, 1: string|null, 2: string|null, 3: bool}>
     */
    public static function senderCases(): array
    {
        return [
            'whole address' => ['invoices@acme.example', 'Acme', 'invoices@acme.example', true],
            'whole address in another case' => ['Invoices@Acme.Example', null, 'INVOICES@acme.example', true],
            'whole address in angle brackets' => ['<invoices@acme.example>', null, 'invoices@acme.example', true],
            'whole address is not a longer domain' => ['invoices@acme.example', 'Acme', 'invoices@acme.example.test', false],
            'whole address is not a longer local part' => ['invoices@acme.example', 'Acme', 'xinvoices@acme.example', false],
            'whole address after a dot' => ['invoices@acme.example', null, 'a.invoices@acme.example', false],
            'whole address after a plus' => ['invoices@acme.example', null, 'a+invoices@acme.example', false],
            'whole address after an underscore' => ['invoices@acme.example', null, 'a_invoices@acme.example', false],
            'whole address after a hyphen' => ['invoices@acme.example', null, 'a-invoices@acme.example', false],
            'whole address before a hyphen' => ['invoices@acme.example', null, 'invoices@acme.example-mail.test', false],
            'domain' => ['@acme.example', null, 'a@acme.example', true],
            'domain of another address' => ['@acme.example', 'Acme', 'invoices@acme.example', true],
            'domain is not a subdomain' => ['@acme.example', null, 'a@x.acme.example', false],
            'domain is not a longer domain' => ['@acme.example', null, 'x@acme.example.evil.test', false],
            'domain is not a longer name' => ['@acme.example', null, 'x@acme.examples', false],
            'domain with an asterisk is a beginning' => ['@acme.*', null, 'x@acme.example', true],
            'address with an asterisk is a beginning' => ['invoices@acme*', null, 'invoices@acme.example', true],
            'forged name, whole address' => ['invoices@acme.example', 'invoices@acme.example', 'x@evil.test', false],
            'forged name, domain' => ['@acme.example', 'invoices@acme.example', 'x@evil.test', false],
            'forged name in angle brackets' => ['@acme.example', 'Acme <invoices@acme.example>', 'x@evil.test', false],
            'forged quoted local part, whole address' => ['invoices@acme.example', null, '"invoices@acme.example"@evil.test', false],
            'forged quoted local part, domain' => ['@acme.example', null, '"x@acme.example"@evil.test', false],
            'forged quoted local part, domain with an asterisk' => ['@acme.*', null, '"x@acme.example"@evil.test', false],
            'forged quoted local part, address with an asterisk' => ['invoices@acme*', null, '"invoices@acme.example"@evil.test', false],
            'joined local part with @, whole address' => ['invoices@acme.example', null, 'invoices@acme.example@evil.test', false],
            'joined local part with @, domain' => ['@acme.example', null, 'x@acme.example@evil.test', false],
            'joined local part with @, domain with an asterisk' => ['@acme*', null, 'x@acme.example@evil.test', false],
            'domain after a quoted local part with @' => ['@acme.example', null, '"x@evil.test"@acme.example', true],
            'domain with an asterisk after a quoted local part with @' => ['@acme.*', null, '"x@evil.test"@acme.example', true],
            'expression with @ and no address' => ['invoices@acme.example', 'invoices@acme.example', null, false],
            'word in the name' => ['Acme', 'Acme s.r.o.', 'x@evil.test', true],
            'word in the address' => ['acme', null, 'invoices@acme.example', true],
            'word is a whole word' => ['acm', 'Acme', 'invoices@acme.example', false],
            'domain without @ also finds a subdomain' => ['acme.example', null, 'a@evil.acme.example', true],
            'domain without @ also finds a longer domain' => ['acme.example', null, 'x@acme.example.evil.test', true],
            'no sender' => ['Acme', null, null, false],
        ];
    }

    #[DataProvider('senderCases')]
    public function test_sender_expressions_follow_refinement_8(string $expression, ?string $name, ?string $address, bool $holds): void
    {
        $this->classificationRule('odesilatel', [['sender', 'contains_any', $expression]]);
        $this->classificationRule('neobsahuje', [['sender', 'contains_any', $expression, true]]);

        $results = collect(app(RuleEngine::class)->evaluate(new RuleSubject('a.pdf', 'Acme invoices@acme.example', $name, $address))['results'])->mapWithKeys(fn (array $r) => [$r['rule']->name => $r['result']])->all();

        $this->assertSame(['odesilatel' => $holds ? 'matched' : 'not_matched', 'neobsahuje' => $holds ? 'not_matched' : 'matched'], $results);
    }

    public function test_contains_all_and_a_regular_expression_on_the_sender(): void
    {
        $this->classificationRule('vse', [['sender', 'contains_all', "@acme.example\ns.r.o."]]);
        $this->classificationRule('cely radek', [['sender', 'regex', '^Acme s\.r\.o\. <invoices@acme\.example>$']]);
        $this->classificationRule('konec adresy', [['sender', 'regex', '@acme\.example>$']]);

        $evaluate = fn (?string $name, ?string $address): array => collect(app(RuleEngine::class)->evaluate(new RuleSubject('a.pdf', null, $name, $address))['results'])->mapWithKeys(fn (array $r) => [$r['rule']->name => $r['result']])->all();

        $this->assertSame(['vse' => 'matched', 'cely radek' => 'matched', 'konec adresy' => 'matched'], $evaluate('Acme s.r.o.', 'invoices@acme.example'));
        $this->assertSame(['vse' => 'not_matched', 'cely radek' => 'not_matched', 'konec adresy' => 'matched'], $evaluate(null, 'invoices@acme.example'), 'Without a name the line is "<address>".');
        $this->assertSame(['vse' => 'not_matched', 'cely radek' => 'not_matched', 'konec adresy' => 'not_matched'], $evaluate('Acme invoices@acme.example', 'x@evil.test'), 'Every expression of "all" follows its own kind; the line ends with the real address.');
    }

    /**
     * Refinement 8 on the real path of the adapter: the library gives the quoted local part of the header From as it is
     * and the ENVELOPE of a forwarded message joins mailbox and host, so the address of a sender from evil.test may
     * carry a trusted address; no rule on that address or its domain holds for it.
     */
    public function test_a_trusted_address_in_the_local_part_of_a_real_message_fulfils_no_sender_rule(): void
    {
        $this->classificationRule('adresa', [['sender', 'contains_any', 'invoices@acme.example']]);
        $this->classificationRule('domena', [['sender', 'contains_any', '@acme.example']]);
        $this->classificationRule('zacatek domeny', [['sender', 'contains_any', '@acme.*']]);
        $head = "From: \"invoices@acme.example\"@evil.test\r\nSubject: Invoice INV-2026-001\r\n\r\n";
        $pdf = '("APPLICATION" "PDF" ("NAME" "INV-2026-001.pdf") NIL NIL "BASE64" 282 NIL ("ATTACHMENT" ("FILENAME" "INV-2026-001.pdf")) NIL NIL)';
        $sender = '((NIL NIL "invoices@acme.example" "evil.test"))';
        $forwarded = '("MESSAGE" "RFC822" NIL NIL NIL "7BIT" 900 ("Thu, 19 Nov 2026 10:00:00 +0100" "Invoice INV-2026-001" '.$sender.' '.$sender.' NIL ((NIL NIL "faktury" "example.test")) NIL NIL NIL NIL) '.$pdf.' 20 NIL ("ATTACHMENT" ("FILENAME" "Invoice.eml")) NIL NIL)';
        $structure = '(("TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "7BIT" 25 1 NIL NIL NIL NIL)'.$forwarded.' "MIXED" ("BOUNDARY" "b-mixed") NIL NIL NIL)';
        $server = ScriptedImapServer::start([[['send' => "* OK [CAPABILITY IMAP4rev1] ready\r\n"], ['serve' => [
            '/^LOGIN /i' => "{tag} OK logged in\r\n",
            '/^CAPABILITY/i' => "* CAPABILITY IMAP4rev1 MOVE UIDPLUS\r\n{tag} OK done\r\n",
            '/^LIST "" "\*"$/' => "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n{tag} OK done\r\n",
            '/^SELECT "INBOX"$/' => "* OK [UIDVALIDITY 1700000000] ok\r\n{tag} OK [READ-WRITE] selected\r\n",
            '/^UID SEARCH SINCE 19-Nov-2026$/' => "* SEARCH 7\r\n{tag} OK searched\r\n",
            '/^UID FETCH 7 \(INTERNALDATE BODY\.PEEK\[HEADER\]\)$/' => '* 1 FETCH (UID 7 BODY[HEADER] {'.strlen($head)."}\r\n$head)\r\n{tag} OK done\r\n",
            '/^UID FETCH 7 \(BODYSTRUCTURE\)$/' => "* 1 FETCH (UID 7 BODYSTRUCTURE $structure)\r\n{tag} OK done\r\n",
        ]]]]);

        try {
            $client = new ImapEngineClient(new AddressGuard(fn (string $host): array => ['127.0.0.1']));
            $client->connect(new MailboxTarget('mail.example.test', $server->port(), 'none', true, 'probe@example.test', 'Tajne-heslo-123'), 5, microtime(true) + 20);
            $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
            $delivered = $client->headers(7)?->fromAddress;
            $inner = collect($client->structure(7) ?? [])->firstWhere('filename', 'INV-2026-001.pdf')?->envelope?->fromAddress;
            $client->close();
        } finally {
            $server->stop();
        }

        $this->assertSame(['"invoices@acme.example"@evil.test', 'invoices@acme.example@evil.test'], [$delivered, $inner], 'The adapter keeps the forged local part.');

        foreach ([$delivered, $inner] as $address) {
            $results = collect(app(RuleEngine::class)->evaluate(new RuleSubject('a.pdf', null, null, $address))['results'])->mapWithKeys(fn (array $r) => [$r['rule']->name => $r['result']])->all();
            $this->assertSame(['adresa' => 'not_matched', 'domena' => 'not_matched', 'zacatek domeny' => 'not_matched'], $results, (string) $address);
        }
    }

    public function test_a_condition_on_a_source_the_item_does_not_have_holds_only_negated(): void
    {
        foreach (['sender', 'subject', 'mail_account'] as $source) {
            $this->classificationRule("$source obsahuje", [[$source, 'contains_any', 'spam']]);
            $this->classificationRule("$source neobsahuje", [[$source, 'contains_any', 'spam', true]]);
            $this->classificationRule("$source vyraz", [[$source, 'regex', '.*']]);
            $this->classificationRule("$source vyraz neplati", [[$source, 'regex', '.*', true]]);
        }
        $this->classificationRule('jen e-mail', [['mail_account', 'contains_any', 'Faktury Acme'], ['text', 'contains_any', 'faktura']]);

        $expected = [];
        foreach (['sender', 'subject', 'mail_account'] as $source) {
            $expected += ["$source obsahuje" => 'not_matched', "$source neobsahuje" => 'matched', "$source vyraz" => 'not_matched', "$source vyraz neplati" => 'matched'];
        }

        $this->assertSame([...$expected, 'jen e-mail' => 'not_matched'], $this->results($this->folderItem(), 'faktura spam'), 'Refinement 9 (H8): like a text condition on an item without text.');
        $this->assertSame('sender neobsahuje', app(RuleEngine::class)->evaluate(new RuleSubject('a.pdf', 'faktura'))['winner']?->name, '"Sender does not contain spam" fits every file from the folder.');

        $mail = $this->results($this->mailItem(['mail_from_address' => 'spam@spam.test', 'mail_from_name' => null, 'mail_subject' => 'spam']), 'faktura');
        $this->assertSame(['matched', 'not_matched', 'matched', 'not_matched'], [$mail['sender obsahuje'], $mail['sender neobsahuje'], $mail['subject obsahuje'], $mail['subject neobsahuje']]);
        $this->assertSame(['not_matched', 'matched', 'matched'], [$mail['mail_account obsahuje'], $mail['mail_account neobsahuje'], $mail['jen e-mail']], 'A rule only for email: add a Mailbox condition.');
    }

    public function test_the_subject_is_one_line(): void
    {
        $this->classificationRule('presne', [['subject', 'regex', '^Invoice INV-1$']]);
        $this->classificationRule('slova', [['subject', 'contains_all', 'Invoice INV-1']]);

        $sample = RuleSubject::fromSample('a.pdf', null, null, "Invoice\r\n\tINV-1\n", null);
        $this->assertSame('Invoice INV-1', $sample->subject?->original, 'H9: line breaks and control characters fold to one space.');
        $this->assertSame('presne', app(RuleEngine::class)->evaluate($sample)['winner']?->name);

        $item = $this->mailItem(['mail_subject' => "Invoice\n INV-1"]);
        $this->assertSame(['presne' => 'matched', 'slova' => 'matched'], $this->results($item), 'Also a subject stored on more lines (H9).');
        $this->assertSame('not_matched', $this->results($this->mailItem(['mail_subject' => 'Invoice INV-12']))['slova'], 'A whole word, as in the text.');
    }

    public function test_the_mailbox_condition_finds_the_name_and_the_user_name_also_of_a_deleted_mailbox(): void
    {
        $this->classificationRule('nazev', [['mail_account', 'contains_any', 'faktury acme']]);
        $this->classificationRule('prihlaseni', [['mail_account', 'contains_any', 'faktury@example.test']]);
        $this->classificationRule('prihlaseni vyrazem', [['mail_account', 'regex', '^faktury@example\.test$']]);
        $this->classificationRule('jina', [['mail_account', 'contains_any', 'Jiná schránka']]);
        $item = $this->mailItem(['assigned_to' => ($user = User::factory()->create())->id]);
        $expected = ['nazev' => 'matched', 'prihlaseni' => 'matched', 'prihlaseni vyrazem' => 'matched', 'jina' => 'not_matched'];

        $this->assertSame($expected, $this->results($item));

        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/admin/mail-accounts/{$this->account->id}")->assertNoContent();
        $this->assertSoftDeleted($this->account);
        $this->assertSame($expected, $this->results($item), 'The rules still see the name and the user name of a deleted mailbox.');

        Sanctum::actingAs($user);
        $this->assertSame(['id' => $this->account->id, 'name' => 'Faktury Acme'], $this->getJson("/api/inbox/{$item->id}")->assertOk()->json('data.source.mailbox'), 'The detail keeps the name of the deleted mailbox.');
        $this->assertSame(['id' => $this->account->id, 'name' => 'Faktury Acme'], $this->getJson('/api/inbox')->assertOk()->json('data.0.source.mailbox'), 'And the label in the list.');
    }

    public function test_the_source_of_an_item_is_shown_to_whoever_sees_the_item(): void
    {
        $user = User::factory()->create();
        $mail = $this->mailItem(['assigned_to' => $user->id, 'mail_forwarded_by' => 'kolega@example.test']);
        $folder = $this->folderItem();
        $folder->forceFill(['assigned_to' => $user->id])->save();
        $expected = [
            'kind' => 'mail',
            'from' => ['address' => 'invoices@acme.example', 'name' => 'Acme'],
            'subject' => 'Invoice INV-2026-001',
            'date' => '2026-11-24T15:00:00.000000Z',
            'forwarded_by' => 'kolega@example.test',
            'mailbox' => ['id' => $this->account->id, 'name' => 'Faktury Acme'],
        ];

        Sanctum::actingAs($user);
        $this->assertSame($expected, $this->getJson("/api/inbox/{$mail->id}")->assertOk()->json('data.source'), 'Refinement 6: the user the item is assigned to sees the sender and the subject.');
        $this->assertSame(['kind' => 'folder'], $this->getJson("/api/inbox/{$folder->id}")->assertOk()->json('data.source'));
        $rows = $this->getJson('/api/inbox')->assertOk()->json('data');
        $this->assertSame([$folder->id => ['kind' => 'folder'], $mail->id => $expected], array_combine(array_column($rows, 'id'), array_column($rows, 'source')));

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/inbox/{$mail->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/inbox')->assertOk()->json('data'), 'Who does not see the item does not see its sender.');

        Sanctum::actingAs($this->admin);
        $this->assertSame($expected, $this->getJson("/api/inbox/{$mail->id}")->assertOk()->json('data.source'));
    }

    public function test_the_list_loads_the_mailboxes_at_once(): void
    {
        $other = MailAccount::factory()->create(['name' => 'Druhá']);
        foreach ([$this->account, $other, $this->account] as $account) {
            $this->mailItem(['mail_account_id' => $account->id]);
        }
        $this->folderItem();
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries += str_contains($query->sql, 'mail_accounts') ? 1 : 0;
        });

        Sanctum::actingAs($this->admin);
        $names = array_column(array_column($this->getJson('/api/inbox')->assertOk()->json('data'), 'source'), 'mailbox');

        $this->assertSame(['Faktury Acme', 'Druhá', 'Faktury Acme'], array_column(array_filter($names), 'name'));
        $this->assertSame(1, $queries, 'InboxController::RELATIONS loads mailAccount:id,name once (T13).');
    }

    public function test_the_recompute_loads_the_mailboxes_before_the_rules_see_them(): void
    {
        $type = DocumentType::factory()->create();
        $rule = $this->classificationRule('schranka', [['mail_account', 'contains_any', 'faktury@example.test']], ['document_type_id' => $type->id]);
        $items = collect(range(1, 3))->map(fn () => $this->mailItem(text: 'faktura'));
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries += str_contains($query->sql, 'mail_accounts') ? 1 : 0;
        });

        (new RecomputeSuggestions)->handle(app(InboxClassifier::class), app(InboxTextProcessor::class));

        $this->assertSame(1, $queries, 'The mailbox is loaded with the items, not once per item.');
        foreach ($items as $item) {
            $this->assertSame($rule->id, $item->suggestion()->value('rule_id'));
        }
    }

    public function test_the_external_api_gets_only_the_kind_of_the_source(): void
    {
        $this->client();
        $mail = $this->mailItem(['mail_forwarded_by' => 'kolega@example.test']);
        $folder = $this->folderItem();

        $list = $this->ext()->getJson('/api/ext/v1/inbox')->assertOk();
        $this->assertSame([$folder->id => ['kind' => 'folder'], $mail->id => ['kind' => 'mail']], array_combine(array_column($list->json('data'), 'id'), array_column($list->json('data'), 'source')));
        $detail = $this->ext()->getJson("/api/ext/v1/inbox/{$mail->id}")->assertOk();
        $this->assertSame(['kind' => 'mail'], $detail->json('data.source'));

        foreach ([$list->getContent(), $detail->getContent()] as $body) {
            foreach (['invoices@acme.example', 'Acme', 'Invoice INV-2026-001', 'kolega@example.test', 'Faktury Acme', 'faktury@example.test', '2026-11-24'] as $personal) {
                $this->assertStringNotContainsString($personal, (string) $body, 'P-22, refinement 6: modules never get the sender, the subject, the date or the mailbox.');
            }
        }
    }

    public function test_the_test_tool_takes_the_typed_sender_subject_and_mailbox(): void
    {
        $sender = $this->classificationRule('odesilatel', [['sender', 'contains_any', '@acme.example']]);
        $subject = $this->classificationRule('predmet', [['subject', 'contains_any', 'Invoice INV-2026-001']]);
        $mailbox = $this->classificationRule('schranka', [['mail_account', 'contains_any', 'Faktury Acme']]);
        Sanctum::actingAs($this->admin);
        $winner = fn (array $body): ?int => $this->postJson('/api/classification/test', $body)->assertOk()->json('data.winner.id');

        $this->assertSame($sender->id, $winner(['sender' => 'Acme <invoices@acme.example>']), 'A sender alone is enough, without a sample text.');
        $this->assertSame($sender->id, $winner(['sender' => 'invoices@acme.example', 'text' => 'cokoli']));
        $this->assertSame($subject->id, $winner(['sender' => 'invoices@acme.example.test', 'subject' => 'Invoice INV-2026-001']));
        $this->assertSame($mailbox->id, $winner(['mailbox' => 'Faktury Acme']));
        $this->assertNull($winner(['sender' => '"invoices@acme.example" <x@evil.test>']), 'A forged name does not fulfil an expression with @.');
        $this->assertNull($winner(['text' => 'invoices@acme.example Invoice INV-2026-001 Faktury Acme']), 'A sample text is never the sender, the subject or the mailbox.');

        $this->postJson('/api/classification/test', [])->assertStatus(422)->assertJsonValidationErrors(['inbox_item_id', 'text']);
        $this->postJson('/api/classification/test', ['sender' => str_repeat('a', 321)])->assertStatus(422)->assertJsonValidationErrors('sender');
        $this->postJson('/api/classification/test', ['subject' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('subject');
        $this->postJson('/api/classification/test', ['mailbox' => str_repeat('a', 256)])->assertStatus(422)->assertJsonValidationErrors('mailbox');
        $this->postJson('/api/classification/test', ['sender' => ['x']])->assertStatus(422)->assertJsonValidationErrors('sender');
        $this->postJson('/api/classification/test', ['sender' => str_repeat('a', 320), 'subject' => str_repeat('a', 500), 'mailbox' => str_repeat('a', 255)])->assertOk();
        $this->assertSame(0, AuditEvent::query()->count(), 'The typed values are never audited.');
    }

    public function test_a_typed_sender_is_split_into_the_name_and_the_address(): void
    {
        $split = fn (string $sender): array => [RuleSubject::fromSample('a.pdf', null, $sender, null, null)->senderName?->original, RuleSubject::fromSample('a.pdf', null, $sender, null, null)->senderAddress?->original];

        $this->assertSame(['Acme', 'invoices@acme.example'], $split('Acme <invoices@acme.example>'));
        $this->assertSame(['Acme, s.r.o.', 'invoices@acme.example'], $split(' "Acme, s.r.o." <invoices@acme.example> '));
        $this->assertSame([null, 'invoices@acme.example'], $split('invoices@acme.example'));
        $this->assertSame([null, 'invoices@acme.example'], $split('<invoices@acme.example>'));
        $this->assertSame(['Acme', null], $split('Acme'));
        $this->assertSame([null, null], $split(" \n "));
        $this->assertSame('Faktury', RuleSubject::fromSample('a.pdf', null, null, null, 'Faktury')->mailboxName?->original);
        $this->assertNull(RuleSubject::fromItem($this->folderItem(), null)->senderLine, 'An item from the folder has no message.');
    }

    public function test_rules_on_the_new_sources_can_be_saved_and_are_named_in_both_languages(): void
    {
        $type = DocumentType::factory()->create();
        Sanctum::actingAs($this->admin);

        foreach (['sender', 'subject', 'mail_account'] as $source) {
            $this->postJson('/api/classification-rules', [
                'name' => "Pravidlo $source", 'enabled' => true, 'document_type_id' => $type->id,
                'conditions' => [['source' => $source, 'operator' => 'contains_any', 'value' => 'invoices@acme.example', 'negate' => false]],
            ])->assertCreated()->assertJsonPath('data.conditions.0.source', $source);
        }
        $this->postJson('/api/classification-rules', [
            'name' => 'Neplatný zdroj', 'enabled' => true, 'document_type_id' => $type->id,
            'conditions' => [['source' => 'email', 'operator' => 'contains_any', 'value' => 'a']],
        ])->assertStatus(422)->assertJsonValidationErrors('conditions.0.source');

        foreach (['cs', 'en'] as $locale) {
            $sources = trans('dms.classification.sources', [], $locale);
            $this->assertIsArray($sources);
            $this->assertSame(array_column(ConditionSource::cases(), 'value'), array_keys($sources), "The editor offers every source in $locale.");
            foreach (['sender', 'subject', 'mail_account'] as $source) {
                $this->assertTrue(trans()->hasForLocale("dms.classification.source_hints.$source", $locale));
                $this->assertTrue(trans()->hasForLocale("dms.classification.help.$source", $locale));
            }
            foreach (['label', 'mail', 'mailbox_title', 'sender', 'forwarded_by', 'subject', 'date', 'mailbox'] as $key) {
                $this->assertTrue(trans()->hasForLocale("dms.inbox.source.$key", $locale));
            }
        }
        $this->assertSame(['Odesílatel', 'Předmět', 'Schránka'], [__('dms.classification.sources.sender', [], 'cs'), __('dms.classification.sources.subject', [], 'cs'), __('dms.classification.sources.mail_account', [], 'cs')]);
        $this->assertSame(['Sender', 'Subject', 'Mailbox'], [__('dms.classification.sources.sender', [], 'en'), __('dms.classification.sources.subject', [], 'en'), __('dms.classification.sources.mail_account', [], 'en')]);
        $this->assertSame('Pravidlo jen pro e-mail: přidejte podmínku Schránka.', __('dms.classification.help.mail_only', [], 'cs'));
    }
}
