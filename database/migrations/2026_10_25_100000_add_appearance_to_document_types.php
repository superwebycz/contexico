<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Milestone 17, part D: every document type gets a colour (one of the eight --accent-N tokens) and an icon. Existing
 * types get them deterministically: colours by id order, the icon by words in the name or code (a frozen copy of
 * App\Documents\TypeAppearance::defaultIcon at the time of this migration). Presentation only, not a new type version.
 */
return new class extends Migration
{
    private const ICONS = [
        'receipt' => ['faktur', 'invoice', 'uctenk', 'receipt', 'dobropis', 'credit', 'proforma'],
        'assignment' => ['smlouv', 'contract', 'dohod', 'agreement'],
        'shopping_cart' => ['objedn', 'order', 'purchase'],
        'local_shipping' => ['dodac', 'delivery', 'shipping'],
        'account_balance' => ['bank', 'vypis', 'statement'],
        'mail' => ['dopis', 'letter', 'posta', 'mail'],
        'gavel' => ['soud', 'court', 'legal', 'pravni'],
        'attach_money' => ['mzd', 'payroll', 'salary', 'plateb', 'payment'],
    ];

    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->unsignedTinyInteger('color')->default(1)->after('group_id');
            $table->string('icon', 40)->default('description')->after('color');
        });

        $index = 0;
        foreach (DB::table('document_types')->orderBy('id')->get(['id', 'name', 'code']) as $type) {
            DB::table('document_types')->where('id', $type->id)->update(['color' => $index % 8 + 1, 'icon' => self::icon($type->name.' '.$type->code)]);
            $index++;
        }
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropColumn(['color', 'icon']);
        });
    }

    private static function icon(string $text): string
    {
        $text = Str::lower(Str::ascii($text));
        foreach (self::ICONS as $icon => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return $icon;
                }
            }
        }

        return 'description';
    }
};
