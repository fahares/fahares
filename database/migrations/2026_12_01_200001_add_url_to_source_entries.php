<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A record's entry in a catalogue on the web has no page: its address there is the place (Fihrist, step 14.498).
 *
 * The column goes at the end of the table, so MariaDB adds it in place (ALGORITHM=INSTANT) without rebuilding the
 * table's 800 thousand rows: a rebuild outlasts the deploy's healthcheck (step 14.401).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('source_entries', 'url')) {
            Schema::table('source_entries', fn (Blueprint $t) => $t->string('url', 500)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('source_entries', 'url')) {
            Schema::table('source_entries', fn (Blueprint $t) => $t->dropColumn('url'));
        }
    }
};
