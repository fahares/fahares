<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Arabic spelling of a cataloguer's name (step 14.696, backlog item 138, docs/plans/i18n-cataloger-names.md), the
 * same pair of columns as `people` has: `name_ar` and where it came from. The 107 spellings were written and reviewed
 * by people, so they are filled as «manual», by the Persian name (ids differ between databases), where a cataloguer
 * has none yet. At most 107 plain updates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogers', function (Blueprint $table) {
            $table->string('name_ar')->nullable()->after('name');
            $table->string('name_ar_source', 10)->nullable()->after('name_ar');
        });

        static::fill();
    }

    /** Fills the reviewed spellings; returns the number of rows it set. Public so a test can run it on its own rows. */
    public static function fill(): int
    {
        $set = 0;
        foreach (require database_path('data/cataloger_names_ar.php') as $name => $arabic) {
            $set += DB::table('catalogers')->where('name', $name)->whereNull('name_ar')
                ->update(['name_ar' => $arabic, 'name_ar_source' => 'manual']);
        }

        return $set;
    }

    public function down(): void
    {
        Schema::table('catalogers', function (Blueprint $table) {
            $table->dropColumn(['name_ar', 'name_ar_source']);
        });
    }
};
