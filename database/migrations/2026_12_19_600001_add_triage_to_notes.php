<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A published note on a source's text is read by a language model, which says whether it shows a mistake in the
 * site's data and drafts a suggestion for it (step 14.760, backlog item 205 part C). `triage`: pending, none,
 * suggested, unsure, dismissed or failed; `triage_result`: the model's answer and the suggestions made from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notes', function (Blueprint $table) {
            $table->string('triage', 12)->nullable()->index();
            $table->timestamp('triaged_at')->nullable();
            $table->json('triage_result')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notes', function (Blueprint $table) {
            $table->dropIndex(['triage']);
            $table->dropColumn(['triage', 'triaged_at', 'triage_result']);
        });
    }
};
