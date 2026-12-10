<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The language of editorial content (step 14.634, backlog item 138). A post and an announcement are written once for
 * each language: each language has its own row, and `translation_of_id` links a version to the one it renders. An
 * announcement with no `locale` is for every language. A home item stays one row and says in `locales` (a comma list,
 * or null for all) the languages it is shown in; its texts are in `translations`. Existing rows are Persian through
 * the column default, which also keeps the code now in production working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->string('locale', 10)->default('fa')->index();
            $table->foreignId('translation_of_id')->nullable()->constrained('posts')->nullOnDelete();
        });
        Schema::table('announcements', function (Blueprint $table) {
            $table->string('locale', 10)->nullable()->default('fa');
            $table->foreignId('translation_of_id')->nullable()->constrained('announcements')->nullOnDelete();
        });
        Schema::table('home_items', function (Blueprint $table) {
            $table->string('locales', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('home_items', fn (Blueprint $table) => $table->dropColumn('locales'));
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('translation_of_id');
            $table->dropColumn('locale');
        });
        Schema::table('posts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('translation_of_id');
            $table->dropIndex(['locale']);
            $table->dropColumn('locale');
        });
    }
};
