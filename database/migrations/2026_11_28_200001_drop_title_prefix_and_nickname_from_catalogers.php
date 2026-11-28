<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cataloger's title and short name («عنوان»، «شهرت») are of no use to the site, by the user's decision (step 14.463);
 * the code stopped using them there, and step 14.465 drops the columns. Their values in production (70 catalogers)
 * were saved first to ../fahares-sources/backups/step13/step14_465_catalogers_title_nickname_prod.json.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = array_values(array_filter(['title_prefix', 'nickname'], fn ($c) => Schema::hasColumn('catalogers', $c)));
        if ($columns) {
            Schema::table('catalogers', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }

    /** The columns come back empty: their values are in the backup above. */
    public function down(): void
    {
        Schema::table('catalogers', function (Blueprint $table) {
            $table->string('title_prefix', 100)->nullable()->after('slug');
            $table->string('nickname', 150)->nullable()->after('title_prefix');
        });
    }
};
