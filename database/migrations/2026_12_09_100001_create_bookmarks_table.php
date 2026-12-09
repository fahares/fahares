<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A signed-in user's bookmarks, for their «میز کار» (step 14.551, backlog item 101): any record, or a printed page of a
 * source (its volume and `page`), with a private note and a folder of the user's own naming.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookmarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('bookmarkable_type', 64);
            $table->unsignedBigInteger('bookmarkable_id');
            // the printed page of a source volume; 0 for a record
            $table->unsignedInteger('page')->default(0);
            // the title as it was last seen, for searching and sorting the desk and for a record that is gone
            $table->string('title', 255)->default('');
            $table->string('folder', 80)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'bookmarkable_type', 'bookmarkable_id', 'page'], 'bookmarks_unique');
            $table->index(['bookmarkable_type', 'bookmarkable_id']);
            $table->index(['user_id', 'folder']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookmarks');
    }
};
