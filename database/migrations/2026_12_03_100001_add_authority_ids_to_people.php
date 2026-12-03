<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's ids in the world's authority files (step 14.522, backlog item 184): a map from the file to the id,
 * {"viaf": "57523601"}, so that Wikidata («wikidata») and the Library of Congress («lc») need no new column
 * (Person::AUTHORITIES). Added at the table's end, which MariaDB does instantly: no rebuild of `people` in the deploy.
 * Filled by fahares:link-viaf, not here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->json('authority_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn('authority_ids');
        });
    }
};
