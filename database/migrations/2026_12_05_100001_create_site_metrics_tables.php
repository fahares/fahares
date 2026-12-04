<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Members and the site's health (step 14.535, see App\Support\SiteMetrics): the days each member was active, the
 * day's counts of sign-ins and other account events, the pages that answered 404 with where the reader came from,
 * and how long each route took. No page a member opened, and no IP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_active_at')->nullable();
        });

        Schema::create('member_days', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The member's day, Tehran time
            $table->date('day');
            $table->primary(['user_id', 'day']);
            $table->index('day');
        });

        Schema::create('auth_events_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            // login, remember, failed, lockout, register, verified, reset, logout
            $table->string('event', 16);
            $table->unsignedInteger('n');
            $table->unique(['day', 'event']);
        });

        Schema::create('not_found_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('path', 200);
            // Domain only; «self» for a link inside the site, empty for none
            $table->string('referrer', 100)->default('');
            $table->unsignedInteger('hits');
            $table->unique(['day', 'path', 'referrer']);
        });

        Schema::create('route_timings_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('route', 80);
            $table->unsignedInteger('requests');
            $table->unsignedBigInteger('total_ms');
            $table->unsignedInteger('max_ms');
            $table->unsignedInteger('over_1s');
            $table->unsignedInteger('over_3s');
            $table->unique(['day', 'route']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_timings_daily');
        Schema::dropIfExists('not_found_daily');
        Schema::dropIfExists('auth_events_daily');
        Schema::dropIfExists('member_days');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_active_at');
        });
    }
};
