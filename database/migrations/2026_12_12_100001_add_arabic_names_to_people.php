<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's name in Arabic, for the Arabic pages and for a search in Arabic spelling (step 14.642, backlog item
 * 138). `name_ar_source` says who wrote it: «rule» (App\Support\ArabicNames\Rules), «model» (a language model's
 * draft) or «manual» (a person, in the panel), and a draft never replaces a manual one. `aliases_ar` holds the
 * Arabic of the other names, by the Persian name. The columns sit on the row, not in `translations`: that table is
 * read whole for a kind of record, which suits four hundred libraries and not sixty-seven thousand people.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->string('name_ar', 600)->nullable()->after('name');
            $table->string('name_ar_source', 10)->nullable()->after('name_ar');
            $table->json('aliases_ar')->nullable()->after('aliases');
        });
    }

    public function down(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn(['name_ar', 'name_ar_source', 'aliases_ar']);
        });
    }
};
