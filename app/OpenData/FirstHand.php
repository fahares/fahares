<?php

namespace App\OpenData;

use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Support\RecordSources;
use Illuminate\Support\Facades\DB;

/**
 * The records a reader sees in a first-hand source (step 14.376, `RecordSources::seesFirstHand`): the open data's
 * `record_has_firsthand` beside each entry (item 203). Read in chunks of records, each with its entries and their
 * relations, as the record page loads them. A work's page also counts its bibliography's page images, which its view
 * gathers apart; the flag here stands on the work's own entries, so a work may lack it though its page has one.
 */
final class FirstHand
{
    /** @return array<string, bool> "manuscript:12" => true for each record that has a first-hand source */
    public static function records(int $chunk = 1000, ?\Closure $progress = null): array
    {
        $found = [];
        foreach ([Manuscript::class => 'manuscript', Work::class => 'work'] as $class => $word) {
            DB::table('source_entries')->where('citable_type', $class)->where('status', '!=', SourceEntry::STATUS_REJECTED)
                ->select('citable_id')->distinct()->orderBy('citable_id')
                ->chunk($chunk, function ($ids) use ($class, $word, &$found, $progress) {
                    $entries = SourceEntry::with(['source.library', 'sourceVolume', 'sourceItem'])
                        ->where('citable_type', $class)->whereIn('citable_id', $ids->pluck('citable_id'))->get()->groupBy('citable_id');
                    foreach ($entries as $id => $own) {
                        if ((new RecordSources($own))->seesFirstHand()) {
                            $found["{$word}:{$id}"] = true;
                        }
                    }
                    $progress && $progress($ids->count());
                });
        }

        return $found;
    }
}
