<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reader's link to one page of a source (step 14.693): the target is the source's volume, and this its page. Null
 * for a link to a record as a whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('text_links', function (Blueprint $table) {
            $table->unsignedInteger('target_page')->nullable()->after('target_id');
        });
    }

    public function down(): void
    {
        Schema::table('text_links', function (Blueprint $table) {
            $table->dropColumn('target_page');
        });
    }
};
