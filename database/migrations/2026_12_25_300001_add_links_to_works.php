<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A work's editions and translations that stand online (step 14.834, backlog item 212), kept as the external links of a
 * library, a cataloguer or a source are (App\Support\ExternalLinks). works:add-links fills them from a data file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('works', function (Blueprint $table) {
            $table->json('links')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('works', fn (Blueprint $table) => $table->dropColumn('links'));
    }
};
