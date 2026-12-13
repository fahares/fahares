<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A text in another language, kept by the text and not by a record (step 14.666, backlog item 138,
 * docs/plans/i18n-machine-translation.md): the same note of a cataloguer stands on many copies, so its Arabic is one
 * row, found by the sha1 of the Persian text (`source_hash`, MachineTranslations::hash()). Like `machine_translations`
 * otherwise: written by a language model or, after it, by a person. A new, empty table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_text_translations', function (Blueprint $table) {
            $table->id();
            // sha1 of the text that was translated
            $table->char('source_hash', 40);
            $table->string('locale', 10);
            $table->mediumText('value');
            $table->string('origin', 10)->default('machine');
            $table->string('model', 60)->nullable();
            $table->string('prompt_version', 30)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['source_hash', 'locale'], 'machine_text_translations_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_text_translations');
    }
};
