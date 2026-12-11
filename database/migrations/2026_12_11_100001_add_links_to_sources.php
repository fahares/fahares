<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A source's external links (step 14.644), as a library's and a cataloger's (step 14.482, App\Support\ExternalLinks):
 * the website of an online catalogue, shown on the source's page. Fihrist and vHMML get theirs here.
 */
return new class extends Migration
{
    private const WEBSITES = [
        'fihrist' => 'https://www.fihrist.org.uk',
        'vhmml' => 'https://www.vhmml.org',
    ];

    public function up(): void
    {
        Schema::table('sources', function (Blueprint $table) {
            $table->json('links')->nullable();
        });
        foreach (self::WEBSITES as $code => $url) {
            DB::table('sources')->where('code', $code)->whereNull('links')
                ->update(['links' => json_encode([['kind' => 'website', 'label' => null, 'url' => $url]])]);
        }
    }

    public function down(): void
    {
        Schema::table('sources', fn (Blueprint $table) => $table->dropColumn('links'));
    }
};
