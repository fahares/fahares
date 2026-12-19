<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fahares' own marks on a source's text (step 14.762, backlog item 205 part D): a correction of a record's field,
 * adopted from a suggestion, marked on each entry of that record in the sources. `corrected`: the entry's text said the
 * old value, and the mark stands on it; `added`: it said neither value, and the mark stands on the entry's head.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('text_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('field_suggestion_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_entry_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('field_name', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value');
            // where it is shown: a source page or entry, as a note's link is
            $table->string('linkable_type', 64);
            $table->unsignedBigInteger('linkable_id');
            $table->unsignedInteger('page')->default(0);
            $table->string('quote', 1000);
            $table->string('prefix', 255)->nullable();
            $table->string('suffix', 255)->nullable();
            $table->timestamps();
            $table->unique(['field_suggestion_id', 'source_entry_id']);
            $table->index(['linkable_type', 'linkable_id', 'page']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_marks');
    }
};
