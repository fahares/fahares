<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The «سپاس‌گزاری» page (step 14.499): the people and institutions the project thanks, each entered in the
     * panel, and the page's own introduction, a fixed page with the slug «thanks».
     */
    public function up(): void
    {
        Schema::create('acknowledgments', function (Blueprint $table) {
            $table->id();
            $table->string('category', 30)->index();
            $table->string('name');
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->date('helped_on')->nullable();
            $table->string('url', 500)->nullable();
            // how and when the person agreed to be named; never shown on the site
            $table->text('note')->nullable();
            $table->boolean('is_visible')->default(false);
            $table->integer('position')->default(0);
            $table->timestamps();
        });

        if (! DB::table('pages')->where('slug', 'thanks')->exists()) {
            DB::table('pages')->insert([
                'slug' => 'thanks',
                'title' => 'سپاس‌گزاری',
                'body' => file_get_contents(database_path('content/thanks.md')),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('acknowledgments');
        DB::table('pages')->where('slug', 'thanks')->delete();
    }
};
