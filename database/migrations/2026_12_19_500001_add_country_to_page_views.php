<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The visitor's country of a page view (step 14.748, App\Support\GeoCountry): an ISO code, null when it is not known
 * and for every view loaded before this column. The address is not stored. No index: a plain ADD COLUMN, so it is
 * fast on the big table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->char('country', 2)->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropColumn('country');
        });
    }
};
