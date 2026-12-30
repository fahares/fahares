<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a photograph or film is a copy of, as a reviewer corrected it (step 14.923): until now the page read it only
 * out of the catalogue's text («نسخه اصل: پاریس S. P. 1656»), which stays as printed even where the print is wrong.
 * A nullable column at the end of the table: MariaDB adds it without rebuilding the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manuscripts', function (Blueprint $table) {
            $table->string('original_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('manuscripts', function (Blueprint $table) {
            $table->dropColumn('original_note');
        });
    }
};
