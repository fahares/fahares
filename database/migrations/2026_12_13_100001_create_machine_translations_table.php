<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A record's long text in another language, written by a language model or, after it, by a person (step 14.664,
 * backlog item 138, docs/plans/i18n-machine-translation.md): at first the Arabic of a work's description. Apart from
 * `translations`, whose rows are all read at once: this one is read a row at a time, by its unique key. A new, empty
 * table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_translations', function (Blueprint $table) {
            $table->id();
            $table->string('translatable_type', 100);
            $table->unsignedBigInteger('translatable_id');
            $table->string('field', 40);
            $table->string('locale', 10);
            $table->mediumText('value');
            // sha1 of the text that was translated: a translation of another text is not shown
            $table->char('source_hash', 40);
            $table->string('origin', 10)->default('machine');
            $table->string('model', 60)->nullable();
            $table->string('prompt_version', 30)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['translatable_type', 'translatable_id', 'field', 'locale'], 'machine_translations_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_translations');
    }
};
