<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The desk's saved searches and followed records (step 14.569). `desk:check-follows` looks for what is new since
 * `checked_at` each morning and keeps it here until the user has seen it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('type', 16);
            $table->json('params');
            $table->boolean('notify')->default(true);
            $table->timestamp('checked_at')->nullable();
            // the new results not yet seen: their ids (the latest 200) and how many there were
            $table->json('new_ids')->nullable();
            $table->unsignedInteger('new_count')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('follows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('followable_type', 64);
            $table->unsignedBigInteger('followable_id');
            $table->timestamp('checked_at')->nullable();
            // what came since the user last looked: counts by kind and the day it began
            $table->json('news')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'followable_type', 'followable_id'], 'follows_unique');
            $table->index(['followable_type', 'followable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follows');
        Schema::dropIfExists('saved_searches');
    }
};
