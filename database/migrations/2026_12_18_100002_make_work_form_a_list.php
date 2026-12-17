<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A work may have more than one form, e.g. a treatise half in verse (step 14.707, suggestion 970): work_form holds a JSON
 * list of the keys of SearchFilters::WORK_FORMS. The column only widens (in place) and its ~4,700 filled rows are
 * wrapped in a list, so the deploy's migration is quick.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('works', function ($table) {
            $table->string('work_form', 255)->nullable()->change();
        });
        DB::table('works')->whereNotNull('work_form')->where('work_form', 'not like', '[%')
            ->update(['work_form' => DB::raw('JSON_ARRAY(work_form)')]);
        DB::table('works')->where('work_form', '')->update(['work_form' => null]);
    }

    public function down(): void
    {
        DB::table('works')->where('work_form', 'like', '[%')
            ->update(['work_form' => DB::raw("NULLIF(JSON_UNQUOTE(JSON_EXTRACT(work_form, '$[0]')), 'null')")]);
        Schema::table('works', function ($table) {
            $table->string('work_form', 100)->nullable()->change();
        });
    }
};
