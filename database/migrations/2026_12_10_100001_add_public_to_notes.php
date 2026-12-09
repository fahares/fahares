<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A desk note on a piece of a source's text may be public (step 14.582, backlog item 118): shown to every reader
 * beside the piece, under the name its writer chose. Without `notes.publish` it waits for review (`notes.review`).
 * Editors get both permissions, as the matrix's defaults say.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notes', function (Blueprint $table) {
            $table->string('public_status', 10)->nullable()->index(); // null: private; pending, published, rejected
            $table->string('credit_name', 150)->nullable();
            $table->string('held_credit_name', 150)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
        });

        if (DB::table('role_permissions')->where('role', 'editor')->exists()) {
            foreach (['notes.publish', 'notes.review'] as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role' => 'editor', 'permission' => $permission]);
            }
        }
        \App\Auth\Permissions::flush();
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', ['notes.publish', 'notes.review'])->delete();
        \App\Auth\Permissions::flush();
        Schema::table('notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['public_status', 'credit_name', 'held_credit_name', 'published_at', 'reviewed_at', 'review_note']);
        });
    }
};
