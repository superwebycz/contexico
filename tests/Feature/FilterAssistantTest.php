<?php

namespace Tests\Feature;

use App\Documents\FilterAssistant;
use App\Enums\ModuleStatus;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Department;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Modules\SettingsSchema;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, part C2: the filter assistant of the Dokumenty list in the core, with the module answering through
 * Http::fake (the answer is written into the bounded body of ModuleClient, as the socket would write it). The module gets
 * exactly the question, the language, today, the catalog (types of the role and of the group, their current fields and
 * options, active departments, statuses, periods, active currencies), the limits and its settings — never a document, a
 * value of its metadata or a name from the register. The catalog is cut to the limits of the module and an empty one asks
 * nothing; the answer goes through the rules of a filter set by hand; every error of the module is explained by its code
 * only, its message never reaches the user or the log; the question is neither stored, logged nor audited; the core
 * limits only questions per minute of a user.
 */
class FilterAssistantTest extends TestCase
{
    use BuildsCounterparties, BuildsListFilters, RefreshDatabase;

    private const CANARY = 'KANAREK-zprava-modulu-5512';

    private const QUESTION = 'faktury po splatnosti KANAREK-otazka-4471';

    /**
     * @var array<array-key, mixed>|string the answer of the module (JSON as an array, a raw body, or "timeout"/"unreachable")
     */
    private array|string $reply = ['status' => 'ok', 'filters' => [], 'dropped' => 0];

    private int $status = 200;

    /**
     * @var list<array{url: string, body: string, timeout: mixed}>
     */
    private array $sent = [];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->admin = User::factory()->admin()->create();
        Http::fake(function (ClientRequest $request, array $options) {
            $this->sent[] = ['url' => $request->url(), 'body' => $request->body(), 'timeout' => $options['timeout'] ?? null];
            if ($this->reply === 'timeout' || $this->reply === 'unreachable') {
                return (Http::failedConnection($this->reply === 'timeout' ? 'cURL error 28: Operation timed out after 20001 milliseconds' : 'cURL error 7: Failed to connect to 127.0.0.1 port 9311'))($request);
            }
            $body = is_string($this->reply) ? $this->reply : (string) json_encode($this->reply);
            if ($this->status === 200) {
                $options['sink']->write($body);
            }

            return Http::response($body, $this->status);
        });
    }

    /**
     * An active module offering the filter assistant; the switch is off by default, as in the AI module.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function module(bool $on = true, array $attributes = [], string $origin = 'http://127.0.0.1:9311'): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'anthropic_api_key', 'label' => 'API klíč', 'type' => 'secret'],
            ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'default' => 'model-a'],
            ['key' => 'filter_assistant', 'label' => 'Asistent filtrů', 'type' => 'boolean', 'default' => false],
        ])['fields'];
        $module = (new Module)->forceFill(['slug' => 'ai-asistent', 'name' => 'AI asistent', 'status' => ModuleStatus::Active,
            'manifest' => ['settings' => $fields, 'setting_groups' => [], 'capabilities' => [['key' => 'filter_assistant', 'setting' => 'filter_assistant']]],
            'webhook_url' => $origin.'/webhook', 'webhook_secret' => 'whsec_asistent-filtru', 'secrets_ack_origin' => $origin,
            'settings' => ['anthropic_api_key' => 'sk-ulozeny-klic', ...($on ? ['filter_assistant' => true] : [])], ...$attributes]);
        $module->save();

        return $module;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function ask(User $user, array $body = []): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/documents/filter-assistant', ['question' => self::QUESTION, ...$body]);
    }

    /**
     * The question the module got last, decoded.
     *
     * @return array<string, mixed>
     */
    private function lastQuestion(): array
    {
        $last = array_slice($this->sent, -1)[0] ?? null;
        $this->assertNotNull($last, 'The module was asked.');

        return (array) json_decode($last['body'], true);
    }

    /**
     * @return list<int>
     */
    private function typesSent(): array
    {
        return array_column((array) $this->lastQuestion()['catalog']['document_types'], 'id');
    }

    private function assertNothingLogged(MockInterface $log): void
    {
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log', 'write', 'channel', 'stack', 'build'] as $method) {
            $log->shouldNotHaveReceived($method);
        }
    }

    /**
     * Nothing of the question stayed anywhere: no audit row, no log, no row of any table.
     */
    private function assertNothingKept(MockInterface $log, int $audits): void
    {
        $this->assertSame($audits, AuditEvent::query()->count(), 'Questions to the assistant are not audited.');
        $this->assertNothingLogged($log);
        $this->assertNowhereInTheDatabase('KANAREK');
    }

    /**
     * The text is in no row of any table (the question is never stored, not even in failed_jobs).
     */
    private function assertNowhereInTheDatabase(string $text): void
    {
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            $rows = (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertStringNotContainsString($text, $rows, "The table $table keeps it.");
        }
    }

    public function test_me_tells_every_user_whether_the_assistant_is_switched_on(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.filter_assistant', false);
        $module = $this->module(false);
        $this->getJson('/api/me')->assertJsonPath('meta.filter_assistant', false);
        $module->forceFill(['settings' => ['filter_assistant' => true]])->save();
        $this->getJson('/api/me')->assertJsonPath('meta.filter_assistant', true);
        $this->assertArrayNotHasKey('reports_available', (array) $this->getJson('/api/me')->json('meta'), 'Reports stay for administrators.');
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/me')->assertJsonPath('meta.filter_assistant', true)->assertJsonPath('meta.reports_available', false);
        $module->forceFill(['status' => ModuleStatus::Inactive])->save();
        $this->getJson('/api/me')->assertJsonPath('meta.filter_assistant', false);
        $module->forceFill(['status' => ModuleStatus::Active])->save();
        config(['contexico.modules.enabled' => false]);
        $this->getJson('/api/me')->assertJsonPath('meta.filter_assistant', false);
        $this->assertSame([], $this->sent, 'Telling asks no module.');
    }

    public function test_the_module_gets_exactly_the_question_and_the_catalog_and_never_a_document_and_nothing_is_kept(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-17 23:30:00', 'UTC'));
        $this->ours();
        $invoice = $this->filterInvoiceType();
        $contract = DocumentType::factory()->create(['name' => 'Smlouva', 'counterparties' => false]);
        $contract->defineFields([
            ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'owner_department', 'name' => 'Oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'signed_by', 'name' => 'Podepsal', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
            ['key' => 'kind', 'name' => 'Druh', 'data_type' => 'select', 'required' => false, 'options' => ['nájemní', 'kupní']],
        ]);
        DocumentType::factory()->create(['name' => 'Archivní', 'active' => false]);
        Department::factory()->create(['name' => 'Zrušené oddělení', 'active' => false]);
        Department::factory()->create(['name' => 'Finanční oddělení']);
        Currency::query()->where('code', 'JPY')->update(['active' => false]);
        $document = $this->filterDocument($invoice, $this->admin, ['supplier' => 'KANAREK-hodnota-4471', 'vs' => '2026001'], name: 'KANAREK-doklad-4471');
        $partner = $this->counterpartyOn($document, 'company 41862739');
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($partner), 'KANAREK-partner-4471 s.r.o.');
        $this->module();
        $this->reply = ['status' => 'ok', 'filters' => [
            'document_type_id' => $invoice->id, 'department_id' => null, 'status' => 'approved', 'partner' => null, 'without_partner' => false,
            'created' => ['period' => 'this_year', 'from' => null, 'to' => null],
            'fields' => [
                ['key' => 'due_date', 'period' => null, 'from' => null, 'to' => '2026-11-17', 'min' => null, 'max' => null, 'currency' => null, 'value' => null, 'contains' => null, 'equals' => null],
                ['key' => 'payment', 'value' => 'nezaplaceno'],
            ],
        ], 'dropped' => 0, 'message' => self::CANARY];
        $audits = AuditEvent::query()->count();
        $user = User::factory()->create();
        $log = Log::spy();

        $this->ask($user, ['tz' => 'Europe/Prague'])->assertOk()->assertExactJson(['data' => [
            'params' => ['document_type_id' => (string) $invoice->id, 'status' => 'approved', 'created_period' => 'this_year', 'fields' => ['due_date' => ['to' => '2026-11-17'], 'payment' => ['value' => 'nezaplaceno']]],
            'partner' => null,
            'dropped' => 0,
            'module' => ['slug' => 'ai-asistent', 'name' => 'AI asistent'],
        ]]);

        $this->assertCount(1, $this->sent);
        $this->assertSame('http://127.0.0.1:9311/filter-assistant', $this->sent[0]['url']);
        $this->assertSame(20, $this->sent[0]['timeout'], 'The core waits 20 s.');
        $departments = array_values(array_map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name], Department::query()->where('active', true)->orderBy('name')->orderBy('id')->get()->all()));
        $this->assertContains(['id' => Department::query()->where('name', 'Finanční oddělení')->value('id'), 'name' => 'Finanční oddělení'], $departments);
        $this->assertSame([
            'question' => self::QUESTION,
            'locale' => 'cs',
            'today' => '2026-11-18',
            'catalog' => [
                'document_types' => [
                    ['id' => $invoice->id, 'name' => 'Faktura', 'partners' => true, 'fields' => [
                        ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date'],
                        ['key' => 'amount_due', 'name' => 'Celkem k úhradě', 'data_type' => 'amount'],
                        ['key' => 'supplier', 'name' => 'Dodavatel', 'data_type' => 'text'],
                        ['key' => 'vs', 'name' => 'Variabilní symbol', 'data_type' => 'text'],
                        ['key' => 'payment', 'name' => 'Úhrada', 'data_type' => 'select', 'options' => ['zaplaceno', 'nezaplaceno']],
                    ]],
                    ['id' => $contract->id, 'name' => 'Smlouva', 'partners' => false, 'fields' => [
                        ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text'],
                        ['key' => 'kind', 'name' => 'Druh', 'data_type' => 'select', 'options' => ['nájemní', 'kupní']],
                    ]],
                ],
                'departments' => $departments,
                'statuses' => [['key' => 'draft', 'label' => 'Koncept'], ['key' => 'in_approval', 'label' => 'Ve schvalování'], ['key' => 'approved', 'label' => 'Schváleno'], ['key' => 'rejected', 'label' => 'Zamítnuto']],
                'periods' => ['this_month', 'last_month', 'this_quarter', 'this_year'],
                'currencies' => array_values(array_diff(['CZK', 'EUR', 'USD', 'GBP', 'JPY', 'CNY', 'AUD', 'CAD', 'CHF', 'HKD', 'SGD', 'SEK', 'KRW', 'NOK', 'NZD', 'INR', 'MXN', 'TWD', 'ZAR', 'BRL', 'DKK'], ['JPY'])),
            ],
            'limits' => ['seconds' => 20, 'bytes' => 65536],
            'settings' => ['anthropic_api_key' => 'sk-ulozeny-klic', 'model' => 'model-a', 'filter_assistant' => true],
        ], $this->lastQuestion(), 'Exactly the question, the language, today in the zone of the browser, the catalog, the limits and the settings.');
        foreach (['KANAREK-doklad', 'KANAREK-hodnota', 'KANAREK-partner', '2026001', 'Archivní', 'Zrušené', 'Oddělení', 'Podepsal', 'JPY'] as $never) {
            $this->assertStringNotContainsString($never, $this->sent[0]['body'], "$never never goes to the module.");
        }

        $this->assertSame($audits, AuditEvent::query()->count(), 'Asking is not audited.');
        $this->assertNothingLogged($log);
        $this->assertNowhereInTheDatabase('KANAREK-otazka');

        app()->setLocale('en');
        $this->app['auth']->forgetGuards();
        $user->forceFill(['locale' => 'en'])->save();
        $this->ask($user, ['tz' => 'Europe/Prague'])->assertOk();
        $this->assertSame('en', $this->lastQuestion()['locale']);
        $this->assertSame(['key' => 'approved', 'label' => 'Approved'], $this->lastQuestion()['catalog']['statuses'][2], 'Statuses in the language of the user.');
    }

    public function test_the_catalog_has_only_the_types_of_the_role_of_the_group_or_the_chosen_type(): void
    {
        $this->module();
        $invoice = $this->partyType('Faktura');
        $contract = $this->partyType('Smlouva');
        $contract->defineFields([['key' => 'secret_field', 'name' => 'Pole mimo roli', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $order = $this->partyType('Objednávka');
        $inactive = DocumentType::factory()->create(['name' => 'Stará faktura', 'active' => false]);
        $user = $this->userOfTypes($invoice, $order, $inactive);
        $group = function (DocumentType ...$types): int {
            $group = DocumentGroup::query()->create(['name' => 'Skupina '.count($types).uniqid(), 'name_key' => uniqid(), 'sort_order' => 1]);
            foreach ($types as $type) {
                $type->forceFill(['group_id' => $group->id])->save();
            }

            return $group->id;
        };
        $contracts = $group($contract);
        $mixed = $group($invoice, $this->partyType('Nájemní smlouva'));

        $this->ask($user)->assertOk();
        $this->assertSame([$invoice->id, $order->id], $this->typesSent(), 'Active types of the role, by name.');
        $this->assertStringNotContainsString('secret_field', $this->sent[0]['body']);
        $this->ask($user, ['group_id' => $mixed])->assertOk();
        $this->assertSame([$invoice->id], $this->typesSent(), 'Of the group, by the rule of the list.');
        $this->ask($user, ['document_type_id' => $order->id])->assertOk();
        $this->assertSame([$order->id], $this->typesSent(), 'Only the chosen type.');
        $this->ask($this->admin, ['group_id' => $contracts])->assertOk();
        $this->assertSame([$contract->id], $this->typesSent());
        $count = count($this->sent);

        $this->ask($user, ['group_id' => $contracts])->assertNotFound();
        $this->ask($user, ['group_id' => 999999])->assertNotFound();
        $answers = [];
        foreach ([$contract->id, $inactive->id, 999999] as $type) {
            $answers[] = $this->ask($user, ['document_type_id' => $type])->assertStatus(422)->assertJsonValidationErrors('document_type_id')->json();
        }
        $this->assertSame(array_fill(0, 3, $answers[2]), $answers, 'A type outside the role, an inactive and a missing type answer alike.');
        $this->ask($user, ['group_id' => $mixed, 'document_type_id' => $order->id])->assertStatus(422)->assertJsonValidationErrors('document_type_id');
        $this->assertCount($count, $this->sent, 'Refused questions ask nothing.');
    }

    public function test_an_empty_catalog_answers_without_asking_the_module(): void
    {
        $this->module();
        $this->partyType('Faktura');
        $role = Role::query()->create(['name' => 'Bez typů', 'name_key' => 'bez-typu', 'all_types' => false, 'sees_all_documents' => true]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->ask($user)->assertOk()->assertExactJson(['data' => ['params' => [], 'partner' => null, 'dropped' => 0, 'module' => ['slug' => 'ai-asistent', 'name' => 'AI asistent']]]);
        $this->assertStringContainsString('"params":{}', (string) $this->ask($user)->getContent());
        $this->assertSame([], $this->sent, 'Nothing to ask about: the limits of the module are not used.');
        Http::assertNothingSent();
    }

    public function test_the_catalog_is_cut_to_the_limits_of_the_module(): void
    {
        $this->module();
        $first = DocumentType::factory()->create(['name' => 'Aaa typ']);
        $first->defineFields([
            ...array_map(fn (int $i) => ['key' => 'pole_'.$i, 'name' => 'Pole '.$i, 'data_type' => 'text', 'required' => false, 'options' => null], range(1, 100)),
            ['key' => 'volba', 'name' => 'Volba', 'data_type' => 'select', 'required' => false, 'options' => array_map(fn (int $i) => 'volba '.$i, range(1, 51))],
        ]);
        $choices = DocumentType::factory()->create(['name' => 'Aab typ']);
        $choices->defineFields([['key' => 'volba', 'name' => 'Volba', 'data_type' => 'select', 'required' => false, 'options' => array_map(fn (int $i) => 'volba '.$i, range(1, 51))]]);
        DocumentType::factory()->count(100)->sequence(fn (Sequence $sequence) => ['name' => 'Typ '.$sequence->index])->create();
        Department::factory()->count(201)->create();

        $this->ask($this->admin)->assertOk();
        $catalog = $this->lastQuestion()['catalog'];
        $this->assertCount(FilterAssistant::MAX_TYPES, $catalog['document_types'], '102 types → 100.');
        $this->assertSame([$first->id, $choices->id], [$catalog['document_types'][0]['id'], $catalog['document_types'][1]['id']]);
        $this->assertCount(FilterAssistant::MAX_FIELDS, $catalog['document_types'][0]['fields'], '101 fields → 100.');
        $this->assertSame('pole_100', $catalog['document_types'][0]['fields'][99]['key']);
        $this->assertCount(FilterAssistant::MAX_OPTIONS, $catalog['document_types'][1]['fields'][0]['options'], '51 options → 50.');
        $this->assertCount(FilterAssistant::MAX_DEPARTMENTS, $catalog['departments'], '201+ departments → 200.');
        $this->assertSame([100, 100, 50, 200], [FilterAssistant::MAX_TYPES, FilterAssistant::MAX_FIELDS, FilterAssistant::MAX_OPTIONS, FilterAssistant::MAX_DEPARTMENTS]);
    }

    public function test_a_question_larger_than_the_module_accepts_is_not_sent(): void
    {
        $this->module();
        foreach (['A', 'B', 'C'] as $letter) {
            DocumentType::factory()->create(['name' => 'Typ '.$letter])->defineFields(array_map(
                fn (int $i) => ['key' => 'pole_'.$i, 'name' => str_repeat('Dlouhý název pole ', 13).$i, 'data_type' => 'text', 'required' => false, 'options' => null],
                range(1, 100),
            ));
        }
        $audits = AuditEvent::query()->count();
        $log = Log::spy();

        $this->ask($this->admin)->assertStatus(422)->assertExactJson(['error' => ['code' => 'request_too_large', 'message' => 'Katalog je pro asistenta příliš velký. Vyberte nejdřív typ.']]);
        $this->assertSame([], $this->sent);
        $this->ask($this->admin, ['document_type_id' => DocumentType::query()->where('name', 'Typ A')->value('id')])->assertOk();
        $this->assertCount(1, $this->sent, 'With a type chosen the catalog fits.');
        $this->assertNothingKept($log, $audits);
    }

    public function test_the_answer_goes_through_the_rules_of_the_list_and_invalid_parts_are_dropped(): void
    {
        $invoice = $this->filterInvoiceType();
        $hidden = $this->partyType('Smlouva');
        $inactive = Department::factory()->create(['active' => false]);
        $user = $this->userOfTypes($invoice);
        $this->module();
        $this->reply = ['status' => 'ok', 'filters' => [
            'document_type_id' => $invoice->id,
            'department_id' => $inactive->id,
            'status' => 'archived',
            'partner' => null,
            'without_partner' => 'yes',
            'created' => ['period' => 'this_year', 'from' => '2026-01-01', 'to' => null],
            'created_by' => $this->admin->id,
            'related_to' => 5,
            'linked' => 'with',
            'fields' => [
                ['key' => 'due_date', 'from' => '2026-02-30', 'to' => '2026-11-17'],
                ['key' => 'amount_due', 'currency' => 'EUR', 'min' => 1000, 'max' => 5000.5],
                ['key' => 'supplier', 'min' => '5'],
                ['key' => 'nonexistent', 'value' => 'x'],
                ['key' => 'payment', 'value' => 'zaplaceno'],
                'garbage',
            ],
        ], 'dropped' => 2];

        $this->ask($user)->assertOk()->assertExactJson(['data' => [
            'params' => ['document_type_id' => (string) $invoice->id, 'created_period' => 'this_year', 'fields' => ['due_date' => ['to' => '2026-11-17'], 'amount_due' => ['currency' => 'EUR', 'min' => '1000', 'max' => '5000.5'], 'payment' => ['value' => 'zaplaceno']]],
            'partner' => null,
            'dropped' => 10,
            'module' => ['slug' => 'ai-asistent', 'name' => 'AI asistent'],
        ]]);

        $this->reply = ['status' => 'ok', 'filters' => ['document_type_id' => $hidden->id, 'fields' => [['key' => 'due_date', 'to' => '2026-11-17']]], 'dropped' => -3];
        $this->ask($user)->assertOk()->assertJsonPath('data.params', [])->assertJsonPath('data.dropped', 2);
        $this->reply = ['status' => 'ok', 'filters' => [], 'dropped' => 0];
        $this->ask($user)->assertOk()->assertJsonPath('data.params', [])->assertJsonPath('data.dropped', 0);

        $this->reply = ['status' => 'ok', 'filters' => ['document_type_id' => null, 'fields' => [['key' => 'payment', 'value' => 'zaplaceno']]], 'dropped' => 0];
        $this->ask($user, ['document_type_id' => $invoice->id])->assertOk()
            ->assertJsonPath('data.params', ['document_type_id' => (string) $invoice->id, 'fields' => ['payment' => ['value' => 'zaplaceno']]])->assertJsonPath('data.dropped', 0);
    }

    public function test_every_error_of_the_module_and_of_the_client_has_its_status_and_text_of_the_core(): void
    {
        $this->partyType('Faktura');
        $this->module();
        $user = User::factory()->create();
        $audits = AuditEvent::query()->count();
        config(['contexico.documents.filter_assistant_per_minute' => 100]);
        $timeout = 'Asistent neodpověděl včas. Zkuste to znovu, nebo nastavte filtry ručně.';
        $cases = [
            'disabled' => [['status' => 'error', 'error' => 'disabled', 'message' => self::CANARY], 200, 422, 'unsupported', 'Asistent filtrů není zapnutý.'],
            'invalid_question' => [['status' => 'error', 'error' => 'invalid_question', 'message' => self::CANARY], 200, 422, 'invalid_question', 'Katalog je pro asistenta příliš velký. Vyberte nejdřív typ.'],
            'limit_reached' => [['status' => 'error', 'error' => 'limit_reached', 'message' => self::CANARY], 200, 502, 'limit_reached', 'Limit AI modulu je vyčerpaný. Zkuste to později, nebo nastavte filtry ručně.'],
            'not_configured' => [['status' => 'error', 'error' => 'not_configured', 'message' => self::CANARY], 200, 502, 'not_configured', 'AI modul není nastavený. Obraťte se na správce.'],
            'timeout' => [['status' => 'error', 'error' => 'timeout', 'message' => self::CANARY], 200, 502, 'timeout', $timeout],
            'provider_error' => [['status' => 'error', 'error' => 'provider_error', 'message' => self::CANARY], 200, 502, 'provider_error', 'AI modul selhal. Zkuste to později, nebo nastavte filtry ručně.'],
            'unknown code' => [['status' => 'error', 'error' => 'quota_'.self::CANARY, 'message' => self::CANARY], 200, 502, 'module_error', 'Modul vrátil chybu.'],
            'code not a string' => [['status' => 'error', 'error' => ['x'], 'message' => self::CANARY], 200, 502, 'module_error', 'Modul vrátil chybu.'],
            'unknown status' => [['status' => 'thinking', 'message' => self::CANARY], 200, 502, 'invalid_answer', 'Asistent vrátil odpověď, které Contexico nerozumí.'],
            'no status' => [['filters' => [], 'message' => self::CANARY], 200, 502, 'invalid_answer', 'Asistent vrátil odpověď, které Contexico nerozumí.'],
            'filters not an object' => [['status' => 'ok', 'filters' => 'faktury', 'message' => self::CANARY], 200, 502, 'invalid_answer', 'Asistent vrátil odpověď, které Contexico nerozumí.'],
            'not JSON' => ['<html>'.self::CANARY.'</html>', 200, 502, 'invalid_answer', 'Asistent vrátil odpověď, které Contexico nerozumí.'],
            'HTTP 500' => [['message' => self::CANARY], 500, 502, 'module_error', 'Modul vrátil chybu.'],
            'signature refused' => [['message' => self::CANARY], 401, 502, 'module_rejected_signature', 'Modul odmítl podpis — má v konfiguraci aktuální podpisové tajemství?'],
            'core limit of 20 s' => ['timeout', 200, 502, 'timeout', $timeout],
            'unreachable' => ['unreachable', 200, 502, 'module_unreachable', 'Modul neodpovídá — běží jeho služba (příkaz serve)?'],
        ];
        $log = Log::spy();
        foreach ($cases as $case => [$reply, $status, $http, $code, $message]) {
            $this->reply = $reply;
            $this->status = $status;
            $response = $this->ask($user)->assertStatus($http)->assertExactJson(['error' => ['code' => $code, 'message' => $message]]);
            $this->assertStringNotContainsString('KANAREK', (string) $response->getContent(), "$case: the message of the module never reaches the user.");
        }
        $this->assertCount(count($cases), $this->sent);
        $this->assertNothingLogged($log);
        $this->assertSame($audits, AuditEvent::query()->count(), 'Errors are not audited.');
        $this->assertNowhereInTheDatabase('KANAREK');

        app()->setLocale('en');
        $this->reply = ['status' => 'error', 'error' => 'limit_reached'];
        $this->status = 200;
        $user->forceFill(['locale' => 'en'])->save();
        $this->ask($user)->assertStatus(502)->assertExactJson(['error' => ['code' => 'limit_reached', 'message' => 'The limit of the AI module is used up. Try again later, or set the filters by hand.']]);
    }

    public function test_the_assistant_answers_unsupported_whenever_it_is_off_and_asks_nothing(): void
    {
        $this->partyType('Faktura');
        $user = User::factory()->create();
        $unsupported = ['error' => ['code' => 'unsupported', 'message' => 'Asistent filtrů není zapnutý.']];
        $audits = AuditEvent::query()->count();
        $log = Log::spy();

        $this->ask($user)->assertStatus(422)->assertExactJson($unsupported);
        $module = $this->module(false);
        $this->ask($user)->assertStatus(422)->assertExactJson($unsupported);
        $module->forceFill(['settings' => ['filter_assistant' => true], 'status' => ModuleStatus::Inactive])->save();
        $this->ask($user)->assertStatus(422)->assertExactJson($unsupported);
        $module->forceFill(['status' => ModuleStatus::Active])->save();
        config(['contexico.modules.enabled' => false]);
        $this->ask($user)->assertStatus(422)->assertExactJson($unsupported);
        $this->assertSame([], $this->sent);

        config(['contexico.modules.enabled' => true]);
        $module->forceFill(['webhook_url' => null, 'webhook_secret' => null]);
        $types = app(FilterAssistant::class)->types($user, null, null);
        $this->assertSame(['ok' => false, 'error' => 'unsupported'], app(FilterAssistant::class)->propose($module, $user, self::QUESTION, $types, 'UTC'), 'A module deactivated between loading the page and the click.');
        $this->assertSame([], $this->sent);
        $this->assertNothingKept($log, $audits);
    }

    public function test_a_key_goes_to_a_module_outside_the_network_only_over_https(): void
    {
        $this->partyType('Faktura');
        $this->module(true, [], 'http://93.184.216.34:9311');
        $audits = AuditEvent::query()->count();
        $log = Log::spy();

        $this->ask($this->admin)->assertStatus(422)->assertExactJson(['error' => ['code' => 'insecure_remote', 'message' => __('dms.modules.insecure_remote')]]);
        $this->assertSame([], $this->sent);
        $this->assertNothingKept($log, $audits);
    }

    public function test_the_question_and_the_zone_are_checked_before_anything_is_asked(): void
    {
        $this->partyType('Faktura');
        $this->module();
        Sanctum::actingAs($this->admin);
        $audits = AuditEvent::query()->count();
        $log = Log::spy();

        $this->postJson('/api/documents/filter-assistant', [])->assertStatus(422)->assertJsonValidationErrors('question');
        $this->postJson('/api/documents/filter-assistant', ['question' => '   '])->assertStatus(422)->assertJsonValidationErrors('question');
        $this->postJson('/api/documents/filter-assistant', ['question' => ['faktury']])->assertStatus(422)->assertJsonValidationErrors('question');
        $this->postJson('/api/documents/filter-assistant', ['question' => 'KANAREK-'.str_repeat('x', 293)])->assertStatus(422)->assertJsonValidationErrors('question');
        $this->postJson('/api/documents/filter-assistant', ['question' => 'faktury', 'tz' => 'Mars/Olympus'])->assertStatus(422)->assertJsonValidationErrors('tz');
        $this->postJson('/api/documents/filter-assistant', ['question' => 'faktury', 'group_id' => 'x'])->assertStatus(422)->assertJsonValidationErrors('group_id');
        $this->assertSame([], $this->sent);
        $this->postJson('/api/documents/filter-assistant', ['question' => 'KANAREK-'.str_repeat('x', 292)])->assertOk();
        $this->assertCount(1, $this->sent);
        $this->assertNothingKept($log, $audits);
        $this->getJson('/api/documents/filter-assistant?question=faktury')->assertStatus(405);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/documents/filter-assistant', ['question' => 'faktury'])->assertUnauthorized();
    }

    public function test_the_core_limits_only_questions_per_minute_of_each_user(): void
    {
        $this->partyType('Faktura');
        $this->module();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $audits = AuditEvent::query()->count();
        $log = Log::spy();

        for ($i = 0; $i < 10; $i++) {
            $this->ask($a)->assertOk();
        }
        $this->ask($a)->assertStatus(429);
        $this->ask($b)->assertOk();
        $this->assertCount(11, $this->sent, 'The eleventh question of A did not reach the module.');
        $this->travel(61)->seconds();
        $this->ask($a)->assertOk();
        $this->assertNothingKept($log, $audits);

        $request = Request::create('/api/documents/filter-assistant', 'POST');
        $request->setUserResolver(fn () => $a);
        $limiter = RateLimiter::limiter('filter-assistant');
        $this->assertNotNull($limiter);
        $limit = $limiter($request);
        $this->assertInstanceOf(Limit::class, $limit, 'One limit, not a list: no hourly or daily limit.');
        $this->assertSame([10, 60, (string) $a->id], [$limit->maxAttempts, $limit->decaySeconds, (string) $limit->key]);
        $this->assertSame(10, config('contexico.documents.filter_assistant_per_minute'));
    }

    public function test_the_texts_of_the_assistant_say_what_the_module_gets(): void
    {
        $this->assertSame('Otázku a seznam typů, polí (i voleb výběrových polí), oddělení a stavů dostane AI modul. Registr obchodních partnerů se modelu neposílá; jméno, které napíšete do otázky, ano. Obsah dokladů se neposílá. Podle nastavení modulu může model běžet mimo vaši síť.', __('dms.documents.assistant.privacy'));
        $this->assertSame('The AI module receives your question and the list of types, fields (including the options of choice fields), departments and statuses. The register of business partners is not sent to the model; a name you type into the question is. The content of documents is not sent. Depending on the module settings, the model may run outside your network.', __('dms.documents.assistant.privacy', [], 'en'));
        $this->assertSame('Příliš mnoho dotazů na asistenta. Zkuste to za minutu, nebo nastavte filtry ručně.', __('dms.documents.assistant.too_many'));
        $this->assertSame('Z otázky se nepodařilo poznat žádný filtr.', __('dms.documents.assistant.no_filters'));
    }
}
