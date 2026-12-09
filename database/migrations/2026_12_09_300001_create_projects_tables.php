<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The desk's projects (step 14.564): a project holds bookmarks and notes in the user's order. A bookmark gets a status
 * of the user's own («باید دید»، «دیده‌ام»…). Each folder of step 14.551 becomes a project holding its bookmarks, and the
 * column goes; the bookmarks table is small, so this is quick.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'title']);
        });

        Schema::create('project_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('itemable_type', 64);
            $table->unsignedBigInteger('itemable_id');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['project_id', 'itemable_type', 'itemable_id'], 'project_items_unique');
            $table->index(['itemable_type', 'itemable_id']);
        });

        Schema::table('bookmarks', fn (Blueprint $table) => $table->string('status', 20)->nullable()->after('title'));

        $projects = [];
        foreach (DB::table('bookmarks')->whereNotNull('folder')->orderBy('id')->get() as $bookmark) {
            $key = $bookmark->user_id . "\0" . $bookmark->folder;
            $projects[$key] ??= ['id' => DB::table('projects')->insertGetId([
                'user_id' => $bookmark->user_id, 'title' => mb_substr($bookmark->folder, 0, 120),
                'created_at' => $bookmark->created_at, 'updated_at' => $bookmark->updated_at,
            ]), 'position' => 0];
            DB::table('project_items')->insert([
                'project_id' => $projects[$key]['id'], 'itemable_type' => 'App\\Models\\Bookmark', 'itemable_id' => $bookmark->id,
                'position' => ++$projects[$key]['position'], 'created_at' => $bookmark->created_at, 'updated_at' => $bookmark->updated_at,
            ]);
        }
        Schema::table('bookmarks', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'folder']);
            $table->dropColumn('folder');
        });
    }

    public function down(): void
    {
        Schema::table('bookmarks', function (Blueprint $table) {
            $table->string('folder', 80)->nullable()->after('title');
            $table->index(['user_id', 'folder']);
            $table->dropColumn('status');
        });
        Schema::dropIfExists('project_items');
        Schema::dropIfExists('projects');
    }
};
