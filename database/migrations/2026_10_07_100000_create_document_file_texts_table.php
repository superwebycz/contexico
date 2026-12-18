<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_file_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_file_id')->unique()->constrained('document_files')->restrictOnDelete();
            $table->string('status', 16)->index();
            $table->string('method', 16)->nullable();
            $table->unsignedInteger('pages')->nullable();
            $table->longText('content')->nullable();
            $table->boolean('content_truncated')->default(false);
            $table->string('error_code', 32)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->fullText('content');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->text('search_text')->nullable()->after('metadata');
            $table->fullText(['name', 'search_text']);
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropFullText(['name', 'search_text']);
            $table->dropColumn('search_text');
        });
        Schema::dropIfExists('document_file_texts');
    }
};
