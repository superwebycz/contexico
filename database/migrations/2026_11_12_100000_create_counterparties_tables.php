<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Milestone 22, part A2: the counterparty as an entity of the archive — a company with an optional name and its
 * identifiers (one counterparty per kind and value), and the counterparties of each document, automatic (derived from
 * the identifiers of the document and recomputed) or chosen by a person (manual). Written by
 * App\Documents\Counterparties only. A document type takes part through its switch Protistrany: an existing type gets
 * it switched on when it has linking settings of its own, is the target of the linking of another type, or has a text
 * field of the IČO/DIČ/VAT rule in its current version (a frozen copy of App\Documents\CompanyIdentifiers::fieldKinds
 * after part A1). Presentation of the type, not a new type version. No counterparty is assigned here.
 */
return new class extends Migration
{
    private const FIELD_WORDS = [
        'company' => ['ico', 'ic', 'company id', 'company no', 'company number'],
        'vat' => ['dic', 'vat', 'vat id', 'tax id', 'ust idnr'],
    ];

    private const CASED_FIELD_WORDS = ['EIN', 'ABN'];

    private const FIELD_SEGMENTS = [
        'company' => ['ico', 'ic', 'ein', 'abn'],
        'vat' => ['dic', 'vat'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('counterparties')) {
            Schema::create('counterparties', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150)->nullable();
                $table->foreignId('named_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('merged_into_id')->nullable()->constrained('counterparties')->nullOnDelete();
                $table->foreignId('merged_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('merged_at')->nullable();
                $table->timestamps();
                $table->fullText('name');
                $table->index('merged_into_id');
            });
        }

        if (! Schema::hasTable('counterparty_identifiers')) {
            Schema::create('counterparty_identifiers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('counterparty_id')->constrained('counterparties')->cascadeOnDelete();
                $table->string('kind', 10);
                $table->string('value', 40);
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['kind', 'value']);
                $table->index('counterparty_id');
            });
        }

        if (! Schema::hasTable('document_counterparties')) {
            Schema::create('document_counterparties', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
                $table->foreignId('counterparty_id')->constrained('counterparties')->cascadeOnDelete();
                $table->string('source', 6);
                $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['document_id', 'counterparty_id']);
                $table->index(['counterparty_id', 'document_id']);
            });
        }

        if (! Schema::hasColumn('documents', 'counterparties_refreshed_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->timestamp('counterparties_refreshed_at')->nullable()->after('identifiers_refreshed_at');
            });
        }

        if (! Schema::hasColumn('document_types', 'counterparties')) {
            Schema::table('document_types', function (Blueprint $table) {
                $table->boolean('counterparties')->default(false)->after('icon');
            });

            $on = [
                ...DB::table('document_type_linking')->pluck('document_type_id')->all(),
                ...DB::table('document_type_link_targets')->pluck('target_type_id')->all(),
            ];
            $fields = DB::table('document_type_fields')
                ->join('document_types', fn ($join) => $join->on('document_types.id', '=', 'document_type_fields.document_type_id')->on('document_types.version', '=', 'document_type_fields.version'))
                ->where('document_type_fields.data_type', 'text')
                ->get(['document_type_fields.document_type_id', 'document_type_fields.key', 'document_type_fields.name']);
            foreach ($fields as $field) {
                if (self::fieldKinds((string) $field->key, (string) $field->name) !== []) {
                    $on[] = $field->document_type_id;
                }
            }
            if ($on !== []) {
                DB::table('document_types')->whereIn('id', array_values(array_unique(array_map('intval', $on))))->update(['counterparties' => true]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('document_types', 'counterparties')) {
            Schema::table('document_types', function (Blueprint $table) {
                $table->dropColumn('counterparties');
            });
        }
        if (Schema::hasColumn('documents', 'counterparties_refreshed_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropColumn('counterparties_refreshed_at');
            });
        }
        Schema::dropIfExists('document_counterparties');
        Schema::dropIfExists('counterparty_identifiers');
        Schema::dropIfExists('counterparties');
    }

    /**
     * The kinds a field holds by its key (a segment ico, ic, ein, abn, dic or vat between underscores) or its name (the
     * whole word IČO, IČ, EIN, ABN, Company ID, Company No, Company Number, DIČ, VAT, VAT ID, Tax ID or USt-IdNr; EIN and
     * ABN only in capitals): a frozen copy of App\Documents\CompanyIdentifiers::fieldKinds after milestone 22, part A1.
     *
     * @return list<string>
     */
    private static function fieldKinds(string $key, string $name): array
    {
        $segments = explode('_', Str::lower($key));
        $words = self::fieldWords($name);
        $casedWords = self::fieldWords($name, true);
        $kinds = [];
        foreach (['company', 'vat'] as $kind) {
            $byWord = array_filter(self::FIELD_WORDS[$kind], fn (string $word) => str_contains($words, ' '.$word.' '));
            $byCasedWord = $kind === 'company' && array_filter(self::CASED_FIELD_WORDS, fn (string $word) => str_contains($casedWords, ' '.$word.' ')) !== [];
            if (array_intersect($segments, self::FIELD_SEGMENTS[$kind]) !== [] || $byWord !== [] || $byCasedWord) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    private static function fieldWords(string $name, bool $cased = false): string
    {
        return ' '.trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $cased ? Str::ascii($name) : Str::lower(Str::ascii($name)))).' ';
    }
};
