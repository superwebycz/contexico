<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The migration of milestone 17, part D gives every existing document type a colour and an icon, deterministically.
 * It changes the schema, so the test runs without the RefreshDatabase transaction (DDL would commit it), and it puts
 * the migration into the newest batch for the rollback (whatever other tests ran before) and back into its original
 * batch afterwards, so that later rollback tests of other migrations still find theirs.
 */
class DocumentTypeAppearanceMigrationTest extends TestCase
{
    use CommitsFulltextData;

    public function test_existing_types_get_colours_in_turn_and_icons_by_name(): void
    {
        $path = 'database/migrations/2026_10_25_100000_add_appearance_to_document_types.php';
        $batch = DB::table('migrations')->where('migration', '2026_10_25_100000_add_appearance_to_document_types')->value('batch');
        DB::table('migrations')->where('migration', '2026_10_25_100000_add_appearance_to_document_types')->update(['batch' => (int) DB::table('migrations')->max('batch') + 1]);
        try {
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $path]));
            $this->assertFalse(Schema::hasColumn('document_types', 'color'));
            $names = ['Faktura' => 'fa', 'Smlouva' => 'sml', 'Objednávka' => 'obj', 'Ostatní' => 'ost', 'Invoice' => 'inv', 'Dodací list' => 'dl', 'Výpis' => 'vyp', 'Pošta' => 'post', 'Spis' => 'soud_spis'];
            foreach ($names as $name => $code) {
                DB::table('document_types')->insert(['name' => $name, 'code' => $code, 'version' => 1, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }

            $this->assertSame(0, Artisan::call('migrate', ['--path' => $path]));

            $rows = DB::table('document_types')->orderBy('id')->get(['name', 'color', 'icon', 'version']);
            $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 1], $rows->pluck('color')->map(fn ($color) => (int) $color)->all(), 'Colours in turn by id, the ninth starts again.');
            $this->assertSame(['receipt', 'assignment', 'shopping_cart', 'description', 'receipt', 'local_shipping', 'account_balance', 'mail', 'gavel'], $rows->pluck('icon')->all());
            $this->assertSame([1], $rows->pluck('version')->map(fn ($version) => (int) $version)->unique()->values()->all(), 'No type got a new version.');
        } finally {
            if (! Schema::hasColumn('document_types', 'color')) {
                Artisan::call('migrate', ['--path' => $path]);
            }
            DB::table('migrations')->where('migration', '2026_10_25_100000_add_appearance_to_document_types')->update(['batch' => $batch]);
        }
    }
}
