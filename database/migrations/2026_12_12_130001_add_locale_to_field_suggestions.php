<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The language of the page a suggestion was written on (backlog item 138, step 14.657,
 * docs/plans/i18n-suggestions.md): its current and suggested values are in that language. Empty means the default
 * one. A report of the feedback form kept it in its payload since step 14.646: copied here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_suggestions', function (Blueprint $table) {
            $table->string('locale', 5)->nullable()->after('kind');
        });
        foreach (DB::table('field_suggestions')->where('payload', 'like', '%"locale"%')->get(['id', 'payload']) as $row) {
            $locale = json_decode((string) $row->payload, true)['locale'] ?? null;
            if (is_string($locale) && $locale !== '') {
                DB::table('field_suggestions')->where('id', $row->id)->update(['locale' => mb_substr($locale, 0, 5)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('field_suggestions', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
