<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An acknowledgment may belong to more than one category of the «سپاس‌گزاری» page (step 14.501): the one
     * `category` becomes a JSON list `categories`. The table is small (empty when this was written).
     */
    public function up(): void
    {
        Schema::table('acknowledgments', function (Blueprint $table) {
            $table->json('categories')->nullable()->after('id');
        });

        DB::table('acknowledgments')->orderBy('id')->get(['id', 'category'])->each(fn ($row) => DB::table('acknowledgments')
            ->where('id', $row->id)->update(['categories' => json_encode([$row->category])]));

        Schema::table('acknowledgments', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn('category');
        });
    }

    public function down(): void
    {
        Schema::table('acknowledgments', function (Blueprint $table) {
            $table->string('category', 30)->default('other')->index()->after('id');
        });

        DB::table('acknowledgments')->orderBy('id')->get(['id', 'categories'])->each(fn ($row) => DB::table('acknowledgments')
            ->where('id', $row->id)->update(['category' => json_decode((string) $row->categories, true)[0] ?? 'other']));

        Schema::table('acknowledgments', function (Blueprint $table) {
            $table->dropColumn('categories');
        });
    }
};
