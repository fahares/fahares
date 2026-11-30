<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A bibliography or book of lives tied to the cataloger who wrote it (step 14.478, backlog item 41): al-Dhari'a to
 * Aqa Buzurg, Monzavi's Fihristvara to Ahmad Monzavi. A library's catalogue reaches its catalogers through its
 * volumes (catalog_volume_cataloger); a source with no volumes of a catalogue had only its `compiler` text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cataloger_source', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cataloger_id')->constrained('catalogers')->cascadeOnDelete();
            $table->foreignId('source_id')->constrained('sources')->cascadeOnDelete();
            $table->string('role', 30)->default('author');
            $table->timestamps();
            $table->unique(['cataloger_id', 'source_id'], 'cataloger_source_unique');
            $table->index('source_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cataloger_source');
    }
};
