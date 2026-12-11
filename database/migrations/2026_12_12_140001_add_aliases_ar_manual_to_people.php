<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The other names whose Arabic a person wrote or approved (step 14.658, docs/plans/i18n-suggestions.md): a list of the
 * Persian names. No draft replaces the Arabic of such a name (people:arabic-names import), as people.name_ar_source
 * «manual» says of the name itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->json('aliases_ar_manual')->nullable()->after('aliases_ar');
        });
    }

    public function down(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn('aliases_ar_manual');
        });
    }
};
