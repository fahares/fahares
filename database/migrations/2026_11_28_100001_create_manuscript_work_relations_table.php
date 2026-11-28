<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A copy's relation with a work other than its own (step 14.460, backlog item 130): «احتمالاً نسخه‌ای است از», a copy
 * the catalogue doubts is of that work, kept under its own work until that is shown. See RecordRelations::CROSS_TYPES.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manuscript_work_relations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manuscript_id')->constrained('manuscripts')->cascadeOnDelete();
            $table->foreignId('work_id')->constrained('works')->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('note', 500)->nullable();
            $table->foreignId('suggestion_id')->nullable()->constrained('field_suggestions')->nullOnDelete();
            $table->timestamps();
            $table->unique(['manuscript_id', 'work_id', 'type'], 'manuscript_work_relations_unique');
            $table->index('work_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manuscript_work_relations');
    }
};
