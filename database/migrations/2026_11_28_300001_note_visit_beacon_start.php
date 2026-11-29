<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Step 14.473: from the day of this deploy a view is counted only once the browser has run the page. The day is kept
 * so the visit stats can say that the counts before it include crawlers.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('site_settings')->insertOrIgnore([
            'key' => 'visits.beacon_since',
            'value' => now('Asia/Tehran')->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::forget('site_settings');
    }

    public function down(): void
    {
        DB::table('site_settings')->where('key', 'visits.beacon_since')->delete();
        Cache::forget('site_settings');
    }
};
