<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A desk project shared (step 14.575): a read-only link with a secret token, and/or published as a public list
 * under the name its owner chooses; its notes only when the owner lets them be shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('share_token', 40)->nullable()->unique()->after('description');
            $table->timestamp('published_at')->nullable()->index()->after('share_token');
            $table->string('public_name', 150)->nullable()->after('published_at');
            $table->boolean('share_notes')->default(false)->after('public_name');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropUnique(['share_token']);
            $table->dropIndex(['published_at']);
            $table->dropColumn(['share_token', 'published_at', 'public_name', 'share_notes']);
        });
    }
};
