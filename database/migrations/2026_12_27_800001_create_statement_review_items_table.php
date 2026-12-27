<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a reviewer should look at among the statements of a property (backlog item 206, step 14.853): the records
 * the checks point at, the decisions that wait, kept by the nightly sweep so the panel lists them and a reviewer
 * closes them. `judgements.via` says where a decision was made: one made on that page («panel») explains a difference
 * between the statements and the columns during the shadow period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statement_review_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entity_id');
            $table->string('property', 60);
            $table->string('reason', 40);
            $table->text('why')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            // the sweep no longer finds it
            $table->timestamp('gone_at')->nullable();
            // a reviewer closed it: it stays closed across the sweeps
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->string('close_note', 500)->nullable();
            $table->unique(['entity_id', 'property', 'reason']);
            $table->index(['property', 'reason', 'gone_at', 'closed_at']);
        });
        Schema::table('judgements', function (Blueprint $table) {
            $table->string('via', 20)->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('judgements', fn (Blueprint $table) => $table->dropColumn('via'));
        Schema::dropIfExists('statement_review_items');
    }
};
