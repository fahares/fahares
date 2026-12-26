<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The browser's own facts of a view, its visit and how long the page was read (step 14.838, App\Support\PageViews) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            // The tag's nonce, by which the time sent when the page is left finds its view
            $table->string('nonce', 12)->nullable()->index();
            // A random id the browser keeps, and one for each visit (30 minutes without a page end it)
            $table->char('reader', 16)->nullable();
            $table->char('session', 16)->nullable();
            $table->string('browser', 20)->nullable();
            $table->string('os', 20)->nullable();
            $table->unsignedSmallInteger('screen')->nullable();
            // «source|medium|campaign» of the link's utm_ parameters
            $table->string('campaign', 100)->nullable();
            $table->unsignedSmallInteger('seconds')->nullable();
            // The furthest part of the page seen, in percent
            $table->unsignedTinyInteger('scroll')->nullable();
            $table->index(['reader', 'day']);
        });
    }

    public function down(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropIndex(['nonce']);
            $table->dropIndex(['reader', 'day']);
            $table->dropColumn(['nonce', 'reader', 'session', 'browser', 'os', 'screen', 'campaign', 'seconds', 'scroll']);
        });
    }
};
