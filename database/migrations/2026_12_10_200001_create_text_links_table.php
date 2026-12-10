<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reader's link from a piece of a source's text to a record of the site (step 14.591, backlog item 119): the piece
 * held as a note's is (quote, prefix, suffix), the record it names, and its review, as a public note's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('text_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('linkable_type', 60); // a source volume (with its page) or entry
            $table->unsignedBigInteger('linkable_id');
            $table->unsignedInteger('page')->default(0);
            $table->string('quote', 1000);
            $table->string('prefix', 64)->nullable();
            $table->string('suffix', 64)->nullable();
            $table->boolean('lost')->default(false);
            $table->string('target_type', 60);
            $table->unsignedBigInteger('target_id');
            $table->string('status', 10)->default('pending'); // pending, published, rejected
            $table->string('credit_name', 150)->nullable();
            $table->string('held_credit_name', 150)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->index(['linkable_type', 'linkable_id', 'page']);
            $table->index(['target_type', 'target_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_links');
    }
};
