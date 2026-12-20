<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hits of the bot trap, per day and address (step 14.789, App\Support\BotTrap) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_trap_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('ip', 45);
            $table->char('country', 2)->nullable();
            $table->string('user_agent', 255)->default('');
            $table->unsignedInteger('hits');
            $table->boolean('banned')->default(false);
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable();
            $table->unique(['day', 'ip']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_trap_daily');
    }
};
