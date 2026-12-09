<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The desk's research tools (step 14.570): a note's link to a source page or entry may hold a piece of its text
 * (quote, with a little of the text before and after it, as W3C's Web Annotation does; backlog item 118), and the
 * reading queue of source pages and entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('note_links', function (Blueprint $table) {
            $table->string('quote', 1000)->nullable()->after('url');
            $table->string('prefix', 64)->nullable()->after('quote');
            $table->string('suffix', 64)->nullable()->after('prefix');
            // the quote is no longer in the page's text (`desk:check-anchors`)
            $table->boolean('lost')->default(false)->after('suffix');
        });

        Schema::create('reading_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('readable_type', 64);
            $table->unsignedBigInteger('readable_id');
            $table->unsignedInteger('page')->default(0);
            $table->string('title', 255)->default('');
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'readable_type', 'readable_id', 'page'], 'reading_items_unique');
            $table->index(['user_id', 'read_at', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_items');
        Schema::table('note_links', fn (Blueprint $table) => $table->dropColumn(['quote', 'prefix', 'suffix', 'lost']));
    }
};
