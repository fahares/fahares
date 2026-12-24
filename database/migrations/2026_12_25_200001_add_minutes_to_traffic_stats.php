<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The minute of each view, and the requests of each minute: what App\Support\SurgeWatch reads (step 14.815) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->dateTime('noted_at')->nullable();
        });
        Schema::create('traffic_minutes', function (Blueprint $table) {
            $table->dateTime('minute')->primary();
            $table->unsignedInteger('requests');
            $table->unsignedInteger('very_slow');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_minutes');
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropColumn('noted_at');
        });
    }
};
