<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A correction of a source's text, made on the page (step 14.598, backlog items 131 and 62): the piece, held by its
 * words as a note's, and how it should read. A typo or a scanning error («typo») is written into the text; a mistake of
 * the print itself («print») leaves the text as printed and is shown on it as «[کذا؛ درست: …]». A page a person has
 * corrected keeps `edited_at`, so sources:import-pages does not write over it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('text_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->morphs('linkable');
            $table->unsignedInteger('page')->default(0);
            $table->text('quote');
            $table->string('prefix', 64)->nullable();
            $table->string('suffix', 64)->nullable();
            $table->text('replacement');
            $table->string('kind', 10);
            $table->text('reason')->nullable();
            // pending, applied (a typo written in), published (a print mistake shown), rejected, reverted
            $table->string('status', 12)->default('pending')->index();
            $table->string('credit_name', 150)->nullable();
            $table->string('held_credit_name', 150)->nullable();
            $table->json('applied')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['linkable_type', 'linkable_id', 'page']);
        });
        Schema::table('source_pages', fn (Blueprint $t) => $t->timestamp('edited_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('source_pages', fn (Blueprint $t) => $t->dropColumn('edited_at'));
        Schema::dropIfExists('text_corrections');
    }
};
