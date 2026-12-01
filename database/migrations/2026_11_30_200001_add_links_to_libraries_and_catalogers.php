<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A record's external links (step 14.482, backlog items 180 and 7): a library's website and its portal of digital
 * copies, a cataloger's own website. One list of labelled URLs per record, [{kind, label, url}] (App\Support\ExternalLinks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('libraries', function (Blueprint $table) {
            $table->json('links')->nullable();
        });
        Schema::table('catalogers', function (Blueprint $table) {
            $table->json('links')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('libraries', fn (Blueprint $table) => $table->dropColumn('links'));
        Schema::table('catalogers', fn (Blueprint $table) => $table->dropColumn('links'));
    }
};
