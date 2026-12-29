<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 14.890 (backlog item 206): a fingerprint of the record's columns as the statement model last laid them out
 * (or last found them equal to what it gives), for a property at the stage «live». Columns that hold something else
 * were written by other code, and are read before the model writes again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->char('laid_hash', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn('laid_hash');
        });
    }
};
