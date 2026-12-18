<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const CODES = ['CZK', 'EUR', 'USD', 'GBP', 'JPY', 'CNY', 'AUD', 'CAD', 'CHF', 'HKD', 'SGD', 'SEK', 'KRW', 'NOK', 'NZD', 'INR', 'MXN', 'TWD', 'ZAR', 'BRL', 'DKK'];

    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->unsignedSmallInteger('position')->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        DB::table('currencies')->insert(array_map(
            fn (string $code, int $index) => ['code' => $code, 'position' => $index + 1, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            self::CODES,
            array_keys(self::CODES),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};
