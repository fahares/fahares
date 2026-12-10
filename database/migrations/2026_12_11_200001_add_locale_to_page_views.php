<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The language a page view was in (step 14.641, backlog item 138). Null for a view loaded before this column, which
 * counts as the default language. No index: a plain ADD COLUMN, so it is fast on the big table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->string('locale', 10)->nullable()->after('is_member');
        });
    }

    public function down(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
