<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A review queue of copies (step 14.477): one copy a reviewer compares with its catalogue page and mends or keeps.
     * Type early_shekasteh (backlog item 54) is a copy in «شکسته» dated before 1001 AH. suggestion keeps what the
     * queue saw (script wording, date); decision what the reviewer did. A copy is in a queue once (type, key).
     */
    public function up(): void
    {
        Schema::create('manuscript_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            $table->string('key', 191);
            $table->foreignId('manuscript_id')->nullable()->constrained('manuscripts')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->json('suggestion')->nullable();
            // open | deferred | fixed | kept | gone
            $table->string('status', 20)->default('open');
            $table->json('decision')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['type', 'key']);
            $table->index(['type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manuscript_reviews');
    }
};
