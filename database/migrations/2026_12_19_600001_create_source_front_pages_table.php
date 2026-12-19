<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The text of a volume's front matter (step 14.759): the pages before its printed page 1 — the cataloguing data,
     * the title page, the imprint, a publisher's preface, an introduction numbered apart. They are kept apart from
     * source_pages, whose rows every reader of a page's text, its links and its citations takes for a printed page of
     * the body: a front page is found by its place in the volume (position 1, 2, …), and `printed_page` is the number
     * the print gives it, if any (the Golpayegani introduction's own pages 1-14). `kind` names what it is
     * (App\Models\SourceFrontPage::KINDS), for the label the page shows.
     */
    public function up(): void
    {
        Schema::create('source_front_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_volume_id')->constrained('source_volumes')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('kind', 20);
            $table->unsignedSmallInteger('printed_page')->nullable();
            $table->longText('text');
            $table->timestamps();
            $table->unique(['source_volume_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_front_pages');
    }
};
