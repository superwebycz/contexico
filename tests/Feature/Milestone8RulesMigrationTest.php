<?php

namespace Tests\Feature;

use App\Classification\FieldExtractor;
use App\Models\DocumentType;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class Milestone8RulesMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_10_11_100000_extend_field_extraction_rules_for_milestone_8.php';

    protected function tearDown(): void
    {
        if (! Schema::hasColumn('field_extraction_rules', 'scope_after')) {
            Artisan::call('migrate', ['--path' => self::MIGRATION, '--force' => true]);
        }

        parent::tearDown();
    }

    public function test_existing_rules_keep_their_behaviour(): void
    {
        $type = DocumentType::factory()->create();
        $type->defineFields([['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]);
        $this->assertTrue(Schema::hasColumns('field_extraction_rules', ['after_label', 'occurrence']));

        $row = ['document_type_id' => $type->id, 'field_key' => 'number', 'method' => 'anchor', 'created_at' => now(), 'updated_at' => now()];
        DB::table('field_extraction_rules')->insert([
            ['priority' => 1, 'labels' => '["Číslo"]', 'read' => 'line', 'occurrence' => 'first', 'after_label' => null, 'pattern' => null, ...$row],
            ['priority' => 2, 'labels' => '["Číslo"]', 'read' => 'token', 'occurrence' => 'last', 'after_label' => 'Dodavatel', 'pattern' => null, ...$row],
            ['priority' => 3, 'labels' => null, 'read' => null, 'occurrence' => null, 'after_label' => null, 'pattern' => '(\d+)', ...[...$row, 'method' => 'regex']],
        ]);

        Artisan::call('migrate', ['--path' => self::MIGRATION, '--force' => true]);

        $rules = DB::table('field_extraction_rules')->orderBy('priority')->get(['read', 'occurrence', 'scope_after', 'scope_before']);
        $this->assertSame(['line_full', 'token', null], $rules->pluck('read')->all(), 'Old "line" becomes "line_full" so its result does not change.');
        $this->assertSame([1, -1, 1], $rules->pluck('occurrence')->map(fn ($o) => (int) $o)->all());
        $this->assertSame([null, ['Dodavatel'], null], $rules->pluck('scope_after')->map(fn ($s) => $s === null ? null : json_decode($s, true))->all());
        $this->assertSame([null, null, null], $rules->pluck('scope_before')->all());
        $this->assertSame('A-1 Datum: 1. 1. 2026', app(FieldExtractor::class)->extract($type->refresh(), "Číslo: A-1\tDatum: 1. 1. 2026")['number']['value'], 'The whole rest of the line, as before.');

        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]);
        $this->assertSame(['line', 'token', null], DB::table('field_extraction_rules')->orderBy('priority')->pluck('read')->all(), 'The migration can be rolled back.');
        $this->assertSame(['first', 'last', null], DB::table('field_extraction_rules')->orderBy('priority')->pluck('occurrence')->all());
        $this->assertSame([null, 'Dodavatel', null], DB::table('field_extraction_rules')->orderBy('priority')->pluck('after_label')->all());
    }
}
