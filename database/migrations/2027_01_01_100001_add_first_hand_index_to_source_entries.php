<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The copies Fankha does not cite, by who catalogued them (step 14.967, SourceEntry::firstHandCatalogued): without an
 * index on the origin and the cataloger each count read every entry (11 s on the production copy). Built in place,
 * without a lock, and only when missing.
 */
return new class extends Migration
{
    private const INDEX = 'se_first_hand';

    public function up(): void
    {
        if (! collect(DB::select('SHOW INDEX FROM source_entries'))->contains('Key_name', self::INDEX)) {
            DB::statement('ALTER TABLE source_entries ADD INDEX ' . self::INDEX . ' (origin, cataloger_id, source_volume_id, citable_id), ALGORITHM=INPLACE, LOCK=NONE');
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE source_entries DROP INDEX ' . self::INDEX);
    }
};
