<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\DocumentFilter;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 26, part A: the API of the personal filters (/api/document-filters, the {documentFilter} binding of the
 * owner, /api/me meta.document_filters) and DocumentFilterLibrary behind it — the exact answers, the name and its key,
 * the criteria in the canonical form without the keys that are not stored, the sort, the limit of 30, the order, the
 * isolation of the owners, the order of 429, 404 and 422, and no audit. The problems of stored criteria against the
 * verification set of part 0 are in DocumentFilterProblemsTest.
 */
class DocumentFilterApiTest extends TestCase
{
    use BuildsListFilters, RefreshDatabase;

    private User $jana;

    private User $petr;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->jana = User::factory()->create(['name' => 'Jana', 'email' => 'jana@example.test']);
        $this->petr = User::factory()->create(['name' => 'Petr', 'email' => 'petr@example.test']);
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
    }

    public function test_a_filter_is_created_listed_shown_changed_renamed_reordered_and_deleted(): void
    {
        Sanctum::actingAs($this->jana);
        $type = (string) $this->invoice->id;

        $created = $this->postJson('/api/document-filters', ['name' => "  Faktury \t ve schvalování ", 'criteria' => ['status' => 'in_approval', 'document_type_id' => $this->invoice->id]]);
        $first = (int) $created->json('data.id');
        $created->assertCreated()->assertExactJson(['data' => ['id' => $first, 'name' => 'Faktury ve schvalování', 'criteria' => ['document_type_id' => $type, 'status' => 'in_approval'], 'sort' => null, 'problems' => []]]);
        $searched = $this->postJson('/api/document-filters', ['name' => 'Netkraj', 'criteria' => ['q' => 'Netkraj'], 'sort' => 'created_at']);
        $second = (int) $searched->json('data.id');
        $searched->assertCreated()->assertExactJson(['data' => ['id' => $second, 'name' => 'Netkraj', 'criteria' => ['q' => 'Netkraj'], 'sort' => 'created_at', 'problems' => []]]);

        $this->getJson('/api/document-filters')->assertOk()->assertExactJson(['data' => [['id' => $first, 'name' => 'Faktury ve schvalování'], ['id' => $second, 'name' => 'Netkraj']]]);
        $this->getJson("/api/document-filters/$first")->assertOk()->assertExactJson(['data' => ['id' => $first, 'name' => 'Faktury ve schvalování', 'criteria' => ['document_type_id' => $type, 'status' => 'in_approval'], 'sort' => null, 'problems' => []]]);

        $this->putJson("/api/document-filters/$second", ['criteria' => ['q' => 'Netkraj', 'literal' => '1'], 'sort' => '-created_at'])->assertOk()
            ->assertExactJson(['data' => ['id' => $second, 'name' => 'Netkraj', 'criteria' => ['q' => 'Netkraj', 'literal' => '1'], 'sort' => '-created_at', 'problems' => []]]);
        $this->putJson("/api/document-filters/$second", ['name' => 'Hledání Netkraj'])->assertOk()
            ->assertExactJson(['data' => ['id' => $second, 'name' => 'Hledání Netkraj', 'criteria' => ['q' => 'Netkraj', 'literal' => '1'], 'sort' => '-created_at', 'problems' => []]]);
        $this->putJson("/api/document-filters/$first", ['name' => 'Schvalované faktury', 'criteria' => ['status' => 'approved', 'document_type_id' => $type]])->assertOk()
            ->assertExactJson(['data' => ['id' => $first, 'name' => 'Schvalované faktury', 'criteria' => ['document_type_id' => $type, 'status' => 'approved'], 'sort' => null, 'problems' => []]]);

        $this->assertSame([['id' => $second, 'name' => 'Hledání Netkraj'], ['id' => $first, 'name' => 'Schvalované faktury']],
            $this->postJson('/api/document-filters/reorder', ['ids' => [$second, $first]])->assertOk()->assertJsonCount(1)->json('data'));
        $this->assertSame([[$second, 1, 'hledani netkraj'], [$first, 2, 'schvalovane faktury']], DocumentFilter::query()->orderBy('sort_order')->get()
            ->map(fn (DocumentFilter $filter) => [$filter->id, $filter->sort_order, $filter->name_key])->all());

        $this->deleteJson("/api/document-filters/$second")->assertNoContent();
        $this->getJson("/api/document-filters/$second")->assertNotFound();
        $this->deleteJson("/api/document-filters/$second")->assertNotFound();
        $this->getJson('/api/document-filters')->assertOk()->assertExactJson(['data' => [['id' => $first, 'name' => 'Schvalované faktury']]]);
        $third = (int) $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        $this->assertSame([$first, $third], array_column((array) $this->getJson('/api/document-filters')->json('data'), 'id'), 'A new filter goes last.');
    }

    public function test_the_name_is_required_trimmed_at_most_60_characters_and_unique_per_owner_regardless_of_case_and_diacritics(): void
    {
        Sanctum::actingAs($this->jana);
        $criteria = ['status' => 'draft'];
        $attribute = __('dms.document_filters.attributes.name');
        foreach ([
            'missing' => [[], __('validation.required', ['attribute' => $attribute])],
            'empty' => [['name' => ''], __('validation.required', ['attribute' => $attribute])],
            'only spaces' => [['name' => " \t\n "], __('validation.required', ['attribute' => $attribute])],
            'a list' => [['name' => ['Faktury']], __('validation.string', ['attribute' => $attribute])],
            'a number' => [['name' => 5], __('validation.string', ['attribute' => $attribute])],
            '61 characters' => [['name' => str_repeat('ř', 61)], __('validation.max.string', ['attribute' => $attribute, 'max' => 60])],
        ] as $case => [$body, $message]) {
            $this->postJson('/api/document-filters', [...$body, 'criteria' => $criteria])->assertUnprocessable()->assertExactJson(['message' => $message, 'errors' => ['name' => [$message]]]);
        }
        $this->assertSame(0, DocumentFilter::query()->count());

        foreach ([str_repeat('ř', 60), str_repeat('🧾', 60), '  Faktury   2026 ', "<script>alert('x')</script>\"; DROP TABLE users; --"] as $name) {
            $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => $criteria])->assertCreated()->assertJsonPath('data.name', $name === '  Faktury   2026 ' ? 'Faktury 2026' : $name);
        }
        $this->assertSame("<script>alert('x')</script>\"; DROP TABLE users; --", DocumentFilter::query()->where('name', 'like', '<script>%')->value('name'), 'HTML and SQL are kept as written.');
        $spaced = $this->postJson('/api/document-filters', ['name' => str_repeat('ř', 30).str_repeat(" \t", 20).str_repeat('ř', 29), 'criteria' => $criteria])->assertCreated()
            ->assertJsonPath('data.name', str_repeat('ř', 30).' '.str_repeat('ř', 29));
        $this->putJson('/api/document-filters/'.(int) $spaced->json('data.id'), ['name' => implode(" \t \n ", ['Faktury', 'přijaté', 'od', 'dodavatelů', 'v', 'roce', '2026', 'a', 'starší'])])->assertOk()
            ->assertJsonPath('data.name', 'Faktury přijaté od dodavatelů v roce 2026 a starší');
        $this->assertSame('Faktury přijaté od dodavatelů v roce 2026 a starší', DocumentFilter::query()->whereKey((int) $spaced->json('data.id'))->value('name'),
            'The limit of 60 characters counts the name after collapsing its spaces.');

        $taken = __('dms.document_filters.errors.name_taken');
        foreach (['FAKTURY 2026', 'Fakturý 2026', " faktury \n 2026"] as $name) {
            $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => $criteria])->assertUnprocessable()->assertExactJson(['message' => $taken, 'errors' => ['name' => [$taken]]]);
        }
        foreach ([['🧾', 201], ['📄', 201], [' 🧾 ', 422], ['請求書', 201], ['領収書', 201], ['請求書', 422], ['Счета', 201], ['СЧЕТА', 422], ['Sčeta', 422]] as [$name, $status]) {
            $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => $criteria])->assertStatus($status);
        }
        $this->assertSame(['🧾', '📄', '請求書', '領収書', 'sceta'], DocumentFilter::query()->whereIn('name', ['🧾', '📄', '請求書', '領収書', 'Счета'])->orderBy('id')->pluck('name_key')->all(),
            'A name without an ASCII form is compared in lower case (refinement 5).');
        foreach ([['請求書 2026', 201], ['領収書 2026', 201], ['2026', 201], ['Faktury', 201], ['Faktury 🧾', 201], ['FAKTURY 🧾', 422], ['Faktury 📄', 201], ['🧾 Faktury', 201],
            ['Faktury 🧾 2026', 201], ['faktury  🧾  2026', 422], ['Rechnung ✓ A', 201], ['Rechnung ✗ A', 201], ['RECHNUNG ✓ á', 422]] as [$name, $status]) {
            $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => $criteria])->assertStatus($status);
        }
        $mixed = ['請求書 2026', '領収書 2026', '2026', 'Faktury 🧾', 'Faktury 📄', '🧾 Faktury', 'Faktury 🧾 2026', 'Rechnung ✓ A', 'Rechnung ✗ A'];
        $this->assertSame(['請求書 2026', '領収書 2026', '2026', 'faktury 🧾', 'faktury 📄', '🧾 faktury', 'faktury 🧾 2026', 'rechnung ✓ a', 'rechnung ✗ a'],
            DocumentFilter::query()->whereIn('name', $mixed)->orderBy('id')->pluck('name_key')->all(), 'A mixed name keeps the characters without an ASCII form, so only case and diacritics are ignored.');

        $own = (int) DocumentFilter::query()->where('name', 'Faktury 2026')->value('id');
        $this->putJson("/api/document-filters/$own", ['name' => 'FAKTURY 2026'])->assertOk()->assertJsonPath('data.name', 'FAKTURY 2026');
        $this->putJson("/api/document-filters/$own", ['name' => '請求書'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("/api/document-filters/$own", ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('FAKTURY 2026', DocumentFilter::query()->whereKey($own)->value('name'));

        Sanctum::actingAs($this->petr);
        $this->postJson('/api/document-filters', ['name' => 'faktury 2026', 'criteria' => $criteria])->assertCreated();

        $this->jana->forceFill(['locale' => 'en'])->save();
        Sanctum::actingAs($this->jana);
        $this->postJson('/api/document-filters', ['name' => 'Fakturý 2026', 'criteria' => $criteria])->assertUnprocessable()
            ->assertExactJson(['message' => 'You already have a filter with this name (case and diacritics are ignored).', 'errors' => ['name' => ['You already have a filter with this name (case and diacritics are ignored).']]]);
        $this->postJson('/api/document-filters', ['criteria' => $criteria])->assertUnprocessable()->assertJsonPath('errors.name.0', 'The filter name field is required.');
    }

    public function test_the_criteria_are_an_object_with_a_condition_left_after_the_keys_not_stored(): void
    {
        $this->onlyOwnDocuments();
        $hidden = $this->filterDocument($this->invoice, $this->petr, ['supplier' => 'Netkraj']);
        Sanctum::actingAs($this->jana);
        $empty = __('dms.document_filters.errors.criteria_empty');
        $required = __('validation.required', ['attribute' => __('dms.document_filters.attributes.criteria')]);
        foreach ([
            'missing' => [null, $required],
            'empty' => [[], $required],
            'a text' => ['status=draft', __('validation.array', ['attribute' => __('dms.document_filters.attributes.criteria')])],
            'only keys not stored' => [['related_to' => $hidden->id, 'context_document' => $hidden->id, 'created_after' => 'nonsense'], $empty],
            'only keys of the request of the list and unknown keys' => [['page' => 2, 'per_page' => 5, 'with' => 'related', 'tz' => 'Europe/Prague', 'sort' => 'created_at', 'group' => 1, 'foo' => 'bar'], $empty],
            'options of a text without the text' => [['q' => '   ', 'literal' => '1', 'only_type' => $this->invoice->id], $empty],
            'a field without a value' => [['document_type_id' => '', 'fields' => ['supplier' => ['contains' => '']]], $empty],
            'a list' => [['draft'], $empty],
        ] as $case => [$criteria, $message]) {
            $this->postJson('/api/document-filters', ['name' => 'Filtr', ...($criteria === null ? [] : ['criteria' => $criteria])])->assertUnprocessable()
                ->assertExactJson(['message' => $message, 'errors' => ['criteria' => [$message]]]);
        }
        $this->assertSame(0, DocumentFilter::query()->count());

        $this->jana->forceFill(['locale' => 'en'])->save();
        $this->postJson('/api/document-filters', ['name' => 'Filtr', 'criteria' => ['related_to' => $hidden->id]])->assertUnprocessable()->assertJsonPath('errors.criteria.0', 'The filter has no condition that can be saved.');
    }

    public function test_invalid_criteria_answer_422_under_the_keys_of_the_list(): void
    {
        Sanctum::actingAs($this->jana);
        $type = $this->invoice->id;
        foreach ([
            'status' => [['status' => 'bogus'], ['status' => [__('validation.enum', ['attribute' => __('validation.attributes.status')])]]],
            'type' => [['document_type_id' => 'abc'], ['document_type_id' => [__('validation.integer', ['attribute' => __('validation.attributes.document_type_id')])]]],
            'a JSON number as the value of a field' => [['document_type_id' => $type, 'fields' => ['supplier' => ['contains' => 5]]], ['fields.supplier.contains' => [__('dms.documents.filters.errors.field_shape')]]],
            'a field without a type' => [['fields' => ['supplier' => ['contains' => 'Netkraj']]], ['fields' => [__('dms.documents.filters.errors.fields_need_type')]]],
            'a period with a range' => [['created_period' => 'this_month', 'created_from' => '2026-01-01'], ['created_period' => [__('dms.documents.filters.errors.period_with_range')]]],
            'an impossible day' => [['created_from' => '2026-02-30'], ['created_from' => [__('validation.date_format', ['attribute' => __('validation.attributes.created_from')])]]],
            'the author for a user who is not an administrator' => [['created_by' => $this->admin->id, 'status' => 'draft'], ['created_by' => [__('validation.prohibited', ['attribute' => __('validation.attributes.created_by')])]]],
            'Propojení' => [['linked' => 'sometimes'], ['linked' => [__('validation.in', ['attribute' => 'linked'])]]],
        ] as $case => [$criteria, $errors]) {
            $this->postJson('/api/document-filters', ['name' => 'Filtr', 'criteria' => $criteria])->assertUnprocessable()->assertJson(['errors' => $errors])
                ->assertJsonCount(count($errors), 'errors');
        }
        $this->assertSame(0, DocumentFilter::query()->count());

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/document-filters', ['name' => 'Moje', 'criteria' => ['created_by' => $this->admin->id]])->assertCreated()->assertJsonPath('data.criteria', ['created_by' => (string) $this->admin->id]);
    }

    public function test_broken_utf8_in_a_form_encoded_body_answers_422_and_stores_nothing(): void
    {
        Sanctum::actingAs($this->jana);
        $id = (int) $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        $q = __('validation.string', ['attribute' => __('validation.attributes.q')]);
        $shape = __('dms.documents.filters.errors.field_shape');
        foreach (['POST' => '/api/document-filters', 'PUT' => "/api/document-filters/$id"] as $method => $uri) {
            foreach (["\xff", "ab\xff", "Netkraj \xc3"] as $text) {
                $this->call($method, $uri, ['name' => 'Rozbitý', 'criteria' => ['q' => $text, 'status' => 'draft']], [], [], ['HTTP_ACCEPT' => 'application/json'])
                    ->assertUnprocessable()->assertExactJson(['message' => $q, 'errors' => ['q' => [$q]]]);
            }
            $this->call($method, $uri, ['name' => 'Rozbitý', 'criteria' => ['document_type_id' => $this->invoice->id, 'fields' => ['supplier' => ['contains' => "ab\xff"]]]], [], [], ['HTTP_ACCEPT' => 'application/json'])
                ->assertUnprocessable()->assertExactJson(['message' => $shape, 'errors' => ['fields' => [$shape]]]);
            $this->call($method, $uri, ['name' => "ab\xff", 'criteria' => ['status' => 'draft']], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('name')->assertJsonCount(1, 'errors');
        }
        $this->assertSame([['Koncepty', ['status' => 'draft']]], DocumentFilter::query()->get()->map(fn (DocumentFilter $filter) => [$filter->name, $filter->criteria])->all(), 'Nothing is stored or changed.');
    }

    public function test_the_stored_criteria_are_the_canonical_form_of_the_list_without_the_keys_not_stored(): void
    {
        $this->onlyOwnDocuments();
        $hidden = $this->filterDocument($this->invoice, $this->petr, ['supplier' => 'Netkraj']);
        $group = DocumentGroup::query()->create(['name' => 'Faktury', 'name_key' => 'faktury', 'sort_order' => 1]);
        $this->invoice->forceFill(['group_id' => $group->id])->save();
        $department = Department::query()->firstOrFail();
        Sanctum::actingAs($this->jana);
        $given = [
            'fields' => ['supplier' => ['contains' => 'Netkraj'], 'due_date' => ['from' => '', 'period' => 'this_month'], 'amount_due' => ['min' => '1000', 'currency' => 'CZK']],
            'group_id' => $group->id, 'document_type_id' => $this->invoice->id, 'q' => '  Netkraj  ', 'literal' => true, 'related_to' => $hidden->id, 'context_document' => $hidden->id,
            'created_after' => 'not a date', 'page' => 3, 'per_page' => 5, 'with' => 'related', 'tz' => 'Mars/Olympus', 'status' => 'draft', 'linked' => 'without',
            'department_id' => $department->id, 'created_period' => 'this_year', 'unknown' => 'x',
        ];
        $expected = [
            'document_type_id' => (string) $this->invoice->id, 'group_id' => (string) $group->id, 'department_id' => (string) $department->id, 'status' => 'draft', 'linked' => 'without',
            'created_period' => 'this_year', 'q' => 'Netkraj', 'literal' => '1',
            'fields' => ['due_date' => ['period' => 'this_month'], 'amount_due' => ['currency' => 'CZK', 'min' => '1000'], 'supplier' => ['contains' => 'Netkraj']],
        ];

        $json = $this->postJson('/api/document-filters', ['name' => 'Faktury Netkraj', 'criteria' => $given, 'sort' => '-created_at', 'tz' => 'Pacific/Kiritimati'])->assertCreated();
        $id = (int) $json->json('data.id');
        $this->assertSame($expected, $json->json('data.criteria'), 'group_id with the hidden type of a group with one type, the fields in the order of the type, every value a string.');
        $stored = (string) DB::table('document_filters')->where('id', $id)->value('criteria');
        $this->assertSame($expected, json_decode($stored, true));
        $this->assertSame($expected, $this->getJson("/api/document-filters/$id")->assertOk()->json('data.criteria'));

        $again = array_reverse($given, true);
        $this->putJson("/api/document-filters/$id", ['criteria' => $again, 'sort' => '-created_at'])->assertOk()->assertExactJson($json->json());
        $this->assertSame($stored, (string) DB::table('document_filters')->where('id', $id)->value('criteria'), 'The same state stored twice is the same JSON.');

        parse_str(http_build_query(['name' => 'Formulář', 'criteria' => $given, 'sort' => '-created_at']), $form);
        $posted = $this->post('/api/document-filters', $form, ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame($expected, $posted->json('data.criteria'), 'A form-encoded body stores the same criteria.');
        $this->assertSame($stored, (string) DB::table('document_filters')->where('id', (int) $posted->json('data.id'))->value('criteria'));
    }

    public function test_the_sort_is_kept_only_with_a_searched_text_and_always_comes_with_the_criteria(): void
    {
        Sanctum::actingAs($this->jana);
        $id = (int) $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'draft'], 'sort' => 'created_at'])->assertCreated()->assertJsonPath('data.sort', null)->json('data.id');
        $this->putJson("/api/document-filters/$id", ['criteria' => ['q' => 'Netkraj'], 'sort' => 'created_at'])->assertOk()->assertJsonPath('data.sort', 'created_at');
        $this->putJson("/api/document-filters/$id", ['criteria' => ['q' => 'Netkraj']])->assertOk()->assertJsonPath('data.sort', null);
        $this->putJson("/api/document-filters/$id", ['criteria' => ['q' => 'Netkraj'], 'sort' => '-created_at'])->assertOk()->assertJsonPath('data.sort', '-created_at');
        $this->putJson("/api/document-filters/$id", ['criteria' => ['q' => 'Netkraj'], 'sort' => ''])->assertOk()->assertJsonPath('data.sort', null);

        $sort = __('validation.in', ['attribute' => __('dms.document_filters.attributes.sort')]);
        foreach (['name', '-id', 'relevance', '-CREATED_AT'] as $value) {
            $this->putJson("/api/document-filters/$id", ['criteria' => ['q' => 'Netkraj'], 'sort' => $value])->assertUnprocessable()->assertExactJson(['message' => $sort, 'errors' => ['sort' => [$sort]]]);
        }
        $alone = __('dms.document_filters.errors.sort_alone');
        $nothing = __('dms.document_filters.errors.nothing');
        $this->putJson("/api/document-filters/$id", [])->assertUnprocessable()->assertExactJson(['message' => $nothing, 'errors' => ['criteria' => [$nothing]]]);
        $this->putJson("/api/document-filters/$id", ['sort' => 'created_at'])->assertUnprocessable()->assertJson(['errors' => ['criteria' => [$nothing], 'sort' => [$alone]]]);
        $this->putJson("/api/document-filters/$id", ['name' => 'Netkraj', 'sort' => 'created_at'])->assertUnprocessable()->assertExactJson(['message' => $alone, 'errors' => ['sort' => [$alone]]]);
        $this->putJson("/api/document-filters/$id", ['criteria' => []])->assertUnprocessable()->assertJsonValidationErrors('criteria');
        $this->assertSame(['Koncepty', ['q' => 'Netkraj'], null], [($filter = DocumentFilter::query()->findOrFail($id))->name, $filter->criteria, $filter->sort], 'A refused change changes nothing.');
    }

    public function test_a_foreign_and_a_missing_filter_answer_the_same_404_and_stay_untouched(): void
    {
        Sanctum::actingAs($this->petr);
        $foreign = (int) $this->postJson('/api/document-filters', ['name' => 'Petrovy faktury', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        $before = DB::table('document_filters')->where('id', $foreign)->first();
        $missing = $foreign + 1000;
        Sanctum::actingAs($this->jana);
        $own = (int) $this->postJson('/api/document-filters', ['name' => 'Janiny faktury', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');

        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $body = ['name' => 'Převzato', 'criteria' => ['status' => 'approved']];
            $answers = [];
            foreach ([$foreign, $missing] as $id) {
                $response = $this->json($method, "/api/document-filters/$id", $body)->assertNotFound();
                $answers[] = str_replace((string) $id, 'ID', (string) $response->json('message'));
            }
            $this->assertSame($answers[0], $answers[1], "$method: a foreign filter answers like a missing one.");
            $this->json($method, "/api/document-filters/$foreign", [])->assertNotFound();
        }
        $this->assertEquals($before, DB::table('document_filters')->where('id', $foreign)->first(), 'The foreign filter is untouched.');

        foreach (['abc', '1.5', '-1', $own.'x'] as $id) {
            $this->getJson("/api/document-filters/$id")->assertNotFound();
        }
        $this->getJson("/api/document-filters/$own/criteria")->assertNotFound();
        $this->patchJson("/api/document-filters/$own", ['name' => 'X'])->assertStatus(405);
        $this->postJson("/api/document-filters/$own", ['name' => 'X'])->assertStatus(405);
        $this->deleteJson('/api/document-filters')->assertStatus(405);
        $this->getJson('/api/document-filters/reorder')->assertStatus(405);
        $this->getJson("/api/document-filters/$own")->assertOk()->assertJsonPath('data.name', 'Janiny faktury');
    }

    public function test_429_comes_before_404_and_404_before_422(): void
    {
        config(['contexico.app_per_minute' => 4]);
        Sanctum::actingAs($this->petr);
        $foreign = (int) $this->postJson('/api/document-filters', ['name' => 'Petrovy', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->jana);

        $this->putJson("/api/document-filters/$foreign", ['criteria' => 'x', 'sort' => 'bogus'])->assertNotFound();
        $this->putJson('/api/document-filters/'.($foreign + 1000), [])->assertNotFound();

        $this->getJson('/api/document-filters')->assertOk();
        $this->getJson('/api/document-filters')->assertOk();
        $this->getJson("/api/document-filters/$foreign")->assertTooManyRequests();
        $this->putJson('/api/document-filters/'.($foreign + 1000), [])->assertTooManyRequests();
        $this->postJson('/api/document-filters', ['name' => ''])->assertTooManyRequests();
        $this->postJson('/api/document-filters/reorder', ['ids' => [$foreign]])->assertTooManyRequests();
    }

    public function test_the_order_takes_every_own_filter_exactly_once(): void
    {
        Sanctum::actingAs($this->petr);
        $foreign = (int) $this->postJson('/api/document-filters', ['name' => 'Petrovy', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->jana);
        [$a, $b, $c] = array_map(fn (string $name) => (int) $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id'), ['A', 'B', 'C']);

        $this->assertSame([['id' => $c, 'name' => 'C'], ['id' => $a, 'name' => 'A'], ['id' => $b, 'name' => 'B']],
            $this->postJson('/api/document-filters/reorder', ['ids' => [$c, $a, $b]])->assertOk()->assertJsonCount(1)->json('data'), 'The answer is the new order.');
        $this->assertSame([$c, $a, $b], array_column((array) $this->getJson('/api/me')->json('meta.document_filters'), 'id'));

        $incomplete = __('dms.document_filters.errors.order_incomplete');
        foreach ([[$a, $b], [$a, $b, $c, $foreign], [$a, $b, $foreign], [$a, $b, $c + 1000], [$b, $a, (string) $c, $c + 1000]] as $ids) {
            $this->postJson('/api/document-filters/reorder', ['ids' => $ids])->assertUnprocessable()->assertExactJson(['message' => $incomplete, 'errors' => ['ids' => [$incomplete]]]);
        }
        $attribute = __('dms.document_filters.attributes.ids');
        $required = [__('validation.required', ['attribute' => $attribute])];
        $integer = [__('validation.integer', ['attribute' => $attribute])];
        $distinct = [__('validation.distinct', ['attribute' => $attribute])];
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        foreach ([
            'a duplicate' => [[$a, $b, $c, $c], ['ids.2' => $distinct, 'ids.3' => $distinct]],
            '31 ids' => [range(1, 31), ['ids' => [__('validation.max.array', ['attribute' => $attribute, 'max' => 30])]]],
            'not whole numbers' => [['A', 'B', 'C'], ['ids.0' => $integer, 'ids.1' => $integer, 'ids.2' => $integer]],
            'an empty list' => [[], ['ids' => $required]],
            'a text' => ['x', ['ids' => [__('validation.array', ['attribute' => $attribute])]]],
            'null' => [null, ['ids' => $required]],
            'nested lists' => [[[$a], [$b], [$c]], ['ids.0' => $integer, 'ids.1' => $integer, 'ids.2' => $integer]],
        ] as $case => [$ids, $errors]) {
            $this->assertSame($errors, $this->postJson('/api/document-filters/reorder', ['ids' => $ids])->assertUnprocessable()->json('errors'), "$case is refused by the rules of the request.");
        }
        $this->assertSame(['ids' => $required], $this->postJson('/api/document-filters/reorder', [])->assertUnprocessable()->json('errors'));
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'document_filters'))), 'A body the rules refuse never reaches the filters.');
        $this->assertSame([$c, $a, $b], array_column((array) $this->getJson('/api/document-filters')->json('data'), 'id'), 'A refused order changes nothing.');
        Sanctum::actingAs($this->petr);
        $this->getJson('/api/document-filters')->assertExactJson(['data' => [['id' => $foreign, 'name' => 'Petrovy']]]);
    }

    public function test_a_user_has_at_most_30_filters(): void
    {
        Sanctum::actingAs($this->jana);
        foreach (range(1, 30) as $number) {
            $this->postJson('/api/document-filters', ['name' => "Filtr $number", 'criteria' => ['status' => 'draft']])->assertCreated();
        }
        $limit = 'Máte už 30 filtrů. Nějaký smažte.';
        $this->assertSame($limit, __('dms.document_filters.errors.limit', ['max' => 30]));
        foreach (['Filtr 31', 'Filtr 1'] as $name) {
            $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => ['status' => 'draft']])->assertUnprocessable()->assertExactJson(['message' => $limit, 'errors' => ['name' => [$limit]]]);
        }
        $this->assertSame(30, DocumentFilter::query()->where('user_id', $this->jana->id)->count());
        $first = (int) DocumentFilter::query()->where('name', 'Filtr 1')->value('id');
        $this->putJson("/api/document-filters/$first", ['name' => 'První', 'criteria' => ['status' => 'approved']])->assertOk();
        $this->jana->forceFill(['locale' => 'en'])->save();
        $this->postJson('/api/document-filters', ['name' => 'Filtr 31', 'criteria' => ['status' => 'draft']])->assertUnprocessable()->assertJsonPath('errors.name.0', 'You already have 30 filters. Delete one of them.');

        Sanctum::actingAs($this->petr);
        $this->postJson('/api/document-filters', ['name' => 'Filtr 31', 'criteria' => ['status' => 'draft']])->assertCreated();
        Sanctum::actingAs($this->jana);
        $this->deleteJson("/api/document-filters/$first")->assertNoContent();
        $this->postJson('/api/document-filters', ['name' => 'Filtr 31', 'criteria' => ['status' => 'draft']])->assertCreated()->assertJsonPath('data.name', 'Filtr 31');
        $this->assertSame(31, (int) DocumentFilter::query()->where('user_id', $this->jana->id)->max('sort_order'), 'The new one goes last.');
    }

    public function test_only_a_signed_in_usable_account_reaches_its_filters(): void
    {
        Sanctum::actingAs($this->jana);
        $id = (int) $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $calls = [['GET', '/api/document-filters'], ['POST', '/api/document-filters'], ['POST', '/api/document-filters/reorder'], ['GET', "/api/document-filters/$id"], ['PUT', "/api/document-filters/$id"], ['DELETE', "/api/document-filters/$id"]];
        $body = ['name' => 'Převzato', 'criteria' => ['status' => 'approved'], 'ids' => [$id]];
        $each = function (callable $call) use ($calls, $body) {
            foreach ($calls as [$method, $uri]) {
                $call($method, $uri, $body);
            }
        };

        $each(fn (string $method, string $uri, array $body) => $this->withHeader('Authorization', '')->json($method, $uri, $body)->assertUnauthorized());
        $each(fn (string $method, string $uri, array $body) => $this->bearer('1|'.str_repeat('a', 40))->json($method, $uri, $body)->assertUnauthorized());
        $token = $this->jana->createToken('test')->plainTextToken;
        $each(fn (string $method, string $uri, array $body) => $this->bearer('')->json($method, $uri.'?token='.urlencode($token), $body)->assertUnauthorized());
        $this->bearer($token)->postJson('/api/logout')->assertOk();
        $each(fn (string $method, string $uri, array $body) => $this->bearer($token)->json($method, $uri, $body)->assertUnauthorized());

        $deactivated = $this->jana->createToken('test')->plainTextToken;
        $this->jana->forceFill(['active' => false])->save();
        $each(fn (string $method, string $uri, array $body) => $this->bearer($deactivated)->json($method, $uri, $body)->assertUnauthorized()->assertJsonPath('code', 'account_deactivated'));
        $this->jana->forceFill(['active' => true, 'must_change_password' => true])->save();
        $temporary = $this->jana->createToken('test')->plainTextToken;
        $each(fn (string $method, string $uri, array $body) => $this->bearer($temporary)->json($method, $uri, $body)->assertForbidden()->assertJsonPath('code', 'password_change_required'));

        $this->assertSame([['Koncepty', ['status' => 'draft']]], DocumentFilter::query()->get()->map(fn (DocumentFilter $filter) => [$filter->name, $filter->criteria])->all());
    }

    public function test_users_see_and_change_only_their_own_filters_and_no_administrator_reaches_them(): void
    {
        Sanctum::actingAs($this->jana);
        [$first, $second] = array_map(fn (string $name) => (int) $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id'), ['Koncepty', 'Schválené']);
        Sanctum::actingAs($this->petr);
        $petrs = (int) $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'approved']])->assertCreated()->json('data.id');

        $this->getJson('/api/document-filters')->assertExactJson(['data' => [['id' => $petrs, 'name' => 'Koncepty']]]);
        $this->getJson('/api/me')->assertJsonPath('meta.document_filters', [['id' => $petrs, 'name' => 'Koncepty']]);
        foreach ([['GET', $first], ['PUT', $first], ['DELETE', $second]] as [$method, $id]) {
            $this->json($method, "/api/document-filters/$id", ['name' => 'Moje', 'criteria' => ['status' => 'rejected']])->assertNotFound();
        }
        $this->postJson('/api/document-filters/reorder', ['ids' => [$first, $second]])->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->postJson('/api/document-filters/reorder', ['ids' => [$petrs]])->assertOk();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/document-filters')->assertExactJson(['data' => []]);
        $this->getJson("/api/document-filters/$first")->assertNotFound();
        $this->getJson('/api/me')->assertJsonPath('meta.document_filters', []);

        Sanctum::actingAs($this->jana);
        $this->getJson('/api/document-filters')->assertExactJson(['data' => [['id' => $first, 'name' => 'Koncepty'], ['id' => $second, 'name' => 'Schválené']]]);
        $this->assertSame([['status' => 'draft'], ['status' => 'draft']], DocumentFilter::query()->whereIn('id', [$first, $second])->orderBy('id')->get()->map(fn (DocumentFilter $filter) => $filter->criteria)->all());
    }

    public function test_personal_filters_are_not_audited_and_read_no_document(): void
    {
        $group = DocumentGroup::query()->create(['name' => 'Faktury', 'name_key' => 'faktury', 'sort_order' => 1]);
        $this->invoice->forceFill(['group_id' => $group->id])->save();
        Sanctum::actingAs($this->jana);
        $events = AuditEvent::query()->count();
        $criteria = ['group_id' => $group->id, 'document_type_id' => $this->invoice->id, 'status' => 'draft', 'fields' => ['payment' => ['value' => 'zaplaceno'], 'amount_due' => ['currency' => 'CZK', 'min' => '10']], 'q' => 'Netkraj'];
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $id = (int) $this->postJson('/api/document-filters', ['name' => 'Faktury', 'criteria' => $criteria, 'sort' => 'created_at'])->assertCreated()->json('data.id');
        $other = (int) $this->postJson('/api/document-filters', ['name' => 'Druhý', 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id');
        $this->putJson("/api/document-filters/$id", ['criteria' => [...$criteria, 'status' => 'approved']])->assertOk();
        $this->putJson("/api/document-filters/$id", ['name' => 'Faktury ke schválení'])->assertOk();
        $this->getJson("/api/document-filters/$id")->assertOk()->assertJsonPath('data.problems', []);
        $this->getJson('/api/document-filters')->assertOk();
        $this->postJson('/api/document-filters/reorder', ['ids' => [$other, $id]])->assertOk();
        $this->deleteJson("/api/document-filters/$other")->assertNoContent();

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => preg_match('/\baudit_events\b|\bdocuments\b/i', $sql) === 1)), 'No audit and no query on documents.');
        $this->assertSame($events, AuditEvent::query()->count(), 'Personal filters are not audited (decision 7).');
    }

    public function test_me_lists_the_own_filters_in_their_order_with_one_query_outside_the_navigation(): void
    {
        $this->jana->forceFill(['password' => 'secret-pass'])->save();
        Sanctum::actingAs($this->jana);
        [$a, $b, $c] = array_map(fn (string $name) => (int) $this->postJson('/api/document-filters', ['name' => $name, 'criteria' => ['status' => 'draft']])->assertCreated()->json('data.id'), ['Koncepty', 'Ke schválení', 'Zamítnuté']);
        $this->postJson('/api/document-filters/reorder', ['ids' => [$b, $c, $a]])->assertOk();
        Sanctum::actingAs($this->petr);
        $this->postJson('/api/document-filters', ['name' => 'Petrovy', 'criteria' => ['status' => 'draft']])->assertCreated();

        Sanctum::actingAs($this->jana);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $me = $this->getJson('/api/me')->assertOk();
        $this->assertSame([['id' => $b, 'name' => 'Ke schválení'], ['id' => $c, 'name' => 'Zamítnuté'], ['id' => $a, 'name' => 'Koncepty']], $me->json('meta.document_filters'));
        $this->assertSame(['document_groups' => []], $me->json('data.navigation'), 'The filters are in meta, not in the navigation.');
        $this->assertSame(['select `id`, `name` from `document_filters` where `user_id` = ? order by `sort_order` asc, `id` asc'],
            array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'document_filters'))), 'One query along the index (user_id, sort_order).');

        $this->assertStringNotContainsString('document_filters', (string) $this->putJson('/api/me/locale', ['locale' => 'cs'])->assertOk()->getContent());
        $this->app['auth']->forgetGuards();
        $this->assertStringNotContainsString('document_filters', (string) $this->postJson('/api/login', ['email' => 'jana@example.test', 'password' => 'secret-pass'])->assertOk()->getContent());
    }

    public function test_a_deactivated_account_keeps_its_filters_and_a_deleted_row_takes_them_along(): void
    {
        Sanctum::actingAs($this->jana);
        $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'draft']])->assertCreated();
        Sanctum::actingAs($this->petr);
        $this->postJson('/api/document-filters', ['name' => 'Koncepty', 'criteria' => ['status' => 'draft']])->assertCreated();

        $this->jana->forceFill(['active' => false])->save();
        $this->assertSame(2, DocumentFilter::query()->count(), 'A deactivated account keeps its filters for its return.');
        DB::table('users')->where('id', $this->jana->id)->delete();
        $this->assertSame([$this->petr->id], DocumentFilter::query()->pluck('user_id')->all(), 'Deleting the row of a user in the database deletes the filters (cascade, T7).');
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }
}
