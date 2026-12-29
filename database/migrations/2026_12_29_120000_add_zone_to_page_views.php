<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The time zone the reader's device is set to, as the browser names it (step 14.880, App\Support\PageViews) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', fn (Blueprint $table) => $table->string('zone', 40)->nullable());
    }

    public function down(): void
    {
        Schema::table('page_views', fn (Blueprint $table) => $table->dropColumn('zone'));
    }
};
