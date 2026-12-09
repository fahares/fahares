<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Free tags on the desk's bookmarks and notes (step 14.596, backlog item 189): a JSON list of up to ten words. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['bookmarks', 'notes'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->json('tags')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['bookmarks', 'notes'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('tags'));
        }
    }
};
