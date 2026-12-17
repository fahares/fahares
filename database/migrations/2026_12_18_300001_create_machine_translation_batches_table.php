<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Message Batches mt:translate has sent (step 14.709, backlog item 138, docs/plans/i18n-machine-translation.md):
 * a night's texts go as one batch whose answers are read when it has ended. `lines` says what each request was for
 * (custom_id => {type, field, hash, ids}), not the text, which is read again from its records. A new, empty table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_translation_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_id', 100)->unique();
            $table->string('locale', 10);
            // open, collected or lost (the API no longer knows it)
            $table->string('status', 10)->default('open')->index();
            $table->unsignedInteger('requests');
            $table->json('lines');
            $table->timestamp('submitted_at');
            $table->timestamp('collected_at')->nullable();
            $table->unsignedInteger('stored')->default(0);
            $table->unsignedInteger('faulty')->default(0);
            $table->unsignedInteger('stale')->default(0);
            $table->unsignedInteger('unanswered')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('cache_read_tokens')->default(0);
            $table->unsignedBigInteger('cache_write_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_translation_batches');
    }
};
