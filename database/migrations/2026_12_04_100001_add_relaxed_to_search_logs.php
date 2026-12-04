<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a search that found nothing with every word was answered: without the quotes, with «و» or a number parted,
 * without filler words, or with some of the words (step 14.534). A nullable column: instant on MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_logs', function (Blueprint $table) {
            $table->string('relaxed', 8)->nullable()->after('results_count');
        });
    }

    public function down(): void
    {
        Schema::table('search_logs', function (Blueprint $table) {
            $table->dropColumn('relaxed');
        });
    }
};
