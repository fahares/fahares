<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The desk's notes and the reader's recent views (step 14.561). A bookmark's note becomes a note linked to the
 * bookmarked record, and the column goes: the bookmarks table is a day old and small, so this is quick.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200)->nullable();
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->timestamps();
            $table->index(['user_id', 'pinned', 'updated_at']);
        });

        // the records a note is about: chosen by hand (`manual`) or read from the addresses in its text (`text`)
        Schema::create('note_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('note_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('linkable_type', 64);
            $table->unsignedBigInteger('linkable_id');
            $table->unsignedInteger('page')->default(0);
            $table->string('title', 255)->default('');
            $table->string('origin', 8)->default('manual');
            $table->string('url', 500)->nullable();
            $table->timestamps();
            $table->unique(['note_id', 'linkable_type', 'linkable_id', 'page'], 'note_links_unique');
            $table->index(['user_id', 'linkable_type', 'linkable_id', 'page'], 'note_links_user_record');
            $table->index(['linkable_type', 'linkable_id']);
        });

        Schema::create('recent_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('viewable_type', 64);
            $table->unsignedBigInteger('viewable_id');
            $table->unsignedInteger('page')->default(0);
            $table->string('title', 255)->default('');
            $table->timestamp('viewed_at');
            $table->unique(['user_id', 'viewable_type', 'viewable_id', 'page'], 'recent_views_unique');
            $table->index(['user_id', 'viewed_at']);
            $table->index(['viewable_type', 'viewable_id']);
        });

        foreach (DB::table('bookmarks')->whereNotNull('note')->where('note', '!=', '')->orderBy('id')->get() as $bookmark) {
            $noteId = DB::table('notes')->insertGetId([
                'user_id' => $bookmark->user_id, 'body' => $bookmark->note,
                'created_at' => $bookmark->created_at, 'updated_at' => $bookmark->updated_at,
            ]);
            DB::table('note_links')->insert([
                'note_id' => $noteId, 'user_id' => $bookmark->user_id, 'linkable_type' => $bookmark->bookmarkable_type,
                'linkable_id' => $bookmark->bookmarkable_id, 'page' => $bookmark->page, 'title' => $bookmark->title,
                'origin' => 'manual', 'created_at' => $bookmark->created_at, 'updated_at' => $bookmark->updated_at,
            ]);
        }
        Schema::table('bookmarks', fn (Blueprint $table) => $table->dropColumn('note'));
    }

    public function down(): void
    {
        Schema::table('bookmarks', fn (Blueprint $table) => $table->text('note')->nullable()->after('folder'));
        Schema::dropIfExists('recent_views');
        Schema::dropIfExists('note_links');
        Schema::dropIfExists('notes');
    }
};
