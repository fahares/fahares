<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What members do on their desk (step 14.876, see App\Support\DeskUsage): how many times a member did one kind of
 * thing on one day. No record, no address and no text: which note, which bookmark or which search is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desk_events_daily', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The member's day, Tehran time
            $table->date('day');
            // a key of App\Support\DeskUsage, e.g. note.record, tab.reading, fail.bookmark
            $table->string('event', 32);
            $table->unsignedInteger('n');
            $table->primary(['user_id', 'day', 'event']);
            $table->index(['day', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desk_events_daily');
    }
};
