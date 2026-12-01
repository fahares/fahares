<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The submitter edits a suggestion until it is approved, and may take it back (backlog item 33, step 14.481).
 * Each edit or retraction keeps what was there before in field_suggestion_revisions; `revision` counts them, so a
 * reviewer's decision taken on an older text is refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_suggestions', function (Blueprint $table) {
            $table->unsignedSmallInteger('revision')->default(0)->after('status');
            $table->timestamp('edited_at')->nullable()->after('revision');
        });

        Schema::create('field_suggestion_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('field_suggestion_id')->constrained('field_suggestions')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // edit, or retract (the submitter took it back)
            $table->string('action', 12);
            // the suggestion before this change: its status, the reviewer's decision, and the submitter's text
            $table->string('status_before', 30);
            $table->json('before');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_suggestion_revisions');
        Schema::table('field_suggestions', function (Blueprint $table) {
            $table->dropColumn(['revision', 'edited_at']);
        });
    }
};
