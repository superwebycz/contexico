<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Models\DocumentType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsDocumentFilterCases;
use Tests\TestCase;

/**
 * Milestone 26, part 0, assumption 4: the size of stored criteria. The largest criteria the list accepts are ten text
 * fields with Je přesně of 1 000 characters each (keys of 64 characters, the longest a type allows) and a text of 200
 * characters beside every other key a saved filter keeps; the array cast writes each character outside ASCII as \uXXXX
 * (6 bytes, 12 outside the basic plane). The sizes are measured with ids of seven digits, the validity with the real
 * ones. A json column of MariaDB (a temporary table made by the schema builder) keeps the largest of them whole.
 */
class DocumentFilterStoredSizeTest extends TestCase
{
    use BuildsDocumentFilterCases, RefreshDatabase;

    private const ID = '1234567';

    private const TABLE = 'document_filter_size_probe';

    /**
     * What a failure of a measured size after an update of Laravel means.
     */
    private const RECHECK = ' Failing after an update of Laravel (the JSON of the array cast): measure assumption 4 again.';

    public function test_the_largest_criteria_the_list_accepts_and_a_common_filter_fit_a_json_column(): void
    {
        $c = $this->buildDocumentFilterCases();
        $type = DocumentType::factory()->create(['name' => 'Deset textů', 'counterparties' => true]);
        $type->defineFields(array_map(fn (string $key) => ['key' => $key, 'name' => 'Text '.$key, 'data_type' => 'text', 'required' => false, 'options' => null], self::longKeys()));
        $type->forceFill(['group_id' => $c->oneTypeGroup->id])->save();
        $variants = [
            'Czech with emoji' => [mb_substr(str_repeat('Příliš žluťoučký kůň úpěl ďábelské ódy 🐎📄 ', 30), 0, 1000), mb_substr(str_repeat('Účetní doklady Netkraj 🧾 ', 10), 0, 199).'.'],
            'only emoji' => [str_repeat('🧾', 1000), str_repeat('🧾', 200)],
            'only ASCII' => [str_repeat('a', 1000), str_repeat('a', 200)],
        ];

        $sizes = [];
        $largest = [];
        foreach ($variants as $name => [$value, $text]) {
            $this->assertSame([1000, 200], [mb_strlen($value), mb_strlen($text)]);
            $given = ['document_type_id' => $type->id, 'group_id' => $c->oneTypeGroup->id, 'department_id' => $c->department->id, 'status' => 'in_approval', 'created_by' => $c->admin->id,
                'linked' => 'unresolved', 'counterparty_id' => $c->visibleCounterparty, 'created_from' => '2026-01-01', 'created_to' => '9998-12-31', 'q' => $text, 'literal' => '1',
                'only_type' => $type->id, 'fields' => array_fill_keys(self::longKeys(), ['equals' => $value])];
            $params = DocumentListCriteria::fromParams($given, $c->admin, 'Europe/Prague')->toParams();
            $this->assertSame(array_keys($given), array_keys($params), "$name: the list accepts every key.");
            $this->assertSame($text, $params['q'] ?? null, "$name: the whole text of 200 characters is kept.");
            $stored = self::filterCaseStored(self::withIds($params));
            $sizes[$name] = [mb_strlen($stored), strlen($stored), strlen((string) json_encode(self::withIds($params), JSON_UNESCAPED_UNICODE))];
            $largest = strlen($stored) > strlen(self::filterCaseStored($largest)) ? self::withIds($params) : $largest;
        }
        $this->assertSame([
            'Czech with emoji' => [34509, 34509, 16309],
            'only emoji' => [123491, 123491, 41891],
            'only ASCII' => [11291, 11291, 11291],
        ], $sizes, 'Characters and bytes of the stored text (all ASCII), and the bytes json:unicode would store.'.self::RECHECK);

        $common = DocumentListCriteria::fromParams(['document_type_id' => $c->invoice->id, 'status' => 'in_approval', 'counterparty_id' => $c->visibleCounterparty, 'created_period' => 'this_quarter',
            'q' => 'kancelářské židle Netkraj', 'fields' => ['due_date' => ['period' => 'last_month'], 'amount_due' => ['currency' => 'CZK', 'min' => '10000'], 'supplier' => ['contains' => 'Netkraj Studio']]], $c->accountant)->toParams();
        $this->assertSame(298, strlen(self::filterCaseStored(self::withIds($common))), 'A common filter of the role: well under 1 KB.'.self::RECHECK);

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->json('criteria');
        });
        try {
            $definition = (string) ((array) DB::selectOne('SHOW CREATE TABLE '.self::TABLE))['Create Table'];
            DB::table(self::TABLE)->insert(['criteria' => self::filterCaseStored($largest)]);
            $row = (array) DB::selectOne('SELECT criteria, LENGTH(criteria) AS bytes, JSON_VALID(criteria) AS valid FROM '.self::TABLE);
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS '.self::TABLE);
        }
        $this->assertMatchesRegularExpression('/`criteria` longtext .*CHECK \(json_valid\(`criteria`\)\)/i', $definition, 'A json column of MariaDB is a LONGTEXT with a check.');
        $this->assertSame([123491, 1], [(int) $row['bytes'], (int) $row['valid']], 'The bytes and the validity in the column.'.self::RECHECK);
        $this->assertSame(self::filterCaseStored($largest), $row['criteria'], 'Stored whole.');
        $this->assertSame($largest, self::filterCaseRead((string) $row['criteria']), 'And read back as the same criteria.');
    }

    /**
     * Ten keys of fields of 64 characters, the longest DocumentTypeRequest allows.
     *
     * @return list<string>
     */
    private static function longKeys(): array
    {
        return array_map(fn (int $index) => str_pad(sprintf('field_%02d_', $index), 64, 'x'), range(1, 10));
    }

    /**
     * The criteria with every id written with seven digits, so the measured size does not depend on the test database.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function withIds(array $params): array
    {
        foreach (['document_type_id', 'group_id', 'department_id', 'created_by', 'counterparty_id', 'only_type'] as $key) {
            if (isset($params[$key])) {
                $params[$key] = self::ID;
            }
        }

        return $params;
    }
}
