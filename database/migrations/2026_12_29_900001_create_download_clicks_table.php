<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The clicks on the download links of the open-data page (step 14.903, App\Support\DownloadClicks) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('download_clicks', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('item', 20);
            $table->string('release', 20);
            // The opening of the page the click was made on: page_views.nonce
            $table->string('nonce', 12);
            $table->string('visitor', 16);
            $table->string('reader', 16)->nullable();
            $table->string('country', 2)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['nonce', 'item']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_clicks');
    }
};
