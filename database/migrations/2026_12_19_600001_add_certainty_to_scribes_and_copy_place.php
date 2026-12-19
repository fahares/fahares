<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How sure the catalogue is of a copy's scribe and of its place of copying, and the hedge word it used (backlog
 * item 18, docs/plans/certainty-policy.md, step 14.766): the primary scribe on the manuscript, every scribe and patron
 * row on manuscript_people. Plain nullable ADD COLUMNs, instant in MariaDB; `fahares:split-scribe-hedges` fills them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manuscripts', function (Blueprint $table) {
            $table->string('scribe_certainty', 10)->nullable()->after('scribe_name');
            $table->string('scribe_hedge_raw', 60)->nullable()->after('scribe_certainty');
            $table->string('copy_place_certainty', 10)->nullable()->after('copy_place');
            $table->string('copy_place_hedge_raw', 60)->nullable()->after('copy_place_certainty');
        });
        Schema::table('manuscript_people', function (Blueprint $table) {
            $table->string('certainty', 10)->nullable()->after('label_raw');
            $table->string('hedge_raw', 60)->nullable()->after('certainty');
        });
    }

    public function down(): void
    {
        Schema::table('manuscripts', function (Blueprint $table) {
            $table->dropColumn(['scribe_certainty', 'scribe_hedge_raw', 'copy_place_certainty', 'copy_place_hedge_raw']);
        });
        Schema::table('manuscript_people', function (Blueprint $table) {
            $table->dropColumn(['certainty', 'hedge_raw']);
        });
    }
};
