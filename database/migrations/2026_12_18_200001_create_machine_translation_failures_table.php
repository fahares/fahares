<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The texts mt:translate failed on (step 14.709, backlog item 138, docs/plans/i18n-machine-translation.md): a text
 * whose answer fails the checks, is refused or is cut off is tried again the next night, but not for ever. A new,
 * empty table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_translation_failures', function (Blueprint $table) {
            $table->id();
            // sha1 of the text (MachineTranslations::hash())
            $table->char('source_hash', 40);
            $table->string('locale', 10);
            $table->unsignedTinyInteger('tries')->default(1);
            $table->string('reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['source_hash', 'locale'], 'machine_translation_failures_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_translation_failures');
    }
};
