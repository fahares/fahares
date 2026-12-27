<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a record's columns and its statements differ, for a property at the stage «shadow» (backlog item 206, step
 * 14.845): the nightly sweep keeps it, so a difference that is new is told from the ones already read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statement_shadow_differences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entity_id');
            $table->string('property', 60);
            $table->json('columns');
            // read and explained before the shadow period began: not counted against it
            $table->boolean('baseline')->default(false);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unique(['entity_id', 'property']);
            $table->index(['resolved_at', 'baseline']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_shadow_differences');
    }
};
