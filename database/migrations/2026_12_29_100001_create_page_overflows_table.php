<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The elements that made a page scroll sideways on a phone (step 14.881, see App\Support\PageOverflows) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_overflows', function (Blueprint $table) {
            $table->id();
            // sha1 of the route and the element
            $table->char('problem', 40)->unique();
            $table->string('route', 80);
            $table->string('element', 200);
            // The outermost element that sticks out with it; empty when it is the same
            $table->string('container', 200)->default('');
            $table->string('sample', 120)->default('');
            // The last page it was seen on, the screen's width there, and the most it stuck out, in CSS pixels
            $table->string('path', 300)->default('');
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('over');
            $table->unsignedInteger('hits');
            $table->dateTime('first_at');
            $table->dateTime('last_at')->index();
            $table->dateTime('mended_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_overflows');
    }
};
