<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The language of a note's text, when it is another than its copy's sources' (backlog item 190, step 14.655): a note
 * of vHMML or Fihrist stays in the catalogue's English, and says so with `lang` and its direction. Empty means the
 * language of the copy's sources, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manuscript_notes', function (Blueprint $table) {
            $table->string('lang', 5)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('manuscript_notes', function (Blueprint $table) {
            $table->dropColumn('lang');
        });
    }
};
